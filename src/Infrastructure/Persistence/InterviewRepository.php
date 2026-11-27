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

    public function ensureForLead(int $leadId, string $stage = 'Today Total', ?string $notes = null): bool
    {
        $chk = $this->pdo->prepare('SELECT `id` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
        $chk->execute([$leadId]);
        if ($chk->fetchColumn()) {
            return false;
        }
        $now = Clock::utcNow();
        $todayIst = Clock::istTodayDate();
        $stmt = $this->pdo->prepare(
            'INSERT INTO `interviews` (`lead_id`, `stage`, `scheduled_date`, `scheduled_time`, `interview_notes`, `created_at`, `updated_at`) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $leadId,
            $stage,
            $todayIst,
            '11:00:00',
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
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) AS total_interview,
                    SUM(CASE WHEN i.stage IN ('Today Total', 'Today Final Confirmed', 'Cancelled') OR i.scheduled_date = ? THEN 1 ELSE 0 END) AS today_total,
                    SUM(CASE WHEN i.stage = 'Today Final Confirmed' THEN 1 ELSE 0 END) AS today_confirmed,
                    SUM(CASE WHEN i.stage = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled,
                    SUM(CASE WHEN i.stage = 'Old Pending' THEN 1 ELSE 0 END) AS old_pending,
                    SUM(CASE WHEN i.stage = 'Next Followup' THEN 1 ELSE 0 END) AS next_followup
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL"
        );
        $stmt->execute([$todayIst]);
        $row = $stmt->fetch() ?: [];

        return [
            'Total Interview' => (int) ($row['total_interview'] ?? 0),
            'Today Total' => (int) ($row['today_total'] ?? 0),
            'Today Final Confirmed' => (int) ($row['today_confirmed'] ?? 0),
            'Cancelled' => (int) ($row['cancelled'] ?? 0),
            'Old Pending' => (int) ($row['old_pending'] ?? 0),
            'Next Followup' => (int) ($row['next_followup'] ?? 0),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFiltered(string $stageFilter = '', int $limit = 200): array
    {
        $sql = 'SELECT i.*, l.name, l.phone_e164 AS phone, l.source, l.city
                FROM `interviews` i
                INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL';
        $params = [];
        if ($stageFilter === 'Today Total') {
            $sql .= " WHERE (i.stage IN ('Today Total', 'Today Final Confirmed', 'Cancelled') OR i.scheduled_date = ?)";
            $params[] = Clock::istTodayDate();
        } elseif ($stageFilter !== '' && in_array($stageFilter, StageCatalog::INTERVIEW_STAGES, true)) {
            $sql .= ' WHERE i.stage = ?';
            $params[] = $stageFilter;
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
}
