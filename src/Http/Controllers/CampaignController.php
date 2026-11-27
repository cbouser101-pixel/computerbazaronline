<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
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

        // Available real leads per channel for wizard preview
        $leadsBySource = [];
        foreach (SourceCatalog::CANONICAL_SOURCES as $src) {
            $dir = $this->c->leadRepo->searchDirectory(['department_id' => (int) ($deptId ?? 0), 'source' => $src], 1, 200);
            $leadsBySource[$src] = array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'name' => (string) $r['name'],
                'phone' => (string) $r['phone_e164'],
                'email' => (string) $r['email'],
                'department' => (string) $r['department_name'],
            ], $dir['rows']);
        }

        return Response::html($this->c->view->render('campaigns/index', [
            'pageTitle' => $selectedDept ? ($selectedDept['name'] . ' Voice Campaigns') : 'Executive Voice Campaigns',
            'activeNav' => $selectedDept ? 'dept:' . $selectedDept['slug'] : 'campaigns',
            'selectedDept' => $selectedDept,
            'allCampaigns' => $allCampaigns,
            'campaigns' => $filtered,
            'statusFilter' => $statusFilter,
            'search' => $search,
            'leadsBySource' => $leadsBySource,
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
        $dept = $this->c->deptRepo->findByName($deptName !== '' ? $deptName : 'HR Calling');
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Valid department access is required.';
            return Response::redirect('/campaigns');
        }

        $rawIds = json_decode($req->postString('contact_ids_json', '[]'), true);
        $leadIds = is_array($rawIds) ? array_map('intval', $rawIds) : [];

        $res = $this->c->campaignService->createCampaign([
            'department_id' => (int) $dept['id'],
            'name' => $req->postString('name'),
            'target_audience' => $req->postString('target_audience'),
            'source_channel' => $req->postString('data_type'),
            'daily_limit' => (int) $req->postString('daily_limit', '250'),
            'concurrency' => (int) $req->postString('concurrency', '3'),
            'retry_attempts' => (int) $req->postString('retry_attempts', '1'),
            'retry_delay_hours' => (int) $req->postString('retry_delay_hours', '24'),
            'first_message_mode' => $req->postString('first_message_mode', 'model-generated'),
            'detect_voicemail' => $req->postString('detect_voicemail') === '1',
        ], $leadIds, (int) $user['id'], (string) $user['username'], $req->ip());

        if (!$res['ok']) {
            $_SESSION['flash_err'] = $res['error'] ?? 'Could not create campaign.';
        } else {
            if ($req->postString('source_selection') === 'directory' && !empty($res['campaign_id'])) {
                $_SESSION['auto_launch_campaign_id'] = (int) $res['campaign_id'];
            }
            $_SESSION['flash_msg'] = 'Campaign created as Draft and ready for launch.';
        }

        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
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
        $_SESSION[$res['ok'] ? 'flash_msg' : 'flash_err'] = $res['ok'] ? ($res['message'] ?? 'Campaign launched.') : ($res['error'] ?? 'Launch failed.');
        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
    }

    public function toggle(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');

        $res = $this->c->campaignService->togglePauseResume($cid, $scopedDept, (int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), $req->ip());
        $_SESSION[$res['ok'] ? 'flash_msg' : 'flash_err'] = $res['ok']
            ? ('Campaign status changed to ' . ucfirst((string) $res['new_status']) . '.')
            : ($res['error'] ?? 'Unable to update campaign.');
        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
    }

    public function schedule(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department');
        $scopedDept = $this->resolveScopedDeptId($deptName, $user);
        $cid = (int) $req->postString('campaign_id', '0');
        $date = $req->postString('schedule_date');
        $time = $req->postString('schedule_time');

        $res = $this->c->campaignService->scheduleCampaign($cid, $date, $time, $scopedDept, (int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), $req->ip());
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
        return Response::redirect('/campaigns' . ($deptName !== '' ? '?department=' . rawurlencode($deptName) : ''));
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
