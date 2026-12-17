<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\VozonAgentStatus;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$deptName = (string) $dept['name'];
$deptId = (int) $dept['id'];
$isSales = strcasecmp($deptName, 'Sales') === 0;
$isParcel = strcasecmp($deptName, 'Parcel') === 0;

$canManageCampaigns = RbacPolicy::can($user, 'campaigns.manage');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');
$canEditLeads = RbacPolicy::can($user, 'leads.edit');
$canDelete = RbacPolicy::can($user, 'leads.delete');

$subType = (string) ($subType ?? '');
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
$hasOutboundPhone = $effectiveDisplayPhone !== '';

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
$todayNotReceived = (int) ($board['today_not_received'] ?? 0);
$notInterested = (int) ($board['not_interested'] ?? 0);
$orderDone = (int) ($board['order_done'] ?? 0);
$wrongNumber = (int) ($board['wrong_number'] ?? 0);
$oldPending = (int) ($board['old_pending'] ?? 0);
$nextDayFollowup = (int) ($board['next_day_followup'] ?? 0);
$orderCancelled = (int) ($board['order_cancelled'] ?? 0);
$otherProblem = (int) ($board['other_problem'] ?? 0);
$allDone = (int) ($board['all_done'] ?? 0);
$delivered = (int) ($board['delivered'] ?? 0);

if ($isSales && $subType === 'Failed Payment') {
    $cards = [
        ['TOTAL DATA', $totalData, 'Failed Payment leads', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['TODAY CALL NOT RECEIVED', $todayNotReceived, 'Today · not answered', 'yellow', $buildUrl(['stage' => 'Today Not Received']), $stageFilter === 'Today Not Received'],
        ['NOT INTERESTED', $notInterested, 'Saved not interested', 'amber', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['ORDER DONE', $orderDone, 'Confirmed / paid orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['FINAL CUSTOMER ORDER NEXT DAY', $nextDayFollowup, 'Next-day order followup', 'green', $buildUrl(['stage' => 'Final Customer Next Day']), $stageFilter === 'Final Customer Next Day'],
        ['OLD PENDING DATA', $oldPending, 'Earlier pending leads', 'yellow', $buildUrl(['stage' => 'Old Pending Followup']), $stageFilter === 'Old Pending Followup'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-7';
} elseif ($isSales) {
    $cards = [
        ['TOTAL DATA', $totalData, ($subType !== '' ? $subType : 'Sales & Failed Payment') . ' leads', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['TODAY CALL NOT RECEIVED', $todayNotReceived, 'Today · not answered', 'yellow', $buildUrl(['stage' => 'Today Not Received']), $stageFilter === 'Today Not Received'],
        ['NOT INTERESTED', $notInterested, 'Saved not interested', 'amber', $buildUrl(['stage' => 'Not Interested']), $stageFilter === 'Not Interested'],
        ['ORDER DONE', $orderDone, 'Confirmed orders', 'lime', $buildUrl(['stage' => 'Order Done']), $stageFilter === 'Order Done'],
        ['WRONG NUMBER', $wrongNumber, 'Invalid / wrong numbers', 'red', $buildUrl(['stage' => 'Wrong Number']), $stageFilter === 'Wrong Number'],
        ['OLD PENDING CUSTOMER FOLLOWUP', $oldPending, 'Earlier pending followup', 'yellow', $buildUrl(['stage' => 'Old Pending Followup']), $stageFilter === 'Old Pending Followup'],
        ['FINAL CUSTOMER ORDER NEXT DAY FOLLOWUP', $nextDayFollowup, 'Next-day order followup', 'green', $buildUrl(['stage' => 'Final Customer Next Day']), $stageFilter === 'Final Customer Next Day'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-8';
} elseif ($subType === 'Hold') {
    $cards = [
        ['TOTAL HOLD', $totalData, 'Hold parcel orders', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['TODAY CALL NOT RECEIVED', $todayNotReceived, 'Today · not answered', 'yellow', $buildUrl(['stage' => 'Today Not Received']), $stageFilter === 'Today Not Received'],
        ['ORDER CANCELLED', $orderCancelled, 'Cancelled parcels', 'red', $buildUrl(['stage' => 'Order Cancelled']), $stageFilter === 'Order Cancelled'],
        ['OTHER PROBLEM', $otherProblem, 'Delivery / courier issue', 'rose', $buildUrl(['stage' => 'Other Problem']), $stageFilter === 'Other Problem'],
        ['ALL DONE NO PROBLEM', $allDone, 'Resolved / no issue', 'green', $buildUrl(['stage' => 'All Done']), $stageFilter === 'All Done'],
        ['DELIVERY DONE', $delivered, 'Delivered parcels', 'lime', $buildUrl(['stage' => 'Delivered']), $stageFilter === 'Delivered'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-7';
} else {
    $cards = [
        ['TOTAL ON THE WAY', $totalData, ($subType !== '' ? $subType : 'On the Way & Hold') . ' parcels', 'amber', $buildUrl([], ['stage']), $stageFilter === ''],
        ['CALL RECEIVED', $callReceived, $periodLabel . ' · picked up', 'cyan', $buildUrl(['stage' => 'Call Received']), $stageFilter === 'Call Received'],
        ['TODAY CALL NOT RECEIVED', $todayNotReceived, 'Today · not answered', 'yellow', $buildUrl(['stage' => 'Today Not Received']), $stageFilter === 'Today Not Received'],
        ['ORDER CANCELLED', $orderCancelled, 'Cancelled parcels', 'red', $buildUrl(['stage' => 'Order Cancelled']), $stageFilter === 'Order Cancelled'],
        ['OTHER PROBLEM', $otherProblem, 'Delivery / courier issue', 'rose', $buildUrl(['stage' => 'Other Problem']), $stageFilter === 'Other Problem'],
        ['ALL DONE NO PROBLEM', $allDone, 'Resolved / no issue', 'green', $buildUrl(['stage' => 'All Done']), $stageFilter === 'All Done'],
    ];
    $gridCls = 'hr-report-grid hr-report-grid-6';
}

$typeTabs = $isSales
    ? [
        '' => ['label' => 'All Sales', 'cnt' => (int) ($board['total_data'] ?? 0)],
        'Sales Customer' => ['label' => 'Sales Customer', 'cnt' => (int) ($board['sales_customer_count'] ?? 0)],
        'Failed Payment' => ['label' => 'Failed Payment', 'cnt' => (int) ($board['failed_payment_count'] ?? 0)],
    ]
    : [
        '' => ['label' => 'All Parcel', 'cnt' => (int) ($board['total_data'] ?? 0)],
        'On the Way' => ['label' => 'On the Way', 'cnt' => (int) ($board['on_the_way_count'] ?? 0)],
        'Hold' => ['label' => 'Hold', 'cnt' => (int) ($board['hold_count'] ?? 0)],
    ];

$stageOptions = StageCatalog::stagesFor($deptName);
?>
<div data-live-calls-root="1" data-department="<?= $e($deptName) ?>" data-version="<?= $e((string) ($liveSig['version'] ?? '')) ?>" data-can-sync="<?= $canLaunch ? '1' : '0' ?>">

<div class="la-header">
    <div>
        <h1 class="la-title"><?= $e($deptName) ?> <span class="la-title-sub">Workspace</span></h1>
    </div>
    <div class="la-header-actions">
        <span class="stage-pill pill-dot-info" title="Connected Vozon agent &amp; outbound number">
            <i class="dot"></i>
            <span>Agent: <strong><?= $e($boundAgentLabel) ?></strong><?= $effectiveDisplayPhone !== '' ? (' · ' . $e($effectiveDisplayPhone)) : '' ?></span>
        </span>
        <button type="button" class="btn btn-secondary btn-sm" data-open-dialog="deptCampaignDrawer">Campaigns (<?= count($campaigns) ?>)</button>
        <?php if ($canLaunch): ?>
            <button type="button" id="btnOpenCallBatch" class="btn la-btn-call" data-default-count="<?= (int) $callableCount ?>">
                <span class="dot dot-warning"></span>
                Call (<span id="callBatchCountBadge"><?= (int) $callableCount ?></span>)
            </button>
        <?php endif; ?>
    </div>
</div>

<?php require __DIR__ . '/_campaign_banner.php'; ?>

<section class="la-toolbar-card">
    <div class="la-toolbar-row">
        <div class="la-pill-group" role="navigation" aria-label="<?= $e($deptName) ?> type filter">
            <?php foreach ($typeTabs as $tVal => $tMeta): ?>
                <a href="<?= $e($buildUrl(['sub_type' => $tVal], ['stage'])) ?>" class="la-pill <?= $subType === $tVal ? 'active' : '' ?>">
                    <span><?= $e($tMeta['label']) ?></span>
                    <?php if ($tVal === '' || $subType === ''): ?>
                        <span class="la-pill-cnt"><?= (int) $tMeta['cnt'] ?></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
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
    </div>

    <search>
        <form method="GET" action="/department" class="la-filter-row" id="deptFilterForm">
            <input type="hidden" name="name" value="<?= $e($deptName) ?>">
            <?php if ($subType !== ''): ?><input type="hidden" name="sub_type" value="<?= $e($subType) ?>"><?php endif; ?>
            <?php if ($stageFilter !== ''): ?><input type="hidden" name="stage" value="<?= $e($stageFilter) ?>"><?php endif; ?>
            <?php if ($datePreset !== ''): ?><input type="hidden" name="date_preset" value="<?= $e($datePreset) ?>"><?php endif; ?>
            <input type="search" name="q" value="<?= $e($search) ?>" class="form-control la-search-input" placeholder="Search name, phone, order ID, city...">
            <input type="date" name="date_from" value="<?= $e($dateFrom) ?>" class="form-control" aria-label="From date">
            <span class="la-to-sep">to</span>
            <input type="date" name="date_to" value="<?= $e($dateTo) ?>" class="form-control" aria-label="To date">
            <select name="source" class="form-control" data-auto-submit="1" aria-label="Filter by source">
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
            <select name="sort" class="form-control" data-auto-submit="1" aria-label="Sort order">
                <option value="latest_call" <?= $sort === 'latest_call' ? 'selected' : '' ?>>Sort: Latest activity</option>
                <option value="id_desc" <?= $sort === 'id_desc' ? 'selected' : '' ?>>Sort: Newest lead</option>
                <option value="duration_desc" <?= $sort === 'duration_desc' ? 'selected' : '' ?>>Sort: Longest call</option>
                <option value="name_asc" <?= $sort === 'name_asc' ? 'selected' : '' ?>>Sort: Name A–Z</option>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <?php if ($subType !== '' || $stageFilter !== '' || $sourceFilter !== '' || $originFilter !== '' || $datePreset !== '' || $dateFrom !== '' || $dateTo !== '' || $search !== ''): ?>
                <a href="/department?name=<?= rawurlencode($deptName) ?>" class="btn btn-secondary btn-sm">Reset</a>
            <?php endif; ?>
        </form>
    </search>
</section>

<div class="hr-scope-bar" role="status">
    <span><strong><?= $e($deptName) ?><?= $subType !== '' ? (' · ' . $e($subType)) : '' ?></strong> · <?= (int) $totalMatching ?> matching record(s) · <?= $e($periodLabel) ?> (IST)</span>
    <?php if ($stageFilter !== ''): ?><a href="<?= $e($buildUrl([], ['stage'])) ?>">Clear stage: <?= $e($stageFilter) ?> ✕</a><?php endif; ?>
</div>

<section class="<?= $e($gridCls) ?>" aria-label="<?= $e($deptName) ?> summary filters">
    <?php foreach ($cards as [$cLabel, $cVal, $cNote, $cColor, $cHref, $cActive]): ?>
        <a class="hr-report-metric <?= $cActive ? 'kpi-active' : '' ?>" href="<?= $e($cHref) ?>">
            <div class="hr-report-label hr-report-<?= $e($cColor) ?>"><?= $e($cLabel) ?></div>
            <div class="hr-report-value"><?= (int) $cVal ?></div>
            <div class="hr-report-note"><?= $e($cNote) ?></div>
        </a>
    <?php endforeach; ?>
</section>

<section class="la-table-card">
    <div class="la-table-header">
        <div class="la-table-title">
            <span><?= $e($deptName) ?> · Records</span>
            <label class="la-select-all">
                <input type="checkbox" id="selectVisibleContacts">
                <span>Select all</span>
            </label>
            <span class="text-muted"><?= (int) $totalMatching ?> record(s)</span>
        </div>
        <span class="text-muted" id="liveSyncStatusBadge">Live Vozon sync active</span>
    </div>

    <?php if ($leads === []): ?>
        <div class="la-empty">No records match the current filter.</div>
    <?php else: ?>
        <div class="la-card-list">
            <?php foreach ($leads as $lead):
                $lid = (int) $lead['id'];
                $phone = (string) ($lead['phone_e164'] ?? '');
                $dnc = (int) ($lead['do_not_call'] ?? 0) === 1;
                $stage = (string) ($lead['department_stage'] ?? '');
                $callStatus = (string) ($lead['call_status'] ?? 'Pending Call');
                $origins = array_filter(explode(',', (string) ($lead['origin_labels'] ?? '')));
                $isCrm = in_array('crm', $origins, true);
                $cf = json_decode((string) ($lead['custom_fields_json'] ?? ''), true);
                $cf = is_array($cf) ? $cf : [];
                $leadTypeLabel = (string) ($cf['lead_type'] ?? ($stage === 'Failed Payment' || $stage === 'Hold' ? $stage : ''));
                $phoneDigits10 = substr((string) preg_replace('/\D+/', '', $phone), -10);
                $callCount = (int) ($phoneCallCounts[$phoneDigits10] ?? ($phoneCallCounts[$phone] ?? 0));
                $latestCallAt = (string) ($lead['latest_call_at'] ?? ($lead['updated_at'] ?? ''));
                $audioUrl = trim((string) ($lead['call_recording_url'] ?? ($lead['recording_url'] ?? '')));
                $leadHistory = $callHistory[$lid] ?? [];
                $waDigits = preg_replace('/\D+/', '', $phone);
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
                    'transcription' => (string) ($lead['call_transcription'] ?? ($lead['transcript'] ?? '')),
                    'recording_url' => $audioUrl,
                    'custom_fields' => $cf,
                    'call_history' => array_map(static function (array $hc): array {
                        return [
                            'call_id' => (int) ($hc['id'] ?? 0),
                            'call_status' => (string) ($hc['status_assigned'] ?? ($hc['status'] ?? '')),
                            'duration_sec' => (int) ($hc['duration_sec'] ?? 0),
                            'call_started' => Clock::formatUtcToIst((string) ($hc['started_at'] ?? ''), 'M d, H:i'),
                            'recording_url' => (string) ($hc['recording_url'] ?? ''),
                            'transcription' => (string) ($hc['transcription'] ?? ''),
                        ];
                    }, $leadHistory),
                ]);
                ?>
                <article class="la-record-card" data-lead-id="<?= $lid ?>">
                    <div class="la-rec-check">
                        <?php if (!$dnc): ?>
                            <input type="checkbox" class="contact-select-check" value="<?= $lid ?>" data-name="<?= $e((string) $lead['name']) ?>" data-phone="<?= $e($phone) ?>" data-callable="1">
                        <?php endif; ?>
                    </div>
                    <div class="la-rec-id">
                        <div class="mono text-muted">RECORD</div>
                        <strong>#<?= $lid ?></strong>
                        <?php if ($isCrm): ?><span class="stage-pill pill-dot-info"><i class="dot"></i> From CRM</span><?php endif; ?>
                        <?php if ($leadTypeLabel !== ''): ?><span class="badge badge-neutral"><?= $e($leadTypeLabel) ?></span><?php endif; ?>
                    </div>
                    <div class="la-rec-main">
                        <div class="la-rec-name">
                            <strong><?= $e((string) $lead['name']) ?></strong>
                            <?php if ($dnc): ?><span class="badge badge-danger">DNC</span><?php endif; ?>
                        </div>
                        <div class="la-rec-meta">
                            <span class="mono"><?= $e($phone) ?></span>
                            <span class="badge badge-info"><?= $callCount ?> <?= $callCount === 1 ? 'call' : 'calls' ?></span>
                            <span><?= $e((string) ($lead['source'] ?? 'Other Data')) ?></span>
                            <?php if (!empty($lead['city'])): ?><span>· <?= $e((string) $lead['city']) ?></span><?php endif; ?>
                        </div>
                        <?php if ($cf !== []): ?>
                            <div class="la-rec-meta mt-4">
                                <?php foreach (array_slice($cf, 0, 5, true) as $ck => $cv):
                                    if ($ck === 'lead_type' || $cv === '' || $cv === null) continue; ?>
                                    <span class="badge badge-neutral"><?= $e(ucwords(str_replace('_', ' ', (string) $ck))) ?>: <?= $e((string) $cv) ?></span>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <div class="la-rec-status">
                        <span class="stage-pill pill-dot-info"><i class="dot"></i> <?= $e($stage !== '' ? $stage : $callStatus) ?></span>
                        <?php if ($callStatus !== '' && $callStatus !== $stage): ?>
                            <div class="text-muted mono mt-4"><?= $e($callStatus) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="la-rec-time">
                        <div class="text-muted">DURATION</div>
                        <strong class="mono"><?= gmdate('i:s', max(0, (int) ($lead['call_duration'] ?? 0))) ?></strong>
                        <div class="text-muted mt-4"><?= $latestCallAt !== '' ? $e(Clock::formatUtcToIst($latestCallAt, 'j M, g:i A')) . ' IST' : '-' ?></div>
                    </div>
                    <div class="la-rec-audio">
                        <?php if ($audioUrl !== ''): ?>
                            <audio controls preload="none" src="/audio?lead_id=<?= $lid ?>"></audio>
                        <?php else: ?>
                            <span class="text-muted">No audio</span>
                        <?php endif; ?>
                    </div>
                    <div class="la-rec-actions">
                        <?php if ($canEditLeads): ?>
                            <form method="POST" action="/department/stage" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                <select name="stage" class="form-control form-control-sm" data-auto-submit="1" aria-label="Update status for <?= $e((string) $lead['name']) ?>">
                                    <?php foreach ($stageOptions as $stOpt): ?>
                                        <option value="<?= $e($stOpt) ?>" <?= $stage === $stOpt ? 'selected' : '' ?>><?= $e($stOpt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </form>
                        <?php endif; ?>
                        <?php if ($canLaunch && !$dnc): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="<?= $e($deptName) ?>" data-lead-name="<?= $e((string) $lead['name']) ?>" data-lead-phone="<?= $e($phone) ?>">Call</button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($detailsPayload) ?>">Details</button>
                        <?php if ($waDigits !== ''): ?>
                            <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener" class="btn btn-secondary btn-sm">WA</a>
                        <?php endif; ?>
                        <?php if ($canEditLeads && !$dnc): ?>
                            <form method="POST" action="/leads/dnc" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm">DNC</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<dialog id="deptCallBatchDialog" class="app-dialog" closedby="any" aria-labelledby="deptCallBatchTitle">
    <div class="dialog-header">
        <div>
            <h2 id="deptCallBatchTitle" class="dialog-title">Start <?= $e($deptName) ?> Bulk Call Batch</h2>
            <div class="text-muted"><?= $e($deptName) ?> · Window <?= $e(Clock::formatHm12h((string) ($dept['calling_start'] ?? '09:00'))) ?>–<?= $e(Clock::formatHm12h((string) ($dept['calling_end'] ?? '18:00'))) ?> IST</div>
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
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="software-card">
                <strong id="callBatchSummary">All <?= (int) $callableCount ?> filtered contact(s) auto-selected</strong>
                <div id="callBatchNumbersPreview" class="text-muted mono mt-12"></div>
            </div>
            <div class="field">
                <label for="cbName">Batch Name *</label>
                <input id="cbName" name="campaign_name" type="text" class="form-control" required maxlength="150" value="<?= $e($deptName . ' Call Batch · ' . Clock::istNow()->format('d M, g:i A')) ?>">
            </div>
            <div class="field">
                <label>Vozon AI Voice Agent *</label>
                <input type="hidden" name="launch_agent_id" value="<?= $e($boundAgentId) ?>">
                <div class="form-control" aria-label="Fixed <?= $e($deptName) ?> Vozon agent"><?= $e($boundAgentLabel . ($effectiveDisplayPhone !== '' ? ' · ' . $effectiveDisplayPhone : '')) ?></div>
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
                <div class="field">
                    <label for="cbRetries">Retry Attempts</label>
                    <input id="cbRetries" name="retry_attempts" type="number" min="0" max="5" value="1" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbRetryDelay">Retry After (Hours)</label>
                    <input id="cbRetryDelay" name="retry_delay_hours" type="number" min="1" max="168" value="24" class="form-control" required>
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
