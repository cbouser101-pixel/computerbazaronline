<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Department\OrderWorkflow;
use LeadOps\Domain\Interview\ScheduleEvidence;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Security\Sanitizer;

final class LeadIngestionService
{
    private Database $db;
    private LeadRepository $leads;
    private DepartmentRepository $departments;
    private JobRepository $jobs;
    private AuditRepository $audit;
    private ?WhatsAppWorkflowService $whatsapp;

    public function __construct(
        Database $db,
        LeadRepository $leads,
        DepartmentRepository $departments,
        JobRepository $jobs,
        AuditRepository $audit,
        ?WhatsAppWorkflowService $whatsapp = null
    ) {
        $this->db = $db;
        $this->leads = $leads;
        $this->departments = $departments;
        $this->jobs = $jobs;
        $this->audit = $audit;
        $this->whatsapp = $whatsapp;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, lead_id?: int, deduplicated?: bool, auto_call_queued?: bool, department?: string, source?: string}
     */
    public function ingest(array $input, bool $enqueueAutoCall = true, ?int $actorUserId = null, string $actorName = 'api', string $ip = '', ?int $apiKeyId = null, string $origin = 'api', ?int $connectorId = null): array
    {
        $rawInputName = Sanitizer::cleanString((string) ($input['name'] ?? ''), 120);
        $hasExplicitName = $rawInputName !== '';
        $name = $rawInputName;
        $phoneRaw = Sanitizer::cleanString((string) ($input['phone'] ?? ''), 40);
        $email = Sanitizer::cleanString((string) ($input['email'] ?? ''), 150);
        $city = Sanitizer::cleanString((string) ($input['city'] ?? ''), 80);

        if ($phoneRaw === '') {
            return ['ok' => false, 'error' => 'Phone number is required.'];
        }
        if ($name === '') {
            $orderHint = trim((string) ($input['custom_fields']['order_id'] ?? ($input['order_id'] ?? '')));
            $name = $orderHint !== '' ? ('Customer #' . $orderHint) : ('Customer ' . substr(preg_replace('/\D+/', '', $phoneRaw) ?: 'Lead', -4));
        }
        $phoneE164 = PhoneNormalizer::toE164($phoneRaw);
        if ($phoneE164 === null) {
            return ['ok' => false, 'error' => 'Phone number must be a valid local (10-digit) or international E.164 number.'];
        }
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = '';
        }

        $deptName = Sanitizer::cleanString((string) ($input['department'] ?? 'HR Calling'), 100);
        $deptAliases = [
            'failed payment' => 'Field Payment',
            'feedback & complaints' => 'Feedback',
            'feedback and complaints' => 'Feedback',
            'complaints' => 'Feedback',
            'parcel on the way' => 'Parcel',
            'parcel hold' => 'Parcel',
            'b2b' => 'B2B Order',
            'b2b order' => 'B2B Order',
            'b2b orders' => 'B2B Order',
            'final customer' => 'Final Customer Sales',
            'final customer sales' => 'Final Customer Sales',
            'rto' => 'RTO',
            'rto order' => 'RTO',
        ];
        $deptName = $deptAliases[strtolower($deptName)] ?? $deptName;
        $dept = $this->departments->findByName($deptName);
        if ($dept === null && in_array($deptName, ['B2B Order', 'Final Customer Sales', 'RTO'], true)) {
            $this->departments->seedDefaults();
            $dept = $this->departments->findByName($deptName);
        }
        if ($dept === null) {
            return ['ok' => false, 'error' => 'Target department is unavailable or disabled.'];
        }
        $deptId = (int) $dept['id'];
        $resolvedDeptName = (string) $dept['name'];

        $source = SourceCatalog::normalize((string) ($input['source'] ?? SourceCatalog::SOURCE_OTHER));
        $initialStage = StageCatalog::initialStageFor($resolvedDeptName);
        $requestedStage = Sanitizer::cleanString((string) ($input['department_stage'] ?? ''), 80);
        if ($requestedStage !== '') {
            foreach (StageCatalog::stagesFor($resolvedDeptName) as $allowedStage) {
                if (strcasecmp($requestedStage, $allowedStage) === 0) {
                    $initialStage = $allowedStage;
                    break;
                }
            }
        }
        $rawPaymentStatus = strtolower(trim((string) ($input['custom_fields']['payment_status'] ?? ($input['payment_status'] ?? ''))));
        $isPaymentDoneUpdate = strcasecmp($initialStage, 'Order Done') === 0
            || in_array($rawPaymentStatus, ['paid', 'payment_done', 'payment done', 'order_done', 'order done', 'captured', 'success', 'payment_success', 'completed'], true);
        if ($isPaymentDoneUpdate && in_array($resolvedDeptName, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order'], true)) {
            $initialStage = 'Order Done';
            $requestedStage = 'Order Done';
            $enqueueAutoCall = false;
        }

        if (strcasecmp($resolvedDeptName, 'Sales') === 0) {
            $salesStart = trim((string) ($dept['calling_start'] ?? '19:00')) ?: '19:00';
            $salesEnd = trim((string) ($dept['calling_end'] ?? '09:00')) ?: '09:00';
            $nowIstHm = Clock::istTimeHm();
            $hasExistingSalesPhone = $isPaymentDoneUpdate && $this->leads->findByPhoneInDepartments($phoneE164, [$deptId]) !== null;
            if (!$hasExistingSalesPhone && !Clock::isWithinWindowHm($nowIstHm, $salesStart, $salesEnd)) {
                return [
                    'ok' => false,
                    'outside_window' => true,
                    'error' => sprintf(
                        'Sales accepts leads only between %s and %s IST (current IST time: %s). Daytime data is not accepted into the Sales dashboard.',
                        Clock::formatHm12h($salesStart),
                        Clock::formatHm12h($salesEnd),
                        Clock::formatHm12h($nowIstHm)
                    ),
                ];
            }
        }
        $notes = Sanitizer::cleanString((string) ($input['ai_notes'] ?? 'Ingested into LeadOps'), 500);
        $consent = self::inputFlag($input['followup_consent'] ?? false) ? 1 : 0;
        $doNotCall = self::inputFlag($input['do_not_call'] ?? false);
        $externalIdRaw = $input['external_id'] ?? ($input['crm_lead_id'] ?? '');
        if (!is_scalar($externalIdRaw) && $externalIdRaw !== null) {
            return ['ok' => false, 'error' => 'external_id must be a string or number.'];
        }
        $externalId = Sanitizer::cleanString((string) $externalIdRaw, 150);
        if (!in_array($origin, ['crm', 'api', 'manual', 'csv'], true)) {
            $origin = 'api';
        }
        $originKey = $externalId !== ''
            ? $origin . ':' . ($connectorId !== null ? 'connector:' . $connectorId : 'key:' . (int) $apiKeyId) . ':' . $externalId
            : ($origin === 'crm'
                ? 'crm:' . ($connectorId !== null ? 'connector:' . $connectorId : 'key:' . (int) $apiKeyId)
                    . ':contact:' . hash('sha256', $phoneE164 . '|' . mb_strtolower($name))
                : '');
        $rawCustomFields = $input['custom_fields'] ?? [];
        if (!is_array($rawCustomFields)) {
            $rawCustomFields = [];
        }
        $customFields = [];
        foreach ($rawCustomFields as $key => $value) {
            if (count($customFields) >= 50 || !is_string($key)) {
                continue;
            }
            $cleanKey = preg_replace('/[^A-Za-z0-9_]/', '_', trim($key));
            if (!is_string($cleanKey) || $cleanKey === '' || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $cleanKey)) {
                continue;
            }
            if (is_array($value)) {
                $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $customFields[$cleanKey] = $encoded !== false ? mb_substr($encoded, 0, 500) : '';
            } elseif (is_scalar($value) || $value === null) {
                $customFields[$cleanKey] = $value;
            }
        }
        $isOrder = in_array($resolvedDeptName, OrderWorkflow::DEPARTMENTS, true);
        $customFields = CrmPullService::canonicalOrderFields($customFields);
        // Workflow state is owned by the server, never by an incoming custom field.
        foreach (['workflow_stage', 'workflow_revision', 'automation_enabled', 'feedback_automation_override', 'feedback_source_lead_id', 'crm_synced_at'] as $internalField) {
            unset($customFields[$internalField]);
        }
        if ($isOrder && $originKey !== '') {
            $originKey = 'dept:' . $deptId . ':' . $originKey;
        }
        if ($isOrder && $apiKeyId !== null && $externalId !== '' && !empty($customFields['order_id'])) {
            $referencedLead = $this->leads->findByExternalReference($apiKeyId, $externalId, $deptId);
            $referencedFields = $referencedLead !== null ? (json_decode((string) ($referencedLead['custom_fields_json'] ?? '{}'), true) ?: []) : [];
            if (!empty($referencedFields['order_id']) && (string) $referencedFields['order_id'] !== (string) $customFields['order_id']) {
                return ['ok' => false, 'error' => 'external_id already identifies another order. Send a distinct stable external_id for each order.'];
            }
        }
        $customFieldsJson = json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($customFieldsJson === false || strlen($customFieldsJson) > 8192) {
            $trimmedFields = [];
            foreach ($customFields as $cfK => $cfV) {
                $trimmedFields[$cfK] = is_string($cfV) ? mb_substr($cfV, 0, 120) : $cfV;
                $candidateJson = json_encode($trimmedFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($candidateJson !== false && strlen($candidateJson) > 7800) {
                    array_pop($trimmedFields);
                    break;
                }
            }
            $customFields = $trimmedFields;
            $customFieldsJson = json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        }

        $result = $this->db->transaction(function () use (
            $dept,
            $deptId,
            $resolvedDeptName,
            $source,
            $name,
            $phoneRaw,
            $phoneE164,
            $email,
            $city,
            $initialStage,
            $notes,
            $consent,
            $doNotCall,
            $externalId,
            $origin,
            $originKey,
            $connectorId,
            $customFieldsJson,
            $customFields,
            $apiKeyId,
            $enqueueAutoCall,
            $requestedStage,
            $isOrder,
            $hasExplicitName,
            $isPaymentDoneUpdate
        ): array {
            $existing = $originKey !== '' ? $this->leads->findByOriginKey($originKey) : null;
            if ($existing === null && $isOrder && str_starts_with($originKey, 'dept:' . $deptId . ':')) {
                $legacy = $this->leads->findByOriginKey(substr($originKey, strlen('dept:' . $deptId . ':')));
                if ($legacy !== null && (int) $legacy['department_id'] === $deptId) {
                    $existing = $legacy;
                }
            }
            if ($existing === null && $apiKeyId !== null && $externalId !== '') {
                $existing = $this->leads->findByExternalReference($apiKeyId, $externalId, $isOrder ? $deptId : null);
            }
            if ($existing === null && $isOrder && !empty($customFields['order_id'])) {
                $existing = $this->leads->findByOrderReference($deptId, $phoneE164, (string) $customFields['order_id']);
            }
            if ($existing === null) {
                $phoneMatch = $this->leads->findByPhoneInDepartments($phoneE164, [$deptId]);
                $orderWithoutId = $isOrder && empty($customFields['order_id']) && !in_array($resolvedDeptName, ['Parcel', 'Feedback'], true);
                $parcelWithoutIds = $resolvedDeptName === 'Parcel' && empty($customFields['order_id']) && $externalId === '';
                if ($phoneMatch !== null && (
                    $isPaymentDoneUpdate
                    || $orderWithoutId
                    || $parcelWithoutIds
                    || (!$isOrder && (
                        $origin !== 'crm'
                        || !$hasExplicitName
                        || strcasecmp(trim((string) $phoneMatch['name']), $name) === 0
                        || in_array((string) $phoneMatch['name'], ['', 'Name unavailable'], true)
                    ))
                )) {
                    $existing = $phoneMatch;
                }
            }
            if ($existing !== null) {
                $existingId = (int) $existing['id'];
                $pdo = $this->db->pdo();
                $oldFields = json_decode((string) ($existing['custom_fields_json'] ?? '{}'), true) ?: [];
                $preservedNonEmptyKeys = ['current_location', 'previous_location', 'tracking_number', 'order_id', 'courier_name', 'expected_delivery_date', 'pickup_location', 'forward_location', 'arriving_date'];
                foreach ($preservedNonEmptyKeys as $pk) {
                    if (array_key_exists($pk, $customFields) && trim((string) ($customFields[$pk] ?? '')) === '' && trim((string) ($oldFields[$pk] ?? '')) !== '') {
                        unset($customFields[$pk]);
                    }
                }
                $oldLoc = trim((string) ($oldFields['current_location'] ?? ''));
                $incomingLoc = trim((string) ($customFields['current_location'] ?? ''));
                $explicitLocChanged = isset($customFields['location_changed']) && self::inputFlag($customFields['location_changed']);
                $nextOrderStage = $requestedStage !== '' ? $initialStage : (string) ($oldFields['workflow_stage'] ?? $existing['department_stage']);
                $locationChangedNow = $resolvedDeptName === 'Parcel' && $nextOrderStage !== 'Hold' && (
                    ($oldLoc !== '' && $incomingLoc !== '' && strcasecmp($oldLoc, $incomingLoc) !== 0)
                    || ($explicitLocChanged && $incomingLoc !== '')
                );
                $alreadyCalledOrAnswered = trim((string) ($existing['vozon_call_id'] ?? '')) !== ''
                    || in_array((string) ($existing['department_stage'] ?? ''), ['Interested', 'Not Interested', 'Final Customer Order', 'Final Customer Next Day', 'Today Final Order', 'Today Final', 'Order Done', 'Wrong Number'], true);
                $stageChangedMeaningfully = $requestedStage !== '' && strcasecmp($initialStage, (string) ($existing['department_stage'] ?? '')) !== 0;
                if ($alreadyCalledOrAnswered && empty($customFields['order_id']) && !$stageChangedMeaningfully && !$locationChangedNow) {
                    $enqueueAutoCall = false;
                }
                $customFields = array_merge($oldFields, $customFields);
                if ($locationChangedNow) {
                    if ($oldLoc !== '' && strcasecmp($oldLoc, $incomingLoc) !== 0) {
                        $customFields['previous_location'] = $oldLoc;
                        $customFields['pickup_location'] = $oldLoc;
                    }
                    $customFields['current_location'] = $incomingLoc;
                    $customFields['forward_location'] = $incomingLoc;
                    $customFields['location_changed'] = '1';
                    $customFields['location_changed_at'] = Clock::utcNow();
                } elseif (isset($customFields['location_changed']) && !self::inputFlag($customFields['location_changed']) && empty($oldFields['location_changed'])) {
                    unset($customFields['location_changed']);
                }
                if ($isPaymentDoneUpdate) {
                    $customFields['payment_status'] = 'paid';
                    $customFields['order_status'] = 'paid';
                    $customFields['paid_at'] = $customFields['paid_at'] ?? Clock::utcNow();
                    $customFields['automation_enabled'] = false;
                }
                if ($isOrder) {
                    $this->prepareOrderFields($customFields, $nextOrderStage, $oldFields);
                    if ($enqueueAutoCall && ($oldFields['automation_enabled'] ?? true) === false) {
                        $customFields['workflow_revision']++;
                    }
                    $customFields['automation_enabled'] = $enqueueAutoCall;
                    if ($resolvedDeptName === 'Feedback') {
                        $customFields['feedback_automation_override'] = $enqueueAutoCall;
                    }
                } elseif ($origin === 'crm' || $isPaymentDoneUpdate) {
                    $customFields['crm_synced_at'] = Clock::utcNow();
                }
                $customFieldsJson = json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($origin === 'crm' || ($apiKeyId !== null && $externalId !== '') || $isOrder || $isPaymentDoneUpdate) {
                    $email = $email !== '' ? $email : (string) $existing['email'];
                    $city = $city !== '' ? $city : (string) $existing['city'];
                    $preservedName = $hasExplicitName || in_array(trim((string) $existing['name']), ['', 'Name unavailable'], true)
                        ? $name
                        : (string) $existing['name'];
                    if ($locationChangedNow && $oldLoc !== '') {
                        $upd = $pdo->prepare(
                            'UPDATE `leads` SET `name` = ?, `phone_raw` = ?, `phone_e164` = ?, `email` = ?, `city` = ?, `custom_fields_json` = ?, `ai_notes` = ?, `updated_at` = ? WHERE `id` = ?'
                        );
                        $locNote = 'Location changed: ' . $oldLoc . ' -> ' . $incomingLoc;
                        $upd->execute([$preservedName, $phoneRaw, $phoneE164, $email, $city, $customFieldsJson, $locNote, Clock::utcNow(), $existingId]);
                    } else {
                        $upd = $pdo->prepare(
                            'UPDATE `leads` SET `name` = ?, `phone_raw` = ?, `phone_e164` = ?, `email` = ?, `city` = ?, `custom_fields_json` = ?, `updated_at` = ? WHERE `id` = ?'
                        );
                        $upd->execute([$preservedName, $phoneRaw, $phoneE164, $email, $city, $customFieldsJson, Clock::utcNow(), $existingId]);
                    }
                    if ($requestedStage !== '' && (int) $existing['department_id'] === $deptId) {
                        $this->leads->updateStage($existingId, (int) $existing['department_id'], $resolvedDeptName, $initialStage);
                    }
                } else {
                    // Preserve existing attribution and populated CRM values on phone-based deduplication.
                    $upd = $pdo->prepare(
                        "UPDATE `leads`
                         SET `name` = CASE WHEN `name` = 'Name unavailable' OR `name` = '' THEN ? ELSE `name` END,
                             `email` = CASE WHEN `email` = '' THEN ? ELSE `email` END,
                             `city` = CASE WHEN `city` = '' THEN ? ELSE `city` END,
                             `updated_at` = ? WHERE `id` = ?"
                    );
                    $upd->execute([$name, $email, $city, Clock::utcNow(), $existingId]);
                }
                if ($isPaymentDoneUpdate) {
                    $pdo->prepare(
                        "UPDATE `outbound_call_jobs`
                         SET `status` = 'cancelled', `last_error` = 'Payment completed (Order Done); calling stopped', `locked_until` = NULL, `updated_at` = ?
                         WHERE `lead_id` = ? AND `status` IN ('queued', 'sending', 'uncertain')"
                    )->execute([Clock::utcNow(), $existingId]);
                }
                if ($doNotCall) {
                    $this->leads->markDoNotCall($existingId);
                }
                $effectiveDoNotCall = $doNotCall || (int) ($existing['do_not_call'] ?? 0) === 1;
                if ($resolvedDeptName === 'HR Interview') {
                    $this->applyInterviewFields($existingId, $customFields);
                }
                if ($origin === 'crm' && $apiKeyId !== null && $externalId !== '' && empty($existing['api_key_id'])) {
                    $pdo->prepare('UPDATE `leads` SET `api_key_id` = ?, `external_id` = ? WHERE `id` = ?')
                        ->execute([$apiKeyId, $externalId, $existingId]);
                }
                $this->leads->recordOrigin($existingId, $origin, $originKey !== '' ? $originKey : $origin . ':lead:' . $existingId, $connectorId, $externalId !== '' ? $externalId : null);
                $queued = false;
                if ($isPaymentDoneUpdate) {
                    $queued = false;
                } elseif ($isOrder) {
                    $queued = (new OrderAutomationService($pdo, $this->leads, $this->departments, $this->jobs))->synchronize($existingId, $enqueueAutoCall);
                } elseif ($origin === 'crm' && $enqueueAutoCall && !$effectiveDoNotCall && (int) $dept['auto_call_enabled'] === 1
                    && $this->jobs->latestStatusForLead($existingId) === null
                    && (string) ($existing['vozon_call_id'] ?? '') === '') {
                    $maxAttempts = 1 + max(0, (int) ($dept['auto_retry_attempts'] ?? 1));
                    $queued = $this->jobs->enqueue($existingId, $deptId, null, 'auto:lead:' . $existingId, 'auto_new_lead', $maxAttempts);
                }
                return ['lead_id' => $existingId, 'deduplicated' => true, 'queued' => $queued, 'do_not_call' => $effectiveDoNotCall];
            }

            if ($isOrder) {
                $this->prepareOrderFields($customFields, $initialStage, []);
                if ($resolvedDeptName === 'Parcel' && $initialStage !== 'Hold') {
                    $newPrev = trim((string) ($customFields['previous_location'] ?? ''));
                    $newCurr = trim((string) ($customFields['current_location'] ?? ''));
                    $newFlag = isset($customFields['location_changed']) && self::inputFlag($customFields['location_changed']);
                    if (($newFlag && $newCurr !== '') || ($newPrev !== '' && $newCurr !== '' && strcasecmp($newPrev, $newCurr) !== 0)) {
                        $customFields['location_changed'] = '1';
                        $customFields['location_changed_at'] = Clock::utcNow();
                    } else {
                        unset($customFields['location_changed']);
                    }
                }
                $customFields['automation_enabled'] = $enqueueAutoCall;
                if ($resolvedDeptName === 'Feedback') {
                    $customFields['feedback_automation_override'] = $enqueueAutoCall;
                }
                $customFieldsJson = json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            } elseif ($origin === 'crm') {
                $customFields['crm_synced_at'] = Clock::utcNow();
                $customFieldsJson = json_encode($customFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $leadId = $this->leads->create([
                'department_id' => $deptId,
                'source' => $source,
                'name' => $name,
                'phone_raw' => $phoneRaw,
                'phone_e164' => $phoneE164,
                'email' => $email,
                'city' => $city,
                'call_status' => 'Pending Call',
                'department_stage' => $initialStage,
                'ai_notes' => $notes,
                'followup_consent' => $consent,
                'do_not_call' => $doNotCall ? 1 : 0,
                'api_key_id' => $apiKeyId,
                'external_id' => $externalId !== '' ? $externalId : null,
                'custom_fields_json' => $customFieldsJson,
            ]);
            $this->leads->recordOrigin($leadId, $origin, $originKey !== '' ? $originKey : $origin . ':lead:' . $leadId, $connectorId, $externalId !== '' ? $externalId : null);

            if ($resolvedDeptName === 'HR Interview') {
                $this->applyInterviewFields($leadId, $customFields);
            }

            $queued = false;
            if ($isOrder) {
                $queued = (new OrderAutomationService($this->db->pdo(), $this->leads, $this->departments, $this->jobs))->synchronize($leadId, $enqueueAutoCall);
            } elseif ($enqueueAutoCall && !$doNotCall && (int) $dept['auto_call_enabled'] === 1) {
                $maxAttempts = 1 + max(0, (int) ($dept['auto_retry_attempts'] ?? 1));
                $queued = $this->jobs->enqueue(
                    $leadId,
                    $deptId,
                    null,
                    'auto:lead:' . $leadId,
                    'auto_new_lead',
                    $maxAttempts
                );
            }
            return ['lead_id' => $leadId, 'deduplicated' => false, 'queued' => $queued, 'do_not_call' => $doNotCall];
        });

        $this->audit->log(
            $actorUserId,
            $actorName,
            $result['deduplicated'] ? 'lead_deduplicated' : 'lead_created',
            'lead',
            (string) $result['lead_id'],
            ['department' => $resolvedDeptName, 'source' => $source, 'auto_call_queued' => $result['queued'], 'external_id' => $externalId],
            $ip
        );

        $persistedLead = $this->leads->findById((int) $result['lead_id']);
        $persistedCustom = json_decode((string) ($persistedLead['custom_fields_json'] ?? '{}'), true);
        if (!is_array($persistedCustom)) {
            $persistedCustom = [];
        }
        $waStats = ['triggered' => 0, 'sent' => 0, 'failed' => 0];
        if ($this->whatsapp !== null && $persistedLead !== null && !$result['do_not_call']) {
            try {
                $waStats = $this->whatsapp->triggerForLead($persistedLead, $persistedCustom);
            } catch (\Throwable $e) {
                // Never block lead ingestion if a WhatsApp workflow webhook fails.
            }
        }
        $autoPlan = OrderWorkflow::callPlan($resolvedDeptName, $persistedCustom, (string) ($persistedLead['department_stage'] ?? ''));
        return [
            'ok' => true,
            'lead_id' => $result['lead_id'],
            'deduplicated' => $result['deduplicated'],
            'auto_call_queued' => $result['queued'],
            'department' => $resolvedDeptName,
            'source' => $source,
            'external_id' => $externalId,
            'do_not_call' => $result['do_not_call'],
            'auto_call_reason' => $autoPlan['reason'],
            'auto_call_due_at' => $autoPlan['run_after'],
            'whatsapp_triggered' => $waStats['triggered'],
            'whatsapp_sent' => $waStats['sent'],
        ];
    }

    /** @param array<string, mixed> $customFields */
    private function applyInterviewFields(int $leadId, array $customFields): void
    {
        $repo = new InterviewRepository($this->db->pdo());
        $repo->ensureForLead($leadId);
        $slot = ScheduleEvidence::validate(
            (string) ($customFields['interview_date'] ?? ''),
            (string) ($customFields['interview_time'] ?? '')
        );
        if ($slot !== null) {
            $repo->scheduleFromEvidence($leadId, $slot['date'], $slot['time'], 'Interview slot supplied by HR Interview CRM API.');
            (new OrderAutomationService($this->db->pdo(), $this->leads, $this->departments, $this->jobs))->synchronizeInterviewConfirmation($leadId);
        }
    }

    private function prepareOrderFields(array &$fields, string $stage, array $old): void
    {
        $oldLoc = trim((string) ($old['current_location'] ?? ''));
        $newLoc = trim((string) ($fields['current_location'] ?? ''));
        $locationMoved = $oldLoc !== '' && $newLoc !== '' && strcasecmp($oldLoc, $newLoc) !== 0;
        $changed = (string) ($old['workflow_stage'] ?? '') !== $stage
            || (string) ($old['order_status'] ?? '') !== (string) ($fields['order_status'] ?? '')
            || ($locationMoved && $stage !== 'Hold')
            || ((string) ($old['location_changed_at'] ?? '') !== (string) ($fields['location_changed_at'] ?? '') && !empty($fields['location_changed']));
        $fields['workflow_stage'] = $stage;
        $fields['workflow_revision'] = max(1, (int) ($old['workflow_revision'] ?? 0) + ($changed ? 1 : 0));
        $fields['crm_synced_at'] = Clock::utcNow();
        if (in_array($stage, ['On the Way', 'Hold', 'Sales Customer', 'Failed Payment'], true)) {
            $fields['lead_type'] = $stage;
        }
        if (in_array($stage, ['On the Way', 'Hold', 'Delivered', 'RTO', 'Order Cancelled'], true)) {
            $fields['delivery_status'] = $stage;
            $fields['parcel_status'] = $stage;
            if ($stage !== 'Delivered') {
                $fields['order_status'] = $stage;
            }
        }
        if (OrderWorkflow::completed($fields, $stage) && !array_key_exists('order_completed_at', $fields) && !array_key_exists('delivered_at', $fields) && !array_key_exists('completed_at', $fields)) {
            // When CRM confirms completion without its timestamp, start the delay at first receipt.
            $fields['order_completed_at'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
        }
    }

    /**
     * Match an existing Failed Payment / Sales / Field Payment lead by phone and mark it Order Done without calling.
     *
     * @param array<string, mixed> $extra
     * @return array{ok: bool, matched?: bool, error?: string, lead_id?: int, department?: string, department_stage?: string, cancelled_jobs?: int, phone?: string}
     */
    public function markPaymentDoneByPhone(
        string $rawPhone,
        string $paymentStatus = 'paid',
        ?int $scopedDepartmentId = null,
        array $extra = [],
        string $actorName = 'api',
        string $ip = ''
    ): array {
        $phoneE164 = PhoneNormalizer::toE164($rawPhone);
        if ($phoneE164 === null) {
            return ['ok' => false, 'matched' => false, 'error' => 'Valid Indian (+91) or E.164 phone number is required.'];
        }

        $targetDeptIds = [];
        if ($scopedDepartmentId !== null && $scopedDepartmentId > 0) {
            $targetDeptIds = [$scopedDepartmentId];
        } else {
            foreach (['Field Payment', 'Sales', 'Final Customer Sales', 'B2B Order'] as $dName) {
                $dRow = $this->departments->findByName($dName);
                if ($dRow !== null) {
                    $targetDeptIds[] = (int) $dRow['id'];
                }
            }
        }
        if ($targetDeptIds === []) {
            return ['ok' => false, 'matched' => false, 'error' => 'No payment department configured.'];
        }

        $pdo = $this->db->pdo();
        $last10 = PhoneNormalizer::last10Digits($phoneE164);
        $likeSuffix = $last10 !== '' ? ('%' . $last10) : $phoneE164;
        $placeholders = implode(',', array_fill(0, count($targetDeptIds), '?'));
        $stmt = $pdo->prepare(
            "SELECT l.*, d.name AS department_name
             FROM `leads` l
             INNER JOIN `departments` d ON d.id = l.department_id
             WHERE l.deleted_at IS NULL
               AND l.department_id IN ({$placeholders})
               AND (l.phone_e164 = ? OR l.phone_e164 LIKE ?)
             ORDER BY CASE WHEN l.department_stage = 'Failed Payment' THEN 0 WHEN d.name = 'Field Payment' THEN 1 ELSE 2 END,
                      CASE WHEN l.phone_e164 = ? THEN 0 ELSE 1 END,
                      l.id DESC
             LIMIT 1"
        );
        $stmt->execute(array_merge($targetDeptIds, [$phoneE164, $likeSuffix, $phoneE164]));
        $lead = $stmt->fetch();
        if (!$lead) {
            return ['ok' => false, 'matched' => false, 'phone' => $phoneE164, 'error' => 'No matching failed payment lead found for ' . $phoneE164 . '.'];
        }

        $leadId = (int) $lead['id'];
        $deptId = (int) $lead['department_id'];
        $deptName = (string) ($lead['department_name'] ?? 'Field Payment');
        $oldFields = json_decode((string) ($lead['custom_fields_json'] ?? '{}'), true) ?: [];
        $now = Clock::utcNow();

        $oldFields['payment_status'] = 'paid';
        $oldFields['order_status'] = 'paid';
        $oldFields['workflow_stage'] = 'Order Done';
        $oldFields['automation_enabled'] = false;
        $oldFields['paid_at'] = trim((string) ($extra['paid_at'] ?? '')) ?: $now;
        $oldFields['crm_synced_at'] = $now;
        foreach (['transaction_id', 'order_id', 'amount', 'payment_amount', 'payment_link'] as $optKey) {
            if (!empty($extra[$optKey]) && is_scalar($extra[$optKey])) {
                $oldFields[$optKey] = Sanitizer::cleanString((string) $extra[$optKey], 200);
            }
        }
        $fieldsJson = json_encode($oldFields, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';

        $noteParts = ['Payment confirmed (' . $paymentStatus . ') -> Order Done; outbound calling stopped.'];
        if (!empty($oldFields['transaction_id'])) {
            $noteParts[] = 'TXN: ' . $oldFields['transaction_id'];
        }
        $existingNotes = trim((string) ($lead['ai_notes'] ?? ''));
        $newNotes = trim($existingNotes !== '' ? ($existingNotes . "\n" . implode(' ', $noteParts)) : implode(' ', $noteParts));

        $cancelledCount = $this->db->transaction(function () use ($pdo, $leadId, $deptId, $deptName, $fieldsJson, $newNotes, $now): int {
            $this->leads->updateStage($leadId, $deptId, $deptName, 'Order Done');
            $pdo->prepare(
                'UPDATE `leads` SET `custom_fields_json` = ?, `ai_notes` = ?, `updated_at` = ? WHERE `id` = ?'
            )->execute([$fieldsJson, mb_substr($newNotes, 0, 2000), $now, $leadId]);

            $cancelJobs = $pdo->prepare(
                "UPDATE `outbound_call_jobs`
                 SET `status` = 'cancelled',
                     `last_error` = 'Payment received (Order Done); calling stopped',
                     `locked_until` = NULL,
                     `updated_at` = ?
                 WHERE `lead_id` = ? AND `status` IN ('queued', 'sending', 'uncertain')"
            );
            $cancelJobs->execute([$now, $leadId]);

            $pdo->prepare(
                "UPDATE `campaign_contacts`
                 SET `status` = 'completed', `last_error` = 'Payment done; stopped calling', `updated_at` = ?
                 WHERE `lead_id` = ? AND `status` IN ('pending', 'queued', 'retry_wait')"
            )->execute([$now, $leadId]);

            return $cancelJobs->rowCount();
        });

        $this->audit->log(
            null,
            $actorName,
            'payment_marked_order_done',
            'lead',
            (string) $leadId,
            ['phone' => $phoneE164, 'department' => $deptName, 'payment_status' => $paymentStatus, 'cancelled_jobs' => $cancelledCount],
            $ip
        );

        return [
            'ok' => true,
            'matched' => true,
            'lead_id' => $leadId,
            'phone' => $phoneE164,
            'department' => $deptName,
            'department_stage' => 'Order Done',
            'cancelled_jobs' => $cancelledCount,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function inputFlag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        return is_scalar($value) && in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
