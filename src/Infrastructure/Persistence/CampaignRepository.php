<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;

final class CampaignRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id, ?int $departmentId = null): ?array
    {
        $sql = 'SELECT c.*, d.name AS department_name
                FROM `campaigns` c INNER JOIN `departments` d ON d.id = c.department_id
                WHERE c.id = ?' . ($departmentId ? ' AND c.department_id = ?' : '') . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($departmentId ? [$id, $departmentId] : [$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(?int $departmentId = null, string $status = 'all', string $search = ''): array
    {
        $clauses = ['1 = 1'];
        $params = [];
        if ($departmentId !== null && $departmentId > 0) {
            $clauses[] = 'c.department_id = ?';
            $params[] = $departmentId;
        }
        if ($status !== '' && $status !== 'all') {
            $clauses[] = 'c.status = ?';
            $params[] = strtolower($status);
        }
        if ($search !== '') {
            $term = '%' . $search . '%';
            $clauses[] = '(c.name LIKE ? OR c.target_audience LIKE ?)';
            $params[] = $term;
            $params[] = $term;
        }

        $sql = 'SELECT c.*, d.name AS department_name
                FROM `campaigns` c INNER JOIN `departments` d ON d.id = c.department_id
                WHERE ' . implode(' AND ', $clauses) . '
                ORDER BY c.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $data
     * @param list<int> $leadIds
     */
    public function createWithContacts(array $data, array $leadIds): int
    {
        $now = Clock::utcNow();
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $leadIds), static fn (int $x): bool => $x > 0)));
        $total = count($cleanIds);

        $stmt = $this->pdo->prepare(
            'INSERT INTO `campaigns` (`department_id`, `name`, `source_channel`, `status`, `target_audience`, `outbound_provider`, `vozon_agent_id`, `daily_limit`, `concurrency`, `window_start`, `window_end`, `retry_attempts`, `retry_delay_hours`, `first_message_mode`, `detect_voicemail`, `total_contacts`, `contacted_count`, `successful_count`, `failed_count`, `pending_count`, `created_by`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0, 0, 0, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $data['department_id'],
            (string) $data['name'],
            (string) $data['source_channel'],
            'draft',
            (string) $data['target_audience'],
            'vozon',
            (string) ($data['vozon_agent_id'] ?? ''),
            max(1, (int) ($data['daily_limit'] ?? 250)),
            max(1, min(50, (int) ($data['concurrency'] ?? 3))),
            (string) ($data['window_start'] ?? '09:00'),
            (string) ($data['window_end'] ?? '18:00'),
            max(1, min(10, (int) ($data['retry_attempts'] ?? 1))),
            max(1, min(720, (int) ($data['retry_delay_hours'] ?? 24))),
            (string) ($data['first_message_mode'] ?? 'model-generated'),
            !empty($data['detect_voicemail']) ? 1 : 0,
            $total,
            $total,
            $data['created_by'] ?? null,
            $now,
            $now,
        ]);

        $campaignId = (int) $this->pdo->lastInsertId();
        $ccStmt = $this->pdo->prepare(
            "INSERT INTO `campaign_contacts` (`campaign_id`, `lead_id`, `status`, `attempts`, `created_at`, `updated_at`) VALUES (?, ?, 'pending', 0, ?, ?)"
        );
        foreach ($cleanIds as $lid) {
            $ccStmt->execute([$campaignId, $lid, $now, $now]);
        }

        return $campaignId;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function contactsForCampaign(int $campaignId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT cc.*, l.name, l.phone_e164, l.email, l.city
             FROM `campaign_contacts` cc
             INNER JOIN `leads` l ON l.id = cc.lead_id AND l.deleted_at IS NULL
             WHERE cc.campaign_id = ?
             ORDER BY cc.id ASC
             LIMIT ?'
        );
        $stmt->bindValue(1, $campaignId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function updateDetails(int $id, string $name, string $audience, int $dailyLimit, int $concurrency, ?int $departmentId = null): bool
    {
        $sql = 'UPDATE `campaigns` SET `name` = ?, `target_audience` = ?, `daily_limit` = ?, `concurrency` = ?, `updated_at` = ? WHERE `id` = ?'
            . ($departmentId ? ' AND `department_id` = ?' : '');
        $params = [$name, $audience, max(1, $dailyLimit), max(1, min(50, $concurrency)), Clock::utcNow(), $id];
        if ($departmentId) {
            $params[] = $departmentId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function updateStatusAndAgent(int $id, string $status, ?string $agentId = null, ?string $scheduledAtUtc = null, ?string $agentName = null): void
    {
        if ($agentId !== null) {
            $stmt = $this->pdo->prepare('UPDATE `campaigns` SET `status` = ?, `vozon_agent_id` = ?, `vozon_agent_name` = ?, `scheduled_at` = ?, `updated_at` = ? WHERE `id` = ?');
            $stmt->execute([$status, $agentId, $agentName ?? '', $scheduledAtUtc, Clock::utcNow(), $id]);
        } else {
            $stmt = $this->pdo->prepare('UPDATE `campaigns` SET `status` = ?, `scheduled_at` = ?, `updated_at` = ? WHERE `id` = ?');
            $stmt->execute([$status, $scheduledAtUtc, Clock::utcNow(), $id]);
        }
    }

    public function delete(int $id, ?int $departmentId = null): bool
    {
        $sql = 'DELETE FROM `campaigns` WHERE `id` = ?' . ($departmentId ? ' AND `department_id` = ?' : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($departmentId ? [$id, $departmentId] : [$id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function dueScheduledCampaigns(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `campaigns` WHERE `status` = 'scheduled' AND `scheduled_at` IS NOT NULL AND `scheduled_at` <= ? ORDER BY `id` ASC"
        );
        $stmt->execute([Clock::utcNow()]);
        return $stmt->fetchAll();
    }

    public function refreshAggregates(int $campaignId): void
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN `status` IN ('accepted', 'completed', 'failed') THEN 1 ELSE 0 END) AS contacted,
                    SUM(CASE WHEN `status` IN ('accepted', 'completed') THEN 1 ELSE 0 END) AS successful,
                    SUM(CASE WHEN `status` = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN `status` IN ('pending', 'queued', 'sending', 'accepted', 'retry_wait') THEN 1 ELSE 0 END) AS pending
             FROM `campaign_contacts` WHERE `campaign_id` = ?"
        );
        $stmt->execute([$campaignId]);
        $row = $stmt->fetch() ?: [];

        $total = (int) ($row['total'] ?? 0);
        $contacted = (int) ($row['contacted'] ?? 0);
        $successful = (int) ($row['successful'] ?? 0);
        $failed = (int) ($row['failed'] ?? 0);
        $pending = (int) ($row['pending'] ?? 0);

        $campStmt = $this->pdo->prepare('SELECT `status` FROM `campaigns` WHERE `id` = ?');
        $campStmt->execute([$campaignId]);
        $currStatus = (string) $campStmt->fetchColumn();
        $nextStatus = ($currStatus === 'active' && $total > 0 && $pending === 0) ? 'completed' : $currStatus;

        $upd = $this->pdo->prepare(
            'UPDATE `campaigns` SET `total_contacts` = ?, `contacted_count` = ?, `successful_count` = ?, `failed_count` = ?, `pending_count` = ?, `status` = ?, `updated_at` = ? WHERE `id` = ?'
        );
        $upd->execute([$total, $contacted, $successful, $failed, $pending, $nextStatus, Clock::utcNow(), $campaignId]);
    }
}
