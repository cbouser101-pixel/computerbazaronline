<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use PDO;

final class DepartmentRepository
{
    private PDO $pdo;
    private bool $retryColumnsChecked = false;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function ensureRetryColumns(): void
    {
        if ($this->retryColumnsChecked) {
            return;
        }
        $this->retryColumnsChecked = true;
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $this->pdo->query("PRAGMA table_info('departments')")->fetchAll(PDO::FETCH_ASSOC);
                $names = array_map(static fn (array $c): string => strtolower((string) ($c['name'] ?? '')), $cols);
                if (!in_array('auto_retry_attempts', $names, true)) {
                    $this->pdo->exec('ALTER TABLE `departments` ADD COLUMN `auto_retry_attempts` INTEGER NOT NULL DEFAULT 1');
                }
                if (!in_array('auto_retry_delay_minutes', $names, true)) {
                    $this->pdo->exec('ALTER TABLE `departments` ADD COLUMN `auto_retry_delay_minutes` INTEGER NOT NULL DEFAULT 60');
                }
            } else {
                $stmt = $this->pdo->query("SHOW COLUMNS FROM `departments` LIKE 'auto_retry_attempts'");
                if (!$stmt || !$stmt->fetch()) {
                    $this->pdo->exec('ALTER TABLE `departments` ADD COLUMN `auto_retry_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `auto_call_enabled`');
                }
                $stmt2 = $this->pdo->query("SHOW COLUMNS FROM `departments` LIKE 'auto_retry_delay_minutes'");
                if (!$stmt2 || !$stmt2->fetch()) {
                    $this->pdo->exec('ALTER TABLE `departments` ADD COLUMN `auto_retry_delay_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER `auto_retry_attempts`');
                }
            }
        } catch (\Throwable $e) {
            // Ignore when DDL is restricted; migration file also provisions these columns.
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allEnabledWithCounts(): array
    {
        $this->ensureRetryColumns();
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
        $this->ensureRetryColumns();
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
        $this->ensureRetryColumns();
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
        $this->ensureRetryColumns();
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

    public function updateSettings(int $id, string $start, string $end, string $agentId, bool $autoCallEnabled, ?int $retryAttempts = null, ?int $retryDelayMinutes = null): void
    {
        $this->ensureRetryColumns();
        $now = Clock::utcNow();
        if ($retryAttempts !== null && $retryDelayMinutes !== null) {
            $stmt = $this->pdo->prepare(
                'UPDATE `departments` SET `calling_start` = ?, `calling_end` = ?, `vozon_agent_id` = ?, `auto_call_enabled` = ?, `auto_retry_attempts` = ?, `auto_retry_delay_minutes` = ?, `updated_at` = ? WHERE `id` = ?'
            );
            $stmt->execute([
                $start,
                $end,
                trim($agentId),
                $autoCallEnabled ? 1 : 0,
                max(0, min(10, $retryAttempts)),
                max(1, min(10080, $retryDelayMinutes)),
                $now,
                $id,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE `departments` SET `calling_start` = ?, `calling_end` = ?, `vozon_agent_id` = ?, `auto_call_enabled` = ?, `updated_at` = ? WHERE `id` = ?'
            );
            $stmt->execute([$start, $end, trim($agentId), $autoCallEnabled ? 1 : 0, $now, $id]);
        }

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
                $winStart = $deptName === 'Sales' ? '19:00' : '09:00';
                $winEnd = $deptName === 'Sales' ? '09:00' : '18:00';
                $stmt = $this->pdo->prepare(
                    'INSERT INTO `departments` (`slug`, `name`, `group_key`, `calling_start`, `calling_end`, `vozon_agent_id`, `auto_call_enabled`, `enabled`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, ?)'
                );
                $stmt->execute([
                    StageCatalog::slugFor($deptName),
                    $deptName,
                    $groupKey,
                    $winStart,
                    $winEnd,
                    $agent,
                    $now,
                    $now,
                ]);
            }
        }
    }
}
