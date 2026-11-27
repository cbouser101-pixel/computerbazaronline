<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;

final class CallRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, d.name AS department_name FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id WHERE c.id = ? AND c.deleted_at IS NULL LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByProviderCallId(string $providerCallId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM `calls` WHERE `provider_call_id` = ? LIMIT 1');
        $stmt->execute([$providerCallId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function upsertByProviderCallId(array $data): int
    {
        $providerCallId = (string) $data['provider_call_id'];
        $existing = $this->findByProviderCallId($providerCallId);
        $now = Clock::utcNow();

        if ($existing) {
            $stmt = $this->pdo->prepare(
                'UPDATE `calls` SET `lead_id` = COALESCE(?, `lead_id`), `department_id` = COALESCE(?, `department_id`), `campaign_id` = COALESCE(?, `campaign_id`),
                 `agent_id` = ?, `agent_name` = ?, `from_number` = ?, `to_number` = ?, `direction` = ?, `status` = ?, `duration_sec` = ?,
                 `recording_url` = ?, `transcription` = ?, `analysis_json` = ?, `started_at` = ?, `updated_at` = ?
                 WHERE `id` = ?'
            );
            $stmt->execute([
                $data['lead_id'] ?? null,
                $data['department_id'] ?? null,
                $data['campaign_id'] ?? null,
                (string) ($data['agent_id'] ?? ''),
                (string) ($data['agent_name'] ?? ''),
                (string) ($data['from_number'] ?? ''),
                (string) ($data['to_number'] ?? ''),
                (string) ($data['direction'] ?? 'outbound'),
                (string) ($data['status'] ?? 'completed'),
                (int) ($data['duration_sec'] ?? 0),
                $data['recording_url'] ?? null,
                $data['transcription'] ?? null,
                $data['analysis_json'] ?? null,
                (string) ($data['started_at'] ?? $now),
                $now,
                (int) $existing['id'],
            ]);
            return (int) $existing['id'];
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO `calls` (`provider_call_id`, `lead_id`, `department_id`, `campaign_id`, `agent_id`, `agent_name`, `from_number`, `to_number`, `direction`, `status`, `duration_sec`, `recording_url`, `transcription`, `analysis_json`, `started_at`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $providerCallId,
            $data['lead_id'] ?? null,
            $data['department_id'] ?? null,
            $data['campaign_id'] ?? null,
            (string) ($data['agent_id'] ?? ''),
            (string) ($data['agent_name'] ?? ''),
            (string) ($data['from_number'] ?? ''),
            (string) ($data['to_number'] ?? ''),
            (string) ($data['direction'] ?? 'outbound'),
            (string) ($data['status'] ?? 'completed'),
            (int) ($data['duration_sec'] ?? 0),
            $data['recording_url'] ?? null,
            $data['transcription'] ?? null,
            $data['analysis_json'] ?? null,
            (string) ($data['started_at'] ?? $now),
            $now,
            $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, summary: array<string, int>, agents: list<array<string, mixed>>}
     */
    public function listFiltered(array $filters, int $page = 1, int $perPage = 15): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);

        $sumStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_calls,
                    SUM(CASE WHEN LOWER(c.status) IN ('completed', 'user-ended', 'agent-ended', 'ended', 'success') THEN 1 ELSE 0 END) AS done_calls,
                    AVG(CASE WHEN c.duration_sec > 0 THEN c.duration_sec ELSE NULL END) AS avg_dur,
                    SUM(CASE WHEN LOWER(c.direction) = 'inbound' THEN 1 ELSE 0 END) AS inbound_calls
             FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id $whereSql"
        );
        $sumStmt->execute($params);
        $sumRow = $sumStmt->fetch() ?: [];

        $offset = max(0, ($page - 1) * $perPage);
        $listStmt = $this->pdo->prepare(
            "SELECT c.*, d.name AS department_name
             FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id
             $whereSql
             ORDER BY c.started_at DESC, c.id DESC
             LIMIT ? OFFSET ?"
        );
        $idx = 1;
        foreach ($params as $p) {
            $listStmt->bindValue($idx++, $p);
        }
        $listStmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $listStmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $listStmt->execute();
        $rows = $listStmt->fetchAll();

        // Scope-filtered agents list
        $scopeClauses = ['c.deleted_at IS NULL', "c.agent_id != ''"];
        $scopeParams = [];
        if (!empty($filters['department_id'])) {
            $scopeClauses[] = 'c.department_id = ?';
            $scopeParams[] = (int) $filters['department_id'];
        } elseif (!empty($filters['group_key'])) {
            $scopeClauses[] = 'd.group_key = ?';
            $scopeParams[] = (string) $filters['group_key'];
        }
        $agStmt = $this->pdo->prepare(
            'SELECT DISTINCT c.agent_id, c.agent_name FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id WHERE ' . implode(' AND ', $scopeClauses) . ' ORDER BY c.agent_name ASC'
        );
        $agStmt->execute($scopeParams);

        return [
            'rows' => $rows,
            'total' => (int) ($sumRow['total_calls'] ?? 0),
            'summary' => [
                'total' => (int) ($sumRow['total_calls'] ?? 0),
                'done' => (int) ($sumRow['done_calls'] ?? 0),
                'avg_sec' => (int) round((float) ($sumRow['avg_dur'] ?? 0)),
                'inbound' => (int) ($sumRow['inbound_calls'] ?? 0),
            ],
            'agents' => $agStmt->fetchAll(),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function exportFiltered(array $filters, int $limit = 10000): array
    {
        [$whereSql, $params] = $this->buildWhere($filters);
        $stmt = $this->pdo->prepare(
            "SELECT c.*, d.name AS department_name FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id $whereSql ORDER BY c.started_at DESC, c.id DESC LIMIT ?"
        );
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function softDelete(int $callId, ?int $departmentId = null): bool
    {
        $sql = 'UPDATE `calls` SET `deleted_at` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL'
            . ($departmentId ? ' AND `department_id` = ?' : '');
        $stmt = $this->pdo->prepare($sql);
        $now = Clock::utcNow();
        $params = [$now, $now, $callId];
        if ($departmentId) {
            $params[] = $departmentId;
        }
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return list<string>
     */
    public function activeProviderCallIds(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT `provider_call_id` FROM `calls`
             WHERE `deleted_at` IS NULL AND LOWER(`status`) IN ('queued', 'ringing', 'in-progress', 'ongoing', 'live')
             ORDER BY `id` DESC LIMIT ?"
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildWhere(array $filters): array
    {
        $clauses = ['c.deleted_at IS NULL'];
        $params = [];

        if (!empty($filters['department_id'])) {
            $clauses[] = 'c.department_id = ?';
            $params[] = (int) $filters['department_id'];
        } elseif (!empty($filters['group_key'])) {
            $clauses[] = 'd.group_key = ?';
            $params[] = (string) $filters['group_key'];
        }
        if (!empty($filters['agent_id'])) {
            $clauses[] = 'c.agent_id = ?';
            $params[] = (string) $filters['agent_id'];
        }
        if (!empty($filters['status'])) {
            $clauses[] = 'LOWER(c.status) = LOWER(?)';
            $params[] = (string) $filters['status'];
        }
        if (!empty($filters['direction'])) {
            $clauses[] = 'LOWER(c.direction) = LOWER(?)';
            $params[] = (string) $filters['direction'];
        }
        if (!empty($filters['phone'])) {
            $term = '%' . (string) $filters['phone'] . '%';
            $clauses[] = '(c.from_number LIKE ? OR c.to_number LIKE ?)';
            $params[] = $term;
            $params[] = $term;
        }
        if (!empty($filters['start_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['start_date'])) {
            [$startUtc] = Clock::istDayRangeUtc((string) $filters['start_date']);
            $clauses[] = 'c.started_at >= ?';
            $params[] = $startUtc;
        }
        if (!empty($filters['end_date']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $filters['end_date'])) {
            [, $endUtc] = Clock::istDayRangeUtc((string) $filters['end_date']);
            $clauses[] = 'c.started_at <= ?';
            $params[] = $endUtc;
        }
        if (!empty($filters['search'])) {
            $term = '%' . (string) $filters['search'] . '%';
            $clauses[] = '(c.provider_call_id LIKE ? OR c.from_number LIKE ? OR c.to_number LIKE ? OR c.agent_name LIKE ? OR c.agent_id LIKE ?)';
            array_push($params, $term, $term, $term, $term, $term);
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }
}
