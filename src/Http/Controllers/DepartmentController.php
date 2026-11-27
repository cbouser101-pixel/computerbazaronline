<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Security\RbacPolicy;

final class DepartmentController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function show(Request $req): Response
    {
        $name = $req->query('name', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($name);
        if ($dept === null) {
            return Response::html($this->c->view->render('errors/404', [
                'pageTitle' => 'Department Not Found',
                'user' => $this->c->auth->user(),
                'departments' => $this->c->deptRepo->allEnabledWithCounts(),
                'cspNonce' => $this->c->cspNonce,
            ]), 404);
        }

        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            return Response::html($this->c->view->render('errors/403', [
                'pageTitle' => 'Access Denied',
                'user' => $user,
                'departments' => $this->c->deptRepo->allEnabledWithCounts(),
                'cspNonce' => $this->c->cspNonce,
            ]), 403);
        }

        $deptId = (int) $dept['id'];
        $allowedStages = StageCatalog::stagesFor((string) $dept['name']);
        $stageFilter = $req->query('stage', $req->query('status'));
        if ($stageFilter !== '' && !in_array($stageFilter, $allowedStages, true)) {
            $stageFilter = '';
        }
        $q = $req->query('q');

        $dir = $this->c->leadRepo->searchDirectory([
            'department_id' => $deptId,
            'stage' => $stageFilter,
            'q' => $q,
        ], 1, 200);

        return Response::html($this->c->view->render('departments/show', [
            'pageTitle' => $dept['name'] . ' Workspace',
            'activeNav' => 'dept:' . $dept['slug'],
            'dept' => $dept,
            'allowedStages' => $allowedStages,
            'stageFilter' => $stageFilter,
            'search' => $q,
            'stats' => $this->c->leadRepo->departmentStats($deptId),
            'stageCounts' => $this->c->leadRepo->stageCounts($deptId),
            'leads' => $dir['rows'],
            'allDepartments' => $this->c->deptRepo->allEnabledWithCounts(),
            'user' => $user,
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function updateStage(Request $req): Response
    {
        $deptName = $req->postString('department', $req->query('name'));
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null) {
            return Response::redirect('/departments');
        }
        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/departments');
        }

        $leadId = (int) $req->postString('lead_id', '0');
        $newStage = $req->postString('department_stage');
        if ($leadId > 0 && StageCatalog::isValidStageFor((string) $dept['name'], $newStage)) {
            $ok = $this->c->leadRepo->updateStage($leadId, (int) $dept['id'], (string) $dept['name'], $newStage);
            if ($ok && $dept['name'] === 'HR Interview') {
                $this->c->interviewRepo->syncStageFromLead($leadId, $newStage);
            }
            if ($ok) {
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_stage_updated', 'lead', (string) $leadId, ['department' => $dept['name'], 'stage' => $newStage], $req->ip());
                $_SESSION['flash_msg'] = 'Stage updated to ' . $newStage . '.';
            }
        }
        return Response::redirect('/department?name=' . rawurlencode((string) $dept['name']));
    }

    public function moveDepartment(Request $req): Response
    {
        $fromName = $req->postString('department', $req->query('name'));
        $toName = $req->postString('target_department');
        $fromDept = $this->c->deptRepo->findByName($fromName);
        $toDept = $this->c->deptRepo->findByName($toName);
        if ($fromDept === null || $toDept === null) {
            return Response::redirect('/departments');
        }
        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $fromDept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/departments');
        }

        $leadId = (int) $req->postString('lead_id', '0');
        if ($leadId > 0) {
            $initialStage = StageCatalog::initialStageFor((string) $toDept['name']);
            if ($this->c->leadRepo->moveDepartment($leadId, (int) $fromDept['id'], (int) $toDept['id'], $initialStage)) {
                if ($toDept['name'] === 'HR Interview') {
                    $this->c->interviewRepo->ensureForLead($leadId, 'Today Total', 'Moved to HR Interview from ' . $fromDept['name']);
                }
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_department_moved', 'lead', (string) $leadId, ['from' => $fromDept['name'], 'to' => $toDept['name']], $req->ip());
                $_SESSION['flash_msg'] = 'Contact moved to ' . $toDept['name'] . '.';
            }
        }
        return Response::redirect('/department?name=' . rawurlencode((string) $fromDept['name']));
    }

    public function settings(Request $req): Response
    {
        return Response::html($this->c->view->render('departments/settings', [
            'pageTitle' => 'Calling & Agent Setup',
            'activeNav' => 'dept_settings',
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function saveSettings(Request $req): Response
    {
        $names = $req->post('name', []);
        $starts = $req->post('calling_start', []);
        $ends = $req->post('calling_end', []);
        $agents = $req->post('agent_id', []);
        $autoCalls = $req->post('auto_call_enabled', []);

        $saved = 0;
        if (is_array($names)) {
            foreach ($names as $idx => $nameRaw) {
                $dept = $this->c->deptRepo->findByName(trim((string) $nameRaw));
                if ($dept === null) {
                    continue;
                }
                $start = trim((string) ($starts[$idx] ?? '09:00'));
                $end = trim((string) ($ends[$idx] ?? '18:00'));
                $agent = trim((string) ($agents[$idx] ?? ''));
                $auto = !empty($autoCalls[$idx]);
                if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start) || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end)) {
                    continue;
                }
                $this->c->deptRepo->updateSettings((int) $dept['id'], $start, $end, $agent, $auto);
                $saved++;
            }
        }
        $user = $this->c->auth->user();
        $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'department_settings_updated', 'department', 'all', ['saved' => $saved], $req->ip());
        $_SESSION['flash_msg'] = "Saved calling windows and agent settings for {$saved} departments.";
        return Response::redirect('/department-settings');
    }
}
