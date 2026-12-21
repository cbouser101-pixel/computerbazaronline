<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\OrderWorkflow;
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
        return $queued;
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
