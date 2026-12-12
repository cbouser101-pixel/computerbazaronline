<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$timeframe = (string) ($data['timeframe'] ?? 'all');
$sourceRows = $data['source_sheet'] ?? [];
$sourceTotals = $data['source_totals'] ?? [];
$iv = $data['interview_sheet'] ?? [];
$deptOverview = $data['department_overview'] ?? [];
$deptTotals = $data['department_totals'] ?? [];
$todayIst = Clock::istTodayDate();

$deptUrl = static function (string $deptName, string $stage = '', string $preset = '', string $view = '') use ($timeframe): string {
    $params = ['name' => $deptName];
    if ($view !== '') {
        $params['view'] = $view;
    }
    if ($stage !== '') {
        $params['stage'] = $stage;
    }
    $effPreset = $preset !== '' ? $preset : ($timeframe !== 'all' ? $timeframe : '');
    if ($effPreset !== '') {
        $params['date_preset'] = $effPreset;
    }
    return '/department?' . http_build_query($params);
};

$hrCallUrl = static function (string $source, string $stage = '', string $preset = '') use ($timeframe): string {
    $params = ['name' => 'HR Calling'];
    if ($source !== '') {
        $params['source'] = $source;
    }
    if ($stage !== '') {
        $params['stage'] = $stage;
    }
    $effPreset = $preset !== '' ? $preset : ($timeframe !== 'all' ? $timeframe : '');
    if ($effPreset !== '') {
        $params['date_preset'] = $effPreset;
    }
    return '/department?' . http_build_query($params);
};

$hrIvUrl = static function (array $extra = []): string {
    return '/department?' . http_build_query(['name' => 'HR Interview'] + $extra);
};
?>
<div class="la-header">
    <div>
        <h1>Performance Matrices</h1>
        <p class="la-subtitle">Source-wise HR Calling &amp; HR Interview summary sheet (IST live database counts).</p>
    </div>
    <div class="header-actions">
        <div class="pm-timeframe-tabs" role="navigation" aria-label="Matrix timeframe">
            <?php foreach (['all' => 'All Time', 'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => '7 Days', '30d' => '30 Days'] as $tfKey => $tfLabel): ?>
                <a class="pm-tf-pill <?= $timeframe === $tfKey ? 'active' : '' ?>" href="/?timeframe=<?= $tfKey ?>"><?= $tfLabel ?></a>
            <?php endforeach; ?>
        </div>
        <a href="/department?name=HR+Calling" class="btn btn-secondary">HR Calling</a>
        <a href="/department?name=HR+Interview" class="btn btn-primary">HR Interview</a>
    </div>
</div>

<section class="pm-sheet-card" aria-label="Performance Matrices Sheet">
    <div class="pm-sheet-scroll" tabindex="0" role="region" aria-label="HR Calling and Interview Matrices">
        <table class="pm-sheet-table">
            <thead>
                <tr>
                    <th class="pm-corner-col" scope="col">Source / Channel</th>
                    <th class="pm-th pm-h-blue" scope="col">TODAY TOTAL DATA</th>
                    <th class="pm-th pm-h-green" scope="col">TODAY TOTAL CALL</th>
                    <th class="pm-th pm-h-cyan" scope="col">CALL RECEIVED</th>
                    <th class="pm-th pm-h-yellow" scope="col">TODAY CALL NOT RECEIVED</th>
                    <th class="pm-th pm-h-lime" scope="col">INTERVIEW INTERESTED</th>
                    <th class="pm-th pm-h-indigo" scope="col">NOT INTERESTED CALL</th>
                    <th class="pm-th pm-h-red" scope="col">WRONG NUMBER</th>
                    <th class="pm-th pm-h-magenta" scope="col">OLD DATA FOLLOWUP</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($sourceRows as $row):
                    $srcQuery = $row['key'] === 'portals' ? '' : (string) $row['source_query'];
                    $dataVal = $timeframe === 'today' ? (int) ($row['leads_today'] ?? 0) : (int) ($row['leads_total'] ?? 0);
                    $callsToday = (int) ($row['calls_today'] ?? 0);
                    $callsAll = (int) ($row['calls_total'] ?? 0);
                    $callRecv = (int) ($row['call_received'] ?? 0);
                    $notRecvVal = ($timeframe === 'all' || $timeframe === 'today')
                        ? (int) ($row['today_not_received'] ?? 0)
                        : (int) ($row['not_received'] ?? 0);
                    $interestedVal = (int) ($row['interested_people'] ?? 0);
                    $notInterestedVal = (int) ($row['not_interested'] ?? 0);
                    $wrongNumVal = (int) ($row['wrong_number'] ?? 0);
                    $oldFollowupVal = (int) ($row['old_data_followup'] ?? 0);
                    ?>
                    <tr class="pm-data-row">
                        <th class="pm-row-label" scope="row">
                            <a href="<?= $e($hrCallUrl($srcQuery)) ?>"><?= $e((string) $row['label']) ?></a>
                        </th>
                        <td class="pm-num-cell" title="Today added: <?= (int) ($row['leads_today'] ?? 0) ?> · Total leads: <?= (int) ($row['leads_total'] ?? 0) ?>">
                            <a href="<?= $e($hrCallUrl($srcQuery)) ?>"><?= $dataVal ?></a>
                        </td>
                        <td class="pm-num-cell" title="Today calls: <?= $callsToday ?> / Total calls: <?= $callsAll ?>">
                            <a href="<?= $e($hrCallUrl($srcQuery, '', 'today')) ?>"><?= $callsToday ?>/<?= $callsAll ?></a>
                        </td>
                        <td class="pm-num-cell" title="Calls made: <?= $callsAll ?> / Picked up: <?= $callRecv ?>">
                            <a href="<?= $e($hrCallUrl($srcQuery, 'Call Received')) ?>"><?= $callsAll ?>/<?= $callRecv ?></a>
                        </td>
                        <td class="pm-num-cell">
                            <a href="<?= $e($hrCallUrl($srcQuery, 'Not Received', ($timeframe === 'all' || $timeframe === 'today') ? 'today' : $timeframe)) ?>"><?= $notRecvVal ?></a>
                        </td>
                        <td class="pm-num-cell">
                            <a href="<?= $e($hrCallUrl($srcQuery, 'Interview Interested')) ?>"><?= $interestedVal ?></a>
                        </td>
                        <td class="pm-num-cell">
                            <a href="<?= $e($hrCallUrl($srcQuery, 'Not Interested')) ?>"><?= $notInterestedVal ?></a>
                        </td>
                        <td class="pm-num-cell">
                            <a href="<?= $e($hrCallUrl($srcQuery, 'Wrong Number')) ?>"><?= $wrongNumVal ?></a>
                        </td>
                        <td class="pm-num-cell">
                            <a href="<?= $e($hrIvUrl(['stage' => 'Pending Scheduling'])) ?>"><?= $oldFollowupVal ?></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php
                $totData = $timeframe === 'today' ? (int) ($sourceTotals['leads_today'] ?? 0) : (int) ($sourceTotals['leads_total'] ?? 0);
                $totCallsToday = (int) ($sourceTotals['calls_today'] ?? 0);
                $totCallsAll = (int) ($sourceTotals['calls_total'] ?? 0);
                $totRecv = (int) ($sourceTotals['call_received'] ?? 0);
                $totNotRecv = ($timeframe === 'all' || $timeframe === 'today')
                    ? (int) ($sourceTotals['today_not_received'] ?? 0)
                    : (int) ($sourceTotals['not_received'] ?? 0);
                ?>
                <tr class="pm-total-row">
                    <th class="pm-row-label" scope="row"><a href="<?= $e($hrCallUrl('')) ?>">TOTAL HR CALLING</a></th>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('')) ?>"><?= $totData ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', '', 'today')) ?>"><?= $totCallsToday ?>/<?= $totCallsAll ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', 'Call Received')) ?>"><?= $totCallsAll ?>/<?= $totRecv ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', 'Not Received', ($timeframe === 'all' || $timeframe === 'today') ? 'today' : $timeframe)) ?>"><?= $totNotRecv ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', 'Interview Interested')) ?>"><?= (int) ($sourceTotals['interested_people'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', 'Not Interested')) ?>"><?= (int) ($sourceTotals['not_interested'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrCallUrl('', 'Wrong Number')) ?>"><?= (int) ($sourceTotals['wrong_number'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Pending Scheduling'])) ?>"><?= (int) ($sourceTotals['old_data_followup'] ?? 0) ?></a></td>
                </tr>

                <tr class="pm-spacer-row" aria-hidden="true">
                    <td colspan="10"></td>
                </tr>

                <tr class="pm-iv-head-row">
                    <th class="pm-corner-col" scope="col">Pipeline</th>
                    <th class="pm-th pm-h-rose" scope="col">TOTAL INTERESTED INTERVIEW CANDIDATE</th>
                    <th class="pm-th pm-h-cyan" scope="col">CALL RECEIVED</th>
                    <th class="pm-th pm-h-yellow" scope="col">TODAY CALL NOT RECEIVED</th>
                    <th class="pm-th pm-h-blue-strong" scope="col">TODAY TOTAL INTERVIEW</th>
                    <th class="pm-th pm-h-gold" scope="col">TODAY FINAL CONFIRMATION INTERVIEW</th>
                    <th class="pm-th pm-h-lime" scope="col">TODAY INTERVIEW DONE</th>
                    <th class="pm-th pm-h-pink" scope="col">CANCEL INTERVIEW</th>
                    <th class="pm-th pm-h-yellow" scope="col">OLD PENDING INTERVIEW</th>
                    <th class="pm-th pm-h-cyan" scope="col">NEXT FOLLOWUP INTERVIEW</th>
                </tr>
                <tr class="pm-data-row pm-iv-data-row">
                    <th class="pm-row-label" scope="row"><a href="/department?name=HR+Interview">INTERVIEW</a></th>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl()) ?>"><?= (int) ($iv['interested_candidates'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['call_filter' => 'received'])) ?>"><?= (int) ($iv['call_received'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['call_filter' => 'today_not_received'])) ?>"><?= (int) ($iv['today_call_not_received'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['scheduled_date' => $todayIst])) ?>"><?= (int) ($iv['today_total'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Today Final Confirmed'])) ?>"><?= (int) ($iv['today_confirmed'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Today Interview Done'])) ?>"><?= (int) ($iv['today_completed'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Cancelled'])) ?>"><?= (int) ($iv['cancelled'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Old Pending'])) ?>"><?= (int) ($iv['old_pending'] ?? 0) ?></a></td>
                    <td class="pm-num-cell"><a href="<?= $e($hrIvUrl(['stage' => 'Next Followup'])) ?>"><?= (int) ($iv['next_followup'] ?? 0) ?></a></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<section class="pm-section-block" aria-label="All Departments Performance Matrix">
    <div class="pm-section-head">
        <div>
            <h2>All Departments Performance</h2>
            <p class="la-subtitle">Department-wise data, calls, and outcome counts across all active teams (IST).</p>
        </div>
    </div>
    <div class="pm-sheet-card">
        <div class="pm-sheet-scroll" tabindex="0" role="region" aria-label="All departments performance sheet">
            <table class="pm-sheet-table pm-sheet-table-wide">
                <thead>
                    <tr>
                        <th class="pm-corner-col" scope="col">Department</th>
                        <th class="pm-th pm-h-blue" scope="col">TOTAL DATA</th>
                        <th class="pm-th pm-h-rose" scope="col">ADDED TODAY</th>
                        <th class="pm-th pm-h-amber" scope="col">PENDING CALL</th>
                        <th class="pm-th pm-h-green" scope="col">TOTAL CALL</th>
                        <th class="pm-th pm-h-cyan" scope="col">CALL RECEIVED</th>
                        <th class="pm-th pm-h-yellow" scope="col">NOT RECEIVED</th>
                        <th class="pm-th pm-h-red" scope="col">CALL FAILED</th>
                        <th class="pm-th pm-h-lime" scope="col">INTERESTED</th>
                        <th class="pm-th pm-h-indigo" scope="col">NOT INTERESTED</th>
                        <th class="pm-th pm-h-magenta" scope="col">WRONG NUMBER</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($deptOverview as $dRow):
                        $dName = (string) ($dRow['name'] ?? '');
                        $dData = $timeframe === 'today' ? (int) ($dRow['added_today'] ?? 0) : (int) ($dRow['total_contacts'] ?? 0);
                        $dCallsToday = (int) ($dRow['calls_today'] ?? 0);
                        $dCallsAll = (int) ($dRow['calls_total'] ?? 0);
                        $dRecv = (int) ($dRow['call_received'] ?? 0);
                        $dNotRecv = ($timeframe === 'all' || $timeframe === 'today')
                            ? (int) ($dRow['today_not_received'] ?? 0)
                            : (int) ($dRow['not_received'] ?? 0);
                        ?>
                        <tr class="pm-data-row">
                            <th class="pm-row-label" scope="row">
                                <a href="<?= $e($deptUrl($dName)) ?>"><?= $e($dName) ?></a>
                            </th>
                            <td class="pm-num-cell" title="Today added: <?= (int) ($dRow['added_today'] ?? 0) ?> · Contacts in period: <?= (int) ($dRow['total_contacts'] ?? 0) ?>">
                                <a href="<?= $e($deptUrl($dName)) ?>"><?= $dData ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, '', 'today')) ?>"><?= (int) ($dRow['added_today'] ?? 0) ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, 'Pending Call')) ?>"><?= (int) ($dRow['pending_calls'] ?? 0) ?></a>
                            </td>
                            <td class="pm-num-cell" title="Today calls: <?= $dCallsToday ?> / Period calls: <?= $dCallsAll ?>">
                                <a href="<?= $e($deptUrl($dName, '', 'today', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= $dCallsToday ?>/<?= $dCallsAll ?></a>
                            </td>
                            <td class="pm-num-cell" title="Calls: <?= $dCallsAll ?> / Received: <?= $dRecv ?>">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Call Received' : '', '', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= $dCallsAll ?>/<?= $dRecv ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Not Received' : '', ($timeframe === 'all' || $timeframe === 'today') ? 'today' : $timeframe, $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= $dNotRecv ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Call Failed' : '', '', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= (int) ($dRow['call_failed'] ?? 0) ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Interview Interested' : '', '', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= (int) ($dRow['interested'] ?? 0) ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Not Interested' : '', '', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= (int) ($dRow['not_interested'] ?? 0) ?></a>
                            </td>
                            <td class="pm-num-cell">
                                <a href="<?= $e($deptUrl($dName, $dName === 'HR Calling' ? 'Wrong Number' : '', '', $dName === 'HR Calling' ? '' : 'calls')) ?>"><?= (int) ($dRow['wrong_number'] ?? 0) ?></a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php
                    $dtData = $timeframe === 'today' ? (int) ($deptTotals['added_today'] ?? 0) : (int) ($deptTotals['total_contacts'] ?? 0);
                    $dtCallsToday = (int) ($deptTotals['calls_today'] ?? 0);
                    $dtCallsAll = (int) ($deptTotals['calls_total'] ?? 0);
                    $dtRecv = (int) ($deptTotals['call_received'] ?? 0);
                    $dtNotRecv = ($timeframe === 'all' || $timeframe === 'today')
                        ? (int) ($deptTotals['today_not_received'] ?? 0)
                        : (int) ($deptTotals['not_received'] ?? 0);
                    ?>
                    <tr class="pm-total-row">
                        <th class="pm-row-label" scope="row"><a href="/performance">TOTAL ALL DEPARTMENTS</a></th>
                        <td class="pm-num-cell"><a href="/performance"><?= $dtData ?></a></td>
                        <td class="pm-num-cell"><a href="/performance?timeframe=today"><?= (int) ($deptTotals['added_today'] ?? 0) ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= (int) ($deptTotals['pending_calls'] ?? 0) ?></a></td>
                        <td class="pm-num-cell"><a href="/performance?timeframe=today"><?= $dtCallsToday ?>/<?= $dtCallsAll ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= $dtCallsAll ?>/<?= $dtRecv ?></a></td>
                        <td class="pm-num-cell"><a href="/performance?timeframe=<?= ($timeframe === 'all' || $timeframe === 'today') ? 'today' : $e($timeframe) ?>"><?= $dtNotRecv ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= (int) ($deptTotals['call_failed'] ?? 0) ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= (int) ($deptTotals['interested'] ?? 0) ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= (int) ($deptTotals['not_interested'] ?? 0) ?></a></td>
                        <td class="pm-num-cell"><a href="/performance"><?= (int) ($deptTotals['wrong_number'] ?? 0) ?></a></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</section>
