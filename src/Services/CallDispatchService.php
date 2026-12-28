<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Core\Logger;
use LeadOps\Domain\Call\VozonAgentStatus;
use LeadOps\Domain\Department\OrderWorkflow;
use LeadOps\Domain\Department\OrderAgentRouting;
use LeadOps\Domain\Department\SharedAgentGroups;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;

final class CallDispatchService
{
    private Database $db;
    private JobRepository $jobs;
    private LeadRepository $leads;
    private CallRepository $calls;
    private CampaignRepository $campaigns;
    private VozonClientInterface $vozon;
    private AuditRepository $audit;
    private Logger $logger;
    private string $defaultAgentId;
    private int $leaseSeconds;
    private int $maxAgentConcurrency;
    private int $maxWorkspaceConcurrency;
    private int $minDispatchIntervalMs;
    /** @var callable|null */
    private $sleepFn;
    private string $paceLockPath;
    /** @var resource|null */
    private $paceLockHandle = null;

    public function __construct(
        Database $db,
        JobRepository $jobs,
        LeadRepository $leads,
        CallRepository $calls,
        CampaignRepository $campaigns,
        VozonClientInterface $vozon,
        AuditRepository $audit,
        Logger $logger,
        string $defaultAgentId = '',
        int $leaseSeconds = 120,
        int $maxAgentConcurrency = 1,
        int $maxWorkspaceConcurrency = 3,
        int $minDispatchIntervalMs = 2500,
        ?callable $sleepFn = null,
        ?string $paceLockPath = null
    ) {
        $this->db = $db;
        $this->jobs = $jobs;
        $this->leads = $leads;
        $this->calls = $calls;
        $this->campaigns = $campaigns;
        $this->vozon = $vozon;
        $this->audit = $audit;
        $this->logger = $logger;
        $this->defaultAgentId = $defaultAgentId;
        $this->leaseSeconds = $leaseSeconds;
        $this->maxAgentConcurrency = max(1, $maxAgentConcurrency);
        $this->maxWorkspaceConcurrency = max(1, $maxWorkspaceConcurrency);
        $this->minDispatchIntervalMs = max(0, $minDispatchIntervalMs);
        $this->sleepFn = $sleepFn;
        $this->paceLockPath = $paceLockPath ?? (rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'leadops_vozon_outbound_pace.json');
    }

    public function configurePacing(
        int $minDispatchIntervalMs,
        ?callable $sleepFn = null,
        ?string $paceLockPath = null,
        ?int $maxAgentConcurrency = null,
        ?int $maxWorkspaceConcurrency = null
    ): void {
        $this->minDispatchIntervalMs = max(0, $minDispatchIntervalMs);
        $this->sleepFn = $sleepFn;
        if ($paceLockPath !== null && $paceLockPath !== '') {
            $this->paceLockPath = $paceLockPath;
        }
        if ($maxAgentConcurrency !== null) {
            $this->maxAgentConcurrency = max(1, $maxAgentConcurrency);
        }
        if ($maxWorkspaceConcurrency !== null) {
            $this->maxWorkspaceConcurrency = max(1, $maxWorkspaceConcurrency);
        }
    }

    /**
     * @return array{sent: int, waiting: int, failed: int, reclaimed: int, last_error: string}
     */
    public function dispatchDueJobs(int $batchSize = 10, string $workerId = '', ?int $campaignId = null, int $timeBudgetSeconds = 0): array
    {
        $mutexPath = $this->paceLockPath . '.dispatch.lock';
        $mutexFh = @fopen($mutexPath, 'c+b');
        if ($mutexFh !== false && !@flock($mutexFh, LOCK_EX | LOCK_NB)) {
            @fclose($mutexFh);
            return ['sent' => 0, 'waiting' => 0, 'failed' => 0, 'reclaimed' => 0, 'last_error' => ''];
        }
        try {
            return $this->doDispatchDueJobs($batchSize, $workerId, $campaignId, $timeBudgetSeconds);
        } finally {
            if (is_resource($mutexFh)) {
                @flock($mutexFh, LOCK_UN);
                @fclose($mutexFh);
            }
        }
    }

    /**
     * @return array{sent: int, waiting: int, failed: int, reclaimed: int, last_error: string}
     */
    private function doDispatchDueJobs(int $batchSize = 10, string $workerId = '', ?int $campaignId = null, int $timeBudgetSeconds = 0): array
    {
        $dispatchStartedAt = microtime(true);
        $effectiveBudget = $timeBudgetSeconds > 0 ? $timeBudgetSeconds : max(20, $this->leaseSeconds - 20);
        $worker = $workerId !== '' ? $workerId : ('w-' . getmypid() . '-' . bin2hex(random_bytes(3)));
        $reclaimed = $this->jobs->reclaimExpiredLeases();
        $result = ['sent' => 0, 'waiting' => 0, 'failed' => 0, 'reclaimed' => $reclaimed, 'last_error' => ''];

        if (!$this->vozon->isConfigured()) {
            $result['last_error'] = 'Vozon API key is not configured.';
            return $result;
        }

        if ($this->calls->countActiveWorkspace() < $this->maxWorkspaceConcurrency) {
            $this->jobs->releaseConcurrencyWaitingJobs();
        }

        $candidates = $this->jobs->fetchDueCandidates(max($batchSize * 5, 50), $campaignId);
        if ($candidates === []) {
            return $result;
        }

        // Fetch agents ONCE per batch instead of N+1 API requests
        $agentsResp = $this->vozon->listAgents();
        if (!$agentsResp['success']) {
            $result['waiting'] = count($candidates);
            $result['last_error'] = 'Could not verify Vozon agents: ' . $agentsResp['error'];
            return $result;
        }
        $liveAgents = [];
        $agentPhones = [];
        foreach ($agentsResp['agents'] as $agent) {
            if (VozonAgentStatus::isUsable((string) ($agent['status'] ?? ''))) {
                $id = (string) $agent['id'];
                $liveAgents[$id] = (string) $agent['name'];
                $agentPhones[$id] = trim((string) ($agent['phone'] ?? ''));
            }
        }

        $nowIstHm = Clock::istTimeHm();
        $touchedCampaigns = [];
        $dispatchedByAgent = [];

        foreach ($candidates as $job) {
            if ($result['sent'] >= $batchSize || (microtime(true) - $dispatchStartedAt) >= $effectiveBudget) {
                break;
            }
            $jobId = (int) $job['id'];
            $leadId = (int) $job['lead_id'];
            $campaignId = $job['campaign_id'] !== null ? (int) $job['campaign_id'] : null;
            $orderFields = json_decode((string) ($job['custom_fields_json'] ?? '{}'), true) ?: [];
            $orderPlan = OrderWorkflow::callPlan((string) $job['department_name'], $orderFields, (string) ($job['department_stage'] ?? ''));
            if (!$orderPlan['eligible']) {
                $this->jobs->markWaiting($jobId, (string) $orderPlan['reason'], Clock::utcAfterSeconds(60));
                $result['waiting']++;
                continue;
            }
            if ($campaignId === null
                && strcasecmp((string) ($job['department_name'] ?? ''), 'HR Interview') === 0
                && (string) ($job['trigger_type'] ?? '') === 'interview_day_confirmation') {
                $ivChkStmt = $this->db->pdo()->prepare('SELECT `stage`, `scheduled_date`, `updated_at` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
                $ivChkStmt->execute([$leadId]);
                $ivChk = $ivChkStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                if (!$ivChk || !in_array((string) ($ivChk['stage'] ?? ''), ['Scheduled', 'Next Followup'], true)) {
                    $stLabel = $ivChk ? (string) $ivChk['stage'] : 'missing';
                    $this->jobs->markFailedOrRetry($jobId, 'cancelled', "Skipped interview confirmation call: stage is {$stLabel}.");
                    continue;
                }
                $schedD = trim((string) ($ivChk['scheduled_date'] ?? ''));
                if ($schedD !== '' && $schedD > Clock::istTodayDate()) {
                    $ivWinStart = trim((string) ($job['calling_start'] ?? '09:00')) ?: '09:00';
                    $this->jobs->markWaiting($jobId, "Scheduled for interview day {$schedD} {$ivWinStart} IST", Clock::istDateTimeToUtc($schedD . ' ' . $ivWinStart . ':00'));
                    $result['waiting']++;
                    continue;
                }
            }
            if ((string) $job['department_name'] === 'Feedback' && $orderPlan['run_after'] > Clock::utcNow()) {
                $this->jobs->markWaiting($jobId, (string) $orderPlan['reason'], $orderPlan['run_after']);
                $result['waiting']++;
                continue;
            }
            if (in_array((string) $job['department_name'], OrderWorkflow::DEPARTMENTS, true) && $this->calls->hasActiveForLead($leadId)) {
                $this->jobs->markWaiting($jobId, 'Waiting for the active call on this order to finish', Clock::utcAfterSeconds(60));
                $result['waiting']++;
                continue;
            }

            if ((int) $job['do_not_call'] === 1) {
                $this->jobs->markFailedOrRetry($jobId, 'cancelled', 'Lead marked Do Not Call.');
                $this->updateCampaignContact($campaignId, $leadId, 'failed', 'Do Not Call');
                $result['failed']++;
                continue;
            }

            if ($campaignId === null && (int) $job['auto_call_enabled'] !== 1) {
                $this->jobs->markWaiting($jobId, 'Automatic calling is disabled for this department', Clock::utcAfterSeconds(300));
                $result['waiting']++;
                continue;
            }

            if ($campaignId !== null) {
                $campStatus = strtolower((string) ($job['campaign_status'] ?? ''));
                if ($campStatus !== 'active') {
                    $this->jobs->markWaiting($jobId, 'Campaign is not active', Clock::utcAfterSeconds(60));
                    $result['waiting']++;
                    continue;
                }
                $touchedCampaigns[$campaignId] = true;
                $dailyLimit = max(1, (int) ($job['camp_daily_limit'] ?? 250));
                $concurrency = max(1, (int) ($job['camp_concurrency'] ?? 3));
                if ($this->jobs->countCampaignCallsTodayIst($campaignId) >= $dailyLimit) {
                    $this->jobs->markWaiting($jobId, 'Campaign daily limit reached for today', Clock::utcAfterSeconds(300));
                    $result['waiting']++;
                    continue;
                }
                if ($this->jobs->countCampaignActiveCalls($campaignId) >= $concurrency) {
                    $this->jobs->markWaiting($jobId, 'Waiting for active campaign call slot', Clock::utcAfterSeconds(30));
                    $result['waiting']++;
                    continue;
                }
            }

            $winStart = ($campaignId !== null && !empty($job['camp_window_start']))
                ? (string) $job['camp_window_start']
                : (string) $job['calling_start'];
            $winEnd = ($campaignId !== null && !empty($job['camp_window_end']))
                ? (string) $job['camp_window_end']
                : (string) $job['calling_end'];

            if (!$this->isWithinWindow($nowIstHm, $winStart, $winEnd)) {
                $this->jobs->markWaiting($jobId, 'Waiting for calling window ' . $winStart . ' - ' . $winEnd . ' IST', Clock::utcAfterSeconds(120));
                $result['waiting']++;
                continue;
            }
            if (strcasecmp((string) ($job['department_name'] ?? ''), 'Sales') === 0 && !empty($job['lead_created_at'])) {
                $leadIstHm = Clock::formatUtcToIst((string) $job['lead_created_at'], 'H:i');
                if (!Clock::isWithinWindowHm($leadIstHm, (string) ($job['calling_start'] ?? '19:00'), (string) ($job['calling_end'] ?? '09:00'))) {
                    $this->jobs->markFailedOrRetry($jobId, 'cancelled', 'Lead arrived outside Sales intake window; excluded from dialing');
                    $this->updateCampaignContact($campaignId, $leadId, 'failed', 'Outside Sales intake window');
                    continue;
                }
            }

            $agentId = ($campaignId !== null && !empty($job['camp_agent_id']))
                ? (string) $job['camp_agent_id']
                : (string) $job['dept_agent_id'];
            if ((string) $job['department_name'] === 'Parcel') {
                $agentId = (string) $job['dept_agent_id'];
            }
            $agentId = OrderAgentRouting::agentId((string) $job['department_name'], $orderFields,
                (string) $job['department_stage'], $agentId, $agentsResp['agents']);
            $agentId = $this->resolveSharedDepartmentAgentId((string) $job['department_name'], $agentId, $liveAgents, $agentPhones);
            if ($agentId === '' || !isset($liveAgents[$agentId])) {
                $result['waiting']++;
                $result['last_error'] = 'The campaign agent is not Live in Vozon.';
                $this->jobs->markWaiting($jobId, 'Assigned department/campaign agent is unavailable or not configured', Clock::utcAfterSeconds(300));
                continue;
            }
            $resolvedPhone = method_exists($this->vozon, 'resolveOutboundPhoneNumber')
                ? $this->vozon->resolveOutboundPhoneNumber($agentId)
                : ['id' => '', 'number' => $agentPhones[$agentId] ?? ''];
            if (trim((string) ($resolvedPhone['id'] ?? '')) === ''
                && trim((string) ($agentPhones[$agentId] ?? $resolvedPhone['number'] ?? '')) === '') {
                $this->jobs->markWaiting($jobId, "Waiting for a Ready outbound number assigned to '{$liveAgents[$agentId]}' in Vozon", Clock::utcAfterSeconds(300));
                $result['waiting']++;
                continue;
            }

            $phone = PhoneNormalizer::toE164((string) $job['phone_e164']);
            if ($phone === null) {
                $this->jobs->markFailedOrRetry($jobId, 'failed', 'Invalid international E.164 phone number.');
                $this->updateCampaignContact($campaignId, $leadId, 'failed', 'Invalid phone number');
                $result['failed']++;
                $result['last_error'] = 'Invalid international E.164 phone number.';
                continue;
            }

            if ($campaignId === null) {
                $deptIdInt = (int) ($job['department_id'] ?? 0);
                if ($this->calls->hasActiveForPhone($phone, $deptIdInt)) {
                    $this->jobs->markWaiting($jobId, '', Clock::utcAfterSeconds(5));
                    $result['waiting']++;
                    continue;
                }
                $deptNameStr = (string) ($job['department_name'] ?? '');
                if (in_array($deptNameStr, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order'], true)
                    && $this->calls->hasAnsweredCallForPhone($phone, $deptIdInt, 43200)) {
                    $this->jobs->markFailedOrRetry($jobId, 'cancelled', 'Skipped automatic dial: customer already answered a call in this session.');
                    continue;
                }
                $jobMaxAttempts = max(1, (int) ($job['max_attempts'] ?? 1));
                $recentLeadAttempts = $this->calls->countRecentOutboundForLead($leadId, 3600);
                $recentPhoneAttempts = $this->calls->countRecentOutboundForPhone($phone, $deptIdInt, 21600);
                $recentAttempts = max($recentLeadAttempts, $recentPhoneAttempts);
                if ($recentAttempts >= max(3, $jobMaxAttempts + 1)) {
                    $stopMsg = "Stopped automatic retry after {$recentAttempts} recent outbound call attempts on this number.";
                    $this->jobs->markFailedOrRetry($jobId, 'failed', $stopMsg);
                    $result['failed']++;
                    $result['last_error'] = $stopMsg;
                    continue;
                }
            }

            $agentName = $liveAgents[$agentId];
            $phoneNumberId = (string) ($resolvedPhone['id'] ?? '');
            $agentOwnPhone = trim((string) ($agentPhones[$agentId] ?? '')) !== ''
                ? trim((string) ($agentPhones[$agentId]))
                : trim((string) ($resolvedPhone['number'] ?? ''));
            if (strcasecmp((string) ($job['department_name'] ?? ''), 'HR Interview') === 0 && $agentOwnPhone === '' && $phoneNumberId === '') {
                $errText = "Calling is disabled on HR Interview: connect an Outbound or Both phone number to '{$agentName}' in Vozon Phone Numbers.";
                $result['last_error'] = $errText;
                $this->jobs->markFailedOrRetry($jobId, 'failed', $errText);
                $this->updateCampaignContact($campaignId, $leadId, 'failed', $errText);
                $result['failed']++;
                continue;
            }

            if ($this->calls->countActiveWorkspace() >= $this->maxWorkspaceConcurrency) {
                $this->jobs->markWaiting($jobId, 'Queued — waiting for active call to finish', Clock::utcAfterSeconds(4));
                $result['waiting']++;
                continue;
            }
            if (($dispatchedByAgent[$agentId] ?? 0) >= $this->maxAgentConcurrency
                || $this->calls->countActiveForAgent($agentId) >= $this->maxAgentConcurrency) {
                $this->jobs->markWaiting($jobId, 'Queued — waiting for active call to finish', Clock::utcAfterSeconds(4));
                $result['waiting']++;
                continue;
            }

            $claimed = false;
            $slotDeferred = false;
            $waitReason = 'Queued — waiting for active call to finish';
            $waitSeconds = 4;
            $this->withPaceLock(function () use ($jobId, $worker, $agentId, &$claimed, &$slotDeferred, &$waitReason, &$waitSeconds): void {
                if ($this->isCooldownActive($waitSeconds)) {
                    $waitReason = "Waiting for 1 CPS / Vozon 429 cooldown ({$waitSeconds}s)";
                    $slotDeferred = true;
                    return;
                }
                if ($this->isAgentHoldActive($agentId, $waitSeconds)) {
                    $waitReason = 'Queued — waiting for active call to finish';
                    $slotDeferred = true;
                    return;
                }
                if ($this->calls->countActiveWorkspace() >= $this->maxWorkspaceConcurrency) {
                    $waitSeconds = 4;
                    $slotDeferred = true;
                    return;
                }
                if ($this->calls->countActiveForAgent($agentId) >= $this->maxAgentConcurrency) {
                    $waitSeconds = 4;
                    $slotDeferred = true;
                    return;
                }
                $this->enforceGlobalDispatchInterval();
                if (!$this->jobs->claimJob($jobId, $worker, $this->leaseSeconds)) {
                    return;
                }
                $this->recordGlobalDispatchNow();
                $claimed = true;
            });

            if (!$claimed) {
                if ($slotDeferred) {
                    $this->jobs->markWaiting($jobId, $waitReason, Clock::utcAfterSeconds($waitSeconds));
                    $result['waiting']++;
                }
                continue;
            }

            $attemptNumber = (int) $job['attempts'] + 1;
            $priorQuickRetries = preg_match('/\[r=(\d+)\/3\]/', (string) ($job['last_error'] ?? ''), $rmPre)
                ? (int) $rmPre[1]
                : 0;
            $baseIdemKey = trim((string) $job['idempotency_key']);
            $effectiveIdemKey = ($baseIdemKey !== '' && ($attemptNumber > 1 || $priorQuickRetries > 0))
                ? ($baseIdemKey . ':a' . $attemptNumber . ($priorQuickRetries > 0 ? ':r' . $priorQuickRetries : ''))
                : $baseIdemKey;

            $metadata = [
                'leadId' => (string) $leadId,
                'name' => (string) $job['lead_name'],
                'department' => (string) $job['department_name'],
                'source' => (string) $job['source'],
                'trigger' => (string) $job['trigger_type'],
            ];
            if (!empty($job['external_id'])) {
                $metadata['externalId'] = (string) $job['external_id'];
            }
            $leadContext = [
                'name' => (string) ($job['lead_name'] ?? ''),
                'city' => (string) ($job['lead_city'] ?? ''),
                'external_id' => (string) ($job['external_id'] ?? ''),
                'department_stage' => (string) ($job['department_stage'] ?? ''),
            ];
            if (strcasecmp((string) ($job['department_name'] ?? ''), 'HR Interview') === 0) {
                $ivStmt = $this->db->pdo()->prepare('SELECT `scheduled_date`, `scheduled_time`, `branch`, `stage` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
                $ivStmt->execute([$leadId]);
                $ivRow = $ivStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
                if (is_array($ivRow)) {
                    foreach (['scheduled_date' => 'interview_date', 'scheduled_time' => 'interview_time', 'branch' => 'branch'] as $srcK => $dstK) {
                        if (!empty($ivRow[$srcK]) && empty($orderFields[$dstK])) {
                            $orderFields[$dstK] = (string) $ivRow[$srcK];
                        }
                    }
                }
            }
            $customFields = OrderWorkflow::voiceVariables((string) $job['department_name'], $orderFields, $leadContext);
            if (is_array($customFields) && $customFields !== []) {
                $cleanVars = [];
                foreach ($customFields as $ck => $cv) {
                    if ($cv === null || (!is_scalar($cv) && !is_bool($cv))) {
                        continue;
                    }
                    $cleanVars[$ck] = is_string($cv) ? mb_substr($cv, 0, 500) : $cv;
                }
                if ($cleanVars !== []) {
                    foreach ($cleanVars as $ck => $cv) {
                        if (!array_key_exists($ck, $metadata)) {
                            $metadata[$ck] = $cv;
                        }
                    }
                    $metadata['customFields'] = $cleanVars;
                    $metadata['variables'] = $cleanVars;
                }
            }
            if ($campaignId !== null) {
                $metadata['campaignId'] = (string) $campaignId;
                $metadata['campaignName'] = (string) ($job['camp_name'] ?? '');
            }
            $metadata['agentId'] = $agentId;
            $metadata['agentName'] = $agentName;

            $callRes = $this->vozon->triggerOutboundCall(
                $agentId,
                $phone,
                $metadata,
                $effectiveIdemKey,
                $phoneNumberId
            );

            if (!$callRes['success']) {
                if (!empty($callRes['uncertain_timeout'])) {
                    $errText = 'Vozon timed out; verify its call history before retrying this contact.';
                    $result['last_error'] = $errText;
                    $this->jobs->markFailedOrRetry($jobId, 'uncertain', 'Provider timeout; verify Vozon history before retry.');
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', 'Timeout - awaiting Vozon history verification', Clock::utcAfterSeconds(25));
                    $result['waiting']++;
                    continue;
                }
                $httpCode = (int) ($callRes['http_code'] ?? 0);
                $errText = $this->enrichPhoneNumberError((string) $callRes['error'], $agentName, $agentPhones[$agentId] ?? '', $agentsResp['agents']);

                $maxAttempts = (int) $job['max_attempts'];
                $retryDelaySeconds = $campaignId !== null
                    ? (max(1, (int) ($job['retry_delay_hours'] ?? 24)) * 3600)
                    : (max(1, (int) ($job['auto_retry_delay_minutes'] ?? 60)) * 60);
                $isBillingError = $httpCode === 402
                    || (bool) preg_match('/balance|credit|recharge|insufficient|payment|fund|quota|wallet|billing|subscription/i', $errText);
                $isSupersededSetup = (bool) preg_match('/cancelled or superseded|superseded before dialing/i', (string) $callRes['error']);
                if (!$isSupersededSetup) {
                    $result['last_error'] = $errText;
                }
                $isRateLimited = $httpCode === 429
                    || (bool) preg_match('/429|too many|rate.?limit|concurrency|busy|cps|channels?|cancelled or superseded|superseded before dialing|already in progress|active call/i', (string) $callRes['error']);
                $isTransientGateway = in_array($httpCode, [0, 408, 502, 503, 504], true);

                if ($httpCode === 500) {
                    $this->recordGlobalRateLimitCooldown(8);
                }
                if (!empty($callRes['call_id'])) {
                    $this->calls->upsertByProviderCallId([
                        'provider_call_id' => (string) $callRes['call_id'],
                        'lead_id' => $leadId,
                        'department_id' => (int) $job['department_id'],
                        'campaign_id' => $campaignId,
                        'agent_id' => $agentId,
                        'agent_name' => $agentName,
                        'from_number' => $agentOwnPhone,
                        'to_number' => $phone,
                        'direction' => 'outbound',
                        'status' => 'failed',
                        'duration_sec' => 0,
                        'started_at' => Clock::utcNow(),
                    ]);
                }

                if ($isSupersededSetup) {
                    $this->recordGlobalRateLimitCooldown(20);
                    $nextAt = Clock::utcAfterSeconds($priorQuickRetries < 3 ? 20 : 300);
                    $retryTag = '[r=' . min($priorQuickRetries + 1, 3) . '/3]';
                    $retryMsg = $retryTag . ' Waiting for Vozon call setup; retry scheduled.';
                    $this->jobs->releaseTransientRetry($jobId, $retryMsg, $nextAt);
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', $retryMsg, $nextAt);
                    $result['waiting']++;
                } elseif ($isBillingError) {
                    $nextAt = Clock::utcAfterSeconds(120);
                    $this->jobs->markFailedOrRetry($jobId, 'queued', $errText, $nextAt);
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', $errText, $nextAt);
                    $result['waiting']++;
                } elseif ($isRateLimited && $priorQuickRetries < 3) {
                    $this->recordGlobalRateLimitCooldown(20);
                    $nextRetryTag = '[r=' . ($priorQuickRetries + 1) . '/3]';
                    $busyMsg = $nextRetryTag . ' Vozon busy / 429 rate limit; retrying in 20s: ' . $errText;
                    $result['last_error'] = $busyMsg;
                    $nextAt = Clock::utcAfterSeconds(20);
                    $this->jobs->releaseTransientRetry($jobId, $busyMsg, $nextAt);
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', $busyMsg, $nextAt);
                    $result['waiting']++;
                } elseif ($isTransientGateway && $priorQuickRetries < 3) {
                    $nextRetryTag = '[r=' . ($priorQuickRetries + 1) . '/3]';
                    $transMsg = $nextRetryTag . ' Transient provider error (HTTP ' . $httpCode . '); retrying in 25s: ' . $errText;
                    $result['last_error'] = $transMsg;
                    $nextAt = Clock::utcAfterSeconds(25);
                    $this->jobs->releaseTransientRetry($jobId, $transMsg, $nextAt);
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', $transMsg, $nextAt);
                    $result['waiting']++;
                } elseif ($attemptNumber < $maxAttempts) {
                    $waitSec = $httpCode === 500 ? max(120, $retryDelaySeconds) : $retryDelaySeconds;
                    $nextAt = Clock::utcAfterSeconds($waitSec);
                    $retryMsg = $httpCode === 500
                        ? 'Carrier busy or number unreachable; automatic retry scheduled.'
                        : $errText;
                    $result['last_error'] = $retryMsg;
                    $this->jobs->markFailedOrRetry($jobId, 'queued', $retryMsg, $nextAt);
                    $this->updateCampaignContact($campaignId, $leadId, 'retry_wait', $retryMsg, $nextAt);
                    $result['waiting']++;
                } else {
                    $finalMsg = $httpCode === 500
                        ? 'Call could not connect on carrier (number unreachable or line busy).'
                        : $errText;
                    $result['last_error'] = $finalMsg;
                    $this->jobs->markFailedOrRetry($jobId, 'failed', $finalMsg);
                    $this->updateCampaignContact($campaignId, $leadId, 'failed', $finalMsg);
                    if ($httpCode === 500) {
                        $this->db->pdo()->prepare(
                            "UPDATE `leads`
                             SET `call_status` = CASE WHEN `call_status` IN ('Pending Call', 'Not Called', 'Queued', '') THEN 'Call Failed' ELSE `call_status` END,
                                 `ai_notes` = CASE WHEN `ai_notes` IS NULL OR `ai_notes` = '' OR `ai_notes` LIKE '%HTTP 500%' THEN ? ELSE `ai_notes` END,
                                 `updated_at` = ?
                             WHERE `id` = ?"
                        )->execute([$finalMsg, Clock::utcNow(), $leadId]);
                    }
                    $result['failed']++;
                }
                continue;
            }

            $dispatchedByAgent[$agentId] = ($dispatchedByAgent[$agentId] ?? 0) + 1;
            $callId = $callRes['call_id'];
            if ($callId === '') {
                $this->recordAgentHold($agentId, 35);
            }
            $this->jobs->markAccepted($jobId, $callId);
            $this->updateCampaignContact($campaignId, $leadId, 'accepted', '');

            if ($callId !== '') {
                $data = $callRes['data'];
                $from = (string) ($data['callerNumber'] ?? '');
                $to = (string) ($data['calledNumber'] ?? $phone);
                $rawStatus = strtolower(trim((string) ($data['status'] ?? '')));
                $status = ($rawStatus !== '' && (\LeadOps\Domain\Call\CallClassifier::isActiveStatus($rawStatus) || \LeadOps\Domain\Call\CallClassifier::isTerminalStatus($rawStatus)))
                    ? $rawStatus
                    : 'initiated';
                $started = Clock::parseProviderIsoToUtc(isset($data['startedAt']) ? (string) $data['startedAt'] : null);

                $this->calls->upsertByProviderCallId([
                    'provider_call_id' => $callId,
                    'lead_id' => $leadId,
                    'department_id' => (int) $job['department_id'],
                    'campaign_id' => $campaignId,
                    'agent_id' => $agentId,
                    'agent_name' => $agentName,
                    'from_number' => $from,
                    'to_number' => $to,
                    'direction' => 'outbound',
                    'status' => $status,
                    'duration_sec' => 0,
                    'analysis_json' => json_encode(['automatic' => $campaignId === null, 'leadId' => $leadId], JSON_UNESCAPED_UNICODE),
                    'started_at' => $started,
                ]);

                $this->db->pdo()->prepare('UPDATE `leads` SET `vozon_call_id` = ?, `updated_at` = ? WHERE `id` = ?')
                    ->execute([$callId, Clock::utcNow(), $leadId]);
            }

            $result['sent']++;
        }

        foreach (array_keys($touchedCampaigns) as $cid) {
            $this->campaigns->refreshAggregates((int) $cid);
        }

        return $result;
    }

    /**
     * Immediate manual outbound call triggered from Directory UI (no blocking usleep, no fake fallback phone).
     *
     * @return array<string, mixed>
     */
    public function triggerManualCall(int $leadId, int $actorUserId, string $actorName, string $ip, ?array $callingDepartment = null): array
    {
        $lead = $this->leads->findById($leadId);
        if ($lead === null) {
            return ['success' => false, 'http_code' => 404, 'error' => 'Lead not found.'];
        }
        if ((int) $lead['do_not_call'] === 1) {
            return ['success' => false, 'http_code' => 422, 'error' => 'This contact is marked Do Not Call.'];
        }
        $orderFields = json_decode((string) ($lead['custom_fields_json'] ?? '{}'), true) ?: [];
        $orderPlan = OrderWorkflow::callPlan((string) ($callingDepartment['name'] ?? $lead['department_name']), $orderFields, (string) $lead['department_stage']);
        if (!$orderPlan['eligible'] || ((string) ($callingDepartment['name'] ?? $lead['department_name']) === 'Feedback' && $orderPlan['run_after'] > Clock::utcNow())) {
            return ['success' => false, 'http_code' => 422, 'error' => $orderPlan['reason'] . (!empty($orderPlan['run_after']) ? ' (due ' . Clock::formatUtcToIst($orderPlan['run_after'], 'd M Y, h:i A') . ' IST)' : '')];
        }
        $phone = PhoneNormalizer::toE164((string) $lead['phone_e164']);
        if ($phone === null) {
            return ['success' => false, 'http_code' => 422, 'error' => 'Contact does not have a valid E.164 phone number.'];
        }

        $agentId = trim((string) ($callingDepartment['vozon_agent_id'] ?? $lead['department_agent_id'] ?? ''));
        if ($agentId === '') {
            $agentId = $this->defaultAgentId;
        }

        $agentsResp = $this->vozon->listAgents();
        if (!$agentsResp['success']) {
            return ['success' => false, 'http_code' => $agentsResp['http_code'] ?: 503, 'error' => $agentsResp['error']];
        }
        $deptName = (string) ($callingDepartment['name'] ?? $lead['department_name'] ?? '');
        $agentId = OrderAgentRouting::agentId($deptName, $orderFields, (string) $lead['department_stage'], $agentId, $agentsResp['agents']);
        $liveAgentsMap = [];
        $agentPhonesMap = [];
        foreach ($agentsResp['agents'] as $agItem) {
            if (VozonAgentStatus::isUsable((string) ($agItem['status'] ?? ''))) {
                $agId = (string) ($agItem['id'] ?? '');
                $liveAgentsMap[$agId] = (string) ($agItem['name'] ?? '');
                $agentPhonesMap[$agId] = trim((string) ($agItem['phone'] ?? ''));
            }
        }
        $agentId = $this->resolveSharedDepartmentAgentId($deptName, $agentId, $liveAgentsMap, $agentPhonesMap);
        if ($deptName === 'Parcel' && ($orderFields['workflow_stage'] ?? $orderFields['lead_type'] ?? $lead['department_stage']) === 'Hold' && $agentId === '') {
            return ['success' => false, 'http_code' => 422, 'error' => 'HOLD agent is not available in Vozon.'];
        }
        $agentName = $agentId;
        $agentPhone = '';
        $agentIsLive = false;
        $matchedConfigured = false;
        if ($agentId !== '') {
            foreach ($agentsResp['agents'] as $agent) {
                if ((string) $agent['id'] === $agentId) {
                    $matchedConfigured = true;
                    $agentName = (string) $agent['name'];
                    $agentPhone = trim((string) ($agent['phone'] ?? ''));
                    $agentIsLive = VozonAgentStatus::isUsable((string) ($agent['status'] ?? ''));
                    break;
                }
            }
        }
        if (!$matchedConfigured) {
            foreach ($agentsResp['agents'] as $agent) {
                if (!VozonAgentStatus::isUsable((string) ($agent['status'] ?? ''))) {
                    continue;
                }
                if (self::agentMatchesDepartment((string) $agent['name'], $deptName)) {
                    $agentId = (string) $agent['id'];
                    $agentName = (string) $agent['name'];
                    $agentPhone = trim((string) ($agent['phone'] ?? ''));
                    $agentIsLive = true;
                    break;
                }
            }
        }
        if (!$agentIsLive) {
            return [
                'success' => false,
                'http_code' => 422,
                'error' => $agentId === ''
                    ? 'No Vozon agent is configured for this department.'
                    : 'Assigned Vozon agent is not Live in the connected account.',
            ];
        }

        $resolvedPhone = method_exists($this->vozon, 'resolveOutboundPhoneNumber')
            ? $this->vozon->resolveOutboundPhoneNumber($agentId)
            : ['id' => '', 'number' => $agentPhone];
        $phoneNumberId = (string) ($resolvedPhone['id'] ?? '');
        $effectivePhone = $agentPhone !== '' ? $agentPhone : (string) ($resolvedPhone['number'] ?? '');
        if ($effectivePhone === '' && $phoneNumberId === '') {
            return [
                'success' => false,
                'http_code' => 422,
                'error' => "Outbound calling is disabled for {$deptName}: connect an Outbound or Both phone number to '{$agentName}' in Vozon Phone Numbers.",
            ];
        }
        $latestJob = $this->jobs->latestStatusForLead($leadId);
        if (in_array((string) ($latestJob['status'] ?? ''), ['queued', 'sending', 'uncertain'], true)
            || $this->calls->hasActiveForLead($leadId)) {
            return ['success' => false, 'http_code' => 409, 'error' => 'A call is already queued or active for this candidate.'];
        }

        if ($this->calls->countActiveWorkspace() >= $this->maxWorkspaceConcurrency) {
            return [
                'success' => false,
                'http_code' => 429,
                'error' => "Workspace already has {$this->maxWorkspaceConcurrency} active calls (Vozon/Vobiz limit). Wait for an active call to finish.",
            ];
        }
        if ($this->calls->countActiveForAgent($agentId) >= $this->maxAgentConcurrency) {
            return [
                'success' => false,
                'http_code' => 429,
                'error' => "Agent '{$agentName}' already has an active call in progress (max {$this->maxAgentConcurrency}). Wait for it to finish before dialing.",
            ];
        }

        $paceBusySec = 0;
        $this->withPaceLock(function () use (&$paceBusySec): void {
            if ($this->isCooldownActive($paceBusySec)) {
                return;
            }
            $this->enforceGlobalDispatchInterval();
            $this->recordGlobalDispatchNow();
        });
        if ($paceBusySec > 0) {
            return [
                'success' => false,
                'http_code' => 429,
                'error' => "Vozon 1 CPS / rate-limit cooldown active; retry in {$paceBusySec}s.",
            ];
        }

        $idemKey = 'manual:lead:' . $leadId . ':' . gmdate('YmdHi') . ':' . bin2hex(random_bytes(3));
        $manualMetadata = [
            'leadId' => (string) $leadId,
            'name' => (string) $lead['name'],
            'department' => $deptName,
            'source' => (string) $lead['source'],
            'trigger' => 'manual_dashboard',
        ];
        if (strcasecmp($deptName, 'HR Interview') === 0) {
            $ivStmt = $this->db->pdo()->prepare('SELECT `scheduled_date`, `scheduled_time`, `branch`, `stage` FROM `interviews` WHERE `lead_id` = ? LIMIT 1');
            $ivStmt->execute([$leadId]);
            $ivRow = $ivStmt->fetch(\PDO::FETCH_ASSOC) ?: null;
            if (is_array($ivRow)) {
                foreach (['scheduled_date' => 'interview_date', 'scheduled_time' => 'interview_time', 'branch' => 'branch'] as $srcK => $dstK) {
                    if (!empty($ivRow[$srcK]) && empty($orderFields[$dstK])) {
                        $orderFields[$dstK] = (string) $ivRow[$srcK];
                    }
                }
            }
        }
        $customFields = OrderWorkflow::voiceVariables($deptName, $orderFields, $lead);
        if (is_array($customFields) && $customFields !== []) {
            foreach ($customFields as $ck => $cv) {
                if (($cv !== null && (is_scalar($cv) || is_bool($cv))) && !array_key_exists($ck, $manualMetadata)) {
                    $manualMetadata[$ck] = is_string($cv) ? mb_substr($cv, 0, 500) : $cv;
                }
            }
            $manualMetadata['customFields'] = $customFields;
            $manualMetadata['variables'] = $customFields;
        }
        $callRes = $this->vozon->triggerOutboundCall($agentId, $phone, $manualMetadata, $idemKey, $phoneNumberId);

        if (!$callRes['success']) {
            $httpCode = (int) ($callRes['http_code'] ?? 0);
            $errText = $this->enrichPhoneNumberError((string) $callRes['error'], $agentName, $agentPhone, $agentsResp['agents']);
            $isSupersededSetup = (bool) preg_match('/cancelled or superseded|superseded before dialing/i', (string) $callRes['error']);
            if ($isSupersededSetup) {
                $errText = 'Call setup is busy. Please retry shortly.';
            }
            $isRateLimited = $httpCode === 429
                || $isSupersededSetup
                || (bool) preg_match('/429|too many|rate.?limit|concurrency|busy|cps|channels?/i', (string) $callRes['error']);
            $isTransient = !empty($callRes['uncertain_timeout']) || $isRateLimited || $httpCode === 408 || $httpCode === 0 || $httpCode >= 500;

            if ($isRateLimited) {
                $this->recordGlobalRateLimitCooldown(20);
            }
            if ($isTransient) {
                $this->db->pdo()->prepare(
                    'UPDATE `leads` SET `ai_notes` = ?, `updated_at` = ? WHERE `id` = ?'
                )->execute(['Vozon busy / temporary error (' . $httpCode . '): ' . $errText, Clock::utcNow(), $leadId]);

                $this->audit->log($actorUserId, $actorName, 'manual_call_transient_busy', 'lead', (string) $leadId, ['http_code' => $httpCode, 'error' => $errText], $ip);

                return [
                    'success' => false,
                    'http_code' => $isRateLimited ? 429 : ($httpCode ?: 503),
                    'lead_id' => $leadId,
                    'name' => $lead['name'],
                    'phone' => $phone,
                    'agent_id' => $agentId,
                    'agent_name' => $agentName,
                    'agent_phone' => $effectivePhone,
                    'status' => 'Queued (Retry)',
                    'telecom_error' => $errText,
                    'ai_notes' => 'Vozon line busy or temporarily unavailable; lead was not marked Failed.',
                    'transcript' => '',
                ];
            }

            $this->db->pdo()->prepare(
                "UPDATE `leads` SET `call_status` = 'Call Failed', `ai_notes` = ?, `updated_at` = ? WHERE `id` = ?"
            )->execute(['Vozon call failed: ' . $errText, Clock::utcNow(), $leadId]);

            $this->audit->log($actorUserId, $actorName, 'manual_call_failed', 'lead', (string) $leadId, ['error' => $errText], $ip);

            return [
                'success' => false,
                'http_code' => $httpCode ?: 502,
                'lead_id' => $leadId,
                'name' => $lead['name'],
                'phone' => $phone,
                'agent_id' => $agentId,
                'agent_name' => $agentName,
                'agent_phone' => $effectivePhone,
                'status' => 'Call Failed',
                'telecom_error' => $errText,
                'ai_notes' => 'Vozon call request failed: ' . $errText,
                'transcript' => '',
            ];
        }

        $callId = $callRes['call_id'];
        $data = $callRes['data'];
        $providerStatus = (string) ($data['status'] ?? 'queued');
        $started = Clock::parseProviderIsoToUtc(isset($data['startedAt']) ? (string) $data['startedAt'] : null);

        $localCallId = null;
        if ($callId !== '') {
            $localCallId = $this->calls->upsertByProviderCallId([
                'provider_call_id' => $callId,
                'lead_id' => $leadId,
                'department_id' => (int) ($callingDepartment['id'] ?? $lead['department_id']),
                'agent_id' => $agentId,
                'agent_name' => $agentName,
                'from_number' => (string) ($data['callerNumber'] ?? $effectivePhone),
                'to_number' => (string) ($data['calledNumber'] ?? $phone),
                'direction' => 'outbound',
                'status' => $providerStatus,
                'duration_sec' => 0,
                'analysis_json' => json_encode(['manual' => true, 'triggeredBy' => $actorName], JSON_UNESCAPED_UNICODE),
                'started_at' => $started,
            ]);

            $this->db->pdo()->prepare(
                "INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `called_at`) VALUES (?, ?, ?, 0, 'Queued', ?)"
            )->execute([$leadId, $localCallId, $callId, $started]);

            $this->db->pdo()->prepare(
                'UPDATE `leads` SET `vozon_call_id` = ?, `ai_notes` = ?, `updated_at` = ? WHERE `id` = ?'
            )->execute([$callId, 'Call queued via Vozon (' . $agentName . '). Transcript and final outcome update via webhook/sync.', Clock::utcNow(), $leadId]);
        }

        $this->audit->log($actorUserId, $actorName, 'manual_call_triggered', 'lead', (string) $leadId, ['call_id' => $callId], $ip);

        return [
            'success' => true,
            'http_code' => 200,
            'vozon_call_id' => $callId,
            'local_call_id' => $localCallId,
            'lead_id' => $leadId,
            'name' => $lead['name'],
            'phone' => $phone,
            'agent_id' => $agentId,
            'agent_name' => $agentName,
            'agent_phone' => $effectivePhone,
            'status' => 'Queued (' . $providerStatus . ')',
            'ai_notes' => 'Outbound call accepted by Vozon (' . $agentName . '). Outcomes sync automatically when the call ends.',
            'transcript' => 'Call accepted by Vozon telephony gateway (ID: ' . ($callId ?: 'pending') . ').',
            'recording_url' => '',
            'interview_created' => false,
        ];
    }

    private function updateCampaignContact(?int $campaignId, int $leadId, string $status, string $error = '', ?string $nextAttemptUtc = null): void
    {
        if ($campaignId === null) {
            return;
        }
        $stmt = $this->db->pdo()->prepare(
            'UPDATE `campaign_contacts` SET `status` = ?, `attempts` = `attempts` + 1, `last_error` = ?, `next_attempt_at` = ?, `last_attempt_at` = ?, `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ?'
        );
        $now = Clock::utcNow();
        $stmt->execute([$status, substr($error, 0, 1000), $nextAttemptUtc, $now, $now, $campaignId, $leadId]);
    }

    private function isWithinWindow(string $nowHm, string $startHm, string $endHm): bool
    {
        return Clock::isWithinWindowHm($nowHm, $startHm, $endHm);
    }

    /**
     * @param list<array{id: string, name: string, status: string, phone?: string}> $agents
     */
    private function enrichPhoneNumberError(string $rawError, string $agentName, string $agentPhone, array $agents): string
    {
        if (stripos($rawError, 'Outbound or Both') === false && stripos($rawError, 'phone number') === false) {
            return $rawError;
        }
        $linkedOwners = [];
        foreach ($agents as $ag) {
            $p = trim((string) ($ag['phone'] ?? ''));
            if ($p !== '') {
                $linkedOwners[] = (string) ($ag['name'] ?? $ag['id']) . ' (' . $p . ')';
            }
        }
        if ($agentPhone === '') {
            $hint = " Connected agent '{$agentName}' currently has no phone number assigned in Vozon.";
            if ($linkedOwners !== []) {
                $hint .= ' In Vozon, phone number is assigned to: ' . implode(', ', $linkedOwners) . '. Link an Outbound/Both number to "' . $agentName . '" in Vozon Phone Numbers or select "' . trim((string) explode(' (', $linkedOwners[0])[0]) . '" here.';
            }
            return $rawError . $hint;
        }
        return $rawError . " (Check Vozon Phone Numbers: '{$agentPhone}' on '{$agentName}' must have Outbound or Both direction enabled.)";
    }

    /**
     * @param callable(): void $fn
     */
    private function withPaceLock(callable $fn): void
    {
        $dir = dirname($this->paceLockPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($this->paceLockPath, 'c+b');
        if ($fh === false) {
            $fn();
            return;
        }
        $this->paceLockHandle = $fh;
        try {
            @flock($fh, LOCK_EX);
            $fn();
        } finally {
            @fflush($fh);
            @flock($fh, LOCK_UN);
            $this->paceLockHandle = null;
            @fclose($fh);
        }
    }

    /** @return array{last_dispatch_ms: float, cooldown_until_ms: float, agent_holds?: array<string, float>} */
    private function readPaceState(): array
    {
        $raw = false;
        if (is_resource($this->paceLockHandle)) {
            @rewind($this->paceLockHandle);
            $raw = @stream_get_contents($this->paceLockHandle);
        } elseif (is_file($this->paceLockPath)) {
            $raw = @file_get_contents($this->paceLockPath);
        }
        $data = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            return ['last_dispatch_ms' => 0.0, 'cooldown_until_ms' => 0.0, 'agent_holds' => []];
        }
        return [
            'last_dispatch_ms' => (float) ($data['last_dispatch_ms'] ?? 0.0),
            'cooldown_until_ms' => (float) ($data['cooldown_until_ms'] ?? 0.0),
            'agent_holds' => is_array($data['agent_holds'] ?? null) ? $data['agent_holds'] : [],
        ];
    }

    private function isAgentHoldActive(string $agentId, int &$retryAfterSeconds): bool
    {
        if ($agentId === '') {
            return false;
        }
        $state = $this->readPaceState();
        $holdUntil = (float) ($state['agent_holds'][$agentId] ?? 0.0);
        $nowMs = microtime(true) * 1000.0;
        if ($holdUntil > $nowMs) {
            $retryAfterSeconds = max(1, (int) ceil(($holdUntil - $nowMs) / 1000.0));
            return true;
        }
        return false;
    }

    private function recordAgentHold(string $agentId, int $seconds): void
    {
        if ($agentId === '') {
            return;
        }
        $seconds = max(5, $seconds);
        $this->withPaceLock(function () use ($agentId, $seconds): void {
            $state = $this->readPaceState();
            $holds = is_array($state['agent_holds'] ?? null) ? $state['agent_holds'] : [];
            $nowMs = microtime(true) * 1000.0;
            foreach ($holds as $aid => $ts) {
                if ((float) $ts <= $nowMs) {
                    unset($holds[$aid]);
                }
            }
            $holds[$agentId] = $nowMs + ($seconds * 1000.0);
            $state['agent_holds'] = $holds;
            $this->writePaceState($state);
        });
    }

    /** @param array{last_dispatch_ms: float, cooldown_until_ms: float} $state */
    private function writePaceState(array $state): void
    {
        $json = json_encode($state, JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            return;
        }
        if (is_resource($this->paceLockHandle)) {
            @ftruncate($this->paceLockHandle, 0);
            @rewind($this->paceLockHandle);
            @fwrite($this->paceLockHandle, $json);
            @fflush($this->paceLockHandle);
            return;
        }
        @file_put_contents($this->paceLockPath, $json, LOCK_EX);
    }

    private function isCooldownActive(int &$retryAfterSeconds): bool
    {
        $state = $this->readPaceState();
        $nowMs = microtime(true) * 1000.0;
        if ($state['cooldown_until_ms'] > $nowMs) {
            $retryAfterSeconds = max(1, (int) ceil(($state['cooldown_until_ms'] - $nowMs) / 1000.0));
            return true;
        }
        return false;
    }

    private function enforceGlobalDispatchInterval(): void
    {
        if ($this->minDispatchIntervalMs <= 0) {
            return;
        }
        $state = $this->readPaceState();
        $lastMs = $state['last_dispatch_ms'];
        if ($lastMs <= 0.0) {
            return;
        }
        $elapsedMs = (microtime(true) * 1000.0) - $lastMs;
        $remainingMs = $this->minDispatchIntervalMs - $elapsedMs;
        if ($remainingMs > 1.0) {
            $waitUs = (int) round($remainingMs * 1000.0);
            if ($this->sleepFn !== null) {
                ($this->sleepFn)($waitUs);
            } else {
                usleep($waitUs);
            }
        }
    }

    private function recordGlobalDispatchNow(): void
    {
        $state = $this->readPaceState();
        $state['last_dispatch_ms'] = microtime(true) * 1000.0;
        $this->writePaceState($state);
    }

    private function recordGlobalRateLimitCooldown(int $seconds): void
    {
        $seconds = max(5, $seconds);
        $this->withPaceLock(function () use ($seconds): void {
            $state = $this->readPaceState();
            $target = (microtime(true) * 1000.0) + ($seconds * 1000.0);
            if ($target > $state['cooldown_until_ms']) {
                $state['cooldown_until_ms'] = $target;
            }
            $this->writePaceState($state);
        });
    }

    private function resolveSharedDepartmentAgentId(string $departmentName, string $currentAgentId, array $liveAgents, array $agentPhones): string
    {
        if (!SharedAgentGroups::isSalesSharedMember($departmentName)
            && !SharedAgentGroups::isFeedbackOrRto($departmentName)) {
            return $currentAgentId;
        }
        $hasRoute = function (string $aid) use ($liveAgents, $agentPhones): bool {
            if ($aid === '' || !isset($liveAgents[$aid])) {
                return false;
            }
            if (trim((string) ($agentPhones[$aid] ?? '')) !== '') {
                return true;
            }
            if (method_exists($this->vozon, 'resolveOutboundPhoneNumber')) {
                $rp = $this->vozon->resolveOutboundPhoneNumber($aid);
                return trim((string) ($rp['id'] ?? '')) !== '' || trim((string) ($rp['number'] ?? '')) !== '';
            }
            return false;
        };
        $deptAgentByName = [];
        $rows = $this->db->pdo()->query('SELECT `name`, `vozon_agent_id` FROM `departments` WHERE `enabled` = 1')->fetchAll();
        foreach ($rows as $row) {
            $deptAgentByName[(string) ($row['name'] ?? '')] = trim((string) ($row['vozon_agent_id'] ?? ''));
        }
        return SharedAgentGroups::resolveAgentId(
            $departmentName,
            $currentAgentId,
            $deptAgentByName,
            $liveAgents,
            $hasRoute,
            static fn (string $agentName, string $deptName): bool => self::agentMatchesDepartment($agentName, $deptName)
        );
    }

    private static function agentMatchesDepartment(string $agentName, string $departmentName): bool
    {
        $an = strtolower($agentName);
        if (strcasecmp($departmentName, 'Parcel') === 0) {
            return str_contains($an, 'parcel') || str_contains($an, 'courier') || str_contains($an, 'delivery') || str_contains($an, 'dispatch');
        }
        if (strcasecmp($departmentName, 'Sales') === 0 || strcasecmp($departmentName, 'Final Customer Sales') === 0 || strcasecmp($departmentName, 'Field Payment') === 0) {
            return str_contains($an, 'sales') || str_contains($an, 'order') || str_contains($an, 'final') || str_contains($an, 'payment');
        }
        if (SharedAgentGroups::isFeedbackOrRto($departmentName)) {
            return SharedAgentGroups::agentMatchesFeedbackRto($agentName);
        }
        if (strcasecmp($departmentName, 'HR Calling') === 0 || strcasecmp($departmentName, 'HR Interview') === 0) {
            return str_contains($an, 'hr') || str_contains($an, 'cbo') || str_contains($an, 'hbo') || str_contains($an, 'recruit') || str_contains($an, 'hiring');
        }
        return false;
    }
}
