<?php
declare(strict_types=1);

$candidateCounts = $filterCounts ?? [];
$todayCounts = $todayActivitySummary ?? [];
$boardToday = $hrCallingBoard['today'] ?? [];
$boardScope = $hrCallingBoard['scope'] ?? [];
$todayCompleted = (int) ($hrCallingBoard['interviews']['today_completed'] ?? 0);
$isTodayScope = $datePreset === 'today' && $dateFrom === '' && $dateTo === '';
$dataCardLabel = $isTodayScope ? 'Today Total Data' : 'Total Data';
$scopeCandidateTotal = (int) ($candidateCounts['total'] ?? 0);
$scopeCallTotal = (int) ($boardScope['total'] ?? 0);
$callReceivedOnly = (int) ($candidateCounts['Call Received'] ?? 0);
$interestedCount = (int) ($candidateCounts['Interview Interested'] ?? 0);
$notInterestedCount = (int) ($candidateCounts['Not Interested'] ?? 0);
$callAnsweredTotal = (int) ($candidateCounts['Answered'] ?? ($callReceivedOnly + $interestedCount + $notInterestedCount));
$scopeAnsweredCalls = (int) ($boardScope['answered'] ?? 0);
$scopeNotReceivedCalls = (int) ($boardScope['Not Received'] ?? 0);
$scopeFailedCalls = (int) ($boardScope['Call Failed'] ?? 0);
$scopeOtherCalls = max(0, $scopeCallTotal - $scopeAnsweredCalls - $scopeNotReceivedCalls - $scopeFailedCalls);
$boardMetrics = [
    [$dataCardLabel, ['left_label' => 'Call attempts', 'left' => $scopeCallTotal, 'right_label' => 'Candidates', 'right' => $scopeCandidateTotal], $periodLabel . ' · saved attempts (IST)', 'blue', $stageFilterUrl(''), $stageFilter === ''],
    ['Call Received', $scopeAnsweredCalls, $periodLabel . ' · answered call attempts · ' . $callAnsweredTotal . ' candidates', 'cyan', $stageFilterUrl('Answered'), $stageFilter === 'Answered'],
    ['Call Not Received / Failed / Other', $scopeCallTotal - $scopeAnsweredCalls, $scopeNotReceivedCalls . ' not received · ' . $scopeFailedCalls . ' failed · ' . $scopeOtherCalls . ' pending/other', 'yellow', $stageFilterUrl('Not Received / Call Failed'), $stageFilter === 'Not Received / Call Failed'],
    ['Interview Interested', $interestedCount, $periodLabel . ' · interested candidates', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
    ['Not Interested Call', $notInterestedCount, $periodLabel . ' · not interested calls', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
    ['Unclear / Callback', $callReceivedOnly, $periodLabel . ' · answered, no clear yes/no', 'orange', $stageFilterUrl('Call Received'), $stageFilter === 'Call Received'],
    ['Wrong Number', (int) ($candidateCounts['Wrong Number'] ?? 0), $periodLabel . ' · wrong numbers', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
    ['Today Interview Done', $todayCompleted, 'Interviews completed today · IST', 'lime', '/department?name=HR+Interview&stage=Today+Interview+Done', false],
];
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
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
