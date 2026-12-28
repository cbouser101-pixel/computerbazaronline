<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use PDO;

final class LeadRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** @return list<string> */
    public function sourcesForDepartment(int $departmentId): array
    {
        $win = $this->salesWindowSqlForDepartmentId($departmentId);
        $sql = "SELECT DISTINCT l.`source` FROM `leads` l WHERE l.`department_id` = ? AND l.`deleted_at` IS NULL
             AND l.`source` <> ''" . $win['sql'] . " ORDER BY l.`source`";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$departmentId], $win['params']));
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.*, d.name AS department_name, d.vozon_agent_id AS department_agent_id
             FROM `leads` l
             INNER JOIN `departments` d ON d.id = l.department_id
             WHERE l.id = ? AND l.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByExternalReference(int $apiKeyId, string $externalId, ?int $departmentId = null): ?array
    {
        if ($apiKeyId <= 0 || $externalId === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM `leads` WHERE `api_key_id` = ? AND `external_id` = ? AND `deleted_at` IS NULL' . ($departmentId !== null ? ' AND department_id = ?' : '') . ' LIMIT 1'
        );
        $stmt->execute($departmentId !== null ? [$apiKeyId, $externalId, $departmentId] : [$apiKeyId, $externalId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findByOriginKey(string $originKey): ?array
    {
        $stmt = $this->pdo->prepare('SELECT l.* FROM `lead_origins` o INNER JOIN `leads` l ON l.id = o.lead_id WHERE o.origin_key = ? AND l.deleted_at IS NULL LIMIT 1');
        $stmt->execute([$originKey]);
        return $stmt->fetch() ?: null;
    }

    public function findByOrderReference(int $departmentId, string $phone, string $orderId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM leads WHERE department_id=? AND phone_e164=? AND deleted_at IS NULL ORDER BY id DESC');
        $stmt->execute([$departmentId, $phone]);
        foreach ($stmt->fetchAll() as $row) {
            $fields = json_decode((string) ($row['custom_fields_json'] ?? '{}'), true) ?: [];
            if ((string) ($fields['order_id'] ?? '') === $orderId) {
                return $row;
            }
        }
        return null;
    }

    public function recordOrigin(int $leadId, string $origin, string $originKey, ?int $connectorId = null, ?string $externalId = null): void
    {
        $stmt = $this->pdo->prepare('SELECT `lead_id` FROM `lead_origins` WHERE `origin_key` = ? LIMIT 1');
        $stmt->execute([$originKey]);
        if ($stmt->fetchColumn() !== false) {
            return;
        }
        $this->pdo->prepare('INSERT INTO `lead_origins` (`lead_id`, `origin`, `origin_key`, `connector_id`, `external_id`, `created_at`) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$leadId, $origin, $originKey, $connectorId, $externalId, Clock::utcNow()]);
    }

    /**
     * Find lead matching phone strictly within one or more department IDs.
     *
     * @param list<int> $departmentIds
     * @return array<string, mixed>|null
     */
    public function findByPhoneInDepartments(string $phoneE164, array $departmentIds): ?array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $departmentIds), static fn (int $x): bool => $x > 0)));
        if ($cleanIds === []) {
            return null;
        }
        $last10 = PhoneNormalizer::last10Digits($phoneE164);
        $likeSuffix = $last10 !== '' ? ('%' . $last10) : $phoneE164;
        $placeholders = implode(',', array_fill(0, count($cleanIds), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT * FROM `leads`
             WHERE `deleted_at` IS NULL AND `department_id` IN ($placeholders) AND (`phone_e164` = ? OR `phone_e164` LIKE ?)
             ORDER BY CASE WHEN `phone_e164` = ? THEN 0 ELSE 1 END,
                      CASE WHEN `name` = 'Name unavailable' OR `name` = '' THEN 1 ELSE 0 END,
                      `id` DESC
             LIMIT 1"
        );
        $stmt->execute(array_merge($cleanIds, [$phoneE164, $likeSuffix, $phoneE164]));
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByPhoneAndOptionalDepartment(string $phoneE164, ?int $departmentId = null): ?array
    {
        $last10 = PhoneNormalizer::last10Digits($phoneE164);
        $likeSuffix = $last10 !== '' ? ('%' . $last10) : $phoneE164;

        if ($departmentId !== null && $departmentId > 0) {
            $stmt = $this->pdo->prepare(
                "SELECT * FROM `leads`
                 WHERE `deleted_at` IS NULL AND `department_id` = ? AND (`phone_e164` = ? OR `phone_e164` LIKE ?)
                 ORDER BY CASE WHEN `phone_e164` = ? THEN 0 ELSE 1 END,
                          CASE WHEN `name` = 'Name unavailable' OR `name` = '' THEN 1 ELSE 0 END,
                          `id` DESC
                 LIMIT 1"
            );
            $stmt->execute([$departmentId, $phoneE164, $likeSuffix, $phoneE164]);
            $row = $stmt->fetch();
            if ($row) {
                return $row;
            }
        }

        $stmt = $this->pdo->prepare(
            "SELECT * FROM `leads`
             WHERE `deleted_at` IS NULL AND (`phone_e164` = ? OR `phone_e164` LIKE ?)
             ORDER BY CASE WHEN `phone_e164` = ? THEN 0 ELSE 1 END, `id` DESC
             LIMIT 1"
        );
        $stmt->execute([$phoneE164, $likeSuffix, $phoneE164]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{rows: list<array<string, mixed>>, total: int, kpis: array<string, int>, cities: list<string>}
     */
    public function searchDirectory(array $filters, int $page = 1, int $perPage = 25): array
    {
        [$whereSql, $params] = $this->buildDirectoryWhere($filters);
        $hrActivity = !empty($filters['hr_calling_activity']);
        $isCrmSyncSort = !$hrActivity && in_array(
            (string) ($filters['department_name'] ?? ''),
            ['Parcel', 'Sales', 'Field Payment', 'Feedback', 'Final Customer Sales', 'B2B Order', 'RTO'],
            true
        );

        $sortMap = [
            'latest_call' => ($hrActivity
                ? $this->hrActivityDateSql()
                : ($isCrmSyncSort
                    ? $this->crmSyncActivityDateSql()
                    : 'COALESCE((SELECT MAX(cs.started_at) FROM `calls` cs WHERE cs.lead_id = l.id AND cs.deleted_at IS NULL), l.created_at)')) . ' DESC, l.id DESC',
            'id_desc' => 'l.id DESC',
            'id_asc' => 'l.id ASC',
            'name_asc' => 'l.name ASC, l.id DESC',
            'duration_desc' => 'l.call_duration DESC, l.id DESC',
        ];
        $orderBy = $sortMap[(string) ($filters['sort'] ?? 'latest_call')] ?? $sortMap['latest_call'];

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM `leads` l INNER JOIN `departments` d ON d.id = l.department_id $whereSql");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();

        $offset = max(0, ($page - 1) * $perPage);
        $dataSql = "SELECT l.*, d.name AS department_name,
                           " . $this->hrActivityStateSql() . " AS activity_state
                    FROM `leads` l
                    INNER JOIN `departments` d ON d.id = l.department_id
                    $whereSql
                    ORDER BY $orderBy
                    LIMIT ? OFFSET ?";
        $stmt = $this->pdo->prepare($dataSql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($idx, $offset, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $this->hydrateDirectoryRows($stmt->fetchAll());

        // Department-scoped KPIs & cities
        $deptId = (int) ($filters['department_id'] ?? 0);
        $kpiWhere = 'WHERE l.deleted_at IS NULL' . ($deptId > 0 ? ' AND l.department_id = ?' : '');
        $kpiParams = $deptId > 0 ? [$deptId] : [];
        $kpiStmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN l.call_status = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN l.follow_up_date IS NOT NULL AND l.follow_up_date != '' THEN 1 ELSE 0 END) AS followups
             FROM `leads` l $kpiWhere"
        );
        $kpiStmt->execute($kpiParams);
        $kpiRow = $kpiStmt->fetch() ?: [];

        $queueSql = "SELECT COUNT(*) FROM `outbound_call_jobs` q INNER JOIN `leads` l ON l.id = q.lead_id WHERE q.status = 'queued' AND l.deleted_at IS NULL"
            . ($deptId > 0 ? ' AND l.department_id = ?' : '');
        $qStmt = $this->pdo->prepare($queueSql);
        $qStmt->execute($kpiParams);
        $queuedCount = (int) $qStmt->fetchColumn();

        $citySql = "SELECT DISTINCT l.city FROM `leads` l $kpiWhere AND l.city != '' ORDER BY l.city ASC";
        $cStmt = $this->pdo->prepare($citySql);
        $cStmt->execute($kpiParams);
        $cities = $cStmt->fetchAll(PDO::FETCH_COLUMN) ?: [];

        return [
            'rows' => $rows,
            'total' => $total,
            'kpis' => [
                'total' => (int) ($kpiRow['total'] ?? 0),
                'interested' => (int) ($kpiRow['interested'] ?? 0),
                'not_interested' => (int) ($kpiRow['not_interested'] ?? 0),
                'followups' => (int) ($kpiRow['followups'] ?? 0),
                'queued' => $queuedCount,
            ],
            'cities' => array_map('strval', $cities),
        ];
    }

    /**
     * Batch-loads origins, latest job status, and latest call metadata for directory rows.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrateDirectoryRows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $leadIds = [];
        $vozonCallIds = [];
        foreach ($rows as $row) {
            $lid = (int) ($row['id'] ?? 0);
            if ($lid > 0) {
                $leadIds[] = $lid;
            }
            $vcid = trim((string) ($row['vozon_call_id'] ?? ''));
            if ($vcid !== '') {
                $vozonCallIds[] = $vcid;
            }
        }
        $leadIds = array_values(array_unique($leadIds));
        $vozonCallIds = array_values(array_unique($vozonCallIds));
        $phLeads = implode(',', array_fill(0, count($leadIds), '?'));

        $originsByLead = [];
        $oStmt = $this->pdo->prepare("SELECT `lead_id`, `origin` FROM `lead_origins` WHERE `lead_id` IN ($phLeads)");
        $oStmt->execute($leadIds);
        foreach ($oStmt->fetchAll() as $or) {
            $lid = (int) $or['lead_id'];
            $originsByLead[$lid][(string) $or['origin']] = true;
        }

        $jobsByLead = [];
        $jStmt = $this->pdo->prepare(
            "SELECT `lead_id`, `status`, `last_error` FROM `outbound_call_jobs`
             WHERE `lead_id` IN ($phLeads) ORDER BY `id` DESC"
        );
        $jStmt->execute($leadIds);
        foreach ($jStmt->fetchAll() as $jr) {
            $lid = (int) $jr['lead_id'];
            if (!isset($jobsByLead[$lid])) {
                $jobsByLead[$lid] = $jr;
            }
        }

        $callClauses = ["`lead_id` IN ($phLeads)"];
        $callParams = $leadIds;
        if ($vozonCallIds !== []) {
            $phVozon = implode(',', array_fill(0, count($vozonCallIds), '?'));
            $callClauses[] = "`provider_call_id` IN ($phVozon)";
            array_push($callParams, ...$vozonCallIds);
        }
        $cStmt = $this->pdo->prepare(
            'SELECT `id`, `lead_id`, `provider_call_id`, `recording_url`, `transcription`, `started_at`
             FROM `calls`
             WHERE `deleted_at` IS NULL AND (' . implode(' OR ', $callClauses) . ')
             ORDER BY `id` DESC'
        );
        $cStmt->execute($callParams);
        $callsByLead = [];
        $callsByProvider = [];
        foreach ($cStmt->fetchAll() as $cr) {
            $lid = (int) ($cr['lead_id'] ?? 0);
            if ($lid > 0) {
                $callsByLead[$lid][] = $cr;
            }
            $pid = trim((string) ($cr['provider_call_id'] ?? ''));
            if ($pid !== '') {
                $callsByProvider[$pid][] = $cr;
            }
        }

        foreach ($rows as &$row) {
            $lid = (int) ($row['id'] ?? 0);
            $vcid = trim((string) ($row['vozon_call_id'] ?? ''));
            $row['origin_labels'] = isset($originsByLead[$lid]) ? implode(',', array_keys($originsByLead[$lid])) : null;
            $row['latest_job_error'] = $jobsByLead[$lid]['last_error'] ?? null;
            $row['auto_call_status'] = $jobsByLead[$lid]['status'] ?? null;

            $leadCalls = $callsByLead[$lid] ?? [];
            $provCalls = $vcid !== '' ? ($callsByProvider[$vcid] ?? []) : [];
            $latestCallAt = null;
            foreach ($leadCalls as $lc) {
                $stAt = (string) ($lc['started_at'] ?? '');
                if ($stAt !== '' && ($latestCallAt === null || $stAt > $latestCallAt)) {
                    $latestCallAt = $stAt;
                }
            }
            $row['latest_call_at'] = $latestCallAt;

            $pickCallId = null;
            $pickRec = null;
            $pickTrans = null;
            foreach ($provCalls as $pc) {
                if ($pickRec === null && trim((string) ($pc['recording_url'] ?? '')) !== '') {
                    $pickRec = $pc['recording_url'];
                    $pickCallId ??= (int) $pc['id'];
                }
                if ($pickTrans === null && trim((string) ($pc['transcription'] ?? '')) !== '') {
                    $pickTrans = $pc['transcription'];
                }
            }
            foreach ($leadCalls as $lc) {
                if ($pickRec === null && trim((string) ($lc['recording_url'] ?? '')) !== '') {
                    $pickRec = $lc['recording_url'];
                    $pickCallId ??= (int) $lc['id'];
                }
                if ($pickTrans === null && trim((string) ($lc['transcription'] ?? '')) !== '') {
                    $pickTrans = $lc['transcription'];
                }
            }
            if ($pickCallId === null) {
                if ($provCalls !== []) {
                    $pickCallId = (int) $provCalls[0]['id'];
                } elseif ($leadCalls !== []) {
                    $pickCallId = (int) $leadCalls[0]['id'];
                }
            }
            $row['call_id'] = $pickCallId;
            $row['call_recording_url'] = $pickRec;
            $row['call_transcription'] = $pickTrans;
        }
        unset($row);

        return $rows;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    public function exportDirectory(array $filters, int $limit = 10000): array
    {
        [$whereSql, $params] = $this->buildDirectoryWhere($filters);
        $sql = "SELECT l.*, d.name AS department_name
                FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                $whereSql
                ORDER BY l.id DESC
                LIMIT ?";
        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function buildDirectoryWhere(array $filters): array
    {
        $clauses = ['l.deleted_at IS NULL'];
        $params = [];

        $hrCallingDeptId = (int) ($filters['hr_calling_activity'] ?? 0);
        $deptIds = $filters['department_ids'] ?? null;
        if ($hrCallingDeptId > 0) {
            $clauses[] = '(l.department_id = ? OR EXISTS (SELECT 1 FROM `calls` hc WHERE hc.lead_id = l.id AND hc.department_id = ? AND hc.deleted_at IS NULL))';
            array_push($params, $hrCallingDeptId, $hrCallingDeptId);
        } elseif (is_array($deptIds) && $deptIds !== []) {
            $cleanIds = array_values(array_filter(array_map('intval', $deptIds), static fn (int $x): bool => $x > 0));
            if ($cleanIds !== []) {
                $ph = implode(',', array_fill(0, count($cleanIds), '?'));
                $clauses[] = "l.department_id IN ($ph)";
                foreach ($cleanIds as $cid) {
                    $params[] = $cid;
                }
            }
        } else {
            $deptId = (int) ($filters['department_id'] ?? 0);
            if ($deptId > 0) {
                $clauses[] = 'l.department_id = ?';
                $params[] = $deptId;
                $salesWin = $this->salesWindowSqlForDepartmentId($deptId, (string) ($filters['department_name'] ?? ''));
                if ($salesWin['sql'] !== '') {
                    $clauses[] = (string) preg_replace('/^\s*AND\s+/i', '', $salesWin['sql']);
                    array_push($params, ...$salesWin['params']);
                }
            } elseif (strcasecmp((string) ($filters['department_name'] ?? ''), 'Sales') === 0) {
                $salesWin = $this->salesWindowSqlForDepartmentId(0, 'Sales');
                if ($salesWin['sql'] !== '') {
                    $clauses[] = (string) preg_replace('/^\s*AND\s+/i', '', $salesWin['sql']);
                    array_push($params, ...$salesWin['params']);
                }
            }
        }
        $source = trim((string) ($filters['source'] ?? ''));
        if ($source !== '') {
            $clauses[] = 'l.source = ?';
            $params[] = SourceCatalog::normalize($source);
        }
        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $clauses[] = 'l.call_status = ?';
            $params[] = $status;
        }
        $origin = trim((string) ($filters['origin'] ?? ''));
        if (in_array($origin, ['crm', 'api', 'manual', 'csv', 'vozon'], true)) {
            $clauses[] = 'EXISTS (SELECT 1 FROM `lead_origins` lo WHERE lo.lead_id = l.id AND lo.origin = ?)';
            $params[] = $origin;
        }
        $stage = trim((string) ($filters['stage'] ?? ''));
        $resolvedFilterDeptName = trim((string) ($filters['department_name'] ?? ''));
        if ($resolvedFilterDeptName === '' && !empty($filters['department_id'])) {
            $dStmt = $this->pdo->prepare('SELECT `name` FROM `departments` WHERE `id` = ? LIMIT 1');
            $dStmt->execute([(int) $filters['department_id']]);
            $resolvedFilterDeptName = (string) ($dStmt->fetchColumn() ?: '');
        }
        $isParcelPartition = $hrCallingDeptId === 0
            && strcasecmp($resolvedFilterDeptName, 'Parcel') === 0;
        $isSalesPartition = $hrCallingDeptId === 0
            && in_array($resolvedFilterDeptName, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order'], true);
        $isRtoPartition = $hrCallingDeptId === 0
            && strcasecmp($resolvedFilterDeptName, 'RTO') === 0;

        if (in_array($stage, ['Scheduled Call', 'Call Due', 'Dispatch Failed'], true)) {
            $jobCondition = $stage === 'Dispatch Failed' ? "jf.status = 'failed'" : ("jf.status = 'queued' AND jf.run_after " . ($stage === 'Scheduled Call' ? '>' : '<=') . ' ?');
            $clauses[] = "EXISTS (SELECT 1 FROM outbound_call_jobs jf WHERE jf.lead_id=l.id AND jf.id=(SELECT MAX(jf2.id) FROM outbound_call_jobs jf2 WHERE jf2.lead_id=l.id) AND $jobCondition)";
            if ($stage !== 'Dispatch Failed') {
                $params[] = Clock::utcNow();
            }
        } elseif ($stage === 'Do Not Call') {
            $clauses[] = 'l.do_not_call = 1';
        } elseif ($stage === 'Followup Due') {
            $clauses[] = "l.do_not_call = 0 AND l.follow_up_date IS NOT NULL AND l.follow_up_date <> '' AND l.follow_up_date <= ?";
            $params[] = Clock::istTodayDate();
        } elseif ($stage === 'Not Received / Call Failed') {
            $state = $hrCallingDeptId > 0 ? $this->hrActivityStateSql() : 'l.call_status';
            $clauses[] = "($state IN ('Not Received', 'Call Failed'))";
        } elseif ($hrCallingDeptId > 0 && $stage === 'Answered') {
            $clauses[] = $this->hrActivityStateSql() . " IN ('Call Received', 'Interview Interested', 'Not Interested')";
        } elseif ($stage === 'Retry Needed') {
            $state = $hrCallingDeptId > 0 ? $this->hrActivityStateSql() : 'l.call_status';
            $clauses[] = "l.do_not_call = 0 AND ($state IN ('Call Failed','Not Received','Dispatch Failed'))";
        } elseif ($hrCallingDeptId > 0 && $stage === 'Old Pending Followup') {
            [$start] = Clock::istDayRangeUtc();
            $clauses[] = $this->hrActivityDateSql() . ' < ? AND ' . $this->hrActivityStateSql() . " IN ('Not Called','Pending Call','Not Received','Call Failed','Dispatch Failed') AND l.do_not_call = 0";
            $params[] = $start;
        } elseif ($hrCallingDeptId > 0 && $stage === 'Today Not Received') {
            [$start, $end] = Clock::istDayRangeUtc();
            $clauses[] = $this->hrActivityStateSql() . " = 'Not Received' AND " . $this->hrActivityDateSql() . ' BETWEEN ? AND ?';
            array_push($params, $start, $end);
        } elseif ($hrCallingDeptId > 0 && $stage !== '') {
            $clauses[] = $this->hrActivityStateSql() . ' = ?';
            $params[] = $stage;
        } elseif ($stage === 'Not Called') {
            $clauses[] = "NOT EXISTS (SELECT 1 FROM `calls` c_nc WHERE c_nc.lead_id = l.id AND c_nc.deleted_at IS NULL) AND NOT EXISTS (SELECT 1 FROM `outbound_call_jobs` j_nc WHERE j_nc.lead_id = l.id AND j_nc.status IN ('queued','sending','accepted','uncertain'))";
        } elseif (($isSalesPartition || $isParcelPartition || $isRtoPartition) && $stage === 'Queued') {
            $clauses[] = $this->nonHrQueuedCondition();
        } elseif ($stage === 'Queued') {
            $clauses[] = "EXISTS (SELECT 1 FROM `outbound_call_jobs` j_q WHERE j_q.lead_id = l.id AND j_q.status IN ('queued','sending','uncertain'))";
        } elseif ($isRtoPartition && $stage === 'Old Customer Pending Call') {
            [$todayStartUtc] = Clock::istDayRangeUtc();
            $clauses[] = "(l.department_stage = 'Old Customer Pending Call' OR (l.created_at < ? AND l.department_stage IN ('Pending Call','Not Received','Call Failed')))";
            $params[] = $todayStartUtc;
        } elseif ($stage === 'Old Pending Followup') {
            [$todayStartUtc] = Clock::istDayRangeUtc();
            $clauses[] = "(l.department_stage = 'Old Pending Followup' OR (l.created_at < ? AND l.department_stage IN ('Sales Customer','Failed Payment','Pending Call','Not Received','Call Failed','On the Way','Hold')))";
            $params[] = $todayStartUtc;
        } elseif ($stage === 'Call Received' && $hrCallingDeptId === 0) {
            $clauses[] = $this->nonHrReceivedCondition();
        } elseif ($stage === 'Today Not Received') {
            [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
            $clauses[] = "(l.call_status = 'Not Received' OR l.department_stage = 'Not Received') AND " . $this->latestDepartmentCallAtSql() . ' BETWEEN ? AND ?';
            array_push($params, $todayStartUtc, $todayEndUtc);
        } elseif (($isSalesPartition || $isParcelPartition || $isRtoPartition) && $stage === 'Not Received') {
            $clauses[] = $this->nonHrNotReceivedCondition();
        } elseif ($isParcelPartition && $stage === 'All Done') {
            $clauses[] = $this->parcelAllDoneSql();
        } elseif ($isParcelPartition && $stage === 'Other Problem') {
            $clauses[] = $this->parcelOtherProblemSql();
        } elseif ($isParcelPartition && in_array($stage, ['Order Cancelled', 'Delivered'], true)) {
            $clauses[] = '(' . $this->nonHrReceivedCondition() . ' AND l.department_stage = ?)';
            $params[] = $stage;
        } elseif ($isSalesPartition && $stage === 'Order Done') {
            $clauses[] = "l.department_stage = 'Order Done'";
        } elseif ($isSalesPartition && $stage === 'Not Interested') {
            $clauses[] = $this->salesPartitionNotInterestedSql();
        } elseif ($isSalesPartition && $stage === 'Interested') {
            $clauses[] = $this->salesPartitionInterestedSql();
        } elseif ($isSalesPartition && in_array($stage, ['Unclear', 'Other Received'], true)) {
            $clauses[] = $this->salesPartitionOtherReceivedSql();
        } elseif ($stage === 'Final Customer Order' && $hrCallingDeptId === 0) {
            $clauses[] = $isSalesPartition
                ? "l.department_stage IN ('Final Customer Order', 'Final Customer Next Day')"
                : "(l.department_stage IN ('Final Customer Order', 'Final Customer Next Day') OR l.call_status = 'Final Customer Order')";
        } elseif ($stage === 'Location Changed' && $hrCallingDeptId === 0) {
            $clauses[] = $this->locationChangedConditionSql();
        } elseif ($stage !== '') {
            $clauses[] = '(l.department_stage = ? OR l.call_status = ?)';
            $params[] = $stage;
            $params[] = $stage;
        }
        if (!empty($filters['crm_only'])) {
            $clauses[] = "EXISTS (SELECT 1 FROM `lead_origins` lo_crm WHERE lo_crm.lead_id = l.id AND lo_crm.origin = 'crm')";
        }
        $subType = trim((string) ($filters['sub_type'] ?? ''));
        if ($subType === 'Failed Payment') {
            $clauses[] = "(l.department_stage = 'Failed Payment' OR COALESCE(l.custom_fields_json, '') LIKE '%\"lead_type\":\"Failed Payment\"%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"routed_from_department\":\"Failed Payment\"%')";
        } elseif ($subType === 'Sales') {
            $clauses[] = "(COALESCE(l.custom_fields_json, '') LIKE '%\"routed_from_department\":\"Sales\"%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"lead_type\":\"Sales\"%')";
        } elseif ($subType === 'Sales Customer') {
            $clauses[] = "(l.department_stage != 'Failed Payment' AND (l.custom_fields_json IS NULL OR l.custom_fields_json NOT LIKE '%\"lead_type\":\"Failed Payment\"%'))";
        } elseif ($subType === 'Hold') {
            $clauses[] = $this->parcelHoldConditionSql();
        } elseif ($subType === 'On the Way') {
            if (($filters['department_name'] ?? '') === 'B2B Order') {
                [$todayStartUtc] = Clock::istDayRangeUtc();
                $clauses[] = "l.department_stage != 'Old' AND l.created_at >= ? AND (l.custom_fields_json IS NULL OR l.custom_fields_json NOT LIKE '%\"lead_type\":\"Old\"%')";
                $params[] = $todayStartUtc;
            } else {
                $clauses[] = '(NOT ' . $this->parcelHoldConditionSql() . " AND l.department_stage != 'Old' AND (l.custom_fields_json IS NULL OR l.custom_fields_json NOT LIKE '%\"lead_type\":\"Old\"%'))";
            }
        } elseif ($subType === 'Old') {
            [$todayStartUtc] = Clock::istDayRangeUtc();
            $clauses[] = "(l.department_stage = 'Old' OR l.custom_fields_json LIKE '%\"lead_type\":\"Old\"%' OR l.created_at < ?)";
            $params[] = $todayStartUtc;
        } elseif ($subType === 'Complaints') {
            $clauses[] = "(l.department_stage IN ('Complaint Registered','Open','In Progress','Waiting for Customer','Escalated') OR l.custom_fields_json LIKE '%\"lead_type\":\"Complaints\"%')";
        } elseif ($subType === 'Feedback') {
            $clauses[] = "(l.department_stage NOT IN ('Complaint Registered','Open','In Progress','Waiting for Customer','Escalated') AND (l.custom_fields_json IS NULL OR l.custom_fields_json NOT LIKE '%\"lead_type\":\"Complaints\"%'))";
        }
        if (!empty($filters['exclude_completed_interviews'])) {
            $clauses[] = "NOT EXISTS (SELECT 1 FROM `interviews` icomp WHERE icomp.lead_id = l.id AND icomp.stage = 'Completed')";
        }
        $interest = (string) ($filters['interest'] ?? '');
        if ($interest === 'interested') {
            $clauses[] = "l.call_status = 'Interview Interested'";
        } elseif ($interest === 'not_interested') {
            $clauses[] = "l.call_status = 'Not Interested'";
        } elseif ($interest === 'pending') {
            $clauses[] = "l.call_status = 'Pending Call'";
        }
        $followup = (string) ($filters['followup'] ?? '');
        if ($followup === 'has_followup') {
            $clauses[] = "(l.follow_up_date IS NOT NULL AND l.follow_up_date != '')";
        } elseif ($followup === 'no_followup') {
            $clauses[] = "(l.follow_up_date IS NULL OR l.follow_up_date = '')";
        }
        $city = trim((string) ($filters['city'] ?? ''));
        if ($city !== '') {
            $clauses[] = 'l.city = ?';
            $params[] = $city;
        }
        $duration = (string) ($filters['duration'] ?? '');
        if ($duration === '0') {
            $clauses[] = 'l.call_duration = 0';
        } elseif ($duration === 'short') {
            $clauses[] = 'l.call_duration > 0 AND l.call_duration < 60';
        } elseif ($duration === 'medium') {
            $clauses[] = 'l.call_duration >= 60 AND l.call_duration <= 120';
        } elseif ($duration === 'long') {
            $clauses[] = 'l.call_duration > 120';
        }
        $isOrderOrPaymentIntakeDept = $hrCallingDeptId === 0 && in_array(
            $resolvedFilterDeptName,
            ['Parcel', 'Sales', 'Field Payment', 'Feedback', 'Final Customer Sales', 'B2B Order'],
            true
        );
        $isRtoDateDept = $hrCallingDeptId === 0 && strcasecmp($resolvedFilterDeptName, 'RTO') === 0;
        $activityDateColumn = $hrCallingDeptId > 0
            ? $this->hrActivityDateSql()
            : ($isOrderOrPaymentIntakeDept
                ? $this->crmIntakeActivityDateSql()
                : ($isRtoDateDept
                    ? $this->crmSyncActivityDateSql()
                    : ('COALESCE(NULLIF(' . $this->latestDepartmentCallAtSql() . ", ''), l.created_at)")));
        $datePreset = trim((string) ($filters['date_preset'] ?? ''));
        $dateFrom = trim((string) ($filters['date_from'] ?? ''));
        $dateTo = trim((string) ($filters['date_to'] ?? ''));
        $startUtc = null;
        $endUtc = null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
                [$startUtc] = Clock::istDayRangeUtc($dateFrom);
            }
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
                [, $endUtc] = Clock::istDayRangeUtc($dateTo);
            }
        } elseif ($datePreset === 'today') {
            [$startUtc, $endUtc] = Clock::istDayRangeUtc();
        } elseif ($datePreset === 'yesterday') {
            $day = Clock::istNow()->modify('-1 day')->format('Y-m-d');
            [$startUtc, $endUtc] = Clock::istDayRangeUtc($day);
        } elseif (in_array($datePreset, ['7d', '30d'], true)) {
            $days = $datePreset === '7d' ? 6 : 29;
            $from = Clock::istNow()->modify('-' . $days . ' days')->format('Y-m-d');
            [$startUtc, $endUtc] = Clock::istRangeUtc($from, Clock::istTodayDate());
        }
        $callDateMode = $hrCallingDeptId > 0 && ($filters['date_mode'] ?? '') === 'call';
        if ($callDateMode && ($startUtc !== null || $endUtc !== null)) {
            $callWhere = ['dc.lead_id = l.id', 'dc.deleted_at IS NULL'];
            $callWhere[] = 'dc.department_id = ?';
            $params[] = $hrCallingDeptId;
            if ($startUtc !== null) {
                $callWhere[] = 'dc.started_at >= ?';
                $params[] = $startUtc;
            }
            if ($endUtc !== null) {
                $callWhere[] = 'dc.started_at <= ?';
                $params[] = $endUtc;
            }
            $clauses[] = 'EXISTS (SELECT 1 FROM `calls` dc WHERE ' . implode(' AND ', $callWhere) . ')';
        } else {
            if ($startUtc !== null) {
                $clauses[] = $activityDateColumn . ' >= ?';
                $params[] = $startUtc;
            }
            if ($endUtc !== null) {
                $clauses[] = $activityDateColumn . ' <= ?';
                $params[] = $endUtc;
            }
        }
        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $term = '%' . $q . '%';
            $clauses[] = '(l.name LIKE ? OR l.phone_e164 LIKE ? OR l.phone_raw LIKE ? OR l.email LIKE ? OR l.city LIKE ? OR l.ai_notes LIKE ? OR l.external_id LIKE ? OR l.custom_fields_json LIKE ? OR EXISTS (SELECT 1 FROM `calls` cq WHERE cq.lead_id = l.id AND cq.provider_call_id LIKE ? AND cq.deleted_at IS NULL))';
            array_push($params, $term, $term, $term, $term, $term, $term, $term, $term, $term);
        }

        return ['WHERE ' . implode(' AND ', $clauses), $params];
    }

    private function hrActivityDateSql(): string
    {
        $hrDept = "(SELECT id FROM `departments` WHERE name = 'HR Calling' LIMIT 1)";
        $callAt = "(SELECT MAX(ca.started_at) FROM `calls` ca WHERE ca.lead_id = l.id AND ca.department_id = $hrDept AND ca.deleted_at IS NULL)";
        $jobAt = "(SELECT MAX(ja.created_at) FROM `outbound_call_jobs` ja WHERE ja.lead_id = l.id AND ja.department_id = $hrDept)";
        return "CASE WHEN COALESCE($jobAt, '') > COALESCE($callAt, '') THEN $jobAt ELSE COALESCE($callAt, l.created_at) END";
    }

    private function latestDepartmentCallAtSql(): string
    {
        return '(SELECT MAX(lca.started_at) FROM `calls` lca WHERE lca.lead_id = l.id AND lca.department_id = l.department_id AND lca.deleted_at IS NULL)';
    }

    private function crmIntakeActivityDateSql(): string
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $extractExpr = $isSqlite
            ? "COALESCE(CAST(json_extract(l.custom_fields_json, '$.crm_synced_at') AS TEXT), '')"
            : "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(l.custom_fields_json, '$.crm_synced_at')), '')";
        $syncAt = "(CASE WHEN l.custom_fields_json IS NOT NULL AND l.custom_fields_json <> '' AND JSON_VALID(l.custom_fields_json) THEN {$extractExpr} ELSE '' END)";
        return "(CASE WHEN {$syncAt} >= COALESCE(l.created_at, '') THEN {$syncAt} ELSE COALESCE(l.created_at, '') END)";
    }

    private function crmSyncActivityDateSql(): string
    {
        $callAt = 'COALESCE(' . $this->latestDepartmentCallAtSql() . ", '')";
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $extractExpr = $isSqlite
            ? "COALESCE(CAST(json_extract(l.custom_fields_json, '$.crm_synced_at') AS TEXT), '')"
            : "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(l.custom_fields_json, '$.crm_synced_at')), '')";
        $syncAt = "(CASE WHEN l.custom_fields_json IS NOT NULL AND l.custom_fields_json <> '' AND JSON_VALID(l.custom_fields_json) THEN {$extractExpr} ELSE '' END)";
        $best = "(CASE WHEN {$callAt} >= {$syncAt} THEN {$callAt} ELSE {$syncAt} END)";
        return "(CASE WHEN {$best} >= COALESCE(l.created_at, '') THEN {$best} ELSE COALESCE(l.created_at, '') END)";
    }

    private function hrActivityStateSql(): string
    {
        $hrDept = "(SELECT id FROM `departments` WHERE name = 'HR Calling' LIMIT 1)";
        $hasCall = "EXISTS (SELECT 1 FROM `calls` ac WHERE ac.lead_id = l.id AND ac.department_id = $hrDept AND ac.deleted_at IS NULL)";
        $latestJob = "(SELECT aj.status FROM `outbound_call_jobs` aj WHERE aj.lead_id = l.id AND aj.department_id = $hrDept ORDER BY aj.id DESC LIMIT 1)";
        $latestJobAt = "(SELECT aj.created_at FROM `outbound_call_jobs` aj WHERE aj.lead_id = l.id AND aj.department_id = $hrDept ORDER BY aj.id DESC LIMIT 1)";
        $latestCall = "(SELECT ax.status FROM `calls` ax WHERE ax.lead_id = l.id AND ax.department_id = $hrDept AND ax.deleted_at IS NULL ORDER BY ax.started_at DESC, ax.id DESC LIMIT 1)";
        $latestCallAt = "(SELECT ax.started_at FROM `calls` ax WHERE ax.lead_id = l.id AND ax.department_id = $hrDept AND ax.deleted_at IS NULL ORDER BY ax.started_at DESC, ax.id DESC LIMIT 1)";
        $latestOutcome = "(SELECT cl.status_assigned FROM `call_logs` cl WHERE cl.call_id = (SELECT oc.id FROM `calls` oc WHERE oc.lead_id = l.id AND oc.department_id = $hrDept AND oc.deleted_at IS NULL ORDER BY oc.started_at DESC, oc.id DESC LIMIT 1) ORDER BY cl.id DESC LIMIT 1)";
        return "CASE WHEN $latestJob IN ('queued','sending','uncertain') AND COALESCE($latestJobAt, '') > COALESCE($latestCallAt, '') THEN 'Queued' "
            . "WHEN $latestJob = 'failed' AND COALESCE($latestJobAt, '') > COALESCE($latestCallAt, '') THEN 'Dispatch Failed' "
            . "WHEN $hasCall AND $latestOutcome IN ('Call Received','Call Failed','Not Received','Interview Interested','Not Interested','Wrong Number') THEN $latestOutcome "
            . "WHEN $hasCall AND LOWER($latestCall) IN ('queued','initiated','ringing','in-progress','in_progress','ongoing') THEN 'Calling' "
            . "WHEN $hasCall AND LOWER($latestCall) IN ('failed','busy','cancelled','canceled','error') THEN 'Call Failed' "
            . "WHEN $hasCall AND LOWER($latestCall) IN ('no-answer','no_answer','not_answered','missed') THEN 'Not Received' "
            . "WHEN $hasCall AND l.call_status <> 'Pending Call' THEN l.call_status "
            . "WHEN $hasCall AND LOWER($latestCall) IN ('completed','ended','user-ended','agent-ended','success') THEN 'Call Received' "
            . "WHEN $hasCall THEN 'Pending Call' "
            . "WHEN $latestJob IN ('queued','sending','accepted','uncertain') THEN 'Queued' "
            . "WHEN $latestJob = 'failed' THEN 'Dispatch Failed' ELSE 'Not Called' END";
    }

    /** Counts the same candidate scope used by the unified HR Calling list. */
    public function hrActivitySummary(array $filters): array
    {
        unset($filters['stage']);
        [$whereSql, $params] = $this->buildDirectoryWhere($filters);
        $sql = 'SELECT activity_state, COUNT(*) AS total FROM (SELECT ' . $this->hrActivityStateSql()
            . ' AS activity_state FROM `leads` l INNER JOIN `departments` d ON d.id = l.department_id '
            . $whereSql . ') activity GROUP BY activity_state';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $counts = ['total' => 0];
        foreach ($stmt->fetchAll() as $row) {
            $counts[(string) $row['activity_state']] = (int) $row['total'];
            $counts['total'] += (int) $row['total'];
        }
        return $counts;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function create(array $data): int
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            'INSERT INTO `leads` (`department_id`, `source`, `name`, `phone_raw`, `phone_e164`, `email`, `city`, `call_status`, `department_stage`, `call_duration`, `ai_notes`, `interest_summary`, `vozon_call_id`, `recording_url`, `transcript`, `follow_up_date`, `followup_consent`, `do_not_call`, `api_key_id`, `external_id`, `custom_fields_json`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            (int) $data['department_id'],
            (string) ($data['source'] ?? SourceCatalog::SOURCE_OTHER),
            (string) $data['name'],
            (string) ($data['phone_raw'] ?? $data['phone_e164']),
            (string) $data['phone_e164'],
            (string) ($data['email'] ?? ''),
            (string) ($data['city'] ?? ''),
            (string) ($data['call_status'] ?? 'Pending Call'),
            (string) ($data['department_stage'] ?? 'Pending Call'),
            (int) ($data['call_duration'] ?? 0),
            $data['ai_notes'] ?? null,
            $data['interest_summary'] ?? null,
            (string) ($data['vozon_call_id'] ?? ''),
            $data['recording_url'] ?? null,
            $data['transcript'] ?? null,
            $data['follow_up_date'] ?? null,
            (int) ($data['followup_consent'] ?? 0),
            (int) ($data['do_not_call'] ?? 0),
            $data['api_key_id'] ?? null,
            $data['external_id'] ?? null,
            $data['custom_fields_json'] ?? null,
            $data['created_at'] ?? $now,
            $now,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    public function updateName(int $leadId, string $name, ?int $departmentId = null): bool
    {
        $sql = 'UPDATE `leads` SET `name` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL'
            . ($departmentId ? ' AND `department_id` = ?' : '');
        $stmt = $this->pdo->prepare($sql);
        $params = [$name, Clock::utcNow(), $leadId];
        if ($departmentId) {
            $params[] = $departmentId;
        }
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function updateStage(int $leadId, int $departmentId, string $departmentName, string $newStage): bool
    {
        $syncCallStatus = $departmentName === 'HR Calling';
        $sql = $syncCallStatus
            ? 'UPDATE `leads` SET `department_stage` = ?, `call_status` = ?, `updated_at` = ? WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL'
            : 'UPDATE `leads` SET `department_stage` = ?, `updated_at` = ? WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL';
        $stmt = $this->pdo->prepare($sql);
        $params = $syncCallStatus
            ? [$newStage, $newStage, Clock::utcNow(), $leadId, $departmentId]
            : [$newStage, Clock::utcNow(), $leadId, $departmentId];
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function moveDepartment(int $leadId, int $fromDeptId, int $toDeptId, string $initialStage): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE `leads` SET `department_id` = ?, `department_stage` = ?, `updated_at` = ? WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL'
        );
        $stmt->execute([$toDeptId, $initialStage, Clock::utcNow(), $leadId, $fromDeptId]);
        return $stmt->rowCount() > 0;
    }

    public function setComplianceFlags(int $leadId, bool $doNotCall, bool $followupConsent): void
    {
        $stmt = $this->pdo->prepare('UPDATE `leads` SET `do_not_call` = ?, `followup_consent` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL');
        $stmt->execute([$doNotCall ? 1 : 0, $followupConsent ? 1 : 0, Clock::utcNow(), $leadId]);
    }

    public function markDoNotCall(int $leadId): void
    {
        $stmt = $this->pdo->prepare('UPDATE `leads` SET `do_not_call` = 1, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL');
        $stmt->execute([Clock::utcNow(), $leadId]);
    }

    public function softDelete(int $leadId, ?int $departmentId = null): bool
    {
        $sql = 'UPDATE `leads` SET `deleted_at` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL'
            . ($departmentId ? ' AND `department_id` = ?' : '');
        $stmt = $this->pdo->prepare($sql);
        $now = Clock::utcNow();
        $params = [$now, $now, $leadId];
        if ($departmentId) {
            $params[] = $departmentId;
        }
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function findByIdsInDepartment(array $ids, ?int $departmentId = null): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $x): bool => $x > 0)));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $sql = "SELECT l.*, d.name AS department_name
                FROM `leads` l INNER JOIN `departments` d ON d.id = l.department_id
                WHERE l.id IN ($placeholders) AND l.deleted_at IS NULL"
            . ($departmentId ? ' AND l.department_id = ?' : '')
            . ' ORDER BY l.id DESC';
        $params = $clean;
        if ($departmentId) {
            $params[] = $departmentId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * Contacts shown in the two linked HR workspaces may still be stored in the other HR department.
     * Only those specific workflow relationships may be called across departments.
     *
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function findByIdsForDepartmentCall(array $ids, int $departmentId, string $departmentName): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $x): bool => $x > 0)));
        if ($clean === [] || $departmentId <= 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $scope = 'l.department_id = ?';
        if ($departmentName === 'HR Calling') {
            $scope .= " OR (d.name = 'HR Interview' AND (l.call_status = 'Interview Interested'
                OR EXISTS (SELECT 1 FROM `interviews` i WHERE i.lead_id = l.id)))";
        } elseif ($departmentName === 'HR Interview') {
            $scope .= " OR (d.name = 'HR Calling' AND EXISTS (SELECT 1 FROM `interviews` i WHERE i.lead_id = l.id))";
        }
        $stmt = $this->pdo->prepare(
            "SELECT l.*, d.name AS department_name FROM `leads` l
             INNER JOIN `departments` d ON d.id = l.department_id
             WHERE l.id IN ($placeholders) AND l.deleted_at IS NULL AND l.do_not_call = 0
               AND ($scope) ORDER BY l.id DESC"
        );
        $stmt->execute(array_merge($clean, [$departmentId]));
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function recentForDepartmentGroup(string $groupKey, int $limit = 15): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT l.id, l.name, l.phone_e164, l.department_stage, l.call_status, l.created_at, d.name AS department_name
             FROM `leads` l
             INNER JOIN `departments` d ON d.id = l.department_id
             WHERE d.group_key = ? AND l.deleted_at IS NULL
             ORDER BY l.id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, $groupKey);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function countHrInterested(int $hrCallingId, ?int $hrInterviewId): int
    {
        if ($hrInterviewId !== null && $hrInterviewId > 0) {
            $stmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM `leads`
                 WHERE `deleted_at` IS NULL
                   AND `department_id` IN (?, ?)
                   AND (`call_status` = 'Interview Interested' OR `department_stage` = 'Interview Interested')"
            );
            $stmt->execute([$hrCallingId, $hrInterviewId]);
            return (int) $stmt->fetchColumn();
        }
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `leads`
             WHERE `deleted_at` IS NULL AND `department_id` = ?
               AND (`call_status` = 'Interview Interested' OR `department_stage` = 'Interview Interested')"
        );
        $stmt->execute([$hrCallingId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, int>
     */
    public function stageCounts(int $departmentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT `department_stage`, COUNT(*) AS cnt FROM `leads` WHERE `department_id` = ? AND `deleted_at` IS NULL GROUP BY `department_stage`'
        );
        $stmt->execute([$departmentId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['department_stage']] = (int) $row['cnt'];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<int>
     */
    public function findIdsForFilter(array $filters, int $limit = 500): array
    {
        [$whereSql, $params] = $this->buildDirectoryWhere($filters);
        $sql = "SELECT l.id
                FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                $whereSql AND l.do_not_call = 0
                ORDER BY l.id DESC
                LIMIT ?";
        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
    }

    /** @param array<string, mixed> $filters */
    public function countForFilter(array $filters, bool $callableOnly = false): int
    {
        [$whereSql, $params] = $this->buildDirectoryWhere($filters);
        if ($callableOnly) {
            $whereSql .= ' AND l.do_not_call = 0';
        }
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM `leads` l INNER JOIN `departments` d ON d.id = l.department_id ' . $whereSql
        );
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @param list<int> $leadIds
     * @return array<int, array<string, mixed>>
     */
    public function interviewMapForLeads(array $leadIds): array
    {
        $clean = array_values(array_unique(array_filter(array_map('intval', $leadIds), static fn (int $x): bool => $x > 0)));
        if ($clean === []) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($clean), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `lead_id`, `stage`, `scheduled_date`, `scheduled_time`
             FROM `interviews`
             WHERE `lead_id` IN ($placeholders)"
        );
        $stmt->execute($clean);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $map[(int) $row['lead_id']] = $row;
        }
        return $map;
    }

    /**
     * @return array<string, int>
     */
    public function departmentStats(int $departmentId): array
    {
        [$startUtc, $endUtc] = Clock::istDayRangeUtc();
        $yestIst = (new \DateTimeImmutable('-1 day', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        [$yestStartUtc, $yestEndUtc] = Clock::istDayRangeUtc($yestIst);

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN l.`created_at` BETWEEN ? AND ? THEN 1 ELSE 0 END) AS added_today,
                    SUM(CASE WHEN l.`call_status` != 'Pending Call' THEN 1 ELSE 0 END) AS called,
                    SUM(CASE WHEN l.`call_status` = 'Pending Call' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN " . $this->nonHrReceivedCondition() . " THEN 1 ELSE 0 END) AS received,
                    SUM(CASE WHEN l.`call_status` = 'Call Failed' OR l.`department_stage` = 'Call Failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN l.`call_status` = 'Not Received' OR l.`department_stage` = 'Not Received' THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN l.`call_status` = 'Interview Interested' THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN l.`call_status` = 'Not Interested' OR l.`department_stage` = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN l.`call_status` = 'Wrong Number' OR l.`department_stage` = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_number,
                    AVG(CASE WHEN l.`call_duration` > 0 THEN l.`call_duration` ELSE NULL END) AS avg_duration,
                    MAX(l.`call_duration`) AS max_duration
             FROM `leads` l
             WHERE l.`department_id` = ? AND l.`deleted_at` IS NULL"
        );
        $stmt->execute([$startUtc, $endUtc, $departmentId]);
        $row = $stmt->fetch() ?: [];

        $callsStmt = $this->pdo->prepare(
            "SELECT SUM(CASE WHEN `started_at` BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_calls,
                    SUM(CASE WHEN `started_at` BETWEEN ? AND ? THEN 1 ELSE 0 END) AS yesterday_calls
             FROM `calls`
             WHERE `department_id` = ? AND `direction` = 'outbound' AND `deleted_at` IS NULL
               AND `started_at` BETWEEN ? AND ?"
        );
        $callsStmt->execute([$startUtc, $endUtc, $yestStartUtc, $yestEndUtc, $departmentId, $yestStartUtc, $endUtc]);
        $callsRow = $callsStmt->fetch() ?: [];

        return [
            'total' => (int) ($row['total'] ?? 0),
            'added_today' => (int) ($row['added_today'] ?? 0),
            'today_calls' => (int) ($callsRow['today_calls'] ?? 0),
            'yesterday_calls' => (int) ($callsRow['yesterday_calls'] ?? 0),
            'called' => (int) ($row['called'] ?? 0),
            'pending' => (int) ($row['pending'] ?? 0),
            'received' => (int) ($row['received'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
            'not_received' => (int) ($row['not_received'] ?? 0),
            'interested' => (int) ($row['interested'] ?? 0),
            'not_interested' => (int) ($row['not_interested'] ?? 0),
            'other_received' => (int) ($row['other_received'] ?? 0),
            'wrong_number' => (int) ($row['wrong_number'] ?? 0),
            'avg_duration' => (int) round((float) ($row['avg_duration'] ?? 0)),
            'max_duration' => (int) ($row['max_duration'] ?? 0),
        ];
    }

    public function countCrmLeads(int $departmentId, bool $excludeCompletedInterviews = false): int
    {
        $win = $this->salesWindowSqlForDepartmentId($departmentId);
        $sql = "SELECT COUNT(*) FROM `leads` l
                WHERE l.department_id = ?
                  AND l.deleted_at IS NULL
                  AND (l.api_key_id IS NOT NULL OR (l.external_id IS NOT NULL AND l.external_id <> ''))"
            . $win['sql']
            . ($excludeCompletedInterviews
                ? " AND NOT EXISTS (SELECT 1 FROM `interviews` icomp WHERE icomp.lead_id = l.id AND icomp.stage = 'Completed')"
                : '');
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$departmentId], $win['params']));
        return (int) $stmt->fetchColumn();
    }

    /**
     * Restricts Sales leads shown in dashboard/API counts to the configured Sales IST intake window (default 7:00 PM - 9:00 AM).
     *
     * @return array{sql: string, params: list<string>}
     */
    private function salesWindowSqlForDepartmentId(int $departmentId, string $departmentName = ''): array
    {
        if ($departmentId > 0) {
            $stmt = $this->pdo->prepare('SELECT `name`, `calling_start`, `calling_end` FROM `departments` WHERE `id` = ? LIMIT 1');
            $stmt->execute([$departmentId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        } elseif (strcasecmp($departmentName, 'Sales') === 0) {
            $row = $this->pdo->query("SELECT `name`, `calling_start`, `calling_end` FROM `departments` WHERE `name` = 'Sales' AND `enabled` = 1 LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
        } else {
            return ['sql' => '', 'params' => []];
        }
        if (!$row || strcasecmp((string) ($row['name'] ?? ''), 'Sales') !== 0) {
            return ['sql' => '', 'params' => []];
        }
        $ws = trim((string) ($row['calling_start'] ?? '19:00')) ?: '19:00';
        $we = trim((string) ($row['calling_end'] ?? '09:00')) ?: '09:00';
        if ($ws === '00:00' && $we === '23:59') {
            return ['sql' => '', 'params' => []];
        }
        $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $hmExpr = $driver === 'sqlite'
            ? "strftime('%H:%M', datetime(l.created_at, '+330 minutes'))"
            : "DATE_FORMAT(DATE_ADD(l.created_at, INTERVAL 330 MINUTE), '%H:%i')";
        if ($ws > $we) {
            return ['sql' => " AND ($hmExpr >= ? OR $hmExpr <= ?)", 'params' => [$ws, $we]];
        }
        return ['sql' => " AND ($hmExpr >= ? AND $hmExpr <= ?)", 'params' => [$ws, $we]];
    }

    /**
     * Exact status breakdown for CRM leads in a department (respecting date/search/source filters).
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    public function crmSummaryCounts(int $departmentId, array $filters = [], bool $excludeCompletedInterviews = false): array
    {
        $scoped = $filters;
        $scoped['department_id'] = $departmentId;
        $scoped['crm_only'] = true;
        $scoped['exclude_completed_interviews'] = $excludeCompletedInterviews;
        unset($scoped['stage'], $scoped['status']);

        [$whereSql, $params] = $this->buildDirectoryWhere($scoped);
        $hasCallsExpr = "EXISTS (SELECT 1 FROM `calls` c_nc WHERE c_nc.lead_id = l.id AND c_nc.deleted_at IS NULL)";
        $sql = "SELECT
                    COUNT(*) AS total,
                    SUM(CASE WHEN l.call_status = 'Pending Call' AND NOT ($hasCallsExpr) THEN 1 ELSE 0 END) AS not_called,
                    SUM(CASE WHEN l.call_status = 'Pending Call' AND ($hasCallsExpr) THEN 1 ELSE 0 END) AS pending_call,
                    SUM(CASE WHEN l.call_status = 'Call Received' THEN 1 ELSE 0 END) AS call_received,
                    SUM(CASE WHEN l.call_status = 'Not Received' THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN l.call_status = 'Call Failed' THEN 1 ELSE 0 END) AS call_failed,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interview_interested,
                    SUM(CASE WHEN l.call_status = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN l.call_status = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_number
                FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                $whereSql";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        return [
            'total' => (int) ($row['total'] ?? 0),
            'Not Called' => (int) ($row['not_called'] ?? 0),
            'Pending Call' => (int) ($row['pending_call'] ?? 0),
            'Call Received' => (int) ($row['call_received'] ?? 0),
            'Not Received' => (int) ($row['not_received'] ?? 0),
            'Call Failed' => (int) ($row['call_failed'] ?? 0),
            'Interview Interested' => (int) ($row['interview_interested'] ?? 0),
            'Not Interested' => (int) ($row['not_interested'] ?? 0),
            'Wrong Number' => (int) ($row['wrong_number'] ?? 0),
        ];
    }

    /** @return array{total_data:int,today_data:int} */
    public function hrCallingBoardCounts(string $source = '', string $search = '', string $origin = ''): array
    {
        [$startUtc, $endUtc] = Clock::istDayRangeUtc();
        $sql =
            "SELECT COUNT(*) AS total_data,
                    SUM(CASE WHEN l.created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_data
             FROM leads l INNER JOIN departments d ON d.id = l.department_id
             WHERE d.name IN ('HR Calling', 'HR Interview') AND l.deleted_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM `interviews` icomp WHERE icomp.lead_id = l.id AND icomp.stage = 'Completed')";
        $params = [$startUtc, $endUtc];
        if ($source !== '') {
            $sql .= ' AND l.source = ?';
            $params[] = $source;
        }
        if (in_array($origin, ['crm', 'api', 'manual', 'csv', 'vozon'], true)) {
            $sql .= ' AND EXISTS (SELECT 1 FROM `lead_origins` lo WHERE lo.lead_id = l.id AND lo.origin = ?)';
            $params[] = $origin;
        }
        if ($search !== '') {
            $sql .= ' AND (l.name LIKE ? OR l.phone_e164 LIKE ? OR l.city LIKE ?)';
            $term = '%' . $search . '%';
            array_push($params, $term, $term, $term);
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch() ?: [];
        return ['total_data' => (int) ($row['total_data'] ?? 0), 'today_data' => (int) ($row['today_data'] ?? 0)];
    }

    /**
     * Single-query board counts for Sales (Sales Customer + Failed Payment) and Parcel (On the Way + Hold).
     *
     * @param array<string, mixed> $filters
     * @return array<string, int>
     */
    public function salesParcelBoardCounts(array $filters): array
    {
        $scopeFilters = $filters;
        unset($scopeFilters['stage'], $scopeFilters['status']);
        [$whereSql, $params] = $this->buildDirectoryWhere($scopeFilters);
        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $scopeDeptName = trim((string) ($scopeFilters['department_name'] ?? ''));
        if ($scopeDeptName === '' && !empty($scopeFilters['department_id'])) {
            $dStmt = $this->pdo->prepare('SELECT `name` FROM `departments` WHERE `id` = ? LIMIT 1');
            $dStmt->execute([(int) $scopeFilters['department_id']]);
            $scopeDeptName = (string) ($dStmt->fetchColumn() ?: '');
        }
        $isParcelPartition = strcasecmp($scopeDeptName, 'Parcel') === 0;
        $isSalesPartition = in_array($scopeDeptName, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order'], true);
        $isRtoPartition = strcasecmp($scopeDeptName, 'RTO') === 0;
        $queuedPendingExpr = ($isSalesPartition || $isParcelPartition || $isRtoPartition)
            ? $this->nonHrQueuedCondition()
            : "EXISTS (SELECT 1 FROM `outbound_call_jobs` jq_sp WHERE jq_sp.lead_id = l.id AND jq_sp.status IN ('queued','sending','uncertain'))";
        $notReceivedExpr = ($isSalesPartition || $isParcelPartition || $isRtoPartition)
            ? $this->nonHrNotReceivedCondition()
            : "(l.call_status = 'Not Received' OR l.department_stage = 'Not Received')";
        $oldPendingExpr = $isRtoPartition
            ? "(l.department_stage = 'Old Customer Pending Call' OR (l.created_at < ? AND l.department_stage IN ('Pending Call','Not Received','Call Failed')))"
            : "l.department_stage = 'Old Pending Followup' OR (l.created_at < ? AND l.department_stage IN ('Sales Customer','Failed Payment','Pending Call','Not Received','Call Failed','On the Way','Hold'))";
        $interestedExpr = $isSalesPartition
            ? $this->salesPartitionInterestedSql()
            : "(l.department_stage = 'Interested' OR l.call_status = 'Interested')";
        $notInterestedExpr = $isSalesPartition
            ? $this->salesPartitionNotInterestedSql()
            : "(l.call_status = 'Not Interested' OR l.department_stage = 'Not Interested')";
        $otherReceivedExpr = $isSalesPartition ? $this->salesPartitionOtherReceivedSql() : '0';
        $allDoneExpr = $isParcelPartition ? $this->parcelAllDoneSql() : "l.department_stage = 'All Done'";
        $orderCancelledExpr = $isParcelPartition
            ? ('(' . $this->nonHrReceivedCondition() . " AND l.department_stage = 'Order Cancelled')")
            : "l.department_stage = 'Order Cancelled'";
        $otherProblemExpr = $isParcelPartition
            ? $this->parcelOtherProblemSql()
            : "l.department_stage = 'Other Problem'";
        $deliveredExpr = $isParcelPartition
            ? ('(' . $this->nonHrReceivedCondition() . " AND l.department_stage = 'Delivered')")
            : "l.department_stage = 'Delivered'";

        $sql =
            "SELECT COUNT(*) AS total_data,
                    SUM(CASE WHEN " . $this->nonHrReceivedCondition() . " THEN 1 ELSE 0 END) AS call_received,
                    SUM(CASE WHEN {$queuedPendingExpr} THEN 1 ELSE 0 END) AS queued_pending,
                    SUM(CASE WHEN (l.call_status = 'Not Received' OR l.department_stage = 'Not Received') AND " . $this->latestDepartmentCallAtSql() . " BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_not_received,
                    SUM(CASE WHEN {$notReceivedExpr} THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN {$interestedExpr} THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN {$notInterestedExpr} THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN {$otherReceivedExpr} THEN 1 ELSE 0 END) AS other_received,
                    SUM(CASE WHEN l.call_status = 'Wrong Number' OR l.department_stage = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_number,
                    SUM(CASE WHEN l.department_stage = 'Order Done' THEN 1 ELSE 0 END) AS order_done,
                    SUM(CASE WHEN l.department_stage IN ('Final Customer Order', 'Final Customer Next Day') THEN 1 ELSE 0 END) AS next_day_followup,
                    SUM(CASE WHEN {$oldPendingExpr} THEN 1 ELSE 0 END) AS old_pending,
                    SUM(CASE WHEN {$orderCancelledExpr} THEN 1 ELSE 0 END) AS order_cancelled,
                    SUM(CASE WHEN {$otherProblemExpr} THEN 1 ELSE 0 END) AS other_problem,
                    SUM(CASE WHEN {$allDoneExpr} THEN 1 ELSE 0 END) AS all_done,
                    SUM(CASE WHEN {$deliveredExpr} THEN 1 ELSE 0 END) AS delivered,
                    SUM(CASE WHEN l.department_stage = 'Failed Payment' OR l.custom_fields_json LIKE '%\"lead_type\":\"Failed Payment\"%' THEN 1 ELSE 0 END) AS failed_payment_count,
                    SUM(CASE WHEN " . $this->parcelHoldConditionSql() . " THEN 1 ELSE 0 END) AS hold_count,
                    SUM(CASE WHEN " . $this->locationChangedConditionSql() . " THEN 1 ELSE 0 END) AS location_changed
             FROM `leads` l
             INNER JOIN `departments` d ON d.id = l.department_id
             $whereSql";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$todayStartUtc, $todayEndUtc, $todayStartUtc], $params));
        $row = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $total = (int) ($row['total_data'] ?? 0);
        $failedPaymentCount = (int) ($row['failed_payment_count'] ?? 0);
        $holdCount = (int) ($row['hold_count'] ?? 0);
        return [
            'total_data' => $total,
            'call_received' => (int) ($row['call_received'] ?? 0),
            'queued_pending' => (int) ($row['queued_pending'] ?? 0),
            'today_not_received' => (int) ($row['today_not_received'] ?? 0),
            'not_received' => (int) ($row['not_received'] ?? 0),
            'interested' => (int) ($row['interested'] ?? 0),
            'not_interested' => (int) ($row['not_interested'] ?? 0),
            'other_received' => (int) ($row['other_received'] ?? 0),
            'wrong_number' => (int) ($row['wrong_number'] ?? 0),
            'order_done' => (int) ($row['order_done'] ?? 0),
            'next_day_followup' => (int) ($row['next_day_followup'] ?? 0),
            'old_pending' => (int) ($row['old_pending'] ?? 0),
            'order_cancelled' => (int) ($row['order_cancelled'] ?? 0),
            'other_problem' => (int) ($row['other_problem'] ?? 0),
            'all_done' => (int) ($row['all_done'] ?? 0),
            'delivered' => (int) ($row['delivered'] ?? 0),
            'failed_payment_count' => $failedPaymentCount,
            'sales_customer_count' => max(0, $total - $failedPaymentCount),
            'hold_count' => $holdCount,
            'on_the_way_count' => max(0, $total - $holdCount),
            'location_changed' => (int) ($row['location_changed'] ?? 0),
        ];
    }

    private function parcelHoldConditionSql(): string
    {
        return "(COALESCE(l.department_stage, '') = 'Hold' OR COALESCE(l.custom_fields_json, '') LIKE '%\"lead_type\":\"Hold\"%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"parcel_status\":\"Hold\"%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"workflow_stage\":\"Hold\"%')";
    }

    private function parcelAllDoneSql(): string
    {
        return '(' . $this->nonHrReceivedCondition() . " AND COALESCE(l.department_stage, '') = 'All Done')";
    }

    private function parcelOtherProblemSql(): string
    {
        return '(' . $this->nonHrReceivedCondition() . " AND COALESCE(l.department_stage, '') NOT IN ('Order Cancelled', 'All Done', 'Delivered'))";
    }

    private function locationChangedConditionSql(): string
    {
        return "(COALESCE(l.department_stage, '') = 'Location Changed' OR COALESCE(l.custom_fields_json, '') LIKE '%\"location_changed\":\"1\"%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"location_changed\":true%' OR COALESCE(l.custom_fields_json, '') LIKE '%\"location_changed\":\"true\"%')";
    }

    /**
     * Matches non-HR leads that are still queued or waiting for their call outcome
     * (not answered yet, and either waiting in an active outbound job or uncalled with zero failed-call evidence).
     */
    private function nonHrQueuedCondition(): string
    {
        return '(NOT ' . $this->nonHrReceivedCondition() . " AND (
            EXISTS (
                SELECT 1 FROM `outbound_call_jobs` jq_sp
                WHERE jq_sp.lead_id = l.id
                  AND jq_sp.status IN ('queued', 'sending', 'uncertain')
            )
            OR (
                COALESCE(l.call_status, '') IN ('', 'Pending Call', 'Not Called', 'Queued')
                AND COALESCE(l.department_stage, '') NOT IN ('Not Received', 'Call Failed', 'Wrong Number', 'Dispatch Failed', 'Old Pending Followup')
                AND NOT EXISTS (
                    SELECT 1 FROM `calls` cf_sp
                    WHERE cf_sp.lead_id = l.id
                      AND cf_sp.department_id = l.department_id
                      AND cf_sp.deleted_at IS NULL
                      AND LOWER(cf_sp.status) IN ('failed', 'no-answer', 'not_answered', 'busy', 'missed', 'cancelled', 'canceled', 'error')
                )
                AND NOT EXISTS (
                    SELECT 1 FROM `outbound_call_jobs` jf_sp
                    WHERE jf_sp.lead_id = l.id
                      AND jf_sp.status = 'failed'
                )
            )
        ))";
    }

    /** Matches non-HR leads whose call actually ran/failed and was not received (never includes queued/uncalled leads). */
    private function nonHrNotReceivedCondition(): string
    {
        return '(NOT ' . $this->nonHrReceivedCondition() . ' AND NOT ' . $this->nonHrQueuedCondition() . ')';
    }

    /** Matches every non-HR lead whose call was answered or reached an answered post-call stage. */
    private function nonHrReceivedCondition(): string
    {
        return "(COALESCE(l.department_stage, '') <> 'Wrong Number' AND (
            (COALESCE(l.call_status, '') IN ('Call Received', 'Interview Interested', 'Not Interested') AND COALESCE(l.department_stage, '') <> 'Wrong Number')
            OR COALESCE(l.department_stage, '') IN (
                'Call Received', 'Interested', 'Order Done', 'Delivered', 'Order Cancelled',
                'Final Customer Order', 'Final Customer Next Day', 'Today Final Order',
                'Today Final', 'Next Follow-up', 'Agree to Order Receive',
                'Final Order Cancelled', 'Satisfied', 'Not Satisfied',
                'Complaint Registered', 'Executive Related Problem',
                'Parcel Related Problem', 'Product Related Problem',
                'All Done', 'Other Problem', 'Not Interested',
                'Open', 'In Progress', 'Waiting for Customer', 'Escalated', 'Resolved'
            )
            OR (COALESCE(l.call_status, '') NOT IN ('Not Received', 'Call Failed', 'Wrong Number')
                AND COALESCE(l.department_stage, '') NOT IN ('Not Received', 'Call Failed', 'Wrong Number')
                AND EXISTS (
                SELECT 1 FROM `calls` cr_sp
                WHERE cr_sp.lead_id = l.id
                  AND cr_sp.department_id = l.department_id
                  AND cr_sp.deleted_at IS NULL
                  AND LOWER(cr_sp.status) IN ('completed', 'ended', 'user-ended', 'agent-ended', 'success')
                  AND COALESCE((SELECT cl_sp.status_assigned FROM `call_logs` cl_sp WHERE cl_sp.call_id = cr_sp.id ORDER BY cl_sp.id DESC LIMIT 1), '') NOT IN ('Pending Call', 'Call Failed', 'Not Received', 'Wrong Number')
            ))
        ))";
    }

    public function isSalesOrPaymentInterestedLead(int $leadId): bool
    {
        if ($leadId <= 0) {
            return false;
        }
        $salesWin = $this->salesWindowSqlForDepartmentId(0, 'Sales');
        $winCond = $salesWin['sql'] !== '' ? (' AND (d.name <> \'Sales\' OR (' . preg_replace('/^\s*AND\s+/i', '', $salesWin['sql']) . '))') : '';
        $sql = "SELECT 1 FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                WHERE l.id = ? AND l.deleted_at IS NULL
                  AND d.name IN ('Sales', 'Field Payment')"
            . $winCond
            . ' AND ' . $this->salesPartitionInterestedSql()
            . ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$leadId], $salesWin['params']));
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Returns source lead IDs counted inside Sales INTERESTED + Field Payment INTERESTED
     * that have not yet been mirrored into Final Customer Sales.
     *
     * @return list<int>
     */
    public function unroutedInterestedLeadIdsForFinalSales(int $fcDeptId, int $limit = 2000): array
    {
        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $extConcatExpr = $isSqlite
            ? "('final-sales:source-lead:' || l.id)"
            : "CONCAT('final-sales:source-lead:', l.id)";
        $salesWin = $this->salesWindowSqlForDepartmentId(0, 'Sales');
        $winCond = $salesWin['sql'] !== '' ? (' AND (d.name <> \'Sales\' OR (' . preg_replace('/^\s*AND\s+/i', '', $salesWin['sql']) . '))') : '';

        $sql = "SELECT l.id
                FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                WHERE l.deleted_at IS NULL
                  AND d.name IN ('Sales', 'Field Payment')"
            . $winCond
            . ' AND ' . $this->salesPartitionInterestedSql()
            . " AND NOT EXISTS (
                      SELECT 1 FROM `leads` fc
                      WHERE fc.department_id = ?
                        AND fc.deleted_at IS NULL
                        AND fc.external_id = {$extConcatExpr}
                  )
                ORDER BY l.id DESC
                LIMIT ?";

        $params = array_merge($salesWin['params'], [$fcDeptId]);
        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, max(1, min(5000, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private function salesPartitionNotInterestedSql(): string
    {
        return '(' . $this->nonHrReceivedCondition() . " AND (l.department_stage = 'Not Interested' OR (COALESCE(l.department_stage, '') NOT IN ('Order Done','Final Customer Order','Final Customer Next Day','Today Final','Today Final Order','Next Follow-up','Interested') AND l.call_status = 'Not Interested')))";
    }

    private function salesPartitionInterestedSql(): string
    {
        return '(' . $this->nonHrReceivedCondition() . " AND COALESCE(l.department_stage, '') = 'Interested')";
    }

    private function salesPartitionOtherReceivedSql(): string
    {
        return '(' . $this->nonHrReceivedCondition()
            . ' AND NOT ' . $this->salesPartitionInterestedSql()
            . ' AND NOT ' . $this->salesPartitionNotInterestedSql()
            . " AND COALESCE(l.department_stage, '') NOT IN ('Order Done','Final Customer Order','Final Customer Next Day','Today Final','Today Final Order','Next Follow-up'))";
    }

    /**
     * @return array<string, int>
     */
    public function dailyCountsForMonth(int $departmentId, string $ym): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = substr(Clock::istTodayDate(), 0, 7);
        }
        $firstDay = $ym . '-01';
        $lastDay = (new \DateTimeImmutable($firstDay, new \DateTimeZone('Asia/Kolkata')))->format('Y-m-t');
        [$startUtc, $endUtc] = Clock::istRangeUtc($firstDay, $lastDay);

        $stmt = $this->pdo->prepare(
            'SELECT `created_at` FROM `leads` WHERE `department_id` = ? AND `deleted_at` IS NULL AND `created_at` BETWEEN ? AND ?'
        );
        $stmt->execute([$departmentId, $startUtc, $endUtc]);
        $counts = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $utcStr) {
            $day = Clock::formatUtcToIst((string) $utcStr, 'Y-m-d');
            if ($day !== '') {
                $counts[$day] = ($counts[$day] ?? 0) + 1;
            }
        }
        return $counts;
    }

    public function queueTwoDayFollowUps(int $departmentId, bool $requireConsent = false): int
    {
        $twoDaysIst = (new \DateTimeImmutable('+2 days', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
        $sql = "SELECT `id` FROM `leads`
                WHERE `department_id` = ? AND `deleted_at` IS NULL
                  AND `call_status` = 'Not Interested' AND `do_not_call` = 0
                  AND (`follow_up_date` IS NULL OR `follow_up_date` = '')"
            . ($requireConsent ? ' AND `followup_consent` = 1' : '');

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$departmentId]);
        $leadIds = $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $count = 0;
        $now = Clock::utcNow();

        foreach ($leadIds as $lidRaw) {
            $lid = (int) $lidRaw;
            $upd = $this->pdo->prepare(
                'UPDATE `leads` SET `follow_up_date` = ?, `interest_summary` = ?, `updated_at` = ? WHERE `id` = ? AND `department_id` = ?'
            );
            $upd->execute([
                $twoDaysIst,
                'Follow-up scheduled for ' . $twoDaysIst . ' (operator-queued re-engagement).',
                $now,
                $lid,
                $departmentId,
            ]);

            // A re-engagement call is not an interview appointment. The follow-up
            // date lives on the lead and must never create a calendar slot.
            $count++;
        }
        return $count;
    }
}
