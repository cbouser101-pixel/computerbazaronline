<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Core\Logger;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\SharedAgentGroups;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Interview\ScheduleEvidence;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
use LeadOps\Infrastructure\Persistence\CrmWebhookRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;

final class VozonSyncService
{
    private Database $db;
    private VozonClientInterface $vozon;
    private CallRepository $calls;
    private LeadRepository $leads;
    private DepartmentRepository $departments;
    private InterviewRepository $interviews;
    private CampaignRepository $campaigns;
    private Logger $logger;
    private ?CrmWebhookRepository $crmWebhooks;
    private bool $crmWebhookEnabled;
    private bool $openAiEnabled;

    public function __construct(
        Database $db,
        VozonClientInterface $vozon,
        CallRepository $calls,
        LeadRepository $leads,
        DepartmentRepository $departments,
        InterviewRepository $interviews,
        CampaignRepository $campaigns,
        Logger $logger,
        ?CrmWebhookRepository $crmWebhooks = null,
        bool $crmWebhookEnabled = false,
        bool $openAiEnabled = false
    ) {
        $this->db = $db;
        $this->vozon = $vozon;
        $this->calls = $calls;
        $this->leads = $leads;
        $this->departments = $departments;
        $this->interviews = $interviews;
        $this->campaigns = $campaigns;
        $this->logger = $logger;
        $this->crmWebhooks = $crmWebhooks;
        $this->crmWebhookEnabled = $crmWebhookEnabled;
        $this->openAiEnabled = $openAiEnabled;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, duplicate: bool, call_id?: string, error?: string}
     */
    public function processWebhook(array $payload, string $rawBody, string $deliveryId = ''): array
    {
        $call = self::extractWebhookCall($payload);
        $callId = (string) ($call['id'] ?? ($call['callId'] ?? ($call['call_id'] ?? ($call['_id'] ?? ($payload['callId'] ?? ($payload['call_id'] ?? ''))))));
        $eventType = (string) ($payload['event'] ?? ($payload['type'] ?? ($payload['eventType'] ?? ($call['status'] ?? 'call.update'))));
        $payloadEventId = (string) ($payload['eventId'] ?? ($payload['event_id'] ?? ($payload['deliveryId'] ?? '')));
        if ($payloadEventId === '' && $deliveryId !== '') {
            $payloadEventId = $deliveryId;
        }
        $externalId = $payloadEventId !== ''
            ? $payloadEventId
            : ($callId !== '' ? ($callId . ':' . $eventType . ':' . substr(hash('sha256', $rawBody), 0, 12)) : hash('sha256', $rawBody));

        $pdo = $this->db->pdo();
        $chk = $pdo->prepare("SELECT `id` FROM `webhook_events` WHERE `provider` = 'vozon' AND `external_event_id` = ? LIMIT 1");
        $chk->execute([$externalId]);
        if ($chk->fetchColumn()) {
            return ['ok' => true, 'duplicate' => true, 'call_id' => $callId];
        }

        $now = Clock::utcNow();
        $ins = $pdo->prepare(
            "INSERT INTO `webhook_events` (`provider`, `external_event_id`, `event_type`, `payload_hash`, `status`, `received_at`, `processed_at`)
             VALUES ('vozon', ?, ?, ?, 'processed', ?, ?)"
        );
        $ins->execute([$externalId, substr($eventType, 0, 64), hash('sha256', $rawBody), $now, $now]);

        if ($callId === '') {
            return ['ok' => true, 'duplicate' => false];
        }

        $callAgentObj = isset($call['agent']) && is_array($call['agent']) ? $call['agent'] : [];
        $incomingAgentId = trim((string) ($call['agentId'] ?? ($call['agent_id'] ?? ($call['assistantId'] ?? ($callAgentObj['id'] ?? ($callAgentObj['_id'] ?? ''))))));

        $agentsResp = $this->vozon->isConfigured() ? $this->vozon->listAgents(false) : ['success' => false, 'agents' => []];
        $agentMap = [];
        foreach ($agentsResp['agents'] as $a) {
            $agentMap[$a['id']] = $a['name'];
        }
        if ($incomingAgentId !== '' && !isset($agentMap[$incomingAgentId]) && $this->vozon->isConfigured()) {
            $freshAgents = $this->vozon->listAgents(true);
            if ($freshAgents['success']) {
                $agentsResp = $freshAgents;
                $agentMap = [];
                foreach ($freshAgents['agents'] as $a) {
                    $agentMap[$a['id']] = $a['name'];
                }
            }
        }
        if (!empty($agentsResp['agents'])) {
            $this->bindDiscoveredAgentsToDepartments($agentsResp['agents']);
        }
        $deptByAgent = $this->departmentAgentMap();

        if (!isset($call['id']) && !isset($call['callId']) && !isset($call['_id'])) {
            $call['id'] = $callId;
        }
        $this->ingestSingleProviderCall($call, $agentMap, $deptByAgent);

        $status = strtolower((string) ($call['status'] ?? ($call['call_status'] ?? '')));
        if ($this->vozon->isConfigured()
            && in_array($status, CallClassifier::TERMINAL_SUCCESS_STATUSES, true)
            && (CallClassifier::transcriptText($call) === '' || CallClassifier::extractRecordingUrl($call) === '')
        ) {
            $detail = $this->vozon->getCall($callId);
            if ($detail['success'] && !empty($detail['data'])) {
                $this->ingestSingleProviderCall(array_replace($call, $detail['data']), $agentMap, $deptByAgent);
            }
        }

        $this->logger->info('Processed Vozon webhook', ['event' => $eventType, 'call_id' => $callId, 'status' => $status]);
        return ['ok' => true, 'duplicate' => false, 'call_id' => $callId];
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private static function extractWebhookCall(array $payload): array
    {
        $looksLikeCall = static function (array $node): bool {
            return isset($node['id']) || isset($node['callId']) || isset($node['call_id'])
                || isset($node['_id']) || isset($node['agentId']) || isset($node['agent_id'])
                || isset($node['callerNumber']) || isset($node['calledNumber']);
        };
        if (isset($payload['call']) && is_array($payload['call'])) {
            return $payload['call'];
        }
        if (isset($payload['data']) && is_array($payload['data'])) {
            if (isset($payload['data']['call']) && is_array($payload['data']['call'])) {
                return $payload['data']['call'];
            }
            if ($looksLikeCall($payload['data'])) {
                return $payload['data'];
            }
        }
        if (isset($payload['payload']) && is_array($payload['payload'])) {
            if (isset($payload['payload']['call']) && is_array($payload['payload']['call'])) {
                return $payload['payload']['call'];
            }
            if ($looksLikeCall($payload['payload'])) {
                return $payload['payload'];
            }
        }
        return $payload;
    }

    /**
     * Reads background sync stamp without blocking HTTP requests on network calls.
     *
     * @return array{attempted: bool, success: bool, due: bool, ts: int, error: string}
     */
    public function syncStampStatus(int $cooldownSeconds = 60, string $stateFile = ''): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['attempted' => false, 'success' => false, 'due' => false, 'ts' => 0, 'error' => 'Vozon API key is not configured in backend (.env or ~/.leadops/vozon-api-key.txt).'];
        }
        $lockPath = $stateFile !== '' ? $stateFile : (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leadops_vozon_sync.stamp');
        $rawState = is_file($lockPath) ? trim((string) @file_get_contents($lockPath)) : '';
        $state = $rawState !== '' ? json_decode($rawState, true) : null;
        $lastTs = is_array($state) ? (int) ($state['ts'] ?? 0) : (int) $rawState;
        $lastErr = is_array($state) ? (string) ($state['error'] ?? '') : '';
        if ($lastErr !== '' && ($lastTs <= 0 || $lastTs > time() || (time() - $lastTs) > 300)) {
            $lastErr = '';
        }
        $due = $lastTs <= 0 || $lastTs > time() || (time() - $lastTs) >= max(3, $cooldownSeconds);
        return ['attempted' => false, 'success' => $lastErr === '', 'due' => $due, 'ts' => $lastTs, 'error' => $lastErr];
    }

    /**
     * Cooldown-throttled sync safe for periodic web triggers.
     *
     * @return array{attempted: bool, success: bool, new_calls: int, calls_synced: int, error: string}
     */
    public function syncIfDue(int $cooldownSeconds = 6, string $stateFile = ''): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['attempted' => false, 'success' => false, 'new_calls' => 0, 'calls_synced' => 0, 'error' => 'Vozon API key is not configured in backend (.env or ~/.leadops/vozon-api-key.txt).'];
        }
        $lockPath = $stateFile !== '' ? $stateFile : (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leadops_vozon_sync.stamp');
        $fp = @fopen($lockPath, 'c+');
        if ($fp === false) {
            return ['attempted' => false, 'success' => false, 'new_calls' => 0, 'calls_synced' => 0, 'error' => ''];
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return ['attempted' => false, 'success' => false, 'new_calls' => 0, 'calls_synced' => 0, 'error' => ''];
        }
        try {
            $rawState = trim((string) @stream_get_contents($fp));
            $state = json_decode($rawState, true);
            $lastTs = is_array($state) ? (int) ($state['ts'] ?? 0) : (int) $rawState;
            $lastErr = is_array($state) ? (string) ($state['error'] ?? '') : '';
            $hasCalls = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL')->fetchColumn() > 0;
            $effectiveCooldown = ($hasCalls && $lastErr === '') ? max(3, $cooldownSeconds) : 3;
            if ($lastTs > 0 && $lastTs <= time() && (time() - $lastTs) < $effectiveCooldown) {
                return ['attempted' => false, 'success' => $lastErr === '', 'new_calls' => 0, 'calls_synced' => 0, 'error' => $lastErr];
            }
            $res = $hasCalls ? $this->syncQuickRecent(50, 8, 6) : $this->syncIncremental(true, 15, 12);
            $errMsg = !empty($res['success']) ? '' : (string) ($res['error'] ?? 'Vozon sync failed.');
            @ftruncate($fp, 0);
            @rewind($fp);
            @fwrite($fp, (string) json_encode(['ts' => time(), 'error' => $errMsg]));
            @fflush($fp);
            return [
                'attempted' => true,
                'success' => !empty($res['success']),
                'new_calls' => (int) ($res['new_calls'] ?? ($res['calls_synced'] ?? 0)),
                'calls_synced' => (int) ($res['calls_synced'] ?? 0),
                'error' => $errMsg,
            ];
        } catch (\Throwable $e) {
            $this->logger->warning('Throttled Vozon sync skipped on error', ['error' => $e->getMessage()]);
            return ['attempted' => true, 'success' => false, 'new_calls' => 0, 'calls_synced' => 0, 'error' => $e->getMessage()];
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Poll Vozon for currently active calls older than $minAgeSeconds before dispatching the next queued call.
     */
    public function refreshActiveCalls(int $limit = 10, int $minAgeSeconds = 15): int
    {
        if (!$this->vozon->isConfigured()) {
            return 0;
        }
        $activeIds = $this->calls->activeProviderCallIdsOlderThan($minAgeSeconds, $limit);
        if ($activeIds === []) {
            return 0;
        }
        $agentsResp = $this->vozon->listAgents(false);
        $agentMap = [];
        if ($agentsResp['success']) {
            foreach ($agentsResp['agents'] as $agent) {
                $agentMap[$agent['id']] = $agent['name'];
            }
        }
        $deptByAgent = $this->departmentAgentMap();
        $refreshed = 0;
        $dropCutoff = Clock::utcAfterSeconds(-90);
        foreach ($activeIds as $activeCallId) {
            $detail = $this->vozon->getCall($activeCallId);
            if ($detail['success'] && !empty($detail['data'])) {
                $this->ingestSingleProviderCall($detail['data'], $agentMap, $deptByAgent);
                $refreshed++;
            } elseif ((int) ($detail['http_code'] ?? 0) === 404) {
                $existing = $this->calls->findByProviderCallId($activeCallId);
                $stamp = (string) ($existing['updated_at'] ?? ($existing['started_at'] ?? ''));
                if ($existing !== null && ($stamp === '' || $stamp <= $dropCutoff)) {
                    $this->db->pdo()->prepare("UPDATE `calls` SET `status` = 'failed', `updated_at` = ? WHERE `id` = ?")
                        ->execute([Clock::utcNow(), (int) $existing['id']]);
                    (new JobRepository($this->db->pdo()))->releaseConcurrencyWaitingJobs(
                        !empty($existing['department_id']) ? (int) $existing['department_id'] : null
                    );
                    $refreshed++;
                }
            }
        }
        return $refreshed;
    }

    /**
     * Fast real-time sync fetching latest Vozon calls (catching up any gap) + refreshing in-progress calls.
     *
     * @return array{success: bool, active_refreshed: int, calls_synced: int, new_calls: int, created_leads: int, updated_leads: int, error?: string}
     */
    public function syncQuickRecent(int $limit = 50, int $detailBudget = 8, int $timeBudgetSeconds = 6): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'new_calls' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => 'Vozon API key not configured.'];
        }
        $startedAt = microtime(true);

        $agentsResp = $this->vozon->listAgents(false);
        if (!$agentsResp['success']) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'new_calls' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => $agentsResp['error']];
        }

        $activeRefreshed = $this->refreshActiveCalls(10, 5);
        $this->bindDiscoveredAgentsToDepartments($agentsResp['agents']);
        $agentMap = [];
        foreach ($agentsResp['agents'] as $agent) {
            $agentMap[$agent['id']] = $agent['name'];
        }

        $callsSynced = 0;
        $createdLeads = 0;
        $updatedLeads = 0;

        $allCalls = [];
        $seenIds = [];
        $maxCatchupPages = 5;
        $hasUnknownAgent = false;
        for ($page = 1; $page <= $maxCatchupPages; $page++) {
            if ($page > 1 && (microtime(true) - $startedAt) >= max(1.0, $timeBudgetSeconds - 1.5)) {
                break;
            }
            $pageRes = $this->vozon->listCalls('', $page, $limit);
            if (!$pageRes['success']) {
                if ($page === 1) {
                    return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'new_calls' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => (string) $pageRes['error']];
                }
                break;
            }
            $pageItems = $pageRes['calls'];
            if ($page === 1 && $pageItems === []) {
                // Fallback for mocks or providers requiring agentId
                foreach ($agentMap as $aid => $aname) {
                    $agRes = $this->vozon->listCalls($aid, 1, $limit);
                    if ($agRes['success'] && !empty($agRes['calls'])) {
                        foreach ($agRes['calls'] as $agItem) {
                            $agItem['_syncAgentId'] = $aid;
                            $agItem['_syncAgentName'] = $aname;
                            $pageItems[] = $agItem;
                        }
                    }
                }
            }
            if ($pageItems === []) {
                break;
            }
            $hitKnownTerminal = false;
            foreach ($pageItems as $item) {
                if (isset($item['call']) && is_array($item['call'])) {
                    $item = $item['call'];
                }
                $cid = (string) ($item['id'] ?? ($item['callId'] ?? ($item['call_id'] ?? ($item['_id'] ?? ''))));
                if ($cid === '' || isset($seenIds[$cid])) {
                    continue;
                }
                $seenIds[$cid] = true;
                $itemAgentObj = isset($item['agent']) && is_array($item['agent']) ? $item['agent'] : [];
                $itemAgentId = trim((string) ($item['_syncAgentId'] ?? ($item['agentId'] ?? ($item['agent_id'] ?? ($itemAgentObj['id'] ?? '')))));
                if ($itemAgentId !== '' && !isset($agentMap[$itemAgentId])) {
                    $hasUnknownAgent = true;
                }
                $allCalls[] = $item;
                $existing = $this->calls->findByProviderCallId($cid);
                if ($existing !== null && CallClassifier::isTerminalStatus((string) ($existing['status'] ?? ''))) {
                    $hitKnownTerminal = true;
                }
            }
            if ($hitKnownTerminal || $page >= (int) ($pageRes['total_pages'] ?? 1)) {
                break;
            }
        }

        if ($hasUnknownAgent) {
            $freshAgents = $this->vozon->listAgents(true);
            if ($freshAgents['success']) {
                $this->bindDiscoveredAgentsToDepartments($freshAgents['agents']);
                $agentMap = [];
                foreach ($freshAgents['agents'] as $agent) {
                    $agentMap[$agent['id']] = $agent['name'];
                }
            }
        }
        $deptByAgent = $this->departmentAgentMap();

        usort($allCalls, static function (array $a, array $b): int {
            $sa = $a['startedAt'] ?? ($a['start_time'] ?? ($a['createdAt'] ?? ''));
            $sb = $b['startedAt'] ?? ($b['start_time'] ?? ($b['createdAt'] ?? ''));
            $ta = $sa !== '' ? (int) strtotime((string) $sa) : 0;
            $tb = $sb !== '' ? (int) strtotime((string) $sb) : 0;
            return $ta <=> $tb;
        });

        $activeIdsMap = array_flip($this->calls->activeProviderCallIds(25));
        $detailFetches = 0;
        for ($idx = count($allCalls) - 1; $idx >= 0; $idx--) {
            if ($detailFetches >= $detailBudget || (microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                break;
            }
            $call = $allCalls[$idx];
            $cid = (string) ($call['id'] ?? ($call['callId'] ?? ($call['call_id'] ?? ($call['_id'] ?? ''))));
            $st = strtolower((string) ($call['status'] ?? ($call['call_status'] ?? '')));
            $dur = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? 0));
            $isActive = CallClassifier::isActiveStatus($st) || isset($activeIdsMap[$cid]);
            $needsEnrich = $cid !== '' && (
                $isActive
                || (($dur > 0 || in_array($st, CallClassifier::TERMINAL_SUCCESS_STATUSES, true))
                    && (CallClassifier::transcriptText($call) === '' || CallClassifier::extractRecordingUrl($call) === ''))
            );
            if (!$needsEnrich) {
                continue;
            }
            $existing = $this->calls->findByProviderCallId($cid);
            if (!$isActive && $existing !== null) {
                $hasRec = !empty($existing['recording_url']);
                $hasTrans = !empty($existing['transcription']);
                if ($hasRec && $hasTrans) {
                    continue;
                }
                if ($dur === 0 && strtolower((string) $existing['status']) === $st) {
                    continue;
                }
                $startedTs = strtotime((string) ($existing['started_at'] ?? '1970-01-01') . ' UTC');
                $updatedTs = strtotime((string) ($existing['updated_at'] ?? '1970-01-01') . ' UTC');
                $callEndTs = $startedTs !== false ? max($updatedTs !== false ? $updatedTs : 0, $startedTs + $dur) : ($updatedTs !== false ? $updatedTs : 0);
                // Re-fetch delayed transcripts/recordings on long calls (e.g. 9-min calls) until 1h after call end.
                if ($updatedTs !== false && strtolower((string) $existing['status']) === $st
                    && ((time() - $updatedTs) < 15 || ($callEndTs > 0 && (time() - $callEndTs) > 3600))
                ) {
                    continue;
                }
            }
            $detail = $this->vozon->getCall($cid);
            $detailFetches++;
            if ($detail['success'] && !empty($detail['data'])) {
                $allCalls[$idx] = array_replace($call, $detail['data']);
            }
        }

        $newCalls = 0;
        foreach ($allCalls as $call) {
            $cid = (string) ($call['id'] ?? ($call['callId'] ?? ($call['call_id'] ?? ($call['_id'] ?? ''))));
            $before = $cid !== '' ? $this->calls->findByProviderCallId($cid) : null;
            $res = $this->ingestSingleProviderCall($call, $agentMap, $deptByAgent);
            $callsSynced++;
            $createdLeads += $res['created'] ? 1 : 0;
            $updatedLeads += $res['updated'] ? 1 : 0;
            if ($before === null) {
                $newCalls++;
            } else {
                $newRec = CallClassifier::extractRecordingUrl($call);
                $newStatus = strtolower((string) ($call['status'] ?? ($call['call_status'] ?? '')));
                $newTranscript = CallClassifier::transcriptText($call);
                $beforeAnalysis = json_decode((string) ($before['analysis_json'] ?? ''), true);
                $beforeStructured = is_array($beforeAnalysis) && is_array($beforeAnalysis['structuredOutput'] ?? null) ? $beforeAnalysis['structuredOutput'] : [];
                $newStructured = is_array($call['structuredOutput'] ?? null) ? $call['structuredOutput'] : [];
                if (($newRec !== '' && empty($before['recording_url'])) || ($newStatus !== '' && strtolower((string) $before['status']) !== $newStatus)
                    || ($newTranscript !== '' && (string) ($before['transcription'] ?? '') !== $newTranscript)
                    || ($newStructured !== [] && $newStructured !== $beforeStructured)) {
                    $newCalls++;
                }
            }
        }

        foreach (array_keys($activeIdsMap) as $activeCallId) {
            if ((microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                break;
            }
            if (isset($seenIds[$activeCallId])) {
                continue;
            }
            $detail = $this->vozon->getCall((string) $activeCallId);
            if ($detail['success'] && !empty($detail['data'])) {
                $before = $this->calls->findByProviderCallId((string) $activeCallId);
                $res = $this->ingestSingleProviderCall($detail['data'], $agentMap, $deptByAgent);
                $after = $this->calls->findByProviderCallId((string) $activeCallId);
                if ($before !== null && $after !== null && ($before['status'] !== $after['status'] || $before['recording_url'] !== $after['recording_url'] || $before['transcription'] !== $after['transcription'])) {
                    $newCalls++;
                }
                $activeRefreshed++;
                $callsSynced++;
                $createdLeads += $res['created'] ? 1 : 0;
                $updatedLeads += $res['updated'] ? 1 : 0;
            }
        }

        $uncertainReconciled = (new JobRepository($this->db->pdo()))->reconcileStaleUncertainJobs(180);

        return [
            'success' => true,
            'active_refreshed' => $activeRefreshed,
            'calls_synced' => $callsSynced,
            'new_calls' => $newCalls,
            'created_leads' => $createdLeads,
            'updated_leads' => $updatedLeads,
            'uncertain_reconciled' => $uncertainReconciled,
        ];
    }

    /**
     * @return array{success: bool, active_refreshed: int, calls_synced: int, created_leads: int, updated_leads: int, error?: string}
     */
    public function syncIncremental(bool $fullHistory = false, int $detailBudget = 15, int $timeBudgetSeconds = 12): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => 'Vozon API key not configured.'];
        }
        $startedAt = microtime(true);

        $agentsResp = $this->vozon->listAgents($fullHistory);
        if (!$agentsResp['success']) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => $agentsResp['error']];
        }

        $this->bindDiscoveredAgentsToDepartments($agentsResp['agents']);
        $agentMap = [];
        foreach ($agentsResp['agents'] as $agent) {
            $agentMap[$agent['id']] = $agent['name'];
        }
        $deptByAgent = $this->departmentAgentMap();

        if (!$fullHistory) {
            $existingCallsCount = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL')->fetchColumn();
            if ($existingCallsCount === 0) {
                $fullHistory = true;
            }
        }

        $activeRefreshed = 0;
        $callsSynced = 0;
        $createdLeads = 0;
        $updatedLeads = 0;

        // 1. Refresh in-progress calls directly
        foreach ($this->calls->activeProviderCallIds(50) as $activeCallId) {
            $detail = $this->vozon->getCall($activeCallId);
            if ($detail['success'] && !empty($detail['data'])) {
                $res = $this->ingestSingleProviderCall($detail['data'], $agentMap, $deptByAgent);
                $activeRefreshed++;
                $callsSynced++;
                $createdLeads += $res['created'] ? 1 : 0;
                $updatedLeads += $res['updated'] ? 1 : 0;
            }
        }

        // 2. Fetch pages across ALL connected agents (and fallback account-wide /calls if needed)
        $maxPages = $fullHistory ? 25 : 3;
        $allCalls = [];
        $seenIds = [];
        foreach ($agentMap as $agentId => $agentName) {
            for ($page = 1; $page <= $maxPages; $page++) {
                $pageRes = $this->vozon->listCalls($agentId, $page, 100);
                if (!$pageRes['success']) {
                    break;
                }
                $hitKnownTerminal = false;
                foreach ($pageRes['calls'] as $item) {
                    if (isset($item['call']) && is_array($item['call'])) {
                        $item = $item['call'];
                    }
                    $cid = (string) ($item['id'] ?? ($item['callId'] ?? ($item['call_id'] ?? ($item['_id'] ?? ''))));
                    $itemAgent = (string) ($item['agentId'] ?? ($item['agent_id'] ?? ($item['assistantId'] ?? (is_array($item['agent'] ?? null) ? ($item['agent']['id'] ?? ($item['agent']['_id'] ?? $agentId)) : $agentId))));
                    if ($cid !== '' && !isset($seenIds[$cid]) && ($itemAgent === $agentId || $itemAgent === '')) {
                        $seenIds[$cid] = true;
                        $item['_syncAgentId'] = $agentId;
                        $item['_syncAgentName'] = $agentName;
                        $allCalls[] = $item;
                        if (!$fullHistory) {
                            $existing = $this->calls->findByProviderCallId($cid);
                            if ($existing !== null && CallClassifier::isTerminalStatus((string) ($existing['status'] ?? ''))) {
                                $hitKnownTerminal = true;
                            }
                        }
                    }
                }
                if ($pageRes['calls'] === [] || $page >= $pageRes['total_pages'] || (!$fullHistory && $hitKnownTerminal)) {
                    break;
                }
            }
        }

        if ($allCalls === []) {
            for ($page = 1; $page <= min($maxPages, 5); $page++) {
                $pageRes = $this->vozon->listCalls('', $page, 100);
                if (!$pageRes['success'] || $pageRes['calls'] === []) {
                    break;
                }
                foreach ($pageRes['calls'] as $item) {
                    if (isset($item['call']) && is_array($item['call'])) {
                        $item = $item['call'];
                    }
                    $cid = (string) ($item['id'] ?? ($item['callId'] ?? ($item['_id'] ?? '')));
                    if ($cid !== '' && !isset($seenIds[$cid])) {
                        $seenIds[$cid] = true;
                        $allCalls[] = $item;
                    }
                }
                if ($page >= $pageRes['total_pages']) {
                    break;
                }
            }
        }

        usort($allCalls, static function (array $a, array $b): int {
            $ta = isset($a['startedAt']) ? (int) strtotime((string) $a['startedAt']) : 0;
            $tb = isset($b['startedAt']) ? (int) strtotime((string) $b['startedAt']) : 0;
            return $ta <=> $tb;
        });

        $detailFetches = 0;
        for ($idx = count($allCalls) - 1; $idx >= 0; $idx--) {
            if ($detailFetches >= $detailBudget || (microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                break;
            }
            $call = $allCalls[$idx];
            $cid = (string) ($call['id'] ?? ($call['callId'] ?? ($call['_id'] ?? '')));
            $st = strtolower((string) ($call['status'] ?? ($call['call_status'] ?? '')));
            $dur = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? 0));
            $needsEnrich = $cid !== ''
                && ($dur > 0 || in_array($st, ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true))
                && (CallClassifier::transcriptText($call) === '' || CallClassifier::extractRecordingUrl($call) === '');
            if (!$needsEnrich) {
                continue;
            }
            $existing = $this->calls->findByProviderCallId($cid);
            if ($existing !== null) {
                $hasStoredRec = !empty($existing['recording_url']);
                $hasStoredTrans = !empty($existing['transcription']);
                if ($hasStoredRec && $hasStoredTrans) {
                    continue;
                }
                $updatedTs = strtotime((string) ($existing['updated_at'] ?? '1970-01-01') . ' UTC');
                $maxAge = ($fullHistory && !$hasStoredTrans) ? 86400 : 3600;
                if ($updatedTs !== false && (time() - $updatedTs) > $maxAge) {
                    // Older already-synced record; avoid wasting detail budget repeatedly
                    continue;
                }
            }
            $detail = $this->vozon->getCall($cid);
            $detailFetches++;
            if ($detail['success'] && !empty($detail['data'])) {
                $allCalls[$idx] = array_replace($call, $detail['data']);
            }
        }

        foreach ($allCalls as $call) {
            $res = $this->ingestSingleProviderCall($call, $agentMap, $deptByAgent);
            $callsSynced++;
            $createdLeads += $res['created'] ? 1 : 0;
            $updatedLeads += $res['updated'] ? 1 : 0;
        }

        $uncertainReconciled = (new JobRepository($this->db->pdo()))->reconcileStaleUncertainJobs($fullHistory ? 30 : 180);

        return [
            'success' => true,
            'active_refreshed' => $activeRefreshed,
            'calls_synced' => $callsSynced,
            'created_leads' => $createdLeads,
            'updated_leads' => $updatedLeads,
            'uncertain_reconciled' => $uncertainReconciled,
        ];
    }

    /**
     * @param array<string, mixed> $call
     * @param array<string, string> $agentMap
     * @param array<string, array<string, mixed>> $deptByAgent
     * @return array{created: bool, updated: bool}
     */
    private function ingestSingleProviderCall(array $call, array $agentMap, array $deptByAgent): array
    {
        $callId = (string) ($call['id'] ?? ($call['callId'] ?? ($call['call_id'] ?? ($call['_id'] ?? ''))));
        if ($callId === '') {
            return ['created' => false, 'updated' => false];
        }

        $existingCall = $this->calls->findByProviderCallId($callId);
        $existingAnalysis = json_decode((string) ($existingCall['analysis_json'] ?? ''), true);
        $existingAnalysis = is_array($existingAnalysis) ? $existingAnalysis : [];
        $agentObj = isset($call['agent']) && is_array($call['agent']) ? $call['agent'] : [];
        $agentId = trim((string) ($call['_syncAgentId'] ?? ($call['agentId'] ?? ($call['agent_id'] ?? ($call['assistantId'] ?? ($agentObj['id'] ?? ($agentObj['_id'] ?? ($existingCall['agent_id'] ?? ''))))))));
        $agentName = trim((string) ($call['_syncAgentName'] ?? ($call['agentName'] ?? ($call['agent_name'] ?? ($agentObj['name'] ?? ($agentMap[$agentId] ?? ($existingCall['agent_name'] ?? $agentId)))))));
        $metadata = isset($call['metadata']) && is_array($call['metadata']) && $call['metadata'] !== []
            ? $call['metadata'] : (is_array($existingAnalysis['metadata'] ?? null) ? $existingAnalysis['metadata'] : []);
        $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) && $call['structuredOutput'] !== []
            ? $call['structuredOutput'] : (is_array($existingAnalysis['structuredOutput'] ?? null) ? $existingAnalysis['structuredOutput'] : []);

        $dept = null;
        if ($existingCall !== null && !empty($existingCall['department_id'])) {
            $dept = $this->departments->findById((int) $existingCall['department_id']);
        }
        $metaDeptName = trim((string) ($metadata['department'] ?? ''));
        if ($dept === null && $metaDeptName !== '') {
            $dept = $this->departments->findByName($metaDeptName);
        }
        if ($dept === null) {
            $dept = $deptByAgent[$agentId] ?? $this->inferDepartmentFromAgentName($agentName);
        }
        $deptId = $dept ? (int) $dept['id'] : null;
        $deptName = $dept ? (string) $dept['name'] : '';

        $status = (string) ($call['status'] ?? ($call['call_status'] ?? ($existingCall['status'] ?? 'unknown')));
        $duration = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? ($existingCall['duration_sec'] ?? 0)));
        $direction = strtolower((string) ($call['direction'] ?? ($existingCall['direction'] ?? 'outbound')));
        $voip = isset($call['voip']) && is_array($call['voip']) ? $call['voip'] : [];
        $fromPhone = (string) ($call['callerNumber'] ?? ($call['from_number'] ?? ($voip['from'] ?? ($existingCall['from_number'] ?? ''))));
        $toPhone = (string) ($call['calledNumber'] ?? ($call['to_number'] ?? ($voip['to'] ?? ($existingCall['to_number'] ?? ''))));
        $rawContactPhone = ($direction === 'inbound' || $direction === 'web') ? $fromPhone : $toPhone;
        if ($rawContactPhone === '') {
            $rawContactPhone = $toPhone !== '' ? $toPhone : $fromPhone;
        }
        $phoneE164 = PhoneNormalizer::toE164($rawContactPhone);

        $transcript = CallClassifier::transcriptText($call);
        $recording = CallClassifier::extractRecordingUrl($call);

        // If leadId in metadata belongs to a phone-matched lead on a shared agent, preserve that lead's department
        $preMetaLeadId = isset($metadata['leadId']) && (int) $metadata['leadId'] > 0 ? (int) $metadata['leadId'] : 0;
        if ($phoneE164 !== null && $preMetaLeadId > 0 && $existingCall === null) {
            $metaLeadRow = $this->leads->findById($preMetaLeadId);
            if ($metaLeadRow !== null && PhoneNormalizer::toE164((string) $metaLeadRow['phone_e164']) === $phoneE164) {
                $metaLeadDept = $this->departments->findById((int) $metaLeadRow['department_id']);
                if ($metaLeadDept !== null) {
                    $dept = $metaLeadDept;
                    $deptId = (int) $dept['id'];
                    $deptName = (string) $dept['name'];
                }
            }
        }

        // Fast no-op exit when this provider call is already persisted with identical data
        if ($existingCall !== null
            && strtolower((string) ($existingCall['status'] ?? '')) === strtolower($status)
            && (int) ($existingCall['duration_sec'] ?? 0) === $duration
            && !self::recordingNeedsUpdate((string) ($existingCall['recording_url'] ?? ''), $recording)
            && ($transcript === '' || (string) ($existingCall['transcription'] ?? '') === $transcript)
            && ($structured === ($existingAnalysis['structuredOutput'] ?? []))
            && (!empty($existingCall['department_id']) || $deptId === null)
            && (!empty($existingCall['lead_id']) || $phoneE164 === null)
        ) {
            return ['created' => false, 'updated' => false];
        }

        $classifierCall = $call;
        $classifierCall['structuredOutput'] = $structured;
        $classifierCall['status'] = $status;
        $classifierCall['durationSeconds'] = $duration;
        $classifierCall['recordingUrl'] = $recording;
        if ($transcript === '' && !empty($existingCall['transcription'])) {
            $classifierCall['transcript'] = (string) $existingCall['transcription'];
        }
        $mappedOutcome = CallClassifier::classify($classifierCall);
        $effectiveTranscript = $transcript !== '' ? $transcript : (string) ($existingCall['transcription'] ?? '');
        $transcriptChanged = $existingCall !== null && $transcript !== ''
            && trim($transcript) !== trim((string) ($existingCall['transcription'] ?? ''));
        $openAi = is_array($existingAnalysis['openai'] ?? null) ? $existingAnalysis['openai'] : null;
        if ($openAi !== null && !$transcriptChanged
            && ($openAi['transcript_hash'] ?? '') === hash('sha256', trim($effectiveTranscript))) {
            $mappedOutcome = (string) ($openAi['outcome'] ?? $mappedOutcome);
        } else {
            $openAi = null;
        }
        $awaitingOpenAi = $this->openAiEnabled
            && $openAi === null
            && (($existingCall['ai_analysis_status'] ?? 'pending') !== 'failed')
            && trim($effectiveTranscript) !== ''
            && in_array(strtolower($status), ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true);
        if ($awaitingOpenAi && $mappedOutcome === 'Interview Interested') {
            // Defer HR Interview routing until OpenAI analyzes the full conversation.
            $mappedOutcome = 'Call Received';
        }
        $detectedInterested = ($mappedOutcome === 'Interview Interested');
        if ($deptName !== '' && !in_array($deptName, ['HR Calling', 'HR Interview'], true) && $mappedOutcome === 'Interview Interested') {
            $mappedOutcome = 'Call Received';
        }

        $sentimentRaw = $call['sentiment'] ?? ($existingAnalysis['sentiment'] ?? 'neutral');
        if (is_array($sentimentRaw)) {
            $sentimentRaw = (string) ($sentimentRaw['label'] ?? 'neutral');
        }
        $sentiment = strtolower((string) $sentimentRaw);
        $comfort = $sentiment === 'positive' ? 'comfortable' : ($sentiment === 'negative' ? 'uncomfortable' : 'not_assessed');

        $analysisData = [
            'comfort' => $comfort,
            'sentiment' => $sentiment,
            'reason' => 'Evaluated from Vozon call outcome and transcript.',
            'evidence' => $transcript,
            'agentId' => $agentId,
            'agentName' => $agentName,
            'endReason' => $call['endReason'] ?? ($existingAnalysis['endReason'] ?? null),
            'structuredOutput' => $structured,
            'outcome' => $mappedOutcome,
            'metadata' => $metadata,
        ];
        if ($openAi !== null) {
            $analysisData['openai'] = $openAi;
            $analysisData['summary'] = (string) ($openAi['summary'] ?? '');
        }
        $analysisJson = json_encode($analysisData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $rawStarted = $call['startedAt'] ?? ($call['start_time'] ?? ($call['createdAt'] ?? null));
        $startedUtc = $rawStarted !== null && trim((string) $rawStarted) !== ''
            ? Clock::parseProviderIsoToUtc((string) $rawStarted)
            : (string) ($existingCall['started_at'] ?? Clock::utcNow());
        $campaignId = isset($metadata['campaignId']) && (int) $metadata['campaignId'] > 0
            ? (int) $metadata['campaignId']
            : (!empty($existingCall['campaign_id']) ? (int) $existingCall['campaign_id'] : null);

        $contactName = CallClassifier::findContactName($call);
        if ($contactName === '') {
            $contactName = CallClassifier::transcriptContactName($effectiveTranscript);
        }

        $created = false;
        $updated = false;
        $leadId = null;

        if ($phoneE164 !== null) {
            if ($existingCall === null && $deptName !== '') {
                if (strcasecmp($deptName, 'Sales') === 0) {
                    $resetStmt = $this->db->pdo()->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'sales_reset_after_utc' LIMIT 1");
                    $salesResetAfter = $resetStmt ? trim((string) ($resetStmt->fetchColumn() ?: '')) : '';
                    if ($salesResetAfter !== '' && $startedUtc < $salesResetAfter) {
                        return ['created' => false, 'updated' => false];
                    }
                } elseif (strcasecmp($deptName, 'Parcel') === 0) {
                    $pResetStmt = $this->db->pdo()->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'parcel_reset_after_utc' LIMIT 1");
                    $parcelResetAfter = $pResetStmt ? trim((string) ($pResetStmt->fetchColumn() ?: '')) : '';
                    if ($parcelResetAfter !== '' && $startedUtc < $parcelResetAfter) {
                        return ['created' => false, 'updated' => false];
                    }
                }
            }

            $metaLeadId = isset($metadata['leadId']) && (int) $metadata['leadId'] > 0
                ? (int) $metadata['leadId']
                : (int) ($existingCall['lead_id'] ?? 0);
            $matchedByMeta = false;
            $existingLead = $metaLeadId > 0 ? $this->leads->findById($metaLeadId) : null;
            if ($existingLead !== null) {
                $matchedByMeta = true;
            }
            // A stale provider lead ID must never attach a call to another number.
            if ($existingLead !== null
                && PhoneNormalizer::toE164((string) $existingLead['phone_e164']) !== $phoneE164) {
                $existingLead = null;
                $matchedByMeta = false;
            }
            $hasExplicitMetaDept = trim((string) ($metadata['department'] ?? '')) !== '';
            if ($existingLead !== null && $deptId !== null && (int) $existingLead['department_id'] !== $deptId) {
                $existingLeadDeptName = (string) ($existingLead['department_name'] ?? '');
                if ($existingLeadDeptName === '') {
                    $existingLeadDeptRow = $this->departments->findById((int) $existingLead['department_id']);
                    $existingLeadDeptName = (string) ($existingLeadDeptRow['name'] ?? '');
                }
                if (SharedAgentGroups::arePeers((string) $deptName, $existingLeadDeptName)) {
                    if (!$hasExplicitMetaDept && $existingLeadDeptName !== ''
                        && (SharedAgentGroups::isSalesSharedMember((string) $deptName)
                            || SharedAgentGroups::isFeedbackOrRto((string) $deptName))) {
                        $deptId = (int) $existingLead['department_id'];
                        $deptName = $existingLeadDeptName;
                    }
                } else {
                    $existingLead = null;
                    $matchedByMeta = false;
                }
            }
            if ($existingLead === null) {
                if ($deptId !== null) {
                    $searchDepts = [$deptId];
                    foreach (SharedAgentGroups::peerNames((string) $deptName) as $peerDeptName) {
                        $peerDept = $this->departments->findByName($peerDeptName);
                        if ($peerDept !== null) {
                            $searchDepts[] = (int) $peerDept['id'];
                        }
                    }
                    $existingLead = $this->leads->findByPhoneInDepartments($phoneE164, $searchDepts);
                    if ($existingLead !== null && !$hasExplicitMetaDept) {
                        $matchedDeptName = (string) ($existingLead['department_name'] ?? '');
                        if ($matchedDeptName === '') {
                            $matchedDeptRow = $this->departments->findById((int) $existingLead['department_id']);
                            $matchedDeptName = (string) ($matchedDeptRow['name'] ?? '');
                        }
                        if ($matchedDeptName !== ''
                            && SharedAgentGroups::arePeers((string) $deptName, $matchedDeptName)
                            && (SharedAgentGroups::isSalesSharedMember((string) $deptName)
                                || SharedAgentGroups::isFeedbackOrRto((string) $deptName))) {
                            $deptId = (int) $existingLead['department_id'];
                            $deptName = $matchedDeptName;
                        }
                    }
                } else {
                    $existingLead = $this->leads->findByPhoneAndOptionalDepartment($phoneE164, null);
                }
            }

            $notes = 'Synced from Vozon (' . $agentName . '); outcome: ' . $status . '.';
            $now = Clock::utcNow();

            if ($existingLead !== null) {
                $leadId = (int) $existingLead['id'];
                $existingDeptId = (int) $existingLead['department_id'];
                if ($deptId === null) {
                    $deptId = $existingDeptId;
                }
                $existingDept = $this->departments->findById($existingDeptId);
                $existingDeptName = $existingDept ? (string) $existingDept['name'] : '';

                // Never attach an older Vozon call onto a newer Parcel order created after that call ran.
                if ($existingCall === null && !$matchedByMeta && strcasecmp($existingDeptName, 'Parcel') === 0) {
                    $pResetStmt2 = $this->db->pdo()->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'parcel_reset_after_utc' LIMIT 1");
                    $parcelResetAfter2 = $pResetStmt2 ? trim((string) ($pResetStmt2->fetchColumn() ?: '')) : '';
                    if ($parcelResetAfter2 !== '' && $startedUtc < $parcelResetAfter2) {
                        return ['created' => false, 'updated' => false];
                    }
                    $startedTs = strtotime($startedUtc);
                    $leadCreatedTs = strtotime((string) ($existingLead['created_at'] ?? ''));
                    if ($startedTs !== false && $leadCreatedTs !== false && $startedTs < ($leadCreatedTs - 60)) {
                        return ['created' => false, 'updated' => false];
                    }
                }

                $existingName = trim((string) $existingLead['name']);
                $isPlaceholder = CallClassifier::validContactName($existingName) === '';
                $finalName = $isPlaceholder ? ($contactName !== '' ? $contactName : 'Name unavailable') : $existingName;

                // Never let an older call overwrite a newer call's status/recording on the lead.
                $shouldUpdateLeadCall = true;
                $prevLeadCallId = (string) ($existingLead['vozon_call_id'] ?? '');
                if ($prevLeadCallId !== '' && $prevLeadCallId !== $callId) {
                    $prevCallRow = $this->calls->findByProviderCallId($prevLeadCallId);
                    if ($prevCallRow !== null && !empty($prevCallRow['started_at']) && (string) $prevCallRow['started_at'] > $startedUtc) {
                        $shouldUpdateLeadCall = false;
                    }
                }

                if ($shouldUpdateLeadCall) {
                    // IMPORTANT: Preserve original lead source attribution! Never overwrite source with 'Other Data'.
                    $shouldSyncStage = $existingDeptName === 'HR Calling';
                    $existingStage = (string) $existingLead['department_stage'];
                    $newStage = $shouldSyncStage ? $mappedOutcome : $existingStage;
                    if (in_array($existingDeptName, ['Sales', 'Final Customer Sales', 'Field Payment', 'B2B Order'], true)
                        && !$awaitingOpenAi
                        && in_array($existingStage, ['', 'Sales Customer', 'Failed Payment', 'Pending Call', 'On the Way', 'Old', 'Not Received', 'Call Failed', 'Call Received'], true)) {
                        if ($mappedOutcome === 'Not Interested') {
                            $newStage = 'Not Interested';
                        } elseif ($mappedOutcome === 'Wrong Number') {
                            $newStage = 'Wrong Number';
                        } elseif ($detectedInterested) {
                            $newStage = 'Interested';
                        }
                    }
                    if ($existingDeptName === 'Feedback' && $deptId === $existingDeptId) {
                        $newStage = \LeadOps\Domain\Department\OrderWorkflow::feedbackStage($structured) ?? $newStage;
                    }
                    if ($existingDeptName === 'Parcel' && !$awaitingOpenAi) {
                        $parcelStatusRaw = strtoupper(trim((string) ($structured['parcel_call_status'] ?? '')));
                        $mappedParcel = match ($parcelStatusRaw) {
                            'ALL DONE NO ANY PROBLEM', 'ALL DONE' => 'All Done',
                            'OTHER PROBLEM', 'CALL_RECEIVED', 'CALL RECEIVED' => 'Other Problem',
                            'ORDER CANCEL', 'ORDER CANCELLED' => 'Order Cancelled',
                            'DELIVERY DONE', 'DELIVERED' => 'Delivered',
                            default => '',
                        };
                        if ($mappedParcel !== '') {
                            $newStage = $mappedParcel;
                        } elseif (in_array($mappedOutcome, ['Call Received', 'Not Interested'], true)
                            && in_array($existingStage, ['', 'On the Way', 'Hold', 'Location Changed', 'Pending Call', 'Call Received'], true)) {
                            $newStage = 'Other Problem';
                        }
                    }
                    $callSummary = isset($structured['summary']) && is_string($structured['summary']) ? $structured['summary'] : $notes;

                    $stmt = $this->db->pdo()->prepare(
                        'UPDATE `leads`
                         SET `name` = ?, `vozon_call_id` = ?, `recording_url` = ?, `transcript` = ?, `call_duration` = ?,
                             `call_status` = ?, `department_stage` = ?, `ai_notes` = ?, `interest_summary` = ?, `updated_at` = ?
                         WHERE `id` = ?'
                    );
                    $stmt->execute([
                        $finalName,
                        $callId,
                        $recording !== '' ? $recording : ($existingLead['recording_url'] ?? null),
                        $transcript !== '' ? $transcript : ($existingLead['transcript'] ?? null),
                        $duration > 0 ? $duration : (int) $existingLead['call_duration'],
                        $mappedOutcome,
                        $newStage,
                        $notes,
                        $callSummary,
                        $now,
                        $leadId,
                    ]);
                    $updated = true;

                    if (!$awaitingOpenAi && $mappedOutcome === 'Interview Interested' && $existingDeptName === 'HR Calling') {
                        $this->routeToHrInterview($leadId);
                    } elseif (!$awaitingOpenAi && in_array($existingDeptName, ['Sales', 'Field Payment'], true) && $newStage === 'Interested') {
                        (new OrderAutomationService($this->db->pdo(), $this->leads, $this->departments, new JobRepository($this->db->pdo())))->routeInterestedToFinalCustomerSales($leadId, true);
                    }
                } elseif ($isPlaceholder && $contactName !== '') {
                    $this->db->pdo()->prepare('UPDATE `leads` SET `name` = ?, `updated_at` = ? WHERE `id` = ?')
                        ->execute([$contactName, $now, $leadId]);
                }
            } elseif ($deptId !== null) {
                if (strcasecmp($deptName, 'Sales') === 0) {
                    $resetStmt = $this->db->pdo()->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'sales_reset_after_utc' LIMIT 1");
                    $salesResetAfter = $resetStmt ? trim((string) ($resetStmt->fetchColumn() ?: '')) : '';
                    if ($salesResetAfter !== '' && $startedUtc < $salesResetAfter) {
                        return ['created' => false, 'updated' => false];
                    }
                    $salesDept = is_array($dept) ? $dept : ($this->departments->findById($deptId) ?? []);
                    $salesStart = trim((string) ($salesDept['calling_start'] ?? '19:00')) ?: '19:00';
                    $salesEnd = trim((string) ($salesDept['calling_end'] ?? '09:00')) ?: '09:00';
                    if (!Clock::isWithinWindowHm(Clock::formatUtcToIst($startedUtc, 'H:i'), $salesStart, $salesEnd)) {
                        return ['created' => false, 'updated' => false];
                    }
                } elseif (strcasecmp($deptName, 'Parcel') === 0) {
                    $pResetStmt = $this->db->pdo()->query("SELECT `setting_value` FROM `system_settings` WHERE `setting_key` = 'parcel_reset_after_utc' LIMIT 1");
                    $parcelResetAfter = $pResetStmt ? trim((string) ($pResetStmt->fetchColumn() ?: '')) : '';
                    if ($parcelResetAfter !== '' && $startedUtc < $parcelResetAfter) {
                        return ['created' => false, 'updated' => false];
                    }
                }
                $displayName = $contactName !== '' ? $contactName : 'Name unavailable';
                $rawMetaSource = trim((string) ($metadata['source'] ?? ''));
                $leadSource = ($rawMetaSource === '' || strcasecmp($rawMetaSource, 'ai_voice_platform') === 0)
                    ? SourceCatalog::SOURCE_OTHER
                    : SourceCatalog::normalize($rawMetaSource);
                $leadId = $this->leads->create([
                    'department_id' => $deptId,
                    'source' => $leadSource,
                    'name' => $displayName,
                    'phone_raw' => $rawContactPhone,
                    'phone_e164' => $phoneE164,
                    'call_status' => $mappedOutcome,
                    'department_stage' => $deptName === 'HR Calling' ? $mappedOutcome : StageCatalog::initialStageFor($deptName),
                    'call_duration' => $duration,
                    'ai_notes' => $notes,
                    'interest_summary' => $notes,
                    'vozon_call_id' => $callId,
                    'recording_url' => $recording !== '' ? $recording : null,
                    'transcript' => $transcript !== '' ? $transcript : null,
                ]);
                $this->leads->recordOrigin($leadId, 'vozon', 'vozon:call:' . $callId);
                $created = true;

                if (!$awaitingOpenAi && $mappedOutcome === 'Interview Interested' && $deptName === 'HR Calling') {
                    $this->routeToHrInterview($leadId);
                }
            }
        }

        $localCallId = $this->calls->upsertByProviderCallId([
            'provider_call_id' => $callId,
            'lead_id' => $leadId,
            'department_id' => $deptId,
            'campaign_id' => $campaignId,
            'agent_id' => $agentId,
            'agent_name' => $agentName,
            'from_number' => $fromPhone,
            'to_number' => $toPhone,
            'direction' => $direction,
            'status' => $status,
            'duration_sec' => $duration,
            'recording_url' => $recording !== '' ? $recording : null,
            'transcription' => $transcript !== '' ? $transcript : null,
            'analysis_json' => $analysisJson,
            'started_at' => $startedUtc,
        ]);
        if ($transcriptChanged) {
            $this->db->pdo()->prepare(
                "UPDATE `calls` SET `ai_analysis_status` = 'pending', `ai_analysis_hash` = NULL,
                 `ai_analysis_attempts` = 0, `ai_analysis_locked_until` = NULL, `ai_analysis_error` = NULL WHERE `id` = ?"
            )->execute([$localCallId]);
        }

        if ($leadId !== null && $callId !== '') {
            $jobRepo = new JobRepository($this->db->pdo());
            $jobRepo->resolveUncertainByCall($leadId, $callId, $startedUtc);
            if (CallClassifier::isTerminalStatus($status)) {
                $jobRepo->releaseConcurrencyWaitingJobs($deptId);
            }
        } elseif (CallClassifier::isTerminalStatus($status)) {
            (new JobRepository($this->db->pdo()))->releaseConcurrencyWaitingJobs($deptId);
        }

        if ($campaignId !== null && $leadId !== null) {
            $terminal = in_array(strtolower($status), CallClassifier::TERMINAL_SUCCESS_STATUSES, true);
            $failed = in_array(strtolower($status), CallClassifier::TERMINAL_FAILURE_STATUSES, true);
            if ($terminal || $failed) {
                $ccStatus = $terminal ? 'completed' : 'failed';
                $this->db->pdo()->prepare(
                    'UPDATE `campaign_contacts` SET `status` = ?, `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ?'
                )->execute([$ccStatus, Clock::utcNow(), $campaignId, $leadId]);
                $this->campaigns->refreshAggregates($campaignId);
            }
        }

        if ($leadId !== null && CallClassifier::isTerminalStatus($status)) {
            $chkLog = $this->db->pdo()->prepare('SELECT `id` FROM `call_logs` WHERE `provider_call_id` = ? LIMIT 1');
            $chkLog->execute([$callId]);
            $existingLogId = $chkLog->fetchColumn();
            if ($existingLogId) {
                $this->db->pdo()->prepare(
                    'UPDATE `call_logs` SET `lead_id` = ?, `call_id` = ?, `duration_sec` = ?, `status_assigned` = ?,
                     `recording_url` = ?, `transcript` = ?, `called_at` = ? WHERE `id` = ?'
                )->execute([$leadId, $localCallId, $duration, $mappedOutcome,
                    $recording !== '' ? $recording : null, $transcript !== '' ? $transcript : null, $startedUtc, (int) $existingLogId]);
            } else {
                $this->db->pdo()->prepare(
                    'INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `recording_url`, `transcript`, `called_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$leadId, $localCallId, $callId, $duration, $mappedOutcome, $recording !== '' ? $recording : null, $transcript !== '' ? $transcript : null, $startedUtc]);
            }
        }

        if ($leadId !== null && $campaignId === null && CallClassifier::isTerminalStatus($status)
            && in_array($mappedOutcome, ['Not Received', 'Call Failed'], true)) {
            $this->scheduleAutomaticRetryIfEligible($leadId, $deptId, $callId, $startedUtc);
        }

        if ($leadId !== null && $mappedOutcome === 'Interview Interested') {
            $slot = ScheduleEvidence::fromProvider($structured);
            if ($slot !== null) {
                $this->interviews->scheduleFromEvidence(
                    $leadId, $slot['date'], $slot['time'], 'Agreed interview slot from saved Vozon call ' . $callId . '.'
                );
            }
        }

        if ($this->crmWebhookEnabled && $this->crmWebhooks !== null && $leadId !== null
            && CallClassifier::isTerminalStatus($status)
        ) {
            $lead = $this->leads->findById($leadId);
            if ($lead !== null && !empty($lead['api_key_id']) && !empty($lead['external_id'])) {
                $eventKey = 'call-result:' . hash('sha256', $callId . '|' . $mappedOutcome);
                $this->crmWebhooks->enqueue($eventKey, [
                    'event' => 'lead.call_result.updated',
                    'external_id' => (string) $lead['external_id'],
                    'leadops_lead_id' => $leadId,
                    'department' => (string) ($lead['department_name'] ?? $deptName),
                    'source' => (string) $lead['source'],
                    'call_status' => $mappedOutcome,
                    'department_stage' => (string) $lead['department_stage'],
                    'provider_call_id' => $callId,
                    'call_duration_seconds' => $duration,
                    'updated_at' => Clock::utcNow(),
                ]);
            }
        }

        return ['created' => $created, 'updated' => $updated];
    }

    private function scheduleAutomaticRetryIfEligible(int $leadId, ?int $deptId, string $providerCallId, string $startedUtc): void
    {
        if ($deptId === null || $deptId <= 0) {
            return;
        }
        // Never back-schedule retries for historical calls synced from days ago.
        if ($startedUtc !== '' && $startedUtc < Clock::utcAfterSeconds(-86400)) {
            return;
        }
        $lead = $this->leads->findById($leadId);
        $dept = $this->departments->findById($deptId);
        if ($lead === null || $dept === null || (int) ($lead['department_id'] ?? 0) !== $deptId) {
            return;
        }
        $effectiveAgent = trim((string) ($dept['vozon_agent_id'] ?? ''));
        if ($effectiveAgent === ''
            || SharedAgentGroups::isFinalCustomerSales((string) $dept['name'])
            || SharedAgentGroups::isFeedbackOrRto((string) $dept['name'])) {
            $deptAgentMap = [];
            foreach ($this->departments->allEnabledWithCounts() as $dRow) {
                $deptAgentMap[(string) $dRow['name']] = trim((string) ($dRow['vozon_agent_id'] ?? ''));
            }
            $sharedAgent = SharedAgentGroups::configuredAgentFallback((string) $dept['name'], $deptAgentMap);
            if ($sharedAgent !== '') {
                $effectiveAgent = $sharedAgent;
            }
        }
        if ((int) ($lead['do_not_call'] ?? 0) === 1 || (int) ($dept['auto_call_enabled'] ?? 0) !== 1 || $effectiveAgent === '') {
            return;
        }
        $maxRetries = max(0, (int) ($dept['auto_retry_attempts'] ?? 1));
        if ($maxRetries <= 0) {
            return;
        }
        if (in_array((string) ($lead['call_status'] ?? ''), ['Call Received', 'Interview Interested', 'Not Interested', 'Wrong Number'], true)) {
            return;
        }
        $fields = json_decode((string) ($lead['custom_fields_json'] ?? '{}'), true);
        $fields = is_array($fields) ? $fields : [];
        if (($fields['automation_enabled'] ?? true) === false) {
            return;
        }
        $plan = \LeadOps\Domain\Department\OrderWorkflow::callPlan((string) $dept['name'], $fields, (string) ($lead['department_stage'] ?? ''));
        if (!$plan['eligible']) {
            return;
        }
        // Only auto-retry leads that entered the automatic dialing pipeline and already completed an accepted call attempt.
        $hasAutoJob = $this->db->pdo()->prepare("SELECT 1 FROM `outbound_call_jobs` WHERE `lead_id` = ? AND `campaign_id` IS NULL AND `status` = 'accepted' LIMIT 1");
        $hasAutoJob->execute([$leadId]);
        if ($hasAutoJob->fetchColumn() === false) {
            return;
        }
        $activeRetry = $this->db->pdo()->prepare("SELECT 1 FROM `outbound_call_jobs` WHERE `lead_id` = ? AND `campaign_id` IS NULL AND `status` IN ('queued', 'sending') LIMIT 1");
        $activeRetry->execute([$leadId]);
        if ($activeRetry->fetchColumn() !== false) {
            return;
        }
        $usedStmt = $this->db->pdo()->prepare("SELECT COUNT(*) FROM `outbound_call_jobs` WHERE `lead_id` = ? AND `campaign_id` IS NULL AND `trigger_type` = 'auto_retry'");
        $usedStmt->execute([$leadId]);
        if ((int) $usedStmt->fetchColumn() >= $maxRetries) {
            return;
        }

        $delayMinutes = max(1, (int) ($dept['auto_retry_delay_minutes'] ?? 60));
        $idemKey = 'auto_retry:' . $leadId . ':' . $providerCallId;
        $chk = $this->db->pdo()->prepare('SELECT `id` FROM `outbound_call_jobs` WHERE `idempotency_key` = ? LIMIT 1');
        $chk->execute([$idemKey]);
        if ($chk->fetchColumn() !== false) {
            return;
        }
        $now = Clock::utcNow();
        $runAfter = Clock::utcAfterSeconds($delayMinutes * 60);
        try {
            $ins = $this->db->pdo()->prepare(
                "INSERT INTO `outbound_call_jobs` (`lead_id`, `department_id`, `campaign_id`, `idempotency_key`, `trigger_type`, `status`, `attempts`, `max_attempts`, `run_after`, `created_at`, `updated_at`)
                 VALUES (?, ?, NULL, ?, 'auto_retry', 'queued', 0, 1, ?, ?, ?)"
            );
            $ins->execute([$leadId, $deptId, $idemKey, $runAfter, $now, $now]);
        } catch (\Throwable $e) {
            // Ignore duplicate retry key race
        }
    }

    private function routeToHrInterview(int $leadId): void
    {
        $hrInt = $this->departments->findByName('HR Interview');
        if ($hrInt !== null) {
            $this->db->pdo()->prepare(
                "UPDATE `leads` SET `department_id` = ?, `department_stage` = 'Interview Pending', `updated_at` = ? WHERE `id` = ?"
            )->execute([(int) $hrInt['id'], Clock::utcNow(), $leadId]);
        }
        $this->interviews->ensureForLead($leadId, 'Pending Scheduling');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function departmentAgentMap(): array
    {
        $priority = [
            'HR Calling' => 10,
            'Sales' => 10,
            'Parcel' => 10,
            'HR Interview' => 5,
            'Field Payment' => 5,
            'Final Customer Sales' => 4,
            'B2B Order' => 4,
            'RTO' => 3,
            'Feedback' => 3,
        ];
        $map = [];
        $scores = [];
        foreach ($this->departments->allEnabledWithCounts() as $dept) {
            $aid = trim((string) ($dept['vozon_agent_id'] ?? ''));
            if ($aid === '') {
                continue;
            }
            $score = $priority[(string) ($dept['name'] ?? '')] ?? 1;
            if (!isset($map[$aid]) || $score > ($scores[$aid] ?? 0)) {
                $map[$aid] = $dept;
                $scores[$aid] = $score;
            }
        }
        return $map;
    }

    /**
     * Fetch latest details for one Vozon call and persist transcript, recording, and outcome.
     *
     * @return array<string, mixed>|null
     */
    public function refreshSingleCallById(string $providerCallId): ?array
    {
        if (!$this->vozon->isConfigured() || trim($providerCallId) === '') {
            return null;
        }
        $detail = $this->vozon->getCall($providerCallId);
        if (!$detail['success'] || empty($detail['data'])) {
            return $this->calls->findByProviderCallId($providerCallId);
        }
        $agentsResp = $this->vozon->listAgents();
        $agentMap = [];
        if ($agentsResp['success']) {
            $this->bindDiscoveredAgentsToDepartments($agentsResp['agents']);
            foreach ($agentsResp['agents'] as $a) {
                $agentMap[$a['id']] = $a['name'];
            }
        }
        $deptByAgent = $this->departmentAgentMap();
        $this->ingestSingleProviderCall($detail['data'], $agentMap, $deptByAgent);
        return $this->calls->findByProviderCallId($providerCallId);
    }

    /**
     * Bind live Vozon agents (e.g. HR/HBO -> HR Calling, Parcel -> Parcel) when unassigned or stale.
     *
     * @param list<array{id: string, name: string, status: string, phone?: string}> $agents
     */
    public function bindDiscoveredAgentsToDepartments(array $agents): void
    {
        if ($agents === []) {
            return;
        }
        $liveIds = [];
        $agentById = [];
        $sortFn = static function (array $a, array $b): int {
            $aLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($a['status'] ?? '')) ? 0 : 1;
            $bLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($b['status'] ?? '')) ? 0 : 1;
            if ($aLive !== $bLive) {
                return $aLive <=> $bLive;
            }
            $aHasPhone = trim((string) ($a['phone'] ?? '')) !== '' ? 0 : 1;
            $bHasPhone = trim((string) ($b['phone'] ?? '')) !== '' ? 0 : 1;
            return $aHasPhone <=> $bHasPhone;
        };
        $sortedAgents = $agents;
        usort($sortedAgents, $sortFn);
        foreach ($sortedAgents as $agent) {
            $id = (string) $agent['id'];
            $liveIds[$id] = true;
            $agentById[$id] = $agent;
        }
        $allDepts = $this->departments->allEnabledWithCounts();
        $byName = [];
        $boundAgentIds = [];
        foreach ($allDepts as $dept) {
            $byName[(string) $dept['name']] = $dept;
            $curId = trim((string) ($dept['vozon_agent_id'] ?? ''));
            if ($curId !== '' && isset($liveIds[$curId])) {
                $boundAgentIds[$curId] = true;
            }
        }
        foreach ($sortedAgents as $agent) {
            $aid = trim((string) ($agent['id'] ?? ''));
            $aname = trim((string) ($agent['name'] ?? ''));
            if ($aid === '' || isset($boundAgentIds[$aid])) {
                continue;
            }
            $isUsable = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($agent['status'] ?? ''));
            $hasPhone = trim((string) ($agent['phone'] ?? '')) !== '';
            $targetDeptName = SharedAgentGroups::isCombinedFeedbackRtoAgentName($aname)
                ? 'Feedback'
                : $this->inferDepartmentNameFromAgentName($aname);
            if ($targetDeptName === '') {
                continue;
            }
            $deptRow = $byName[$targetDeptName] ?? null;
            if ($deptRow === null) {
                continue;
            }
            $curAgent = trim((string) ($deptRow['vozon_agent_id'] ?? ''));
            $curAgentObj = $curAgent !== '' ? ($agentById[$curAgent] ?? null) : null;
            $curHasPhone = $curAgentObj !== null && trim((string) ($curAgentObj['phone'] ?? '')) !== '';
            $explicitRoute = SharedAgentGroups::isCombinedFeedbackRtoAgentName($aname)
                ? 'Feedback'
                : match (strtolower($aname)) {
                    'ai hr calling', 'ai hr calling/interview' => 'HR Calling',
                    'hr interview calling' => 'HR Interview',
                    'parcel on the wey', 'parcel on the way', 'parcel on wey/hold', 'parcel on the wey/hold' => 'Parcel',
                    'sales +order failed', 'sales +failed payment', 'sales customer', 'sales/failed payment' => 'Sales',
                    'final customer sales', 'final customer' => 'Final Customer Sales',
                    default => '',
                };
            $shouldUpgradeWithPhone = $isUsable && $hasPhone && !$curHasPhone
                && in_array($targetDeptName, ['HR Calling', 'HR Interview', 'Parcel', 'Sales', 'Accounts', 'Field Payment', 'Feedback', 'Complaints', 'RTO'], true);
            $shouldUpgradeHrInterview = $targetDeptName === 'HR Interview' && $isUsable && !$curHasPhone && stripos($aname, 'interview') !== false
                && ($curAgentObj === null || stripos((string) ($curAgentObj['name'] ?? ''), 'interview') === false);
            $allowExplicitOverride = $isUsable && $explicitRoute === $targetDeptName && $curAgent !== $aid && (!$curHasPhone || $hasPhone);
            if ($curAgent === '' || !isset($liveIds[$curAgent]) || $shouldUpgradeWithPhone || $shouldUpgradeHrInterview || $allowExplicitOverride) {
                $this->departments->updateSettings(
                    (int) $deptRow['id'],
                    (string) $deptRow['calling_start'],
                    (string) $deptRow['calling_end'],
                    $aid,
                    (int) $deptRow['auto_call_enabled'] === 1
                );
                if ($curAgent !== '') {
                    unset($boundAgentIds[$curAgent]);
                }
                $boundAgentIds[$aid] = true;
                $byName[$targetDeptName]['vozon_agent_id'] = $aid;
            }
        }
        $this->syncSharedDepartmentAgentBindings($byName, $agentById, $liveIds);
    }

    /**
     * Keep shared agent groups unified onto one active phone-connected Vozon agent:
     * - Sales + Field Payment + Final Customer Sales
     * - Feedback (Feedback & Complaints) + Complaints + RTO
     *
     * @param array<string, array<string, mixed>> $byName
     * @param array<string, array<string, mixed>> $agentById
     * @param array<string, bool> $liveIds
     */
    private function syncSharedDepartmentAgentBindings(array $byName, array $agentById, array $liveIds): void
    {
        $isLiveAgent = static fn (string $aid): bool => $aid !== ''
            && isset($liveIds[$aid], $agentById[$aid])
            && \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($agentById[$aid]['status'] ?? ''));
        $isPhoneLive = static fn (string $aid): bool => $isLiveAgent($aid)
            && trim((string) ($agentById[$aid]['phone'] ?? '')) !== '';

        $salesSharedId = '';
        foreach (['Sales', 'Field Payment'] as $m) {
            $cand = trim((string) ($byName[$m]['vozon_agent_id'] ?? ''));
            if ($isPhoneLive($cand)) {
                $salesSharedId = $cand;
                break;
            }
        }
        if ($salesSharedId === '') {
            foreach ($agentById as $aid => $ag) {
                $aid = (string) $aid;
                if ($isPhoneLive($aid) && stripos((string) ($ag['name'] ?? ''), 'sales') !== false) {
                    $salesSharedId = $aid;
                    break;
                }
            }
        }
        if ($salesSharedId === '') {
            foreach (['Sales', 'Field Payment'] as $m) {
                $cand = trim((string) ($byName[$m]['vozon_agent_id'] ?? ''));
                if ($isLiveAgent($cand)) {
                    $salesSharedId = $cand;
                    break;
                }
            }
        }
        if ($salesSharedId !== '') {
            foreach (SharedAgentGroups::SALES_GROUP as $memberName) {
                $row = $byName[$memberName] ?? null;
                if ($row === null) {
                    continue;
                }
                $cur = trim((string) ($row['vozon_agent_id'] ?? ''));
                $mustAlign = SharedAgentGroups::isFinalCustomerSales($memberName)
                    ? ($cur !== $salesSharedId)
                    : ($cur === '' || !$isLiveAgent($cur) || ($isPhoneLive($salesSharedId) && !$isPhoneLive($cur)));
                if ($mustAlign && $cur !== $salesSharedId) {
                    $this->departments->updateSettings(
                        (int) $row['id'],
                        (string) $row['calling_start'],
                        (string) $row['calling_end'],
                        $salesSharedId,
                        (int) $row['auto_call_enabled'] === 1
                    );
                }
            }
        }

        $fbRtoSharedId = '';
        foreach ($agentById as $aid => $ag) {
            $aid = (string) $aid;
            if ($isPhoneLive($aid) && SharedAgentGroups::isCombinedFeedbackRtoAgentName((string) ($ag['name'] ?? ''))) {
                $fbRtoSharedId = $aid;
                break;
            }
        }
        if ($fbRtoSharedId === '') {
            foreach (SharedAgentGroups::FEEDBACK_RTO_GROUP as $m) {
                $cand = trim((string) ($byName[$m]['vozon_agent_id'] ?? ''));
                if ($isPhoneLive($cand)) {
                    $fbRtoSharedId = $cand;
                    break;
                }
            }
        }
        if ($fbRtoSharedId === '') {
            foreach ($agentById as $aid => $ag) {
                $aid = (string) $aid;
                if ($isPhoneLive($aid) && SharedAgentGroups::agentMatchesFeedbackRto((string) ($ag['name'] ?? ''))) {
                    $fbRtoSharedId = $aid;
                    break;
                }
            }
        }
        if ($fbRtoSharedId === '') {
            foreach (SharedAgentGroups::FEEDBACK_RTO_GROUP as $m) {
                $cand = trim((string) ($byName[$m]['vozon_agent_id'] ?? ''));
                if ($isLiveAgent($cand)) {
                    $fbRtoSharedId = $cand;
                    break;
                }
            }
        }
        if ($fbRtoSharedId !== '') {
            foreach (SharedAgentGroups::FEEDBACK_RTO_GROUP as $memberName) {
                $row = $byName[$memberName] ?? null;
                if ($row === null) {
                    continue;
                }
                $cur = trim((string) ($row['vozon_agent_id'] ?? ''));
                if ($cur !== $fbRtoSharedId) {
                    $this->departments->updateSettings(
                        (int) $row['id'],
                        (string) $row['calling_start'],
                        (string) $row['calling_end'],
                        $fbRtoSharedId,
                        (int) $row['auto_call_enabled'] === 1
                    );
                }
            }
        }
    }

    private function inferDepartmentNameFromAgentName(string $agentName): string
    {
        $map = [
            'parcel' => 'Parcel',
            'courier' => 'Parcel',
            'delivery' => 'Parcel',
            'dispatch' => 'Parcel',
            'logistics' => 'Parcel',
            'account' => 'Accounts',
            'final' => 'Final Customer Sales',
            'b2b' => 'B2B Order',
            'rto' => 'RTO',
            'sales' => 'Sales',
            'payment' => 'Field Payment',
            'feedback' => 'Feedback',
            'complaint' => 'Complaints',
            'hr calling' => 'HR Calling',
            'interview' => 'HR Interview',
            'hbo' => 'HR Calling',
            'hr-cbo' => 'HR Calling',
            'cbo' => 'HR Calling',
            'recruit' => 'HR Calling',
            'hiring' => 'HR Calling',
            'hr' => 'HR Calling',
        ];
        foreach ($map as $needle => $deptName) {
            if (stripos($agentName, $needle) !== false) {
                return $deptName;
            }
        }
        return '';
    }

    private static function recordingNeedsUpdate(string $storedUrl, string $incomingUrl): bool
    {
        if ($incomingUrl === '') {
            return false;
        }
        if ($storedUrl === '') {
            return true;
        }
        $storedBase = (string) strtok($storedUrl, '?');
        $incomingBase = (string) strtok($incomingUrl, '?');
        if ($storedBase !== $incomingBase) {
            return true;
        }
        if (preg_match('/[?&]expires=(\d+)/i', $storedUrl, $m)) {
            return ((int) $m[1]) < (time() + 300);
        }
        return false;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function inferDepartmentFromAgentName(string $agentName): ?array
    {
        $name = $this->inferDepartmentNameFromAgentName($agentName);
        if ($name === '') {
            return null;
        }
        $dept = $this->departments->findByName($name);
        if ($dept !== null && trim((string) ($dept['vozon_agent_id'] ?? '')) !== '') {
            return null;
        }
        return $dept;
    }
}
