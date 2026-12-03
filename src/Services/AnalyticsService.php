<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
use PDO;

final class AnalyticsService
{
    private PDO $pdo;
    private InterviewRepository $interviews;

    public function __construct(PDO $pdo, InterviewRepository $interviews)
    {
        $this->pdo = $pdo;
        $this->interviews = $interviews;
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
    public function executiveMatrices(string $timeframe = 'all'): array
    {
        $timeframe = in_array($timeframe, ['today', 'yesterday', '7d', '30d', 'all'], true) ? $timeframe : 'all';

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
            $yestIst = (new \DateTimeImmutable('-1 day', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            [$s, $e] = Clock::istDayRangeUtc($yestIst);
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        } elseif ($timeframe === '7d') {
            $fromIst = (new \DateTimeImmutable('-6 days', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            [$s, $e] = Clock::istRangeUtc($fromIst, Clock::istTodayDate());
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        } elseif ($timeframe === '30d') {
            $fromIst = (new \DateTimeImmutable('-29 days', new \DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
            [$s, $e] = Clock::istRangeUtc($fromIst, Clock::istTodayDate());
            $whereTime = ' AND l.created_at BETWEEN ? AND ?';
            $params = [$s, $e];
        }

        $sql = "SELECT l.source,
                       COUNT(*) AS total_data,
                       SUM(CASE WHEN l.call_status != 'Pending Call' THEN 1 ELSE 0 END) AS total_calls,
                       SUM(CASE WHEN l.call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending_call,
                       SUM(CASE WHEN l.call_status = 'Call Failed' OR l.department_stage = 'Call Failed' THEN 1 ELSE 0 END) AS call_failed,
                       SUM(CASE WHEN l.call_status = 'Not Received' THEN 1 ELSE 0 END) AS not_recv,
                       SUM(CASE WHEN l.call_status = 'Call Received' THEN 1 ELSE 0 END) AS call_recv,
                       SUM(CASE WHEN l.call_status = 'Wrong Number' THEN 1 ELSE 0 END) AS wrong_num,
                       SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS int_interest,
                       SUM(CASE WHEN l.call_status = 'Not Interested' THEN 1 ELSE 0 END) AS not_interest
                FROM `leads` l
                WHERE l.deleted_at IS NULL $whereTime
                GROUP BY l.source";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $row) {
            $src = SourceCatalog::normalize((string) $row['source']);
            $callMatrix[$src]['total_data'] += (int) $row['total_data'];
            $callMatrix[$src]['total_calls'] += (int) $row['total_calls'];
            $callMatrix[$src]['pending_call'] += (int) $row['pending_call'];
            $callMatrix[$src]['call_failed'] += (int) $row['call_failed'];
            $callMatrix[$src]['not_received'] += (int) $row['not_recv'];
            $callMatrix[$src]['call_received'] += (int) $row['call_recv'];
            $callMatrix[$src]['wrong_number'] += (int) $row['wrong_num'];
            $callMatrix[$src]['interview_interested'] += (int) $row['int_interest'];
            $callMatrix[$src]['not_interested'] += (int) $row['not_interest'];

            $totalsCall['total_data'] += (int) $row['total_data'];
            $totalsCall['total_calls'] += (int) $row['total_calls'];
            $totalsCall['pending_call'] += (int) $row['pending_call'];
            $totalsCall['call_failed'] += (int) $row['call_failed'];
            $totalsCall['not_received'] += (int) $row['not_recv'];
            $totalsCall['call_received'] += (int) $row['call_recv'];
            $totalsCall['wrong_number'] += (int) $row['wrong_num'];
            $totalsCall['interview_interested'] += (int) $row['int_interest'];
            $totalsCall['not_interested'] += (int) $row['not_interest'];
        }

        $intCounts = $this->interviews->summaryCounts();
        $interviewMatrix = [
            'total_interview' => $intCounts['Total Interview'],
            'today_total' => $intCounts['Today Total'],
            'today_confirmed' => $intCounts['Today Final Confirmed'],
            'cancelled' => $intCounts['Cancelled'],
            'old_pending' => $intCounts['Old Pending'],
            'next_followup' => $intCounts['Next Followup'],
        ];

        // Department overview
        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $deptStmt = $this->pdo->prepare(
            "SELECT d.id, d.name, d.group_key,
                    COUNT(l.id) AS total_contacts,
                    SUM(CASE WHEN l.call_status = 'Pending Call' THEN 1 ELSE 0 END) AS pending_calls,
                    SUM(CASE WHEN l.call_status = 'Call Failed' OR l.department_stage = 'Call Failed' THEN 1 ELSE 0 END) AS call_failed,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested,
                    SUM(CASE WHEN l.call_status = 'Call Received' THEN 1 ELSE 0 END) AS call_received,
                    SUM(CASE WHEN l.call_status = 'Not Received' THEN 1 ELSE 0 END) AS not_received,
                    SUM(CASE WHEN l.created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) AS added_today
             FROM `departments` d
             LEFT JOIN `leads` l ON l.department_id = d.id AND l.deleted_at IS NULL
             WHERE d.enabled = 1
             GROUP BY d.id, d.name, d.group_key
             ORDER BY d.id ASC"
        );
        $deptStmt->execute([$todayStartUtc, $todayEndUtc]);
        $deptRows = $deptStmt->fetchAll();

        $byName = [];
        foreach ($deptRows as $dr) {
            $byName[(string) $dr['name']] = $dr;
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

        // 7-day IST daily trend (leads & outbound calls)
        $dailyTrend = [];
        $istTz = new \DateTimeZone('Asia/Kolkata');
        $todayCalls = 0;
        $yesterdayCalls = 0;
        $trendDays = [];
        $leadExpressions = [];
        $leadParams = [];
        $callExpressions = [];
        $callParams = [];
        for ($i = 6; $i >= 0; $i--) {
            $dayObj = new \DateTimeImmutable('-' . $i . ' days', $istTz);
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
            'SELECT ' . implode(', ', $leadExpressions) . ' FROM `leads` WHERE `deleted_at` IS NULL AND `created_at` BETWEEN ? AND ?'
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

        return [
            'timeframe' => $timeframe,
            'call_matrix' => $callMatrix,
            'totals_call' => $totalsCall,
            'interview_matrix' => $interviewMatrix,
            'department_overview' => $deptRows,
            'business_overview' => $businessOverview,
            'daily_trend' => $dailyTrend,
            'today_calls' => $todayCalls,
            'yesterday_calls' => $yesterdayCalls,
            'recent_campaigns' => $recentCampaigns,
            'active_campaigns_count' => $activeCampaigns,
            'queued_jobs_count' => $queuedTotal,
        ];
    }
}
