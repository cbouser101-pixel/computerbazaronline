<?php
declare(strict_types=1);

$activityCounts = $hrActivitySummary ?? ['total' => 0];
$activityStates = [
    ['Not Called', 'Not called', 'amber'],
    ['Queued', 'Queued', 'blue'],
    ['Calling', 'Calling', 'cyan'],
    ['Call Received', 'Call received', 'green'],
    ['Not Received', 'Not received', 'amber'],
    ['Call Failed', 'Call failed', 'rose'],
    ['Dispatch Failed', 'Dispatch failed', 'rose'],
    ['Interview Interested', 'Interview interested', 'green'],
    ['Not Interested', 'Not interested', 'amber'],
    ['Wrong Number', 'Wrong number', 'rose'],
];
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
    ['Interview Interested', (int) ($boardScope['interested_people'] ?? 0), (int) ($boardScope['Interview Interested'] ?? 0) . ' interested call results · ' . (int) ($boardInterviews['upcoming_interested'] ?? 0) . ' upcoming interviews dated', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
    ['Not Interested Call', (int) ($boardScope['Not Interested'] ?? 0), $periodLabel . ' · saved not interested outcomes', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
    ['Wrong Number', (int) ($boardScope['Wrong Number'] ?? 0), $periodLabel . ' · saved wrong number outcomes', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
    ['Old Data Followup', (int) ($boardInterviews['old_interested_followup'] ?? 0), 'Older interested candidates in selected calls', 'magenta', '/department?' . http_build_query($followupParams), false],
    ['Today Interview Done', (int) ($boardInterviews['today_completed'] ?? 0), 'Interviews completed today · IST', 'lime', '/department?name=HR+Interview&stage=Today+Interview+Done', false],
];
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
    <span><?= (int) ($hrCallingBoard['scope']['total'] ?? 0) ?> saved call attempts</span>
    <?php if (!empty($syncStatus['error'])): ?><span class="hr-sync-warning">Call sync unavailable; showing saved records.</span><?php endif; ?>
</div>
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
<section class="la-kpi-strip hr-calling-kpis hr-compact-kpis" aria-label="Candidate activity filters">
    <a class="la-kpi kpi-top-blue <?= $stageFilter === '' ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl('')) ?>">
        <div class="la-kpi-lbl">ALL CANDIDATES</div>
        <div class="la-kpi-val"><?= (int) ($activityCounts['total'] ?? 0) ?></div>
        <div class="la-kpi-meta">CRM, API and manual together</div>
    </a>
    <?php foreach ($activityStates as [$state, $label, $color]): ?>
        <a class="la-kpi kpi-top-<?= $e($color) ?> <?= $stageFilter === $state ? 'kpi-active' : '' ?>" href="<?= $e($stageFilterUrl($state)) ?>">
            <div class="la-kpi-lbl"><?= $e(strtoupper($label)) ?></div>
            <div class="la-kpi-val"><?= (int) ($activityCounts[$state] ?? 0) ?></div>
            <div class="la-kpi-meta">Candidate status</div>
        </a>
    <?php endforeach; ?>
</section>
