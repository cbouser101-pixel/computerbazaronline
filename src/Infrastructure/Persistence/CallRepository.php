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
            $newTx = trim((string) ($data['transcription'] ?? ''));
            $oldTx = trim((string) ($existing['transcription'] ?? ''));
            $txChanged = $newTx !== '' && $newTx !== $oldTx;
            $resetAiSql = $txChanged
                ? ", `ai_analysis_status` = 'pending', `ai_analysis_locked_until` = NULL, `ai_analysis_error` = NULL"
                : '';
            $stmt = $this->pdo->prepare(
                'UPDATE `calls` SET `lead_id` = ?, `department_id` = COALESCE(?, `department_id`), `campaign_id` = COALESCE(?, `campaign_id`),
                 `agent_id` = ?, `agent_name` = ?, `from_number` = ?, `to_number` = ?, `direction` = ?, `status` = ?, `duration_sec` = ?,
                 `recording_url` = COALESCE(?, `recording_url`), `transcription` = COALESCE(?, `transcription`), `analysis_json` = ?, `started_at` = ?, `updated_at` = ?' . $resetAiSql . '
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
             FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id
             LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10) $whereSql"
        );
        $sumStmt->execute($params);
        $sumRow = $sumStmt->fetch() ?: [];

        $offset = max(0, ($page - 1) * $perPage);
        $listStmt = $this->pdo->prepare(
            "SELECT c.*, d.name AS department_name
             FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id
             LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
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
            'SELECT c.agent_id, MAX(c.agent_name) AS agent_name FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id WHERE ' . implode(' AND ', $scopeClauses) . ' GROUP BY c.agent_id ORDER BY agent_name ASC'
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
            "SELECT c.*, d.name AS department_name FROM `calls` c LEFT JOIN `departments` d ON d.id = c.department_id
             LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
             $whereSql ORDER BY c.started_at DESC, c.id DESC LIMIT ?"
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

    /** Save an operator-reviewed outcome against the actual call record. */
    public function saveManualOutcome(int $callId, string $outcome): ?array
    {
        $allowed = ['Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interview Interested', 'Not Interested', 'Wrong Number'];
        if (!in_array($outcome, $allowed, true)) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM `calls` WHERE `id` = ? AND `deleted_at` IS NULL LIMIT 1');
        $stmt->execute([$callId]);
        $call = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$call) {
            return null;
        }
        $log = $this->pdo->prepare('SELECT `id` FROM `call_logs` WHERE `call_id` = ? ORDER BY `id` DESC LIMIT 1');
        $log->execute([$callId]);
        $logId = $log->fetchColumn();
        if ($logId) {
            $this->pdo->prepare('UPDATE `call_logs` SET `lead_id` = ?, `status_assigned` = ? WHERE `id` = ?')
                ->execute([$call['lead_id'], $outcome, (int) $logId]);
        } else {
            $this->pdo->prepare('INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `recording_url`, `transcript`, `called_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
                ->execute([$call['lead_id'], $callId, $call['provider_call_id'], $call['duration_sec'], $outcome, $call['recording_url'], $call['transcription'], $call['started_at']]);
        }
        return $call;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function recentWithLeads(?int $departmentId = null, int $limit = 20, array $filters = [], int $offset = 0): array
    {
        $scope = $this->buildRecentCallsScope($departmentId, $filters);
        if ($scope === null) {
            return [];
        }
        $whereSql = 'WHERE ' . implode(' AND ', $scope['clauses']);
        $orderBy = match ((string) ($filters['sort'] ?? 'latest_call')) {
            'id_desc' => 'c.id DESC',
            'id_asc' => 'c.id ASC',
            'name_asc' => 'l.name ASC, c.started_at DESC, c.id DESC',
            'duration_desc' => 'c.duration_sec DESC, c.started_at DESC, c.id DESC',
            default => 'c.started_at DESC, c.id DESC',
        };
        $sql = "SELECT c.*, d.name AS department_name,
                       l.name AS lead_name, l.phone_e164 AS lead_phone_e164, l.source AS lead_source, l.call_status AS lead_call_status, l.city AS lead_city,
                       l.department_id AS lead_department_id, l.do_not_call AS lead_do_not_call,
                       EXISTS (SELECT 1 FROM `interviews` i WHERE i.lead_id = l.id) AS lead_has_interview,
                       (SELECT cl.status_assigned FROM `call_logs` cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1) AS outcome_stage
                FROM `calls` c
                LEFT JOIN `departments` d ON d.id = c.department_id
                LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                    AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
                $whereSql
                ORDER BY $orderBy LIMIT ? OFFSET ?";

        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($scope['params'] as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue($idx, max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * Count the same filtered call log rows returned by recentWithLeads().
     * @param array<string, mixed> $filters
     */
    public function countRecentWithLeads(?int $departmentId = null, array $filters = [], bool $uniqueLeads = false): int
    {
        $scope = $this->buildRecentCallsScope($departmentId, $filters);
        if ($scope === null) {
            return 0;
        }
        $countExpression = $uniqueLeads ? 'COUNT(DISTINCT c.lead_id)' : 'COUNT(*)';
        $stmt = $this->pdo->prepare(
            "SELECT $countExpression FROM `calls` c LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
             AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
             WHERE " . implode(' AND ', $scope['clauses'])
        );
        $stmt->execute($scope['params']);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Lightweight distinct lead_id lookup without fetching call transcript/payload columns.
     * @param array<string, mixed> $filters
     * @return list<int>
     */
    public function leadIdsForRecentCalls(?int $departmentId = null, array $filters = []): array
    {
        $scope = $this->buildRecentCallsScope($departmentId, $filters);
        if ($scope === null) {
            return [];
        }
        $clauses = $scope['clauses'];
        $clauses[] = 'c.lead_id IS NOT NULL';
        $clauses[] = 'c.lead_id > 0';
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT c.lead_id FROM `calls` c LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
             AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
             WHERE " . implode(' AND ', $clauses)
        );
        $stmt->execute($scope['params']);
        return array_values(array_filter(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []), static fn (int $id): bool => $id > 0));
    }

    /** Counts actual call attempts in the same source, search, and date scope as the call list. */
    public function outcomeSummary(?int $departmentId, string $agentId = '', array $filters = []): array
    {
        if ($agentId !== '') {
            $filters['agent_id'] = $agentId;
        }
        unset($filters['outcome_stage'], $filters['stage'], $filters['outcome_stage_extra']);
        $scoped = $this->scopedOutcomeSummary($departmentId, $filters);

        $todayFilters = $filters;
        unset($todayFilters['date_preset'], $todayFilters['date_from'], $todayFilters['date_to'], $todayFilters['start_date'], $todayFilters['end_date']);
        [$todayCalls, $yesterdayCalls] = $this->todayYesterdayCallCounts($departmentId, $todayFilters);

        return [
            'total' => $scoped['total'],
            'today_calls' => $todayCalls,
            'yesterday_calls' => $yesterdayCalls,
            'answered' => $scoped['answered'],
            'Pending Call' => $scoped['Pending Call'],
            'Call Received' => $scoped['Call Received'],
            'Call Failed' => $scoped['Call Failed'],
            'Not Received' => $scoped['Not Received'],
            'Interview Interested' => $scoped['Interview Interested'],
            'Not Interested' => $scoped['Not Interested'],
            'Wrong Number' => $scoped['Wrong Number'],
            'interested_people' => $scoped['interested_people'],
        ];
    }

    /** Counts the exact selected call scope in one single SQL query. */
    public function scopedOutcomeSummary(?int $departmentId, array $filters): array
    {
        $empty = [
            'total' => 0,
            'answered' => 0,
            'Pending Call' => 0,
            'Call Received' => 0,
            'Call Failed' => 0,
            'Not Received' => 0,
            'Interview Interested' => 0,
            'Not Interested' => 0,
            'Wrong Number' => 0,
            'interested_people' => 0,
        ];
        $scope = $this->buildRecentCallsScope($departmentId, $filters);
        if ($scope === null) {
            return $empty;
        }
        $completed = "s.lstatus IN ('completed','ended','user-ended','agent-ended','success')";
        $noAnswer = "s.lstatus IN ('no-answer','not_answered','missed')";
        $failed = "s.lstatus IN ('failed','busy','cancelled','canceled','error')";
        $sql = "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN s.latest_outcome = 'Call Received' OR ($completed AND s.latest_outcome NOT IN ('Pending Call','Call Failed','Not Received')) THEN 1 ELSE 0 END) AS answered,
                    SUM(CASE WHEN s.latest_outcome = 'Pending Call' OR (NOT ($completed OR $noAnswer OR $failed) AND s.latest_outcome NOT IN ('Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')) THEN 1 ELSE 0 END) AS pending_call,
                    SUM(CASE WHEN s.latest_outcome = 'Call Received' OR ($completed AND s.latest_outcome NOT IN ('Pending Call','Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')) THEN 1 ELSE 0 END) AS call_received,
                    SUM(CASE WHEN s.latest_outcome = 'Call Failed' OR ($failed AND s.latest_outcome NOT IN ('Pending Call','Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')) THEN 1 ELSE 0 END) AS call_failed,
                    SUM(CASE WHEN s.latest_outcome = 'Not Received' OR ($noAnswer AND s.latest_outcome NOT IN ('Pending Call','Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')) THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN s.latest_outcome = 'Interview Interested' THEN 1 ELSE 0 END) AS interview_interested,
                    SUM(CASE WHEN s.latest_outcome = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN s.latest_outcome = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_number,
                    COUNT(DISTINCT CASE WHEN s.latest_outcome = 'Interview Interested' THEN s.lead_id ELSE NULL END) AS interested_people
                FROM (
                    SELECT c.lead_id, LOWER(c.status) AS lstatus,
                           COALESCE((SELECT cl.status_assigned FROM `call_logs` cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1), '') AS latest_outcome
                    FROM `calls` c
                    LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                        AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
                    WHERE " . implode(' AND ', $scope['clauses']) . "
                ) s";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($scope['params']);
        $row = $stmt->fetch() ?: [];
        return [
            'total' => (int) ($row['total'] ?? 0),
            'answered' => (int) ($row['answered'] ?? 0),
            'Pending Call' => (int) ($row['pending_call'] ?? 0),
            'Call Received' => (int) ($row['call_received'] ?? 0),
            'Call Failed' => (int) ($row['call_failed'] ?? 0),
            'Not Received' => (int) ($row['not_received'] ?? 0),
            'Interview Interested' => (int) ($row['interview_interested'] ?? 0),
            'Not Interested' => (int) ($row['not_interested'] ?? 0),
            'Wrong Number' => (int) ($row['wrong_number'] ?? 0),
            'interested_people' => (int) ($row['interested_people'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: int, 1: int}
     */
    private function todayYesterdayCallCounts(?int $departmentId, array $filters): array
    {
        $scope = $this->buildRecentCallsScope($departmentId, $filters);
        if ($scope === null) {
            return [0, 0];
        }
        [$todayStart, $todayEnd] = Clock::istDayRangeUtc();
        $yest = (new \DateTimeImmutable('-1 day', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        [$yestStart, $yestEnd] = Clock::istDayRangeUtc($yest);
        $sql = "SELECT
                    SUM(CASE WHEN c.started_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_calls,
                    SUM(CASE WHEN c.started_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS yesterday_calls
                FROM `calls` c
                LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                    AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10)
                WHERE " . implode(' AND ', $scope['clauses']);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$todayStart, $todayEnd, $yestStart, $yestEnd], $scope['params']));
        $row = $stmt->fetch() ?: [];
        return [(int) ($row['today_calls'] ?? 0), (int) ($row['yesterday_calls'] ?? 0)];
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{clauses: list<string>, params: list<mixed>}|null
     */
    private function buildRecentCallsScope(?int $departmentId, array $filters): ?array
    {
        $clauses = ['c.deleted_at IS NULL'];
        $params = [];
        if (array_key_exists('lead_ids', $filters)) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) $filters['lead_ids']), static fn (int $id): bool => $id > 0)));
            if ($ids === []) {
                return null;
            }
            $clauses[] = 'c.lead_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        if (!empty($filters['agent_id'])) {
            $clauses[] = 'c.agent_id = ?';
            $params[] = (string) $filters['agent_id'];
            if ($departmentId !== null && $departmentId > 0) {
                $clauses[] = '(c.department_id = ? OR c.department_id IS NULL)';
                $params[] = $departmentId;
            }
        } elseif ($departmentId !== null && $departmentId > 0) {
            $clauses[] = 'c.department_id = ?';
            $params[] = $departmentId;
        }
        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '') {
            $clauses[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($source);
        }
        $origin = trim((string) ($filters['origin'] ?? ''));
        if (in_array($origin, ['crm', 'api', 'manual', 'csv', 'vozon'], true)) {
            $clauses[] = 'EXISTS (SELECT 1 FROM `lead_origins` lo WHERE lo.lead_id = c.lead_id AND lo.origin = ?)';
            $params[] = $origin;
        }
        $stage = trim((string) ($filters['stage'] ?? ''));
        if ($stage !== '') {
            $clauses[] = '(l.department_stage = ? OR l.call_status = ?)';
            $params[] = $stage;
            $params[] = $stage;
        }
        $outcomeStage = trim((string) ($filters['outcome_stage'] ?? ''));
        if ($outcomeStage !== '') {
            $clauses[] = self::outcomeStageCondition($outcomeStage);
        }
        $extraOutcome = trim((string) ($filters['outcome_stage_extra'] ?? ''));
        if ($extraOutcome !== '') {
            $clauses[] = self::outcomeStageCondition($extraOutcome);
        }
        $q = trim((string) ($filters['q'] ?? ($filters['search'] ?? '')));
        if ($q !== '') {
            $term = '%' . $q . '%';
            $clauses[] = '(c.provider_call_id LIKE ? OR c.from_number LIKE ? OR c.to_number LIKE ? OR c.agent_name LIKE ? OR l.name LIKE ? OR l.city LIKE ? OR c.transcription LIKE ?)';
            array_push($params, $term, $term, $term, $term, $term, $term, $term);
        }
        if (!empty($filters['exclude_completed_interviews'])) {
            $clauses[] = "(c.lead_id IS NULL OR c.lead_id = 0 OR NOT EXISTS (SELECT 1 FROM `interviews` icomp WHERE icomp.lead_id = c.lead_id AND icomp.stage = 'Completed'))";
        }
        $datePreset = trim((string) ($filters['date_preset'] ?? ''));
        if ($datePreset === 'today') {
            [$s, $e] = Clock::istDayRangeUtc();
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $s, $e);
        } elseif ($datePreset === 'yesterday') {
            $yest = (new \DateTimeImmutable('-1 day', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            [$s, $e] = Clock::istDayRangeUtc($yest);
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $s, $e);
        } elseif (in_array($datePreset, ['7d', '30d'], true)) {
            $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Kolkata'));
            $days = $datePreset === '7d' ? 6 : 29;
            [$s] = Clock::istDayRangeUtc($today->modify('-' . $days . ' days')->format('Y-m-d'));
            [, $e] = Clock::istDayRangeUtc($today->format('Y-m-d'));
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $s, $e);
        }
        $dateFrom = trim((string) ($filters['date_from'] ?? ($filters['start_date'] ?? '')));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            [$s] = Clock::istDayRangeUtc($dateFrom);
            $clauses[] = 'c.started_at >= ?';
            $params[] = $s;
        }
        $dateTo = trim((string) ($filters['date_to'] ?? ($filters['end_date'] ?? '')));
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            [, $e] = Clock::istDayRangeUtc($dateTo);
            $clauses[] = 'c.started_at <= ?';
            $params[] = $e;
        }
        return ['clauses' => $clauses, 'params' => $params];
    }

    /** @param array<string, mixed> $filters
     *  @return array<string, int>
     */
    public function dailyCountsForMonth(?int $departmentId, string $agentId, string $ym, array $filters = []): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = substr(Clock::istTodayDate(), 0, 7);
        }
        $firstDay = $ym . '-01';
        $lastDay = (new \DateTimeImmutable($firstDay, new \DateTimeZone('Asia/Kolkata')))->format('Y-m-t');
        [$startUtc, $endUtc] = Clock::istRangeUtc($firstDay, $lastDay);
        $where = ['c.deleted_at IS NULL', 'c.started_at BETWEEN ? AND ?'];
        $params = [$startUtc, $endUtc];
        if ($departmentId !== null && $departmentId > 0) {
            $where[] = 'c.department_id = ?';
            $params[] = $departmentId;
        }
        if ($agentId !== '') {
            $where[] = 'c.agent_id = ?';
            $params[] = $agentId;
        }
        if (!empty($filters['source'])) {
            $where[] = 'l.source = ?';
            $params[] = (string) $filters['source'];
        }
        $outcomeStage = trim((string) ($filters['outcome_stage'] ?? ''));
        if ($outcomeStage !== '') {
            $where[] = self::outcomeStageCondition($outcomeStage);
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $term = '%' . $q . '%';
            $where[] = '(c.provider_call_id LIKE ? OR c.from_number LIKE ? OR c.to_number LIKE ? OR c.agent_name LIKE ? OR l.name LIKE ? OR l.city LIKE ? OR c.transcription LIKE ?)';
            array_push($params, $term, $term, $term, $term, $term, $term, $term);
        }
        $stmt = $this->pdo->prepare(
            'SELECT c.started_at FROM `calls` c LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL '
            . "AND SUBSTR(l.phone_e164, -10) = SUBSTR(CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END, -10) "
            . 'WHERE ' . implode(' AND ', $where)
        );
        $stmt->execute($params);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $startedAt) {
            $day = Clock::formatUtcToIst((string) $startedAt, 'Y-m-d');
            $counts[$day] = ($counts[$day] ?? 0) + 1;
        }
        return $counts;
    }

    public static function outcomeStageCondition(string $stage, string $alias = 'c'): string
    {
        $completed = "LOWER({$alias}.status) IN ('completed','ended','user-ended','agent-ended','success')";
        $noAnswer = "LOWER({$alias}.status) IN ('no-answer','not_answered','missed')";
        $failed = "LOWER({$alias}.status) IN ('failed','busy','cancelled','canceled','error')";
        $latestOutcome = "COALESCE((SELECT cl.status_assigned FROM `call_logs` cl WHERE cl.call_id = {$alias}.id ORDER BY cl.id DESC LIMIT 1), '')";
        $manualBaseOverride = "$latestOutcome IN ('Pending Call','Call Received','Call Failed','Not Received')";
        return match ($stage) {
            'Call Received' => "($latestOutcome = 'Call Received' OR ($completed AND $latestOutcome NOT IN ('Pending Call','Call Failed','Not Received')))",
            'Call Received Only' => "($latestOutcome = 'Call Received' OR ($completed AND $latestOutcome NOT IN ('Pending Call','Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')))",
            'Not Received' => "($latestOutcome = 'Not Received' OR ($noAnswer AND NOT $manualBaseOverride AND $latestOutcome NOT IN ('Wrong Number','Interview Interested','Not Interested')))",
            'Call Failed' => "($latestOutcome = 'Call Failed' OR ($failed AND $latestOutcome NOT IN ('Pending Call','Call Received','Not Received','Wrong Number','Interview Interested','Not Interested')))",
            'Pending Call' => "($latestOutcome = 'Pending Call' OR (NOT ($completed OR $noAnswer OR $failed) AND $latestOutcome NOT IN ('Call Received','Call Failed','Not Received','Wrong Number','Interview Interested','Not Interested')))",
            'Interview Interested', 'Not Interested', 'Wrong Number' => "$latestOutcome = '" . $stage . "'",
            default => '1 = 0',
        };
    }

    public function countForDepartment(int $departmentId, string $agentId = ''): int
    {
        $sql = 'SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL AND `department_id` = ?';
        $params = [$departmentId];
        if (trim($agentId) !== '') {
            $sql .= ' AND `agent_id` = ?';
            $params[] = trim($agentId);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    public function latestStartedAt(?int $departmentId, string $agentId = ''): ?string
    {
        $where = ['deleted_at IS NULL'];
        $params = [];
        if ($departmentId !== null && $departmentId > 0) {
            $where[] = 'department_id = ?';
            $params[] = $departmentId;
        }
        if ($agentId !== '') {
            $where[] = 'agent_id = ?';
            $params[] = $agentId;
        }
        $stmt = $this->pdo->prepare('SELECT MAX(started_at) FROM `calls` WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        $latest = $stmt->fetchColumn();
        return is_string($latest) && $latest !== '' ? $latest : null;
    }

    /** @param list<int> $leadIds
     *  @return array<int, list<array<string, mixed>>>
     */
    public function historyForLeads(array $leadIds, int $departmentId, string $agentId = ''): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $leadIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT c.* FROM `calls` c WHERE c.deleted_at IS NULL AND c.lead_id IN ($placeholders)";
        $params = $ids;
        if ($departmentId > 0) {
            $sql .= ' AND c.department_id = ?';
            $params[] = $departmentId;
        }
        if (trim($agentId) !== '') {
            $sql .= ' AND c.agent_id = ?';
            $params[] = trim($agentId);
        }
        $sql .= ' ORDER BY c.started_at DESC, c.id DESC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $grouped = [];
        foreach ($stmt->fetchAll() as $call) {
            $grouped[(int) $call['lead_id']][] = $call;
        }
        return $grouped;
    }

    public function hasActiveForLead(int $leadId): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM `calls` WHERE `lead_id` = ? AND `deleted_at` IS NULL AND LOWER(`status`) IN ('queued','initiated','ringing','in-progress','in_progress','ongoing','live','started','connecting','connected','answered','dialing','calling','active','pending') LIMIT 1");
        $stmt->execute([$leadId]);
        return $stmt->fetchColumn() !== false;
    }

    public function countActiveForAgent(string $agentId, int $staleMinutes = 5): int
    {
        $agentId = trim($agentId);
        if ($agentId === '') {
            return 0;
        }
        $now = Clock::utcNow();
        $cutoff = Clock::utcAfterSeconds(-max(1, $staleMinutes) * 60);
        $activeSql = "'queued','ringing','in-progress','in_progress','ongoing','live','started','initiated','connecting','connected','answered','dialing','calling','active','pending'";

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `calls`
             WHERE `agent_id` = ? AND `deleted_at` IS NULL
               AND LOWER(`status`) IN ({$activeSql})
               AND COALESCE(NULLIF(`updated_at`, ''), `started_at`) >= ?"
        );
        $stmt->execute([$agentId, $cutoff]);
        $activeCalls = (int) $stmt->fetchColumn();

        $jobStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `outbound_call_jobs` j
             INNER JOIN `departments` d ON d.id = j.department_id
             LEFT JOIN `campaigns` c ON c.id = j.campaign_id
             WHERE j.status = 'sending'
               AND j.locked_until IS NOT NULL AND j.locked_until >= ?
               AND COALESCE(NULLIF(c.vozon_agent_id, ''), d.vozon_agent_id) = ?"
        );
        $jobStmt->execute([$now, $agentId]);
        return $activeCalls + (int) $jobStmt->fetchColumn();
    }

    public function countActiveWorkspace(int $staleMinutes = 5): int
    {
        $now = Clock::utcNow();
        $cutoff = Clock::utcAfterSeconds(-max(1, $staleMinutes) * 60);
        $activeSql = "'queued','ringing','in-progress','in_progress','ongoing','live','started','initiated','connecting','connected','answered','dialing','calling','active','pending'";

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `calls`
             WHERE `deleted_at` IS NULL
               AND LOWER(`status`) IN ({$activeSql})
               AND COALESCE(NULLIF(`updated_at`, ''), `started_at`) >= ?"
        );
        $stmt->execute([$cutoff]);
        $activeCalls = (int) $stmt->fetchColumn();

        $jobStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `outbound_call_jobs`
             WHERE `status` = 'sending' AND `locked_until` IS NOT NULL AND `locked_until` >= ?"
        );
        $jobStmt->execute([$now]);
        return $activeCalls + (int) $jobStmt->fetchColumn();
    }

    public function countRecentOutboundForLead(int $leadId, int $withinSeconds = 3600): int
    {
        $cutoff = Clock::utcAfterSeconds(-max(60, $withinSeconds));
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `calls`
             WHERE `lead_id` = ? AND `deleted_at` IS NULL
               AND `direction` = 'outbound'
               AND COALESCE(NULLIF(`started_at`, ''), `created_at`) >= ?"
        );
        $stmt->execute([$leadId, $cutoff]);
        return (int) $stmt->fetchColumn();
    }

    public function hasActiveForPhone(string $phoneE164, ?int $departmentId = null): bool
    {
        $key = self::phoneLookupKey($phoneE164);
        if ($key === '') {
            return false;
        }
        $cutoff = Clock::utcAfterSeconds(-300);
        $activeSql = "'queued','ringing','in-progress','in_progress','ongoing','live','started','initiated','connecting','connected','answered','dialing','calling','active','pending'";
        $deptWhere = ($departmentId !== null && $departmentId > 0) ? ' AND `department_id` = ?' : '';
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `calls`
             WHERE `deleted_at` IS NULL{$deptWhere}
               AND LOWER(`status`) IN ({$activeSql})
               AND COALESCE(NULLIF(`updated_at`, ''), `started_at`) >= ?
               AND (`to_number` LIKE ? OR `from_number` LIKE ?)
             LIMIT 1"
        );
        $like = '%' . $key;
        $params = ($departmentId !== null && $departmentId > 0)
            ? [$departmentId, $cutoff, $like, $like]
            : [$cutoff, $like, $like];
        $stmt->execute($params);
        return $stmt->fetchColumn() !== false;
    }

    public function countRecentOutboundForPhone(string $phoneE164, int $departmentId, int $withinSeconds = 21600): int
    {
        $key = self::phoneLookupKey($phoneE164);
        if ($key === '') {
            return 0;
        }
        $cutoff = Clock::utcAfterSeconds(-max(60, $withinSeconds));
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `calls`
             WHERE `deleted_at` IS NULL
               AND `department_id` = ?
               AND `direction` = 'outbound'
               AND `to_number` LIKE ?
               AND COALESCE(NULLIF(`started_at`, ''), `created_at`) >= ?"
        );
        $stmt->execute([$departmentId, '%' . $key, $cutoff]);
        return (int) $stmt->fetchColumn();
    }

    public function hasAnsweredCallForPhone(string $phoneE164, int $departmentId, int $withinSeconds = 43200): bool
    {
        $key = self::phoneLookupKey($phoneE164);
        if ($key === '') {
            return false;
        }
        $cutoff = Clock::utcAfterSeconds(-max(60, $withinSeconds));
        $stmt = $this->pdo->prepare(
            "SELECT 1 FROM `calls`
             WHERE `deleted_at` IS NULL
               AND `department_id` = ?
               AND `to_number` LIKE ?
               AND `duration_sec` > 0
               AND LOWER(`status`) IN ('completed', 'ended', 'user-ended', 'agent-ended', 'success')
               AND COALESCE(NULLIF(`started_at`, ''), `created_at`) >= ?
             LIMIT 1"
        );
        $stmt->execute([$departmentId, '%' . $key, $cutoff]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Normalize a phone number to a lookup key (last 10 digits when >= 10 digits, else all digits).
     */
    public static function phoneLookupKey(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if ($digits === '') {
            return '';
        }
        return strlen($digits) >= 10 ? substr($digits, -10) : $digits;
    }

    /**
     * Count total non-deleted calls per normalized phone number.
     *
     * @param list<string> $phones
     * @return array<string, int> Map of phoneLookupKey => total call count
     */
    public function countByPhones(array $phones, ?int $departmentId = null): array
    {
        $keys = [];
        foreach ($phones as $phone) {
            $k = self::phoneLookupKey((string) $phone);
            if ($k !== '') {
                $keys[$k] = true;
            }
        }
        if ($keys === []) {
            return [];
        }

        $contactExpr = "CASE WHEN LOWER(direction) = 'inbound' THEN COALESCE(NULLIF(from_number, ''), to_number) ELSE COALESCE(NULLIF(to_number, ''), from_number) END";
        $digitsExpr = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE($contactExpr, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '')";
        $keyExpr = "CASE WHEN LENGTH($digitsExpr) >= 10 THEN SUBSTR($digitsExpr, -10) ELSE $digitsExpr END";

        $deptWhere = ($departmentId !== null && $departmentId > 0) ? ' AND `department_id` = ?' : '';
        $counts = [];
        foreach (array_chunk(array_keys($keys), 250) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->pdo->prepare(
                "SELECT $keyExpr AS phone_key, COUNT(*) AS cnt
                 FROM `calls`
                 WHERE `deleted_at` IS NULL{$deptWhere}
                   AND $keyExpr IN ($placeholders)
                 GROUP BY phone_key"
            );
            $params = ($departmentId !== null && $departmentId > 0) ? array_merge([$departmentId], $chunk) : $chunk;
            $stmt->execute($params);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $pk = (string) ($row['phone_key'] ?? '');
                if ($pk !== '') {
                    $counts[$pk] = (int) ($row['cnt'] ?? 0);
                }
            }
        }
        return $counts;
    }

    /**
     * @return list<string>
     */
    public function activeProviderCallIds(int $limit = 100): array
    {
        $placeholders = implode(',', array_fill(0, count(\LeadOps\Domain\Call\CallClassifier::ACTIVE_STATUSES), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `provider_call_id` FROM `calls`
             WHERE `deleted_at` IS NULL AND LOWER(`status`) IN ($placeholders)
             ORDER BY `id` DESC LIMIT ?"
        );
        $idx = 1;
        foreach (\LeadOps\Domain\Call\CallClassifier::ACTIVE_STATUSES as $st) {
            $stmt->bindValue($idx++, $st);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * @return list<string>
     */
    public function activeProviderCallIdsOlderThan(int $minAgeSeconds = 15, int $limit = 20): array
    {
        $cutoff = Clock::utcAfterSeconds(-max(0, $minAgeSeconds));
        $placeholders = implode(',', array_fill(0, count(\LeadOps\Domain\Call\CallClassifier::ACTIVE_STATUSES), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `provider_call_id` FROM `calls`
             WHERE `deleted_at` IS NULL
               AND `provider_call_id` <> ''
               AND LOWER(`status`) IN ($placeholders)
               AND COALESCE(NULLIF(`updated_at`, ''), `started_at`) <= ?
             ORDER BY `id` ASC LIMIT ?"
        );
        $idx = 1;
        foreach (\LeadOps\Domain\Call\CallClassifier::ACTIVE_STATUSES as $st) {
            $stmt->bindValue($idx++, $st);
        }
        $stmt->bindValue($idx++, $cutoff);
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Lightweight activity signature for instant live UI change detection.
     *
     * @return array{version: string, total_calls: int, active_calls: int, latest_started_at: string, latest_updated_at: string}
     */
    public function liveActivitySignature(?int $departmentId = null, string $agentId = ''): array
    {
        $where = ['`deleted_at` IS NULL'];
        $params = [];
        if ($departmentId !== null && $departmentId > 0) {
            $where[] = '`department_id` = ?';
            $params[] = $departmentId;
        }
        if ($agentId !== '') {
            $where[] = '`agent_id` = ?';
            $params[] = $agentId;
        }
        $activeList = implode("','", \LeadOps\Domain\Call\CallClassifier::ACTIVE_STATUSES);
        $sql = "SELECT COUNT(*) AS total_calls,
                       COALESCE(MAX(`id`), 0) AS max_id,
                       COALESCE(MAX(`updated_at`), '') AS max_updated_at,
                       COALESCE(MAX(`started_at`), '') AS max_started_at,
                       SUM(CASE WHEN LOWER(`status`) IN ('{$activeList}') THEN 1 ELSE 0 END) AS active_calls
                FROM `calls`
                WHERE " . implode(' AND ', $where);
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $total = (int) ($row['total_calls'] ?? 0);
        $maxId = (int) ($row['max_id'] ?? 0);
        $maxUpd = (string) ($row['max_updated_at'] ?? '');
        $maxStart = (string) ($row['max_started_at'] ?? '');
        $active = (int) ($row['active_calls'] ?? 0);
        return [
            'version' => $total . ':' . $maxId . ':' . $maxUpd . ':' . $active,
            'total_calls' => $total,
            'active_calls' => $active,
            'latest_started_at' => $maxStart,
            'latest_updated_at' => $maxUpd,
        ];
    }

    /**
     * Distinct lead sources for calls in a department scope.
     *
     * @return list<string>
     */
    public function distinctSourcesForDepartment(int $departmentId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT l.source
             FROM `calls` c
             INNER JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
             WHERE c.deleted_at IS NULL AND c.department_id = ? AND l.source <> ''
             ORDER BY l.source ASC"
        );
        $stmt->execute([$departmentId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Distinct Vozon agents recorded for a department (for filter dropdowns).
     *
     * @return list<array{agent_id: string, agent_name: string}>
     */
    public function distinctAgentsForScope(?int $departmentId = null): array
    {
        $where = ['`deleted_at` IS NULL', "`agent_id` != ''"];
        $params = [];
        if ($departmentId !== null && $departmentId > 0) {
            $where[] = '`department_id` = ?';
            $params[] = $departmentId;
        }
        $stmt = $this->pdo->prepare(
            'SELECT `agent_id`, MAX(`agent_name`) AS agent_name FROM `calls` WHERE '
            . implode(' AND ', $where)
            . ' GROUP BY `agent_id` ORDER BY agent_name ASC'
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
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
        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '') {
            $clauses[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($source);
        }
        $origin = trim((string) ($filters['origin'] ?? ''));
        if (in_array($origin, ['crm', 'api', 'manual', 'csv', 'vozon'], true)) {
            $clauses[] = 'EXISTS (SELECT 1 FROM `lead_origins` lo WHERE lo.lead_id = c.lead_id AND lo.origin = ?)';
            $params[] = $origin;
        }
        $outcomeStage = trim((string) ($filters['outcome_stage'] ?? ''));
        if ($outcomeStage !== '') {
            $clauses[] = self::outcomeStageCondition($outcomeStage);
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
        $datePreset = trim((string) ($filters['date_preset'] ?? ''));
        if ($datePreset === 'today') {
            [$startUtc, $endUtc] = Clock::istDayRangeUtc();
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $startUtc, $endUtc);
        } elseif ($datePreset === 'yesterday') {
            $yesterday = (new \DateTimeImmutable('yesterday', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            [$startUtc, $endUtc] = Clock::istDayRangeUtc($yesterday);
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $startUtc, $endUtc);
        } elseif (in_array($datePreset, ['7d', '30d'], true)) {
            $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Kolkata'));
            $days = $datePreset === '7d' ? 6 : 29;
            [$startUtc] = Clock::istDayRangeUtc($today->modify('-' . $days . ' days')->format('Y-m-d'));
            [, $endUtc] = Clock::istDayRangeUtc($today->format('Y-m-d'));
            $clauses[] = 'c.started_at BETWEEN ? AND ?';
            array_push($params, $startUtc, $endUtc);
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
