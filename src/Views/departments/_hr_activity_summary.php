<?php
declare(strict_types=1);

$candidateCounts = $filterCounts ?? [];
$todayCounts = $todayActivitySummary ?? [];
$boardToday = $hrCallingBoard['today'] ?? [];
$isTodayScope = $datePreset === 'today' && $dateFrom === '' && $dateTo === '';
$scopeLeadTotal = $isTodayScope ? (int) ($todayCounts['total'] ?? 0) : (int) ($candidateCounts['total'] ?? 0);
$scopeCallTotal = $isTodayScope
    ? (int) ($boardToday['total'] ?? 0)
    : (int) ($hrCallingBoard['scope']['total'] ?? 0);
$scopeTotalLabel = $isTodayScope ? 'Today Total' : ($periodLabel === 'All time' ? 'Total' : $periodLabel . ' Total');
$scopeTotalHref = $isTodayScope ? $dateFilterUrl('today', true) : $stageFilterUrl('');
$callScope = $hrCallingBoard['scope'] ?? [];
$callReceivedOnly = (int) ($callScope['Call Received'] ?? 0);
$callAnsweredTotal = (int) ($callScope['answered'] ?? ($callReceivedOnly + (int) ($callScope['Interview Interested'] ?? 0) + (int) ($callScope['Not Interested'] ?? 0)));
$callOutcomeUrl = static function (string $outcome = '') use ($datePreset, $dateFrom, $dateTo, $search, $sourceFilter, $originFilter): string {
    $params = ['department' => 'HR Calling'];
    if ($outcome !== '') { $params['outcome_stage'] = $outcome; }
    if ($datePreset !== '') { $params['date_preset'] = $datePreset; }
    if ($dateFrom !== '') { $params['start_date'] = $dateFrom; }
    if ($dateTo !== '') { $params['end_date'] = $dateTo; }
    if ($search !== '') { $params['search'] = $search; }
    if ($sourceFilter !== '') { $params['source'] = $sourceFilter; }
    if ($originFilter !== '') { $params['origin'] = $originFilter; }
    return '/calls?' . http_build_query($params);
};
$boardMetrics = [
    [$scopeTotalLabel, ['left_label' => 'Candidates', 'left' => $scopeLeadTotal, 'right_label' => 'Call attempts', 'right' => $scopeCallTotal], $periodLabel . ' · selected scope', 'blue', $scopeTotalHref, $stageFilter === '' && ($isTodayScope || $datePreset === '' && $dateFrom === '' && $dateTo === '')],
    ['Pending Call', (int) ($callScope['Pending Call'] ?? 0), $periodLabel . ' · no classified outcome yet', 'orange', $callOutcomeUrl('Pending Call'), false],
    ['Call Received', $callAnsweredTotal, $periodLabel . ' · all answered (' . $callReceivedOnly . ' awaiting outcome)', 'cyan', $callOutcomeUrl('Call Received'), false],
    ['Call Not Received', (int) ($callScope['Not Received'] ?? 0), $periodLabel . ' · no answer', 'yellow', $callOutcomeUrl('Not Received'), false],
    ['Call Failed', (int) ($callScope['Call Failed'] ?? 0), $periodLabel . ' · provider failed', 'orange', $callOutcomeUrl('Call Failed'), false],
    ['Interview Interested', (int) ($callScope['Interview Interested'] ?? 0), $periodLabel . ' · call outcome', 'lime', $callOutcomeUrl('Interview Interested'), false],
    ['Not Interested', (int) ($callScope['Not Interested'] ?? 0), $periodLabel . ' · call outcome', 'indigo', $callOutcomeUrl('Not Interested'), false],
    ['Wrong Number', (int) ($callScope['Wrong Number'] ?? 0), $periodLabel . ' · call outcome', 'red', $callOutcomeUrl('Wrong Number'), false],
];
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
    <span><?= (int) ($hrCallingBoard['scope']['total'] ?? 0) ?> saved call attempts</span>
    <span>Call Received includes all answered calls (Interview Interested, Not Interested &amp; unclassified).</span>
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
