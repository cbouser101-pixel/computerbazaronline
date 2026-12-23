<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

final class InterviewController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $syncStatus = PHP_SAPI !== 'cli'
            ? $this->c->syncService->syncStampStatus(60, $this->c->rootPath . '/storage/vozon_sync.stamp')
            : null;
        $dept = $this->c->deptRepo->findByName('HR Interview');
        $deptId = $dept ? (int) $dept['id'] : 0;
        $stageFilter = $req->query('stage');
        if ($stageFilter !== '' && !in_array($stageFilter, ['Today Total', 'Today Interview Done'], true) && !in_array($stageFilter, StageCatalog::INTERVIEW_STAGES, true)) {
            $stageFilter = '';
        }
        $sourceFilter = trim($req->query('source'));
        if ($sourceFilter !== '') {
            $sourceFilter = SourceCatalog::normalize($sourceFilter);
        }
        $scheduledDate = trim($req->query('scheduled_date', $req->query('date_from')));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
            $scheduledDate = '';
        }
        if ($stageFilter === 'Today Total' && $scheduledDate === '') {
            $scheduledDate = \LeadOps\Core\Clock::istTodayDate();
        }
        if ($stageFilter === 'Pending Scheduling') {
            $scheduledDate = '';
        }
        $interestDate = trim($req->query('interest_date'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $interestDate)) {
            $interestDate = '';
        }
        $callFilter = trim($req->query('call_filter'));
        if (!in_array($callFilter, ['received', 'today_not_received'], true)) {
            $callFilter = '';
        }
        if ($callFilter !== '') {
            $stageFilter = '';
        }
        $search = $req->query('q');
        $branchFilter = trim($req->query('branch'));
        if (!in_array($branchFilter, StageCatalog::INTERVIEW_BRANCHES, true)) {
            $branchFilter = '';
        }

        $interviewBoard = $this->c->interviewRepo->filteredBoardCounts('', $sourceFilter, $search, $scheduledDate, null, $interestDate, $branchFilter);
        $counts = $this->c->interviewRepo->summaryCounts($sourceFilter, $search, $scheduledDate, $interestDate, $interviewBoard, $branchFilter);
        $pendingInterviewCount = $scheduledDate === ''
            ? (int) ($counts['Pending Scheduling'] ?? 0)
            : $this->c->interviewRepo->filteredBoardCounts('Pending Scheduling', $sourceFilter, $search, '', null, $interestDate, $branchFilter)['total'];
        $interviewCallFilters = ['lead_ids' => $interviewBoard['lead_ids']];
        $interviewCallAll = $this->c->callRepo->scopedOutcomeSummary(null, $interviewCallFilters);
        $interviewCallToday = $this->c->callRepo->scopedOutcomeSummary(null, $interviewCallFilters + ['date_preset' => 'today']);
        $rows = $this->c->interviewRepo->listFiltered($stageFilter, 500, $sourceFilter, $search, $scheduledDate, $interestDate, $callFilter, $branchFilter);
        $phoneCallCounts = $this->c->callRepo->countByPhones(array_map(static fn (array $r): string => (string) ($r['phone'] ?? ''), $rows));
        $campaigns = $deptId > 0 ? $this->c->campaignRepo->listAll($deptId, 'all', '') : [];
        $recentCalls = $deptId > 0 ? $this->c->callRepo->recentWithLeads($deptId, 15) : [];

        $ivSources = $this->c->interviewRepo->distinctSources();
        if ($ivSources === []) {
            $ivSources = SourceCatalog::CANONICAL_SOURCES;
        }
        return Response::html($this->c->view->render('departments/hr_interview', [
            'pageTitle' => 'HR Interview Pipeline',
            'activeNav' => 'dept:hr-interview',
            'dept' => $dept ?? ['id' => 0, 'name' => 'HR Interview', 'slug' => 'hr-interview', 'vozon_agent_id' => '', 'calling_start' => '09:00', 'calling_end' => '18:00', 'auto_call_enabled' => 1],
            'stageFilter' => $stageFilter,
            'sourceFilter' => $sourceFilter,
            'scheduledDate' => $scheduledDate,
            'interestDate' => $interestDate,
            'callFilter' => $callFilter,
            'branchFilter' => $branchFilter,
            'branches' => StageCatalog::INTERVIEW_BRANCHES,
            'phoneCallCounts' => $phoneCallCounts,
            'search' => $search,
            'counts' => $counts,
            'interviewBoard' => $interviewBoard,
            'pendingInterviewCount' => $pendingInterviewCount,
            'syncStatus' => $syncStatus,
            'interviewCallAll' => $interviewCallAll,
            'interviewCallToday' => $interviewCallToday,
            'activityVersion' => $this->c->interviewRepo->activityVersion(),
            'interviews' => $rows,
            'recentCalls' => $recentCalls,
            'stages' => StageCatalog::INTERVIEW_STAGES,
            'sources' => $ivSources,
            'campaigns' => $campaigns,
            'stats' => $deptId > 0 ? $this->c->leadRepo->departmentStats($deptId) : ['total' => 0, 'added_today' => 0, 'today_calls' => 0, 'yesterday_calls' => 0, 'pending' => 0],
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function liveStatus(Request $req): Response
    {
        $user = $this->c->auth->user();
        $department = $this->c->deptRepo->findByName('HR Interview');
        if ($user === null || $department === null || !RbacPolicy::canAccessDepartment($user, (int) $department['id'])) {
            return Response::json(['error' => 'Access denied'], 403);
        }
        if (PHP_SAPI !== 'cli' && $this->c->callAnalysisService->pendingCount() > 0) {
            $this->c->callAnalysisService->processPending(8);
        }
        return Response::json([
            'counts' => $this->c->interviewRepo->summaryCounts(),
            'call_funnel' => $this->c->interviewRepo->hrCallingFunnel(),
            'version' => $this->c->interviewRepo->activityVersion(),
        ]);
    }

    public function update(Request $req): Response
    {
        $user = $this->c->auth->user();
        $id = (int) $req->postString('interview_id', '0');
        $stage = $req->postString('stage');
        $branch = $req->postString('branch');
        $date = $req->postString('scheduled_date');
        $time = $req->postString('scheduled_time');
        $notes = Sanitizer::cleanMultiline($req->postString('interview_notes'), 2000);

        if ($id > 0 && $this->c->interviewRepo->updateInterview($id, $stage, $date !== '' ? $date : null, $time !== '' ? $time : null, $notes, $branch)) {
            $leadIdRow = $this->c->db->pdo()->prepare('SELECT `lead_id` FROM `interviews` WHERE `id` = ? LIMIT 1');
            $leadIdRow->execute([$id]);
            $ivLeadId = (int) ($leadIdRow->fetchColumn() ?: 0);
            if ($ivLeadId > 0) {
                $this->c->orderAutomationService->synchronizeInterviewConfirmation($ivLeadId);
            }
            $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'interview_updated', 'interview', (string) $id, ['stage' => $stage, 'branch' => $branch, 'date' => $date], $req->ip());
            $_SESSION['flash_msg'] = "Interview #{$id} updated to '{$stage}'.";
        } else {
            $_SESSION['flash_err'] = 'Could not update interview record.';
        }

        $redirectTo = trim($req->postString('redirect_to'));
        if ($redirectTo !== '' && str_starts_with($redirectTo, '/') && !str_starts_with($redirectTo, '//')) {
            return Response::redirect($redirectTo);
        }
        $returnStage = $req->postString('return_stage');
        return Response::redirect('/department?name=HR+Interview' . ($returnStage !== '' ? '&stage=' . rawurlencode($returnStage) : ''));
    }
}
