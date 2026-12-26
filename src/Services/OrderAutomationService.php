<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\OrderWorkflow;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Infrastructure\Persistence\SettingsRepository;
use PDO;

final class OrderAutomationService
{
    private PDO $pdo;
    private LeadRepository $leads;
    private DepartmentRepository $departments;
    private JobRepository $jobs;
    private ?SettingsRepository $settings;

    public function __construct(PDO $pdo, LeadRepository $leads, DepartmentRepository $departments, JobRepository $jobs, ?SettingsRepository $settings = null)
    {
        $this->pdo = $pdo;
        $this->leads = $leads;
        $this->departments = $departments;
        $this->jobs = $jobs;
        $this->settings = $settings;
    }

    public function synchronize(int $leadId, bool $enqueue = true): bool
    {
        $lead = $this->leads->findById($leadId);
        if ($lead === null || !in_array($lead['department_name'], OrderWorkflow::DEPARTMENTS, true)) {
            return false;
        }
        $fields = json_decode((string) ($lead['custom_fields_json'] ?? '{}'), true) ?: [];
        $department = (string) $lead['department_name'];
        $plan = OrderWorkflow::callPlan($department, $fields, (string) $lead['department_stage']);
        $enqueue = $enqueue && ($fields['automation_enabled'] ?? true) !== false;
        $event = 'order:' . $leadId . ':' . (int) ($fields['workflow_revision'] ?? 1);
        if ($plan['eligible'] && (int) ($fields['workflow_revision'] ?? 1) <= 1) {
            $this->jobs->adoptLegacyAutomatic($leadId, $event);
        }
        $this->jobs->cancelSupersededAutomatic($leadId, $event, (bool) $plan['eligible'] && $enqueue && (int) $lead['do_not_call'] === 0);
        $queued = false;
        $dept = $this->departments->findByName($department);
        $withinSalesWindow = true;
        if (strcasecmp($department, 'Sales') === 0 && $dept !== null) {
            $leadIstHm = Clock::formatUtcToIst((string) ($lead['created_at'] ?? Clock::utcNow()), 'H:i');
            $withinSalesWindow = Clock::isWithinWindowHm(
                $leadIstHm,
                (string) ($dept['calling_start'] ?? '19:00'),
                (string) ($dept['calling_end'] ?? '09:00')
            );
        }
        if (!$withinSalesWindow) {
            $this->jobs->cancelSupersededAutomatic($leadId, $event, false);
            return false;
        }
        if ($enqueue && $plan['eligible'] && (int) $lead['do_not_call'] === 0 && $dept !== null && (int) $dept['auto_call_enabled'] === 1) {
            $maxAttempts = 1 + max(0, (int) ($dept['auto_retry_attempts'] ?? 1));
            $queued = $this->jobs->enqueue($leadId, (int) $lead['department_id'], null, $event, $department === 'Feedback' ? 'feedback_after_completion' : 'order_status_changed', $maxAttempts, $plan['run_after']);
            if ($department === 'Feedback') {
                $this->jobs->rescheduleAutomatic($event, $plan['run_after']);
            }
        }
        // A completion event creates an independent Feedback order; the Parcel history stays intact.
        if ($department !== 'Feedback') {
            $this->ensureFeedback($lead, $fields, $enqueue);
        }
        return $queued;
    }

    private function ensureFeedback(array $lead, array $fields, bool $enqueue): void
    {
        $dept = $this->departments->findByName('Feedback');
        $orderId = trim((string) ($fields['order_id'] ?? ''));
        if ($dept === null || $orderId === '') {
            return;
        }
        $feedback = $this->leads->findByOrderReference((int) $dept['id'], (string) $lead['phone_e164'], $orderId);
        $feedbackFields = $feedback !== null ? (json_decode((string) $feedback['custom_fields_json'], true) ?: []) : [];
        $completed = OrderWorkflow::completed($fields, (string) ($fields['workflow_stage'] ?? $lead['department_stage']));
        if (!$completed && $feedback === null) {
            return;
        }
        if (!$completed && (int) ($feedbackFields['feedback_source_lead_id'] ?? 0) !== (int) $lead['id']) {
            return;
        }
        if (!$completed) {
            $fields['order_status'] = (string) ($fields['workflow_stage'] ?? $lead['department_stage']);
            $fields['delivery_status'] = $fields['order_status'];
            $fields['parcel_status'] = $fields['order_status'];
        }
        if ($completed) {
            $fields['order_status'] = 'completed';
        }
        $fields['workflow_stage'] = 'Pending Feedback';
        $fields['feedback_source_lead_id'] = (int) $lead['id'];
        $oldFeedbackFields = $feedback !== null ? (json_decode((string) $feedback['custom_fields_json'], true) ?: []) : [];
        if (($oldFeedbackFields['feedback_automation_override'] ?? null) === false) {
            $fields['automation_enabled'] = false;
        }
        $fields['workflow_revision'] = max(1, (int) ($oldFeedbackFields['workflow_revision'] ?? 0) + ((string) ($oldFeedbackFields['order_status'] ?? '') !== (string) $fields['order_status'] ? 1 : 0));
        if ($feedback === null) {
            $id = $this->leads->create([
                'department_id' => (int) $dept['id'], 'name' => $lead['name'], 'phone_raw' => $lead['phone_raw'],
                'phone_e164' => $lead['phone_e164'], 'email' => $lead['email'], 'city' => $lead['city'], 'source' => $lead['source'],
                'call_status' => 'Pending Call', 'department_stage' => 'Pending Feedback',
                'ai_notes' => 'Order completed in CRM; feedback is scheduled three hours after completion.',
                'do_not_call' => (int) $lead['do_not_call'], 'followup_consent' => (int) $lead['followup_consent'],
                'external_id' => 'feedback:' . $orderId, 'custom_fields_json' => json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ]);
            $this->leads->recordOrigin($id, 'crm', 'feedback:source-lead:' . (int) $lead['id']);
        } else {
            $id = (int) $feedback['id'];
            $existingFields = json_decode((string) $feedback['custom_fields_json'], true) ?: [];
            $fields = array_merge($existingFields, $fields);
            $this->pdo->prepare('UPDATE leads SET custom_fields_json = ?, do_not_call = ?, updated_at = ? WHERE id = ?')->execute([
                json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), max((int) $lead['do_not_call'], (int) $feedback['do_not_call']), Clock::utcNow(), $id,
            ]);
        }
        if ((string) ($feedback['department_stage'] ?? 'Pending Feedback') === 'Pending Feedback') {
            $this->synchronize($id, $enqueue && $completed);
        }
    }

    /** Reconcile saved orders too, so automation does not depend on an open browser. */
    public function reconcile(int $limit = 200): int
    {
        $queued = 0;
        // First pick up recently ingested order leads without any queued/attempted job yet (e.g. Sales without order_id).
        $unqueuedStmt = $this->pdo->prepare(
            "SELECT l.id FROM leads l
             JOIN departments d ON d.id = l.department_id
             WHERE l.deleted_at IS NULL
               AND l.do_not_call = 0
               AND d.enabled = 1
               AND d.auto_call_enabled = 1
               AND d.name IN ('Parcel','Sales','Feedback','B2B Order','Final Customer Sales','RTO','Field Payment')
               AND NOT EXISTS (SELECT 1 FROM outbound_call_jobs oj WHERE oj.lead_id = l.id AND oj.campaign_id IS NULL)
             ORDER BY l.id DESC
             LIMIT ?"
        );
        $unqueuedStmt->bindValue(1, max(1, min(100, $limit)), PDO::PARAM_INT);
        $unqueuedStmt->execute();
        foreach ($unqueuedStmt->fetchAll(PDO::FETCH_COLUMN) as $uid) {
            $queued += $this->synchronize((int) $uid) ? 1 : 0;
        }

        $cursor = $this->settings !== null ? (int) $this->settings->get('order_automation_cursor', '0') : 0;
        $stmt = $this->pdo->prepare("SELECT l.id FROM leads l JOIN departments d ON d.id=l.department_id WHERE l.id>? AND l.deleted_at IS NULL AND d.name IN ('Parcel','Sales','Feedback','B2B Order','Final Customer Sales','RTO') AND d.enabled=1 ORDER BY l.id LIMIT ?");
        $stmt->bindValue(1, $cursor, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $queued += $this->synchronize((int) $id) ? 1 : 0;
        }
        if ($this->settings !== null) {
            $this->settings->set('order_automation_cursor', count($ids) < $limit ? '0' : (string) end($ids));
        }
        $queued += $this->reconcileScheduledInterviews($limit);
        $queued += $this->reconcileFinalCustomerSales($limit);
        return $queued;
    }

    /**
     * Routes an Interested lead from Sales or Field Payment (Failed Payment) into
     * Final Customer Sales as an independent follow-up lead tagged with its origin.
     */
    public function routeInterestedToFinalCustomerSales(int $sourceLeadId, bool $enqueueCall = true): ?int
    {
        if ($sourceLeadId <= 0) {
            return null;
        }
        $source = $this->leads->findById($sourceLeadId);
        if ($source === null || !empty($source['deleted_at'])) {
            return null;
        }
        $srcDeptName = (string) ($source['department_name'] ?? '');
        if (!in_array($srcDeptName, ['Sales', 'Field Payment'], true)) {
            return null;
        }
        if (strcasecmp((string) ($source['department_stage'] ?? ''), 'Interested') !== 0) {
            return null;
        }

        $fcDept = $this->departments->findByName('Final Customer Sales');
        if ($fcDept === null) {
            $this->departments->seedDefaults();
            $fcDept = $this->departments->findByName('Final Customer Sales');
        }
        if ($fcDept === null || (int) ($fcDept['enabled'] ?? 0) !== 1) {
            return null;
        }
        $fcDeptId = (int) $fcDept['id'];

        $sourceCf = json_decode((string) ($source['custom_fields_json'] ?? '{}'), true);
        $sourceCf = is_array($sourceCf) ? $sourceCf : [];
        $isFailedPaymentSource = strcasecmp($srcDeptName, 'Field Payment') === 0
            || strcasecmp((string) ($sourceCf['lead_type'] ?? ''), 'Failed Payment') === 0
            || strcasecmp((string) ($sourceCf['workflow_stage'] ?? ''), 'Failed Payment') === 0;
        $routedFrom = $isFailedPaymentSource ? 'Failed Payment' : 'Sales';

        $originKey = 'final-sales:source-lead:' . $sourceLeadId;
        $extStmt = $this->pdo->prepare(
            "SELECT * FROM `leads`
             WHERE `department_id` = ? AND `deleted_at` IS NULL
               AND (`external_id` = ? OR EXISTS (SELECT 1 FROM `lead_origins` lo WHERE lo.lead_id = leads.id AND lo.origin_key = ?))
             LIMIT 1"
        );
        $extStmt->execute([$fcDeptId, $originKey, $originKey]);
        $existing = $extStmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($existing === null && !empty($source['phone_e164'])) {
            $existing = $this->leads->findByPhoneInDepartments((string) $source['phone_e164'], [$fcDeptId]);
        }

        $carryFields = [];
        foreach (['interested_product', 'budget', 'customer_requirement', 'order_id', 'order_amount', 'payment_status', 'product_name'] as $k) {
            $v = trim((string) ($sourceCf[$k] ?? ''));
            if ($v !== '') {
                $carryFields[$k] = $v;
            }
        }
        $now = Clock::utcNow();

        if ($existing !== null) {
            $fcLeadId = (int) $existing['id'];
            $oldCf = json_decode((string) ($existing['custom_fields_json'] ?? '{}'), true);
            $oldCf = is_array($oldCf) ? $oldCf : [];
            $mergedCf = $oldCf;
            foreach ($carryFields as $ck => $cv) {
                if (trim((string) ($mergedCf[$ck] ?? '')) === '') {
                    $mergedCf[$ck] = $cv;
                }
            }
            if (empty($mergedCf['routed_from_department'])) {
                $mergedCf['routed_from_department'] = $routedFrom;
            }
            if (empty($mergedCf['lead_type'])) {
                $mergedCf['lead_type'] = $routedFrom;
            }
            if (empty($mergedCf['source_lead_id'])) {
                $mergedCf['source_lead_id'] = $sourceLeadId;
            }
            if ($mergedCf !== $oldCf) {
                $this->pdo->prepare('UPDATE `leads` SET `custom_fields_json` = ?, `updated_at` = ? WHERE `id` = ?')
                    ->execute([json_encode($mergedCf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $now, $fcLeadId]);
            }
            $this->leads->recordOrigin($fcLeadId, 'crm', $originKey, null, $originKey);
            return $fcLeadId;
        }

        $newCf = $carryFields + [
            'routed_from_department' => $routedFrom,
            'lead_type' => $routedFrom,
            'source_lead_id' => $sourceLeadId,
            'crm_synced_at' => $now,
            'automation_enabled' => $enqueueCall,
        ];
        $srcNote = trim((string) ($source['interest_summary'] ?: ($source['ai_notes'] ?? '')));
        $fcNote = 'From ' . $routedFrom . ' (Interested lead #' . $sourceLeadId . ')' . ($srcNote !== '' ? (': ' . $srcNote) : '');

        $fcLeadId = $this->leads->create([
            'department_id' => $fcDeptId,
            'source' => (string) ($source['source'] ?? 'Client CRM'),
            'name' => (string) ($source['name'] ?? 'Customer'),
            'phone_raw' => (string) ($source['phone_raw'] ?? $source['phone_e164']),
            'phone_e164' => (string) $source['phone_e164'],
            'email' => (string) ($source['email'] ?? ''),
            'city' => (string) ($source['city'] ?? ''),
            'call_status' => 'Pending Call',
            'department_stage' => StageCatalog::initialStageFor('Final Customer Sales'),
            'ai_notes' => mb_substr($fcNote, 0, 1500),
            'interest_summary' => $srcNote !== '' ? mb_substr($srcNote, 0, 500) : null,
            'followup_consent' => (int) ($source['followup_consent'] ?? 0),
            'do_not_call' => (int) ($source['do_not_call'] ?? 0),
            'external_id' => $originKey,
            'custom_fields_json' => json_encode($newCf, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        $this->leads->recordOrigin($fcLeadId, 'crm', $originKey, null, $originKey);

        $effectiveFcAgent = trim((string) ($fcDept['vozon_agent_id'] ?? ''));
        if ($effectiveFcAgent === '') {
            foreach (['Sales', 'Field Payment'] as $sharedDeptName) {
                $sharedDept = $this->departments->findByName($sharedDeptName);
                $candidateAgent = $sharedDept !== null ? trim((string) ($sharedDept['vozon_agent_id'] ?? '')) : '';
                if ($candidateAgent !== '') {
                    $effectiveFcAgent = $candidateAgent;
                    break;
                }
            }
        }
        if ($enqueueCall && (int) ($source['do_not_call'] ?? 0) === 0
            && (int) ($fcDept['auto_call_enabled'] ?? 0) === 1
            && $effectiveFcAgent !== '') {
            $maxAttempts = 1 + max(0, (int) ($fcDept['auto_retry_attempts'] ?? 1));
            $this->jobs->enqueue($fcLeadId, $fcDeptId, null, 'auto:lead:' . $fcLeadId, 'final_sales_from_interested', $maxAttempts, $now);
        }

        return $fcLeadId;
    }

    /**
     * Backfills Interested leads from Sales and Field Payment into Final Customer Sales cleanly.
     */
    public function reconcileFinalCustomerSales(int $limit = 200): int
    {
        $fcDept = $this->departments->findByName('Final Customer Sales');
        if ($fcDept === null || (int) ($fcDept['enabled'] ?? 0) !== 1) {
            return 0;
        }
        $fcDeptId = (int) $fcDept['id'];
        $salesResetStmt = $this->pdo->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'sales_reset_after_utc' LIMIT 1");
        $salesResetAfter = $salesResetStmt ? trim((string) ($salesResetStmt->fetchColumn() ?: '')) : '';

        $isSqlite = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $extConcatExpr = $isSqlite
            ? "('final-sales:source-lead:' || l.id)"
            : "CONCAT('final-sales:source-lead:', l.id)";
        $sql = "SELECT l.id
                FROM `leads` l
                INNER JOIN `departments` d ON d.id = l.department_id
                WHERE l.deleted_at IS NULL
                  AND d.name IN ('Sales', 'Field Payment')
                  AND l.department_stage = 'Interested'
                  AND NOT EXISTS (
                      SELECT 1 FROM `leads` fc
                      WHERE fc.department_id = ?
                        AND fc.deleted_at IS NULL
                        AND (
                            fc.external_id = {$extConcatExpr}
                            OR fc.phone_e164 = l.phone_e164
                        )
                  )";
        $params = [$fcDeptId];
        if ($salesResetAfter !== '') {
            $sql .= " AND (d.name <> 'Sales' OR l.created_at >= ?)";
            $params[] = $salesResetAfter;
        }
        $sql .= ' ORDER BY l.id DESC LIMIT ?';

        $stmt = $this->pdo->prepare($sql);
        $idx = 1;
        foreach ($params as $p) {
            $stmt->bindValue($idx++, $p);
        }
        $stmt->bindValue($idx, max(1, min(500, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        $routed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $srcId) {
            if ($this->routeInterestedToFinalCustomerSales((int) $srcId, true) !== null) {
                $routed++;
            }
        }
        return $routed;
    }

    /**
     * Schedules an HR Interview day-of confirmation call on the candidate's scheduled interview date
     * (or follow-up date), and cancels stale confirmation jobs if confirmed/completed/cancelled/rescheduled.
     */
    public function synchronizeInterviewConfirmation(int $leadId): bool
    {
        if ($leadId <= 0) {
            return false;
        }
        $dept = $this->departments->findByName('HR Interview');
        if ($dept === null || (int) ($dept['enabled'] ?? 0) !== 1) {
            return false;
        }
        $hrIvId = (int) $dept['id'];
        $stmt = $this->pdo->prepare(
            "SELECT i.stage, i.scheduled_date, l.department_id, l.do_not_call, l.follow_up_date
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE i.lead_id = ? LIMIT 1"
        );
        $stmt->execute([$leadId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $now = Clock::utcNow();
        if (!$row || (int) ($row['department_id'] ?? 0) !== $hrIvId || (int) ($row['do_not_call'] ?? 0) === 1) {
            $this->cancelQueuedInterviewConfirmations($leadId, '', $now);
            return false;
        }

        $stage = (string) ($row['stage'] ?? '');
        $targetDate = '';
        if ($stage === 'Scheduled') {
            $candDate = trim((string) ($row['scheduled_date'] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $candDate)) {
                $targetDate = $candDate;
            }
        } elseif ($stage === 'Next Followup') {
            $candDate = trim((string) ($row['scheduled_date'] ?: ($row['follow_up_date'] ?? '')));
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $candDate)) {
                $targetDate = $candDate;
            }
        }

        $todayIst = Clock::istTodayDate();
        if ($targetDate === '' || $targetDate < $todayIst) {
            $this->cancelQueuedInterviewConfirmations($leadId, '', $now);
            return false;
        }

        $key = 'iv-confirm:' . $leadId . ':' . $targetDate;
        $this->cancelQueuedInterviewConfirmations($leadId, $key, $now);

        if ((int) ($dept['auto_call_enabled'] ?? 0) !== 1 || trim((string) ($dept['vozon_agent_id'] ?? '')) === '') {
            return false;
        }

        $callingStart = trim((string) ($dept['calling_start'] ?? '09:00'));
        if (!preg_match('/^\d{2}:\d{2}$/', $callingStart)) {
            $callingStart = '09:00';
        }
        $runAfterUtc = Clock::istDateTimeToUtc($targetDate . ' ' . $callingStart . ':00');

        // Avoid immediately double-calling a candidate on the same day within 2 hours of their screening call.
        if ($targetDate === $todayIst) {
            $recentCut = Clock::utcAfterSeconds(-7200);
            $recentStmt = $this->pdo->prepare(
                "SELECT MAX(`started_at`) FROM `calls`
                 WHERE `lead_id` = ? AND `deleted_at` IS NULL
                   AND LOWER(`status`) IN ('completed','ended','user-ended','agent-ended','success')
                   AND `started_at` >= ?"
            );
            $recentStmt->execute([$leadId, $recentCut]);
            $lastCallUtc = (string) ($recentStmt->fetchColumn() ?: '');
            if ($lastCallUtc !== '') {
                $ts = strtotime($lastCallUtc . ' UTC');
                if ($ts !== false) {
                    $twoHoursAfter = gmdate('Y-m-d H:i:s', $ts + 7200);
                    if ($twoHoursAfter > $runAfterUtc) {
                        $runAfterUtc = $twoHoursAfter;
                    }
                }
            }
        }

        $maxAttempts = 1 + max(0, (int) ($dept['auto_retry_attempts'] ?? 1));
        return $this->jobs->enqueue($leadId, $hrIvId, null, $key, 'interview_day_confirmation', $maxAttempts, $runAfterUtc);
    }

    public function reconcileScheduledInterviews(int $limit = 100): int
    {
        $dept = $this->departments->findByName('HR Interview');
        if ($dept === null || (int) ($dept['enabled'] ?? 0) !== 1 || (int) ($dept['auto_call_enabled'] ?? 0) !== 1 || trim((string) ($dept['vozon_agent_id'] ?? '')) === '') {
            return 0;
        }
        $todayIst = Clock::istTodayDate();
        $stmt = $this->pdo->prepare(
            "SELECT i.lead_id
             FROM `interviews` i
             INNER JOIN `leads` l ON l.id = i.lead_id AND l.deleted_at IS NULL
             WHERE l.department_id = ? AND l.do_not_call = 0
               AND i.stage IN ('Scheduled', 'Next Followup')
               AND (
                   (i.scheduled_date IS NOT NULL AND i.scheduled_date >= ?)
                   OR (i.stage = 'Next Followup' AND l.follow_up_date IS NOT NULL AND l.follow_up_date >= ?)
               )
             ORDER BY COALESCE(NULLIF(i.scheduled_date, ''), l.follow_up_date) ASC, i.id ASC
             LIMIT ?"
        );
        $stmt->bindValue(1, (int) $dept['id'], PDO::PARAM_INT);
        $stmt->bindValue(2, $todayIst);
        $stmt->bindValue(3, $todayIst);
        $stmt->bindValue(4, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $queued = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $lid) {
            if ($this->synchronizeInterviewConfirmation((int) $lid)) {
                $queued++;
            }
        }
        return $queued;
    }

    private function cancelQueuedInterviewConfirmations(int $leadId, string $keepKey, string $now): void
    {
        if ($keepKey !== '') {
            $stmt = $this->pdo->prepare(
                "UPDATE `outbound_call_jobs`
                 SET `status` = 'cancelled', `last_error` = 'Superseded by updated interview schedule or status.', `updated_at` = ?
                 WHERE `lead_id` = ? AND `campaign_id` IS NULL AND `trigger_type` = 'interview_day_confirmation'
                   AND `status` = 'queued' AND `idempotency_key` <> ?"
            );
            $stmt->execute([$now, $leadId, $keepKey]);
            return;
        }
        $stmt = $this->pdo->prepare(
            "UPDATE `outbound_call_jobs`
             SET `status` = 'cancelled', `last_error` = 'Interview confirmation call no longer needed.', `updated_at` = ?
             WHERE `lead_id` = ? AND `campaign_id` IS NULL AND `trigger_type` = 'interview_day_confirmation'
               AND `status` = 'queued'"
        );
        $stmt->execute([$now, $leadId]);
    }

    public function stageChanged(int $leadId, string $stage): void
    {
        $lead = $this->leads->findById($leadId);
        if ($lead === null || !in_array($lead['department_name'], ['Parcel', 'Sales', 'Feedback'], true)) {
            return;
        }
        if ($lead['department_name'] !== 'Feedback') {
            $fields = json_decode((string) ($lead['custom_fields_json'] ?? '{}'), true) ?: [];
            if (in_array($stage, ['On the Way', 'Hold', 'Delivered', 'Order Cancelled', 'RTO', 'Sales Customer', 'Failed Payment', 'Interested', 'Not Interested', 'Final Customer Order', 'Final Customer Next Day', 'Wrong Number', 'Order Done'], true)) {
                $fields['workflow_revision'] = (int) ($fields['workflow_revision'] ?? 1) + ((string) ($fields['workflow_stage'] ?? '') !== $stage ? 1 : 0);
                $fields['workflow_stage'] = $stage;
                if (in_array($stage, ['On the Way', 'Hold', 'Sales Customer', 'Failed Payment'], true)) {
                    $fields['lead_type'] = $stage;
                }
                if ($stage === 'Delivered') {
                    $fields['delivery_status'] = 'delivered';
                    $fields['delivered_at'] = gmdate('Y-m-d\TH:i:s\Z');
                } elseif (in_array($stage, ['Order Cancelled', 'RTO', 'On the Way', 'Hold'], true)) {
                    $fields['delivery_status'] = $stage;
                    $fields['order_status'] = $stage;
                    $fields['parcel_status'] = $stage;
                }
                $this->pdo->prepare('UPDATE leads SET custom_fields_json=? WHERE id=?')->execute([json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $leadId]);
            }
        }
        $this->synchronize($leadId);
    }
}
