<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use PDO;

final class DepartmentRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allEnabledWithCounts(): array
    {
        $sql = 'SELECT d.*, (SELECT COUNT(*) FROM `leads` l WHERE l.department_id = d.id AND l.deleted_at IS NULL) AS contact_count
                FROM `departments` d
                WHERE d.enabled = 1
                ORDER BY d.id ASC';
        $rows = $this->pdo->query($sql)->fetchAll();
        $existingNames = array_map(static fn (array $r): string => (string) ($r['name'] ?? ''), $rows);
        $missing = false;
        foreach (['B2B Order', 'Final Customer Sales', 'RTO'] as $coreName) {
            if (!in_array($coreName, $existingNames, true)) {
                $missing = true;
                break;
            }
        }
        if ($missing) {
            $this->seedDefaults();
            $rows = $this->pdo->query($sql)->fetchAll();
        }
        return $rows;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `departments` WHERE `name` = ? AND `enabled` = 1 LIMIT 1');
        $stmt->execute([$name]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `departments` WHERE `id` = ? AND `enabled` = 1 LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug): ?array
    {
        $normalized = strtolower(trim($slug));
        if ($normalized === '') {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM `departments` WHERE `slug` = ? AND `enabled` = 1 LIMIT 1');
        $stmt->execute([$normalized]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findByGroup(string $groupKey): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `departments` WHERE `group_key` = ? AND `enabled` = 1 ORDER BY `id` ASC');
        $stmt->execute([$groupKey]);
        return $stmt->fetchAll();
    }

    public function updateSettings(int $id, string $start, string $end, string $agentId, bool $autoCallEnabled): void
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            'UPDATE `departments` SET `calling_start` = ?, `calling_end` = ?, `vozon_agent_id` = ?, `auto_call_enabled` = ?, `updated_at` = ? WHERE `id` = ?'
        );
        $stmt->execute([$start, $end, trim($agentId), $autoCallEnabled ? 1 : 0, $now, $id]);

        // Campaign windows are initially copied from the department, so current campaigns must follow later changes.
        $campaigns = $this->pdo->prepare(
            "UPDATE `campaigns` SET `window_start` = ?, `window_end` = ?, `updated_at` = ?
             WHERE `department_id` = ? AND `status` IN ('draft', 'scheduled', 'active', 'paused')"
        );
        $campaigns->execute([$start, $end, $now, $id]);
    }

    public function seedDefaults(string $defaultHrAgentId = ''): void
    {
        $now = Clock::utcNow();
        foreach (StageCatalog::GROUPS as $groupKey => $group) {
            foreach ($group['departments'] as $deptName) {
                $existing = $this->findByName($deptName);
                if ($existing !== null) {
                    continue;
                }
                $agent = $deptName === 'HR Calling' ? $defaultHrAgentId : '';
                $stmt = $this->pdo->prepare(
                    'INSERT INTO `departments` (`slug`, `name`, `group_key`, `calling_start`, `calling_end`, `vozon_agent_id`, `auto_call_enabled`, `enabled`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, ?)'
                );
                $stmt->execute([
                    StageCatalog::slugFor($deptName),
                    $deptName,
                    $groupKey,
                    '09:00',
                    '18:00',
                    $agent,
                    $now,
                    $now,
                ]);
            }
        }
    }
}
