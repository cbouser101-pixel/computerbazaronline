<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Clock;
use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Department\OrderAgentRouting;
use LeadOps\Domain\Department\SharedAgentGroups;
use LeadOps\Domain\Lead\SourceCatalog;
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
        if (strcasecmp(trim($name), 'Failed Payment') === 0) {
            $name = 'Field Payment';
        }
        $dept = $this->c->deptRepo->findByName($name);
        if ($dept === null && in_array($name, ['B2B Order', 'Final Customer Sales', 'RTO'], true)) {
            $this->c->deptRepo->seedDefaults();
            $dept = $this->c->deptRepo->findByName($name);
        }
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
        $deptName = (string) $dept['name'];
        if (strcasecmp($deptName, 'Complaints') === 0) {
            return Response::redirect('/department?name=Feedback&sub_type=Complaints');
        }
        $syncStatus = null;
        if (PHP_SAPI !== 'cli' && in_array($deptName, ['HR Calling', 'HR Interview'], true)) {
            $syncStatus = $this->c->syncService->syncStampStatus(5, $this->c->rootPath . '/storage/vozon_sync.stamp');
        }
        $sourceFilter = trim($req->query('source'));
        if ($sourceFilter !== '') {
            $sourceFilter = SourceCatalog::normalize($sourceFilter);
        }
        $datePreset = $req->query('date_preset');
        if (!in_array($datePreset, ['today', 'yesterday', '7d', '30d'], true)) {
            $datePreset = '';
        }
        $dateFrom = trim($req->query('date_from'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
            $dateFrom = '';
        }
        $dateTo = trim($req->query('date_to'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
            $dateTo = '';
        }
        if ($dateFrom !== '' || $dateTo !== '') {
            $datePreset = '';
        }
        $sort = $req->query('sort', 'latest_call');
        if (!in_array($sort, ['latest_call', 'id_desc', 'id_asc', 'name_asc', 'duration_desc'], true)) {
            $sort = 'latest_call';
        }
        $dateMode = $deptName === 'HR Calling' && $req->query('date_mode') === 'call' ? 'call' : 'activity';
        $calMonth = trim($req->query('cal_month'));
        if (!preg_match('/^\d{4}-\d{2}$/', $calMonth)) {
            $calMonth = substr($dateFrom !== '' ? $dateFrom : Clock::istTodayDate(), 0, 7);
        }
        $showCalendar = $req->query('cal') === '1';
        $q = $req->query('q');

        // Unified HR Interview Workspace
        if ($deptName === 'HR Interview') {
            $ivStage = $req->query('stage');
            if ($ivStage !== '' && !in_array($ivStage, ['Today Total', 'Today Interview Done'], true) && !in_array($ivStage, StageCatalog::INTERVIEW_STAGES, true)) {
                $ivStage = '';
            }
            $scheduledDate = trim($req->query('scheduled_date', $dateFrom));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $scheduledDate)) {
                $scheduledDate = '';
            }
            if ($ivStage === 'Today Total' && $scheduledDate === '') {
                $scheduledDate = Clock::istTodayDate();
            }
            $interestDate = trim($req->query('interest_date'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $interestDate)) {
                $interestDate = '';
            }
            $callFilter = trim($req->query('call_filter'));
            if (!in_array($callFilter, ['received', 'today_not_received', 'failed'], true)) {
                $callFilter = '';
            }
            if ($callFilter !== '') {
                $ivStage = '';
            }
            $branchFilter = trim($req->query('branch'));
            if (!in_array($branchFilter, StageCatalog::INTERVIEW_BRANCHES, true)) {
                $branchFilter = '';
            }
            $interviewBoard = $this->c->interviewRepo->filteredBoardCounts('', $sourceFilter, $q, $scheduledDate, null, $interestDate, $branchFilter);
            $counts = $this->c->interviewRepo->summaryCounts($sourceFilter, $q, $scheduledDate, $interestDate, $interviewBoard, $branchFilter);
            $pendingInterviewCount = $scheduledDate === ''
                ? (int) ($counts['Pending Scheduling'] ?? 0)
                : $this->c->interviewRepo->filteredBoardCounts('Pending Scheduling', $sourceFilter, $q, '', null, $interestDate, $branchFilter)['total'];
            $interviewCallFilters = ['lead_ids' => $interviewBoard['lead_ids']];
            $interviewCallAll = $this->c->callRepo->scopedOutcomeSummary(null, $interviewCallFilters);
            $interviewCallToday = $this->c->callRepo->scopedOutcomeSummary(null, $interviewCallFilters + ['date_preset' => 'today']);
            $interviews = $this->c->interviewRepo->listFiltered($ivStage, 500, $sourceFilter, $q, $scheduledDate, $interestDate, $callFilter, $branchFilter);
            if ($req->query('export') === 'csv') {
                $exportRows = $this->c->interviewRepo->listFiltered($ivStage, 5000, $sourceFilter, $q, $scheduledDate, $interestDate, $callFilter, $branchFilter);
                $csvRows = [];
                foreach ($exportRows as $er) {
                    $csvRows[] = [
                        (string) ($er['lead_id'] ?? ''),
                        (string) ($er['name'] ?? ''),
                        (string) ($er['phone'] ?? ''),
                        (string) ($er['city'] ?? ''),
                        (string) ($er['source'] ?? ''),
                        (string) ($er['branch'] ?? ''),
                        (string) ($er['stage'] ?? ''),
                        (string) ($er['scheduled_date'] ?? ''),
                        (string) ($er['scheduled_time'] ?? ''),
                        (string) ($er['interview_notes'] ?? ($er['ai_notes'] ?? '')),
                    ];
                }
                return Response::csv(
                    'hr_interview_' . Clock::istTodayDate() . '.csv',
                    ['Lead ID', 'Name', 'Phone', 'City', 'Source', 'Branch', 'Stage', 'Scheduled Date', 'Scheduled Time', 'Notes'],
                    $csvRows
                );
            }
            $interviewFilterCounts = [];
            foreach (array_merge(['', 'Today Total', 'Today Interview Done'], StageCatalog::INTERVIEW_STAGES) as $targetStage) {
                $stageDate = $targetStage === 'Pending Scheduling' ? '' : $scheduledDate;
                $interviewFilterCounts[$targetStage] = $this->c->interviewRepo->listFiltered($targetStage, 1, $sourceFilter, $q, $stageDate, $interestDate, '', $branchFilter, true)[0]['total'];
            }
            foreach (['received', 'today_not_received', 'failed'] as $targetCall) {
                $interviewFilterCounts[$targetCall] = $this->c->interviewRepo->listFiltered('', 1, $sourceFilter, $q, $scheduledDate, $interestDate, $targetCall, $branchFilter, true)[0]['total'];
            }
            $interviewFilterCounts['today'] = $this->c->interviewRepo->listFiltered('', 1, $sourceFilter, $q, Clock::istTodayDate(), $interestDate, '', $branchFilter, true)[0]['total'];
            $interviewFilterCounts['all_interest'] = $this->c->interviewRepo->listFiltered('', 1, $sourceFilter, $q, '', '', '', $branchFilter, true)[0]['total'];
            $interviewFilterCounts['today_interest'] = $this->c->interviewRepo->listFiltered('', 1, $sourceFilter, $q, '', Clock::istTodayDate(), '', $branchFilter, true)[0]['total'];
            $campaigns = $this->c->campaignRepo->listAll($deptId, 'all', '');
            $recentCalls = $this->c->callRepo->recentWithLeads(
                $deptId,
                15,
                !empty($dept['vozon_agent_id']) ? ['agent_id' => (string) $dept['vozon_agent_id']] : []
            );
            $ivVozonAgents = [];
            $sharedOutboundPhone = '';
            if ($this->c->vozon->isConfigured()) {
                $ivAgentRes = $this->c->vozon->listAgents();
                $ivVozonAgents = $ivAgentRes['agents'] ?? [];
                $this->c->syncService->bindDiscoveredAgentsToDepartments($ivVozonAgents);
                $dept = $this->c->deptRepo->findByName($deptName) ?? $dept;
                $sharedOutboundPhone = $this->resolveSharedPhoneDisplay($ivVozonAgents, (string) ($dept['vozon_agent_id'] ?? ''));
            }

            $ivSources = array_values(array_unique(array_merge(
                $this->c->interviewRepo->distinctSources(),
                $this->c->leadRepo->sourcesForDepartment($deptId)
            )));
            sort($ivSources);
            $ivPhones = array_map(static fn (array $r): string => (string) ($r['phone'] ?? ''), $interviews);
            foreach ($recentCalls as $rc) {
                $ivPhones[] = (string) (strtolower((string) ($rc['direction'] ?? 'outbound')) === 'inbound'
                    ? ($rc['from_number'] ?: $rc['to_number'])
                    : ($rc['to_number'] ?: $rc['from_number']));
            }
            $phoneCallCounts = $this->c->callRepo->countByPhones($ivPhones);
            return Response::html($this->c->view->render('departments/hr_interview', [
                'pageTitle' => 'HR Interview Pipeline',
                'activeNav' => 'dept:' . $dept['slug'],
                'dept' => $dept,
                'vozonAgents' => $ivVozonAgents,
                'sharedOutboundPhone' => $sharedOutboundPhone,
                'stageFilter' => $ivStage,
                'sourceFilter' => $sourceFilter,
                'scheduledDate' => $scheduledDate,
                'interestDate' => $interestDate,
                'callFilter' => $callFilter,
                'branchFilter' => $branchFilter,
                'branches' => StageCatalog::INTERVIEW_BRANCHES,
                'search' => $q,
                'counts' => $counts,
                'interviewFilterCounts' => $interviewFilterCounts,
                'interviewBoard' => $interviewBoard,
                'pendingInterviewCount' => $pendingInterviewCount,
                'syncStatus' => $syncStatus,
                'interviewCallAll' => $interviewCallAll,
                'interviewCallToday' => $interviewCallToday,
                'activityVersion' => $this->c->interviewRepo->activityVersion(),
                'interviews' => $interviews,
                'recentCalls' => $recentCalls,
                'phoneCallCounts' => $phoneCallCounts,
                'stages' => StageCatalog::INTERVIEW_STAGES,
                'sources' => $ivSources,
                'campaigns' => $campaigns,
                'stats' => $this->c->leadRepo->departmentStats($deptId),
                'user' => $user,
                'departments' => $this->c->deptRepo->allEnabledWithCounts(),
                'deptPromptInfo' => $this->c->callAnalysisService->loadDepartmentPrompt($deptName),
                'deptAnalysisStats' => $this->c->callAnalysisService->departmentTranscriptStats($deptId),
                'deptPromptSubType' => '',
                'openAiConfigured' => $this->c->callAnalysisService->isConfigured(),
                'cspNonce' => $this->c->cspNonce,
            ]));
        }

        if ($deptName === 'Final Customer Sales') {
            $this->c->orderAutomationService->reconcileFinalCustomerSales(2000);
        }

        $vozonAgentResult = null;
        if ($this->c->vozon->isConfigured()) {
            $vozonAgentResult = $this->c->vozon->listAgents();
        }
        $vozonAgents = $vozonAgentResult['agents'] ?? [];
        $sharedOutboundPhone = $this->resolveSharedPhoneDisplay($vozonAgents, (string) ($dept['vozon_agent_id'] ?? ''));
        if ($vozonAgents !== []) {
            $this->c->syncService->bindDiscoveredAgentsToDepartments($vozonAgents);
            $dept = $this->c->deptRepo->findByName($deptName) ?? $dept;
            $sharedOutboundPhone = $this->resolveSharedPhoneDisplay($vozonAgents, (string) ($dept['vozon_agent_id'] ?? ''));
        }
        $vozonKeyRejected = (int) ($vozonAgentResult['http_code'] ?? 0) === 401;

        $allowedStages = StageCatalog::stagesFor($deptName);
        $rawOrigin = trim($req->query('origin'));
        $crmOnly = $rawOrigin === '' ? ($req->query('crm') === '1') : ($rawOrigin === 'crm');
        $originFilter = $crmOnly ? 'crm' : $rawOrigin;
        if (!in_array($originFilter, ['', 'crm', 'api', 'manual', 'csv', 'vozon'], true)) {
            $originFilter = '';
            $crmOnly = false;
        }
        $subType = trim($req->query('sub_type'));
        if ($deptName === 'Sales' && !in_array($subType, StageCatalog::SALES_TYPES, true)) {
            $subType = '';
        } elseif ($deptName === 'Parcel' && !in_array($subType, StageCatalog::PARCEL_TYPES, true)) {
            $subType = 'On the Way';
        } elseif ($deptName === 'Feedback' && !in_array($subType, StageCatalog::FEEDBACK_TYPES, true)) {
            $subType = '';
        } elseif ($deptName === 'Final Customer Sales' && !in_array($subType, StageCatalog::FINAL_SALES_TYPES, true)) {
            $subType = '';
        } elseif ($deptName === 'B2B Order' && !in_array($subType, StageCatalog::B2B_ORDER_TYPES, true)) {
            $subType = '';
        } elseif (!in_array($deptName, ['Sales', 'Parcel', 'Feedback', 'Final Customer Sales', 'B2B Order'], true)) {
            $subType = '';
        }
        if ($deptName === 'Parcel' && $subType === 'Hold') {
            $holdAgentId = OrderAgentRouting::agentId('Parcel', ['workflow_stage' => 'Hold'], 'Hold', (string) ($dept['vozon_agent_id'] ?? ''), $vozonAgents);
            $dept['vozon_agent_id'] = $holdAgentId;
            $sharedOutboundPhone = $this->resolveSharedPhoneDisplay($vozonAgents, $holdAgentId);
        } elseif ($vozonAgents !== [] && (SharedAgentGroups::isSalesSharedMember($deptName) || SharedAgentGroups::isFeedbackOrRto($deptName))) {
            $sharedAgentId = $this->resolveSharedDepartmentAgentForView($deptName, (string) ($dept['vozon_agent_id'] ?? ''), $vozonAgents);
            if ($sharedAgentId !== '') {
                $dept['vozon_agent_id'] = $sharedAgentId;
                $resolvedPhone = $this->resolveSharedPhoneDisplay($vozonAgents, $sharedAgentId);
                if ($resolvedPhone !== '') {
                    $sharedOutboundPhone = $resolvedPhone;
                }
            }
        }
        $stageFilter = $req->query('stage', $req->query('status'));
        $callStatusFilterPool = ($deptName === 'HR Calling' || $deptName === 'HR Interview')
            ? StageCatalog::CALL_STATUSES
            : array_values(array_filter(StageCatalog::CALL_STATUSES, static fn (string $s): bool => $s !== 'Interview Interested'));
        $extraFilterStages = array_unique(array_merge($callStatusFilterPool, ['Not Received / Call Failed', 'Unclear', 'Not Called', 'Queued', 'Scheduled Call', 'Call Due', 'Dispatch Failed', 'Today Not Received', 'Old Pending Followup', 'Retry Needed', 'Followup Due', 'Do Not Call'], $deptName === 'HR Calling' ? ['Calling', 'Answered'] : []));
        if ($stageFilter !== '' && !in_array($stageFilter, $extraFilterStages, true) && !in_array($stageFilter, $allowedStages, true)) {
            $stageFilter = '';
        }

        $hrInterviewDept = $deptName === 'HR Calling' ? $this->c->deptRepo->findByName('HR Interview') : null;
        $hrInterviewDeptId = $hrInterviewDept ? (int) $hrInterviewDept['id'] : null;

        $filters = [
            'department_id' => $deptId,
            'department_name' => $deptName,
            'sub_type' => $subType,
            'stage' => $stageFilter,
            'source' => $sourceFilter,
            'origin' => $originFilter,
            'date_preset' => $datePreset,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'date_mode' => $dateMode,
            'sort' => $sort,
            'q' => $q,
            'crm_only' => $crmOnly,
            'exclude_completed_interviews' => $deptName === 'HR Calling' && $crmOnly,
        ];
        if ($deptName === 'HR Calling') {
            unset($filters['department_id'], $filters['exclude_completed_interviews']);
            $filters['hr_calling_activity'] = $deptId;
            $filters['origin'] = $originFilter;
        }
        if ($req->query('export') === 'csv') {
            $exportRows = $this->c->leadRepo->exportDirectory($filters, 5000);
            $csvRows = [];
            foreach ($exportRows as $er) {
                $csvRows[] = [
                    (string) ($er['id'] ?? ''),
                    (string) ($er['name'] ?? ''),
                    (string) ($er['phone_e164'] ?? ''),
                    (string) ($er['email'] ?? ''),
                    (string) ($er['city'] ?? ''),
                    (string) ($er['source'] ?? ''),
                    (string) ($er['department_name'] ?? $deptName),
                    (string) ($er['department_stage'] ?? ''),
                    (string) ($er['call_status'] ?? ''),
                    (string) ($er['call_duration'] ?? 0),
                    (string) ($er['ai_notes'] ?? ''),
                    (string) ($er['interest_summary'] ?? ''),
                    Clock::formatUtcToIst((string) ($er['created_at'] ?? ''), 'Y-m-d H:i'),
                ];
            }
            $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '_', $deptName), '_'));
            return Response::csv(
                ($slug !== '' ? $slug : 'department') . '_' . Clock::istTodayDate() . '.csv',
                ['ID', 'Name', 'Phone', 'Email', 'City', 'Source', 'Department', 'Stage', 'Call Status', 'Duration (s)', 'Notes', 'Summary', 'Created (IST)'],
                $csvRows
            );
        }

        $view = $req->query('view');
        $isSalesParcelView = in_array($deptName, ['Sales', 'Parcel', 'Feedback', 'Field Payment', 'B2B Order', 'Final Customer Sales', 'RTO'], true);
        // HR Calling defaults to the call log workspace, unless CRM leads or contacts view is requested.
        $showRecentCalls = $deptName !== 'HR Calling' && !$crmOnly && $view === 'calls';
        $activityPage = max(1, min(10000, (int) $req->query('activity_page', '1')));
        $usesPagedCards = $deptName === 'HR Calling' || $isSalesParcelView;
        $activityPageSize = $usesPagedCards ? 50 : 200;
        $dir = $showRecentCalls
            ? ['rows' => [], 'total' => 0]
            : $this->c->leadRepo->searchDirectory($filters, $usesPagedCards ? $activityPage : 1, $activityPageSize);
        if ($usesPagedCards && $activityPage > max(1, (int) ceil((int) $dir['total'] / $activityPageSize))) {
            $activityPage = max(1, (int) ceil((int) $dir['total'] / $activityPageSize));
            $dir = $this->c->leadRepo->searchDirectory($filters, $activityPage, $activityPageSize);
        }
        $leadIds = array_map(static fn (array $r): int => (int) $r['id'], $dir['rows']);
        $callHistory = $showRecentCalls ? [] : $this->c->callRepo->historyForLeads($leadIds, $deptId);
        $interviewMap = $deptName === 'HR Calling' && !$showRecentCalls ? $this->c->leadRepo->interviewMapForLeads($leadIds) : [];

        $boundAgentId = trim((string) ($dept['vozon_agent_id'] ?? ''));
        $selectedAgentFilter = $boundAgentId !== '' ? $boundAgentId : trim($req->query('agent_id'));
        $callScopeDeptId = $deptId;
        $stats = $deptName === 'HR Calling'
            ? ['total' => 0, 'added_today' => 0, 'today_calls' => 0, 'yesterday_calls' => 0, 'pending' => 0, 'received' => 0, 'failed' => 0, 'not_received' => 0, 'interested' => 0, 'not_interested' => 0, 'wrong_number' => 0]
            : $this->c->leadRepo->departmentStats($deptId);
        $stageCounts = $deptName === 'HR Calling' ? [] : $this->c->leadRepo->stageCounts($deptId);
        $agentCallSummary = null;

        if ($deptName === 'HR Calling') {
            $callableCount = 0; // HR Calling call log dials only explicitly selected call cards.
        } elseif ($showRecentCalls) {
            $callableCount = $this->c->leadRepo->countForFilter($filters, true);
        } else {
            $callableCount = 0;
            foreach ($dir['rows'] as $row) {
                if ((int) ($row['do_not_call'] ?? 0) === 0) {
                    $plan = \LeadOps\Domain\Department\OrderWorkflow::callPlan($deptName, json_decode((string) ($row['custom_fields_json'] ?? '{}'), true) ?: [], (string) $row['department_stage']);
                    if (!$plan['eligible'] || ($deptName === 'Feedback' && $plan['run_after'] > Clock::utcNow())) {
                        continue;
                    }
                    $callableCount++;
                }
            }
        }

        $campaigns = $this->c->campaignRepo->listAll($deptId, 'all', '');
        $callLogFilters = ($showRecentCalls || $deptName === 'HR Calling') ? [
            'q' => $q,
            'source' => $sourceFilter,
            'origin' => $originFilter,
            $deptName === 'HR Calling' ? 'outcome_stage' : 'stage' => $stageFilter,
            'date_preset' => $datePreset,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'sort' => $sort,
            'exclude_completed_interviews' => false,
        ] : [];
        if ($selectedAgentFilter !== '') {
            $callLogFilters['agent_id'] = $selectedAgentFilter;
        }
        $allTimeCallsCount = null;
        $hrCallingBoard = null;
        $latestCallStartedAt = null;
        if ($deptName === 'HR Calling') {
            $summaryFilters = $callLogFilters;
            unset($summaryFilters['outcome_stage']);
            $agentCallSummary = $this->c->callRepo->outcomeSummary($callScopeDeptId, $selectedAgentFilter, $summaryFilters);
            foreach (StageCatalog::stagesFor($deptName) as $stageName) {
                $stageCounts[$stageName] = (int) ($agentCallSummary[$stageName] ?? 0);
            }
            foreach (['pending' => 'Pending Call', 'received' => 'Call Received', 'failed' => 'Call Failed',
                'not_received' => 'Not Received', 'interested' => 'Interview Interested',
                'not_interested' => 'Not Interested', 'wrong_number' => 'Wrong Number'] as $key => $stageName) {
                $stats[$key] = $stageCounts[$stageName];
            }
            $stats['today_calls'] = (int) $agentCallSummary['today_calls'];
            $stats['yesterday_calls'] = (int) $agentCallSummary['yesterday_calls'];
            $allTimeFilters = $summaryFilters;
            unset($allTimeFilters['date_preset'], $allTimeFilters['date_from'], $allTimeFilters['date_to']);
            $allTimeSummary = $datePreset === '' && $dateFrom === '' && $dateTo === ''
                ? $agentCallSummary
                : $this->c->callRepo->outcomeSummary($callScopeDeptId, $selectedAgentFilter, $allTimeFilters);
            $allTimeCallsCount = (int) $allTimeSummary['total'];
            $boardSummary = $agentCallSummary;
            $boardTodayFilters = $summaryFilters;
            unset($boardTodayFilters['date_from'], $boardTodayFilters['date_to']);
            $boardTodayFilters['date_preset'] = 'today';
            $boardLeadIds = (int) $boardSummary['total'] > 0
                ? $this->c->callRepo->leadIdsForRecentCalls($callScopeDeptId, $summaryFilters)
                : [];
            $hrCallingBoard = [
                'leads' => $this->c->leadRepo->hrCallingBoardCounts($sourceFilter, $q, $originFilter),
                'leads_in_calls' => (int) $dir['total'],
                'scope' => $boardSummary,
                'today' => $this->c->callRepo->scopedOutcomeSummary($callScopeDeptId, $boardTodayFilters),
                'interviews' => $this->c->interviewRepo->filteredBoardCounts('', '', '', '', $boardLeadIds),
            ];
            $latestCallStartedAt = $this->c->callRepo->latestStartedAt($callScopeDeptId, $selectedAgentFilter);
        }
        $liveSig = $this->c->callRepo->liveActivitySignature($callScopeDeptId, $selectedAgentFilter);
        $callAgents = [];
        $callPageSize = 50;
        $callPage = max(1, min(10000, (int) $req->query('call_page', '1')));
        $totalCallsCount = ($deptName === 'HR Calling' && $agentCallSummary !== null)
            ? ($stageFilter === '' ? (int) $agentCallSummary['total'] : (int) ($agentCallSummary[$stageFilter] ?? 0))
            : $this->c->callRepo->countRecentWithLeads($callScopeDeptId, $callLogFilters);
        $callPageCount = max(1, (int) ceil($totalCallsCount / $callPageSize));
        $callPage = min($callPage, $callPageCount);
        $recentCalls = $showRecentCalls
            ? $this->c->callRepo->recentWithLeads(
                $callScopeDeptId,
                $callPageSize,
                $callLogFilters,
                ($callPage - 1) * $callPageSize
            )
            : [];
        $calendarDays = [];
        if ($deptName !== 'HR Calling' && ($showCalendar || $dateFrom !== '')) {
            $calendarDays = $this->c->leadRepo->dailyCountsForMonth($deptId, $calMonth);
        }

        $deptSources = $this->c->leadRepo->sourcesForDepartment($deptId);
        if ($deptName === 'HR Calling') {
            $deptSources = array_values(array_unique(array_merge(
                $deptSources,
                $this->c->callRepo->distinctSourcesForDepartment($deptId)
            )));
            sort($deptSources);
        }

        $deptPhones = array_map(static fn (array $r): string => (string) ($r['phone_e164'] ?? ''), $dir['rows']);
        foreach ($recentCalls as $rc) {
            $deptPhones[] = (string) (strtolower((string) ($rc['direction'] ?? 'outbound')) === 'inbound'
                ? ($rc['from_number'] ?: $rc['to_number'])
                : ($rc['to_number'] ?: $rc['from_number']));
        }
        $phoneCallCounts = $this->c->callRepo->countByPhones(
            $deptPhones,
            in_array($deptName, ['HR Calling', 'HR Interview'], true) ? null : $deptId
        );
        $crmLeadsCount = $deptName === 'HR Calling'
            ? $this->c->leadRepo->countForFilter(['hr_calling_activity' => $deptId, 'origin' => 'crm'])
            : $this->c->leadRepo->countForFilter(array_merge($filters, [
                'stage' => '',
                'origin' => 'crm',
                'crm_only' => true,
                'date_preset' => '',
                'date_from' => '',
                'date_to' => '',
            ]));
        $crmSummary = $crmOnly
            ? $this->c->leadRepo->crmSummaryCounts($deptId, $filters, $deptName === 'HR Calling')
            : [];
        $hrActivitySummary = $deptName === 'HR Calling' ? $this->c->leadRepo->hrActivitySummary($filters) : [];
        $filterCounts = $hrActivitySummary;
        foreach (array_unique(array_merge($allowedStages, $extraFilterStages)) as $filterStage) {
            if (!array_key_exists($filterStage, $filterCounts)) {
                $filterCounts[$filterStage] = $this->c->leadRepo->countForFilter(array_merge($filters, ['stage' => $filterStage]));
            }
        }
        $filterCounts['total'] = $this->c->leadRepo->countForFilter(array_merge($filters, ['stage' => '']));
        $todayActivityFilters = array_merge($filters, ['stage' => '', 'date_preset' => 'today', 'date_from' => '', 'date_to' => '']);
        $todayActivitySummary = $deptName === 'HR Calling' ? $this->c->leadRepo->hrActivitySummary($todayActivityFilters) : [];
        $hrAllTimeCandidateCount = $deptName === 'HR Calling'
            ? $this->c->leadRepo->countForFilter(array_merge($filters, ['stage' => '', 'date_preset' => '', 'date_from' => '', 'date_to' => '']))
            : 0;
        $hrYesterdayCandidateCount = $deptName === 'HR Calling'
            ? $this->c->leadRepo->countForFilter(array_merge($filters, ['stage' => '', 'date_preset' => 'yesterday', 'date_from' => '', 'date_to' => '']))
            : 0;
        $salesParcelBoard = in_array($deptName, ['Sales', 'Parcel', 'Field Payment', 'B2B Order', 'Final Customer Sales', 'RTO', 'Feedback'], true)
            ? $this->c->leadRepo->salesParcelBoardCounts($filters)
            : [];
        $typeCounts = [];
        $typeList = match ($deptName) {
            'Sales' => ['', 'Sales Customer', 'Failed Payment'],
            'Feedback' => ['', 'Feedback', 'Complaints'],
            'Final Customer Sales' => ['', 'Sales', 'Failed Payment'],
            'B2B Order' => ['', 'On the Way', 'Old'],
            default => [],
        };
        foreach ($typeList as $type) {
            $typeCounts[$type] = $this->c->leadRepo->countForFilter(array_merge($filters, ['stage' => '', 'sub_type' => $type]));
        }

        $viewName = in_array($deptName, ['Sales', 'Parcel', 'Feedback', 'Field Payment', 'B2B Order', 'Final Customer Sales', 'RTO'], true) ? 'departments/sales_parcel' : 'departments/show';
        $queueSummary = $viewName === 'departments/sales_parcel' ? $this->c->jobRepo->departmentQueueSummary($deptId) : [];
        $promptSubType = $deptName === 'Parcel' ? ($subType === 'Hold' ? 'Hold' : 'On the Way') : '';
        $deptPromptInfo = $this->c->callAnalysisService->loadDepartmentPrompt($deptName, $promptSubType);
        $deptAnalysisStats = $this->c->callAnalysisService->departmentTranscriptStats($deptId, $deptName === 'Parcel' ? $promptSubType : '');
        $workerStamp = $this->c->rootPath . '/storage/worker-heartbeat.json';
        $workerHealth = is_file($workerStamp) ? (json_decode((string) file_get_contents($workerStamp), true) ?: []) : [];
        return Response::html($this->c->view->render($viewName, [
            'pageTitle' => $deptName . ' Lead Analyzer',
            'activeNav' => 'dept:' . $dept['slug'] . ($deptName === 'Parcel' && $subType !== '' ? ':' . $subType : ''),
            'dept' => $dept,
            'subType' => $subType,
            'deptPromptInfo' => $deptPromptInfo,
            'deptAnalysisStats' => $deptAnalysisStats,
            'deptPromptSubType' => $promptSubType,
            'openAiConfigured' => $this->c->callAnalysisService->isConfigured(),
            'salesParcelBoard' => $salesParcelBoard,
            'queueSummary' => $queueSummary,
            'typeCounts' => $typeCounts,
            'workerHealthy' => time() - (int) ($workerHealth['ts'] ?? 0) < 180,
            'allowedStages' => $allowedStages,
            'crmOnly' => $crmOnly,
            'originFilter' => $originFilter,
            'hrActivitySummary' => $hrActivitySummary,
            'filterCounts' => $filterCounts,
            'todayActivitySummary' => $todayActivitySummary,
            'hrAllTimeCandidateCount' => $hrAllTimeCandidateCount,
            'hrYesterdayCandidateCount' => $hrYesterdayCandidateCount,
            'activityPage' => $activityPage,
            'activityPageCount' => max(1, (int) ceil((int) $dir['total'] / $activityPageSize)),
            'crmLeadsCount' => $crmLeadsCount,
            'crmSummary' => $crmSummary,
            'stageFilter' => $stageFilter,
            'sourceFilter' => $sourceFilter,
            'datePreset' => $datePreset,
            'dateFrom' => $dateFrom,
            'dateTo' => $dateTo,
            'dateMode' => $dateMode,
            'sort' => $sort,
            'calMonth' => $calMonth,
            'calendarDays' => $calendarDays,
            'showCalendar' => $deptName !== 'HR Calling' && ($showCalendar || $dateFrom !== ''),
            'search' => $q,
            'stats' => $stats,
            'stageCounts' => $stageCounts,
            'leads' => $dir['rows'],
            'callHistory' => $callHistory,
            'phoneCallCounts' => $phoneCallCounts,
            'totalMatching' => (int) $dir['total'],
            'callableCount' => $callableCount,
            'interviewMap' => $interviewMap,
            'campaigns' => $campaigns,
            'totalCallsCount' => $totalCallsCount,
            'allAgentCallsCount' => $agentCallSummary !== null ? (int) $agentCallSummary['total'] : $totalCallsCount,
            'allTimeCallsCount' => $allTimeCallsCount ?? $totalCallsCount,
            'hrCallingBoard' => $hrCallingBoard,
            'syncStatus' => $syncStatus,
            'callPage' => $callPage,
            'callPageCount' => $callPageCount,
            'callPageSize' => $callPageSize,
            'recentCalls' => $recentCalls,
            'showRecentCalls' => $showRecentCalls,
            'vozonAgents' => $vozonAgents,
            'sharedOutboundPhone' => $sharedOutboundPhone,
            'vozonKeyRejected' => $vozonKeyRejected,
            'agentFilter' => $selectedAgentFilter,
            'callAgents' => $callAgents,
            'liveSig' => $liveSig,
            'latestCallStartedAt' => $latestCallStartedAt,
            'sources' => $deptSources,
            'allDepartments' => $this->c->deptRepo->allEnabledWithCounts(),
            'user' => $user,
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function bindAgent(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/');
        }
        if (!RbacPolicy::can($user, 'departments.configure') && !RbacPolicy::can($user, 'campaigns.manage')) {
            $_SESSION['flash_err'] = 'Insufficient permissions to bind Vozon agent.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        $agentId = trim($req->postString('vozon_agent_id'));
        $this->c->deptRepo->updateSettings(
            (int) $dept['id'],
            (string) $dept['calling_start'],
            (string) $dept['calling_end'],
            $agentId,
            (int) $dept['auto_call_enabled'] === 1
        );
        $this->syncPairedSharedAgentsAfterBind($deptName, $agentId);
        if ($agentId !== '') {
            $this->c->db->pdo()->prepare(
                'UPDATE `calls` SET `department_id` = ? WHERE `agent_id` = ? AND (`department_id` IS NULL OR `department_id` = 0)'
            )->execute([(int) $dept['id'], $agentId]);
        }
        $boundLabel = $agentId;
        if ($this->c->vozon->isConfigured() && PHP_SAPI !== 'cli') {
            $agentsRes = $this->c->vozon->listAgents(true);
            foreach ($agentsRes['agents'] ?? [] as $ag) {
                if ((string) ($ag['id'] ?? '') === $agentId) {
                    $boundLabel = (string) ($ag['name'] ?? $agentId);
                    break;
                }
            }
        }
        $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'department_agent_bound', 'department', (string) $dept['id'], ['department' => $deptName, 'agent_id' => $agentId], $req->ip());
        $_SESSION['flash_msg'] = $agentId !== ''
            ? "Connected Vozon agent ({$boundLabel}) to {$deptName}."
            : "Cleared default Vozon agent for {$deptName}.";

        return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
    }

    public function callBatch(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Valid department access is required.';
            return Response::redirect('/');
        }

        $deptId = (int) $dept['id'];
        $rawIds = json_decode($req->postString('selected_ids', '[]'), true);
        $leadIds = is_array($rawIds) ? array_values(array_filter(array_map('intval', $rawIds), static fn (int $x): bool => $x > 0)) : [];

        $isCrmBatch = $req->postString('filter_crm') === '1';
        if ($deptName === 'HR Calling' && !$isCrmBatch && $leadIds === []) {
            $_SESSION['flash_err'] = 'Select one or more callable call cards before starting an HR Calling batch.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        // If user did not manually tick checkboxes, select the matching non-DNC contacts.
        if ($leadIds === []) {
            $stage = $req->postString('filter_stage');
            $source = $req->postString('filter_source');
            $datePreset = $req->postString('filter_date_preset');
            $q = $req->postString('filter_q');
            if ($deptName === 'HR Interview') {
                $interviews = $this->c->interviewRepo->listFiltered(
                    $stage,
                    500,
                    $source,
                    $q,
                    $req->postString('filter_scheduled_date'),
                    $req->postString('filter_interest_date'),
                    $req->postString('filter_call_filter'),
                    $req->postString('filter_branch')
                );
                $leadIds = array_values(array_map('intval', array_column(
                    array_filter($interviews, static fn (array $row): bool => (int) ($row['do_not_call'] ?? 0) === 0),
                    'lead_id'
                )));
            } else {
                $filters = [
                    'department_id' => $deptId,
                    'stage' => $stage,
                    'source' => $source,
                    'date_preset' => $datePreset,
                    'q' => $q,
                    'sub_type' => $req->postString('filter_sub_type'),
                    'origin' => $req->postString('filter_origin'),
                    'date_from' => $req->postString('filter_date_from'),
                    'date_to' => $req->postString('filter_date_to'),
                    'crm_only' => $req->postString('filter_crm') === '1',
                ];
                if ($deptName === 'HR Calling' && $stage === 'Interview Interested') {
                    $hrIv = $this->c->deptRepo->findByName('HR Interview');
                    if ($hrIv !== null) {
                        unset($filters['department_id'], $filters['stage']);
                        $filters['department_ids'] = [$deptId, (int) $hrIv['id']];
                        $filters['interest'] = 'interested';
                    }
                }
                $leadIds = $this->c->leadRepo->findIdsForFilter($filters, 500);
            }
        }

        if ($leadIds === []) {
            $_SESSION['flash_err'] = 'No eligible (non-DNC) contacts found to call for the current selection.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        $requestedIds = array_values(array_unique($leadIds));
        $verifiedLeads = $this->c->leadRepo->findByIdsForDepartmentCall($requestedIds, $deptId, $deptName);
        if (count($verifiedLeads) !== count($requestedIds)) {
            $_SESSION['flash_err'] = sprintf(
                'Only %d of %d selected contacts can be called from %s. Review the selection; no calls were queued.',
                count($verifiedLeads),
                count($requestedIds),
                $deptName
            );
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }
        if (in_array($deptName, ['HR Calling', 'HR Interview'], true)) {
            foreach ($verifiedLeads as $verifiedLead) {
                $id = (int) $verifiedLead['id'];
                $job = $this->c->jobRepo->latestStatusForLead($id);
                if (in_array((string) ($job['status'] ?? ''), ['queued', 'sending', 'uncertain'], true)
                    || $this->c->callRepo->hasActiveForLead($id)) {
                    $_SESSION['flash_err'] = 'A selected candidate already has a queued or active call. Review the selection before starting a new batch.';
                    return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
                }
            }
        }
        $leadIds = array_map(static fn (array $lead): int => (int) $lead['id'], $verifiedLeads);

        $concurrency = max(1, min(10, (int) $req->postString('concurrency', '3')));
        $retryAttempts = max(0, min(5, (int) $req->postString('retry_attempts', '1')));
        $retryDelayHours = max(1, min(168, (int) $req->postString('retry_delay_hours', '24')));
        $dailyLimit = max(1, min(5000, (int) $req->postString('daily_limit', '250')));
        $detectVoicemail = $req->postString('detect_voicemail') === '1';
        $campaignName = $req->postString('campaign_name');
        if ($campaignName === '') {
            $campaignName = $deptName . ' Call Batch · ' . Clock::formatUtcToIst(Clock::utcNow(), 'd M H:i');
        }
        $sourceLabel = $req->postString('filter_source') !== '' ? SourceCatalog::normalize($req->postString('filter_source')) : 'Filtered Batch';

        $agentId = in_array($deptName, ['HR Calling', 'HR Interview'], true)
            ? (trim((string) ($dept['vozon_agent_id'] ?? '')) ?: trim($req->postString('launch_agent_id')))
            : trim($req->postString('launch_agent_id'));

        if ($deptName === 'HR Interview' && $this->c->vozon->isConfigured() && $agentId !== '') {
            $agList = $this->c->vozon->listAgents(false);
            $boundAgentLabel = $agentId;
            $boundOwnPhone = '';
            foreach ($agList['agents'] ?? [] as $agRow) {
                if ((string) ($agRow['id'] ?? '') === $agentId) {
                    $boundAgentLabel = (string) ($agRow['name'] ?? $agentId);
                    $boundOwnPhone = trim((string) ($agRow['phone'] ?? ''));
                    break;
                }
            }
            if ($boundOwnPhone === '' && method_exists($this->c->vozon, 'resolveOutboundPhoneNumber')) {
                $resolved = $this->c->vozon->resolveOutboundPhoneNumber($agentId);
                $boundOwnPhone = trim((string) ($resolved['number'] ?? ''));
            }
            if ($boundOwnPhone === '') {
                $_SESSION['flash_err'] = "Calling is disabled for HR Interview: connect an Outbound or Both phone number to '{$boundAgentLabel}' in Vozon Phone Numbers first. Analysis & pipeline tracking remain active.";
                return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
            }
        }

        $created = $this->c->campaignService->createCampaign([
            'department_id' => $deptId,
            'name' => $campaignName,
            'target_audience' => $deptName . ' (' . count($leadIds) . ' leads)',
            'source_channel' => $sourceLabel,
            'daily_limit' => $dailyLimit,
            'concurrency' => $concurrency,
            'retry_attempts' => $retryAttempts,
            'retry_delay_hours' => $retryDelayHours,
            'first_message_mode' => $req->postString('first_message_mode', 'model-generated'),
            'detect_voicemail' => $detectVoicemail,
        ], $leadIds, (int) $user['id'], (string) $user['username'], $req->ip(), true);

        if (!$created['ok']) {
            $_SESSION['flash_err'] = $created['error'] ?? 'Could not create call batch.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        $campaignId = (int) $created['campaign_id'];
        $launched = $this->c->campaignService->launchCampaign(
            $campaignId,
            $agentId,
            $deptId,
            (int) $user['id'],
            (string) $user['username'],
            $req->ip()
        );

        if (!$launched['ok']) {
            $_SESSION['flash_err'] = ($launched['error'] ?? 'Unable to launch calls.') . ' Batch saved as Draft in Campaigns.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        $sentNow = 0;
        $dispatch = ['failed' => 0];
        $dispatchError = false;
        try {
            $dispatch = $this->c->dispatchService->dispatchDueJobs(min($concurrency, 5), '', $campaignId);
            $sentNow = (int) ($dispatch['sent'] ?? 0);
        } catch (\Throwable $e) {
            $dispatchError = true;
            $this->c->logger->error('Department callBatch immediate dispatch failed', ['campaign_id' => $campaignId, 'error' => $e->getMessage()]);
        }

        $totalLeads = count($leadIds);
        $startHm = substr((string) $dept['calling_start'], 0, 5);
        $endHm = substr((string) $dept['calling_end'], 0, 5);
        $nowHm = Clock::istTimeHm();
        $windowOpen = $startHm <= $endHm
            ? ($nowHm >= $startHm && $nowHm <= $endHm)
            : ($nowHm >= $startHm || $nowHm <= $endHm);
        if ($sentNow > 0) {
            $_SESSION['flash_msg'] = "Calling started for {$totalLeads} contact(s): {$sentNow} call(s) dispatched immediately, remaining queued with {$concurrency}x concurrency.";
        } elseif ($dispatchError) {
            $_SESSION['flash_err'] = 'Call dispatch could not start. Check the server log and background worker.';
        } elseif (!$windowOpen) {
            $startLabel = Clock::formatHm12h($startHm);
            $endLabel = Clock::formatHm12h($endHm);
            $_SESSION['flash_msg'] = "Queued {$totalLeads} contact(s). {$deptName} calling hours are {$startLabel}–{$endLabel} IST; no call will be sent outside this window. Keep the background worker running for the next window.";
        } elseif (($dispatch['failed'] ?? 0) > 0) {
            $_SESSION['flash_err'] = "Call dispatch failed for {$dispatch['failed']} contact(s). " . ($dispatch['last_error'] ?? 'Check the campaign and Vozon settings.');
        } elseif (($dispatch['last_error'] ?? '') !== '') {
            $_SESSION['flash_err'] = "Calls remain queued: {$dispatch['last_error']}";
        } else {
            $_SESSION['flash_msg'] = "Queued {$totalLeads} contact(s), but no call was sent yet. Check the background worker and Vozon connection.";
        }

        return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
    }

    public function csvImport(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = $req->postString('department', 'HR Calling');
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/');
        }

        $file = $req->file('csv_file');
        if ($file === null) {
            $_SESSION['flash_err'] = 'Please choose a CSV file to upload.';
            return Response::redirect('/department?name=' . rawurlencode($deptName));
        }

        $startCalling = $req->postString('start_calling') === '1';
        $maxBytes = (int) $this->c->securityConfig->get('upload.max_bytes', 5 * 1024 * 1024);

        $import = $this->c->csvImportService->importUploadedFile(
            $file,
            $req->postString('default_source', SourceCatalog::SOURCE_FB),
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

        if (empty($import['success'])) {
            $_SESSION['flash_err'] = (string) ($import['error'] ?? 'CSV import failed.');
            return Response::redirect('/department?name=' . rawurlencode($deptName));
        }

        $leadIds = $import['lead_ids'] ?? [];
        $summary = sprintf(
            'CSV imported: %d new, %d updated, %d skipped.',
            (int) ($import['imported'] ?? 0),
            (int) ($import['deduplicated'] ?? 0),
            (int) ($import['skipped'] ?? 0)
        );

        if ($startCalling && $leadIds !== []) {
            $concurrency = max(1, min(10, (int) $req->postString('concurrency', '3')));
            $retryAttempts = max(0, min(5, (int) $req->postString('retry_attempts', '1')));
            $retryDelayHours = max(1, min(168, (int) $req->postString('retry_delay_hours', '24')));
            $agentId = trim($req->postString('launch_agent_id'));
            $campName = $deptName . ' CSV · ' . pathinfo((string) ($file['name'] ?? 'import'), PATHINFO_FILENAME) . ' · ' . Clock::formatUtcToIst(Clock::utcNow(), 'd M H:i');

            $created = $this->c->campaignService->createCampaign([
                'department_id' => (int) $dept['id'],
                'name' => $campName,
                'target_audience' => $deptName . ' CSV Import',
                'source_channel' => SourceCatalog::normalize($req->postString('default_source', SourceCatalog::SOURCE_FB)),
                'daily_limit' => max(250, count($leadIds)),
                'concurrency' => $concurrency,
                'retry_attempts' => $retryAttempts,
                'retry_delay_hours' => $retryDelayHours,
            ], $leadIds, (int) $user['id'], (string) $user['username'], $req->ip());

            if ($created['ok']) {
                $cid = (int) $created['campaign_id'];
                $launched = $this->c->campaignService->launchCampaign($cid, $agentId, (int) $dept['id'], (int) $user['id'], (string) $user['username'], $req->ip());
                if ($launched['ok']) {
                    $sentNow = 0;
                    $dispatch = ['failed' => 0, 'last_error' => ''];
                    $dispatchError = false;
                    try {
                        $dispatch = $this->c->dispatchService->dispatchDueJobs(min($concurrency, 5), '', $cid);
                        $sentNow = (int) ($dispatch['sent'] ?? 0);
                    } catch (\Throwable $e) {
                        $dispatchError = true;
                        $this->c->logger->error('CSV batch immediate dispatch failed', ['campaign_id' => $cid, 'error' => $e->getMessage()]);
                    }
                    $summary .= ' Calling queued for ' . count($leadIds) . ' contacts.';
                    if ($sentNow > 0) {
                        $summary .= " {$sentNow} dialed immediately; remaining calls will be dispatched by the worker.";
                    }
                    if ($dispatchError || (int) ($dispatch['failed'] ?? 0) > 0 || (string) ($dispatch['last_error'] ?? '') !== '') {
                        $reason = $dispatchError ? 'Immediate dispatch could not run; check the worker and server log.'
                            : ((string) ($dispatch['last_error'] ?: 'Some calls failed to dispatch.'));
                        $_SESSION['flash_err'] = $summary . ' ' . $reason;
                        return Response::redirect('/department?name=' . rawurlencode($deptName));
                    }
                } else {
                    $_SESSION['flash_err'] = $summary . ' Auto-call not launched: ' . ($launched['error'] ?? 'configure Vozon agent.');
                    return Response::redirect('/department?name=' . rawurlencode($deptName));
                }
            } else {
                $_SESSION['flash_err'] = $summary . ' Auto-call not launched: ' . ($created['error'] ?? 'Unable to create campaign.');
                return Response::redirect('/department?name=' . rawurlencode($deptName));
            }
        } elseif ($startCalling) {
            $summary .= ' No callable contacts were found, so no calls were queued.';
        } else {
            $summary .= ' Contacts are available in the Contacts directory.';
        }

        $_SESSION['flash_msg'] = $summary;
        return Response::redirect('/department?name=' . rawurlencode($deptName));
    }

    public function sendToInterview(Request $req): Response
    {
        $user = $this->c->auth->user();
        $leadId = (int) $req->postString('lead_id', '0');
        $fromDept = $this->c->deptRepo->findByName('HR Calling');
        $toDept = $this->c->deptRepo->findByName('HR Interview');
        if ($leadId <= 0 || $fromDept === null || $toDept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $fromDept['id'])) {
            $_SESSION['flash_err'] = 'Unable to send candidate to HR Interview.';
            return Response::redirect('/department?name=HR+Calling');
        }

        $this->c->leadRepo->moveDepartment($leadId, (int) $fromDept['id'], (int) $toDept['id'], 'Interview Pending');
        $this->c->interviewRepo->ensureForLead($leadId, 'Pending Scheduling', 'Sent to HR Interview from HR Calling.');
        $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_sent_to_interview', 'lead', (string) $leadId, [], $req->ip());
        $_SESSION['flash_msg'] = 'Candidate connected to HR Interview pipeline.';

        return Response::redirect($this->safeRedirect($req, '/department?name=HR+Calling'));
    }

    public function updateStage(Request $req): Response
    {
        $deptName = $req->postString('department', $req->query('name'));
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null) {
            return Response::redirect('/');
        }
        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/');
        }

        $leadId = (int) $req->postString('lead_id', '0');
        $newStage = $req->postString('department_stage');
        if ($leadId > 0 && StageCatalog::isValidStageFor((string) $dept['name'], $newStage)) {
            $ok = $this->c->leadRepo->updateStage($leadId, (int) $dept['id'], (string) $dept['name'], $newStage);
            if ($ok && in_array($dept['name'], ['Parcel', 'Sales', 'Feedback'], true)) {
                $this->c->orderAutomationService->stageChanged($leadId, $newStage);
            } elseif ($ok && in_array($dept['name'], ['Field Payment', 'Final Customer Sales', 'B2B Order', 'RTO'], true)) {
                $this->c->orderAutomationService->synchronize($leadId, false);
                if (in_array($newStage, ['Order Done', 'Not Interested', 'Wrong Number', 'Final Order Cancelled', 'Agree to Order Receive'], true)) {
                    $this->c->jobRepo->cancelSupersededAutomatic($leadId, '', false);
                }
            }
            if ($ok && in_array($dept['name'], ['Sales', 'Field Payment'], true) && $newStage === 'Interested') {
                $this->c->orderAutomationService->routeInterestedToFinalCustomerSales($leadId, true);
            }
            if ($ok && $dept['name'] === 'HR Interview') {
                $this->c->interviewRepo->syncStageFromLead($leadId, $newStage);
            } elseif ($ok && $dept['name'] === 'HR Calling' && $newStage === 'Interview Interested') {
                $hrInterviewDept = $this->c->deptRepo->findByName('HR Interview');
                if ($hrInterviewDept !== null) {
                    $this->c->leadRepo->moveDepartment($leadId, (int) $dept['id'], (int) $hrInterviewDept['id'], 'Interview Pending');
                }
                $this->c->interviewRepo->ensureForLead($leadId, 'Pending Scheduling', 'Marked Interview Interested from HR Calling.');
            }
            if ($ok) {
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_stage_updated', 'lead', (string) $leadId, ['department' => $dept['name'], 'stage' => $newStage], $req->ip());
                $_SESSION['flash_msg'] = 'Stage updated to ' . $newStage . '.';
            }
        }
        return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode((string) $dept['name'])));
    }

    public function moveDepartment(Request $req): Response
    {
        $fromName = $req->postString('department', $req->query('name'));
        $toName = $req->postString('target_department');
        $fromDept = $this->c->deptRepo->findByName($fromName);
        $toDept = $this->c->deptRepo->findByName($toName);
        if ($fromDept === null || $toDept === null) {
            return Response::redirect('/');
        }
        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::canAccessDepartment($user, (int) $fromDept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/');
        }

        $leadId = (int) $req->postString('lead_id', '0');
        if ($leadId > 0) {
            $initialStage = StageCatalog::initialStageFor((string) $toDept['name']);
            if ($this->c->leadRepo->moveDepartment($leadId, (int) $fromDept['id'], (int) $toDept['id'], $initialStage)) {
                if ($toDept['name'] === 'HR Interview') {
                    $this->c->interviewRepo->ensureForLead($leadId, 'Pending Scheduling', 'Moved to HR Interview from ' . $fromDept['name']);
                }
                $this->c->auditRepo->log((int) $user['id'], (string) $user['username'], 'lead_department_moved', 'lead', (string) $leadId, ['from' => $fromDept['name'], 'to' => $toDept['name']], $req->ip());
                $_SESSION['flash_msg'] = 'Contact moved to ' . $toDept['name'] . '.';
            }
        }
        return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode((string) $fromDept['name'])));
    }

    public function saveAiPrompt(Request $req): Response
    {
        $user = $this->c->auth->user();
        $deptName = trim($req->postString('department', 'HR Calling'));
        $subType = trim($req->postString('sub_type', ''));
        $dept = $this->c->deptRepo->findByName($deptName);
        if ($dept === null || $user === null || !RbacPolicy::canAccessDepartment($user, (int) $dept['id'])) {
            $_SESSION['flash_err'] = 'Department access denied.';
            return Response::redirect('/');
        }
        if (!RbacPolicy::can($user, 'departments.configure') && !RbacPolicy::can($user, 'campaigns.manage')) {
            $_SESSION['flash_err'] = 'Insufficient permissions to configure AI analysis prompts.';
            return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName)));
        }

        $deptId = (int) $dept['id'];
        $promptSubType = strcasecmp($deptName, 'Parcel') === 0 ? ($subType === 'Hold' ? 'Hold' : 'On the Way') : '';
        $settingKey = \LeadOps\Services\OpenAiCallAnalysisService::promptSettingKey($deptName, $promptSubType);
        $defaultPrompt = \LeadOps\Services\OpenAiCallAnalysisService::defaultPromptForDepartment($deptName, $promptSubType);
        $actionMode = trim($req->postString('action_mode', 'save'));
        $promptInput = trim($req->postString('ai_prompt', ''));
        $uid = (int) ($user['id'] ?? 0);

        $savedMsg = '';
        if ($actionMode === 'reset') {
            $this->c->settingsRepo->set($settingKey, '', false, $uid);
            $savedMsg = 'Restored default AI prompt';
        } else {
            $storedPrompt = ($promptInput === '' || $promptInput === $defaultPrompt) ? '' : $promptInput;
            $this->c->settingsRepo->set($settingKey, $storedPrompt, false, $uid);
            $savedMsg = $storedPrompt === '' ? 'Saved default AI prompt' : 'Saved custom AI prompt';
        }

        // Automatically queue and apply analysis in the background according to the saved prompt.
        $scopeSub = strcasecmp($deptName, 'Parcel') === 0 ? $promptSubType : '';
        $requeued = $this->c->callAnalysisService->requeueDepartmentForAnalysis($deptId, $scopeSub);
        $analyzed = 0;
        if ($requeued > 0 && $this->c->callAnalysisService->isConfigured()) {
            $analyzed = $this->c->callAnalysisService->processPending(15, true, $deptId, $scopeSub);
            if (in_array($deptName, ['Sales', 'Field Payment', 'Final Customer Sales'], true)) {
                $this->c->orderAutomationService->reconcileFinalCustomerSales(2000);
            }
        }
        $statsAfter = $this->c->callAnalysisService->departmentTranscriptStats($deptId, $scopeSub);
        $remaining = (int) ($statsAfter['pending'] ?? 0);

        $this->c->auditRepo->log($uid, (string) ($user['username'] ?? ''), 'department_ai_prompt_updated', 'department', (string) $deptId, [
            'department' => $deptName,
            'sub_type' => $promptSubType,
            'action' => $actionMode,
            'requeued' => $requeued,
            'analyzed' => $analyzed,
            'remaining' => $remaining,
        ], $req->ip());

        $label = $deptName . ($promptSubType !== '' && strcasecmp($deptName, 'Parcel') === 0 ? (' ' . $promptSubType) : '');
        if ($requeued > 0 && $this->c->callAnalysisService->isConfigured()) {
            $_SESSION['flash_msg'] = "{$savedMsg} for {$label} — auto-analyzed {$analyzed} call(s)"
                . ($remaining > 0 ? " ({$remaining} updating automatically)." : '.');
        } else {
            $_SESSION['flash_msg'] = "{$savedMsg} for {$label}.";
        }

        return Response::redirect($this->safeRedirect($req, '/department?name=' . rawurlencode($deptName) . ($promptSubType === 'Hold' ? '&sub_type=Hold' : '')));
    }

    public function settings(Request $req): Response
    {
        if ($this->c->vozon->isConfigured()) {
            $agRes = method_exists($this->c->vozon, 'cachedAgentsResult')
                ? $this->c->vozon->cachedAgentsResult()
                : $this->c->vozon->listAgents();
            if (!empty($agRes['agents'])) {
                $this->c->syncService->bindDiscoveredAgentsToDepartments($agRes['agents']);
            }
        }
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
        $startHours = $req->post('calling_start_hour', []);
        $startMinutes = $req->post('calling_start_minute', []);
        $startAmpms = $req->post('calling_start_ampm', []);
        $endHours = $req->post('calling_end_hour', []);
        $endMinutes = $req->post('calling_end_minute', []);
        $endAmpms = $req->post('calling_end_ampm', []);
        $agents = $req->post('agent_id', []);
        $autoCalls = $req->post('auto_call_enabled', []);
        $retryAttemptsList = $req->post('auto_retry_attempts', []);
        $retryDelayValues = $req->post('auto_retry_delay_value', []);
        $retryDelayUnits = $req->post('auto_retry_delay_unit', []);

        $saved = 0;
        $oldAgents = [];
        $newAgents = [];
        $changedAgents = [];
        if (is_array($names)) {
            foreach ($names as $idx => $nameRaw) {
                $dept = $this->c->deptRepo->findByName(trim((string) $nameRaw));
                if ($dept === null) {
                    continue;
                }
                $dName = (string) $dept['name'];
                $oldAgents[$dName] = trim((string) ($dept['vozon_agent_id'] ?? ''));
                $start = null;
                if (is_array($startHours) && isset($startHours[$idx], $startMinutes[$idx], $startAmpms[$idx])) {
                    $start = Clock::to24hHm((string) $startHours[$idx], (string) $startMinutes[$idx], (string) $startAmpms[$idx]);
                } elseif (is_array($starts) && isset($starts[$idx])) {
                    $start = Clock::parseTimeInputTo24h((string) $starts[$idx]);
                }
                $end = null;
                if (is_array($endHours) && isset($endHours[$idx], $endMinutes[$idx], $endAmpms[$idx])) {
                    $end = Clock::to24hHm((string) $endHours[$idx], (string) $endMinutes[$idx], (string) $endAmpms[$idx]);
                } elseif (is_array($ends) && isset($ends[$idx])) {
                    $end = Clock::parseTimeInputTo24h((string) $ends[$idx]);
                }
                $agent = trim((string) ($agents[$idx] ?? ''));
                $auto = !empty($autoCalls[$idx]);
                $retryAttempts = null;
                $retryDelayMinutes = null;
                if (is_array($retryAttemptsList) && array_key_exists($idx, $retryAttemptsList)) {
                    $retryAttempts = max(0, min(10, (int) $retryAttemptsList[$idx]));
                }
                if (is_array($retryDelayValues) && array_key_exists($idx, $retryDelayValues)) {
                    $rawVal = max(1, (int) $retryDelayValues[$idx]);
                    $unit = is_array($retryDelayUnits) ? strtolower(trim((string) ($retryDelayUnits[$idx] ?? 'minutes'))) : 'minutes';
                    $retryDelayMinutes = max(1, min(10080, $unit === 'hours' ? $rawVal * 60 : $rawVal));
                }
                if ($start === null || $end === null) {
                    continue;
                }
                $this->c->deptRepo->updateSettings((int) $dept['id'], $start, $end, $agent, $auto, $retryAttempts, $retryDelayMinutes);
                $newAgents[$dName] = $agent;
                if ($agent !== $oldAgents[$dName]) {
                    $changedAgents[$dName] = $agent;
                }
                $saved++;
            }
            $this->syncSharedGroupsAfterSettingsSave($newAgents, $changedAgents);
        }
        $user = $this->c->auth->user();
        $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'department_settings_updated', 'department', 'all', ['saved' => $saved], $req->ip());
        $_SESSION['flash_msg'] = "Saved calling windows and agent settings for {$saved} departments.";
        return Response::redirect('/department-settings');
    }

    /**
     * Resolves the effective live+phone-connected shared Vozon agent for UI header display.
     *
     * @param list<array<string, mixed>> $agents
     */
    private function resolveSharedDepartmentAgentForView(string $deptName, string $currentAgentId, array $agents): string
    {
        $liveAgents = [];
        foreach ($agents as $ag) {
            if (\LeadOps\Domain\Call\VozonAgentStatus::isUsable((string) ($ag['status'] ?? ''))) {
                $aid = trim((string) ($ag['id'] ?? ''));
                if ($aid !== '') {
                    $liveAgents[$aid] = (string) ($ag['name'] ?? '');
                }
            }
        }
        $deptAgentByName = [];
        foreach ($this->c->deptRepo->allEnabledWithCounts() as $dRow) {
            $deptAgentByName[(string) ($dRow['name'] ?? '')] = trim((string) ($dRow['vozon_agent_id'] ?? ''));
        }
        $hasRoute = function (string $aid) use ($liveAgents, $agents): bool {
            return $aid !== '' && isset($liveAgents[$aid]) && $this->resolveSharedPhoneDisplay($agents, $aid) !== '';
        };
        $matcher = static function (string $agentName, string $dName): bool {
            if (SharedAgentGroups::isFeedbackOrRto($dName)) {
                return SharedAgentGroups::agentMatchesFeedbackRto($agentName);
            }
            $an = strtolower($agentName);
            return str_contains($an, 'sales') || str_contains($an, 'order') || str_contains($an, 'final') || str_contains($an, 'payment');
        };
        return SharedAgentGroups::resolveAgentId($deptName, $currentAgentId, $deptAgentByName, $liveAgents, $hasRoute, $matcher);
    }

    private function syncPairedSharedAgentsAfterBind(string $deptName, string $agentId): void
    {
        $targets = [];
        if (strcasecmp($deptName, 'Sales') === 0 || strcasecmp($deptName, 'Field Payment') === 0) {
            $targets = ['Final Customer Sales'];
        } elseif (SharedAgentGroups::isFeedbackOrRto($deptName)) {
            $targets = SharedAgentGroups::FEEDBACK_RTO_GROUP;
        }
        foreach ($targets as $targetName) {
            if (strcasecmp($targetName, $deptName) === 0) {
                continue;
            }
            $peer = $this->c->deptRepo->findByName($targetName);
            if ($peer !== null) {
                $this->c->deptRepo->updateSettings(
                    (int) $peer['id'],
                    (string) $peer['calling_start'],
                    (string) $peer['calling_end'],
                    $agentId,
                    (int) $peer['auto_call_enabled'] === 1
                );
            }
        }
    }

    /**
     * @param array<string, string> $newAgents
     * @param array<string, string> $changedAgents
     */
    private function syncSharedGroupsAfterSettingsSave(array $newAgents, array $changedAgents): void
    {
        $allDepts = [];
        foreach ($this->c->deptRepo->allEnabledWithCounts() as $dRow) {
            $allDepts[(string) $dRow['name']] = $dRow;
        }
        $salesSharedAgent = '';
        foreach (['Sales', 'Field Payment'] as $salesPeer) {
            $cand = trim((string) ($newAgents[$salesPeer] ?? ($allDepts[$salesPeer]['vozon_agent_id'] ?? '')));
            if ($cand !== '') {
                $salesSharedAgent = $cand;
                break;
            }
        }
        if ($salesSharedAgent !== '' && isset($allDepts['Final Customer Sales'])) {
            $fcRow = $allDepts['Final Customer Sales'];
            if (trim((string) ($fcRow['vozon_agent_id'] ?? '')) !== $salesSharedAgent) {
                $this->c->deptRepo->updateSettings(
                    (int) $fcRow['id'],
                    (string) $fcRow['calling_start'],
                    (string) $fcRow['calling_end'],
                    $salesSharedAgent,
                    (int) $fcRow['auto_call_enabled'] === 1
                );
            }
        }

        $fbRtoAgent = '';
        foreach (['Feedback', 'RTO', 'Complaints'] as $changedCandidate) {
            if (array_key_exists($changedCandidate, $changedAgents)) {
                $fbRtoAgent = trim((string) $changedAgents[$changedCandidate]);
                break;
            }
        }
        if ($fbRtoAgent === '' && !isset($changedAgents['Feedback']) && !isset($changedAgents['RTO'])) {
            foreach (['Feedback', 'RTO', 'Complaints'] as $peer) {
                $cand = trim((string) ($newAgents[$peer] ?? ($allDepts[$peer]['vozon_agent_id'] ?? '')));
                if ($cand !== '') {
                    $fbRtoAgent = $cand;
                    break;
                }
            }
        }
        if (isset($changedAgents['Feedback']) || isset($changedAgents['RTO']) || $fbRtoAgent !== '') {
            foreach (SharedAgentGroups::FEEDBACK_RTO_GROUP as $memberName) {
                $row = $allDepts[$memberName] ?? null;
                if ($row === null) {
                    continue;
                }
                if (trim((string) ($row['vozon_agent_id'] ?? '')) !== $fbRtoAgent) {
                    $this->c->deptRepo->updateSettings(
                        (int) $row['id'],
                        (string) $row['calling_start'],
                        (string) $row['calling_end'],
                        $fbRtoAgent,
                        (int) $row['auto_call_enabled'] === 1
                    );
                }
            }
        }
    }

    private function safeRedirect(Request $req, string $fallback): string
    {
        $target = trim($req->postString('redirect_to'));
        if ($target !== '' && str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return $target;
        }
        return $fallback;
    }

    /**
     * Resolves only the phone number actually connected to the department's bound agent.
     *
     * @param list<array<string, mixed>> $agents
     */
    private function resolveSharedPhoneDisplay(array $agents, string $agentId = ''): string
    {
        if ($agentId === '') {
            return '';
        }
        foreach ($agents as $ag) {
            if ((string) ($ag['id'] ?? '') === $agentId) {
                $p = trim((string) ($ag['phone'] ?? ''));
                if ($p !== '') {
                    return $p;
                }
            }
        }
        $phoneRes = null;
        if (method_exists($this->c->vozon, 'cachedPhoneNumbersResult')) {
            $phoneRes = $this->c->vozon->cachedPhoneNumbersResult();
        }
        if ($phoneRes === null && method_exists($this->c->vozon, 'listPhoneNumbers')) {
            $phoneRes = $this->c->vozon->listPhoneNumbers(false);
        }
        if (is_array($phoneRes)) {
            foreach ($phoneRes['numbers'] ?? [] as $num) {
                if ((string) ($num['agent_id'] ?? '') !== $agentId) {
                    continue;
                }
                $dir = strtolower(trim((string) ($num['direction'] ?? '')));
                $st = strtolower(trim((string) ($num['status'] ?? '')));
                $val = trim((string) ($num['number'] ?? ''));
                if ($val !== '' && ($dir === '' || in_array($dir, ['outbound', 'both'], true)) && ($st === '' || in_array($st, ['ready', 'active'], true))) {
                    return $val;
                }
            }
        }
        return '';
    }
}
