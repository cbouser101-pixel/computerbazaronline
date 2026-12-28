<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
use PDO;

final class AnalyticsService
{
    private const REPORTABLE_LEAD = "l.deleted_at IS NULL AND LOWER(TRIM(l.name)) <> 'name unavailable'";
    private PDO $pdo;
    private InterviewRepository $interviews;

    public function __construct(PDO $pdo, InterviewRepository $interviews)
    {
        $this->pdo = $pdo;
        $this->interviews = $interviews;
    }

    /** Actual call attempts and lead cohorts, grouped by department and stored source. */
    public function performanceReport(string $timeframe = 'all'): array
    {
        $timeframe = in_array($timeframe, ['today', 'yesterday', '7d', '30d', 'all'], true) ? $timeframe : 'all';
        $range = null;
        if ($timeframe === 'today') {
            $range = Clock::istDayRangeUtc();
        } elseif ($timeframe === 'yesterday') {
            $day = Clock::istNow()->modify('-1 day')->format('Y-m-d');
            $range = Clock::istDayRangeUtc($day);
        } elseif ($timeframe === '7d' || $timeframe === '30d') {
            $days = $timeframe === '7d' ? 6 : 29;
            $from = Clock::istNow()->modify('-' . $days . ' days')->format('Y-m-d');
            $range = Clock::istRangeUtc($from, Clock::istTodayDate());
        }
        $leadTime = $range !== null ? ' AND l.created_at BETWEEN ? AND ?' : '';
        $callTime = $range !== null ? ' AND c.started_at BETWEEN ? AND ?' : '';
        $params = $range ?? [];

        $departments = [];
        foreach ($this->pdo->query("SELECT id, name, group_key FROM `departments` WHERE enabled = 1 ORDER BY id")->fetchAll() as $department) {
            $id = (int) $department['id'];
            $departments[$id] = ['id' => $id, 'name' => (string) $department['name'],
                'group' => (string) $department['group_key'], 'leads' => 0,
                'pending' => 0, 'interested' => 0, 'not_interested' => 0, 'wrong_number' => 0,
                'interviews' => 0, 'interviews_today' => 0, 'confirmed' => 0, 'confirmed_today' => 0, 'interview_stages' => [], 'calls' => 0, 'completed' => 0,
                'failed' => 0, 'no_answer' => 0, 'recorded' => 0, 'duration' => 0,
                'pending_calls' => 0, 'interested_calls' => 0, 'not_interested_calls' => 0, 'wrong_number_calls' => 0,
                'sources' => []];
        }
        $sourceTemplate = ['leads' => 0, 'pending' => 0,
            'interested' => 0, 'not_interested' => 0, 'wrong_number' => 0,
            'calls' => 0, 'completed' => 0, 'failed' => 0, 'no_answer' => 0, 'recorded' => 0,
            'pending_calls' => 0, 'interested_calls' => 0, 'not_interested_calls' => 0, 'wrong_number_calls' => 0];
        $leadSql = "SELECT l.department_id, COALESCE(NULLIF(TRIM(l.source), ''), 'Unspecified') AS source,
                    COUNT(*) AS leads,
                    SUM(CASE WHEN l.call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN l.call_status = 'Not Interested' THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN l.call_status = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_number
                    FROM `leads` l WHERE " . self::REPORTABLE_LEAD . " $leadTime
                    GROUP BY l.department_id, l.source";
        $stmt = $this->pdo->prepare($leadSql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['department_id'];
            if (!isset($departments[$id])) { continue; }
            $source = (string) $row['source'];
            $departments[$id]['sources'][$source] ??= $sourceTemplate;
            foreach (['leads', 'pending', 'interested', 'not_interested', 'wrong_number'] as $key) {
                $departments[$id][$key] += (int) $row[$key];
                $departments[$id]['sources'][$source][$key] += (int) $row[$key];
            }
        }

        // Attribute only when the call's actual number matches its linked lead.
        $contactNumber = "CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END";
        $receivedCondition = CallRepository::outcomeStageCondition('Call Received');
        $failedCondition = CallRepository::outcomeStageCondition('Call Failed');
        $notReceivedCondition = CallRepository::outcomeStageCondition('Not Received');
        $pendingCondition = CallRepository::outcomeStageCondition('Pending Call');
        $interestedCondition = CallRepository::outcomeStageCondition('Interview Interested');
        $notInterestedCondition = CallRepository::outcomeStageCondition('Not Interested');
        $wrongNumberCondition = CallRepository::outcomeStageCondition('Wrong Number');
        $hrDeptRow = $this->pdo->query("SELECT `id`, `vozon_agent_id` FROM `departments` WHERE `name` = 'HR Calling' LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
        $hrDeptId = (int) ($hrDeptRow['id'] ?? 0);
        $hrBoundAgent = trim((string) ($hrDeptRow['vozon_agent_id'] ?? ''));
        $hrAgentSql = ($hrDeptId > 0 && $hrBoundAgent !== '') ? ' AND (c.department_id <> ? OR c.agent_id = ?)' : '';
        $hrAgentParams = ($hrDeptId > 0 && $hrBoundAgent !== '') ? [$hrDeptId, $hrBoundAgent] : [];
        $callSql = "SELECT c.department_id, COALESCE(NULLIF(TRIM(l.source), ''), 'Unattributed') AS source,
                    COUNT(*) AS calls,
                    SUM(CASE WHEN $receivedCondition THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN $failedCondition THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN $notReceivedCondition THEN 1 ELSE 0 END) AS no_answer,
                    SUM(CASE WHEN $pendingCondition THEN 1 ELSE 0 END) AS pending_calls,
                    SUM(CASE WHEN $interestedCondition THEN 1 ELSE 0 END) AS interested_calls,
                    SUM(CASE WHEN $notInterestedCondition THEN 1 ELSE 0 END) AS not_interested_calls,
                    SUM(CASE WHEN $wrongNumberCondition THEN 1 ELSE 0 END) AS wrong_number_calls,
                    SUM(CASE WHEN c.recording_url IS NOT NULL AND c.recording_url <> '' THEN 1 ELSE 0 END) AS recorded,
                    SUM(c.duration_sec) AS duration
                    FROM `calls` c LEFT JOIN `leads` l ON l.id = c.lead_id AND LOWER(TRIM(l.name)) <> 'name unavailable' AND l.deleted_at IS NULL
                    AND SUBSTR(l.phone_e164, -10) = SUBSTR($contactNumber, -10)
                    WHERE c.deleted_at IS NULL
                      AND c.department_id IN (SELECT id FROM `departments` WHERE enabled = 1) $hrAgentSql $callTime
                    GROUP BY c.department_id, COALESCE(NULLIF(TRIM(l.source), ''), 'Unattributed')";
        $stmt = $this->pdo->prepare($callSql);
        $stmt->execute(array_merge($hrAgentParams, $params));
        $unassignedCalls = 0;
        $unassignedTotals = ['completed' => 0, 'failed' => 0, 'no_answer' => 0, 'recorded' => 0,
            'pending_calls' => 0, 'interested_calls' => 0, 'not_interested_calls' => 0, 'wrong_number_calls' => 0];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['department_id'];
            if (!isset($departments[$id])) {
                $unassignedCalls += (int) $row['calls'];
                foreach ($unassignedTotals as $key => $_) { $unassignedTotals[$key] += (int) $row[$key]; }
                continue;
            }
            $source = (string) $row['source'];
            $departments[$id]['sources'][$source] ??= $sourceTemplate;
            foreach (['calls', 'completed', 'failed', 'no_answer', 'recorded', 'pending_calls',
                'interested_calls', 'not_interested_calls', 'wrong_number_calls'] as $key) {
                $departments[$id][$key] += (int) $row[$key];
                $departments[$id]['sources'][$source][$key] += (int) $row[$key];
            }
            $departments[$id]['duration'] += (int) $row['duration'];
        }

        // Interview records are a separate, actual pipeline; do not infer them from call status.
        $interviewTime = $range !== null ? ' AND i.created_at BETWEEN ? AND ?' : '';
        $stmt = $this->pdo->prepare("SELECT l.department_id, i.stage, COUNT(*) AS interviews,
                    SUM(CASE WHEN i.scheduled_date = ? AND i.stage IN ('Scheduled', 'Today Final Confirmed') THEN 1 ELSE 0 END) AS interviews_today,
                    SUM(CASE WHEN i.scheduled_date = ? AND i.stage = 'Today Final Confirmed' THEN 1 ELSE 0 END) AS confirmed_today
                    FROM `interviews` i JOIN `leads` l ON l.id = i.lead_id
                    JOIN `departments` d ON d.id = l.department_id AND d.name = 'HR Interview'
                    WHERE " . self::REPORTABLE_LEAD . " $interviewTime GROUP BY l.department_id, i.stage");
        $stmt->execute(array_merge([Clock::istTodayDate(), Clock::istTodayDate()], $params));
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['department_id'];
            if (isset($departments[$id])) {
                $stage = (string) $row['stage'];
                $count = (int) $row['interviews'];
                $departments[$id]['interviews'] += $count;
                $departments[$id]['interviews_today'] += (int) $row['interviews_today'];
                $departments[$id]['confirmed_today'] += (int) $row['confirmed_today'];
                $departments[$id]['interview_stages'][$stage] = $count;
                if ($stage === 'Today Final Confirmed') {
                    $departments[$id]['confirmed'] += $count;
                }
            }
        }
        $totals = ['leads' => 0, 'calls' => $unassignedCalls,
            'completed' => $unassignedTotals['completed'], 'failed' => $unassignedTotals['failed'],
            'no_answer' => $unassignedTotals['no_answer'], 'recorded' => $unassignedTotals['recorded'], 'interviews' => 0,
            'pending_calls' => $unassignedTotals['pending_calls'], 'interested_calls' => $unassignedTotals['interested_calls'],
            'not_interested_calls' => $unassignedTotals['not_interested_calls'], 'wrong_number_calls' => $unassignedTotals['wrong_number_calls']];
        foreach ($departments as &$department) {
            ksort($department['sources']);
            foreach (array_keys($totals) as $key) { $totals[$key] += $department[$key]; }
        }
        unset($department);
        return ['timeframe' => $timeframe, 'departments' => array_values($departments),
            'totals' => $totals, 'unassigned_calls' => $unassignedCalls];
    }

    /**
     * @return array{
     *   timeframe: string,
     *   call_matrix: array<string, array<string, int>>,
     *   totals_call: array<string, int>,
     *   interview_matrix: array<string, int>,
     *   department_overview: list<array<string, mixed>>,
     *   business_overview: list<array<string, mixed>>
     * }
     */
    private static function matrixBucketForSource(?string $raw): string
    {
        $norm = SourceCatalog::normalize($raw);
        if ($norm === SourceCatalog::SOURCE_FB) {
            return 'fb';
        }
        if ($norm === SourceCatalog::SOURCE_WORKINDIA) {
            return 'workindia';
        }
        if (in_array($norm, [SourceCatalog::SOURCE_JOB_HAI, SourceCatalog::SOURCE_APNA, SourceCatalog::SOURCE_NAUKRI], true)) {
            return 'portals';
        }
        return 'other';
    }

    /**
     * @return array<string, mixed>
     */
    public function executiveMatrices(string $timeframe = 'all', bool $includeExtended = true): array
    {
        $timeframe = in_array($timeframe, ['today', 'yesterday', '7d', '30d', 'all'], true) ? $timeframe : 'all';
        $cachePath = null;
        $cacheSig = null;
        if (PHP_SAPI !== 'cli') {
            $cacheSig = $this->liveMatrixSignature($timeframe, $includeExtended);
            $cacheDir = dirname(__DIR__, 2) . '/storage/cache';
            $cachePath = $cacheDir . '/exec_matrices_' . $timeframe . '_' . ($includeExtended ? 'ext' : 'core') . '.json';
            if (is_file($cachePath)) {
                $raw = @file_get_contents($cachePath);
                $decoded = is_string($raw) ? json_decode($raw, true) : null;
                if (is_array($decoded) && ($decoded['sig'] ?? '') === $cacheSig && is_array($decoded['data'] ?? null)) {
                    return $decoded['data'];
                }
            }
        }

        $bucketDefs = [
            'fb' => ['label' => 'Job FB Data', 'source_query' => SourceCatalog::SOURCE_FB],
            'workindia' => ['label' => 'WorkIndia Data', 'source_query' => SourceCatalog::SOURCE_WORKINDIA],
            'other' => ['label' => 'Other Data', 'source_query' => SourceCatalog::SOURCE_OTHER],
            'portals' => ['label' => 'Job Hai / Apna App / Naukri', 'source_query' => SourceCatalog::SOURCE_JOB_HAI],
        ];
        $emptyRow = [
            'leads_total' => 0,
            'leads_today' => 0,
            'calls_total' => 0,
            'calls_today' => 0,
            'pending_call' => 0,
            'call_failed' => 0,
            'not_received' => 0,
            'today_not_received' => 0,
            'call_received' => 0,
            'wrong_number' => 0,
            'interview_interested' => 0,
            'interested_people' => 0,
            'not_interested' => 0,
            'old_data_followup' => 0,
        ];
        $sourceSheet = [];
        foreach ($bucketDefs as $key => $meta) {
            $sourceSheet[$key] = ['key' => $key, 'label' => $meta['label'], 'source_query' => $meta['source_query']] + $emptyRow;
        }
        $sourceTotals = $emptyRow;

        $callMatrix = [];
        $totalsCall = [
            'total_data' => 0,
            'total_calls' => 0,
            'pending_call' => 0,
            'call_failed' => 0,
            'not_received' => 0,
            'call_received' => 0,
            'wrong_number' => 0,
            'interview_interested' => 0,
            'not_interested' => 0,
        ];
        foreach (SourceCatalog::CANONICAL_SOURCES as $src) {
            $callMatrix[$src] = $totalsCall;
        }

        $whereTime = '';
        $params = [];
        if ($timeframe === 'today') {
            [$s, $e] = Clock::istDayRangeUtc();
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        } elseif ($timeframe === 'yesterday') {
            $yestIst = Clock::istNow()->modify('-1 day')->format('Y-m-d');
            [$s, $e] = Clock::istDayRangeUtc($yestIst);
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        } elseif ($timeframe === '7d') {
            $fromIst = Clock::istNow()->modify('-6 days')->format('Y-m-d');
            [$s, $e] = Clock::istRangeUtc($fromIst, Clock::istTodayDate());
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        } elseif ($timeframe === '30d') {
            $fromIst = Clock::istNow()->modify('-29 days')->format('Y-m-d');
            [$s, $e] = Clock::istRangeUtc($fromIst, Clock::istTodayDate());
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        }

        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $todayIst = Clock::istTodayDate();

        $sql = "SELECT COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data') AS source,
                       COUNT(*) AS total_data,
                       SUM(CASE WHEN l.created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_data,
                       SUM(CASE WHEN l.call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending_call
                FROM `leads` l
                WHERE l.deleted_at IS NULL
                  AND l.department_id IN (SELECT id FROM `departments` WHERE name IN ('HR Calling', 'HR Interview')) $whereTime
                GROUP BY COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data')";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_merge([$todayStartUtc, $todayEndUtc], $params));
        foreach ($stmt->fetchAll() as $row) {
            $src = SourceCatalog::normalize((string) $row['source']);
            $callMatrix[$src] ??= $totalsCall;
            $callMatrix[$src]['total_data'] += (int) $row['total_data'];
            $callMatrix[$src]['pending_call'] += (int) $row['pending_call'];
            $totalsCall['total_data'] += (int) $row['total_data'];
            $totalsCall['pending_call'] += (int) $row['pending_call'];

            $bKey = self::matrixBucketForSource((string) $row['source']);
            $sourceSheet[$bKey]['leads_total'] += (int) $row['total_data'];
            $sourceSheet[$bKey]['leads_today'] += (int) $row['today_data'];
            $sourceSheet[$bKey]['pending_call'] += (int) $row['pending_call'];
            $sourceTotals['leads_total'] += (int) $row['total_data'];
            $sourceTotals['leads_today'] += (int) $row['today_data'];
            $sourceTotals['pending_call'] += (int) $row['pending_call'];
        }

        $callWhereTime = str_replace('l.created_at', 'c.started_at', $whereTime);
        $received = CallRepository::outcomeStageCondition('Call Received');
        $pending = CallRepository::outcomeStageCondition('Pending Call');
        $failed = CallRepository::outcomeStageCondition('Call Failed');
        $notReceived = CallRepository::outcomeStageCondition('Not Received');
        $interested = CallRepository::outcomeStageCondition('Interview Interested');
        $notInterested = CallRepository::outcomeStageCondition('Not Interested');
        $wrongNumber = CallRepository::outcomeStageCondition('Wrong Number');
        $contactNumber = "CASE WHEN c.direction = 'inbound' THEN c.from_number ELSE c.to_number END";
        $hrBoundAgent = trim((string) ($this->pdo->query("SELECT `vozon_agent_id` FROM `departments` WHERE `name` = 'HR Calling' LIMIT 1")->fetchColumn() ?: ''));
        $hrAgentSql = $hrBoundAgent !== '' ? ' AND c.agent_id = ?' : '';
        $hrAgentParams = $hrBoundAgent !== '' ? [$hrBoundAgent] : [];
        $callSql = "SELECT COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data') AS source,
                          COUNT(*) AS total_calls,
                          SUM(CASE WHEN c.started_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS today_calls,
                          SUM(CASE WHEN c.started_at BETWEEN ? AND ? AND NOT ($received) AND NOT ($pending) THEN 1 ELSE 0 END) AS today_not_received,
                          SUM(CASE WHEN $received THEN 1 ELSE 0 END) AS call_received,
                          SUM(CASE WHEN $failed THEN 1 ELSE 0 END) AS call_failed,
                          SUM(CASE WHEN $notReceived THEN 1 ELSE 0 END) AS not_received,
                          SUM(CASE WHEN $interested THEN 1 ELSE 0 END) AS interview_interested,
                          COUNT(DISTINCT CASE WHEN $interested AND c.lead_id IS NOT NULL AND c.lead_id > 0 THEN c.lead_id ELSE NULL END) AS interested_people,
                          SUM(CASE WHEN $notInterested THEN 1 ELSE 0 END) AS not_interested,
                          SUM(CASE WHEN $wrongNumber THEN 1 ELSE 0 END) AS wrong_number
                    FROM `calls` c
                    LEFT JOIN `leads` l ON l.id = c.lead_id AND l.deleted_at IS NULL
                      AND SUBSTR(l.phone_e164, -10) = SUBSTR($contactNumber, -10)
                    WHERE c.deleted_at IS NULL AND c.department_id IN
                      (SELECT id FROM departments WHERE name = 'HR Calling') $hrAgentSql $callWhereTime
                    GROUP BY COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data')";
        $stmt = $this->pdo->prepare($callSql);
        $stmt->execute(array_merge([$todayStartUtc, $todayEndUtc, $todayStartUtc, $todayEndUtc], $hrAgentParams, $params));
        foreach ($stmt->fetchAll() as $row) {
            $src = SourceCatalog::normalize((string) $row['source']);
            $callMatrix[$src] ??= $totalsCall;
            foreach (['total_calls', 'call_received', 'call_failed', 'not_received', 'interview_interested', 'not_interested', 'wrong_number'] as $key) {
                $callMatrix[$src][$key] += (int) $row[$key];
                $totalsCall[$key] += (int) $row[$key];
            }

            $bKey = self::matrixBucketForSource((string) $row['source']);
            $sourceSheet[$bKey]['calls_total'] += (int) $row['total_calls'];
            $sourceSheet[$bKey]['calls_today'] += (int) $row['today_calls'];
            $sourceSheet[$bKey]['today_not_received'] += (int) $row['today_not_received'];
            $sourceSheet[$bKey]['call_received'] += (int) $row['call_received'];
            $sourceSheet[$bKey]['call_failed'] += (int) $row['call_failed'];
            $sourceSheet[$bKey]['not_received'] += (int) $row['not_received'];
            $sourceSheet[$bKey]['interview_interested'] += (int) $row['interview_interested'];
            $sourceSheet[$bKey]['interested_people'] += (int) $row['interested_people'];
            $sourceSheet[$bKey]['not_interested'] += (int) $row['not_interested'];
            $sourceSheet[$bKey]['wrong_number'] += (int) $row['wrong_number'];

            $sourceTotals['calls_total'] += (int) $row['total_calls'];
            $sourceTotals['calls_today'] += (int) $row['today_calls'];
            $sourceTotals['today_not_received'] += (int) $row['today_not_received'];
            $sourceTotals['call_received'] += (int) $row['call_received'];
            $sourceTotals['call_failed'] += (int) $row['call_failed'];
            $sourceTotals['not_received'] += (int) $row['not_received'];
            $sourceTotals['interview_interested'] += (int) $row['interview_interested'];
            $sourceTotals['interested_people'] += (int) $row['interested_people'];
            $sourceTotals['not_interested'] += (int) $row['not_interested'];
            $sourceTotals['wrong_number'] += (int) $row['wrong_number'];
        }

        // Compute Old Data Followup per source (same rule as HR Calling Old Data Followup card)
        $latestInterestedAt = "COALESCE((SELECT MAX(ec.started_at) FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
            WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
              AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
              AND el.status_assigned = 'Interview Interested'), l.created_at)";
        $oldFollowupSql = "SELECT COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data') AS source, COUNT(*) AS cnt
            FROM `interviews` i
            INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
            WHERE EXISTS (
                SELECT 1 FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
                WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
                  AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
                  AND el.status_assigned = 'Interview Interested'
            )
              AND $latestInterestedAt < ?
              AND (i.scheduled_date IS NULL OR i.scheduled_date < ?)
              AND i.stage NOT IN ('Cancelled', 'Today Final Confirmed', 'Completed')
            GROUP BY COALESCE(NULLIF(TRIM(l.source), ''), 'Other Data')";
        $oldStmt = $this->pdo->prepare($oldFollowupSql);
        $oldStmt->execute([$todayStartUtc, $todayIst]);
        foreach ($oldStmt->fetchAll() as $oldRow) {
            $bKey = self::matrixBucketForSource((string) $oldRow['source']);
            $cnt = (int) ($oldRow['cnt'] ?? 0);
            $sourceSheet[$bKey]['old_data_followup'] += $cnt;
            $sourceTotals['old_data_followup'] += $cnt;
        }

        $interviewBoard = $this->interviews->filteredBoardCounts();
        $intCounts = $this->interviews->summaryCounts('', '', '', '', $interviewBoard);
        $callRepo = new CallRepository($this->pdo);
        $ivFilters = ['lead_ids' => $interviewBoard['lead_ids']];
        $ivCallAll = $callRepo->scopedOutcomeSummary(null, $ivFilters);
        $ivCallToday = $callRepo->scopedOutcomeSummary(null, $ivFilters + ['date_preset' => 'today']);
        $interviewSheet = [
            'interested_candidates' => (int) ($interviewBoard['interested'] ?? 0),
            'call_received' => (int) ($ivCallAll['Call Received'] ?? 0),
            'today_call_not_received' => max(0, (int) ($ivCallToday['total'] ?? 0) - (int) ($ivCallToday['Call Received'] ?? 0) - (int) ($ivCallToday['Pending Call'] ?? 0)),
            'today_total' => (int) ($interviewBoard['scheduled'] ?? 0),
            'today_confirmed' => (int) ($interviewBoard['confirmed'] ?? 0),
            'cancelled' => (int) ($interviewBoard['cancelled'] ?? 0),
            'old_pending' => (int) ($interviewBoard['old_pending'] ?? 0),
            'next_followup' => (int) ($interviewBoard['next_followup'] ?? 0),
            'completed' => (int) ($interviewBoard['completed'] ?? 0),
            'today_completed' => (int) ($interviewBoard['today_completed'] ?? 0),
            'no_show' => (int) ($interviewBoard['no_show'] ?? 0),
        ];

        $interviewMatrix = [
            'total_interview' => $intCounts['Total Interview'],
            'today_total' => $intCounts['Today Total'],
            'today_confirmed' => $intCounts['Today Final Confirmed'],
            'cancelled' => $intCounts['Cancelled'],
            'old_pending' => $intCounts['Old Pending'],
            'next_followup' => $intCounts['Next Followup'],
        ];

        // Department overview (all enabled departments)
        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $deptBaseRows = $this->pdo->query(
            'SELECT id, name, group_key FROM `departments` WHERE enabled = 1 ORDER BY id ASC'
        )->fetchAll(PDO::FETCH_ASSOC);

        $deptOverviewMap = [];
        $hrCallingDeptId = 0;
        foreach ($deptBaseRows as $dBase) {
            $did = (int) $dBase['id'];
            if ((string) $dBase['name'] === 'HR Calling') {
                $hrCallingDeptId = $did;
            }
            $deptOverviewMap[$did] = [
                'id' => $did,
                'name' => (string) $dBase['name'],
                'group_key' => (string) $dBase['group_key'],
                'total_contacts' => 0,
                'period_contacts' => 0,
                'pending_calls' => 0,
                'added_today' => 0,
                'calls_total' => 0,
                'calls_today' => 0,
                'call_received' => 0,
                'not_received' => 0,
                'today_not_received' => 0,
                'call_failed' => 0,
                'interested' => 0,
                'not_interested' => 0,
                'wrong_number' => 0,
            ];
        }

        $deptLeadStmt = $this->pdo->prepare(
            "SELECT l.department_id,
                    COUNT(l.id) AS total_contacts,
                    SUM(CASE WHEN l.call_status = 'Pending Call'
                              AND COALESCE(l.department_stage, '') NOT IN ('Order Done','Delivered','Cancelled','Not Interested','Wrong Number','Order Cancelled','Final Order Cancelled','Satisfied','Resolved','Completed','Agree to Order Receive','Interested','Today Final Order','Today Final','Final Customer Order','Final Customer Next Day','Next Follow-up','Next Followup','Today Final Confirmed')
                             THEN 1 ELSE 0 END) AS pending_calls,
                    SUM(CASE WHEN l.created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS added_today,
                    SUM(CASE WHEN l.department_stage IN ('Interested','Interview Interested','Final Customer Order','Final Customer Next Day','Today Final','Today Final Order','Order Done','Agree to Order Receive','Satisfied')
                              OR l.call_status = 'Interview Interested'
                             THEN 1 ELSE 0 END) AS positive_leads
             FROM `leads` l
             WHERE l.deleted_at IS NULL AND LOWER(TRIM(l.name)) <> 'name unavailable' $whereTime
             GROUP BY l.department_id"
        );
        $deptLeadStmt->execute(array_merge([$todayStartUtc, $todayEndUtc], $params));
        foreach ($deptLeadStmt->fetchAll(PDO::FETCH_ASSOC) as $lr) {
            $did = (int) ($lr['department_id'] ?? 0);
            if (!isset($deptOverviewMap[$did])) {
                continue;
            }
            $deptOverviewMap[$did]['total_contacts'] = (int) ($lr['total_contacts'] ?? 0);
            $deptOverviewMap[$did]['period_contacts'] = (int) ($lr['total_contacts'] ?? 0);
            $deptOverviewMap[$did]['pending_calls'] = (int) ($lr['pending_calls'] ?? 0);
            $deptOverviewMap[$did]['added_today'] = (int) ($lr['added_today'] ?? 0);
            if (!in_array((string) ($deptOverviewMap[$did]['name'] ?? ''), ['HR Calling', 'HR Interview'], true)) {
                $deptOverviewMap[$did]['interested'] = (int) ($lr['positive_leads'] ?? 0);
            }
        }

        $deptHrAgentSql = ($hrCallingDeptId > 0 && $hrBoundAgent !== '') ? ' AND (c.department_id <> ? OR c.agent_id = ?)' : '';
        $deptHrAgentParams = ($hrCallingDeptId > 0 && $hrBoundAgent !== '') ? [$hrCallingDeptId, $hrBoundAgent] : [];
        $deptCallStmt = $this->pdo->prepare(
            "SELECT c.department_id,
                    COUNT(*) AS calls_total,
                    SUM(CASE WHEN c.started_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS calls_today,
                    SUM(CASE WHEN $received THEN 1 ELSE 0 END) AS call_received,
                    SUM(CASE WHEN $notReceived THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN c.started_at BETWEEN ? AND ? AND NOT ($received) AND NOT ($pending) THEN 1 ELSE 0 END) AS today_not_received,
                    SUM(CASE WHEN $failed THEN 1 ELSE 0 END) AS call_failed,
                    SUM(CASE WHEN $interested THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN $notInterested THEN 1 ELSE 0 END) AS not_interested,
                    SUM(CASE WHEN $wrongNumber THEN 1 ELSE 0 END) AS wrong_number
             FROM `calls` c
             WHERE c.deleted_at IS NULL AND c.department_id IS NOT NULL $deptHrAgentSql $callWhereTime
             GROUP BY c.department_id"
        );
        $deptCallStmt->execute(array_merge([$todayStartUtc, $todayEndUtc, $todayStartUtc, $todayEndUtc], $deptHrAgentParams, $params));
        foreach ($deptCallStmt->fetchAll(PDO::FETCH_ASSOC) as $cr) {
            $did = (int) ($cr['department_id'] ?? 0);
            if (!isset($deptOverviewMap[$did])) {
                continue;
            }
            $deptOverviewMap[$did]['calls_total'] = (int) ($cr['calls_total'] ?? 0);
            $deptOverviewMap[$did]['calls_today'] = (int) ($cr['calls_today'] ?? 0);
            $deptOverviewMap[$did]['call_received'] = (int) ($cr['call_received'] ?? 0);
            $deptOverviewMap[$did]['not_received'] = (int) ($cr['not_received'] ?? 0);
            $deptOverviewMap[$did]['today_not_received'] = (int) ($cr['today_not_received'] ?? 0);
            $deptOverviewMap[$did]['call_failed'] = (int) ($cr['call_failed'] ?? 0);
            $callInt = (int) ($cr['interested'] ?? 0);
            if (in_array((string) ($deptOverviewMap[$did]['name'] ?? ''), ['HR Calling', 'HR Interview'], true)) {
                $deptOverviewMap[$did]['interested'] = $callInt;
            } else {
                $deptOverviewMap[$did]['interested'] = max((int) ($deptOverviewMap[$did]['interested'] ?? 0), $callInt);
            }
            $deptOverviewMap[$did]['not_interested'] = (int) ($cr['not_interested'] ?? 0);
            $deptOverviewMap[$did]['wrong_number'] = (int) ($cr['wrong_number'] ?? 0);
        }

        $deptRows = array_values($deptOverviewMap);
        $departmentTotals = [
            'total_contacts' => 0,
            'pending_calls' => 0,
            'added_today' => 0,
            'calls_total' => 0,
            'calls_today' => 0,
            'call_received' => 0,
            'not_received' => 0,
            'today_not_received' => 0,
            'call_failed' => 0,
            'interested' => 0,
            'not_interested' => 0,
            'wrong_number' => 0,
        ];
        $byName = [];
        foreach ($deptRows as $dr) {
            $byName[(string) $dr['name']] = $dr;
            foreach (array_keys($departmentTotals) as $tk) {
                $departmentTotals[$tk] += (int) ($dr[$tk] ?? 0);
            }
        }

        $businessOverview = [];
        foreach (StageCatalog::GROUPS as $groupKey => $group) {
            $summary = [
                'key' => $groupKey,
                'label' => $group['label'],
                'badge_class' => $group['badge_class'],
                'description' => $group['description'],
                'departments' => $group['departments'],
                'total_contacts' => 0,
                'pending_calls' => 0,
                'interested' => 0,
                'call_received' => 0,
                'not_received' => 0,
                'added_today' => 0,
                'interview_total' => 0,
                'interview_confirmed' => 0,
                'interview_cancelled' => 0,
                'interview_old_pending' => 0,
                'interview_followup' => 0,
            ];
            foreach ($group['departments'] as $dName) {
                if (!isset($byName[$dName])) {
                    continue;
                }
                foreach (['total_contacts', 'pending_calls', 'interested', 'call_received', 'not_received', 'added_today'] as $m) {
                    $summary[$m] += (int) ($byName[$dName][$m] ?? 0);
                }
            }
            if ($groupKey === 'hr') {
                $summary['interview_total'] = $intCounts['Total Interview'];
                $summary['interview_confirmed'] = $intCounts['Today Final Confirmed'];
                $summary['interview_cancelled'] = $intCounts['Cancelled'];
                $summary['interview_old_pending'] = $intCounts['Old Pending'];
                $summary['interview_followup'] = $intCounts['Next Followup'];
            }
            $businessOverview[] = $summary;
        }

        // 7-day IST daily trend (leads & outbound calls) + campaigns summary (only when extended analytics requested)
        $dailyTrend = [];
        $todayCalls = 0;
        $yesterdayCalls = 0;
        $recentCampaigns = [];
        $activeCampaigns = 0;
        $queuedTotal = 0;
        if ($includeExtended) {
        $trendBase = Clock::istNow();
        $trendDays = [];
        $leadExpressions = [];
        $leadParams = [];
        $callExpressions = [];
        $callParams = [];
        for ($i = 6; $i >= 0; $i--) {
            $dayObj = $trendBase->modify('-' . $i . ' days');
            $dayStr = $dayObj->format('Y-m-d');
            [$ds, $de] = Clock::istDayRangeUtc($dayStr);
            $idx = count($trendDays);
            $trendDays[] = ['date' => $dayStr, 'label' => $i === 0 ? 'Today' : ($i === 1 ? 'Yesterday' : $dayObj->format('d M'))];
            $leadExpressions[] = "SUM(CASE WHEN `created_at` BETWEEN ? AND ? THEN 1 ELSE 0 END) AS leads_{$idx}";
            array_push($leadParams, $ds, $de);
            $leadExpressions[] = "SUM(CASE WHEN `created_at` BETWEEN ? AND ? AND `call_status` = 'Interview Interested' THEN 1 ELSE 0 END) AS interested_{$idx}";
            array_push($leadParams, $ds, $de);
            $callExpressions[] = "SUM(CASE WHEN `started_at` BETWEEN ? AND ? THEN 1 ELSE 0 END) AS calls_{$idx}";
            array_push($callParams, $ds, $de);
        }
        [$trendStart] = Clock::istDayRangeUtc($trendDays[0]['date']);
        [, $trendEnd] = Clock::istDayRangeUtc($trendDays[6]['date']);
        $leadStmt = $this->pdo->prepare(
            'SELECT ' . implode(', ', $leadExpressions) . ' FROM `leads` l WHERE ' . self::REPORTABLE_LEAD . ' AND l.`created_at` BETWEEN ? AND ?'
        );
        $leadStmt->execute(array_merge($leadParams, [$trendStart, $trendEnd]));
        $leadTrend = $leadStmt->fetch() ?: [];
        $callStmt = $this->pdo->prepare(
            "SELECT " . implode(', ', $callExpressions) . " FROM `calls`
             WHERE `deleted_at` IS NULL AND `direction` = 'outbound' AND `started_at` BETWEEN ? AND ?"
        );
        $callStmt->execute(array_merge($callParams, [$trendStart, $trendEnd]));
        $callTrend = $callStmt->fetch() ?: [];
        foreach ($trendDays as $idx => $day) {
            $cCnt = (int) ($callTrend['calls_' . $idx] ?? 0);
            $dailyTrend[] = [
                'date_ist' => $day['date'],
                'label' => $day['label'],
                'leads' => (int) ($leadTrend['leads_' . $idx] ?? 0),
                'calls' => $cCnt,
                'interested' => (int) ($leadTrend['interested_' . $idx] ?? 0),
            ];
            if ($idx === 5) {
                $yesterdayCalls = $cCnt;
            } elseif ($idx === 6) {
                $todayCalls = $cCnt;
            }
        }

        // Bulk calling & active campaigns summary
        $campStmt = $this->pdo->query(
            "SELECT c.id, c.name, c.status, c.source_channel, c.concurrency, c.vozon_agent_id, c.created_at,
                    d.name AS department_name,
                    c.total_contacts AS total_targets,
                    (SELECT COUNT(*) FROM `outbound_call_jobs` q WHERE q.campaign_id = c.id AND q.status IN ('queued', 'sending')) AS queued_jobs,
                    (SELECT COUNT(*) FROM `outbound_call_jobs` q WHERE q.campaign_id = c.id AND q.status IN ('accepted', 'completed')) AS done_jobs,
                    (SELECT COUNT(*) FROM `outbound_call_jobs` q WHERE q.campaign_id = c.id AND q.status IN ('failed', 'uncertain')) AS failed_jobs
             FROM `campaigns` c
             INNER JOIN `departments` d ON d.id = c.department_id
             ORDER BY c.id DESC
             LIMIT 12"
        );
        $recentCampaigns = $campStmt ? $campStmt->fetchAll() : [];
        $activeCampaigns = 0;
        $queuedTotal = 0;
        foreach ($recentCampaigns as $rc) {
            if (($rc['status'] ?? '') === 'active') {
                $activeCampaigns++;
            }
            $queuedTotal += (int) ($rc['queued_jobs'] ?? 0);
        }
        }

        $result = [
            'timeframe' => $timeframe,
            'call_matrix' => $callMatrix,
            'totals_call' => $totalsCall,
            'source_sheet' => array_values($sourceSheet),
            'source_totals' => $sourceTotals,
            'interview_sheet' => $interviewSheet,
            'interview_matrix' => $interviewMatrix,
            'department_overview' => $deptRows,
            'department_totals' => $departmentTotals,
            'business_overview' => $businessOverview,
            'daily_trend' => $dailyTrend,
            'today_calls' => $todayCalls,
            'yesterday_calls' => $yesterdayCalls,
            'recent_campaigns' => $recentCampaigns,
            'active_campaigns_count' => $activeCampaigns,
            'queued_jobs_count' => $queuedTotal,
        ];
        if ($cachePath !== null && $cacheSig !== null) {
            $cacheDir = dirname($cachePath);
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            @file_put_contents($cachePath, (string) json_encode(['sig' => $cacheSig, 'data' => $result]), LOCK_EX);
        }
        return $result;
    }

    private function liveMatrixSignature(string $timeframe, bool $includeExtended): string
    {
        $row = $this->pdo->query(
            "SELECT
                (SELECT COALESCE(MAX(updated_at), '') FROM `calls` WHERE `deleted_at` IS NULL) AS c_upd,
                (SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL) AS c_cnt,
                (SELECT COALESCE(MAX(updated_at), '') FROM `leads` WHERE `deleted_at` IS NULL) AS l_upd,
                (SELECT COUNT(*) FROM `leads` WHERE `deleted_at` IS NULL) AS l_cnt,
                (SELECT COALESCE(MAX(updated_at), '') FROM `interviews`) AS i_upd,
                (SELECT COUNT(*) FROM `interviews`) AS i_cnt,
                (SELECT COALESCE(MAX(updated_at), '') FROM `departments`) AS d_upd"
        )->fetch(PDO::FETCH_ASSOC) ?: [];
        return implode('|', [
            Clock::istTodayDate(),
            $timeframe,
            $includeExtended ? '1' : '0',
            (string) ($row['c_upd'] ?? ''),
            (string) ($row['c_cnt'] ?? '0'),
            (string) ($row['l_upd'] ?? ''),
            (string) ($row['l_cnt'] ?? '0'),
            (string) ($row['i_upd'] ?? ''),
            (string) ($row['i_cnt'] ?? '0'),
            (string) ($row['d_upd'] ?? ''),
        ]);
    }
}
