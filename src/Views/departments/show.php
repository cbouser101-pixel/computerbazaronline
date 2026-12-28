<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$deptName = (string) $dept['name'];
$isHrCalling = $deptName === 'HR Calling';
$canManageCampaigns = RbacPolicy::can($user, 'campaigns.manage');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');
$canImport = RbacPolicy::can($user, 'leads.import');
$canCreate = RbacPolicy::can($user, 'leads.create');
$canCall = RbacPolicy::can($user, 'leads.call');
$canEdit = RbacPolicy::can($user, 'leads.edit');
$canDelete = RbacPolicy::can($user, 'leads.delete');
$canDeleteCall = RbacPolicy::can($user, 'calls.delete');

$dateFrom = (string) ($dateFrom ?? '');
$dateTo = (string) ($dateTo ?? '');
$dateMode = (string) ($dateMode ?? 'activity');
$sort = (string) ($sort ?? 'latest_call');
$calMonth = (string) ($calMonth ?? substr(Clock::istTodayDate(), 0, 7));
$calendarDays = $calendarDays ?? [];
$showCalendar = !empty($showCalendar);
$vozonAgents = $vozonAgents ?? [];
$recentCalls = $recentCalls ?? [];
$callHistory = $callHistory ?? [];
$phoneCallCounts = $phoneCallCounts ?? [];
$showRecentCalls = !empty($showRecentCalls);
$crmOnly = !empty($crmOnly);
$originFilter = (string) ($originFilter ?? '');
$crmLeadsCount = (int) ($crmLeadsCount ?? 0);
$crmSummary = $crmSummary ?? [];

$agentFilter = (string) ($agentFilter ?? '');
$callAgents = $callAgents ?? [];
$liveSig = $liveSig ?? ['version' => '', 'active_calls' => 0];
$currentParams = array_filter([
    'name' => $deptName,
    'stage' => $stageFilter,
    'source' => $sourceFilter,
    'agent_id' => trim((string) ($dept['vozon_agent_id'] ?? '')) === '' ? $agentFilter : '',
    'date_preset' => $datePreset,
    'date_from' => $dateFrom,
    'date_to' => $dateTo,
    'date_mode' => $isHrCalling && $dateMode === 'call' ? 'call' : '',
    'sort' => $sort !== 'latest_call' ? $sort : '',
    'q' => $search,
    'origin' => $originFilter,
    'view' => $showRecentCalls ? 'calls' : 'contacts',
], static fn (string $v): bool => $v !== '');
$currentUrl = '/department?' . http_build_query($currentParams);
$crmToggleUrl = '/department?' . http_build_query(['name' => $deptName, 'origin' => 'crm']);
$allCallsBackUrl = '/department?' . http_build_query(['name' => $deptName]);
$stageFilterUrl = static function (string $targetStage) use ($currentParams, $deptName): string {
    $params = $currentParams;
    $params['name'] = $deptName;
    unset($params['call_page']);
    if ($targetStage === '') {
        unset($params['stage']);
    } else {
        $params['stage'] = $targetStage;
    }
    return '/department?' . http_build_query($params);
};
$dateFilterUrl = static function (string $preset, bool $clearStage = false) use ($currentParams, $deptName): string {
    $params = $currentParams;
    $params['name'] = $deptName;
    unset($params['date_from'], $params['date_to'], $params['date_preset'], $params['call_page']);
    if ($clearStage) {
        unset($params['stage']);
    }
    if ($preset !== '') {
        $params['date_preset'] = $preset;
    }
    return '/department?' . http_build_query($params);
};
$contactsUrl = '/department?' . http_build_query(array_merge($currentParams, ['view' => 'contacts']));
$recentUrl = '/department?' . http_build_query(array_merge($currentParams, ['view' => 'calls']));
$calToggleUrl = '/department?' . http_build_query(array_merge($currentParams, ['cal' => $showCalendar ? '0' : '1', 'cal_month' => $calMonth]));
$defaultCampName = $deptName
    . ($stageFilter !== '' ? ' · ' . $stageFilter : '')
    . ' · ' . Clock::formatUtcToIst(Clock::utcNow(), 'd M g:i A');

$callableCount = (int) ($callableCount ?? 0);
$totalLeads = max(0, (int) ($stats['total'] ?? 0));
$calledCount = (int) ($stats['called'] ?? 0);
$allAgentCallsCount = max(0, (int) ($allAgentCallsCount ?? 0));
$allTimeCallsCount = max(0, (int) ($allTimeCallsCount ?? $allAgentCallsCount));
$todayLabel = Clock::istNow()->format('j M');
$yesterdayLabel = Clock::istNow()->modify('-1 day')->format('j M');
$lastCallLabel = Clock::formatUtcToIst($latestCallStartedAt ?? null, 'j M Y, g:i A');
$periodLabel = match ($datePreset) {
    'today' => 'Today',
    'yesterday' => 'Yesterday',
    '7d' => 'Last 7 days',
    '30d' => 'Last 30 days',
    default => $dateFrom !== '' || $dateTo !== '' ? trim($dateFrom . ' to ' . $dateTo) : 'All time',
};
$dialRate = $isHrCalling
    ? ($allAgentCallsCount > 0 ? (int) round(((int) ($stats['received'] ?? 0) / $allAgentCallsCount) * 100) : 0)
    : ($totalLeads > 0 ? (int) round(($calledCount / $totalLeads) * 100) : 0);

$boundAgentId = (string) ($dept['vozon_agent_id'] ?? '');
$sharedOutboundPhone = trim((string) ($sharedOutboundPhone ?? ''));
$boundAgentObj = null;
$phoneEnabledAgents = [];
foreach ($vozonAgents as $va) {
    $vaPhone = trim((string) ($va['phone'] ?? ''));
    if ($vaPhone !== '') {
        $phoneEnabledAgents[] = (string) ($va['name'] ?? $va['id']) . ' (' . $vaPhone . ')';
        if ($sharedOutboundPhone === '') {
            $sharedOutboundPhone = $vaPhone;
        }
    }
    if ((string) ($va['id'] ?? '') === $boundAgentId) {
        $boundAgentObj = $va;
    }
}
$boundAgentLabel = $boundAgentObj !== null ? (string) ($boundAgentObj['name'] ?? $boundAgentId) : ($boundAgentId !== '' ? ('Agent · ' . substr($boundAgentId, -6)) : 'Not assigned');
$boundAgentPhone = $boundAgentObj !== null ? trim((string) ($boundAgentObj['phone'] ?? '')) : '';
$effectiveDisplayPhone = $boundAgentPhone !== '' ? $boundAgentPhone : $sharedOutboundPhone;
$boundAgentNoPhone = $boundAgentId !== '' && $boundAgentObj !== null && $effectiveDisplayPhone === '';

$stageDotClass = static function (string $st): string {
    return match ($st) {
        'Interview Interested', 'Today Final Confirmed', 'Delivered', 'Payment Received', 'Order Done', 'Final Customer', 'Satisfied', 'Resolved', 'Reconciled' => 'pill-dot-success',
        'Call Failed', 'Wrong Number', 'Not Interested', 'Cancelled', 'Payment Failed', 'Order Cancelled', 'RTO', 'Escalated', 'Disputed', 'Not Satisfied' => 'pill-dot-danger',
        'Not Received', 'Hold', 'Old Pending Interview', 'Next Follow-up Interview', 'Refund Pending', 'Waiting for Customer' => 'pill-dot-warning',
        'Call Received', 'On the Way', 'Contacted', 'In Progress' => 'pill-dot-info',
        default => 'pill-dot-muted',
    };
};
?>
<div class="la-header">
    <div>
        <h1><?= $e($deptName) ?></h1>
    </div>
    <div class="header-actions">
        <button type="button" class="btn btn-secondary" data-open-dialog="deptCampaignDrawer">Campaigns (<?= count($campaigns) ?>)</button>
        <?php if (RbacPolicy::can($user, 'departments.configure') || $canManageCampaigns): ?>
            <button type="button" class="btn btn-secondary" data-open-dialog="deptPromptDialog">AI Prompt</button>
        <?php endif; ?>
        <form method="POST" action="/calls/sync" class="inline-form">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="return_to" value="<?= $e($currentUrl) ?>">
            <?php if ($isHrCalling): ?><input type="hidden" name="full" value="1"><?php endif; ?>
            <button type="submit" class="btn btn-secondary"><?= $isHrCalling ? 'Sync all Vozon calls' : 'Sync Vozon' ?></button>
        </form>
        <?php if ($canImport): ?>
            <button type="button" class="btn btn-secondary" data-open-dialog="deptCsvImportDialog">CSV Bulk Import</button>
        <?php endif; ?>
        <?php if ($canCreate): ?>
            <button type="button" class="btn btn-secondary" data-open-dialog="deptAddLeadDialog">+ Add Lead</button>
        <?php endif; ?>
        <?php if ($isHrCalling): ?>
            <a class="btn btn-secondary" href="/department?name=HR+Interview">HR Interview →</a>
        <?php endif; ?>
    </div>
</div>

<!-- Lead Analyzer Toolbar Card (matching screenshot structure) -->
<section class="la-toolbar-card">
    <div class="la-toolbar-row">
        <?php if (!$isHrCalling): ?>
        <div class="la-pill-group" role="navigation" aria-label="Stage filters">
            <a href="<?= $e($stageFilterUrl('')) ?>" class="la-pill <?= $stageFilter === '' ? 'active' : '' ?>">
                All <span class="la-pill-cnt"><?= $isHrCalling ? $allAgentCallsCount : $totalLeads ?></span>
            </a>
            <?php foreach ($allowedStages as $st):
                $cnt = (int) ($stageCounts[$st] ?? 0);
                $dotCls = $stageDotClass($st);
                ?>
                <a href="<?= $e($stageFilterUrl($st)) ?>" class="la-pill <?= $stageFilter === $st ? 'active' : '' ?>">
                    <span class="dot <?= $dotCls ?>"></span>
                    <span><?= $e($st) ?></span>
                    <span class="la-pill-cnt"><?= $cnt ?></span>
                </a>
            <?php endforeach; ?>
            <a href="<?= $e($crmToggleUrl) ?>" class="la-pill <?= $crmOnly ? 'active' : '' ?>">
                <span class="dot pill-dot-info"></span>
                <span>From CRM</span>
                <span class="la-pill-cnt"><?= $crmLeadsCount ?></span>
            </a>
        </div>
        <?php endif; ?>

        <div class="la-toolbar-right">
            <?php if ($isHrCalling): ?>
                <span class="stage-pill pill-dot-info" title="Fixed HR Calling agent &amp; shared outbound number">
                    <i class="dot"></i>
                    <span>Agent: <strong><?= $e($boundAgentLabel) ?></strong><?= $effectiveDisplayPhone !== '' ? (' · ' . $e($effectiveDisplayPhone)) : '' ?></span>
                </span>
            <?php elseif ($canManageCampaigns): ?>
                <form method="POST" action="/department/bind-agent" class="inline-form" id="bindDeptAgentForm">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                    <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                    <select name="vozon_agent_id" id="deptConnectedAgentSelect" class="form-control la-agent-select" aria-label="Connected Vozon agent for <?= $e($deptName) ?>">
                        <option value="">Connect Vozon Agent...</option>
                        <?php foreach ($vozonAgents as $va):
                            $aid = (string) ($va['id'] ?? '');
                            $aname = (string) ($va['name'] ?? $aid);
                            $astatus = (string) ($va['status'] ?? '');
                            $aphone = trim((string) ($va['phone'] ?? ''));
                            $metaParts = array_filter([$astatus, $aphone !== '' ? $aphone : ($astatus !== '' && stripos($astatus, 'draft') === false ? 'No phone' : '')]);
                            ?>
                            <option value="<?= $e($aid) ?>" <?= $boundAgentId === $aid ? 'selected' : '' ?>>
                                <?= $e($aname . ($metaParts !== [] ? ' (' . implode(' · ', $metaParts) . ')' : '')) ?>
                            </option>
                        <?php endforeach; ?>
                        <?php if ($boundAgentId !== '' && !array_filter($vozonAgents, static fn (array $a): bool => (string) ($a['id'] ?? '') === $boundAgentId)): ?>
                            <option value="<?= $e($boundAgentId) ?>" selected><?= $e('Configured agent · ' . substr($boundAgentId, -6)) ?></option>
                        <?php endif; ?>
                    </select>
                </form>
            <?php endif; ?>
            <button type="button" class="btn btn-secondary btn-sm" data-open-dialog="deptCampaignDrawer">Campaigns (<?= count($campaigns ?? []) ?>)</button>
            <?php if ($canLaunch): ?>
                <button type="button" id="btnOpenCallBatch" class="btn la-btn-call" data-default-count="<?= $callableCount ?>" <?= ($isHrCalling && !$crmOnly) ? 'data-require-selection="1"' : '' ?>>
                    <span class="dot dot-warning"></span>
                    <?= $isHrCalling && !$crmOnly ? 'Call selected' : 'Call' ?> (<span id="callBatchCountBadge"><?= $callableCount ?></span>)
                </button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($isHrCalling): ?>
        <div class="la-pill-group" role="navigation" aria-label="Call date filters">
            <?php foreach (['' => 'All time', 'today' => 'Today ' . $todayLabel, 'yesterday' => 'Yesterday ' . $yesterdayLabel, '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $preset => $label): ?>
                <a href="<?= $e($dateFilterUrl($preset)) ?>" class="la-pill <?= $datePreset === $preset && ($preset !== '' || ($dateFrom === '' && $dateTo === '')) ? 'active' : '' ?>"><?= $e($label) ?><?php if (!$crmOnly && $preset === ''): ?> <span class="la-pill-cnt"><?= (int) ($hrAllTimeCandidateCount ?? $allTimeCallsCount) ?></span><?php elseif (!$crmOnly && $preset === 'today'): ?> <span class="la-pill-cnt"><?= (int) ($todayActivitySummary['total'] ?? ($stats['today_calls'] ?? 0)) ?></span><?php elseif (!$crmOnly && $preset === 'yesterday'): ?> <span class="la-pill-cnt"><?= (int) ($hrYesterdayCandidateCount ?? ($stats['yesterday_calls'] ?? 0)) ?></span><?php endif; ?></a>
            <?php endforeach; ?>
            <a href="<?= $e($crmOnly ? $allCallsBackUrl : $crmToggleUrl) ?>" class="la-pill <?= $crmOnly ? 'active' : '' ?>" title="<?= $crmOnly ? 'Click to return to All Calls' : 'View leads pushed from CRM' ?>">
                <span class="dot pill-dot-info"></span>
                <span>From CRM</span>
                <span class="la-pill-cnt"><?= $crmLeadsCount ?></span>
            </a>
        </div>
        <?php if ($crmOnly && !$isHrCalling): ?>
            <div class="la-pill-group" role="navigation" aria-label="CRM lead status filters">
                <a href="<?= $e($stageFilterUrl('')) ?>" class="la-pill <?= $stageFilter === '' ? 'active' : '' ?>">All <span class="la-pill-cnt"><?= (int) ($crmSummary['total'] ?? $totalMatching) ?></span></a>
                <a href="<?= $e($stageFilterUrl('Not Called')) ?>" class="la-pill <?= $stageFilter === 'Not Called' ? 'active' : '' ?>"><span class="dot pill-dot-muted"></span> Not Called <span class="la-pill-cnt"><?= (int) ($crmSummary['Not Called'] ?? 0) ?></span></a>
                <?php foreach (['Call Received', 'Not Received', 'Call Failed', 'Interview Interested', 'Not Interested', 'Wrong Number'] as $st): ?>
                    <a href="<?= $e($stageFilterUrl($st)) ?>" class="la-pill <?= $stageFilter === $st ? 'active' : '' ?>"><span class="dot <?= $stageDotClass($st) ?>"></span> <?= $e($st) ?> <span class="la-pill-cnt"><?= (int) ($crmSummary[$st] ?? 0) ?></span></a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    <?php endif; ?>

    <search>
        <form method="GET" action="/department" class="la-search-row">
            <input type="hidden" name="name" value="<?= $e($deptName) ?>">
            <input type="hidden" name="view" value="<?= $showRecentCalls ? 'calls' : 'contacts' ?>">
            <?php if ($datePreset !== '' && $dateFrom === '' && $dateTo === ''): ?>
                <input type="hidden" name="date_preset" value="<?= $e($datePreset) ?>">
            <?php endif; ?>
            <?php if ($stageFilter !== '' && !$isHrCalling): ?>
                <input type="hidden" name="stage" value="<?= $e($stageFilter) ?>">
            <?php endif; ?>
            <div class="la-search-input-wrap">
                <input id="deptSearchQ" name="q" type="search" value="<?= $e($search) ?>" class="form-control" placeholder="Search phone, name, city...">
            </div>
            <div class="la-date-pair">
                <input id="deptDateFrom" name="date_from" type="date" value="<?= $e($dateFrom) ?>" class="form-control" aria-label="From date">
                <span class="text-muted">to</span>
                <input id="deptDateTo" name="date_to" type="date" value="<?= $e($dateTo) ?>" class="form-control" aria-label="To date">
            </div>
            <?php if ($isHrCalling): ?>
                <?php
                $hrDropdownStages = [
                    'Pending Call' => 'Pending Call',
                    'Calling' => 'Calling (Live)',
                    'Answered' => 'Call Received (all answered)',
                    'Call Received' => 'Call Received (unclassified)',
                    'Not Received' => 'Not Received',
                    'Call Failed' => 'Call Failed',
                    'Not Received / Call Failed' => 'Not Received / Call Failed',
                    'Interview Interested' => 'Interview Interested',
                    'Not Interested' => 'Not Interested',
                    'Wrong Number' => 'Wrong Number',
                    'Not Called' => 'Not Called',
                    'Queued' => 'Queued',
                    'Dispatch Failed' => 'Dispatch Failed',
                ];
                if ($stageFilter !== '' && !isset($hrDropdownStages[$stageFilter])) {
                    $hrDropdownStages[$stageFilter] = $stageFilter;
                }
                ?>
                <select id="deptStageSel" name="stage" class="form-control" data-auto-submit="1" aria-label="Candidate status filter">
                    <option value="">All Statuses (<?= (int) ($filterCounts['total'] ?? 0) ?>)</option>
                    <?php foreach ($hrDropdownStages as $stageVal => $stageLabel): ?>
                        <option value="<?= $e($stageVal) ?>" <?= $stageFilter === $stageVal ? 'selected' : '' ?>><?= $e($stageLabel) ?> (<?= (int) ($filterCounts[$stageVal] ?? 0) ?>)</option>
                    <?php endforeach; ?>
                </select>
                <select name="date_mode" class="form-control" data-auto-submit="1" aria-label="Date filter type">
                    <option value="activity" <?= $dateMode === 'activity' ? 'selected' : '' ?>>Latest activity date</option>
                    <option value="call" <?= $dateMode === 'call' ? 'selected' : '' ?>>Any call date</option>
                </select>
            <?php else: ?>
                <select id="deptStageSel" name="stage" class="form-control" data-auto-submit="1" aria-label="Filter by status">
                    <option value="">All Statuses (<?= (int) ($filterCounts['total'] ?? 0) ?>)</option>
                    <?php foreach ($allowedStages as $stOpt): ?>
                        <option value="<?= $e($stOpt) ?>" <?= $stageFilter === $stOpt ? 'selected' : '' ?>><?= $e($stOpt) ?> (<?= (int) ($filterCounts[$stOpt] ?? 0) ?>)</option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select id="deptSourceSel" name="source" class="form-control" data-auto-submit="1" aria-label="Source Channel">
                <option value="">All Sources</option>
                <?php foreach ($sources as $src): ?>
                    <option value="<?= $e($src) ?>" <?= $sourceFilter === $src ? 'selected' : '' ?>><?= $e($src) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if ($isHrCalling): ?>
                <select name="origin" class="form-control" data-auto-submit="1" aria-label="Record origin">
                    <?php foreach (['' => 'All origins', 'crm' => 'CRM', 'api' => 'API', 'manual' => 'Manual', 'csv' => 'CSV', 'vozon' => 'Vozon'] as $originValue => $originLabel): ?>
                        <option value="<?= $e($originValue) ?>" <?= $originFilter === $originValue ? 'selected' : '' ?>><?= $e($originLabel) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select id="deptSortSel" name="sort" class="form-control" data-auto-submit="1" aria-label="Sort order">
                <option value="latest_call" <?= $sort === 'latest_call' ? 'selected' : '' ?>>Sort: Latest activity</option>
                <option value="id_desc" <?= $sort === 'id_desc' ? 'selected' : '' ?>>Sort: Newest lead</option>
                <option value="duration_desc" <?= $sort === 'duration_desc' ? 'selected' : '' ?>>Sort: Longest call</option>
                <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Sort: Name A–Z</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <a href="<?= $e($currentUrl . (str_contains($currentUrl, '?') ? '&' : '?') . 'export=csv') ?>" class="btn btn-secondary btn-sm" data-no-spa download>Export CSV</a>
            <?php if (!$isHrCalling): ?>
                <a href="<?= $e($calToggleUrl) ?>" class="btn btn-secondary btn-sm"><?= $showCalendar ? 'Hide Calendar' : 'Calendar' ?></a>
            <?php endif; ?>
            <?php if ($stageFilter !== '' || $sourceFilter !== '' || $agentFilter !== '' || $datePreset !== '' || $dateFrom !== '' || $dateTo !== '' || $search !== ''): ?>
                <a href="/department?name=<?= rawurlencode($deptName) ?>" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>
    </search>
</section>

<?php require __DIR__ . '/_campaign_banner.php'; ?>

<?php if ($boundAgentNoPhone): ?>
    <div class="hr-sync-warning" role="status">
        Connected Vozon agent <strong><?= $e($boundAgentLabel) ?></strong> has no Outbound/Both phone number linked in Vozon — outbound calls will fail until you link a number to <strong><?= $e($boundAgentLabel) ?></strong> in Vozon Dashboard → Phone Numbers<?= $phoneEnabledAgents !== [] ? (' (currently linked to: ' . $e(implode(', ', $phoneEnabledAgents)) . ')') : '' ?>.
    </div>
<?php endif; ?>
<?php if ($isHrCalling): ?>
    <?php require __DIR__ . '/_hr_activity_summary.php'; ?>
<?php else: ?>
<?php if ($isHrCalling && $crmOnly): ?>
    <div class="hr-scope-bar" role="status">
        <span><strong>From CRM · <?= $e($periodLabel) ?> (IST)</strong> · <?= (int) $totalMatching ?> matching <?= (int) $totalMatching === 1 ? 'lead' : 'leads' ?><?= $stageFilter !== '' ? (' · ' . $e($stageFilter)) : '' ?></span>
        <a href="<?= $e($allCallsBackUrl) ?>">← Back to All Calls</a>
    </div>
<?php elseif ($isHrCalling): ?>
    <div class="hr-scope-bar" role="status">
        <span><strong><?= $e($periodLabel) ?> (IST)</strong> · <?php if ($stageFilter !== ''): ?><?= (int) $totalCallsCount ?> matching <?= (int) $totalCallsCount === 1 ? 'call' : 'calls' ?> of <?= $allAgentCallsCount ?> · <?= $e($stageFilter) ?><?php else: ?><?= $allAgentCallsCount ?> <?= $allAgentCallsCount === 1 ? 'call' : 'calls' ?><?php endif; ?></span>
        <span>Latest saved call: <?= $e($lastCallLabel) ?> IST</span>
        <?php if (!empty($syncStatus['error'])): ?><span class="hr-sync-warning">Call sync unavailable; counts show saved records.</span><?php endif; ?>
        <?php if ($vozonKeyRejected ?? false): ?><span class="hr-sync-warning">Vozon API key rejected (401); new calls cannot sync.</span><?php endif; ?>
    </div>
<?php endif; ?>

<!-- Call outcome KPI strip -->
<?php if ($isHrCalling && $crmOnly): ?>
<div class="la-kpi-strip hr-calling-kpis hr-compact-kpis">
    <a class="la-kpi kpi-top-blue <?= $stageFilter === '' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> TOTAL CRM LEADS</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['total'] ?? $totalMatching) ?></div>
        <div class="la-kpi-meta">From CRM in view</div>
    </a>
    <a class="la-kpi kpi-top-amber <?= $stageFilter === 'Not Called' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Not Called')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-warning"></span> NOT CALLED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Not Called'] ?? 0) ?></div>
        <div class="la-kpi-meta">0 calls yet · ready to dial</div>
    </a>
    <a class="la-kpi kpi-top-blue <?= $stageFilter === 'Call Received' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Call Received')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> CALL RECEIVED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Call Received'] ?? 0) ?></div>
        <div class="la-kpi-meta">Completed calls</div>
    </a>
    <a class="la-kpi kpi-top-cyan <?= $stageFilter === 'Not Received' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Not Received')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-info"></span> NOT RECEIVED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Not Received'] ?? 0) ?></div>
        <div class="la-kpi-meta">No answer</div>
    </a>
    <a class="la-kpi kpi-top-rose <?= $stageFilter === 'Call Failed' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Call Failed')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-danger"></span> CALL FAILED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Call Failed'] ?? 0) ?></div>
        <div class="la-kpi-meta">Failed calls</div>
    </a>
    <a class="la-kpi kpi-top-emerald <?= $stageFilter === 'Interview Interested' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Interview Interested')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-success"></span> INTERVIEW INTERESTED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Interview Interested'] ?? 0) ?></div>
        <div class="la-kpi-meta">Interested candidates</div>
    </a>
    <a class="la-kpi kpi-top-amber <?= $stageFilter === 'Not Interested' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Not Interested')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-warning"></span> NOT INTERESTED</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Not Interested'] ?? 0) ?></div>
        <div class="la-kpi-meta">Not interested</div>
    </a>
    <a class="la-kpi kpi-top-rose <?= $stageFilter === 'Wrong Number' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Wrong Number')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-danger"></span> WRONG NUMBER</div>
        <div class="la-kpi-val"><?= (int) ($crmSummary['Wrong Number'] ?? 0) ?></div>
        <div class="la-kpi-meta">Invalid numbers</div>
    </a>
</div>
<?php elseif ($isHrCalling):
    $boardScope = $hrCallingBoard['scope'] ?? [];
    $boardToday = $hrCallingBoard['today'] ?? [];
    $boardLeads = $hrCallingBoard['leads'] ?? [];
    $boardInterviews = $hrCallingBoard['interviews'] ?? [];
    $hasDateScope = $datePreset !== '' || $dateFrom !== '' || $dateTo !== '';
    $periodCalls = (int) ($boardScope['total'] ?? 0);
    $periodAnswered = (int) ($boardScope['Call Received'] ?? 0);
    $periodNotReceived = (int) ($boardScope['Not Received'] ?? 0);
    $todayNotReceived = (int) ($boardToday['Not Received'] ?? 0);
    $boardPeriodLabel = $hasDateScope ? $periodLabel : 'Today';
    $todayNotReceivedParams = array_merge($currentParams, ['name' => $deptName, 'date_preset' => 'today', 'stage' => 'Not Received']);
    unset($todayNotReceivedParams['date_from'], $todayNotReceivedParams['date_to'], $todayNotReceivedParams['call_page']);
    $todayNotReceivedUrl = '/department?' . http_build_query($todayNotReceivedParams);
    $followupParams = array_filter(['name' => 'HR Interview', 'stage' => 'Pending Scheduling', 'source' => $sourceFilter, 'q' => $search], static fn (string $v): bool => $v !== '');
    $boardMetrics = [
        ['Total HR Data', $hasDateScope || $stageFilter !== '' ? (int) ($hrCallingBoard['leads_in_calls'] ?? 0) : (int) ($boardLeads['total_data'] ?? 0), $hasDateScope || $stageFilter !== '' ? 'Unique contacts in selected calls' : 'Live HR leads · ' . (int) ($boardLeads['today_data'] ?? 0) . ' newly added today', 'blue', $stageFilterUrl(''), false],
        [$hasDateScope ? 'Total Calls in View' : 'Today Total Call', $hasDateScope ? $periodCalls : (int) ($boardToday['total'] ?? 0), $hasDateScope ? $boardPeriodLabel . ' · saved attempts' : 'Calls started today · IST', 'green', $hasDateScope ? $stageFilterUrl('') : $dateFilterUrl('today'), false],
        ['Call Received', ['left_label' => 'Calls made', 'left' => $periodCalls, 'right_label' => 'Picked up', 'right' => $periodAnswered], $periodLabel . ' · saved call attempts', 'cyan', $stageFilterUrl('Call Received'), $stageFilter === 'Call Received'],
        [$hasDateScope ? 'Calls Not Received in View' : 'Today Call Not Received', ['left_label' => 'Calls', 'left' => $hasDateScope ? $periodCalls : (int) ($boardToday['total'] ?? 0), 'right_label' => 'Not picked up', 'right' => $hasDateScope ? $periodNotReceived : $todayNotReceived], $boardPeriodLabel . ' · calls not answered', 'yellow', $hasDateScope ? $stageFilterUrl('Not Received') : $todayNotReceivedUrl, $stageFilter === 'Not Received'],
        ['Interview Interested', (int) ($boardScope['Interview Interested'] ?? 0), (int) ($boardScope['interested_people'] ?? 0) . ' unique candidates · ' . (int) ($boardInterviews['upcoming_interested'] ?? 0) . ' upcoming interviews dated', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
        ['Not Interested Call', (int) ($boardScope['Not Interested'] ?? 0), $periodLabel . ' · saved not interested outcomes', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
        ['Wrong Number', (int) ($boardScope['Wrong Number'] ?? 0), $periodLabel . ' · saved wrong number outcomes', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
        ['Old Data Followup', (int) ($boardInterviews['old_interested_followup'] ?? 0), 'Older interested candidates in selected calls', 'magenta', '/department?' . http_build_query($followupParams), false],
    ];
    ?>
<section class="hr-report-grid" aria-label="HR Calling report">
    <?php foreach ($boardMetrics as [$label, $value, $description, $color, $href, $isActive]): ?>
        <a class="hr-report-metric <?= $isActive ? 'kpi-active' : '' ?>" href="<?= $e($href) ?>">
            <div class="hr-report-label hr-report-<?= $color ?>"><?= $e($label) ?></div>
            <?php if (is_array($value)): ?>
                <div class="hr-report-split">
                    <div><span><?= $e($value['left_label']) ?></span><strong><?= $value['left'] ?></strong></div>
                    <span class="hr-report-slash" aria-hidden="true">/</span>
                    <div><span><?= $e($value['right_label']) ?></span><strong><?= $value['right'] ?></strong></div>
                </div>
            <?php else: ?>
                <div class="hr-report-value"><?= $e((string) $value) ?></div>
            <?php endif; ?>
            <div class="hr-report-note"><?= $e($description) ?></div>
        </a>
    <?php endforeach; ?>
</section>
<div class="la-kpi-strip hr-calling-kpis hr-compact-kpis">
    <a class="la-kpi kpi-top-blue <?= $stageFilter === '' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> <?= $hasDateScope ? 'CALLS IN VIEW' : 'TOTAL CALLS' ?></div>
        <div class="la-kpi-val"><?= $allAgentCallsCount ?></div>
        <div class="la-kpi-meta">All time: <?= $allTimeCallsCount ?></div>
    </a>
    <a class="la-kpi kpi-top-amber <?= $stageFilter === 'Pending Call' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Pending Call')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-warning"></span> PENDING CALL</div>
        <div class="la-kpi-val"><?= (int) ($stats['pending'] ?? 0) ?></div>
        <div class="la-kpi-meta">Awaiting call result</div>
    </a>
    <a class="la-kpi kpi-top-blue <?= $stageFilter === 'Call Received' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Call Received')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> CALL RECEIVED</div>
        <div class="la-kpi-val"><?= (int) ($stats['received'] ?? 0) ?></div>
        <div class="la-kpi-meta">Completed call attempts</div>
    </a>
    <a class="la-kpi kpi-top-cyan <?= $stageFilter === 'Not Received' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Not Received')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-info"></span> NOT RECEIVED</div>
        <div class="la-kpi-val"><?= (int) ($stats['not_received'] ?? 0) ?></div>
        <div class="la-kpi-meta">No answer or saved outcome</div>
    </a>
    <a class="la-kpi kpi-top-rose <?= $stageFilter === 'Call Failed' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Call Failed')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-danger"></span> CALL FAILED</div>
        <div class="la-kpi-val"><?= (int) ($stats['failed'] ?? 0) ?></div>
        <div class="la-kpi-meta">Failed call attempts</div>
    </a>
    <a class="la-kpi kpi-top-emerald <?= $stageFilter === 'Interview Interested' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Interview Interested')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-success"></span> INTERVIEW INTERESTED</div>
        <div class="la-kpi-val"><?= (int) ($stats['interested'] ?? 0) ?></div>
        <div class="la-kpi-meta">Saved call outcome</div>
    </a>
    <a class="la-kpi kpi-top-amber <?= $stageFilter === 'Not Interested' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Not Interested')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-warning"></span> NOT INTERESTED</div>
        <div class="la-kpi-val"><?= (int) ($stats['not_interested'] ?? 0) ?></div>
        <div class="la-kpi-meta">Recorded call outcome</div>
    </a>
    <a class="la-kpi kpi-top-rose <?= $stageFilter === 'Wrong Number' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Wrong Number')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-danger"></span> WRONG NUMBER</div>
        <div class="la-kpi-val"><?= (int) ($stats['wrong_number'] ?? 0) ?></div>
        <div class="la-kpi-meta">Recorded call outcome</div>
    </a>
</div>
<?php else: ?>
<div class="la-kpi-strip">
    <a class="la-kpi kpi-top-blue <?= $stageFilter === '' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> TOTAL RECORDS</div>
        <div class="la-kpi-val"><?= (int) ($filterCounts['total'] ?? 0) ?></div>
        <div class="la-kpi-meta">Accounts records in selected filters</div>
    </a>
    <a class="la-kpi kpi-top-cyan" href="/calls?department=<?= rawurlencode($deptName) ?>&amp;direction=outbound&amp;start_date=<?= rawurlencode(Clock::istTodayDate()) ?>&amp;end_date=<?= rawurlencode(Clock::istTodayDate()) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-info"></span> CALLS TODAY</div>
        <div class="la-kpi-val"><?= (int) ($stats['today_calls'] ?? 0) ?></div>
        <div class="la-kpi-meta">Yesterday: <?= (int) ($stats['yesterday_calls'] ?? 0) ?></div>
    </a>
    <a class="la-kpi kpi-top-amber <?= $stageFilter === 'Payment Pending' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Payment Pending')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-warning"></span> PAYMENT PENDING</div>
        <div class="la-kpi-val"><?= (int) ($filterCounts['Payment Pending'] ?? 0) ?></div>
        <div class="la-kpi-meta">Awaiting payment</div>
    </a>
    <a class="la-kpi kpi-top-blue <?= $stageFilter === 'Payment Received' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Payment Received')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-primary"></span> PAYMENT RECEIVED</div>
        <div class="la-kpi-val"><?= (int) ($filterCounts['Payment Received'] ?? 0) ?></div>
        <div class="la-kpi-meta">Payments received</div>
    </a>
    <a class="la-kpi kpi-top-rose <?= $stageFilter === 'Payment Failed' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Payment Failed')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-danger"></span> PAYMENT FAILED</div>
        <div class="la-kpi-val"><?= (int) ($filterCounts['Payment Failed'] ?? 0) ?></div>
        <div class="la-kpi-meta">Failed payments</div>
    </a>
    <a class="la-kpi kpi-top-emerald <?= $stageFilter === 'Reconciled' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('Reconciled')) ?>">
        <div class="la-kpi-lbl"><span class="dot dot-success"></span> RECONCILED</div>
        <div class="la-kpi-val"><?= (int) ($filterCounts['Reconciled'] ?? 0) ?></div>
        <div class="la-kpi-meta">Reconciled payments</div>
    </a>
</div>
<?php endif; ?>

<?php endif; ?>

<?php if (!$isHrCalling && $showCalendar):
    $calBaseParams = $currentParams;
    $calDateParam = 'date_from';
    $selectedDate = $dateFrom;
    $calTitle = $deptName . ' Activity Calendar';
    require __DIR__ . '/_calendar.php';
endif; ?>

<!-- Analyzed Leads & All Calls Table (Single Page) -->
<section
    class="software-card flush"
    data-live-sync-section
    data-live-calls-root="1"
    data-version="<?= $e((string) ($liveSig['version'] ?? '')) ?>"
    data-dept="<?= $e($deptName) ?>"
    data-agent-id="<?= $e($agentFilter) ?>"
    data-sync-due="<?= !empty($syncStatus['due']) ? '1' : '0' ?>"
    data-can-sync="<?= $canCall ? '1' : '0' ?>"
    data-auto-refresh="<?= $isHrCalling ? '0' : '1' ?>"
>
    <div class="pagination">
        <div class="inline-form">
            <?php if ($isHrCalling): ?>
                <strong>HR Calling · Candidate activity</strong>
                <label class="inline-form text-muted"><input type="checkbox" id="selectVisibleContacts" aria-label="Select visible candidates"> Select all callable</label>
                <span class="text-muted"><?= (int) $totalMatching ?> candidate(s)</span>
            <?php else: ?>
                <a href="<?= $e($recentUrl) ?>" class="btn btn-sm <?= $showRecentCalls ? 'btn-primary' : 'btn-secondary' ?>">All Calls (<?= (int) ($totalCallsCount ?? count($recentCalls)) ?>)</a>
                <a href="<?= $e($contactsUrl) ?>" class="btn btn-sm <?= !$showRecentCalls ? 'btn-primary' : 'btn-secondary' ?>">Contacts (<?= (int) $totalMatching ?>)</a>
            <?php endif; ?>
        </div>
        <span class="text-muted"><span id="liveSyncStatusBadge"><?= (int) ($liveSig['active_calls'] ?? 0) > 0 ? ('Live · ' . (int) $liveSig['active_calls'] . ' active call(s)') : (!empty($syncStatus['success']) ? 'Live Vozon sync active' : 'Syncing latest Vozon calls...') ?></span><?php if ($isHrCalling): ?> <button type="button" id="refreshHrActivity" class="btn btn-secondary btn-sm hidden">Refresh data</button><?php endif; ?></span>
    </div>

    <?php if ($isHrCalling): ?>
        <?php require __DIR__ . '/_crm_leads_inline.php'; ?>
    <?php elseif ($showRecentCalls): ?>
        <?php require __DIR__ . '/_recent_inline.php'; ?>
    <?php elseif ($crmOnly): ?>
        <?php require __DIR__ . '/_crm_leads_inline.php'; ?>
    <?php else: ?>
    <div tabindex="0" role="region" aria-labelledby="deptContactsCaption" class="table-wrapper responsive-stack">
        <table class="la-table">
            <caption id="deptContactsCaption" class="visually-hidden"><?= $e($deptName) ?> leads table</caption>
            <thead>
                <tr>
                    <th><input type="checkbox" id="selectVisibleContacts" aria-label="Select all visible contacts"></th>
                    <th>Lead / Phone</th>
                    <th>Stage &amp; Outcome</th>
                    <th>Duration</th>
                    <th><?= $isHrCalling ? 'Notes &amp; Audio' : 'Summary &amp; Audio' ?></th>
                    <?php if ($isHrCalling): ?>
                        <th>HR Interview</th>
                    <?php endif; ?>
                    <th>Last Activity (IST)</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($leads === []): ?>
                    <tr><td colspan="<?= $isHrCalling ? 8 : 7 ?>">No leads match this filter in <?= $e($deptName) ?>.</td></tr>
                <?php else: ?>
                    <?php foreach ($leads as $lead):
                        $lid = (int) $lead['id'];
                        $st = (string) $lead['call_status'];
                        $dotCls = $stageDotClass($st);
                        $durSec = (int) ($lead['call_duration'] ?? 0);
                        $durPct = min(100, (int) round(($durSec / 180) * 100));
                        $durDash = number_format(($durPct / 100) * 69.1, 1, '.', '') . ' 69.1';
                        $waDigits = PhoneNormalizer::whatsappDigits((string) $lead['phone_e164']);
                        $effectiveTranscript = trim((string) ($lead['transcript'] ?: ($lead['call_transcription'] ?? '')));
                        $transcriptTurns = CallClassifier::parseTurnsFromRaw($effectiveTranscript);
                        $hasRecording = !empty($lead['call_id']) && (!empty($lead['call_recording_url']) || !empty($lead['recording_url']));
                        $historyItems = [];
                        $leadCalls = $callHistory[$lid] ?? [];
                        foreach (array_slice($leadCalls, 0, 15) as $historyCall) {
                            $historyAnalysis = json_decode((string) ($historyCall['analysis_json'] ?? ''), true);
                            $historyAnalysis = is_array($historyAnalysis) ? $historyAnalysis : [];
                            $historyTranscript = trim((string) ($historyCall['transcription'] ?? ''));
                            $historyStructured = $historyAnalysis['structuredOutput'] ?? [];
                            $historyStructured = is_array($historyStructured) ? $historyStructured : [];
                            $historySummary = trim((string) ($historyStructured['summary'] ?? $historyStructured['call_summary'] ?? $historyAnalysis['summary'] ?? ''));
                            if ($historySummary === '' && (string) ($lead['vozon_call_id'] ?? '') === (string) $historyCall['provider_call_id']) {
                                $historySummary = trim((string) ($lead['interest_summary'] ?: $lead['ai_notes']));
                            }
                            if ($historySummary === '') {
                                $historySummary = 'Call status: ' . (string) $historyCall['status'];
                            }
                            $historyItems[] = [
                                'call_id' => (int) $historyCall['id'],
                                'call_status' => (string) $historyCall['status'],
                                'call_duration' => (int) ($historyCall['duration_sec'] ?? 0),
                                'call_started' => Clock::formatUtcToIst((string) $historyCall['started_at'], 'M d, g:i A'),
                                'agent_name' => (string) ($historyCall['agent_name'] ?? ''),
                                'interest_summary' => $historySummary,
                                'transcript' => $historyTranscript,
                                'transcript_turns' => CallClassifier::parseTurnsFromRaw($historyTranscript),
                                'has_recording' => !empty($historyCall['recording_url']),
                            ];
                        }
                        $primaryCall = $historyItems[0] ?? null;
                        $leadPayload = Sanitizer::jsonForScript([
                            'id' => $lid,
                            'name' => $lead['name'],
                            'phone_e164' => $lead['phone_e164'],
                            'city' => $lead['city'],
                            'source' => $lead['source'],
                            'interest_summary' => $primaryCall['interest_summary'] ?? $lead['interest_summary'],
                            'ai_notes' => $lead['ai_notes'],
                            'transcript' => $primaryCall['transcript'] ?? $effectiveTranscript,
                            'transcript_turns' => $primaryCall['transcript_turns'] ?? $transcriptTurns,
                            'has_recording' => $primaryCall ? $primaryCall['has_recording'] : $hasRecording,
                            'call_id' => $primaryCall ? $primaryCall['call_id'] : ($lead['call_id'] ? (int) $lead['call_id'] : null),
                            'call_status' => $primaryCall['call_status'] ?? $st,
                            'call_duration' => $primaryCall['call_duration'] ?? $durSec,
                            'call_started' => $primaryCall['call_started'] ?? Clock::formatUtcToIst((string) (!empty($lead['latest_call_at']) ? $lead['latest_call_at'] : $lead['created_at']), 'M d, g:i A'),
                            'agent_name' => $primaryCall['agent_name'] ?? '',
                            'call_history' => $historyItems,
                        ]);
                        $linkedIv = $interviewMap[$lid] ?? null;
                        $activityTs = (string) (!empty($lead['latest_call_at']) ? $lead['latest_call_at'] : $lead['created_at']);
                        ?>
                        <tr>
                            <td data-label="Select">
                                <input
                                    type="checkbox"
                                    class="contact-select-check"
                                    value="<?= $lid ?>"
                                    data-phone="<?= $e((string) $lead['phone_e164']) ?>"
                                    data-name="<?= $e((string) $lead['name']) ?>"
                                    data-dnc="<?= (int) $lead['do_not_call'] === 1 ? '1' : '0' ?>"
                                    aria-label="Select <?= $e((string) $lead['name']) ?>"
                                >
                            </td>
                            <td data-label="Lead / Phone">
                                <?php
                                $leadPhoneKey = CallRepository::phoneLookupKey((string) $lead['phone_e164']);
                                $leadPhoneCalls = $leadPhoneKey !== '' ? (int) ($phoneCallCounts[$leadPhoneKey] ?? count($leadCalls)) : count($leadCalls);
                                ?>
                                <div class="phone-line-with-count">
                                    <strong class="mono"><?= $e((string) $lead['phone_e164']) ?></strong>
                                    <span class="badge <?= $leadPhoneCalls > 0 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $leadPhoneCalls ?> <?= $leadPhoneCalls === 1 ? 'call' : 'calls' ?></span>
                                </div>
                                <?php
                                $isFromCrm = !empty($lead['api_key_id']) || !empty($lead['external_id']);
                                $displayStageLabel = ($leadPhoneCalls === 0 && $st === 'Pending Call') ? 'Not Called' : $st;
                                ?>
                                <div class="text-muted">
                                    <?= $e((string) $lead['name']) ?>
                                    <?= !empty($lead['city']) ? ' · ' . $e((string) $lead['city']) : '' ?>
                                    · <span class="badge badge-info"><?= $e((string) $lead['source']) ?></span>
                                    <?php if ($isFromCrm): ?>
                                        <span class="badge badge-success">From CRM</span>
                                    <?php endif; ?>
                                </div>
                                <?php if ((int) $lead['do_not_call'] === 1): ?>
                                    <span class="badge badge-danger">Do Not Call</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Stage">
                                <div class="mb-12">
                                    <span class="stage-pill <?= $displayStageLabel === 'Not Called' ? 'pill-dot-muted' : $dotCls ?>"><i class="dot"></i> <?= $e($displayStageLabel) ?></span>
                                </div>
                                <?php if ($canEdit && (string) ($lead['department_name'] ?? $deptName) === $deptName): ?>
                                    <form method="POST" action="/department/stage" class="inline-form" data-save-on-change>
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                        <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                        <select name="department_stage" class="form-control la-stage-select" data-save-control aria-label="Stage for <?= $e((string) $lead['name']) ?>">
                                            <?php foreach ($allowedStages as $stageOpt): ?>
                                                <option value="<?= $e($stageOpt) ?>" <?= $lead['department_stage'] === $stageOpt ? 'selected' : '' ?>><?= $e($stageOpt) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-primary btn-sm" data-save-button hidden>Save status</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                            <td data-label="Duration">
                                <div class="la-ring-wrap">
                                    <svg viewBox="0 0 28 28" class="la-ring-svg" aria-hidden="true">
                                        <circle cx="14" cy="14" r="11" class="la-ring-track" />
                                        <circle cx="14" cy="14" r="11" class="la-ring-val" stroke-dasharray="<?= $durDash ?>" />
                                    </svg>
                                    <span class="mono"><strong><?= $durSec ?>s</strong></span>
                                </div>
                            </td>
                            <td data-label="Notes &amp; Audio">
                                <?php
                                $noteText = trim((string) ($lead['ai_notes'] ?? ''));
                                $summaryText = trim((string) ($lead['interest_summary'] ?? ''));
                                $displayNote = $summaryText !== '' ? $summaryText : ($noteText !== '' ? $noteText : 'Pending call');
                                ?>
                                <div class="la-summary-clamp"><?= $e($displayNote) ?></div>
                                <?php if ($noteText !== '' && $summaryText !== '' && $noteText !== $summaryText): ?>
                                    <div class="text-muted la-summary-clamp mt-4"><?= $e($noteText) ?></div>
                                <?php endif; ?>
                                <?php if ($leadCalls !== [] || $transcriptTurns !== [] || $hasRecording): ?>
                                    <button type="button" class="btn btn-secondary btn-sm mt-12" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">
                                        <?php if ($leadCalls !== []): ?>
                                            Call history (<?= count($leadCalls) ?>)
                                        <?php elseif ($hasRecording): ?>
                                            ▶ Audio &amp; Transcript
                                        <?php else: ?>
                                            Transcript
                                        <?php endif; ?>
                                    </button>
                                <?php endif; ?>
                            </td>
                            <?php if ($isHrCalling): ?>
                                <td data-label="HR Interview">
                                    <?php if ($linkedIv !== null): ?>
                                        <a href="/department?name=HR+Interview&amp;stage=<?= rawurlencode((string) $linkedIv['stage']) ?>" class="stage-pill pill-dot-success">
                                            <i class="dot"></i> <?= $e((string) $linkedIv['stage']) ?>
                                        </a>
                                    <?php elseif ($canEdit): ?>
                                        <form method="POST" action="/department/send-to-interview" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                            <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm">Send →</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">—</span>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td data-label="Activity" class="text-muted"><?= $e(Clock::formatUtcToIst($activityTs, 'M d, g:i A')) ?></td>
                            <td data-label="Actions">
                                <div class="la-actions-cell">
                                    <?php if ($canCall && (int) $lead['do_not_call'] === 0): ?>
                                        <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="<?= $e($deptName) ?>" data-lead-name="<?= $e((string) $lead['name']) ?>" data-lead-phone="<?= $e((string) $lead['phone_e164']) ?>" title="Dial single AI call">Dial</button>
                                    <?php endif; ?>
                                    <?php if ($waDigits !== ''): ?>
                                        <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm" title="Open WhatsApp">WA</a>
                                    <?php endif; ?>
                                    <?php if ($canEdit): ?>
                                        <form method="POST" action="/contacts/dnc" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                            <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                            <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm"><?= (int) $lead['do_not_call'] === 1 ? 'Allow' : 'DNC' ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="POST" action="/contacts/delete" class="inline-form" data-confirm="Archive contact #<?= $lid ?>?">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                            <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                            <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Del</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/_campaign_drawer.php'; ?>

<!-- Call Selected / Filtered Batch Dialog -->
<dialog id="deptCallBatchDialog" class="app-dialog" closedby="any" aria-labelledby="deptCallBatchTitle">
    <div class="dialog-header">
        <div>
            <h1 id="deptCallBatchTitle" class="dialog-title">Start Bulk AI Calling</h1>
            <div class="text-muted"><?= $e($deptName) ?> · Window <?= $e(Clock::formatHm12h((string) $dept['calling_start'])) ?>–<?= $e(Clock::formatHm12h((string) $dept['calling_end'])) ?> IST</div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/department/call-batch" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="selected_ids" id="callBatchSelectedIds" value="[]">
        <input type="hidden" name="filter_stage" value="<?= $e($stageFilter) ?>">
        <input type="hidden" name="filter_crm" value="<?= $crmOnly ? '1' : '' ?>">
        <input type="hidden" name="filter_source" value="<?= $e($sourceFilter) ?>">
        <input type="hidden" name="filter_date_preset" value="<?= $e($datePreset) ?>">
        <input type="hidden" name="filter_q" value="<?= $e($search) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="software-card">
                <strong id="callBatchSummary"><?= $isHrCalling ? 'Select call cards to dial' : 'All ' . $callableCount . ' filtered contact(s) auto-selected' ?></strong>
                <div id="callBatchNumbersPreview" class="text-muted mono mt-12"></div>
            </div>
            <div class="field">
                <label for="cbName">Batch / Campaign Name *</label>
                <input id="cbName" name="campaign_name" type="text" class="form-control" required maxlength="150" value="<?= $e($defaultCampName) ?>">
            </div>
            <div class="field">
                <label for="cbAgentSelect">Vozon AI Voice Agent *</label>
                <?php if ($isHrCalling): ?>
                    <input type="hidden" name="launch_agent_id" value="<?= $e($boundAgentId) ?>">
                    <div class="form-control" aria-label="Fixed Vozon agent"><?= $e($boundAgentLabel . ($effectiveDisplayPhone !== '' ? ' · ' . $effectiveDisplayPhone : '')) ?></div>
                    <span class="text-muted">Fixed agent &amp; shared outbound number for HR Calling.</span>
                <?php else: ?>
                    <select id="cbAgentSelect" name="launch_agent_id" class="form-control department-agent-select" data-selected="<?= $e($boundAgentId) ?>">
                        <option value="<?= $e($boundAgentId) ?>">Loading Vozon agents...</option>
                    </select>
                    <span class="text-muted">Only Live Vozon agents can place calls.</span>
                <?php endif; ?>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="cbConcurrency">Concurrency (parallel calls)</label>
                    <input id="cbConcurrency" name="concurrency" type="number" min="1" max="10" value="3" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbDailyLimit">Daily Call Limit</label>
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
            <label class="inline-form">
                <input type="checkbox" name="detect_voicemail" value="1">
                <span>Enable voicemail detection</span>
            </label>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Launch &amp; Call Now</button>
        </div>
    </form>
</dialog>

<!-- Integrated CSV Bulk Import & Auto-Call Dialog -->
<dialog id="deptCsvImportDialog" class="app-dialog" closedby="any" aria-labelledby="deptCsvTitle">
    <div class="dialog-header">
        <div>
            <h1 id="deptCsvTitle" class="dialog-title">CSV Bulk Import → <?= $e($deptName) ?></h1>
            <div class="text-muted">Required columns: Name, Phone. Optional: Email, City, Source.</div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/department/csv-import" enctype="multipart/form-data" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <div class="dialog-body">
            <div class="field">
                <label for="deptCsvFile">Choose CSV / TXT File *</label>
                <input id="deptCsvFile" name="csv_file" type="file" accept=".csv,.txt" class="form-control" required>
            </div>
            <div class="field">
                <label for="deptCsvSource">Default Source Channel</label>
                <select id="deptCsvSource" name="default_source" class="form-control">
                    <?php foreach ($sources as $src): ?>
                        <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <label class="inline-form mb-12">
                <input type="checkbox" name="start_calling" value="1">
                <span><strong>Start calling after import (optional)</strong></span>
            </label>
            <div class="field">
                <label for="csvAgentSelect">Vozon AI Agent</label>
                <?php if ($isHrCalling): ?>
                    <input type="hidden" name="launch_agent_id" value="<?= $e($boundAgentId) ?>">
                    <div class="form-control" aria-label="Fixed Vozon agent"><?= $e($boundAgentLabel . ($effectiveDisplayPhone !== '' ? ' · ' . $effectiveDisplayPhone : '')) ?></div>
                <?php else: ?>
                    <select id="csvAgentSelect" name="launch_agent_id" class="form-control department-agent-select" data-selected="<?= $e($boundAgentId) ?>">
                        <option value="<?= $e($boundAgentId) ?>">Default Department Agent</option>
                    </select>
                <?php endif; ?>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="csvConcurrency">Concurrency</label>
                    <input id="csvConcurrency" name="concurrency" type="number" min="1" max="10" value="3" class="form-control">
                </div>
                <div class="field">
                    <label for="csvRetries">Retry Attempts</label>
                    <input id="csvRetries" name="retry_attempts" type="number" min="0" max="5" value="1" class="form-control">
                </div>
            </div>
            <div class="field">
                <label for="csvRetryDelay">Retry After (Hours)</label>
                <input id="csvRetryDelay" name="retry_delay_hours" type="number" min="1" max="168" value="24" class="form-control">
            </div>
        </div>
        <div class="dialog-footer">
            <a href="/upload?download_template=1" class="btn btn-secondary">Download CSV Template</a>
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Import Contacts</button>
        </div>
    </form>
</dialog>

<!-- Quick Add Lead Dialog (scoped to this department) -->
<dialog id="deptAddLeadDialog" class="app-dialog" closedby="any" aria-labelledby="deptAddLeadTitle">
    <div class="dialog-header">
        <h1 id="deptAddLeadTitle" class="dialog-title">Add Lead to <?= $e($deptName) ?></h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/contacts/add" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="field">
                <label for="deptAddSource">Source Channel *</label>
                <select id="deptAddSource" name="source" class="form-control" required>
                    <?php foreach ($sources as $src): ?>
                        <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="deptAddName">Full Name *</label>
                <input id="deptAddName" name="name" type="text" class="form-control" required maxlength="120">
            </div>
            <div class="field">
                <label for="deptAddPhone">Phone Number *</label>
                <input id="deptAddPhone" name="phone" type="tel" class="form-control" required placeholder="+91 9820012345">
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="deptAddCity">City</label>
                    <input id="deptAddCity" name="city" type="text" class="form-control" maxlength="80">
                </div>
                <div class="field">
                    <label for="deptAddEmail">Email</label>
                    <input id="deptAddEmail" name="email" type="email" class="form-control" maxlength="150">
                </div>
            </div>
            <label class="inline-form">
                <input type="checkbox" name="auto_call" value="1" checked>
                <span>Queue automatic AI call</span>
            </label>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Lead</button>
        </div>
    </form>
</dialog>

<?php require __DIR__ . '/_prompt_modal.php'; ?>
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
