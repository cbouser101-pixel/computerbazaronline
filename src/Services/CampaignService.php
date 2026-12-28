<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Clock;
use LeadOps\Core\Database;
use LeadOps\Domain\Call\VozonAgentStatus;
use LeadOps\Domain\Campaign\CampaignState;
use LeadOps\Domain\Department\SharedAgentGroups;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;

final class CampaignService
{
    private Database $db;
    private CampaignRepository $campaigns;
    private DepartmentRepository $departments;
    private LeadRepository $leads;
    private JobRepository $jobs;
    private VozonClientInterface $vozon;
    private AuditRepository $audit;

    public function __construct(
        Database $db,
        CampaignRepository $campaigns,
        DepartmentRepository $departments,
        LeadRepository $leads,
        JobRepository $jobs,
        VozonClientInterface $vozon,
        AuditRepository $audit
    ) {
        $this->db = $db;
        $this->campaigns = $campaigns;
        $this->departments = $departments;
        $this->leads = $leads;
        $this->jobs = $jobs;
        $this->vozon = $vozon;
        $this->audit = $audit;
    }

    /**
     * @param list<int> $leadIds
     * @param array<string, mixed> $input
     * @return array{ok: bool, error?: string, campaign_id?: int}
     */
    public function createCampaign(array $input, array $leadIds, int $actorUserId, string $actorName, string $ip, bool $linkedDepartmentCall = false): array
    {
        $deptId = (int) ($input['department_id'] ?? 0);
        $dept = $this->departments->findById($deptId);
        if ($dept === null) {
            return ['ok' => false, 'error' => 'Selected department does not exist.'];
        }

        $name = trim((string) ($input['name'] ?? ''));
        $audience = trim((string) ($input['target_audience'] ?? ''));
        $sourceChannel = trim((string) ($input['source_channel'] ?? ''));
        if ($name === '' || $audience === '' || $sourceChannel === '') {
            return ['ok' => false, 'error' => 'Campaign name, audience, and data source are mandatory.'];
        }

        $verifiedLeads = $linkedDepartmentCall
            ? $this->leads->findByIdsForDepartmentCall($leadIds, $deptId, (string) $dept['name'])
            : $this->leads->findByIdsInDepartment($leadIds, $deptId);
        if ($verifiedLeads === []) {
            return ['ok' => false, 'error' => 'Select at least one real contact belonging to this department.'];
        }

        $verifiedIds = array_map(static fn (array $r): int => (int) $r['id'], $verifiedLeads);
        $campaignId = $this->db->transaction(fn (): int => $this->campaigns->createWithContacts([
            'department_id' => $deptId,
            'name' => $name,
            'source_channel' => $sourceChannel,
            'target_audience' => $audience,
            'vozon_agent_id' => $this->resolveCampaignDefaultAgentId($dept),
            'daily_limit' => (int) ($input['daily_limit'] ?? 250),
            'concurrency' => max(1, min(10, (int) ($input['concurrency'] ?? 3))),
            'window_start' => (string) $dept['calling_start'],
            'window_end' => (string) $dept['calling_end'],
            'retry_attempts' => (int) ($input['retry_attempts'] ?? 1),
            'retry_delay_hours' => (int) ($input['retry_delay_hours'] ?? 24),
            'first_message_mode' => (string) ($input['first_message_mode'] ?? 'model-generated'),
            'detect_voicemail' => !empty($input['detect_voicemail']),
            'created_by' => $actorUserId,
        ], $verifiedIds));

        $this->audit->log($actorUserId, $actorName, 'campaign_created', 'campaign', (string) $campaignId, [
            'department' => $dept['name'],
            'contacts' => count($verifiedIds),
        ], $ip);

        return ['ok' => true, 'campaign_id' => $campaignId];
    }

    /**
     * @return array{ok: bool, error?: string, message?: string}
     */
    public function launchCampaign(int $campaignId, string $selectedAgentId, ?int $scopedDeptId, int $actorUserId, string $actorName, string $ip): array
    {
        $campaign = $this->campaigns->findById($campaignId, $scopedDeptId);
        if ($campaign === null) {
            return ['ok' => false, 'error' => 'Campaign not found.'];
        }
        $status = strtolower((string) $campaign['status']);
        if ($status !== CampaignState::DRAFT && $status !== CampaignState::SCHEDULED) {
            return ['ok' => false, 'error' => 'Only Draft or Scheduled campaigns can be launched.'];
        }

        $dept = $this->departments->findById((int) $campaign['department_id']);
        if ($dept === null) {
            return ['ok' => false, 'error' => 'Department not found.'];
        }
        $deptAgentId = $this->resolveCampaignDefaultAgentId($dept);
        $agentId = trim($selectedAgentId);
        if ($agentId === '' || SharedAgentGroups::isFinalCustomerSales((string) $dept['name'])) {
            $agentId = $deptAgentId !== '' ? $deptAgentId : $agentId;
        }
        if ($agentId === '') {
            return ['ok' => false, 'error' => 'Choose a Vozon agent before launching.'];
        }
        // Campaigns can use any usable agent in the connected Vozon account.
        $agentsResp = $this->vozon->listAgents(true);
        if (!$agentsResp['success']) {
            return ['ok' => false, 'error' => 'Could not verify Vozon agent: ' . $agentsResp['error']];
        }
        $agentIsLive = false;
        $agentStatusLabel = '';
        $agentName = '';
        foreach ($agentsResp['agents'] as $agent) {
            if ((string) ($agent['id'] ?? '') === $agentId) {
                $agentStatusLabel = (string) ($agent['status'] ?? '');
                $agentName = (string) ($agent['name'] ?? $agentId);
                $agentIsLive = VozonAgentStatus::isUsable($agentStatusLabel);
                break;
            }
        }
        if (!$agentIsLive) {
            return ['ok' => false, 'error' => $agentStatusLabel !== '' ? "Vozon agent is {$agentStatusLabel}; only Live agents can place calls." : 'Selected agent not found in Vozon.'];
        }

        $enqueued = $this->enqueueCampaignContacts($campaignId, (int) $campaign['department_id'], (int) $campaign['retry_attempts'], $agentId, $agentName);
        if ($enqueued === 0) {
            return ['ok' => false, 'error' => 'This campaign has no eligible contacts to dial.'];
        }

        $this->audit->log($actorUserId, $actorName, 'campaign_launched', 'campaign', (string) $campaignId, [
            'agent_id' => $agentId,
            'queued_contacts' => $enqueued,
        ], $ip);

        return ['ok' => true, 'message' => "Campaign launched asynchronously: {$enqueued} contacts queued for background dialing within IST calling hours."];
    }

    public function processDueScheduledCampaigns(): int
    {
        $launched = 0;
        foreach ($this->campaigns->dueScheduledCampaigns() as $camp) {
            $cid = (int) $camp['id'];
            $dept = $this->departments->findById((int) $camp['department_id']);
            if ($dept === null) {
                continue;
            }
            $agentId = trim((string) ($camp['vozon_agent_id'] ?: $this->resolveCampaignDefaultAgentId($dept)));
            if ($agentId === '') {
                continue;
            }
            $agentName = (string) ($camp['vozon_agent_name'] ?? '');
            $count = $this->enqueueCampaignContacts($cid, (int) $camp['department_id'], (int) $camp['retry_attempts'], $agentId, $agentName);
            if ($count > 0) {
                $launched++;
                $this->audit->log(null, 'scheduler', 'campaign_auto_started', 'campaign', (string) $cid, ['queued' => $count]);
            }
        }
        return $launched;
    }

    private function resolveCampaignDefaultAgentId(array $dept): string
    {
        $deptName = (string) ($dept['name'] ?? '');
        $direct = trim((string) ($dept['vozon_agent_id'] ?? ''));
        if (!SharedAgentGroups::isSalesSharedMember($deptName) && !SharedAgentGroups::isFeedbackOrRto($deptName)) {
            return $direct;
        }
        $byName = [];
        foreach ($this->departments->allEnabledWithCounts() as $row) {
            $byName[(string) ($row['name'] ?? '')] = trim((string) ($row['vozon_agent_id'] ?? ''));
        }
        $fallback = SharedAgentGroups::configuredAgentFallback($deptName, $byName);
        return $fallback !== '' ? $fallback : $direct;
    }

    private function enqueueCampaignContacts(int $campaignId, int $departmentId, int $maxAttempts, string $agentId, string $agentName = ''): int
    {
        return $this->db->transaction(function () use ($campaignId, $departmentId, $maxAttempts, $agentId, $agentName): int {
            $this->campaigns->updateStatusAndAgent($campaignId, CampaignState::ACTIVE, $agentId, null, $agentName);
            $contacts = $this->campaigns->contactsForCampaign($campaignId, 10000);
            $count = 0;
            $now = Clock::utcNow();
            $pdo = $this->db->pdo();

            foreach ($contacts as $contact) {
                if ((string) $contact['status'] !== 'pending') {
                    continue;
                }
                $leadId = (int) $contact['lead_id'];
                $enqueued = $this->jobs->enqueue(
                    $leadId,
                    $departmentId,
                    $campaignId,
                    'camp:' . $campaignId . ':lead:' . $leadId,
                    'campaign',
                    max(1, $maxAttempts)
                );
                if ($enqueued) {
                    $pdo->prepare("UPDATE `campaign_contacts` SET `status` = 'queued', `updated_at` = ? WHERE `id` = ?")
                        ->execute([$now, (int) $contact['id']]);
                    $count++;
                }
            }
            $this->campaigns->refreshAggregates($campaignId);
            return $count;
        });
    }

    /**
     * @return array{ok: bool, error?: string, new_status?: string}
     */
    public function togglePauseResume(int $campaignId, ?int $scopedDeptId, int $actorUserId, string $actorName, string $ip): array
    {
        $campaign = $this->campaigns->findById($campaignId, $scopedDeptId);
        if ($campaign === null) {
            return ['ok' => false, 'error' => 'Campaign not found.'];
        }
        $current = strtolower((string) $campaign['status']);
        if (in_array($current, [CampaignState::ACTIVE, CampaignState::SCHEDULED], true)) {
            $next = CampaignState::PAUSED;
        } elseif ($current === CampaignState::PAUSED) {
            $next = CampaignState::ACTIVE;
        } else {
            return ['ok' => false, 'error' => 'Only Active, Scheduled, or Paused campaigns can be toggled.'];
        }
        $this->campaigns->updateStatusAndAgent($campaignId, $next, null, $campaign['scheduled_at'] ? (string) $campaign['scheduled_at'] : null);
        $this->audit->log($actorUserId, $actorName, 'campaign_' . $next, 'campaign', (string) $campaignId, [], $ip);
        return ['ok' => true, 'new_status' => $next];
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function scheduleCampaign(int $campaignId, string $istDate, string $istTime, ?int $scopedDeptId, int $actorUserId, string $actorName, string $ip, string $selectedAgentId = ''): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $istDate) || !preg_match('/^\d{2}:\d{2}$/', $istTime)) {
            return ['ok' => false, 'error' => 'Invalid schedule date or time.'];
        }
        $campaign = $this->campaigns->findById($campaignId, $scopedDeptId);
        if ($campaign === null) {
            return ['ok' => false, 'error' => 'Campaign not found.'];
        }
        if (!CampaignState::canTransition((string) $campaign['status'], CampaignState::SCHEDULED)) {
            return ['ok' => false, 'error' => 'Only draft campaigns can be scheduled.'];
        }

        $agentId = trim($selectedAgentId);
        if ($agentId === '') {
            $department = $this->departments->findById((int) $campaign['department_id']);
            $agentId = trim((string) ($department['vozon_agent_id'] ?? ''));
        }
        if ($agentId === '') {
            $agentId = trim((string) ($campaign['vozon_agent_id'] ?? ''));
        }
        if ($agentId === '') {
            return ['ok' => false, 'error' => 'Choose a Vozon agent before scheduling.'];
        }
        $agentsResp = $this->vozon->listAgents(true);
        if (!$agentsResp['success']) {
            return ['ok' => false, 'error' => 'Could not verify Vozon agent: ' . $agentsResp['error']];
        }
        $agentName = '';
        $agentStatus = null;
        foreach ($agentsResp['agents'] as $agent) {
            if ((string) ($agent['id'] ?? '') === $agentId) {
                $agentName = (string) ($agent['name'] ?? $agentId);
                $agentStatus = (string) ($agent['status'] ?? '');
                break;
            }
        }
        if ($agentStatus === null) {
            return ['ok' => false, 'error' => 'Selected agent was not found in Vozon.'];
        }
        if (!VozonAgentStatus::isUsable($agentStatus)) {
            return ['ok' => false, 'error' => "Vozon agent is {$agentStatus}; choose an available agent."];
        }

        $utc = Clock::istDateTimeToUtc($istDate . ' ' . $istTime . ':00');
        $this->campaigns->updateStatusAndAgent($campaignId, CampaignState::SCHEDULED, $agentId, $utc, $agentName);
        $this->audit->log($actorUserId, $actorName, 'campaign_scheduled', 'campaign', (string) $campaignId, ['scheduled_ist' => $istDate . ' ' . $istTime, 'agent_id' => $agentId, 'agent_name' => $agentName], $ip);
        return ['ok' => true];
    }

    /**
     * Pushes a campaign batch to Vozon's native Campaign queue (concurrency: 1 by default) so Vozon handles pacing and retries.
     *
     * @return array{ok: bool, error?: string, remote_campaign_id?: string, pushed_leads?: int, rejected_leads?: int}
     */
    public function pushBatchToVozonCampaign(int $campaignId, ?int $scopedDeptId = null, int $concurrency = 3): array
    {
        $campaign = $this->campaigns->findById($campaignId, $scopedDeptId);
        if ($campaign === null) {
            return ['ok' => false, 'error' => 'Campaign not found.'];
        }
        $dept = $this->departments->findById((int) $campaign['department_id']);
        $agentId = trim((string) ($campaign['vozon_agent_id'] ?: ($dept['vozon_agent_id'] ?? '')));
        if ($agentId === '') {
            return ['ok' => false, 'error' => 'Select a Vozon agent before pushing batch to Vozon Campaigns.'];
        }

        $contacts = $this->campaigns->contactsForCampaign($campaignId, 10000);
        $validLeads = [];
        $rejected = 0;
        foreach ($contacts as $contact) {
            if (!in_array((string) ($contact['status'] ?? ''), ['pending', 'queued', 'retry_wait'], true)) {
                continue;
            }
            $e164 = PhoneNormalizer::toE164((string) ($contact['phone_e164'] ?? ''));
            if ($e164 === null) {
                $rejected++;
                $this->db->pdo()->prepare(
                    "UPDATE `campaign_contacts` SET `status` = 'failed', `last_error` = 'Invalid E.164 phone number', `updated_at` = ? WHERE `id` = ?"
                )->execute([Clock::utcNow(), (int) $contact['id']]);
                continue;
            }
            $validLeads[] = [
                'phoneNumber' => $e164,
                'name' => (string) ($contact['name'] ?? ''),
                'metadata' => [
                    'leadId' => (string) $contact['lead_id'],
                    'campaignId' => (string) $campaignId,
                    'department' => (string) ($dept['name'] ?? ''),
                ],
            ];
        }
        if ($validLeads === []) {
            return ['ok' => false, 'error' => 'No valid E.164 contacts available for Vozon campaign batch.'];
        }

        $safeConc = max(1, min(10, $concurrency));
        $phoneInfo = method_exists($this->vozon, 'resolveOutboundPhoneNumber')
            ? $this->vozon->resolveOutboundPhoneNumber($agentId)
            : ['id' => '', 'number' => ''];
        $createRes = $this->vozon->createCampaign((string) $campaign['name'], $agentId, array_filter([
            'concurrency' => $safeConc,
            'dailyLimit' => (int) ($campaign['daily_limit'] ?? 250),
            'phoneNumberId' => (string) ($phoneInfo['id'] ?? ''),
        ], static fn ($v): bool => $v !== '' && $v !== null));
        if (!$createRes['success'] || $createRes['campaign_id'] === '') {
            return ['ok' => false, 'error' => $createRes['error'] !== '' ? $createRes['error'] : 'Failed to create remote Vozon campaign.'];
        }

        $remoteId = (string) $createRes['campaign_id'];
        $leadsRes = $this->vozon->addCampaignLeads($remoteId, $validLeads);
        if (!$leadsRes['success']) {
            return ['ok' => false, 'error' => $leadsRes['error'] !== '' ? $leadsRes['error'] : 'Failed to upload leads to Vozon campaign.'];
        }

        $launchRes = $this->vozon->launchCampaign($remoteId, $safeConc);
        if (!$launchRes['success']) {
            return ['ok' => false, 'error' => $launchRes['error'] !== '' ? $launchRes['error'] : 'Failed to launch Vozon campaign.'];
        }

        $this->campaigns->updateStatusAndAgent($campaignId, CampaignState::ACTIVE, $agentId, null, (string) ($campaign['vozon_agent_name'] ?? ''));
        $this->campaigns->refreshAggregates($campaignId);

        return [
            'ok' => true,
            'remote_campaign_id' => $remoteId,
            'pushed_leads' => count($validLeads),
            'rejected_leads' => $rejected,
        ];
    }
}
