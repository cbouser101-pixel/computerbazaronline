<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Department\StageCatalog;

final class DashboardController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $timeframe = $req->query('timeframe', 'all');
        $data = $this->c->analyticsService->executiveMatrices($timeframe);
        $recentCalls = $this->c->callRepo->recentWithLeads(null, 15);
        $vozonAgents = $this->c->vozon->isConfigured() ? ($this->c->vozon->listAgents()['agents'] ?? []) : [];
        return Response::html($this->c->view->render('dashboard/index', [
            'pageTitle' => 'Executive Performance Matrices',
            'activeNav' => 'index',
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'data' => $data,
            'recentCalls' => $recentCalls,
            'vozonAgents' => $vozonAgents,
            'dbDriver' => $this->c->db->driver(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function performance(Request $req): Response
    {
        $timeframe = $req->query('timeframe', 'all');
        $data = $this->c->analyticsService->executiveMatrices($timeframe);
        return Response::html($this->c->view->render('dashboard/performance', [
            'pageTitle' => 'Full Analytics',
            'activeNav' => 'performance',
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'data' => $data,
            'dbDriver' => $this->c->db->driver(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function departments(Request $req): Response
    {
        $data = $this->c->analyticsService->executiveMatrices('all');
        return Response::html($this->c->view->render('dashboard/departments', [
            'pageTitle' => 'Departments Hub',
            'activeNav' => 'departments',
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'groups' => StageCatalog::GROUPS,
            'businessOverview' => $data['business_overview'],
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function workspace(Request $req): Response
    {
        $groupKey = $req->query('group', 'hr');
        $groups = StageCatalog::GROUPS;
        if (!isset($groups[$groupKey])) {
            return Response::redirect('/departments');
        }
        $group = $groups[$groupKey];
        $depts = $this->c->deptRepo->findByGroup($groupKey);
        $recentLeads = $this->c->leadRepo->recentForDepartmentGroup($groupKey, 15);
        $agg = ['total' => 0, 'added_today' => 0, 'pending' => 0];
        foreach ($depts as $d) {
            $st = $this->c->leadRepo->departmentStats((int) $d['id']);
            $agg['total'] += $st['total'];
            $agg['added_today'] += $st['added_today'];
            $agg['pending'] += $st['pending'];
        }

        return Response::html($this->c->view->render('dashboard/workspace', [
            'pageTitle' => $group['label'] . ' Workspace',
            'activeNav' => 'departments',
            'currentGroupKey' => $groupKey,
            'group' => $group,
            'groupDepartments' => $depts,
            'agg' => $agg,
            'recentLeads' => $recentLeads,
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }
}
