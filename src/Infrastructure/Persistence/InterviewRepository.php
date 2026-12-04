<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use PDO;

final class InterviewRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function ensureForLead(int $leadId, string $stage = 'Pending Scheduling', ?string $notes = null): bool
    {
        $chk = $this->pdo->prepare('SELECT `id` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $chk->execute([$leadId]);
        if ($chk->fetchColumn()) {
            return false;
        }
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            'INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $leadId,
            $stage,
            null,
            null,
            $notes ?? 'Candidate expressed interview interest and was routed to HR Interview.',
            $now,
            $now,
        ]);
        return true;
    }

    public function syncStageFromLead(int $leadId, string $hrInterviewDeptStage): void
    {
        $boardStage = StageCatalog::mapHrInterviewStageToInterviewBoard($hrInterviewDeptStage);
        $chk = $this->pdo->prepare('SELECT `id` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $chk->execute([$leadId]);
        $existingId = $chk->fetchColumn();
        $now = Clock::utcNow();
        if ($existingId) {
            $upd = $this->pdo->prepare('UPDATE `interviews` SET `stage` = ?, `updated_at` = ? WHERE `id` = ?');
            $upd->execute([$boardStage, $now, (int) $existingId]);
        } else {
            $this->ensureForLead($leadId, $boardStage, 'Created from HR Interview department workflow.');
        }
    }

    public function updateInterview(int $interviewId, string $stage, ?string $date, ?string $time, string $notes): bool
    {
        if (!in_array($stage, StageCatalog::INTERVIEW_STAGES, true)) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT `lead_id` FROM `interviews` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$interviewId]);
        $leadId = $stmt->fetchColumn();
        if (!$leadId) {
            return false;
        }

        $cleanDate = ($date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) ? $date : null;
        $cleanTime = ($time !== null && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $time))
            ? (strlen($time) === 5 ? $time . ':00' : $time)
            : null;

        $upd = $this->pdo->prepare(
            'UPDATE `interviews` SET `stage` = ?, `scheduled_date` = ?, `scheduled_time` = ?, `interview_notes` = ?, `updated_at` = ? WHERE `id` = ?'
        );
        $upd->execute([$stage, $cleanDate, $cleanTime, $notes, Clock::utcNow(), $interviewId]);

        $deptStage = StageCatalog::mapInterviewBoardToHrInterviewStage($stage);
        $syncLead = $this->pdo->prepare(
            "UPDATE `leads` SET `department_stage` = ?, `updated_at` = ?
             WHERE `id` = ? AND `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'HR Interview' LIMIT 1)"
        );
        $syncLead->execute([$deptStage, Clock::utcNow(), (int) $leadId]);

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function summaryCounts(): array
    {
        $todayIst = Clock::istTodayDate();
        [$todayStartUtc] = Clock::istDayRangeUtc();
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_interview,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' THEN 1 ELSE 0 END) AS interested_candidates,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' AND i.scheduled_date >= ?
                        AND i.stage <> 'Cancelled' THEN 1 ELSE 0 END) AS upcoming_interested,
                    SUM(CASE WHEN l.call_status = 'Interview Interested' AND l.created_at < ?
                        AND (i.scheduled_date IS NULL OR i.scheduled_date < ?) AND i.stage NOT IN ('Cancelled', 'Today Final Confirmed')
                        THEN 1 ELSE 0 END) AS old_interested_followup,
                    SUM(CASE WHEN i.stage = 'Pending Scheduling' THEN 1 ELSE 0 END) AS pending_scheduling,
                    SUM(CASE WHEN i.scheduled_date IS NOT NULL AND i.stage <> 'Cancelled' THEN 1 ELSE 0 END) AS scheduled,
                    SUM(CASE WHEN i.scheduled_date = ? AND i.stage <> 'Cancelled' THEN 1 ELSE 0 END) AS today_total,
                    SUM(CASE WHEN i.stage = 'Today Final Confirmed' AND i.scheduled_date = ? THEN 1 ELSE 0 END) AS today_confirmed,
                    SUM(CASE WHEN i.stage = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled,
                    SUM(CASE WHEN i.stage = 'Old Pending' THEN 1 ELSE 0 END) AS old_pending,
                    SUM(CASE WHEN i.stage = 'Next Followup' THEN 1 ELSE 0 END) AS next_followup
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL"
        );
        $stmt->execute([$todayIst, $todayStartUtc, $todayIst, $todayIst, $todayIst]);
        $row = $stmt->fetch() ?: [];

        return [
            'Total Interview' => (int) ($row['total_interview'] ?? 0),
            'Interested Candidates' => (int) ($row['interested_candidates'] ?? 0),
            'Upcoming Interested' => (int) ($row['upcoming_interested'] ?? 0),
            'Old Interested Followup' => (int) ($row['old_interested_followup'] ?? 0),
            'Pending Scheduling' => (int) ($row['pending_scheduling'] ?? 0),
            'Scheduled' => (int) ($row['scheduled'] ?? 0),
            'Today Total' => (int) ($row['today_total'] ?? 0),
            'Today Final Confirmed' => (int) ($row['today_confirmed'] ?? 0),
            'Cancelled' => (int) ($row['cancelled'] ?? 0),
            'Old Pending' => (int) ($row['old_pending'] ?? 0),
            'Next Followup' => (int) ($row['next_followup'] ?? 0),
        ];
    }

    /** @param list<int>|null $leadIds
     *  @return array{total:int,interested:int,scheduled:int,confirmed:int,cancelled:int,old_pending:int,next_followup:int,old_interested_followup:int,upcoming_interested:int,lead_ids:list<int>}
     */
    public function filteredBoardCounts(string $stage = '', string $source = '', string $search = '', string $date = '', ?array $leadIds = null): array
    {
        $empty = ['total' => 0, 'interested' => 0, 'scheduled' => 0, 'confirmed' => 0, 'cancelled' => 0, 'old_pending' => 0, 'next_followup' => 0, 'old_interested_followup' => 0, 'upcoming_interested' => 0, 'lead_ids' => []];
        $where = ['l.deleted_at IS NULL'];
        $params = [];
        if ($leadIds !== null) {
            $ids = array_values(array_unique(array_filter(array_map('intval', $leadIds), static fn (int $id): bool => $id > 0)));
            if ($ids === []) {
                return $empty;
            }
            $where[] = 'i.lead_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        if ($stage === 'Scheduled') {
            $where[] = "i.scheduled_date IS NOT NULL AND i.stage <> 'Cancelled'";
        } elseif ($stage === 'Today Final Confirmed') {
            $where[] = 'i.stage = ?';
            $params[] = $stage;
            if ($date === '') {
                $where[] = 'i.scheduled_date = ?';
                $params[] = Clock::istTodayDate();
            }
        } elseif ($stage !== '' && in_array($stage, StageCatalog::INTERVIEW_STAGES, true)) {
            $where[] = 'i.stage = ?';
            $params[] = $stage;
        }
        if ($source !== '') {
            $where[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($source);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $where[] = 'i.scheduled_date = ?';
            $params[] = $date;
        }
        if ($search !== '') {
            $term = '%' . trim($search) . '%';
            $where[] = '(l.name LIKE ? OR l.phone_e164 LIKE ? OR l.city LIKE ? OR i.interview_notes LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        }
        $stmt = $this->pdo->prepare('SELECT i.lead_id, i.stage, i.scheduled_date, l.call_status, l.created_at FROM interviews i INNER JOIN leads l ON l.id = i.lead_id WHERE ' . implode(' AND ', $where));
        $stmt->execute($params);
        $today = Clock::istTodayDate();
        [$todayStartUtc] = Clock::istDayRangeUtc();
        $activeDate = $date !== '' ? $date : $today;
        $result = $empty;
        foreach ($stmt->fetchAll() as $row) {
            $result['total']++;
            $result['lead_ids'][] = (int) $row['lead_id'];
            $result['interested'] += $row['call_status'] === 'Interview Interested' ? 1 : 0;
            $result['scheduled'] += $row['scheduled_date'] === $activeDate && $row['stage'] !== 'Cancelled' ? 1 : 0;
            $result['confirmed'] += $row['stage'] === 'Today Final Confirmed' && $row['scheduled_date'] === $activeDate ? 1 : 0;
            $result['cancelled'] += $row['stage'] === 'Cancelled' ? 1 : 0;
            $result['old_pending'] += $row['stage'] === 'Old Pending' ? 1 : 0;
            $result['next_followup'] += $row['stage'] === 'Next Followup' ? 1 : 0;
            $result['upcoming_interested'] += $row['call_status'] === 'Interview Interested' && $row['scheduled_date'] !== null && $row['scheduled_date'] >= $today && $row['stage'] !== 'Cancelled' ? 1 : 0;
            $result['old_interested_followup'] += $row['call_status'] === 'Interview Interested' && $row['created_at'] < $todayStartUtc && ($row['scheduled_date'] === null || $row['scheduled_date'] < $today) && !in_array($row['stage'], ['Cancelled', 'Today Final Confirmed'], true) ? 1 : 0;
        }
        return $result;
    }

    /**
     * Counts actual provider call attempts and candidate records. A connected call is
     * not an interview confirmation; that requires an explicit interview stage.
     * @return array<string, int>
     */
    public function hrCallingFunnel(): array
    {
        $hrId = $this->pdo->query("SELECT `id` FROM `departments` WHERE `name` = 'HR Calling' LIMIT 1")->fetchColumn();
        if (!$hrId) {
            return ['attempts' => 0, 'connected' => 0, 'interested_calls' => 0, 'interested_candidates' => 0, 'routed_candidates' => 0, 'confirmed_candidates' => 0];
        }
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS attempts,
                    SUM(CASE WHEN LOWER(c.status) IN ('completed','ended','user-ended','agent-ended','success') THEN 1 ELSE 0 END) AS connected,
                    SUM(CASE WHEN COALESCE((SELECT cl.status_assigned FROM call_logs cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1), '') = 'Interview Interested' THEN 1 ELSE 0 END) AS interested_calls,
                    COUNT(DISTINCT CASE WHEN c.lead_id IS NOT NULL AND EXISTS (
                        SELECT 1 FROM leads cl_lead WHERE cl_lead.id = c.lead_id AND cl_lead.deleted_at IS NULL
                    ) AND COALESCE((SELECT cl.status_assigned FROM call_logs cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1), '') = 'Interview Interested' THEN c.lead_id END) AS interested_candidates
             FROM calls c WHERE c.department_id = ? AND c.deleted_at IS NULL"
        );
        $stmt->execute([(int) $hrId]);
        $row = $stmt->fetch() ?: [];
        $routed = $this->pdo->prepare(
            "SELECT COUNT(*) AS routed_candidates,
                    SUM(CASE WHEN i.stage = 'Today Final Confirmed' THEN 1 ELSE 0 END) AS confirmed_candidates
             FROM interviews i INNER JOIN leads l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE EXISTS (SELECT 1 FROM calls c INNER JOIN call_logs cl ON cl.call_id = c.id
                           WHERE c.lead_id = i.lead_id AND c.department_id = ? AND c.deleted_at IS NULL
                           AND cl.id = (SELECT MAX(cl2.id) FROM call_logs cl2 WHERE cl2.call_id = c.id)
                           AND cl.status_assigned = 'Interview Interested')"
        );
        $routed->execute([(int) $hrId]);
        $routedRow = $routed->fetch() ?: [];
        return [
            'attempts' => (int) ($row['attempts'] ?? 0),
            'connected' => (int) ($row['connected'] ?? 0),
            'interested_calls' => (int) ($row['interested_calls'] ?? 0),
            'interested_candidates' => (int) ($row['interested_candidates'] ?? 0),
            'routed_candidates' => (int) ($routedRow['routed_candidates'] ?? 0),
            'confirmed_candidates' => (int) ($routedRow['confirmed_candidates'] ?? 0),
        ];
    }

    public function activityVersion(): string
    {
        $callRow = $this->pdo->query(
            "SELECT MAX(c.id) AS last_id, MAX(c.updated_at) AS last_update FROM calls c
             WHERE c.department_id IN (SELECT d.id FROM departments d WHERE d.name IN ('HR Calling', 'HR Interview'))"
        )->fetch() ?: [];
        $interviewRow = $this->pdo->query('SELECT MAX(id) AS last_id, MAX(updated_at) AS last_update FROM interviews')->fetch() ?: [];
        return hash('sha256', implode('|', [
            (string) ($callRow['last_id'] ?? ''), (string) ($callRow['last_update'] ?? ''),
            (string) ($interviewRow['last_id'] ?? ''), (string) ($interviewRow['last_update'] ?? ''),
        ]));
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFiltered(string $stageFilter = '', int $limit = 200, string $sourceFilter = '', string $search = '', string $scheduledDate = ''): array
    {
        $sql = "SELECT i.*, l.name, l.phone_e164 AS phone, l.source, l.city, l.call_status, l.call_duration,
                       l.ai_notes, l.interest_summary, l.transcript, l.recording_url, l.vozon_call_id, l.do_not_call,
                       COALESCE(
                           (SELECT c1.id FROM `calls` c1 WHERE c1.provider_call_id = l.vozon_call_id AND l.vozon_call_id != '' AND c1.deleted_at IS NULL AND c1.recording_url IS NOT NULL AND c1.recording_url != '' ORDER BY c1.id DESC LIMIT 1),
                           (SELECT c2.id FROM `calls` c2 WHERE c2.lead_id = l.id AND c2.deleted_at IS NULL AND c2.recording_url IS NOT NULL AND c2.recording_url != '' ORDER BY c2.id DESC LIMIT 1),
                           (SELECT c3.id FROM `calls` c3 WHERE c3.provider_call_id = l.vozon_call_id AND l.vozon_call_id != '' AND c3.deleted_at IS NULL ORDER BY c3.id DESC LIMIT 1),
                           (SELECT c4.id FROM `calls` c4 WHERE c4.lead_id = l.id AND c4.deleted_at IS NULL ORDER BY c4.id DESC LIMIT 1)
                       ) AS call_id,
                       COALESCE(
                           (SELECT c1r.recording_url FROM `calls` c1r WHERE c1r.provider_call_id = l.vozon_call_id AND l.vozon_call_id != '' AND c1r.deleted_at IS NULL AND c1r.recording_url IS NOT NULL AND c1r.recording_url != '' ORDER BY c1r.id DESC LIMIT 1),
                           (SELECT c2r.recording_url FROM `calls` c2r WHERE c2r.lead_id = l.id AND c2r.deleted_at IS NULL AND c2r.recording_url IS NOT NULL AND c2r.recording_url != '' ORDER BY c2r.id DESC LIMIT 1)
                       ) AS call_recording_url,
                       COALESCE(
                           (SELECT c1t.transcription FROM `calls` c1t WHERE c1t.provider_call_id = l.vozon_call_id AND l.vozon_call_id != '' AND c1t.deleted_at IS NULL AND c1t.transcription IS NOT NULL AND c1t.transcription != '' ORDER BY c1t.id DESC LIMIT 1),
                           (SELECT c2t.transcription FROM `calls` c2t WHERE c2t.lead_id = l.id AND c2t.deleted_at IS NULL AND c2t.transcription IS NOT NULL AND c2t.transcription != '' ORDER BY c2t.id DESC LIMIT 1)
                       ) AS call_transcription
                FROM `interviews` i
                INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL";
        $clauses = [];
        $params = [];
        if ($stageFilter === 'Scheduled' || $stageFilter === 'Today Total') {
            $clauses[] = "i.scheduled_date IS NOT NULL AND i.stage <> 'Cancelled'";
        } elseif ($stageFilter === 'Today Final Confirmed') {
            $clauses[] = "i.stage = 'Today Final Confirmed'";
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
                $clauses[] = 'i.scheduled_date = ?';
                $params[] = Clock::istTodayDate();
            }
        } elseif ($stageFilter !== '' && in_array($stageFilter, StageCatalog::INTERVIEW_STAGES, true)) {
            $clauses[] = 'i.stage = ?';
            $params[] = $stageFilter;
        }
        $sourceFilter = trim($sourceFilter);
        if ($sourceFilter !== '') {
            $clauses[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($sourceFilter);
        }
        $scheduledDate = trim($scheduledDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
            $clauses[] = 'i.scheduled_date = ?';
            $params[] = $scheduledDate;
        }
        $search = trim($search);
        if ($search !== '') {
            $term = '%' . $search . '%';
            $clauses[] = '(l.name LIKE ? OR l.phone_e164 LIKE ? OR l.city LIKE ? OR i.interview_notes LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        }
        if ($clauses !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $clauses);
        }
        $sql .= ' ORDER BY i.id DESC LIMIT ?';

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
     * @return array<string, int>
     */
    public function dailyCountsForMonth(string $ym): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = substr(Clock::istTodayDate(), 0, 7);
        }
        $firstDay = $ym . '-01';
        $lastDay = (new \DateTimeImmutable($firstDay, new \DateTimeZone('Asia/Kolkata')))->format('Y-m-t');
        $stmt = $this->pdo->prepare(
            "SELECT i.scheduled_date, COUNT(*) AS cnt
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE i.scheduled_date BETWEEN ? AND ? AND i.stage <> 'Cancelled'
             GROUP BY i.scheduled_date"
        );
        $stmt->execute([$firstDay, $lastDay]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $d = (string) ($row['scheduled_date'] ?? '');
            if ($d !== '') {
                $out[$d] = (int) $row['cnt'];
            }
        }
        return $out;
    }
}
