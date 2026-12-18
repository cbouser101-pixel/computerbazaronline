<?php
declare(strict_types=1);

$candidateCounts = $filterCounts ?? [];
$todayCounts = $todayActivitySummary ?? [];
$boardMetrics = [
    ['Total HR Data', (int) ($candidateCounts['total'] ?? 0), 'Unique candidates in selected filters', 'blue', $stageFilterUrl(''), $stageFilter === ''],
    ['Today HR Activity', (int) ($todayCounts['total'] ?? 0), 'Candidates with latest HR activity today | IST', 'green', $dateFilterUrl('today', true), $datePreset === 'today' && $stageFilter === ''],
    ['Call Received', (int) ($candidateCounts['Call Received'] ?? 0), $periodLabel . ' | candidates with call received', 'cyan', $stageFilterUrl('Call Received'), $stageFilter === 'Call Received'],
    ['Today Call Not Received', (int) ($candidateCounts['Today Not Received'] ?? 0), 'Latest HR call unanswered today within selected filters', 'yellow', $stageFilterUrl('Today Not Received'), $stageFilter === 'Today Not Received'],
    ['Call Failed', (int) ($candidateCounts['Call Failed'] ?? 0), $periodLabel . ' | failed calls (click to filter & redial)', 'red', $stageFilterUrl('Call Failed'), $stageFilter === 'Call Failed'],
    ['Not Received', (int) ($candidateCounts['Not Received'] ?? 0), $periodLabel . ' | unanswered calls', 'yellow', $stageFilterUrl('Not Received'), $stageFilter === 'Not Received'],
    ['Interview Interested', (int) ($candidateCounts['Interview Interested'] ?? 0), $periodLabel . ' | interested candidates', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
    ['Not Interested', (int) ($candidateCounts['Not Interested'] ?? 0), $periodLabel . ' | not interested candidates', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
    ['Wrong Number', (int) ($candidateCounts['Wrong Number'] ?? 0), $periodLabel . ' | wrong numbers', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
    ['Old Data Followup', (int) ($candidateCounts['Old Pending Followup'] ?? 0), 'Earlier pending candidates available for follow-up', 'magenta', $stageFilterUrl('Old Pending Followup'), $stageFilter === 'Old Pending Followup'],
];
foreach (['Not Called' => 'blue', 'Queued' => 'yellow', 'Calling' => 'cyan', 'Pending Call' => 'yellow', 'Dispatch Failed' => 'red', 'Retry Needed' => 'magenta', 'Followup Due' => 'amber', 'Do Not Call' => 'red'] as $status => $color) {
    $boardMetrics[] = [$status, (int) ($candidateCounts[$status] ?? 0), $periodLabel . ' | candidates by latest HR status', $color, $stageFilterUrl($status), $stageFilter === $status];
}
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
