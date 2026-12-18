<?php
declare(strict_types=1);

$candidateCounts = $filterCounts ?? [];
$todayCounts = $todayActivitySummary ?? [];
$boardMetrics = [
    ['Total HR Data', (int) ($candidateCounts['total'] ?? 0), 'Unique candidates in selected filters', 'blue', $stageFilterUrl(''), $stageFilter === ''],
    ['Today HR Activity', (int) ($todayCounts['total'] ?? 0), 'Candidates with latest HR activity today | IST', 'green', $dateFilterUrl('today', true), $datePreset === 'today' && $stageFilter === ''],
    ['Today Call Not Received', (int) ($candidateCounts['Today Not Received'] ?? 0), 'Latest HR call unanswered today within selected filters', 'yellow', $stageFilterUrl('Today Not Received'), $stageFilter === 'Today Not Received'],
    ['Old Data Followup', (int) ($candidateCounts['Old Pending Followup'] ?? 0), 'Earlier pending candidates available for follow-up', 'magenta', $stageFilterUrl('Old Pending Followup'), $stageFilter === 'Old Pending Followup'],
];
foreach (['Not Called' => 'blue', 'Queued' => 'yellow', 'Calling' => 'cyan', 'Pending Call' => 'yellow', 'Call Received' => 'cyan', 'Call Failed' => 'red', 'Dispatch Failed' => 'red', 'Not Received' => 'yellow', 'Interview Interested' => 'lime', 'Not Interested' => 'indigo', 'Wrong Number' => 'red', 'Retry Needed' => 'magenta', 'Followup Due' => 'amber', 'Do Not Call' => 'red'] as $status => $color) {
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
