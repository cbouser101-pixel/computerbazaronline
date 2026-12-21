<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Campaign\CampaignState;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\RbacPolicy;

final class CampaignController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->query('department');
        $groupKey = $req->query('group');

        if ($deptName === '' && $groupKey !== '' && isset(StageCatalog::GROUPS[$groupKey])) {
            $groupDepts = StageCatalog::GROUPS[$groupKey]['departments'];
            if (count($groupDepts) === 1) {
                $deptName = $groupDepts[0];
            } else {
                return Response::redirect('/workspace?group=' . rawurlencode($groupKey));
            }
        }

        $selectedDept = null;
        if ($deptName !== '') {
            $selectedDept = $this->c->deptRepo->findByName($deptName);
            if ($selectedDept === null) {
                return Response::redirect('/departments');
            }
            if ($user !== null && !RbacPolicy::canAccessDepartment($user, (int) $selectedDept['id'])) {
                return Response::html($this->c->view->render('errors/403', [
                    'pageTitle' => 'Access Denied',
                    'user' => $user,
                    'departments' => $this->c->deptRepo->allEnabledWithCounts(),
                    'cspNonce' => $this->c->cspNonce,
                ]), 403);
            }
        } elseif ($user !== null && !RbacPolicy::isAdmin($user) && !empty($user['department_id'])) {
            $selectedDept = $this->c->deptRepo->findById((int) $user['department_id']);
        }

        $deptId = $selectedDept ? (int) $selectedDept['id'] : null;
        $statusFilter = strtolower($req->query('status', 'all'));
        $search = $req->query('search');

        $allCampaigns = $this->c->campaignRepo->listAll($deptId, 'all', '');
        $filtered = $this->c->campaignRepo->listAll($deptId, $statusFilter, $search);

        // Prefilled contacts from Directory selection
        $prefilledContacts = [];
        $autoOpenWizard = false;
        if ($req->query('new_from_contacts') === '1' && !empty($_SESSION['campaign_prefill_ids'])) {
            $ids = array_map('intval', (array) $_SESSION['campaign_prefill_ids']);
            unset($_SESSION['campaign_prefill_ids']);
            $prefilledContacts = $this->c->leadRepo->findByIdsInDepartment($ids, $deptId);
            $autoOpenWizard = $prefilledContacts !== [];
        }

        $autoLaunchCampaign = null;
        if (!empty($_SESSION['auto_launch_campaign_id'])) {
            $autoLaunchCampaign = $this->c->campaignRepo->findById((int) $_SESSION['auto_launch_campaign_id'], $deptId);
            unset($_SESSION['auto_launch_campaign_id']);
        }

        return Response::html($this->c->view->render('campaigns/index', [
            'pageTitle' => $selectedDept ? ($selectedDept['name'] . ' Voice Campaigns') : 'Bulk Calling Campaigns',
            'activeNav' => $selectedDept ? 'dept:' . $selectedDept['slug'] : 'campaigns',
            'selectedDept' => $selectedDept,
            'allCampaigns' => $allCampaigns,
            'campaigns' => $filtered,
            'statusFilter' => $statusFilter,
            'search' => $search,
            'prefilledContacts' => $prefilledContacts,
            'autoOpenWizard' => $autoOpenWizard,
            'autoLaunchCampaign' => $autoLaunchCampaign,
            'user' => $user,
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function create(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $dept = $deptName !== '' ? $this->c->deptRepo->findByName($deptName) : null;
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Valid department access is required.';
            return Response::redirect('/campaigns');
        }

        $campaignInput = [
            'department_id' => (int) $dept['id'],
            'name' => $req->postString('name'),
            'target_audience' => $req->postString('target_audience'),
            'source_channel' => $req->postString('data_type'),
            'daily_limit' => (int) $req->postString('daily_limit', '250'),
            'concurrency' => max(1, min(10, (int) $req->postString('concurrency', '3'))),
            'retry_attempts' => (int) $req->postString('retry_attempts', '1'),
            'retry_delay_hours' => (int) $req->postString('retry_delay_hours', '24'),
            'first_message_mode' => $req->postString('first_message_mode', 'model-generated'),
            'detect_voicemail' => $req->postString('detect_voicemail') === '1',
        ];

        $sourceSelection = $req->postString('source_selection');
        if ($sourceSelection === 'csv' || $campaignInput['source_channel'] === 'CSV Upload') {
            $file = $req->file('campaign_csv_file');
            if ($file === null) {
                $_SESSION['flash_err'] = 'Choose a CSV file for this campaign.';
                return Response::redirect('/campaigns' . '?department=' . rawurlencode($deptName));
            }

            $maxBytes = (int) $this->c->securityConfig->get('upload.max_bytes', 5 * 1024 * 1024);
            try {
                $created = $this->c->db->transaction(function () use ($file, $deptName, $maxBytes, $user, $req, $campaignInput): array {
                    $import = $this->c->csvImportService->importUploadedFile(
                        $file,
                        $req->postString('csv_default_source', SourceCatalog::SOURCE_FB),
                        $deptName,
                        false,
                        $maxBytes,
                        (int) $user['id'],
                        (string) $user['username'],
                        $req->ip(),
                        true,
                        true,
                        10000
                    );
                    if (!$import['success']) {
                        throw new \RuntimeException((string) ($import['error'] ?? 'CSV upload failed.'));
                    }

                    $leadIds = $import['lead_ids'] ?? [];
                    if ($leadIds === []) {
                        throw new \RuntimeException('The CSV has no eligible contacts. Check the names, phone numbers, and Do Not Call flags.');
                    }

                    $campaign = $this->c->campaignService->createCampaign(
                        $campaignInput,
                        $leadIds,
                        (int) $user['id'],
                        (string) $user['username'],
                        $req->ip()
                    );
                    if (!$campaign['ok']) {
                        throw new \RuntimeException((string) ($campaign['error'] ?? 'Could not create the campaign.'));
                    }

                    return ['import' => $import, 'campaign' => $campaign];
                });
            } catch (\Throwable $e) {
                $this->c->logger->error('CSV campaign creation failed', ['error' => $e->getMessage()]);
                $_SESSION['flash_err'] = $e instanceof \RuntimeException
                    ? $e->getMessage()
                    : 'CSV campaign could not be created. Check the server log for details.';
                return Response::redirect('/campaigns' . '?department=' . rawurlencode($deptName));
            }

            $campaignId = (int) $created['campaign']['campaign_id'];
            $import = $created['import'];
            $createdMessage = sprintf(
                'Campaign created with %d contacts from CSV (%d new, %d matched, %d skipped, %d Do Not Call excluded).',
                count($import['lead_ids']),
                (int) $import['imported'],
                (int) $import['deduplicated'],
                (int) $import['skipped'],
                (int) ($import['excluded_do_not_call'] ?? 0)
            );
            if ($req->postString('campaign_action') !== '') {
                return $this->finishCreatedCampaign($req, $campaignId, (int) $dept['id'], $deptName, $createdMessage);
            }
            $_SESSION['auto_launch_campaign_id'] = $campaignId;
            $_SESSION['flash_msg'] = $createdMessage . ' Confirm the department agent to continue.';
            return Response::redirect('/campaigns' . '?department=' . rawurlencode($deptName));
        }

        if ($sourceSelection === 'directory') {
            $rawIds = json_decode($req->postString('contact_ids_json', '[]'), true);
            $leadIds = is_array($rawIds) ? array_map('intval', $rawIds) : [];
        } elseif ($campaignInput['source_channel'] === 'All Department Contacts') {
            $leadIds = $this->c->leadRepo->findIdsForFilter([
                'department_id' => (int) $dept['id'],
            ], 500);
        } elseif (in_array($campaignInput['source_channel'], SourceCatalog::CANONICAL_SOURCES, true)) {
            $leadIds = $this->c->leadRepo->findIdsForFilter([
                'department_id' => (int) $dept['id'],
                'source' => $campaignInput['source_channel'],
            ], 500);
        } else {
            $_SESSION['flash_err'] = 'Choose a valid lead data source or select contacts from the directory.';
            return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
        }

        $res = $this->c->campaignService->createCampaign($campaignInput, $leadIds, (int) $user['id'], (string) $user['username'], $req->ip());

        if (!$res['ok']) {
            $_SESSION['flash_err'] = $res['error'] ?? 'Could not create campaign.';
        } else {
            if ($req->postString('campaign_action') !== '') {
                return $this->finishCreatedCampaign($req, (int) $res['campaign_id'], (int) $dept['id'], $deptName, 'Campaign created.');
            }
            if ($sourceSelection === 'directory' && !empty($res['campaign_id'])) {
                $_SESSION['auto_launch_campaign_id'] = (int) $res['campaign_id'];
            }
            $_SESSION['flash_msg'] = 'Campaign created as Draft and ready for launch.';
        }

        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
    }

    public function contactsForSource(Request $req): Response
    {
        $user = $this->c->auth->user();
        $dept = $this->c->deptRepo->findByName($req->query('department'));
        $source = $req->query('source');
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            return Response::json(['success' => false, 'error' => 'Department access denied.'], 403);
        }
        if ($source !== 'All Department Contacts' && !in_array($source, SourceCatalog::CANONICAL_SOURCES, true)) {
            return Response::json(['success' => false, 'error' => 'Choose a valid lead data source.'], 422);
        }
        $filters = ['department_id' => (int) $dept['id']];
        if ($source !== 'All Department Contacts') {
            $filters['source'] = $source;
        }
        $ids = $this->c->leadRepo->findIdsForFilter($filters, 500);
        $rows = $this->c->leadRepo->findByIdsInDepartment($ids, (int) $dept['id']);
        $contacts = array_map(static fn (array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'phone_e164' => (string) $row['phone_e164'],
            'department_name' => (string) $row['department_name'],
        ], $rows);
        return Response::json(['success' => true, 'contacts' => $contacts]);
    }

    public function launch(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');
        $agentId = $req->postString('launch_agent_id');

        $res = $this->c->campaignService->launchCampaign(
            $cid,
            $agentId,
            $scopedDept,
            (int) ($user['id'] ?? 0),
            (string) ($user['username'] ?? ''),
            $req->ip()
        );
        if (!$res['ok']) {
            $_SESSION['flash_err'] = $res['error'] ?? 'Launch failed.';
            return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
        }

        $dispatch = $this->dispatchCampaignNow($cid, $scopedDept);
        if ($dispatch['sent'] > 0) {
            $_SESSION['flash_msg'] = "Campaign launched: {$dispatch['sent']} call(s) started immediately; remaining contacts are queued for background dialing within IST calling hours.";
        } elseif (($dispatch['last_error'] ?? '') !== '') {
            $_SESSION['flash_err'] = 'Campaign queued, but no call started: ' . $dispatch['last_error'];
        } else {
            $_SESSION['flash_msg'] = $res['message'] ?? 'Campaign launched.';
        }
        return Response::redirect($this->safeRedirectTarget($req, $deptName));
    }

    public function toggle(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');

        $res = $this->c->campaignService->togglePauseResume($cid, $scopedDept, (int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), $req->ip());
        if ($res['ok']) {
            $msg = 'Campaign status changed to ' . ucfirst((string) $res['new_status']) . '.';
            if (($res['new_status'] ?? '') === CampaignState::ACTIVE) {
                $dispatch = $this->dispatchCampaignNow($cid, $scopedDept);
                if ($dispatch['sent'] > 0) {
                    $msg .= " {$dispatch['sent']} call(s) started immediately.";
                } elseif (!empty($dispatch['last_error'])) {
                    $_SESSION['flash_err'] = $msg . ' Waiting to dial: ' . $dispatch['last_error'];
                    return Response::redirect($this->safeRedirectTarget($req, $deptName));
                }
            }
            $_SESSION['flash_msg'] = $msg;
        } else {
            $_SESSION['flash_err'] = $res['error'] ?? 'Unable to update campaign.';
        }
        return Response::redirect($this->safeRedirectTarget($req, $deptName));
    }

    public function schedule(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');
        $date = $req->postString('schedule_date');
        $time = $req->postString('schedule_time');

        $res = $this->c->campaignService->scheduleCampaign($cid, $date, $time, $scopedDept, (int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), $req->ip(), $req->postString('schedule_agent_id'));
        $_SESSION[$res['ok'] ? 'flash_msg' : 'flash_err'] = $res['ok']
            ? "Campaign scheduled for {$date} {$time} IST."
            : ($res['error'] ?? 'Schedule failed.');
        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
    }

    public function edit(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');
        $name = $req->postString('name');
        $audience = $req->postString('target_audience');
        $limit = (int) $req->postString('daily_limit', '250');
        $conc = (int) $req->postString('concurrency', '3');

        if ($cid > 0 && $name !== '' && $audience !== '') {
            if ($this->c->campaignRepo->updateDetails($cid, $name, $audience, $limit, $conc, $scopedDept)) {
                $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'campaign_edited', 'campaign', (string) $cid, ['name' => $name], $req->ip());
                $_SESSION['flash_msg'] = 'Campaign updated.';
            }
        }
        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
    }

    public function delete(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');

        if ($cid > 0 && $this->c->campaignRepo->delete($cid, $scopedDept)) {
            $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'campaign_deleted', 'campaign', (string) $cid, [], $req->ip());
            $_SESSION['flash_msg'] = 'Campaign deleted.';
        }
        return Response::redirect($this->safeRedirectTarget($req, $deptName));
    }

    private function finishCreatedCampaign(Request $req, int $campaignId, int $departmentId, string $deptName, string $createdMessage): Response
    {
        if ($req->postString('campaign_action') !== 'launch') {
            $_SESSION['flash_msg'] = $createdMessage . ' Saved as Draft.';
            return Response::redirect('/campaigns?department=' . rawurlencode($deptName));
        }

        $user = $this->c->auth->user();
        $result = $this->c->campaignService->launchCampaign(
            $campaignId,
            $req->postString('launch_agent_id'),
            $departmentId,
            (int) ($user['id'] ?? 0),
            (string) ($user['username'] ?? ''),
            $req->ip()
        );
        if (!$result['ok']) {
            $_SESSION['flash_err'] = $createdMessage . ' Saved as Draft; launch needs attention: ' . ($result['error'] ?? 'Unknown error.');
            return Response::redirect('/campaigns?department=' . rawurlencode($deptName));
        }

        $dispatch = $this->dispatchCampaignNow($campaignId, $departmentId);
        if ($dispatch['sent'] > 0) {
            $_SESSION['flash_msg'] = $createdMessage . " Campaign launched: {$dispatch['sent']} call(s) started; the rest are queued within IST calling hours.";
        } elseif (($dispatch['last_error'] ?? '') !== '') {
            $_SESSION['flash_err'] = $createdMessage . ' Campaign queued, but the first call could not start: ' . $dispatch['last_error'];
        } else {
            $_SESSION['flash_msg'] = $createdMessage . ' Campaign launched; calls are queued within IST calling hours.';
        }
        return Response::redirect('/campaigns?department=' . rawurlencode($deptName));
    }

    private function safeRedirectTarget(Request $req, string $deptName): string
    {
        $target = trim($req->postString('redirect_to'));
        if ($target !== '' && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return $target;
        }
        return '/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : '');
    }

    /**
     * Dispatch an initial bounded batch immediately so campaigns start dialing on launch/resume
     * without waiting for the next background worker cron tick.
     *
     * @return array{sent: int, waiting: int, failed: int, reclaimed: int, last_error: string}
     */
    private function dispatchCampaignNow(int $campaignId, ?int $scopedDeptId): array
    {
        try {
            $this->c->jobRepo->releaseCampaignDelayedJobs($campaignId);
            $campaign = $this->c->campaignRepo->findById($campaignId, $scopedDeptId);
            $concurrency = max(1, (int) ($campaign['concurrency'] ?? 3));
            $initialBatch = min($concurrency, 5);
            return $this->c->dispatchService->dispatchDueJobs($initialBatch, '', $campaignId);
        } catch (\Throwable $e) {
            $this->c->logger->error('Immediate campaign dispatch failed', [
                'campaign_id' => $campaignId,
                'error' => $e->getMessage(),
            ]);
            return ['sent' => 0, 'waiting' => 0, 'failed' => 0, 'reclaimed' => 0, 'last_error' => 'Immediate dispatch failed; check the server log.'];
        }
    }

    /**
     * @param array<string, mixed>|null $user
     */
    private function resolveScopedDeptId(string $deptName, ?array $user): ?int
    {
        if ($deptName !== '') {
            $d = $this->c->deptRepo->findByName($deptName);
            return $d ? (int) $d['id'] : -1;
        }
        if ($user !== null && !RbacPolicy::isAdmin($user) && !empty($user['department_id'])) {
            return (int) $user['department_id'];
        }
        return null;
    }
}
