<?php
declare(strict_types=1);

$candidateCounts = $filterCounts ?? [];
$todayCounts = $todayActivitySummary ?? [];
$boardToday = $hrCallingBoard['today'] ?? [];
$todayCompleted = (int) ($hrCallingBoard['interviews']['today_completed'] ?? 0);
$isTodayScope = $datePreset === 'today' && $dateFrom === '' && $dateTo === '';
$scopeLeadTotal = $isTodayScope ? (int) ($todayCounts['total'] ?? 0) : (int) ($candidateCounts['total'] ?? 0);
$scopeCallTotal = $isTodayScope
    ? (int) ($boardToday['total'] ?? 0)
    : (int) ($hrCallingBoard['scope']['total'] ?? 0);
$scopeTotalLabel = $isTodayScope ? 'Today Total' : ($periodLabel === 'All time' ? 'Total' : $periodLabel . ' Total');
$scopeCallLabel = $isTodayScope ? 'Today Total Call' : ($periodLabel === 'All time' ? 'Total Calls' : $periodLabel . ' Calls');
$scopeTotalHref = $isTodayScope ? $dateFilterUrl('today', true) : $stageFilterUrl('');
$boardMetrics = [
    [$scopeTotalLabel . ' Data', $scopeLeadTotal, $periodLabel . ' · matching candidates', 'blue', $scopeTotalHref, $stageFilter === '' && ($isTodayScope || $datePreset === '' && $dateFrom === '' && $dateTo === '')],
    [$scopeCallLabel, $scopeCallTotal, 'Call attempts · ' . $periodLabel, 'green', $scopeTotalHref, $stageFilter === '' && ($isTodayScope || $datePreset === '' && $dateFrom === '' && $dateTo === '')],
    ['Call Received', (int) ($filterCounts['Answered'] ?? 0), $periodLabel . ' · includes interested and not interested outcomes', 'cyan', $stageFilterUrl('Answered'), $stageFilter === 'Answered'],
    ['Call Not Received / Failed', (int) ($candidateCounts['Not Received'] ?? 0) + (int) ($candidateCounts['Call Failed'] ?? 0), $periodLabel . ' · latest candidate status', 'yellow', $stageFilterUrl('Not Received / Call Failed'), $stageFilter === 'Not Received / Call Failed'],
    ['Interview Interested', (int) ($candidateCounts['Interview Interested'] ?? 0), $periodLabel . ' · interested candidates', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
    ['Not Interested Call', (int) ($candidateCounts['Not Interested'] ?? 0), $periodLabel . ' · latest candidate status', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
    ['Wrong Number', (int) ($candidateCounts['Wrong Number'] ?? 0), $periodLabel . ' · latest candidate status', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
    ['Today Interview Done', $todayCompleted, 'Interviews completed today · IST', 'lime', '/department?name=HR+Interview&stage=Today+Interview+Done', false],
];
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
    <span><?= (int) ($hrCallingBoard['scope']['total'] ?? 0) ?> saved call attempts</span>
    <span>Received includes interested and not interested candidates; outcome cards may overlap. Call total counts attempts.</span>
    <?php if (!empty($syncStatus['error'])): ?><span class="hr-sync-warning">Call sync unavailable; showing saved records.</span><?php endif; ?>
</div>
<section class="hr-report-grid hr-report-grid-8" aria-label="HR Calling report">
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
