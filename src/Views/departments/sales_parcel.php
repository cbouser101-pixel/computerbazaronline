<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Department\OrderWorkflow;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$deptName = (string) $dept['name'];
$deptId = (int) $dept['id'];
$isSales = strcasecmp($deptName, 'Sales') === 0;
$isFeedback = $deptName === 'Feedback';
$isFailedPayment = strcasecmp($deptName, 'Field Payment') === 0;
$isFinalSales = strcasecmp($deptName, 'Final Customer Sales') === 0;
$isB2bOrder = strcasecmp($deptName, 'B2B Order') === 0;
$isRto = strcasecmp($deptName, 'RTO') === 0;
$displayTitle = $isFailedPayment ? 'Failed Payment' : ($isFeedback ? 'Feedback & Complaints' : $deptName);

$canManageCampaigns = RbacPolicy::can($user, 'campaigns.manage');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');
$canEditLeads = RbacPolicy::can($user, 'leads.edit');

$subType = (string) ($subType ?? '');
$displayTitle = $deptName === 'Parcel' && $subType !== '' ? 'Parcel ' . $subType : $displayTitle;
$stageFilter = (string) ($stageFilter ?? '');
$sourceFilter = (string) ($sourceFilter ?? '');
$originFilter = (string) ($originFilter ?? '');
$datePreset = (string) ($datePreset ?? '');
$dateFrom = (string) ($dateFrom ?? '');
$dateTo = (string) ($dateTo ?? '');
$sort = (string) ($sort ?? 'latest_call');
$search = (string) ($search ?? '');
$crmOnly = !empty($crmOnly);
$vozonAgents = $vozonAgents ?? [];
$sharedOutboundPhone = trim((string) ($sharedOutboundPhone ?? ''));
$boundAgentId = trim((string) ($dept['vozon_agent_id'] ?? ''));

$boundAgentLabel = 'Not connected';
$boundAgentPhone = '';
foreach ($vozonAgents as $va) {
    if ((string) ($va['id'] ?? '') === $boundAgentId && $boundAgentId !== '') {
        $boundAgentLabel = (string) ($va['name'] ?? $boundAgentId);
        $boundAgentPhone = trim((string) ($va['phone'] ?? ''));
        break;
    }
}
if ($boundAgentLabel === 'Not connected' && $boundAgentId !== '') {
    $boundAgentLabel = 'Agent · ' . substr($boundAgentId, -6);
}
$effectiveDisplayPhone = $boundAgentPhone !== '' ? $boundAgentPhone : $sharedOutboundPhone;
$hasOutboundRoute = $boundAgentId !== '' && $effectiveDisplayPhone !== '';

$todayLabel = Clock::istNow()->format('j M');
$yesterdayLabel = Clock::istNow()->modify('-1 day')->format('j M');
$periodLabel = match ($datePreset) {
    'today' => 'Today',
    'yesterday' => 'Yesterday',
    '7d' => 'Last 7 days',
    '30d' => 'Last 30 days',
    default => ($dateFrom !== '' || $dateTo !== '')
        ? trim(($dateFrom !== '' ? $dateFrom : '...') . ' to ' . ($dateTo !== '' ? $dateTo : '...'))
        : 'All time',
};

$baseParams = array_filter([
    'name' => $deptName,
    'sub_type' => $subType,
    'stage' => $stageFilter,
    'source' => $sourceFilter,
    'origin' => $originFilter,
    'date_preset' => $datePreset,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'sort' => $sort !== 'latest_call' ? $sort : '',
    'q' => $search,
    'crm' => $crmOnly ? '1' : '',
], static fn (string $v): bool => $v !== '');

$currentParams = $baseParams;
$currentUrl = '/department?' . http_build_query($baseParams);
$buildUrl = static function (array $override = [], array $remove = []) use ($baseParams): string {
    $p = $baseParams;
    foreach ($remove as $rk) {
        unset($p[$rk]);
    }
    foreach ($override as $k => $v) {
        if ($v === '' || $v === null) {
            unset($p[$k]);
        } else {
            $p[$k] = (string) $v;
        }
    }
    return '/department?' . http_build_query($p);
};

$board = $salesParcelBoard ?? [];
$totalData = (int) ($board['total_data'] ?? 0);
$callReceived = (int) ($board['call_received'] ?? 0);
$queuedPending = (int) ($board['queued_pending'] ?? ($filterCounts['Queued'] ?? 0));
$todayNotReceived = (int) ($board['today_not_received'] ?? 0);
$notReceived = (int) ($board['not_received'] ?? 0);
$interested = (int) ($board['interested'] ?? ($filterCounts['Interested'] ?? 0));
$notInterested = (int) ($board['not_interested'] ?? 0);
$otherReceived = (int) ($board['other_received'] ?? ($filterCounts['Unclear'] ?? ($filterCounts['Other Received'] ?? 0)));
$orderDone = (int) ($board['order_done'] ?? 0);
$wrongNumber = (int) ($board['wrong_number'] ?? 0);
$oldPending = (int) ($board['old_pending'] ?? 0);
$nextDayFollowup = (int) ($board['next_day_followup'] ?? 0);
$orderCancelled = (int) ($board['order_cancelled'] ?? 0);
$otherProblem = (int) ($board['other_problem'] ?? 0);
$allDone = (int) ($board['all_done'] ?? 0);
$delivered = (int) ($board['delivered'] ?? 0);
$locationChangedCount = (int) ($board['location_changed'] ?? ($filterCounts['Location Changed'] ?? 0));

if ($isFailedPayment || ($isSales && $subType === 'Failed Payment')) {
    $cards = [
        ['TOTAL DATA', $totalData, 'Received + Not Received + Queued', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['INTERESTED', $interested, 'Interested leads', 'lime', $buildUrl(['stage' => 'Interested']), $stageFilter === 'Interested'],
        ['NOT INTERESTED', $notInterested, 'Saved not interested', 'amber', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['FINAL CUSTOMER ORDER', (int) ($filterCounts['Final Customer Order'] ?? $nextDayFollowup), 'Final customer order', 'green', $buildUrl(['stage' => 'Final Customer Order']), $stageFilter === 'Final Customer Order'],
        ['ORDER DONE', $orderDone, 'Confirmed / paid orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['UNCLEAR', $otherReceived, 'Call received · unclear / blank', 'rose', $buildUrl(['stage' => 'Unclear']), $stageFilter === 'Unclear'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-9';
} elseif ($isFinalSales) {
    $cards = [
        ['TOTAL FINAL', $totalData, $subType !== '' ? ('From ' . $subType . ' interested') : 'Sales + Failed Payment interested', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['INTERESTED', $interested, 'Laptop / buyer interested', 'lime', $buildUrl(['stage' => 'Interested']), $stageFilter === 'Interested'],
        ['TODAY FINAL ORDER', (int) ($filterCounts['Today Final Order'] ?? 0), 'Orders in Today Final Order stage', 'blue', $buildUrl(['stage' => 'Today Final Order']), $stageFilter === 'Today Final Order'],
        ['NEXT FOLLOW-UP', (int) ($filterCounts['Next Follow-up'] ?? 0), 'Scheduled follow-ups', 'rose', $buildUrl(['stage' => 'Next Follow-up']), $stageFilter === 'Next Follow-up'],
        ['NOT INTERESTED', $notInterested, 'Saved not interested', 'red', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['ORDER DONE', $orderDone, 'Confirmed orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['UNCLEAR', $otherReceived, 'Call received · unclear / blank', 'rose', $buildUrl(['stage' => 'Unclear']), $stageFilter === 'Unclear'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-10';
} elseif ($isB2bOrder) {
    $cards = [
        ['TOTAL DATA', $totalData, 'Received + Not Received + Queued', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'blue', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['INTERESTED', $interested, 'Interested B2B orders', 'lime', $buildUrl(['stage' => 'Interested']), $stageFilter === 'Interested'],
        ['NOT INTERESTED', $notInterested, 'Saved not interested', 'amber', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['TODAY FINAL', (int) ($filterCounts['Today Final'] ?? 0), 'Orders in Today Final stage', 'green', $buildUrl(['stage' => 'Today Final']), $stageFilter === 'Today Final'],
        ['ORDER DONE', $orderDone, 'Confirmed B2B orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['UNCLEAR', $otherReceived, 'Call received · unclear / blank', 'rose', $buildUrl(['stage' => 'Unclear']), $stageFilter === 'Unclear'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-9';
} elseif ($isRto) {
    $cards = [
        ['TOTAL RTO CALL', $totalData, 'Received + Not Received + Queued', 'blue', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['AGREE TO ORDER RECEIVE', (int) ($filterCounts['Agree to Order Receive'] ?? 0), 'Agreed to accept delivery', 'lime', $buildUrl(['stage' => 'Agree to Order Receive']), $stageFilter === 'Agree to Order Receive'],
        ['FINAL ORDER CANCELLED', (int) ($filterCounts['Final Order Cancelled'] ?? 0), 'Confirmed RTO cancelled', 'red', $buildUrl(['stage' => 'Final Order Cancelled']), $stageFilter === 'Final Order Cancelled'],
        ['OLD CUSTOMER PENDING CALL', (int) ($board['old_pending'] ?? ($filterCounts['Old Customer Pending Call'] ?? 0)), 'Pending older RTO calls', 'yellow', $buildUrl(['stage' => 'Old Customer Pending Call']), $stageFilter === 'Old Customer Pending Call'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-7';
} elseif ($isSales) {
    $cards = [
        [$subType === 'Sales Customer' ? 'TOTAL DATA (B2C)' : 'TOTAL SALES DATA', $totalData, 'Received + Not Received + Queued', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, 'Interested + Not Int. + Final + Order Done + Unclear', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['INTERESTED', $interested, 'Product / price / link inquiry', 'lime', $buildUrl(['stage' => 'Interested']), $stageFilter === 'Interested'],
        ['NOT INTERESTED', $notInterested, 'Declined / uninterested', 'amber', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['FINAL CUSTOMER ORDER', (int) ($board['next_day_followup'] ?? ($filterCounts['Final Customer Order'] ?? 0)), 'Finalizing order / scheduled', 'green', $buildUrl(['stage' => 'Final Customer Order']), $stageFilter === 'Final Customer Order'],
        ['ORDER DONE', $orderDone, 'Confirmed / paid orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['UNCLEAR', $otherReceived, 'Call received · unclear / blank', 'rose', $buildUrl(['stage' => 'Unclear']), $stageFilter === 'Unclear'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-9';
} elseif ($subType === 'Hold') {
    $cards = [
        ['TOTAL HOLD', $totalData, 'Received + Not Received + Queued', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, 'Cancelled + Problem + All Done + Delivered', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['ORDER CANCELLED', $orderCancelled, 'Cancelled parcels', 'red', $buildUrl(['stage' => 'Order Cancelled']), $stageFilter === 'Order Cancelled'],
        ['OTHER PROBLEM', $otherProblem, 'Delivery / courier issue', 'rose', $buildUrl(['stage' => 'Other Problem']), $stageFilter === 'Other Problem'],
        ['ALL DONE NO PROBLEM', $allDone, 'Resolved / no issue', 'green', $buildUrl(['stage' => 'All Done']), $stageFilter === 'All Done'],
        ['DELIVERY DONE', $delivered, 'Delivered parcels', 'lime', $buildUrl(['stage' => 'Delivered']), $stageFilter === 'Delivered'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-8';
} else {
    $cards = [
        ['TOTAL ON THE WAY', $totalData, 'Received + Not Received + Queued', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['LOCATION CHANGED', $locationChangedCount, 'Old → New hub updated', 'indigo', $buildUrl(['stage' => 'Location Changed']), $stageFilter === 'Location Changed'],
        ['QUEUED', $queuedPending, 'Waiting to dial / pending', 'blue', $buildUrl(['stage' => 'Queued']), $stageFilter === 'Queued'],
        ['CALL RECEIVED', $callReceived, 'Cancelled + Problem + All Done + Delivered', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', $notReceived, $periodLabel . ' · not answered / failed', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['ORDER CANCELLED', $orderCancelled, 'Cancelled parcels', 'red', $buildUrl(['stage' => 'Order Cancelled']), $stageFilter === 'Order Cancelled'],
        ['OTHER PROBLEM', $otherProblem, 'Delivery / courier issue', 'rose', $buildUrl(['stage' => 'Other Problem']), $stageFilter === 'Other Problem'],
        ['ALL DONE NO PROBLEM', $allDone, 'Resolved / no issue', 'green', $buildUrl(['stage' => 'All Done']), $stageFilter === 'All Done'],
        ['DELIVERY DONE', $delivered, 'Delivered parcels', 'lime', $buildUrl(['stage' => 'Delivered']), $stageFilter === 'Delivered'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-9';
}

if ($isFeedback) {
    $cards = [
        ['TOTAL RECORDS', (int) ($filterCounts['total'] ?? 0), 'Records in selected filters', 'blue', $buildUrl([], ['stage']), $stageFilter === ''],
        ['CALL RECEIVED', (int) ($filterCounts['Call Received'] ?? 0), $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['CALL NOT RECEIVED', (int) ($filterCounts['Not Received'] ?? 0), 'Not answered in selected filters', 'yellow', $buildUrl(['stage' => 'Not Received']), $stageFilter === 'Not Received'],
        ['SATISFIED', (int) ($filterCounts['Satisfied'] ?? 0), 'Happy customer feedback', 'green', $buildUrl(['stage' => 'Satisfied']), $stageFilter === 'Satisfied'],
        ['COMPLAINT REGISTERED', (int) ($filterCounts['Complaint Registered'] ?? 0), 'Logged customer complaints', 'red', $buildUrl(['stage' => 'Complaint Registered']), $stageFilter === 'Complaint Registered'],
        ['EXECUTIVE RELATED PROBLEM', (int) ($filterCounts['Executive Related Problem'] ?? 0), 'Agent / executive issue', 'amber', $buildUrl(['stage' => 'Executive Related Problem']), $stageFilter === 'Executive Related Problem'],
        ['PARCEL RELATED PROBLEM', (int) ($filterCounts['Parcel Related Problem'] ?? 0), 'Courier / parcel issue', 'rose', $buildUrl(['stage' => 'Parcel Related Problem']), $stageFilter === 'Parcel Related Problem'],
        ['PRODUCT RELATED PROBLEM', (int) ($filterCounts['Product Related Problem'] ?? 0), 'Product quality / item issue', 'yellow', $buildUrl(['stage' => 'Product Related Problem']), $stageFilter === 'Product Related Problem'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-8';
}
$typeTabs = match (true) {
    $isFeedback => [
        '' => ['label' => 'All Feedback & Complaints', 'cnt' => (int) ($typeCounts[''] ?? 0)],
        'Feedback' => ['label' => 'Feedback', 'cnt' => (int) ($typeCounts['Feedback'] ?? 0)],
        'Complaints' => ['label' => 'Complaints', 'cnt' => (int) ($typeCounts['Complaints'] ?? 0)],
    ],
    $isFinalSales => [
        '' => ['label' => 'All Final (Total)', 'cnt' => (int) ($typeCounts[''] ?? 0)],
        'Sales' => ['label' => 'From Sales', 'cnt' => (int) ($typeCounts['Sales'] ?? 0)],
        'Failed Payment' => ['label' => 'From Failed Payment', 'cnt' => (int) ($typeCounts['Failed Payment'] ?? 0)],
    ],
    $isB2bOrder => [
        '' => ['label' => 'All B2B', 'cnt' => (int) ($typeCounts[''] ?? 0)],
        'On the Way' => ['label' => 'On the Way', 'cnt' => (int) ($typeCounts['On the Way'] ?? 0)],
        'Old' => ['label' => 'Old', 'cnt' => (int) ($typeCounts['Old'] ?? 0)],
    ],
    $isFailedPayment || $isRto || $deptName === 'Parcel' => [],
    $isSales => [
        '' => ['label' => 'All Sales', 'cnt' => (int) ($typeCounts[''] ?? 0)],
        'Sales Customer' => ['label' => 'Sales Customer', 'cnt' => (int) ($typeCounts['Sales Customer'] ?? 0)],
        'Failed Payment' => ['label' => 'Failed Payment', 'cnt' => (int) ($typeCounts['Failed Payment'] ?? 0)],
    ],
    default => [],
};
foreach ($typeTabs as $typeKey => &$typeMeta) {
    $typeMeta['cnt'] = (int) ($typeCounts[$typeKey] ?? 0);
}
unset($typeMeta);

$stageOptions = StageCatalog::stagesFor($deptName);
if ($deptName === 'Parcel') {
    $stageOptions = $subType === 'Hold'
        ? array_values(array_diff($stageOptions, ['On the Way', 'Location Changed']))
        : array_values(array_diff($stageOptions, ['Hold']));
}
?>
<div class="la-workspace" data-live-calls-root="1" data-dept="<?= $e($deptName) ?>" data-department="<?= $e($deptName) ?>" data-agent-id="<?= $e($boundAgentId) ?>" data-version="<?= $e((string) ($liveSig['version'] ?? '')) ?>" data-can-sync="<?= $canLaunch ? '1' : '0' ?>">

<section class="la-toolbar-card">
    <h1><?= $e($displayTitle) ?></h1>
    <div class="la-toolbar-row">
        <div class="la-pill-group" role="navigation" aria-label="<?= $e($displayTitle) ?> type filter">
            <?php foreach ($typeTabs as $tVal => $tMeta): ?>
                <a href="<?= $e($buildUrl(['sub_type' => $tVal], ['stage'])) ?>" class="la-pill <?= $subType === $tVal ? 'active' : '' ?>">
                    <span><?= $e($tMeta['label']) ?></span>
                    <span class="la-pill-cnt"><?= (int) $tMeta['cnt'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>

        <div class="la-toolbar-right">
            <?php if (RbacPolicy::can($user, 'leads.create')): ?><button type="button" class="btn btn-secondary btn-sm" data-open-dialog="orderInputDialog">+ Add <?= $isFeedback ? 'Feedback' : 'Order' ?></button><?php endif; ?>
            <span class="stage-pill <?= $hasOutboundRoute ? 'pill-dot-info' : 'pill-dot-muted' ?>" title="Vozon agent and outbound number">
                <i class="dot"></i>
                <span>Agent: <strong><?= $e($boundAgentLabel) ?></strong> · <?= $hasOutboundRoute ? $e($effectiveDisplayPhone) : 'No number connected' ?></span>
            </span>
            <form method="POST" action="/calls/sync" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="return_to" value="<?= $e($currentUrl) ?>">
                <input type="hidden" name="full" value="1">
                <button type="submit" class="btn btn-secondary btn-sm">Sync &amp; Dispatch</button>
            </form>
            <button type="button" class="btn btn-secondary btn-sm" data-open-dialog="deptCampaignDrawer">Campaigns (<?= count($campaigns) ?>)</button>
            <?php if (RbacPolicy::can($user, 'departments.configure') || RbacPolicy::can($user, 'campaigns.manage')): ?>
                <button type="button" class="btn btn-secondary btn-sm" data-open-dialog="deptPromptDialog">AI Prompt</button>
            <?php endif; ?>
            <?php if ($canLaunch && $hasOutboundRoute): ?>
                <button type="button" id="btnOpenCallBatch" class="btn la-btn-call" data-default-count="<?= (int) $callableCount ?>">
                    <span class="dot dot-warning"></span>
                    Call (<span id="callBatchCountBadge"><?= (int) $callableCount ?></span>)
                </button>
            <?php endif; ?>
        </div>
    </div>

    <div class="la-pill-group" role="navigation" aria-label="Date shortcuts">
        <?php foreach (['' => 'All time', 'today' => 'Today ' . $todayLabel, 'yesterday' => 'Yesterday ' . $yesterdayLabel, '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $preset => $label): ?>
            <a href="<?= $e($buildUrl(['date_preset' => $preset], ['date_from', 'date_to'])) ?>" class="la-pill <?= $datePreset === $preset && ($preset !== '' || ($dateFrom === '' && $dateTo === '')) ? 'active' : '' ?>"><?= $e($label) ?></a>
        <?php endforeach; ?>
        <a href="<?= $e($buildUrl(['origin' => $originFilter === 'crm' ? '' : 'crm', 'crm' => $originFilter === 'crm' ? '' : '1'])) ?>" class="la-pill <?= $originFilter === 'crm' ? 'active' : '' ?>">
            <span class="dot pill-dot-info"></span>
            <span>From CRM</span>
            <span class="la-pill-cnt"><?= (int) $crmLeadsCount ?></span>
        </a>
    </div>

    <search>
        <form method="GET" action="/department" class="la-search-row" id="deptFilterForm">
            <input type="hidden" name="name" value="<?= $e($deptName) ?>">
            <?php if ($subType !== ''): ?><input type="hidden" name="sub_type" value="<?= $e($subType) ?>"><?php endif; ?>
            <select id="deptStageSel" name="stage" class="form-control" data-auto-submit="1" aria-label="Filter by status">
                <option value="">All Statuses (<?= (int) ($filterCounts['total'] ?? 0) ?>)</option>
                <optgroup label="Update Status Stages">
                    <?php foreach ($stageOptions as $stOpt): ?>
                        <option value="<?= $e($stOpt) ?>" <?= $stageFilter === $stOpt ? 'selected' : '' ?>><?= $e($stOpt) ?> (<?= (int) ($filterCounts[$stOpt] ?? 0) ?>)</option>
                    <?php endforeach; ?>
                </optgroup>
                <optgroup label="Queue &amp; Call Filters">
                    <?php
                    $alwaysShowQueueFilters = ['Queued'];
                    if ($deptName === 'Parcel' && $subType !== 'Hold') {
                        $alwaysShowQueueFilters[] = 'Location Changed';
                    }
                    foreach ($filterCounts as $filterStage => $filterCount):
                        if ($filterStage === 'total' || in_array($filterStage, $stageOptions, true)) { continue; }
                        if ($deptName === 'Parcel' && (($subType === 'Hold' && in_array($filterStage, ['On the Way', 'Location Changed'], true)) || ($subType !== 'Hold' && $filterStage === 'Hold'))) { continue; }
                        if (!in_array($filterStage, $alwaysShowQueueFilters, true) && (int) $filterCount === 0 && $stageFilter !== $filterStage) { continue; } ?>
                        <option value="<?= $e($filterStage) ?>" <?= $stageFilter === $filterStage ? 'selected' : '' ?>><?= $e($filterStage) ?> (<?= (int) $filterCount ?>)</option>
                    <?php endforeach; ?>
                </optgroup>
            </select>
            <?php if ($datePreset !== '' && $dateFrom === '' && $dateTo === ''): ?><input type="hidden" name="date_preset" value="<?= $e($datePreset) ?>"><?php endif; ?>
            <div class="la-search-input-wrap">
                <input id="deptSearchQ" name="q" type="search" value="<?= $e($search) ?>" class="form-control" placeholder="Search phone, name, order ID, city...">
            </div>
            <div class="la-date-pair">
                <input id="deptDateFrom" name="date_from" type="date" value="<?= $e($dateFrom) ?>" class="form-control" aria-label="From date">
                <span class="text-muted">to</span>
                <input id="deptDateTo" name="date_to" type="date" value="<?= $e($dateTo) ?>" class="form-control" aria-label="To date">
            </div>
            <select id="deptSourceSel" name="source" class="form-control" data-auto-submit="1" aria-label="Source Channel">
                <option value="">All Sources</option>
                <?php foreach ($sources as $src): ?>
                    <option value="<?= $e((string) $src) ?>" <?= $sourceFilter === $src ? 'selected' : '' ?>><?= $e((string) $src) ?></option>
                <?php endforeach; ?>
            </select>
            <select name="origin" class="form-control" data-auto-submit="1" aria-label="Record origin">
                <?php foreach (['' => 'All origins', 'crm' => 'CRM', 'api' => 'API', 'manual' => 'Manual', 'csv' => 'CSV', 'vozon' => 'Vozon'] as $ov => $ol): ?>
                    <option value="<?= $e($ov) ?>" <?= $originFilter === $ov ? 'selected' : '' ?>><?= $e($ol) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="deptSortSel" name="sort" class="form-control" data-auto-submit="1" aria-label="Sort order">
                <option value="latest_call" <?= $sort === 'latest_call' ? 'selected' : '' ?>>Sort: Latest activity</option>
                <option value="id_desc" <?= $sort === 'id_desc' ? 'selected' : '' ?>>Sort: Newest lead</option>
                <option value="duration_desc" <?= $sort === 'duration_desc' ? 'selected' : '' ?>>Sort: Longest call</option>
                <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Sort: Name A–Z</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <a href="<?= $e($buildUrl(['export' => 'csv'])) ?>" class="btn btn-secondary btn-sm" data-no-spa download>Export CSV</a>
            <?php if (($deptName !== 'Parcel' && $subType !== '') || $stageFilter !== '' || $sourceFilter !== '' || $originFilter !== '' || $datePreset !== '' || $dateFrom !== '' || $dateTo !== '' || $search !== ''): ?>
                <a href="/department?name=<?= rawurlencode($deptName) ?><?= $deptName === 'Parcel' && $subType !== '' ? '&sub_type=' . rawurlencode($subType) : '' ?>" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>
    </search>
</section>

<?php require __DIR__ . '/_campaign_banner.php'; ?>
<?php
$qs = $queueSummary ?? ['queued' => 0, 'sending' => 0, 'failed' => 0, 'uncertain' => 0, 'waiting_reason' => '', 'uncertain_reason' => ''];
$qCnt = (int) ($qs['queued'] ?? 0);
$sCnt = (int) ($qs['sending'] ?? 0);
$fCnt = (int) ($qs['failed'] ?? 0);
$uCnt = (int) ($qs['uncertain'] ?? 0);
$waitReason = trim((string) ($qs['waiting_reason'] ?? ''));
$uncertainReason = trim((string) ($qs['uncertain_reason'] ?? ''));
$autoCallOn = (int) ($dept['auto_call_enabled'] ?? 0) === 1;
$winStart12 = Clock::formatHm12h((string) ($dept['calling_start'] ?? '09:00'));
$winEnd12 = Clock::formatHm12h((string) ($dept['calling_end'] ?? '18:00'));
$boundAgentObj = null;
foreach ($vozonAgents as $va) {
    if ((string) ($va['id'] ?? '') === $boundAgentId && $boundAgentId !== '') {
        $boundAgentObj = $va;
        break;
    }
}
$boundStatus = (string) ($boundAgentObj['status'] ?? '');
?>
<?php if ($boundAgentId === ''): ?>
    <div class="hr-sync-warning" role="status">No Vozon agent is connected to <strong><?= $e($displayTitle) ?></strong>. Connect an agent in <a href="/department-settings">Department Calling &amp; Agent Setup</a> so calling can start.</div>
<?php elseif ($boundAgentObj !== null && !\LeadOps\Domain\Call\VozonAgentStatus::isUsable($boundStatus)): ?>
    <div class="hr-sync-warning" role="status">Connected agent <strong><?= $e($boundAgentLabel) ?></strong> is currently <strong><?= $e($boundStatus !== '' ? $boundStatus : 'not Live') ?></strong> in Vozon — publish/set it to Live in Vozon so calls can start.</div>
<?php elseif (!$hasOutboundRoute): ?>
    <div class="hr-sync-warning" role="status">Connected agent <strong><?= $e($boundAgentLabel) ?></strong> has no Outbound/Both Ready phone number linked in Vozon Phone Numbers — calling is paused until a number is assigned.</div>
<?php elseif (!$autoCallOn): ?>
    <div class="hr-sync-warning" role="status">Automatic calling is disabled for <strong><?= $e($displayTitle) ?></strong>. Enable Auto-Call in <a href="/department-settings">Department Calling &amp; Agent Setup</a> (Window: <?= $e($winStart12) ?>–<?= $e($winEnd12) ?> IST).</div>
<?php endif; ?>

<div class="hr-scope-bar" role="status">
    <span><strong><?= $e($displayTitle) ?><?= $subType !== '' ? (' · ' . $e($subType)) : '' ?></strong> · <?= (int) $totalMatching ?> matching record(s) · <?= $e($periodLabel) ?> (IST)</span>
    <?php if ($isSales): ?><span>Intake &amp; Calling Window: <strong><?= $e($winStart12) ?> – <?= $e($winEnd12) ?> IST</strong> (daytime data excluded)</span><?php endif; ?>
    <?php if ($stageFilter !== ''): ?><a href="<?= $e($buildUrl([], ['stage'])) ?>">Clear filter: <?= $e($stageFilter) ?> ✕</a><?php endif; ?>
</div>

<section class="<?= $e($gridCls) ?>" aria-label="<?= $e($displayTitle) ?> summary filters">
    <?php foreach ($cards as [$cLabel, $cVal, $cNote, $cColor, $cHref, $cActive]): ?>
        <a class="hr-report-metric <?= $cActive ? 'kpi-active' : '' ?>" href="<?= $e($cHref) ?>">
            <div class="hr-report-label hr-report-<?= $e($cColor) ?>"><?= $e($cLabel) ?></div>
            <div class="hr-report-value"><?= (int) $cVal ?></div>
            <div class="hr-report-note"><?= $e($cNote) ?></div>
        </a>
    <?php endforeach; ?>
</section>

<section class="la-card">
    <div class="la-card-header">
        <div class="inline-form">
            <strong><?= $e($displayTitle) ?> · Records</strong>
            <label class="inline-form text-muted"><input type="checkbox" id="selectVisibleContacts" aria-label="Select all callable records"> Select all callable</label>
            <span class="text-muted"><?= (int) $totalMatching ?> record(s)</span>
        </div>
        <span class="text-muted" id="liveSyncStatusBadge">Live Vozon sync active</span>
    </div>

    <div class="call-card-grid hr-candidate-grid" role="list" aria-label="<?= $e($displayTitle) ?> records">
        <?php if ($leads === []): ?>
            <div class="call-log-empty">
                No records match the current filter in <?= $e($displayTitle) ?>.
            </div>
        <?php else: ?>
            <?php foreach ($leads as $lead):
                $lid = (int) $lead['id'];
                $phone = (string) ($lead['phone_e164'] ?? '');
                $dnc = (int) ($lead['do_not_call'] ?? 0) === 1;
                $stage = (string) ($lead['department_stage'] ?? '');
                $callStatus = (string) ($lead['call_status'] ?? 'Pending Call');
                $autoJobStatus = (string) ($lead['auto_call_status'] ?? '');
                $leadHistory = $callHistory[$lid] ?? [];
                $latestCall = $leadHistory[0] ?? null;
                $durSec = (int) ($lead['call_duration'] ?? ($latestCall['duration_sec'] ?? 0));
                $durShown = $durSec > 0 ? sprintf('%d:%02d', intdiv($durSec, 60), $durSec % 60) : '—';
                $origins = array_values(array_filter(explode(',', (string) ($lead['origin_labels'] ?? ''))));
                $isCrm = in_array('crm', $origins, true) || !empty($lead['api_key_id']) || !empty($lead['external_id']);
                $cf = json_decode((string) ($lead['custom_fields_json'] ?? ''), true);
                $cf = is_array($cf) ? $cf : [];
                $orderPlan = OrderWorkflow::callPlan($deptName, $cf, $stage);
                $callReady = $orderPlan['eligible'] && ($deptName !== 'Feedback' || $orderPlan['run_after'] <= Clock::utcNow());
                $leadTypeLabel = $isFinalSales ? '' : (string) ($cf['lead_type'] ?? ($stage === 'Failed Payment' || $stage === 'Hold' ? $stage : ''));
                $phoneKey = CallRepository::phoneLookupKey($phone);
                $callCount = $phoneKey !== '' ? (int) ($phoneCallCounts[$phoneKey] ?? count($leadHistory)) : count($leadHistory);
                $latestCallAt = (string) ($lead['latest_call_at'] ?? ($latestCall['started_at'] ?? ''));
                $activityTs = $latestCallAt !== '' ? $latestCallAt : (string) ($lead['updated_at'] ?? $lead['created_at']);
                $startedIst = $activityTs !== '' ? Clock::formatUtcToIst($activityTs, 'd M, h:i A') : '—';
                $audioUrl = trim((string) ($lead['call_recording_url'] ?? ($lead['recording_url'] ?? ($latestCall['recording_url'] ?? ''))));
                $localCallId = !empty($lead['call_id']) ? (int) $lead['call_id'] : (!empty($latestCall['id']) ? (int) $latestCall['id'] : 0);
                $latestProviderCallId = trim((string) ($lead['vozon_call_id'] ?? ($latestCall['provider_call_id'] ?? '')));
                $hasRecording = $audioUrl !== '' && ($localCallId > 0 || $lid > 0);
                $audioSrc = $localCallId > 0 ? ('/calls/' . $localCallId . '/audio') : ('/audio?lead_id=' . $lid);
                $waDigits = PhoneNormalizer::whatsappDigits($phone);

                $isNeutralStage = in_array($stage, ['', 'Sales Customer', 'Failed Payment', 'Pending Call', 'On the Way', 'Hold', 'Pending Feedback'], true);
                if (!$isNeutralStage) {
                    $displayStatus = $stage;
                } elseif ($leadHistory === [] && in_array($callStatus, ['', 'Pending Call', 'Not Called', 'Queued'], true)) {
                    if (in_array($autoJobStatus, ['queued', 'sending', 'uncertain'], true)) {
                        $displayStatus = 'Queued';
                    } elseif ($autoJobStatus === 'failed') {
                        $displayStatus = 'Dispatch Failed';
                    } else {
                        $displayStatus = 'Not Called';
                    }
                } else {
                    $displayStatus = $callStatus !== '' ? $callStatus : ($stage !== '' ? $stage : 'Not Called');
                }
                $normCallBadge = strtoupper(str_replace(' ', '_', trim($callStatus)));
                $normDisplayBadge = strtoupper(str_replace(' ', '_', trim($displayStatus)));
                if ($deptName === 'Parcel' && $normDisplayBadge === 'CALL_RECEIVED') {
                    $displayStatus = 'Other Problem';
                }

                $statusClass = match ($displayStatus) {
                    'Call Received', 'Order Done', 'Final Customer Order', 'Interested', 'Today Final Order', 'Today Final', 'All Done', 'Delivered', 'Satisfied', 'Resolved', 'Agree to Order Receive' => 'pill-dot-success',
                    'Call Failed', 'Wrong Number', 'Not Interested', 'Dispatch Failed', 'Order Cancelled', 'Final Order Cancelled', 'Complaint Registered', 'Executive Related Problem', 'Parcel Related Problem', 'Product Related Problem', 'Escalated' => 'pill-dot-danger',
                    'Not Received', 'Pending Call', 'Pending Feedback', 'Queued', 'Next Follow-up', 'Other Problem', 'Unclear', 'Waiting for Customer' => 'pill-dot-warning',
                    default => 'pill-dot-info',
                };
                $cardAccent = $statusClass === 'pill-dot-success' ? 'is-success' : ($statusClass === 'pill-dot-danger' ? 'is-failed' : ($statusClass === 'pill-dot-warning' ? 'is-warning' : ''));

                $summaryParts = [];
                if (!empty($lead['interest_summary'])) {
                    $summaryParts[] = (string) $lead['interest_summary'];
                } elseif (!empty($lead['ai_notes'])) {
                    $summaryParts[] = (string) $lead['ai_notes'];
                } else {
                    $summaryParts[] = (string) $orderPlan['reason'];
                }
                if ($isFeedback && $autoJobStatus === 'accepted' && $stage === 'Pending Feedback') {
                    $summaryParts[] = 'Call sent; awaiting recorded feedback result';
                }
                if ($isFeedback && !empty($orderPlan['run_after'])) {
                    $summaryParts[] = 'Due: ' . Clock::formatUtcToIst($orderPlan['run_after'], 'd M Y, h:i A') . ' IST';
                }
                $summaryText = implode("\n", array_unique(array_filter(array_map('trim', $summaryParts))));

                $detailsPayload = Sanitizer::jsonForScript([
                    'id' => $lid,
                    'name' => (string) $lead['name'],
                    'phone' => $phone,
                    'phone_e164' => $phone,
                    'email' => (string) ($lead['email'] ?? ''),
                    'city' => (string) ($lead['city'] ?? ''),
                    'source' => (string) ($lead['source'] ?? ''),
                    'department' => $deptName,
                    'stage' => $stage,
                    'call_status' => $callStatus,
                    'ai_notes' => (string) ($lead['ai_notes'] ?? ''),
                    'interest_summary' => (string) ($lead['interest_summary'] ?? ''),
                    'call_started' => $activityTs !== '' ? Clock::formatUtcToIst($activityTs, 'd M, h:i A') . ' IST' : '',
                    'call_duration' => $durSec,
                    'interested_product' => (string) ($cf['interested_product'] ?? ($cf['product_name'] ?? '')),
                    'budget' => (string) ($cf['budget'] ?? ($cf['order_amount'] ?? '')),
                    'customer_requirement' => (string) ($cf['customer_requirement'] ?? ($lead['ai_notes'] ?? '')),
                    'order_id' => (string) ($cf['order_id'] ?? ''),
                    'transcript' => (string) ($lead['call_transcription'] ?? ($lead['transcript'] ?? ($latestCall['transcription'] ?? ''))),
                    'transcription' => (string) ($lead['call_transcription'] ?? ($lead['transcript'] ?? ($latestCall['transcription'] ?? ''))),
                    'recording_url' => $audioUrl,
                    'has_recording' => $hasRecording,
                    'call_id' => $localCallId > 0 ? $localCallId : null,
                    'custom_fields' => $cf,
                    'call_history' => array_map(static function (array $hc): array {
                        return [
                            'call_id' => (int) ($hc['id'] ?? 0),
                            'call_status' => (string) ($hc['status_assigned'] ?? ($hc['status'] ?? '')),
                            'duration_sec' => (int) ($hc['duration_sec'] ?? 0),
                            'call_started' => Clock::formatUtcToIst((string) ($hc['started_at'] ?? ''), 'd M, h:i A'),
                            'recording_url' => (string) ($hc['recording_url'] ?? ''),
                            'transcription' => (string) ($hc['transcription'] ?? ''),
                        ];
                    }, $leadHistory),
                ]);
                ?>
                <article class="call-log-card hr-activity-card hr-candidate-card <?= $cardAccent ?>" role="listitem">
                    <div class="call-log-cell call-log-call-id">
                        <label class="call-log-select">
                            <input
                                type="checkbox"
                                class="contact-select-check"
                                value="<?= $lid ?>"
                                data-phone="<?= $e($phone) ?>"
                                data-name="<?= $e((string) $lead['name']) ?>"
                                data-dnc="<?= $dnc ? '1' : '0' ?>"
                                <?= $dnc || !$callReady ? 'disabled' : '' ?>
                                aria-label="Select <?= $e((string) $lead['name']) ?>"
                            >
                        </label>
                        <div class="call-log-cell-copy">
                            <span class="call-log-label">Record</span>
                            <strong class="call-log-value">#<?= $lid ?></strong>
                            <?php if ($isFinalSales && !empty($cf['routed_from_department'])):
                                $routedFromLabel = (string) $cf['routed_from_department']; ?>
                                <span class="badge <?= $routedFromLabel === 'Failed Payment' ? 'badge-warning' : 'badge-info' ?>">From <?= $e($routedFromLabel) ?></span>
                            <?php elseif ($isCrm): ?>
                                <span class="badge badge-success">From CRM</span>
                            <?php endif; ?>
                            <?php foreach ($origins as $origin):
                                if ($origin === 'crm') { continue; } ?>
                                <span class="badge badge-info"><?= $e(ucfirst($origin)) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Lead</span>
                        <strong class="call-log-value"><?= $e((string) $lead['name']) ?></strong>
                        <div class="phone-line-with-count">
                            <span class="call-log-subvalue mono"><?= $e($phone) ?></span>
                            <span class="badge <?= $callCount > 0 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $callCount ?> <?= $callCount === 1 ? 'call' : 'calls' ?></span>
                        </div>
                        <span class="call-log-subvalue">
                            <?= $e((string) ($lead['source'] ?? 'Other Data')) ?><?= !empty($lead['city']) ? ' · ' . $e((string) $lead['city']) : '' ?>
                        </span>
                        <?php
                        $isLocChangedBadge = !empty($cf['location_changed']) && !in_array(strtolower((string) $cf['location_changed']), ['0', 'false', 'no'], true);
                        $prevLocVal = trim((string) ($cf['previous_location'] ?? ($cf['pickup_location'] ?? '')));
                        $currLocVal = trim((string) ($cf['current_location'] ?? ($cf['forward_location'] ?? '')));
                        if ($cf !== []): ?>
                            <div class="call-log-status-pills mt-4">
                                <?php if ($isLocChangedBadge): ?>
                                    <span class="badge badge-info">Location Changed: <?= $e($prevLocVal !== '' && $currLocVal !== '' ? ($prevLocVal . ' → ' . $currLocVal) : ($currLocVal !== '' ? $currLocVal : 'Updated')) ?></span>
                                <?php endif; ?>
                                <?php foreach (array_intersect_key($cf, array_flip(['order_id', 'interested_product', 'budget', 'customer_requirement', 'tracking_number', 'courier_name', 'current_location', 'expected_delivery_date', 'hold_reason', 'order_status', 'product_name', 'order_amount', 'amount_due', 'payment_status'])) as $ck => $cv):
                                    if ($ck === 'lead_type' || ($isLocChangedBadge && $ck === 'current_location') || $cv === '' || $cv === null) { continue; } ?>
                                    <span class="badge badge-neutral"><?= $e(ucwords(str_replace('_', ' ', (string) $ck))) ?>: <?= $e((string) $cv) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($latestProviderCallId !== ''): ?>
                            <span class="call-log-subvalue mono hr-activity-call-id" title="<?= $e($latestProviderCallId) ?>">Latest call: <?= $e($latestProviderCallId) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="call-log-cell call-log-status">
                        <span class="call-log-label">Status</span>
                        <div class="call-log-status-pills">
                            <span class="stage-pill <?= $statusClass ?>"><i class="dot"></i> <?= $e($displayStatus) ?></span>
                            <?php if ($leadTypeLabel !== '' && $leadTypeLabel !== $displayStatus): ?>
                                <span class="badge badge-neutral"><?= $e($leadTypeLabel) ?></span>
                            <?php endif; ?>
                            <?php if ($callStatus !== '' && $callStatus !== 'Pending Call' && $callStatus !== $displayStatus && !($deptName === 'Parcel' && $normCallBadge === 'CALL_RECEIVED')): ?>
                                <span class="badge badge-info"><?= $e($callStatus) ?></span>
                            <?php endif; ?>
                            <?php if ($dnc): ?>
                                <span class="badge badge-danger">Do Not Call</span>
                            <?php endif; ?>
                            <?php if ((int) ($dept['auto_call_enabled'] ?? 0) !== 1): ?>
                                <span class="badge badge-warning">Auto-call off</span>
                            <?php elseif ($boundAgentId === ''): ?>
                                <span class="badge badge-warning">No agent</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Duration</span>
                        <strong class="call-log-value"><?= $e($durShown) ?></strong>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label"><?= $latestCallAt !== '' ? 'Last Call' : 'Added' ?></span>
                        <strong class="call-log-value"><?= $e($startedIst) ?> IST</strong>
                    </div>

                    <div class="call-log-recording">
                        <span class="call-log-label">Notes / नोट्स</span>
                        <p class="hr-candidate-notes"><?= nl2br($e($summaryText !== '' ? $summaryText : 'Pending call')) ?></p>
                        <span class="call-log-label">Call Audio</span>
                        <?php if ($hasRecording): ?>
                            <audio controls preload="none" class="mini-audio" src="<?= $e($audioSrc) ?>" data-audio-player aria-label="Call recording for <?= $e((string) $lead['name']) ?>"></audio>
                        <?php else: ?>
                            <span class="call-log-no-audio">No recording</span>
                        <?php endif; ?>
                    </div>

                    <div class="call-log-actions hr-activity-actions" aria-label="Actions for <?= $e((string) $lead['name']) ?>">
                        <?php if ($canEditLeads): ?>
                            <?php if (in_array('Interested', $stageOptions, true)): ?>
                                <form method="POST" action="/department/stage" class="inline-form">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                    <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                    <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                    <button type="submit" name="department_stage" value="Interested" class="btn btn-sm <?= $stage === 'Interested' ? 'btn-success' : 'btn-secondary' ?>">Interested</button>
                                </form>
                            <?php endif; ?>
                            <?php if (in_array('Not Interested', $stageOptions, true)): ?>
                                <form method="POST" action="/department/stage" class="inline-form">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                    <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                    <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                    <button type="submit" name="department_stage" value="Not Interested" class="btn btn-sm <?= $stage === 'Not Interested' ? 'btn-danger' : 'btn-secondary' ?>">Not Interested</button>
                                </form>
                            <?php endif; ?>
                            <div class="status-menu-wrap">
                                <button
                                    type="button"
                                    id="sp-status-trigger-<?= $lid ?>"
                                    class="btn btn-secondary btn-sm status-menu-trigger"
                                    popovertarget="sp-status-menu-<?= $lid ?>"
                                    aria-haspopup="menu"
                                    aria-expanded="false"
                                >
                                    Update Status <span class="status-caret" aria-hidden="true">&#9662;</span>
                                </button>
                                <div id="sp-status-menu-<?= $lid ?>" popover="auto" class="status-menu-popover">
                                    <form method="POST" action="/department/stage" class="status-menu-form">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                        <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                        <div class="status-menu-list" focusgroup="menu nomemory" aria-labelledby="sp-status-trigger-<?= $lid ?>">
                                            <?php foreach ($stageOptions as $stOpt):
                                                $isCurrent = $stage === $stOpt;
                                                $optDot = match ($stOpt) {
                                                    'Call Received', 'Order Done', 'Final Customer Order', 'Interested', 'Today Final Order', 'Today Final', 'All Done', 'Delivered', 'Satisfied', 'Resolved', 'Agree to Order Receive' => 'dot-success',
                                                    'Call Failed', 'Wrong Number', 'Not Interested', 'Order Cancelled', 'Final Order Cancelled', 'Complaint Registered', 'Executive Related Problem', 'Parcel Related Problem', 'Product Related Problem', 'Escalated' => 'dot-danger',
                                                    'Pending Call', 'Not Received', 'Pending Feedback', 'Next Follow-up', 'Other Problem', 'Waiting for Customer' => 'dot-warning',
                                                    default => 'dot-info',
                                                };
                                                ?>
                                                <button
                                                    type="submit"
                                                    name="department_stage"
                                                    value="<?= $e($stOpt) ?>"
                                                    class="status-menu-item<?= $isCurrent ? ' is-current' : '' ?>"
                                                    <?= $isCurrent ? 'aria-current="true"' : '' ?>
                                                >
                                                    <span class="dot <?= $optDot ?>" aria-hidden="true"></span>
                                                    <span class="status-menu-label"><?= $e($stOpt) ?></span>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        <?php endif; ?>
                        <?php if ($canLaunch && $hasOutboundRoute && !$dnc && $callReady): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="<?= $e($deptName) ?>" data-lead-name="<?= $e((string) $lead['name']) ?>" data-lead-phone="<?= $e($phone) ?>">Call</button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($detailsPayload) ?>">Details</button>
                        <?php if ($waDigits !== ''): ?>
                            <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">WA</a>
                        <?php endif; ?>
                        <?php if ($canEditLeads): ?>
                            <form method="POST" action="/contacts/dnc" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><?= $dnc ? 'Allow' : 'DNC' ?></button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
    <?php if ((int) ($activityPageCount ?? 1) > 1): ?>
        <nav class="pagination" aria-label="<?= $e($displayTitle) ?> pages">
            <span class="text-muted">Page <?= (int) $activityPage ?> of <?= (int) $activityPageCount ?></span>
            <?php if ((int) $activityPage > 1): ?>
                <a class="btn btn-secondary btn-sm" href="<?= $e($buildUrl(['activity_page' => (int) $activityPage - 1])) ?>">Previous</a>
            <?php endif; ?>
            <?php if ((int) $activityPage < (int) $activityPageCount): ?>
                <a class="btn btn-secondary btn-sm" href="<?= $e($buildUrl(['activity_page' => (int) $activityPage + 1])) ?>">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>

<dialog id="deptCallBatchDialog" class="app-dialog" closedby="any" aria-labelledby="deptCallBatchTitle">
    <div class="dialog-header">
        <div>
            <h2 id="deptCallBatchTitle" class="dialog-title">Start <?= $e($displayTitle) ?> Bulk Call Batch</h2>
            <div class="text-muted"><?= $e($displayTitle) ?> · Window <?= $e(Clock::formatHm12h((string) ($dept['calling_start'] ?? '09:00'))) ?>–<?= $e(Clock::formatHm12h((string) ($dept['calling_end'] ?? '18:00'))) ?> IST</div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/department/call-batch" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="selected_ids" id="callBatchSelectedIds" value="[]">
        <input type="hidden" name="filter_stage" value="<?= $e($stageFilter) ?>">
        <input type="hidden" name="filter_source" value="<?= $e($sourceFilter) ?>">
        <input type="hidden" name="filter_date_preset" value="<?= $e($datePreset) ?>">
        <input type="hidden" name="filter_q" value="<?= $e($search) ?>">
        <input type="hidden" name="filter_sub_type" value="<?= $e($subType) ?>">
        <input type="hidden" name="filter_origin" value="<?= $e($originFilter) ?>">
        <input type="hidden" name="filter_date_from" value="<?= $e($dateFrom) ?>">
        <input type="hidden" name="filter_date_to" value="<?= $e($dateTo) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="software-card">
                <strong id="callBatchSummary">All <?= (int) $callableCount ?> filtered contact(s) auto-selected</strong>
                <div id="callBatchNumbersPreview" class="text-muted mono mt-12"></div>
            </div>
            <div class="field">
                <label for="cbName">Batch Name *</label>
                <input id="cbName" name="campaign_name" type="text" class="form-control" required maxlength="150" value="<?= $e($displayTitle . ' Call Batch · ' . Clock::istNow()->format('d M, g:i A')) ?>">
            </div>
            <div class="field">
                <label>Vozon AI Voice Agent *</label>
                <input type="hidden" name="launch_agent_id" value="<?= $e($boundAgentId) ?>">
                <div class="form-control" aria-label="Fixed <?= $e($displayTitle) ?> Vozon agent"><?= $e($boundAgentLabel . ($effectiveDisplayPhone !== '' ? ' · ' . $effectiveDisplayPhone : '')) ?></div>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="cbConcurrency">Concurrency</label>
                    <input id="cbConcurrency" name="concurrency" type="number" min="1" max="10" value="3" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbDailyLimit">Daily Limit</label>
                    <input id="cbDailyLimit" name="daily_limit" type="number" min="1" max="5000" value="250" class="form-control" required>
                </div>
                <?php
                $defRetries = max(0, min(10, (int) ($dept['auto_retry_attempts'] ?? 1)));
                $defDelayHours = max(1, min(168, (int) ceil(((int) ($dept['auto_retry_delay_minutes'] ?? 60)) / 60)));
                ?>
                <div class="field">
                    <label for="cbRetries">Retry Attempts</label>
                    <input id="cbRetries" name="retry_attempts" type="number" min="0" max="10" value="<?= $defRetries ?>" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbRetryDelay">Retry After (Hours)</label>
                    <input id="cbRetryDelay" name="retry_delay_hours" type="number" min="1" max="168" value="<?= $defDelayHours ?>" class="form-control" required>
                </div>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Launch &amp; Call Now</button>
        </div>
    </form>
</dialog>

<?php require __DIR__ . '/_campaign_drawer.php'; ?>
<?php require __DIR__ . '/_prompt_modal.php'; ?>
<?php require __DIR__ . '/_order_input.php'; ?>
<?php require __DIR__ . '/_transcript_modal.php'; ?>

<dialog id="aiCallDialog" class="app-dialog" aria-labelledby="aiCallName">
    <div class="dialog-header">
        <div>
            <h1 id="aiCallName" class="dialog-title">Triggering Call</h1>
            <div id="aiCallPhone" class="text-muted mono"></div>
        </div>
        <span id="aiCallTimer" class="badge badge-success mono">00:00</span>
    </div>
    <div class="dialog-body">
        <p id="aiCallStatus"><strong>Connecting...</strong></p>
        <p id="aiCallNotes" class="text-muted mt-12"></p>
        <div id="aiCallLiveBox" class="mt-12 hidden">
            <audio id="aiCallAudio" controls preload="metadata" class="audio-player mb-12 hidden" data-audio-player></audio>
            <div id="aiCallTurns" class="transcript-thread"></div>
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn btn-primary" data-close-dialog autofocus>Close</button>
    </div>
</dialog>
</div>
