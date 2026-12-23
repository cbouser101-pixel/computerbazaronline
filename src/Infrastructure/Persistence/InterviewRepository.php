<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Interview\ScheduleEvidence;
use PDO;

final class InterviewRepository
{
    private PDO $pdo;
    private bool $branchChecked = false;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    private function ensureBranchColumn(): void
    {
        if ($this->branchChecked) {
            return;
        }
        $this->branchChecked = true;
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            if ($driver === 'sqlite') {
                $cols = $this->pdo->query("PRAGMA table_info('interviews')")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($cols as $col) {
                    if (strtolower((string) ($col['name'] ?? '')) === 'branch') {
                        return;
                    }
                }
                $this->pdo->exec("ALTER TABLE `interviews` ADD COLUMN `branch` VARCHAR(100) NOT NULL DEFAULT ''");
                $this->pdo->exec('CREATE INDEX IF NOT EXISTS `idx_interviews_branch` ON `interviews` (`branch`)');
            } else {
                $stmt = $this->pdo->query("SHOW COLUMNS FROM `interviews` LIKE 'branch'");
                if ($stmt && $stmt->fetch()) {
                    return;
                }
                $this->pdo->exec("ALTER TABLE `interviews` ADD COLUMN `branch` VARCHAR(100) NOT NULL DEFAULT '' AFTER `stage`");
                $this->pdo->exec('CREATE INDEX `idx_interviews_branch` ON `interviews` (`branch`)');
            }
        } catch (\Throwable $e) {
            // Ignore if already exists or insufficient DDL privilege
        }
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

    public function scheduleFromEvidence(int $leadId, string $date, string $time, string $evidence): bool
    {
        $slot = ScheduleEvidence::validate($date, $time);
        if ($slot === null) {
            return false;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `interviews` SET `stage` = 'Scheduled', `scheduled_date` = ?, `scheduled_time` = ?,
             `interview_notes` = ?, `updated_at` = ?
             WHERE `lead_id` = ? AND `stage` = 'Pending Scheduling' AND `scheduled_date` IS NULL"
        );
        $stmt->execute([$slot['date'], $slot['time'], mb_substr($evidence, 0, 500), Clock::utcNow(), $leadId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Enriches an interview row with AI-analyzed call summary and optional scheduled slot.
     */
    public function updateFromCallAnalysis(int $leadId, string $notes, ?string $date = null, ?string $time = null, ?string $branch = null): void
    {
        $this->ensureBranchColumn();
        $cleanNotes = trim($notes);
        if ($cleanNotes !== '') {
            $stmt = $this->pdo->prepare(
                "UPDATE `interviews`
                 SET `interview_notes` = ?, `updated_at` = ?
                 WHERE `lead_id` = ?
                   AND (`interview_notes` IS NULL
                        OR TRIM(`interview_notes`) = ''
                        OR `interview_notes` LIKE 'Candidate expressed interview interest%'
                        OR `interview_notes` LIKE 'Identified Interview Interested%'
                        OR `interview_notes` LIKE 'Sent to HR Interview%'
                        OR `interview_notes` LIKE 'Created from HR Interview%'
                        OR `interview_notes` LIKE 'Agreed interview slot%')"
            );
            $stmt->execute([mb_substr($cleanNotes, 0, 1500), Clock::utcNow(), $leadId]);
        }
        if ($branch !== null && in_array($branch, StageCatalog::INTERVIEW_BRANCHES, true)) {
            $bStmt = $this->pdo->prepare(
                "UPDATE `interviews` SET `branch` = ?, `updated_at` = ? WHERE `lead_id` = ? AND (`branch` IS NULL OR TRIM(`branch`) = '')"
            );
            $bStmt->execute([$branch, Clock::utcNow(), $leadId]);
        }
        if ($date !== null && $time !== null && $date !== '' && $time !== '') {
            $this->scheduleFromEvidence($leadId, $date, $time, $cleanNotes !== '' ? $cleanNotes : 'Agreed interview slot from analyzed call.');
        }
    }

    /**
     * Marks an interview as Today Final Confirmed from an analyzed HR Interview confirmation call.
     */
    public function confirmFromCallAnalysis(int $leadId, string $notes, string $confirmedDate, ?string $confirmedTime = null, ?string $branch = null): void
    {
        $this->ensureBranchColumn();
        $this->ensureForLead($leadId, 'Today Final Confirmed', $notes !== '' ? $notes : null);
        $validDate = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $confirmedDate, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
            ? $confirmedDate
            : Clock::istTodayDate();
        $existingStmt = $this->pdo->prepare('SELECT `scheduled_time`, `branch`, `interview_notes` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $existingStmt->execute([$leadId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $slot = ScheduleEvidence::validate($validDate, (string) ($confirmedTime ?: ($existing['scheduled_time'] ?? '10:00')));
        $finalTime = $slot !== null ? $slot['time'] : '10:00';
        $cleanNotes = trim($notes);
        $nextNotes = $cleanNotes !== '' ? mb_substr($cleanNotes, 0, 1500) : (string) ($existing['interview_notes'] ?? '');
        $cleanBranch = trim((string) $branch);
        $nextBranch = in_array($cleanBranch, StageCatalog::INTERVIEW_BRANCHES, true) ? $cleanBranch : (string) ($existing['branch'] ?? '');

        $now = Clock::utcNow();
        $this->pdo->prepare(
            "UPDATE `interviews`
             SET `stage` = 'Today Final Confirmed', `branch` = ?, `scheduled_date` = ?, `scheduled_time` = ?, `interview_notes` = ?, `updated_at` = ?
             WHERE `lead_id` = ?"
        )->execute([$nextBranch, $validDate, $finalTime, $nextNotes, $now, $leadId]);

        $hrIvId = (int) ($this->pdo->query("SELECT `id` FROM `departments` WHERE `name` = 'HR Interview' LIMIT 1")->fetchColumn() ?: 0);
        if ($hrIvId > 0) {
            $this->pdo->prepare(
                "UPDATE `leads` SET `department_stage` = 'Today Final Confirmed', `call_status` = 'Interview Interested', `updated_at` = ?
                 WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL"
            )->execute([$now, $leadId, $hrIvId]);
        }
    }

    /**
     * Moves an interview to Next Followup from an analyzed HR Interview call (with optional new follow-up date).
     */
    public function rescheduleFollowupFromCallAnalysis(int $leadId, string $notes, ?string $followupDate = null, ?string $branch = null): void
    {
        $this->ensureBranchColumn();
        $this->ensureForLead($leadId, 'Next Followup', $notes !== '' ? $notes : null);
        $validDate = $followupDate !== null && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $followupDate, $p) && checkdate((int) $p[2], (int) $p[3], (int) $p[1])
            ? $followupDate
            : null;
        $existingStmt = $this->pdo->prepare('SELECT `branch`, `interview_notes` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $existingStmt->execute([$leadId]);
        $existing = $existingStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $cleanNotes = trim($notes);
        $nextNotes = $cleanNotes !== '' ? mb_substr($cleanNotes, 0, 1500) : (string) ($existing['interview_notes'] ?? '');
        $cleanBranch = trim((string) $branch);
        $nextBranch = in_array($cleanBranch, StageCatalog::INTERVIEW_BRANCHES, true) ? $cleanBranch : (string) ($existing['branch'] ?? '');

        $now = Clock::utcNow();
        $this->pdo->prepare(
            "UPDATE `interviews`
             SET `stage` = 'Next Followup', `branch` = ?, `scheduled_date` = ?, `scheduled_time` = NULL, `interview_notes` = ?, `updated_at` = ?
             WHERE `lead_id` = ?"
        )->execute([$nextBranch, $validDate, $nextNotes, $now, $leadId]);

        $hrIvId = (int) ($this->pdo->query("SELECT `id` FROM `departments` WHERE `name` = 'HR Interview' LIMIT 1")->fetchColumn() ?: 0);
        if ($hrIvId > 0) {
            if ($validDate !== null) {
                $this->pdo->prepare(
                    "UPDATE `leads` SET `department_stage` = 'Next Follow-up Interview', `follow_up_date` = ?, `updated_at` = ?
                     WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL"
                )->execute([$validDate, $now, $leadId, $hrIvId]);
            } else {
                $this->pdo->prepare(
                    "UPDATE `leads` SET `department_stage` = 'Next Follow-up Interview', `updated_at` = ?
                     WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL"
                )->execute([$now, $leadId, $hrIvId]);
            }
        }
    }

    /**
     * Marks an interview as Cancelled from an analyzed HR Interview call.
     */
    public function cancelFromCallAnalysis(int $leadId, string $notes): void
    {
        $this->ensureForLead($leadId, 'Cancelled', $notes !== '' ? $notes : null);
        $cleanNotes = trim($notes);
        $now = Clock::utcNow();
        if ($cleanNotes !== '') {
            $this->pdo->prepare(
                "UPDATE `interviews` SET `stage` = 'Cancelled', `interview_notes` = ?, `updated_at` = ? WHERE `lead_id` = ?"
            )->execute([mb_substr($cleanNotes, 0, 1500), $now, $leadId]);
        } else {
            $this->pdo->prepare(
                "UPDATE `interviews` SET `stage` = 'Cancelled', `updated_at` = ? WHERE `lead_id` = ?"
            )->execute([$now, $leadId]);
        }
        $hrIvId = (int) ($this->pdo->query("SELECT `id` FROM `departments` WHERE `name` = 'HR Interview' LIMIT 1")->fetchColumn() ?: 0);
        if ($hrIvId > 0) {
            $this->pdo->prepare(
                "UPDATE `leads` SET `department_stage` = 'Cancelled', `call_status` = 'Not Interested', `updated_at` = ?
                 WHERE `id` = ? AND `department_id` = ? AND `deleted_at` IS NULL"
            )->execute([$now, $leadId, $hrIvId]);
        }
    }

    public function syncStageFromLead(int $leadId, string $hrInterviewDeptStage): void
    {
        $boardStage = StageCatalog::mapHrInterviewStageToInterviewBoard($hrInterviewDeptStage);
        $chk = $this->pdo->prepare('SELECT `id`, `stage`, `scheduled_date` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $chk->execute([$leadId]);
        $existing = $chk->fetch();
        $existingId = $existing['id'] ?? null;
        $now = Clock::utcNow();
        if ($existingId) {
            if ($boardStage === 'Pending Scheduling' && !empty($existing['scheduled_date'])
                && in_array($existing['stage'], ['Scheduled', 'Today Final Confirmed'], true)) {
                return;
            }
            $upd = $this->pdo->prepare('UPDATE `interviews` SET `stage` = ?, `updated_at` = ? WHERE `id` = ?');
            $upd->execute([$boardStage, $now, (int) $existingId]);
        } else {
            $this->ensureForLead($leadId, $boardStage, 'Created from HR Interview department workflow.');
        }
    }

    public function updateInterview(int $interviewId, string $stage, ?string $date, ?string $time, string $notes, ?string $branch = null): bool
    {
        $this->ensureBranchColumn();
        if (!in_array($stage, StageCatalog::INTERVIEW_STAGES, true)) {
            return false;
        }
        $stmt = $this->pdo->prepare('SELECT `lead_id` FROM `interviews` WHERE `id` = ? LIMIT 1');
        $stmt->execute([$interviewId]);
        $leadId = $stmt->fetchColumn();
        if (!$leadId) {
            return false;
        }

        $slot = ScheduleEvidence::validate((string) $date, (string) $time);
        if (in_array($stage, ['Scheduled', 'Today Final Confirmed'], true) && $slot === null) {
            return false;
        }
        $validDateOnly = $date !== null && $date !== ''
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
        if ($stage === 'Next Followup' && $date !== null && $date !== '' && !$validDateOnly) {
            return false;
        }
        if ($stage === 'Pending Scheduling' || $stage === 'Next Followup') {
            $cleanDate = null;
            $cleanTime = null;
        } else {
            $cleanDate = $slot['date'] ?? ($validDateOnly ? $date : null);
            $cleanTime = $slot['time'] ?? null;
        }

        if ($branch !== null) {
            $cleanBranch = trim($branch);
            if ($cleanBranch !== '' && !in_array($cleanBranch, StageCatalog::INTERVIEW_BRANCHES, true)) {
                $cleanBranch = '';
            }
            $upd = $this->pdo->prepare(
                'UPDATE `interviews` SET `stage` = ?, `branch` = ?, `scheduled_date` = ?, `scheduled_time` = ?, `interview_notes` = ?, `updated_at` = ? WHERE `id` = ?'
            );
            $upd->execute([$stage, $cleanBranch, $cleanDate, $cleanTime, $notes, Clock::utcNow(), $interviewId]);
        } else {
            $upd = $this->pdo->prepare(
                'UPDATE `interviews` SET `stage` = ?, `scheduled_date` = ?, `scheduled_time` = ?, `interview_notes` = ?, `updated_at` = ? WHERE `id` = ?'
            );
            $upd->execute([$stage, $cleanDate, $cleanTime, $notes, Clock::utcNow(), $interviewId]);
        }

        if ($stage === 'Next Followup' && $date !== null && $date !== '') {
            $this->pdo->prepare('UPDATE `leads` SET `follow_up_date` = ?, `updated_at` = ? WHERE `id` = ?')
                ->execute([$date, Clock::utcNow(), (int) $leadId]);
        }

        $deptStage = StageCatalog::mapInterviewBoardToHrInterviewStage($stage);
        $hrIvId = (int) ($this->pdo->query("SELECT `id` FROM `departments` WHERE `name` = 'HR Interview' LIMIT 1")->fetchColumn() ?: 0);
        if ($stage === 'Completed' && $hrIvId > 0) {
            $syncLead = $this->pdo->prepare(
                'UPDATE `leads` SET `department_id` = ?, `department_stage` = ?, `updated_at` = ? WHERE `id` = ? AND `deleted_at` IS NULL'
            );
            $syncLead->execute([$hrIvId, $deptStage, Clock::utcNow(), (int) $leadId]);
        } elseif ($hrIvId > 0) {
            $syncLead = $this->pdo->prepare(
                'UPDATE `leads` SET `department_stage` = ?, `updated_at` = ? WHERE `id` = ? AND `department_id` = ?'
            );
            $syncLead->execute([$deptStage, Clock::utcNow(), (int) $leadId, $hrIvId]);
        }

        return true;
    }

    /**
     * @return array<string, int>
     */
    public function summaryCounts(string $source = '', string $search = '', string $date = '', string $interestDate = '', ?array $precomputedBoard = null, string $branch = ''): array
    {
        if ($source !== '' || $search !== '' || $date !== '' || $interestDate !== '' || $branch !== '') {
            $base = $precomputedBoard ?? $this->filteredBoardCounts('', $source, $search, $date, null, $interestDate, $branch);
            return [
                'Total Interview' => $base['total'],
                'Interested Candidates' => $base['interested'],
                'Upcoming Interested' => $base['upcoming_interested'],
                'Old Interested Followup' => $base['old_interested_followup'],
                'Pending Scheduling' => $base['pending'],
                'Scheduled' => $base['scheduled_all'],
                'Today Total' => $base['scheduled'],
                'Today Final Confirmed' => $base['confirmed'],
                'Cancelled' => $base['cancelled'],
                'Completed' => $base['completed'],
                'Today Interview Done' => $base['today_completed'],
                'No Show' => $base['no_show'],
                'Old Pending' => $base['old_pending'],
                'Next Followup' => $base['next_followup'],
            ];
        }
        $todayIst = Clock::istTodayDate();
        [$todayStartUtc] = Clock::istDayRangeUtc();
        $interestedEvidence = "EXISTS (SELECT 1 FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
            WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
              AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
              AND el.status_assigned = 'Interview Interested')";
        $latestInterestedAt = "COALESCE((SELECT MAX(ec.started_at) FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
            WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
              AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
              AND el.status_assigned = 'Interview Interested'), l.created_at)";
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_interview,
                    SUM(CASE WHEN $interestedEvidence THEN 1 ELSE 0 END) AS interested_candidates,
                    SUM(CASE WHEN $interestedEvidence AND i.scheduled_date >= ?
                        AND i.stage IN ('Scheduled', 'Today Final Confirmed') THEN 1 ELSE 0 END) AS upcoming_interested,
                    SUM(CASE WHEN $interestedEvidence AND $latestInterestedAt < ?
                        AND (i.scheduled_date IS NULL OR i.scheduled_date < ?) AND i.stage NOT IN ('Cancelled', 'Today Final Confirmed', 'Completed')
                        THEN 1 ELSE 0 END) AS old_interested_followup,
                    SUM(CASE WHEN i.stage = 'Pending Scheduling' THEN 1 ELSE 0 END) AS pending_scheduling,
                    SUM(CASE WHEN i.scheduled_date IS NOT NULL AND i.stage = 'Scheduled' THEN 1 ELSE 0 END) AS scheduled,
                    SUM(CASE WHEN i.scheduled_date = ? AND i.stage IN ('Scheduled', 'Today Final Confirmed') THEN 1 ELSE 0 END) AS today_total,
                    SUM(CASE WHEN i.stage = 'Today Final Confirmed' AND i.scheduled_date = ? THEN 1 ELSE 0 END) AS today_confirmed,
                    SUM(CASE WHEN i.stage = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled,
                    SUM(CASE WHEN i.stage = 'Completed' THEN 1 ELSE 0 END) AS completed,
                    SUM(CASE WHEN i.stage = 'Completed' AND (i.scheduled_date = ? OR i.updated_at BETWEEN ? AND ?) THEN 1 ELSE 0 END) AS today_completed,
                    SUM(CASE WHEN i.stage = 'No Show' THEN 1 ELSE 0 END) AS no_show,
                    SUM(CASE WHEN i.stage = 'Old Pending' THEN 1 ELSE 0 END) AS old_pending,
                    SUM(CASE WHEN i.stage = 'Next Followup' THEN 1 ELSE 0 END) AS next_followup
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL"
        );
        $todayIst = Clock::istTodayDate();
        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $stmt->execute([$todayIst, $todayStartUtc, $todayIst, $todayIst, $todayIst, $todayIst, $todayStartUtc, $todayEndUtc]);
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
            'Completed' => (int) ($row['completed'] ?? 0),
            'Today Interview Done' => (int) ($row['today_completed'] ?? 0),
            'No Show' => (int) ($row['no_show'] ?? 0),
            'Old Pending' => (int) ($row['old_pending'] ?? 0),
            'Next Followup' => (int) ($row['next_followup'] ?? 0),
        ];
    }

    /** @param list<int>|null $leadIds
     *  @return array{total:int,interested:int,scheduled:int,scheduled_all:int,confirmed:int,cancelled:int,completed:int,no_show:int,old_pending:int,next_followup:int,old_interested_followup:int,upcoming_interested:int,lead_ids:list<int>}
     */
    public function filteredBoardCounts(string $stage = '', string $source = '', string $search = '', string $date = '', ?array $leadIds = null, string $interestDate = '', string $branch = ''): array
    {
        $this->ensureBranchColumn();
        $empty = ['total' => 0, 'interested' => 0, 'today_interested' => 0, 'pending' => 0, 'scheduled' => 0, 'scheduled_all' => 0, 'confirmed' => 0, 'cancelled' => 0, 'completed' => 0, 'today_completed' => 0, 'no_show' => 0, 'old_pending' => 0, 'next_followup' => 0, 'old_interested_followup' => 0, 'upcoming_interested' => 0, 'lead_ids' => []];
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
            $where[] = "i.scheduled_date IS NOT NULL AND i.stage = 'Scheduled'";
        } elseif ($stage === 'Today Final Confirmed') {
            $where[] = 'i.stage = ?';
            $params[] = $stage;
            if ($date === '') {
                $where[] = 'i.scheduled_date = ?';
                $params[] = Clock::istTodayDate();
            }
        } elseif ($stage === 'Today Interview Done') {
            [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
            $where[] = "i.stage = 'Completed' AND (i.scheduled_date = ? OR i.updated_at BETWEEN ? AND ?)";
            array_push($params, Clock::istTodayDate(), $todayStartUtc, $todayEndUtc);
        } elseif ($stage !== '' && in_array($stage, StageCatalog::INTERVIEW_STAGES, true)) {
            $where[] = 'i.stage = ?';
            $params[] = $stage;
        }
        if ($source !== '') {
            $where[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($source);
        }
        $branch = trim($branch);
        if ($branch !== '' && in_array($branch, StageCatalog::INTERVIEW_BRANCHES, true)) {
            $where[] = 'i.branch = ?';
            $params[] = $branch;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $where[] = 'i.scheduled_date = ?';
            $params[] = $date;
        }
        $this->appendInterestDateFilter($where, $params, $interestDate);
        if ($search !== '') {
            $term = '%' . trim($search) . '%';
            $where[] = '(l.name LIKE ? OR l.phone_e164 LIKE ? OR l.city LIKE ? OR i.interview_notes LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        }
        $stmt = $this->pdo->prepare("SELECT i.lead_id, i.stage, i.scheduled_date, i.updated_at AS interview_updated_at, i.created_at AS interview_created_at, l.created_at, l.call_status,
            EXISTS (SELECT 1 FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
                WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
                  AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
                  AND el.status_assigned = 'Interview Interested') AS has_interested,
            (SELECT MAX(ec.started_at) FROM `calls` ec INNER JOIN `call_logs` el ON el.call_id = ec.id
                WHERE ec.lead_id = i.lead_id AND ec.deleted_at IS NULL
                  AND el.id = (SELECT MAX(el2.id) FROM `call_logs` el2 WHERE el2.call_id = ec.id)
                  AND el.status_assigned = 'Interview Interested') AS latest_interested_at
            FROM interviews i INNER JOIN leads l ON l.id = i.lead_id WHERE " . implode(' AND ', $where));
        $stmt->execute($params);
        $today = Clock::istTodayDate();
        [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
        $activeDate = $date !== '' ? $date : $today;
        $result = $empty;
        foreach ($stmt->fetchAll() as $row) {
            $result['total']++;
            $result['lead_ids'][] = (int) $row['lead_id'];
            $hasInterested = (int) $row['has_interested'] === 1 || (string) ($row['call_status'] ?? '') === 'Interview Interested';
            $result['interested'] += $hasInterested ? 1 : 0;
            $latestInterestTs = (string) ($row['latest_interested_at'] ?: $row['interview_created_at'] ?: $row['created_at']);
            if ($hasInterested && $latestInterestTs >= $todayStartUtc && $latestInterestTs <= $todayEndUtc) {
                $result['today_interested']++;
            }
            $result['pending'] += $row['stage'] === 'Pending Scheduling' ? 1 : 0;
            $result['scheduled'] += $row['scheduled_date'] === $activeDate && in_array($row['stage'], ['Scheduled', 'Today Final Confirmed'], true) ? 1 : 0;
            $result['scheduled_all'] += $row['scheduled_date'] !== null && $row['stage'] === 'Scheduled' ? 1 : 0;
            $result['confirmed'] += $row['stage'] === 'Today Final Confirmed' && $row['scheduled_date'] === $activeDate ? 1 : 0;
            $result['cancelled'] += $row['stage'] === 'Cancelled' ? 1 : 0;
            $result['completed'] += $row['stage'] === 'Completed' ? 1 : 0;
            $updatedAt = (string) ($row['interview_updated_at'] ?? '');
            $isTodayDone = $row['stage'] === 'Completed'
                && ($row['scheduled_date'] === $today || ($updatedAt >= $todayStartUtc && $updatedAt <= $todayEndUtc));
            $result['today_completed'] += $isTodayDone ? 1 : 0;
            $result['no_show'] += $row['stage'] === 'No Show' ? 1 : 0;
            $result['old_pending'] += $row['stage'] === 'Old Pending' ? 1 : 0;
            $result['next_followup'] += $row['stage'] === 'Next Followup' ? 1 : 0;
            $result['upcoming_interested'] += $hasInterested && $row['scheduled_date'] !== null && $row['scheduled_date'] >= $today && in_array($row['stage'], ['Scheduled', 'Today Final Confirmed'], true) ? 1 : 0;
            $result['old_interested_followup'] += $hasInterested && $latestInterestTs < $todayStartUtc && ($row['scheduled_date'] === null || $row['scheduled_date'] < $today) && !in_array($row['stage'], ['Cancelled', 'Today Final Confirmed', 'Completed'], true) ? 1 : 0;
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
    public function listFiltered(string $stageFilter = '', int $limit = 200, string $sourceFilter = '', string $search = '', string $scheduledDate = '', string $interestDate = '', string $callFilter = '', string $branch = '', bool $countOnly = false): array
    {
        $this->ensureBranchColumn();
        $sql = "SELECT i.*, l.name, l.phone_e164 AS phone, l.source, l.city, l.call_status, l.call_duration,
                       (SELECT GROUP_CONCAT(DISTINCT lo.origin) FROM `lead_origins` lo WHERE lo.lead_id = l.id) AS origin_labels,
                       l.ai_notes, l.interest_summary, l.transcript, l.recording_url, l.vozon_call_id, l.do_not_call
                FROM `interviews` i
                INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL";
        $clauses = [];
        $params = [];
        if ($stageFilter === 'Scheduled') {
            $clauses[] = "i.scheduled_date IS NOT NULL AND i.stage = 'Scheduled'";
        } elseif ($stageFilter === 'Today Total') {
            $clauses[] = "i.scheduled_date IS NOT NULL AND i.stage IN ('Scheduled', 'Today Final Confirmed')";
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
                $clauses[] = 'i.scheduled_date = ?';
                $params[] = Clock::istTodayDate();
            }
        } elseif ($stageFilter === 'Today Final Confirmed') {
            $clauses[] = "i.stage = 'Today Final Confirmed'";
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
                $clauses[] = 'i.scheduled_date = ?';
                $params[] = Clock::istTodayDate();
            }
        } elseif ($stageFilter === 'Today Interview Done') {
            [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
            $clauses[] = "i.stage = 'Completed' AND (i.scheduled_date = ? OR i.updated_at BETWEEN ? AND ?)";
            array_push($params, Clock::istTodayDate(), $todayStartUtc, $todayEndUtc);
        } elseif ($stageFilter !== '' && in_array($stageFilter, StageCatalog::INTERVIEW_STAGES, true)) {
            $clauses[] = 'i.stage = ?';
            $params[] = $stageFilter;
        }
        $sourceFilter = trim($sourceFilter);
        if ($sourceFilter !== '') {
            $clauses[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($sourceFilter);
        }
        $branch = trim($branch);
        if ($branch !== '' && in_array($branch, StageCatalog::INTERVIEW_BRANCHES, true)) {
            $clauses[] = 'i.branch = ?';
            $params[] = $branch;
        }
        $scheduledDate = trim($scheduledDate);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
            $clauses[] = 'i.scheduled_date = ?';
            $params[] = $scheduledDate;
        }
        $this->appendInterestDateFilter($clauses, $params, $interestDate);
        if ($callFilter === 'received') {
            $cond = CallRepository::outcomeStageCondition('Call Received', 'cf');
            $clauses[] = "EXISTS (SELECT 1 FROM `calls` cf WHERE cf.lead_id = i.lead_id AND cf.deleted_at IS NULL AND {$cond})";
        } elseif ($callFilter === 'failed') {
            $cond = CallRepository::outcomeStageCondition('Call Failed', 'cf');
            $clauses[] = "EXISTS (SELECT 1 FROM `calls` cf WHERE cf.lead_id = i.lead_id AND cf.deleted_at IS NULL AND {$cond})";
        } elseif ($callFilter === 'today_not_received') {
            [$todayStartUtc, $todayEndUtc] = Clock::istDayRangeUtc();
            $missedCond = CallRepository::outcomeStageCondition('Not Received', 'cf');
            $receivedExistsCond = CallRepository::outcomeStageCondition('Call Received', 'cr');
            $clauses[] = "EXISTS (SELECT 1 FROM `calls` cf WHERE cf.lead_id = i.lead_id AND cf.deleted_at IS NULL AND cf.started_at BETWEEN ? AND ? AND {$missedCond})";
            $clauses[] = "NOT EXISTS (SELECT 1 FROM `calls` cr WHERE cr.lead_id = i.lead_id AND cr.deleted_at IS NULL AND cr.started_at BETWEEN ? AND ? AND {$receivedExistsCond})";
            array_push($params, $todayStartUtc, $todayEndUtc, $todayStartUtc, $todayEndUtc);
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
        if ($countOnly) {
            $sql = 'SELECT COUNT(*) AS total ' . substr($sql, strpos($sql, 'FROM `interviews` i'));
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            return [['total' => (int) $stmt->fetchColumn()]];
        }
        $sql .= ' ORDER BY i.id DESC LIMIT ?';

        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();
        return $this->hydrateInterviewCallEvidence($rows);
    }

    /**
     * Batch-hydrates latest call_id, recording_url, and transcription in 1 indexed query instead of 8 subqueries per row.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function hydrateInterviewCallEvidence(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $leadIds = [];
        $providerCallIds = [];
        foreach ($rows as $row) {
            $lid = (int) ($row['lead_id'] ?? 0);
            if ($lid > 0) {
                $leadIds[$lid] = $lid;
            }
            $vcid = trim((string) ($row['vozon_call_id'] ?? ''));
            if ($vcid !== '') {
                $providerCallIds[$vcid] = $vcid;
            }
        }
        $callsByLead = [];
        $callsByProvider = [];
        $clauses = [];
        $params = [];
        if ($leadIds !== []) {
            $ids = array_values($leadIds);
            $clauses[] = 'lead_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...$ids);
        }
        if ($providerCallIds !== []) {
            $pcids = array_values($providerCallIds);
            $clauses[] = 'provider_call_id IN (' . implode(',', array_fill(0, count($pcids), '?')) . ')';
            array_push($params, ...$pcids);
        }
        if ($clauses !== []) {
            $stmt = $this->pdo->prepare(
                'SELECT id, lead_id, provider_call_id, recording_url, transcription
                 FROM `calls`
                 WHERE `deleted_at` IS NULL AND (' . implode(' OR ', $clauses) . ')
                 ORDER BY id DESC'
            );
            $stmt->execute($params);
            foreach ($stmt->fetchAll() as $call) {
                $clid = (int) ($call['lead_id'] ?? 0);
                if ($clid > 0) {
                    $callsByLead[$clid][] = $call;
                }
                $pcid = trim((string) ($call['provider_call_id'] ?? ''));
                if ($pcid !== '') {
                    $callsByProvider[$pcid] = $call;
                }
            }
        }
        foreach ($rows as &$row) {
            $lid = (int) ($row['lead_id'] ?? 0);
            $vcid = trim((string) ($row['vozon_call_id'] ?? ''));
            $candidates = [];
            if ($vcid !== '' && isset($callsByProvider[$vcid])) {
                $candidates[] = $callsByProvider[$vcid];
            }
            foreach ($callsByLead[$lid] ?? [] as $c) {
                $candidates[] = $c;
            }
            $callId = null;
            $recUrl = null;
            $transcript = null;
            foreach ($candidates as $c) {
                $hasRec = trim((string) ($c['recording_url'] ?? '')) !== '';
                if ($callId === null && $hasRec) {
                    $callId = (int) $c['id'];
                }
                if ($recUrl === null && $hasRec) {
                    $recUrl = (string) $c['recording_url'];
                }
                if ($transcript === null && trim((string) ($c['transcription'] ?? '')) !== '') {
                    $transcript = (string) $c['transcription'];
                }
            }
            if ($callId === null && $candidates !== []) {
                $callId = (int) $candidates[0]['id'];
            }
            $row['call_id'] = $callId;
            $row['call_recording_url'] = $recUrl;
            $row['call_transcription'] = $transcript;
        }
        unset($row);
        return $rows;
    }

    /**
     * @return array<string, int>
     */
    public function dailyCountsForMonth(string $ym, string $source = '', string $search = '', string $stage = '', string $interestDate = ''): array
    {
        if (!preg_match('/^\d{4}-\d{2}$/', $ym)) {
            $ym = substr(Clock::istTodayDate(), 0, 7);
        }
        $firstDay = $ym . '-01';
        $lastDay = (new \DateTimeImmutable($firstDay, new \DateTimeZone('Asia/Kolkata')))->format('Y-m-t');
        $where = ["i.scheduled_date BETWEEN ? AND ?", "i.stage IN ('Scheduled', 'Today Final Confirmed')"];
        $params = [$firstDay, $lastDay];
        if ($source !== '') {
            $where[] = 'l.source = ?';
            $params[] = \LeadOps\Domain\Lead\SourceCatalog::normalize($source);
        }
        $branch = trim($branch);
        if ($branch !== '' && in_array($branch, StageCatalog::INTERVIEW_BRANCHES, true)) {
            $where[] = 'i.branch = ?';
            $params[] = $branch;
        }
        if (trim($search) !== '') {
            $term = '%' . trim($search) . '%';
            $where[] = '(l.name LIKE ? OR l.phone_e164 LIKE ? OR l.city LIKE ? OR i.interview_notes LIKE ?)';
            array_push($params, $term, $term, $term, $term);
        }
        if ($stage !== '') {
            $where[] = 'i.stage = ?';
            $params[] = $stage;
        }
        $this->appendInterestDateFilter($where, $params, $interestDate);
        $stmt = $this->pdo->prepare(
            'SELECT i.scheduled_date, COUNT(*) AS cnt FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE ' . implode(' AND ', $where) . ' GROUP BY i.scheduled_date'
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $d = (string) ($row['scheduled_date'] ?? '');
            if ($d !== '') {
                $out[$d] = (int) $row['cnt'];
            }
        }
        return $out;
    }

    /**
     * Distinct lead sources present across all interview pipeline records.
     *
     * @return list<string>
     */
    public function distinctSources(): array
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT l.source FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE l.source <> '' ORDER BY l.source ASC"
        );
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** @param list<string> $where @param list<mixed> $params */
    private function appendInterestDateFilter(array &$where, array &$params, string $interestDate): void
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $interestDate)) {
            return;
        }
        [$start, $end] = Clock::istDayRangeUtc($interestDate);
        $hasInterestedCallExpr = "EXISTS (SELECT 1 FROM `calls` ic INNER JOIN `call_logs` il ON il.call_id = ic.id
            WHERE ic.lead_id = i.lead_id AND ic.deleted_at IS NULL
              AND il.id = (SELECT MAX(il2.id) FROM `call_logs` il2 WHERE il2.call_id = ic.id)
              AND il.status_assigned = 'Interview Interested')";
        $where[] = "(EXISTS (SELECT 1 FROM `calls` ic INNER JOIN `call_logs` il ON il.call_id = ic.id
            WHERE ic.lead_id = i.lead_id AND ic.deleted_at IS NULL AND ic.started_at BETWEEN ? AND ?
              AND il.id = (SELECT MAX(il2.id) FROM `call_logs` il2 WHERE il2.call_id = ic.id)
              AND il.status_assigned = 'Interview Interested')
            OR (l.call_status = 'Interview Interested' AND NOT {$hasInterestedCallExpr} AND i.created_at BETWEEN ? AND ?))";
        array_push($params, $start, $end, $start, $end);
    }
}
