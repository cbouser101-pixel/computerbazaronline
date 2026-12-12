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
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
    <span><?= (int) ($hrCallingBoard['scope']['total'] ?? 0) ?> saved call attempts</span>
    <?php if (!empty($syncStatus['error'])): ?><span class="hr-sync-warning">Call sync unavailable; showing saved records.</span><?php endif; ?>
</div>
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
