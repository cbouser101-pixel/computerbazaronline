<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Persistence;

use LeadOps\Core\Clock;
use PDO;

final class JobRepository
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function enqueue(
        int $leadId,
        int $departmentId,
        ?int $campaignId,
        string $idempotencyKey,
        string $triggerType = 'auto_new_lead',
        int $maxAttempts = 1,
        ?string $runAfterUtc = null
    ): bool {
        $chk = $this->pdo->prepare('SELECT `id` FROM `outbound_call_jobs` WHERE `idempotency_key` = ? LIMIT 1');
        $chk->execute([$idempotencyKey]);
        if ($chk->fetchColumn()) {
            return false;
        }
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            "INSERT INTO `outbound_call_jobs` (`lead_id`, `department_id`, `campaign_id`, `idempotency_key`, `trigger_type`, `status`, `attempts`, `max_attempts`, `run_after`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, 'queued', 0, ?, ?, ?, ?)"
        );
        try {
            $stmt->execute([
                $leadId,
                $departmentId,
                $campaignId,
                $idempotencyKey,
                $triggerType,
                max(1, $maxAttempts),
                $runAfterUtc ?? $now,
                $now,
                $now,
            ]);
        } catch (\PDOException $e) {
            $chk->execute([$idempotencyKey]);
            if ($chk->fetchColumn()) {
                return false;
            }
            throw $e;
        }
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fetchDueCandidates(int $limit = 10, ?int $campaignId = null): array
    {
        $now = Clock::utcNow();
        $target = max(1, min(200, $limit));
        $baseSelect = "SELECT j.*, l.name AS lead_name, l.city AS lead_city, l.phone_e164, l.source, l.do_not_call, l.external_id, l.custom_fields_json, l.department_stage, l.created_at AS lead_created_at,
                       d.name AS department_name, d.vozon_agent_id AS dept_agent_id, d.calling_start, d.calling_end, d.auto_call_enabled,
                       d.auto_retry_attempts, d.auto_retry_delay_minutes, d.enabled AS dept_enabled,
                       c.status AS campaign_status, c.name AS camp_name, c.vozon_agent_id AS camp_agent_id, c.daily_limit AS camp_daily_limit, c.concurrency AS camp_concurrency,
                       c.window_start AS camp_window_start, c.window_end AS camp_window_end, c.retry_attempts, c.retry_delay_hours
                FROM `outbound_call_jobs` j
                INNER JOIN `leads` l ON l.id = j.lead_id AND l.deleted_at IS NULL
                INNER JOIN `departments` d ON d.id = j.department_id
                LEFT JOIN `campaigns` c ON c.id = j.campaign_id";

        if ($campaignId !== null) {
            $sql = $baseSelect . "
                WHERE j.status = 'queued' AND j.run_after <= ? AND d.enabled = 1
                  AND c.status = 'active' AND j.campaign_id = ?
                ORDER BY j.run_after ASC, j.id ASC
                LIMIT ?";
            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(1, $now);
            $stmt->bindValue(2, $campaignId, PDO::PARAM_INT);
            $stmt->bindValue(3, $target, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll();
        }

        // Fetch per enabled department (plus active campaigns) so a backlog in one queue never starves Parcel, Hold, Failed Payment, or HR Interview.
        $deptIds = array_map('intval', $this->pdo->query('SELECT `id` FROM `departments` WHERE `enabled` = 1 AND `auto_call_enabled` = 1 ORDER BY `id` ASC')->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $perDeptCap = max(8, min(40, (int) ceil($target / max(1, count($deptIds))) + 5));

        $byDept = [];
        $seenJobIds = [];
        $deptStmt = $this->pdo->prepare(
            $baseSelect . "
            WHERE j.status = 'queued' AND j.run_after <= ? AND d.enabled = 1 AND d.auto_call_enabled = 1
              AND j.campaign_id IS NULL AND j.department_id = ?
            ORDER BY j.run_after ASC, j.id ASC
            LIMIT ?"
        );
        foreach ($deptIds as $dId) {
            $deptStmt->bindValue(1, $now);
            $deptStmt->bindValue(2, $dId, PDO::PARAM_INT);
            $deptStmt->bindValue(3, $perDeptCap, PDO::PARAM_INT);
            $deptStmt->execute();
            foreach ($deptStmt->fetchAll() as $row) {
                $jid = (int) $row['id'];
                if (isset($seenJobIds[$jid])) {
                    continue;
                }
                $seenJobIds[$jid] = true;
                $byDept[$dId][] = $row;
            }
        }

        $campStmt = $this->pdo->prepare(
            $baseSelect . "
            WHERE j.status = 'queued' AND j.run_after <= ? AND d.enabled = 1
              AND j.campaign_id IS NOT NULL AND c.status = 'active'
            ORDER BY j.run_after ASC, j.id ASC
            LIMIT ?"
        );
        $campStmt->bindValue(1, $now);
        $campStmt->bindValue(2, $perDeptCap * 2, PDO::PARAM_INT);
        $campStmt->execute();
        foreach ($campStmt->fetchAll() as $row) {
            $jid = (int) $row['id'];
            if (isset($seenJobIds[$jid])) {
                continue;
            }
            $seenJobIds[$jid] = true;
            $byDept['camp:' . (int) $row['campaign_id']][] = $row;
        }

        $interleaved = [];
        while (count($interleaved) < $target && $byDept !== []) {
            foreach ($byDept as $bucketKey => &$queue) {
                $next = array_shift($queue);
                if ($next !== null) {
                    $interleaved[] = $next;
                    if (count($interleaved) >= $target) {
                        break 2;
                    }
                }
                if ($queue === []) {
                    unset($byDept[$bucketKey]);
                }
            }
            unset($queue);
        }
        return $interleaved;
    }

    /** @return array{queued: int, sending: int, failed: int, uncertain: int, waiting_reason: string, uncertain_reason: string} */
    public function departmentQueueSummary(int $departmentId): array
    {
        $deptStmt = $this->pdo->prepare('SELECT `name`, `calling_start`, `calling_end` FROM `departments` WHERE `id` = ? LIMIT 1');
        $deptStmt->execute([$departmentId]);
        $deptRow = $deptStmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $winJoin = ' INNER JOIN `leads` l ON l.`id` = j.`lead_id` AND l.`deleted_at` IS NULL';
        $winWhere = '';
        $winParams = [];
        if (strcasecmp((string) ($deptRow['name'] ?? ''), 'Sales') === 0) {
            $ws = trim((string) ($deptRow['calling_start'] ?? '19:00')) ?: '19:00';
            $we = trim((string) ($deptRow['calling_end'] ?? '09:00')) ?: '09:00';
            if ($ws !== '00:00' || $we !== '23:59') {
                $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
                $hmExpr = $driver === 'sqlite'
                    ? "strftime('%H:%M', datetime(l.`created_at`, '+330 minutes'))"
                    : "DATE_FORMAT(DATE_ADD(l.`created_at`, INTERVAL 330 MINUTE), '%H:%i')";
                $winWhere = $ws > $we ? " AND ($hmExpr >= ? OR $hmExpr <= ?)" : " AND ($hmExpr >= ? AND $hmExpr <= ?)";
                $winParams = [$ws, $we];
            }
        }

        $stmt = $this->pdo->prepare(
            "SELECT
                SUM(CASE WHEN j.`status` = 'queued' THEN 1 ELSE 0 END) AS queued_cnt,
                SUM(CASE WHEN j.`status` = 'sending' THEN 1 ELSE 0 END) AS sending_cnt,
                SUM(CASE WHEN j.`status` = 'failed' THEN 1 ELSE 0 END) AS failed_cnt,
                SUM(CASE WHEN j.`status` = 'uncertain' THEN 1 ELSE 0 END) AS uncertain_cnt
             FROM `outbound_call_jobs` j{$winJoin}
             WHERE j.`department_id` = ?{$winWhere}"
        );
        $stmt->execute(array_merge([$departmentId], $winParams));
        $row = $stmt->fetch() ?: [];

        $queuedCnt = (int) ($row['queued_cnt'] ?? 0);
        $sendingCnt = (int) ($row['sending_cnt'] ?? 0);
        $failedCnt = (int) ($row['failed_cnt'] ?? 0);
        $uncertainCnt = (int) ($row['uncertain_cnt'] ?? 0);

        $queuedReasonStmt = $this->pdo->prepare(
            "SELECT j.`last_error` FROM `outbound_call_jobs` j{$winJoin}
             WHERE j.`department_id` = ? AND j.`status` = 'queued'
               AND j.`last_error` IS NOT NULL AND TRIM(j.`last_error`) <> ''
               AND j.`last_error` NOT LIKE 'Queued — waiting for active call%'
               AND j.`last_error` NOT LIKE 'Waiting for active call%'
               AND j.`last_error` NOT LIKE 'Waiting for workspace%'
               AND j.`last_error` NOT LIKE 'Waiting for 1 CPS%'
               AND j.`last_error` NOT LIKE 'Carrier busy%'
               AND j.`last_error` NOT LIKE 'Vozon call failed (HTTP 500)%'
               AND j.`last_error` NOT LIKE '%cancelled or superseded%'
               AND j.`last_error` NOT LIKE '%Superseded%'
               AND j.`last_error` NOT LIKE '[r=%'{$winWhere}
             ORDER BY j.`updated_at` DESC, j.`id` DESC LIMIT 1"
        );
        $queuedReasonStmt->execute(array_merge([$departmentId], $winParams));
        $reason = trim((string) ($queuedReasonStmt->fetchColumn() ?: ''));

        $uncertainReason = '';
        if ($uncertainCnt > 0) {
            $uncertainStmt = $this->pdo->prepare(
                "SELECT j.`last_error` FROM `outbound_call_jobs` j{$winJoin}
                 WHERE j.`department_id` = ? AND j.`status` = 'uncertain'
                   AND j.`last_error` IS NOT NULL AND TRIM(j.`last_error`) <> ''{$winWhere}
                 ORDER BY j.`updated_at` DESC, j.`id` DESC LIMIT 1"
            );
            $uncertainStmt->execute(array_merge([$departmentId], $winParams));
            $uncertainReason = trim((string) ($uncertainStmt->fetchColumn() ?: ''));
        }

        return [
            'queued' => $queuedCnt,
            'sending' => $sendingCnt,
            'failed' => $failedCnt,
            'uncertain' => $uncertainCnt,
            'waiting_reason' => $reason,
            'uncertain_reason' => $uncertainReason,
        ];
    }

    /** Resolves any uncertain timeout job when a synced Vozon call matches that lead around the attempt window. */
    public function resolveUncertainByCall(int $leadId, string $providerCallId, string $startedUtc): int
    {
        if ($leadId <= 0 || trim($providerCallId) === '') {
            return 0;
        }
        $stmt = $this->pdo->prepare(
            "SELECT `id`, `campaign_id`, `updated_at` FROM `outbound_call_jobs` WHERE `lead_id` = ? AND `status` = 'uncertain'"
        );
        $stmt->execute([$leadId]);
        $rows = $stmt->fetchAll();
        if ($rows === []) {
            return 0;
        }

        $callTs = $startedUtc !== '' ? strtotime($startedUtc . ' UTC') : time();
        $now = Clock::utcNow();
        $resolved = 0;

        foreach ($rows as $job) {
            $jobTs = strtotime((string) ($job['updated_at'] ?? '1970-01-01') . ' UTC');
            // Provider may have started the call up to 5 minutes before the HTTP/lease timeout updated the job.
            if ($jobTs !== false && $callTs !== false && $callTs < ($jobTs - 300)) {
                continue;
            }
            $upd = $this->pdo->prepare(
                "UPDATE `outbound_call_jobs` SET `status` = 'accepted', `provider_call_id` = ?, `last_error` = '', `locked_until` = NULL, `updated_at` = ? WHERE `id` = ? AND `status` = 'uncertain'"
            );
            $upd->execute([$providerCallId, $now, (int) $job['id']]);
            if ($upd->rowCount() === 1) {
                $resolved++;
                if ($job['campaign_id'] !== null) {
                    $this->pdo->prepare(
                        "UPDATE `campaign_contacts` SET `status` = 'accepted', `last_error` = '', `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ? AND `status` = 'failed'"
                    )->execute([$now, (int) $job['campaign_id'], $leadId]);
                }
            }
        }
        return $resolved;
    }

    /**
     * Reconciles uncertain timeout jobs after a successful Vozon call sync.
     * Matching calls in `calls` promote the job to `accepted`; older unplaced jobs are requeued once or failed cleanly.
     *
     * @return array{resolved: int, requeued: int, failed: int}
     */
    public function reconcileStaleUncertainJobs(int $minAgeSeconds = 180, ?int $departmentId = null): array
    {
        $sql = "SELECT `id`, `lead_id`, `campaign_id`, `attempts`, `max_attempts`, `updated_at` FROM `outbound_call_jobs` WHERE `status` = 'uncertain'";
        $params = [];
        if ($departmentId !== null) {
            $sql .= ' AND `department_id` = ?';
            $params[] = $departmentId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        $out = ['resolved' => 0, 'requeued' => 0, 'failed' => 0];
        if ($rows === []) {
            return $out;
        }

        $now = Clock::utcNow();
        $cutoff = Clock::utcAfterSeconds(-max(10, $minAgeSeconds));
        $findCall = $this->pdo->prepare(
            "SELECT `provider_call_id` FROM `calls`
             WHERE `lead_id` = ? AND `deleted_at` IS NULL AND `started_at` >= ?
             ORDER BY `started_at` DESC, `id` DESC LIMIT 1"
        );

        foreach ($rows as $job) {
            $jobId = (int) $job['id'];
            $leadId = (int) $job['lead_id'];
            $updatedAt = (string) ($job['updated_at'] ?? $now);
            $ts = strtotime($updatedAt . ' UTC');
            $windowStart = $ts !== false ? gmdate('Y-m-d H:i:s', $ts - 300) : Clock::utcAfterSeconds(-600);

            $findCall->execute([$leadId, $windowStart]);
            $matchedCallId = (string) ($findCall->fetchColumn() ?: '');
            if ($matchedCallId !== '') {
                $this->pdo->prepare(
                    "UPDATE `outbound_call_jobs` SET `status` = 'accepted', `provider_call_id` = ?, `last_error` = '', `locked_until` = NULL, `updated_at` = ? WHERE `id` = ? AND `status` = 'uncertain'"
                )->execute([$matchedCallId, $now, $jobId]);
                if ($job['campaign_id'] !== null) {
                    $this->pdo->prepare(
                        "UPDATE `campaign_contacts` SET `status` = 'accepted', `last_error` = '', `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ? AND `status` IN ('failed', 'retry_wait')"
                    )->execute([$now, (int) $job['campaign_id'], $leadId]);
                }
                $out['resolved']++;
                continue;
            }

            if ($updatedAt > $cutoff) {
                continue;
            }

            $attempts = (int) ($job['attempts'] ?? 1);
            $maxAttempts = max(1, (int) ($job['max_attempts'] ?? 1));
            if ($attempts <= $maxAttempts) {
                $this->pdo->prepare(
                    "UPDATE `outbound_call_jobs` SET `status` = 'queued', `run_after` = ?, `last_error` = '', `locked_until` = NULL, `updated_at` = ? WHERE `id` = ? AND `status` = 'uncertain'"
                )->execute([$now, $now, $jobId]);
                if ($job['campaign_id'] !== null) {
                    $this->pdo->prepare(
                        "UPDATE `campaign_contacts` SET `status` = 'queued', `last_error` = '', `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ? AND `status` IN ('failed', 'retry_wait')"
                    )->execute([$now, (int) $job['campaign_id'], $leadId]);
                }
                $out['requeued']++;
            } else {
                $this->pdo->prepare(
                    "UPDATE `outbound_call_jobs` SET `status` = 'failed', `last_error` = 'Provider timeout; no call found in Vozon history.', `locked_until` = NULL, `updated_at` = ? WHERE `id` = ? AND `status` = 'uncertain'"
                )->execute([$now, $jobId]);
                $out['failed']++;
            }
        }

        return $out;
    }

    public function countDueQueued(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*)
             FROM `outbound_call_jobs` j
             INNER JOIN `leads` l ON l.id = j.lead_id AND l.deleted_at IS NULL
             INNER JOIN `departments` d ON d.id = j.department_id
             LEFT JOIN `campaigns` c ON c.id = j.campaign_id
             WHERE j.status = 'queued' AND j.run_after <= ? AND d.enabled = 1
               AND (j.campaign_id IS NOT NULL OR d.auto_call_enabled = 1)
               AND (j.campaign_id IS NULL OR c.status = 'active')"
        );
        $stmt->execute([Clock::utcNow()]);
        return (int) $stmt->fetchColumn();
    }

    /** Releases delayed non-feedback queued jobs and recent balance-failed jobs so calling resumes immediately after recharge. */
    public function releaseDelayedJobs(): int
    {
        $now = Clock::utcNow();
        $since = Clock::utcAfterSeconds(-604800);
        $u1 = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `run_after` = ?, `updated_at` = ?
             WHERE `status` = 'queued' AND `run_after` > ? AND `trigger_type` <> 'feedback_after_completion'"
        );
        $u1->execute([$now, $now, $now]);
        $released = $u1->rowCount();

        $u2 = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `status` = 'queued', `attempts` = 0, `run_after` = ?, `last_error` = 'Requeued after billing/recharge retry', `locked_until` = NULL, `updated_at` = ?
             WHERE `status` = 'failed' AND `updated_at` >= ?
               AND (LOWER(`last_error`) LIKE '%balance%' OR LOWER(`last_error`) LIKE '%credit%' OR LOWER(`last_error`) LIKE '%insufficient%' OR LOWER(`last_error`) LIKE '%recharge%' OR LOWER(`last_error`) LIKE '%payment%' OR LOWER(`last_error`) LIKE '%quota%' OR LOWER(`last_error`) LIKE '%fund%' OR LOWER(`last_error`) LIKE '%wallet%' OR LOWER(`last_error`) LIKE '%402%' OR LOWER(`last_error`) LIKE '%billing%')"
        );
        $u2->execute([$now, $now, $since]);
        return $released + $u2->rowCount();
    }

    /** Releases delayed/balance-failed jobs for a specific campaign when launched or resumed. */
    public function releaseCampaignDelayedJobs(int $campaignId): int
    {
        $now = Clock::utcNow();
        $u1 = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs` SET `run_after` = ?, `updated_at` = ?
             WHERE `campaign_id` = ? AND `status` = 'queued' AND `run_after` > ?"
        );
        $u1->execute([$now, $now, $campaignId, $now]);
        $u2 = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs` SET `status` = 'queued', `attempts` = 0, `run_after` = ?, `last_error` = 'Requeued on campaign resume', `locked_until` = NULL, `updated_at` = ?
             WHERE `campaign_id` = ? AND `status` = 'failed'
               AND (LOWER(`last_error`) LIKE '%balance%' OR LOWER(`last_error`) LIKE '%credit%' OR LOWER(`last_error`) LIKE '%insufficient%' OR LOWER(`last_error`) LIKE '%recharge%' OR LOWER(`last_error`) LIKE '%payment%' OR LOWER(`last_error`) LIKE '%quota%' OR LOWER(`last_error`) LIKE '%fund%' OR LOWER(`last_error`) LIKE '%wallet%' OR LOWER(`last_error`) LIKE '%402%' OR LOWER(`last_error`) LIKE '%billing%')"
        );
        $u2->execute([$now, $now, $campaignId]);
        return $u1->rowCount() + $u2->rowCount();
    }

    public function claimJob(int $jobId, string $workerId, int $leaseSeconds = 120): bool
    {
        $now = Clock::utcNow();
        $leaseUntil = Clock::utcAfterSeconds($leaseSeconds);
        $stmt = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `status` = 'sending', `worker_id` = ?, `locked_until` = ?, `attempts` = `attempts` + 1, `updated_at` = ?
             WHERE `id` = ? AND `status` = 'queued'"
        );
        $stmt->execute([$workerId, $leaseUntil, $now, $jobId]);
        return $stmt->rowCount() === 1;
    }

    public function markAccepted(int $jobId, string $providerCallId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs` SET `status` = 'accepted', `provider_call_id` = ?, `last_error` = '', `locked_until` = NULL, `updated_at` = ? WHERE `id` = ?"
        );
        $stmt->execute([$providerCallId, Clock::utcNow(), $jobId]);
    }

    public function markFailedOrRetry(int $jobId, string $status, string $error, ?string $nextRunAfterUtc = null): void
    {
        if ($status === 'queued' && $nextRunAfterUtc !== null) {
            $stmt = $this->pdo->prepare(
                "UPDATE `outbound_call_jobs` SET `status` = 'queued', `last_error` = ?, `run_after` = ?, `locked_until` = NULL, `updated_at` = ? WHERE `id` = ?"
            );
            $stmt->execute([substr($error, 0, 2000), $nextRunAfterUtc, Clock::utcNow(), $jobId]);
            return;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE `outbound_call_jobs` SET `status` = ?, `last_error` = ?, `locked_until` = NULL, `updated_at` = ? WHERE `id` = ?'
        );
        $stmt->execute([$status, substr($error, 0, 2000), Clock::utcNow(), $jobId]);
    }

    public function releaseTransientRetry(int $jobId, string $error, string $nextRunAfterUtc): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `status` = 'queued',
                 `attempts` = CASE WHEN `attempts` > 0 THEN `attempts` - 1 ELSE 0 END,
                 `last_error` = ?,
                 `run_after` = ?,
                 `locked_until` = NULL,
                 `updated_at` = ?
             WHERE `id` = ?"
        );
        $stmt->execute([substr($error, 0, 2000), $nextRunAfterUtc, Clock::utcNow(), $jobId]);
    }

    public function releaseConcurrencyWaitingJobs(?int $departmentId = null): int
    {
        $now = Clock::utcNow();
        $sql = "UPDATE `outbound_call_jobs`
                SET `run_after` = ?, `updated_at` = ?
                WHERE `status` = 'queued'
                  AND `run_after` > ?
                  AND (
                      `last_error` LIKE 'Queued — waiting for active call%'
                      OR `last_error` LIKE 'Waiting for active call%'
                      OR `last_error` LIKE 'Waiting for workspace%'
                      OR `last_error` LIKE 'Waiting for 1 CPS%'
                      OR `last_error` LIKE '%429%'
                      OR `last_error` LIKE '%cancelled or superseded%'
                      OR `last_error` LIKE 'Transient provider%'
                  )";
        $params = [$now, $now, $now];
        if ($departmentId !== null && $departmentId > 0) {
            $sql .= ' AND `department_id` = ?';
            $params[] = $departmentId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function reclaimExpiredLeases(): int
    {
        $now = Clock::utcNow();
        $stmt = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `status` = 'uncertain', `last_error` = 'Worker lease expired during provider request; check Vozon call history before retrying.', `locked_until` = NULL, `updated_at` = ?
             WHERE `status` = 'sending' AND `locked_until` IS NOT NULL AND `locked_until` < ?"
        );
        $stmt->execute([$now, $now]);
        return $stmt->rowCount();
    }

    public function countCampaignActiveCalls(int $campaignId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM `outbound_call_jobs` WHERE `campaign_id` = ? AND `status` = 'sending'");
        $stmt->execute([$campaignId]);
        return (int) $stmt->fetchColumn();
    }

    public function countCampaignCallsTodayIst(int $campaignId): int
    {
        [$startUtc, $endUtc] = Clock::istDayRangeUtc();
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM `outbound_call_jobs` WHERE `campaign_id` = ? AND `status` IN ('accepted', 'sending', 'uncertain') AND `updated_at` BETWEEN ? AND ?"
        );
        $stmt->execute([$campaignId, $startUtc, $endUtc]);
        return (int) $stmt->fetchColumn();
    }

    public function latestStatusForLead(int $leadId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT `status`, `last_error` FROM `outbound_call_jobs` WHERE `lead_id` = ? ORDER BY `id` DESC LIMIT 1');
        $stmt->execute([$leadId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function cancelSupersededAutomatic(int $leadId, string $currentKey, bool $eligible): void
    {
        $sql = "UPDATE outbound_call_jobs SET status='cancelled', last_error='Superseded by current CRM order status', updated_at=? WHERE lead_id=? AND campaign_id IS NULL AND status='queued'";
        $params = [Clock::utcNow(), $leadId];
        if ($eligible) {
            $sql .= " AND idempotency_key <> ? AND trigger_type <> 'auto_retry'";
            $params[] = $currentKey;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    public function markWaiting(int $jobId, string $reason, ?string $runAfter = null): void
    {
        $sql = "UPDATE outbound_call_jobs SET last_error=?, updated_at=?";
        $params = [$reason, Clock::utcNow()];
        if ($runAfter !== null) {
            $sql .= ', run_after=?';
            $params[] = $runAfter;
        }
        $params[] = $jobId;
        $this->pdo->prepare($sql . " WHERE id=? AND status='queued'")->execute($params);
    }

    public function rescheduleAutomatic(string $key, string $due): void
    {
        $this->pdo->prepare("UPDATE outbound_call_jobs SET run_after=?, updated_at=? WHERE idempotency_key=? AND status='queued' AND attempts=0 AND run_after<>?")->execute([$due, Clock::utcNow(), $key, $due]);
    }

    public function adoptLegacyAutomatic(int $leadId, string $key): void
    {
        $check = $this->pdo->prepare('SELECT id FROM outbound_call_jobs WHERE idempotency_key=?');
        $check->execute([$key]);
        if ($check->fetchColumn() !== false) {
            return;
        }
        $this->pdo->prepare("UPDATE outbound_call_jobs SET idempotency_key=?,updated_at=? WHERE lead_id=? AND idempotency_key=? AND campaign_id IS NULL")->execute([$key, Clock::utcNow(), $leadId, 'auto:lead:' . $leadId]);
    }
}
