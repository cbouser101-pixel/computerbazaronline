<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Core\Logger;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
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

    public function __construct(
        Database $db,
        VozonClientInterface $vozon,
        CallRepository $calls,
        LeadRepository $leads,
        DepartmentRepository $departments,
        InterviewRepository $interviews,
        CampaignRepository $campaigns,
        Logger $logger
    ) {
        $this->db = $db;
        $this->vozon = $vozon;
        $this->calls = $calls;
        $this->leads = $leads;
        $this->departments = $departments;
        $this->interviews = $interviews;
        $this->campaigns = $campaigns;
        $this->logger = $logger;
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
     * @return array{success: bool, active_refreshed: int, calls_synced: int, created_leads: int, updated_leads: int, error?: string}
     */
    public function syncIncremental(bool $fullHistory = false): array
    {
        if (!$this->vozon->isConfigured()) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => 'Vozon API key not configured.'];
        }

        $agentsResp = $this->vozon->listAgents(true);
        if (!$agentsResp['success']) {
            return ['success' => false, 'active_refreshed' => 0, 'calls_synced' => 0, 'created_leads' => 0, 'updated_leads' => 0, 'error' => $agentsResp['error']];
        }

        $agentMap = [];
        foreach ($agentsResp['agents'] as $agent) {
            $agentMap[$agent['id']] = $agent['name'];
        }
        $deptByAgent = $this->departmentAgentMap();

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

        // 2. Fetch recent pages (max 3 pages incremental, up to 25 on explicit fullHistory)
        $maxPages = $fullHistory ? 25 : 3;
        $allCalls = [];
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
                    $itemAgent = (string) ($item['agentId'] ?? $agentId);
                    if ($itemAgent === $agentId) {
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

        usort($allCalls, static function (array $a, array $b): int {
            $ta = isset($a['startedAt']) ? (int) strtotime((string) $a['startedAt']) : 0;
            $tb = isset($b['startedAt']) ? (int) strtotime((string) $b['startedAt']) : 0;
            return $ta <=> $tb;
        });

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

        $agentId = (string) ($call['_syncAgentId'] ?? ($call['agentId'] ?? ''));
        $agentName = (string) ($call['_syncAgentName'] ?? ($call['agentName'] ?? ($agentMap[$agentId] ?? $agentId)));
        $dept = $deptByAgent[$agentId] ?? $this->inferDepartmentFromAgentName($agentName);
        $deptId = $dept ? (int) $dept['id'] : null;
        $deptName = $dept ? (string) $dept['name'] : '';

        $status = (string) ($call['status'] ?? ($call['call_status'] ?? 'unknown'));
        $duration = (int) ($call['durationSeconds'] ?? ($call['duration'] ?? 0));
        $direction = strtolower((string) ($call['direction'] ?? 'outbound'));
        $voip = isset($call['voip']) && is_array($call['voip']) ? $call['voip'] : [];
        $fromPhone = (string) ($call['callerNumber'] ?? ($voip['from'] ?? ''));
        $toPhone = (string) ($call['calledNumber'] ?? ($voip['to'] ?? ''));
        $rawContactPhone = $direction === 'inbound' ? $fromPhone : $toPhone;
        if ($rawContactPhone === '') {
            $rawContactPhone = $toPhone !== '' ? $toPhone : $fromPhone;
        }
        $phoneE164 = PhoneNormalizer::toE164($rawContactPhone);

        $transcript = CallClassifier::transcriptText($call);
        $recording = (string) ($call['recordingUrl'] ?? ($call['recording']['downloadUrl'] ?? ''));
        $mappedOutcome = CallClassifier::classify($call);
        $metadata = isset($call['metadata']) && is_array($call['metadata']) ? $call['metadata'] : [];
        $structured = isset($call['structuredOutput']) && is_array($call['structuredOutput']) ? $call['structuredOutput'] : [];

        $sentimentRaw = $call['sentiment'] ?? 'neutral';
        if (is_array($sentimentRaw)) {
            $sentimentRaw = (string) ($sentimentRaw['label'] ?? 'neutral');
        }
        $sentiment = strtolower((string) $sentimentRaw);
        $comfort = $sentiment === 'positive' ? 'comfortable' : ($sentiment === 'negative' ? 'uncomfortable' : 'not_assessed');

        $analysisJson = json_encode([
            'comfort' => $comfort,
            'sentiment' => $sentiment,
            'reason' => 'Evaluated from Vozon call outcome and transcript.',
            'evidence' => $transcript,
            'agentId' => $agentId,
            'agentName' => $agentName,
            'endReason' => $call['endReason'] ?? null,
            'structuredOutput' => $structured,
            'metadata' => $metadata,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $startedUtc = Clock::parseProviderIsoToUtc(isset($call['startedAt']) ? (string) $call['startedAt'] : null);
        $campaignId = isset($metadata['campaignId']) && (int) $metadata['campaignId'] > 0 ? (int) $metadata['campaignId'] : null;

        $contactName = CallClassifier::findContactName($call);
        if ($contactName === '') {
            $contactName = CallClassifier::transcriptContactName($transcript);
        }

        $created = false;
        $updated = false;
        $leadId = null;

        if ($phoneE164 !== null) {
            $metaLeadId = isset($metadata['leadId']) ? (int) $metadata['leadId'] : 0;
            $existingLead = $metaLeadId > 0 ? $this->leads->findById($metaLeadId) : null;
            if ($existingLead === null) {
                $existingLead = $this->leads->findByPhoneAndOptionalDepartment($phoneE164, $deptId);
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
                $isPlaceholder = $existingName === '' || $existingName === 'Name unavailable' || stripos($existingName, 'Name not returned by Vozon') === 0;
                $finalName = ($isPlaceholder && $contactName !== '') ? $contactName : ($existingName !== '' ? $existingName : 'Name unavailable');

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
            if (!$chkLog->fetchColumn()) {
                $this->db->pdo()->prepare(
                    'INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `recording_url`, `transcript`, `called_at`)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$leadId, $localCallId, $callId, $duration, $mappedOutcome, $recording !== '' ? $recording : null, $transcript !== '' ? $transcript : null, $startedUtc]);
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
        $this->interviews->ensureForLead($leadId, 'Today Total');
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
     * @return array<string, mixed>|null
     */
    private function inferDepartmentFromAgentName(string $agentName): ?array
    {
        $map = [
            'parcel' => 'Parcel',
            'account' => 'Accounts',
            'sales' => 'Sales',
            'payment' => 'Field Payment',
            'feedback' => 'Feedback',
            'complaint' => 'Complaints',
            'interview' => 'HR Interview',
        ];
        foreach ($map as $needle => $deptName) {
            if (stripos($agentName, $needle) !== false) {
                return $this->departments->findByName($deptName);
            }
        }
        return $this->departments->findByName('HR Calling');
    }
}
