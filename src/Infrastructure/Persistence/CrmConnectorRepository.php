<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Core\Crypto;
use PDO;

final class CrmConnectorRepository
{
    private PDO $pdo;
    private Crypto $crypto;

    public function __construct(PDO $pdo, Crypto $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $sql = 'SELECT c.*, d.name AS department_name, d.slug AS department_slug
                FROM `crm_connectors` c
                INNER JOIN `departments` d ON d.id = c.department_id
                ORDER BY c.department_id ASC, c.id DESC';
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, d.name AS department_name, d.slug AS department_slug
             FROM `crm_connectors` c
             INNER JOIN `departments` d ON d.id = c.department_id
             WHERE c.id = ?
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listDue(int $limit = 5): array
    {
        $now = Clock::utcNow();
        $limit = max(1, min(50, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT c.*, d.name AS department_name, d.slug AS department_slug
             FROM `crm_connectors` c
             INNER JOIN `departments` d ON d.id = c.department_id
             WHERE c.is_active = 1
               AND d.enabled = 1
               AND (c.next_sync_at IS NULL OR c.next_sync_at <= ?)
             ORDER BY COALESCE(c.next_sync_at, '1970-01-01 00:00:00') ASC, c.id ASC
             LIMIT {$limit}"
        );
        $stmt->execute([$now]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data, ?int $createdBy): int
    {
        $now = Clock::utcNow();
        $interval = max(1, min(1440, (int) ($data['sync_interval_minutes'] ?? 15)));
        $authType = (string) ($data['auth_type'] ?? 'none');
        $rawSecret = (string) ($data['auth_secret'] ?? '');
        $encryptedSecret = $this->encryptSecret($authType, $rawSecret);

        $stmt = $this->pdo->prepare(
            'INSERT INTO `crm_connectors`
             (`department_id`, `name`, `endpoint_url`, `http_method`, `auth_type`, `auth_header_name`,
              `auth_secret_encrypted`, `default_source`, `data_path`, `field_map_json`,
              `sync_interval_minutes`, `auto_call_enabled`, `is_active`, `last_sync_at`, `next_sync_at`,
              `last_status`, `last_error`, `last_fetched_count`, `last_created_count`,
              `created_by`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, ?, ?, ?, 0, 0, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $data['department_id'],
            (string) $data['name'],
            (string) $data['endpoint_url'],
            strtoupper((string) ($data['http_method'] ?? 'GET')) === 'POST' ? 'POST' : 'GET',
            $authType,
            (string) ($data['auth_header_name'] ?? 'X-API-Key'),
            $encryptedSecret,
            (string) ($data['default_source'] ?? 'Client CRM'),
            (string) ($data['data_path'] ?? ''),
            (string) ($data['field_map_json'] ?? '{}'),
            $interval,
            !empty($data['auto_call_enabled']) ? 1 : 0,
            !empty($data['is_active']) ? 1 : 0,
            $now,
            'idle',
            '',
            $createdBy,
            $now,
            $now,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function update(int $id, array $data): void
    {
        $existing = $this->findById($id);
        if ($existing === null) {
            return;
        }
        $now = Clock::utcNow();
        $interval = max(1, min(1440, (int) ($data['sync_interval_minutes'] ?? 15)));
        $authType = (string) ($data['auth_type'] ?? 'none');
        $rawSecret = (string) ($data['auth_secret'] ?? '');

        if ($authType === 'none') {
            $encryptedSecret = '';
        } elseif ($rawSecret !== '') {
            $encryptedSecret = $this->encryptSecret($authType, $rawSecret);
        } else {
            $encryptedSecret = (string) ($existing['auth_secret_encrypted'] ?? '');
        }

        $stmt = $this->pdo->prepare(
            'UPDATE `crm_connectors`
             SET `department_id` = ?, `name` = ?, `endpoint_url` = ?, `http_method` = ?,
                 `auth_type` = ?, `auth_header_name` = ?, `auth_secret_encrypted` = ?,
                 `default_source` = ?, `data_path` = ?, `field_map_json` = ?,
                 `sync_interval_minutes` = ?, `auto_call_enabled` = ?, `is_active` = ?, `updated_at` = ?
             WHERE `id` = ?'
        );
        $stmt->execute([
            (int) $data['department_id'],
            (string) $data['name'],
            (string) $data['endpoint_url'],
            strtoupper((string) ($data['http_method'] ?? 'GET')) === 'POST' ? 'POST' : 'GET',
            $authType,
            (string) ($data['auth_header_name'] ?? 'X-API-Key'),
            $encryptedSecret,
            (string) ($data['default_source'] ?? 'Client CRM'),
            (string) ($data['data_path'] ?? ''),
            (string) ($data['field_map_json'] ?? '{}'),
            $interval,
            !empty($data['auto_call_enabled']) ? 1 : 0,
            !empty($data['is_active']) ? 1 : 0,
            $now,
            $id,
        ]);
    }

    public function toggleActive(int $id, bool $active): void
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare('UPDATE `crm_connectors` SET `is_active` = ?, `next_sync_at` = ?, `updated_at` = ? WHERE `id` = ?');
        $stmt->execute([$active ? 1 : 0, $now, $now, $id]);
    }

    public function delete(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM `crm_connectors` WHERE `id` = ?');
        $stmt->execute([$id]);
    }

    /**
     * @param array<string, mixed> $connector
     */
    public function decryptSecret(array $connector): string
    {
        $stored = (string) ($connector['auth_secret_encrypted'] ?? '');
        if ($stored === '') {
            return '';
        }
        try {
            return $this->crypto->decrypt($stored);
        } catch (\Throwable $e) {
            return '';
        }
    }

    public function recordSyncResult(int $id, string $status, int $fetched, int $created, string $error, int $intervalMinutes): void
    {
        $now = Clock::utcNow();
        $next = gmdate('Y-m-d H:i:s', time() + max(60, $intervalMinutes * 60));
        $stmt = $this->pdo->prepare(
            'UPDATE `crm_connectors`
             SET `last_sync_at` = ?, `next_sync_at` = ?, `last_status` = ?, `last_error` = ?,
                 `last_fetched_count` = ?, `last_created_count` = ?, `updated_at` = ?
             WHERE `id` = ?'
        );
        $stmt->execute([
            $now,
            $next,
            $status,
            mb_substr($error, 0, 500),
            max(0, $fetched),
            max(0, $created),
            $now,
            $id,
        ]);
    }

    public function logSync(
        ?int $connectorId,
        ?int $departmentId,
        string $direction,
        string $triggerType,
        string $status,
        int $fetched,
        int $created,
        int $deduplicated,
        int $failed,
        string $message
    ): void {
        $stmt = $this->pdo->prepare(
            'INSERT INTO `crm_sync_logs`
             (`connector_id`, `department_id`, `direction`, `trigger_type`, `status`,
              `fetched_count`, `created_count`, `deduplicated_count`, `failed_count`, `message`, `created_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $connectorId,
            $departmentId,
            $direction,
            $triggerType,
            $status,
            max(0, $fetched),
            max(0, $created),
            max(0, $deduplicated),
            max(0, $failed),
            mb_substr($message, 0, 500),
            Clock::utcNow(),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentLogs(int $limit = 40): array
    {
        $limit = max(1, min(200, $limit));
        $sql = "SELECT l.*, d.name AS department_name, d.slug AS department_slug, c.name AS connector_name
                FROM `crm_sync_logs` l
                LEFT JOIN `departments` d ON d.id = l.department_id
                LEFT JOIN `crm_connectors` c ON c.id = l.connector_id
                ORDER BY l.id DESC
                LIMIT {$limit}";
        return $this->pdo->query($sql)->fetchAll();
    }

    /**
     * @return array{active_connectors: int, total_connectors: int, synced_created: int, push_created: int, recent_errors: int}
     */
    public function summaryStats(): array
    {
        $connRow = $this->pdo->query(
            'SELECT COUNT(*) AS total_c, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active_c FROM `crm_connectors`'
        )->fetch() ?: [];

        $logRow = $this->pdo->query(
            "SELECT
                SUM(CASE WHEN direction = 'pull' THEN created_count ELSE 0 END) AS pulled_created,
                SUM(CASE WHEN direction = 'push' THEN created_count ELSE 0 END) AS pushed_created,
                SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS err_count
             FROM `crm_sync_logs`"
        )->fetch() ?: [];

        return [
            'active_connectors' => (int) ($connRow['active_c'] ?? 0),
            'total_connectors' => (int) ($connRow['total_c'] ?? 0),
            'synced_created' => (int) ($logRow['pulled_created'] ?? 0),
            'push_created' => (int) ($logRow['pushed_created'] ?? 0),
            'recent_errors' => (int) ($logRow['err_count'] ?? 0),
        ];
    }

    private function encryptSecret(string $authType, string $rawSecret): string
    {
        if ($authType === 'none' || $rawSecret === '') {
            return '';
        }
        return $this->crypto->encrypt($rawSecret);
    }
}
