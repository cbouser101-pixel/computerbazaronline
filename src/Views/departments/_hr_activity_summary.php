<?php
declare(strict_types=1);

$boardScope = $hrCallingBoard['scope'] ?? [];
$todayCompleted = (int) ($hrCallingBoard['today_interview_done'] ?? 0);
$isTodayScope = $datePreset === 'today' && $dateFrom === '' && $dateTo === '';
$dataCardLabel = $isTodayScope ? 'Today Total Calls' : 'Total Calls';
$scopeCallTotal = (int) ($boardScope['total'] ?? 0);
$callReceivedOnly = (int) ($boardScope['Call Received'] ?? 0);
$interestedCount = (int) ($boardScope['Interview Interested'] ?? 0);
$notInterestedCount = (int) ($boardScope['Not Interested'] ?? 0);
$callAnsweredTotal = $callReceivedOnly + $interestedCount + $notInterestedCount;
$callNotReceivedTotal = $scopeCallTotal - $callAnsweredTotal;
$scopeNotReceivedCalls = (int) ($boardScope['Not Received'] ?? 0);
$scopeFailedCalls = (int) ($boardScope['Call Failed'] ?? 0);
$wrongNumberCount = (int) ($boardScope['Wrong Number'] ?? 0);
$scopeOtherCalls = $callNotReceivedTotal - $scopeNotReceivedCalls - $scopeFailedCalls - $wrongNumberCount;
$boardMetrics = [
    [$dataCardLabel, $scopeCallTotal, $periodLabel . ' · saved call attempts (IST)', 'blue', $stageFilterUrl(''), $stageFilter === ''],
    ['Call Received', $callAnsweredTotal, $interestedCount . ' interested · ' . $notInterestedCount . ' not interested · ' . $callReceivedOnly . ' unclear', 'cyan', $stageFilterUrl('Answered'), $stageFilter === 'Answered'],
    ['Call Not Received / Failed', $callNotReceivedTotal, $periodLabel . ' · missed, failed, wrong & pending attempts', 'yellow', $stageFilterUrl('Not Received / Call Failed'), $stageFilter === 'Not Received / Call Failed'],
    ['Interview Interested', $interestedCount, $periodLabel . ' · interested call attempts', 'lime', $stageFilterUrl('Interview Interested'), $stageFilter === 'Interview Interested'],
    ['Not Interested Call', $notInterestedCount, $periodLabel . ' · not interested call attempts', 'indigo', $stageFilterUrl('Not Interested'), $stageFilter === 'Not Interested'],
    ['Unclear / Callback', $callReceivedOnly, $periodLabel . ' · answered, no clear yes/no', 'orange', $stageFilterUrl('Call Received'), $stageFilter === 'Call Received'],
    ['Wrong Number', $wrongNumberCount, $periodLabel . ' · wrong number attempts', 'red', $stageFilterUrl('Wrong Number'), $stageFilter === 'Wrong Number'],
    ['Today Interview Done', $todayCompleted, 'Interviews completed today · IST', 'lime', '/department?name=HR+Interview&stage=Today+Interview+Done', false],
];
?>
<div class="hr-scope-bar" role="status">
    <span><strong>HR Calling activity</strong> · <?= (int) $totalMatching ?> matching candidate(s) · <?= $e($periodLabel) ?> (IST)</span>
    <span><?= $scopeCallTotal ?> calls = <?= $callAnsweredTotal ?> received + <?= $callNotReceivedTotal ?> not received</span>
    <span><?= $callAnsweredTotal ?> received = <?= $interestedCount ?> interested + <?= $notInterestedCount ?> not interested + <?= $callReceivedOnly ?> unclear</span>
    <span><?= $callNotReceivedTotal ?> not received = <?= $scopeNotReceivedCalls ?> missed + <?= $scopeFailedCalls ?> failed + <?= $wrongNumberCount ?> wrong + <?= $scopeOtherCalls ?> pending/other</span>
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
