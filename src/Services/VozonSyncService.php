<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Core\Logger;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Interview\ScheduleEvidence;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
use LeadOps\Infrastructure\Persistence\CrmWebhookRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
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
        bool $crmWebhookEnabled = false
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
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{ok: bool, duplicate: bool, call_id?: string, error?: string}
     */
    public function processWebhook(array $payload, string $rawBody): array
    {
        $call = isset($payload['call']) && is_array($payload['call']) ? $payload['call'] : $payload;
        $callId = (string) ($call['id'] ?? ($call['callId'] ?? ($call['_id'] ?? '')));
        $eventType = (string) ($payload['event'] ?? ($payload['type'] ?? ($call['status'] ?? 'call.update')));
        $externalId = (string) ($payload['eventId'] ?? ($callId !== '' ? ($callId . ':' . $eventType . ':' . substr(hash('sha256', $rawBody), 0, 12)) : hash('sha256', $rawBody)));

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

        $agentsResp = $this->vozon->isConfigured() ? $this->vozon->listAgents() : ['success' => false, 'agents' => []];
        $agentMap = [];
        foreach ($agentsResp['agents'] as $a) {
            $agentMap[$a['id']] = $a['name'];
        }
        $deptByAgent = $this->departmentAgentMap();

        $this->ingestSingleProviderCall($call, $agentMap, $deptByAgent);
        return ['ok' => true, 'duplicate' => false, 'call_id' => $callId];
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
        $due = $lastTs <= 0 || $lastTs > time() || (time() - $lastTs) >= max(5, $cooldownSeconds);
        return ['attempted' => false, 'success' => $lastErr === '', 'due' => $due, 'ts' => $lastTs, 'error' => $lastErr];
    }

    /**
     * Cooldown-throttled sync safe for first-visit / periodic web triggers.
     *
     * @return array{attempted: bool, success: bool, error: string}
     */
    public function syncIfDue(int $cooldownSeconds = 60, string $stateFile = ''): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['attempted' => false, 'success' => false, 'error' => 'Vozon API key is not configured in backend (.env or ~/.leadops/vozon-api-key.txt).'];
        }
        $lockPath = $stateFile !== '' ? $stateFile : (sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leadops_vozon_sync.stamp');
        $fp = @fopen($lockPath, 'c+');
        if ($fp === false) {
            return ['attempted' => false, 'success' => false, 'error' => ''];
        }
        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            return ['attempted' => false, 'success' => false, 'error' => ''];
        }
        try {
            $rawState = trim((string) @stream_get_contents($fp));
            $state = json_decode($rawState, true);
            $lastTs = is_array($state) ? (int) ($state['ts'] ?? 0) : (int) $rawState;
            $lastErr = is_array($state) ? (string) ($state['error'] ?? '') : '';
            $hasCalls = (int) $this->db->pdo()->query('SELECT COUNT(*) FROM `calls` WHERE `deleted_at` IS NULL')->fetchColumn() > 0;
            $effectiveCooldown = ($hasCalls && $lastErr === '') ? $cooldownSeconds : 5;
            if ($lastTs > 0 && $lastTs <= time() && (time() - $lastTs) < $effectiveCooldown) {
                return ['attempted' => false, 'success' => $lastErr === '', 'error' => $lastErr];
            }
            $res = $hasCalls ? $this->syncQuickRecent(50, 3, 5) : $this->syncIncremental(true, 15, 12);
            $errMsg = !empty($res['success']) ? '' : (string) ($res['error'] ?? 'Vozon sync failed.');
            @ftruncate($fp, 0);
            @rewind($fp);
            @fwrite($fp, (string) json_encode(['ts' => time(), 'error' => $errMsg]));
            @fflush($fp);
            return ['attempted' => true, 'success' => !empty($res['success']), 'error' => $errMsg];
        } catch (\Throwable $e) {
            $this->logger->warning('Throttled Vozon sync skipped on error', ['error' => $e->getMessage()]);
            return ['attempted' => true, 'success' => false, 'error' => $e->getMessage()];
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    /**
     * Fast real-time sync fetching only the latest page of Vozon calls + refreshing in-progress calls.
     *
     * @return array{success: bool, active_refreshed: int, calls_synced: int, created_leads: int, updated_leads: int, error?: string}
     */
    public function syncQuickRecent(int $limit = 30, int $detailBudget = 10, int $timeBudgetSeconds = 8): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => 'Vozon API key not configured.'];
        }
        $startedAt = microtime(true);

        $agentsResp = $this->vozon->listAgents(false);
        if (!$agentsResp['success']) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => $agentsResp['error']];
        }

        $this->bindDiscoveredAgentsToDepartments($agentsResp['agents']);
        $agentMap = [];
        foreach ($agentsResp['agents'] as $agent) {
            $agentMap[$agent['id']] = $agent['name'];
        }
        $deptByAgent = $this->departmentAgentMap();

        $activeRefreshed = 0;
        $callsSynced = 0;
        $createdLeads = 0;
        $updatedLeads = 0;

        $allCalls = [];
        $seenIds = [];
        $pageRes = $this->vozon->listCalls('', 1, $limit);
        if (!$pageRes['success']) {
            return ['success' => false, 'active_refreshed' => $activeRefreshed, 'calls_synced' => $callsSynced, 'created_leads' => $createdLeads, 'updated_leads' => $updatedLeads, 'error' => (string) $pageRes['error']];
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
            if ($existing !== null && !empty($existing['recording_url']) && !empty($existing['transcription'])) {
                continue;
            }
            $detail = $this->vozon->getCall($cid);
            $detailFetches++;
            if ($detail['success'] && !empty($detail['data'])) {
                $allCalls[$idx] = array_replace($call, $detail['data']);
            }
        }

        $newCalls = 0;
        foreach ($allCalls as $call) {
            $cid = (string) ($call['id'] ?? ($call['callId'] ?? ($call['_id'] ?? '')));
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

        foreach ($this->calls->activeProviderCallIds(25) as $activeCallId) {
            if ((microtime(true) - $startedAt) >= $timeBudgetSeconds) {
                break;
            }
            if (isset($seenIds[$activeCallId])) {
                continue;
            }
            $detail = $this->vozon->getCall($activeCallId);
            if ($detail['success'] && !empty($detail['data'])) {
                $before = $this->calls->findByProviderCallId($activeCallId);
                $res = $this->ingestSingleProviderCall($detail['data'], $agentMap, $deptByAgent);
                $after = $this->calls->findByProviderCallId($activeCallId);
                if ($before !== null && $after !== null && ($before['status'] !== $after['status'] || $before['recording_url'] !== $after['recording_url'] || $before['transcription'] !== $after['transcription'])) {
                    $newCalls++;
                }
                $activeRefreshed++;
                $callsSynced++;
                $createdLeads += $res['created'] ? 1 : 0;
                $updatedLeads += $res['updated'] ? 1 : 0;
            }
        }

        return [
            'success' => true,
            'active_refreshed' => $activeRefreshed,
            'calls_synced' => $callsSynced,
            'new_calls' => $newCalls,
            'created_leads' => $createdLeads,
            'updated_leads' => $updatedLeads,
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

        $agentsResp = $this->vozon->listAgents();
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
                foreach ($pageRes['calls'] as $item) {
                    if (isset($item['call']) && is_array($item['call'])) {
                        $item = $item['call'];
                    }
                    $cid = (string) ($item['id'] ?? ($item['callId'] ?? ($item['_id'] ?? '')));
                    $itemAgent = (string) ($item['agentId'] ?? ($item['assistantId'] ?? (is_array($item['agent'] ?? null) ? ($item['agent']['id'] ?? ($item['agent']['_id'] ?? $agentId)) : $agentId)));
                    if ($cid !== '' && !isset($seenIds[$cid]) && ($itemAgent === $agentId || $itemAgent === '')) {
                        $seenIds[$cid] = true;
                        $item['_syncAgentId'] = $agentId;
                        $item['_syncAgentName'] = $agentName;
                        $allCalls[] = $item;
                    }
                }
                if ($pageRes['calls'] === [] || $page >= $pageRes['total_pages']) {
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
                if ($updatedTs !== false && (time() - $updatedTs) > 3600) {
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

        return [
            'success' => true,
            'active_refreshed' => $activeRefreshed,
            'calls_synced' => $callsSynced,
            'created_leads' => $createdLeads,
            'updated_leads' => $updatedLeads,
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
        $callId = (string) ($call['id'] ?? ($call['callId'] ?? ($call['_id'] ?? '')));
        if ($callId === '') {
            return ['created' => false, 'updated' => false];
        }

        $existingCall = $this->calls->findByProviderCallId($callId);
        $existingAnalysis = json_decode((string) ($existingCall['analysis_json'] ?? ''), true);
        $existingAnalysis = is_array($existingAnalysis) ? $existingAnalysis : [];
        $agentId = (string) ($call['_syncAgentId'] ?? ($call['agentId'] ?? ($existingCall['agent_id'] ?? '')));
        $agentName = (string) ($call['_syncAgentName'] ?? ($call['agentName'] ?? ($agentMap[$agentId] ?? ($existingCall['agent_name'] ?? $agentId))));
        $dept = $deptByAgent[$agentId] ?? $this->inferDepartmentFromAgentName($agentName);
        if ($existingCall !== null && !empty($existingCall['department_id'])) {
            $dept = $this->departments->findById((int) $existingCall['department_id']) ?? $dept;
        }
        $deptId = $dept ? (int) $dept['id'] : null;
        $deptName = $dept ? (string) $dept['name'] : '';

        $status = (string) ($call['status'] ?? ($call['call_status'] ?? ($existingCall['status'] ?? 'unknown')));
        $duration = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? ($existingCall['duration_sec'] ?? 0)));
        $direction = strtolower((string) ($call['direction'] ?? ($existingCall['direction'] ?? 'outbound')));
        $voip = isset($call['voip']) && is_array($call['voip']) ? $call['voip'] : [];
        $fromPhone = (string) ($call['callerNumber'] ?? ($voip['from'] ?? ($existingCall['from_number'] ?? '')));
        $toPhone = (string) ($call['calledNumber'] ?? ($voip['to'] ?? ($existingCall['to_number'] ?? '')));
        $rawContactPhone = $direction === 'inbound' ? $fromPhone : $toPhone;
        if ($rawContactPhone === '') {
            $rawContactPhone = $toPhone !== '' ? $toPhone : $fromPhone;
        }
        $phoneE164 = PhoneNormalizer::toE164($rawContactPhone);

        $transcript = CallClassifier::transcriptText($call);
        $recording = CallClassifier::extractRecordingUrl($call);
        $metadata = isset($call['metadata']) && is_array($call['metadata']) && $call['metadata'] !== []
            ? $call['metadata'] : (is_array($existingAnalysis['metadata'] ?? null) ? $existingAnalysis['metadata'] : []);
        $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) && $call['structuredOutput'] !== []
            ? $call['structuredOutput'] : (is_array($existingAnalysis['structuredOutput'] ?? null) ? $existingAnalysis['structuredOutput'] : []);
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

        $startedUtc = isset($call['startedAt'])
            ? Clock::parseProviderIsoToUtc((string) $call['startedAt'])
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
            $metaLeadId = isset($metadata['leadId']) && (int) $metadata['leadId'] > 0
                ? (int) $metadata['leadId']
                : (int) ($existingCall['lead_id'] ?? 0);
            $existingLead = $metaLeadId > 0 ? $this->leads->findById($metaLeadId) : null;
            // A stale provider lead ID must never attach a call to another number.
            if ($existingLead !== null
                && PhoneNormalizer::toE164((string) $existingLead['phone_e164']) !== $phoneE164) {
                $existingLead = null;
            }
            if ($existingLead !== null && $deptId !== null && (int) $existingLead['department_id'] !== $deptId) {
                // Only keep cross-dept match if HR Calling lead moved into HR Interview
                $hrIntDept = $deptName === 'HR Calling' ? $this->departments->findByName('HR Interview') : null;
                $isHrInterview = $hrIntDept !== null && (int) $existingLead['department_id'] === (int) $hrIntDept['id'];
                if (!$isHrInterview) {
                    $existingLead = null;
                }
            }
            if ($existingLead === null) {
                if ($deptId !== null) {
                    $searchDepts = [$deptId];
                    if ($deptName === 'HR Calling') {
                        $hrIntDept = $this->departments->findByName('HR Interview');
                        if ($hrIntDept !== null) {
                            $searchDepts[] = (int) $hrIntDept['id'];
                        }
                    }
                    $existingLead = $this->leads->findByPhoneInDepartments($phoneE164, $searchDepts);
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

                $existingName = trim((string) $existingLead['name']);
                $isPlaceholder = CallClassifier::validContactName($existingName) === '';
                $finalName = $isPlaceholder ? ($contactName !== '' ? $contactName : 'Name unavailable') : $existingName;

                // IMPORTANT: Preserve original lead source attribution! Never overwrite source with 'Other Data'.
                $shouldSyncStage = in_array($existingDeptName, ['HR Calling', 'Parcel'], true);
                $newStage = $shouldSyncStage ? $mappedOutcome : (string) $existingLead['department_stage'];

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
                    $notes,
                    $now,
                    $leadId,
                ]);
                $updated = true;

                if ($mappedOutcome === 'Interview Interested' && $existingDeptName === 'HR Calling') {
                    $this->routeToHrInterview($leadId);
                }
            } elseif ($deptId !== null) {
                $displayName = $contactName !== '' ? $contactName : 'Name unavailable';
                $leadId = $this->leads->create([
                    'department_id' => $deptId,
                    'source' => SourceCatalog::normalize((string) ($metadata['source'] ?? SourceCatalog::SOURCE_OTHER)),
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
                $created = true;

                if ($mappedOutcome === 'Interview Interested' && $deptName === 'HR Calling') {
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

        if ($campaignId !== null && $leadId !== null) {
            $terminal = in_array(strtolower($status), ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true);
            $failed = in_array(strtolower($status), ['failed', 'no-answer', 'busy', 'missed', 'cancelled', 'canceled'], true);
            if ($terminal || $failed) {
                $ccStatus = $terminal ? 'completed' : 'failed';
                $this->db->pdo()->prepare(
                    'UPDATE `campaign_contacts` SET `status` = ?, `updated_at` = ? WHERE `campaign_id` = ? AND `lead_id` = ?'
                )->execute([$ccStatus, Clock::utcNow(), $campaignId, $leadId]);
                $this->campaigns->refreshAggregates($campaignId);
            }
        }

        if ($leadId !== null && in_array(strtolower($status), ['completed', 'ended', 'user-ended', 'agent-ended', 'failed', 'no-answer', 'busy'], true)) {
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

        if ($leadId !== null && $mappedOutcome === 'Interview Interested') {
            $slot = ScheduleEvidence::fromProvider($structured);
            if ($slot !== null) {
                $this->interviews->scheduleFromEvidence(
                    $leadId, $slot['date'], $slot['time'], 'Agreed interview slot from saved Vozon call ' . $callId . '.'
                );
            }
        }

        if ($this->crmWebhookEnabled && $this->crmWebhooks !== null && $leadId !== null
            && in_array(strtolower($status), ['completed', 'ended', 'user-ended', 'agent-ended', 'failed', 'no-answer', 'not_answered', 'busy', 'missed', 'cancelled', 'canceled'], true)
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
        $map = [];
        foreach ($this->departments->allEnabledWithCounts() as $dept) {
            $aid = trim((string) ($dept['vozon_agent_id'] ?? ''));
            if ($aid !== '') {
                $map[$aid] = $dept;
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
     * @param list<array{id: string, name: string, status: string}> $agents
     */
    private function bindDiscoveredAgentsToDepartments(array $agents): void
    {
        if ($agents === []) {
            return;
        }
        $liveIds = [];
        $sortedAgents = $agents;
        usort($sortedAgents, static function (array $a, array $b): int {
            $aLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($a['status'] ?? '')) ? 0 : 1;
            $bLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($b['status'] ?? '')) ? 0 : 1;
            return $aLive <=> $bLive;
        });
        foreach ($sortedAgents as $agent) {
            $liveIds[(string) $agent['id']] = true;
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
        $sortedAgents = $agents;
        usort($sortedAgents, static function (array $a, array $b): int {
            $aLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($a['status'] ?? '')) ? 0 : 1;
            $bLive = \LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($b['status'] ?? '')) ? 0 : 1;
            return $aLive <=> $bLive;
        });
        foreach ($sortedAgents as $agent) {
            $aid = trim((string) ($agent['id'] ?? ''));
            $aname = trim((string) ($agent['name'] ?? ''));
            if ($aid === '' || isset($boundAgentIds[$aid])) {
                continue;
            }
            $targetDeptName = $this->inferDepartmentNameFromAgentName($aname);
            $deptRow = $byName[$targetDeptName] ?? null;
            if ($deptRow === null) {
                continue;
            }
            $curAgent = trim((string) ($deptRow['vozon_agent_id'] ?? ''));
            if ($curAgent === '' || !isset($liveIds[$curAgent])) {
                $this->departments->updateSettings(
                    (int) $deptRow['id'],
                    (string) $deptRow['calling_start'],
                    (string) $deptRow['calling_end'],
                    $aid,
                    (int) $deptRow['auto_call_enabled'] === 1
                );
                $boundAgentIds[$aid] = true;
                $byName[$targetDeptName]['vozon_agent_id'] = $aid;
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
            'sales' => 'Sales',
            'payment' => 'Field Payment',
            'feedback' => 'Feedback',
            'complaint' => 'Complaints',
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
        return 'HR Calling';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function inferDepartmentFromAgentName(string $agentName): ?array
    {
        return $this->departments->findByName($this->inferDepartmentNameFromAgentName($agentName));
    }
}
