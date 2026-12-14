<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$callMatrix = $data['call_matrix'];
$totalsCall = $data['totals_call'];
$ivMatrix = $data['interview_matrix'];
$dailyTrend = $data['daily_trend'] ?? [];
$deptOverview = $data['department_overview'] ?? [];
$recentCampaigns = $data['recent_campaigns'] ?? [];
$todayCalls = (int) ($data['today_calls'] ?? 0);
$yesterdayCalls = (int) ($data['yesterday_calls'] ?? 0);
$activeCampaignsCount = (int) ($data['active_campaigns_count'] ?? 0);
$queuedJobsCount = (int) ($data['queued_jobs_count'] ?? 0);
$todayIst = \LeadOps\Core\Clock::istTodayDate();

$timeframe = (string) $data['timeframe'];
$tfLabel = match ($timeframe) {
    'today' => 'Today (IST)',
    'yesterday' => 'Yesterday (IST)',
    '7d' => 'Last 7 Days (IST)',
    '30d' => 'Last 30 Days (IST)',
    default => 'All Time',
};
$answeredTotal = (int) $totalsCall['call_received'];
$ansConv = $answeredTotal > 0 ? round(($totalsCall['interview_interested'] / $answeredTotal) * 100, 1) : 0;
$dialConv = $totalsCall['total_calls'] > 0 ? round(($totalsCall['interview_interested'] / $totalsCall['total_calls']) * 100, 1) : 0;
$attemptsPerHundred = $totalsCall['total_data'] > 0 ? (int) round(($totalsCall['total_calls'] / $totalsCall['total_data']) * 100) : 0;

// Compute SVG donut chart segments for Call Outcomes
$otherAnswered = max(0, (int) $totalsCall['call_received'] - (int) $totalsCall['interview_interested'] - (int) $totalsCall['not_interested']);
$otherFailed = (int) $totalsCall['call_failed'];
$otherCalls = max(0, (int) $totalsCall['total_calls'] - (int) $totalsCall['call_received'] - (int) $totalsCall['not_received'] - $otherFailed - (int) $totalsCall['wrong_number']);
$outcomeSegments = [
    ['label' => 'Interview Interested', 'value' => (int) $totalsCall['interview_interested'], 'cls' => 'chart-fill-success', 'href' => '/department?name=HR+Calling&stage=Interview+Interested'],
    ['label' => 'Other received', 'value' => $otherAnswered, 'cls' => 'chart-fill-primary', 'href' => '/department?name=HR+Calling&stage=Call+Received'],
    ['label' => 'Not Received', 'value' => (int) $totalsCall['not_received'], 'cls' => 'chart-fill-warning', 'href' => '/department?name=HR+Calling&stage=Not+Received'],
    ['label' => 'Other failed', 'value' => $otherFailed, 'cls' => 'chart-fill-danger', 'href' => '/department?name=HR+Calling&stage=Call+Failed'],
    ['label' => 'Not Interested', 'value' => (int) $totalsCall['not_interested'], 'cls' => 'chart-fill-slate', 'href' => '/department?name=HR+Calling&stage=Not+Interested'],
    ['label' => 'Wrong Number', 'value' => (int) $totalsCall['wrong_number'], 'cls' => 'chart-fill-muted', 'href' => '/department?name=HR+Calling&stage=Wrong+Number'],
    ['label' => 'Other / in progress', 'value' => $otherCalls, 'cls' => 'chart-fill-info', 'href' => '/department?name=HR+Calling'],
];
$outcomeTotal = max(1, (int) $totalsCall['total_calls']);
$circumference = 2 * M_PI * 52; // r=52 -> ~326.73
$offsetAccum = 0.0;

// Max values for 7-day trend SVG bars
$maxTrendVal = 1;
foreach ($dailyTrend as $dt) {
    $maxTrendVal = max($maxTrendVal, (int) $dt['leads'], (int) $dt['calls']);
}

// Max value for Source comparison bars
$maxSourceVal = 1;
foreach ($callMatrix as $row) {
    $maxSourceVal = max($maxSourceVal, (int) $row['total_data'], (int) $row['total_calls']);
}

// Interview funnel max
$ivFunnelMax = max(1, (int) $totalsCall['interview_interested'], (int) $ivMatrix['total_interview']);
$ivFunnelSteps = [
    ['label' => 'Interview Interested', 'value' => (int) $totalsCall['interview_interested'], 'cls' => 'bar-info', 'href' => '/department?name=HR+Calling&stage=Interview+Interested'],
    ['label' => 'Total in HR Interview', 'value' => (int) $ivMatrix['total_interview'], 'cls' => 'bar-primary', 'href' => '/department?name=HR+Interview'],
    ['label' => 'Today Total', 'value' => (int) $ivMatrix['today_total'], 'cls' => 'bar-warning', 'href' => '/department?' . http_build_query(['name' => 'HR Interview', 'stage' => 'Scheduled', 'scheduled_date' => $todayIst])],
    ['label' => 'Today Final Confirmed', 'value' => (int) $ivMatrix['today_confirmed'], 'cls' => 'bar-success', 'href' => '/department?' . http_build_query(['name' => 'HR Interview', 'stage' => 'Today Final Confirmed', 'scheduled_date' => $todayIst])],
    ['label' => 'Next Follow-Up', 'value' => (int) $ivMatrix['next_followup'], 'cls' => 'bar-slate', 'href' => '/department?name=HR+Interview&stage=Next+Followup'],
    ['label' => 'Cancelled / Old Pending', 'value' => (int) $ivMatrix['cancelled'] + (int) $ivMatrix['old_pending'], 'cls' => 'bar-danger', 'href' => '/department?name=HR+Interview&stage=Old+Pending'],
];
?>
<div class="tabs" role="navigation" aria-label="Timeframe filter">
    <?php foreach (['all' => 'All Time', 'today' => 'Today (IST)', 'yesterday' => 'Yesterday (IST)', '7d' => 'Last 7 Days', '30d' => 'Last 30 Days'] as $key => $label): ?>
        <a href="?timeframe=<?= $e($key) ?>" class="tab-link <?= $timeframe === $key ? 'active' : '' ?>"><?= $e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="kpi-grid kpi-grid-dense">
    <a href="/department?name=HR+Calling" class="kpi-card kpi-accent-primary">
        <span class="kpi-label">Total Leads (<?= $e($tfLabel) ?>)</span>
        <div class="kpi-value"><?= (int) $totalsCall['total_data'] ?></div>
        <div class="kpi-meta"><?= $attemptsPerHundred ?> call attempts per 100 leads</div>
    </a>
    <a href="/department?name=HR+Calling&amp;date_preset=today" class="kpi-card kpi-accent-info">
        <span class="kpi-label">Calls Today / Yesterday</span>
        <div class="kpi-value"><?= $todayCalls ?> <span class="kpi-subval">/ <?= $yesterdayCalls ?></span></div>
        <div class="kpi-meta">IST outbound volume</div>
    </a>
    <a href="/department?name=HR+Calling&amp;stage=Pending+Call" class="kpi-card kpi-accent-warning">
        <span class="kpi-label">Pending Call</span>
        <div class="kpi-value"><?= (int) $totalsCall['pending_call'] ?></div>
        <div class="kpi-meta">Ready for bulk dialing</div>
    </a>
    <a href="/department?name=HR+Calling&amp;stage=Call+Failed" class="kpi-card kpi-accent-danger">
        <span class="kpi-label">Call Failed</span>
        <div class="kpi-value"><?= (int) $totalsCall['call_failed'] ?></div>
        <div class="kpi-meta">Click to inspect &amp; retry</div>
    </a>
    <a href="/department?name=HR+Calling&amp;stage=Interview+Interested" class="kpi-card kpi-accent-success">
        <span class="kpi-label">Interview Interested</span>
        <div class="kpi-value"><?= (int) $totalsCall['interview_interested'] ?></div>
        <div class="kpi-meta"><?= $ansConv ?>% of answered calls</div>
    </a>
    <a href="/department?name=HR+Interview&amp;stage=Today+Final+Confirmed" class="kpi-card kpi-accent-success">
        <span class="kpi-label">Final Confirmed</span>
        <div class="kpi-value"><?= (int) $ivMatrix['today_confirmed'] ?></div>
        <div class="kpi-meta">Out of <?= (int) $ivMatrix['total_interview'] ?> in HR Interview</div>
    </a>
    <div class="kpi-card kpi-accent-primary">
        <span class="kpi-label">Bulk Calling Queue</span>
        <div class="kpi-value"><?= $activeCampaignsCount ?> <span class="kpi-subval">active · <?= $queuedJobsCount ?> queued</span></div>
        <div class="kpi-meta">Manage campaigns below</div>
    </div>
</div>

<!-- Visual Analytics Charts Grid -->
<div class="charts-grid">
    <section class="software-card chart-card">
        <div class="card-header-clean">
            <h2 class="card-title-clean">Call Outcome Distribution</h2>
            <span class="text-muted"><?= (int) $totalsCall['total_calls'] ?> saved calls</span>
        </div>
        <div class="donut-layout">
            <svg class="donut-svg" viewBox="0 0 140 140" role="img" aria-label="Call outcome distribution donut chart">
                <circle class="donut-track" cx="70" cy="70" r="52" />
                <?php if ((int) $totalsCall['total_calls'] > 0): ?>
                    <?php foreach ($outcomeSegments as $seg):
                        if ($seg['value'] <= 0) {
                            continue;
                        }
                        $dashLen = ($seg['value'] / $outcomeTotal) * $circumference;
                        $dashArray = number_format($dashLen, 2, '.', '') . ' ' . number_format($circumference, 2, '.', '');
                        $dashOffset = number_format(-$offsetAccum, 2, '.', '');
                        $offsetAccum += $dashLen;
                        ?>
                        <circle
                            class="donut-seg <?= $e($seg['cls']) ?>"
                            cx="70"
                            cy="70"
                            r="52"
                            stroke-dasharray="<?= $dashArray ?>"
                            stroke-dashoffset="<?= $dashOffset ?>"
                        />
                    <?php endforeach; ?>
                <?php endif; ?>
                <text x="70" y="66" text-anchor="middle" class="donut-center-val"><?= (int) $totalsCall['total_calls'] ?></text>
                <text x="70" y="83" text-anchor="middle" class="donut-center-lbl">Calls</text>
            </svg>
            <ul class="chart-legend">
                <?php foreach ($outcomeSegments as $seg): ?>
                    <li>
                        <a href="<?= $e($seg['href']) ?>" class="legend-link">
                            <span class="legend-dot <?= $e($seg['cls']) ?>"></span>
                            <span class="legend-name"><?= $e($seg['label']) ?></span>
                            <strong class="legend-val"><?= $seg['value'] ?></strong>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    </section>

    <section class="software-card chart-card">
        <div class="card-header-clean">
            <h2 class="card-title-clean">7-Day Leads vs Outbound Calls (IST)</h2>
            <span class="text-muted">Daily volume</span>
        </div>
        <div class="trend-chart" role="img" aria-label="7 day leads and calls bar chart">
            <?php foreach ($dailyTrend as $dt):
                $leadH = (int) round(((int) $dt['leads'] / $maxTrendVal) * 110);
                $callH = (int) round(((int) $dt['calls'] / $maxTrendVal) * 110);
                ?>
                <div class="trend-col">
                    <div class="trend-bars">
                        <svg viewBox="0 0 28 120" class="trend-svg" aria-hidden="true">
                            <rect x="2" y="<?= 118 - $leadH ?>" width="10" height="<?= max(2, $leadH) ?>" rx="3" class="bar-svg-info" />
                            <rect x="15" y="<?= 118 - $callH ?>" width="10" height="<?= max(2, $callH) ?>" rx="3" class="bar-svg-primary" />
                        </svg>
                    </div>
                    <div class="trend-nums">
                        <span class="text-info-num"><?= (int) $dt['leads'] ?></span>/<span class="text-primary-num"><?= (int) $dt['calls'] ?></span>
                    </div>
                    <div class="trend-label"><?= $e((string) $dt['label']) ?></div>
                </div>
            <?php endforeach; ?>
        </div>
        <div class="chart-inline-legend">
            <span><i class="legend-dot chart-fill-info"></i> Leads Added</span>
            <span><i class="legend-dot chart-fill-primary"></i> Outbound Calls</span>
        </div>
    </section>

    <section class="software-card chart-card">
        <div class="card-header-clean">
            <h2 class="card-title-clean">Source Channel Performance</h2>
            <span class="text-muted">Leads · Calls · Interested</span>
        </div>
        <div class="hbar-list">
            <?php foreach ($callMatrix as $src => $row):
                $wTot = (int) round(((int) $row['total_data'] / $maxSourceVal) * 100);
                $wCall = (int) round(((int) $row['total_calls'] / $maxSourceVal) * 100);
                $wInt = (int) round(((int) $row['interview_interested'] / $maxSourceVal) * 100);
                ?>
                <a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>" class="hbar-item">
                    <div class="hbar-head">
                        <strong><?= $e($src) ?></strong>
                        <span class="mono"><?= (int) $row['total_data'] ?> total · <?= (int) $row['total_calls'] ?> calls · <?= (int) $row['interview_interested'] ?> interested</span>
                    </div>
                    <svg viewBox="0 0 200 18" class="hbar-svg" preserveAspectRatio="none" aria-hidden="true">
                        <rect x="0" y="0" width="200" height="5" rx="2.5" class="bar-svg-track" />
                        <rect x="0" y="0" width="<?= max(0, $wTot * 2) ?>" height="5" rx="2.5" class="bar-svg-info" />
                        <rect x="0" y="6.5" width="200" height="5" rx="2.5" class="bar-svg-track" />
                        <rect x="0" y="6.5" width="<?= max(0, $wCall * 2) ?>" height="5" rx="2.5" class="bar-svg-primary" />
                        <rect x="0" y="13" width="200" height="5" rx="2.5" class="bar-svg-track" />
                        <rect x="0" y="13" width="<?= max(0, $wInt * 2) ?>" height="5" rx="2.5" class="bar-svg-success" />
                    </svg>
                </a>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="software-card chart-card">
        <div class="card-header-clean">
            <h2 class="card-title-clean">HR Calling → HR Interview Funnel</h2>
            <a href="/department?name=HR+Interview" class="btn btn-secondary btn-sm">Open HR Interview</a>
        </div>
        <div class="hbar-list">
            <?php foreach ($ivFunnelSteps as $step):
                $pct = (int) round(($step['value'] / $ivFunnelMax) * 100);
                ?>
                <a href="<?= $e($step['href']) ?>" class="hbar-item">
                    <div class="hbar-head">
                        <span><?= $e($step['label']) ?></span>
                        <strong><?= $step['value'] ?></strong>
                    </div>
                    <svg viewBox="0 0 200 8" class="hbar-svg-sm" preserveAspectRatio="none" aria-hidden="true">
                        <rect x="0" y="0" width="200" height="8" rx="4" class="bar-svg-track" />
                        <rect x="0" y="0" width="<?= max(0, $pct * 2) ?>" height="8" rx="4" class="<?= $e(str_replace('bar-', 'bar-svg-', $step['cls'])) ?>" />
                    </svg>
                </a>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Section 1: AI Call Performance Report Matrix (<?= $e($tfLabel) ?>)</h2>
        <a href="/department?name=HR+Calling" class="btn btn-secondary btn-sm">Open HR Calling Lead Analysis</a>
    </div>
    <div tabindex="0" role="region" aria-labelledby="matrix1Caption" class="table-wrapper">
        <table class="matrix-table">
            <caption id="matrix1Caption" class="visually-hidden">Call performance by lead source</caption>
            <thead>
                <tr>
                    <th class="th-src">Source Channel</th>
                    <th class="th-data">Total Data</th>
                    <th class="th-call">Total Calls</th>
                    <th class="th-notrec">Not Received</th>
                    <th class="th-callrec">Call Received</th>
                    <th class="th-wrong">Call Failed</th>
                    <th class="th-wrong">Wrong Number</th>
                    <th class="th-intint">Interview Interested</th>
                    <th class="th-notint">Not Interested</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($callMatrix as $src => $row): ?>
                    <tr>
                        <th class="row-label"><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>"><?= $e($src) ?></a></th>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>"><?= (int) $row['total_data'] ?></a></td>
                        <td><?= (int) $row['total_calls'] ?></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Not+Received"><?= (int) $row['not_received'] ?></a></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Call+Received"><?= (int) $row['call_received'] ?></a></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Call+Failed"><?= (int) $row['call_failed'] ?></a></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Wrong+Number"><?= (int) $row['wrong_number'] ?></a></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Interview+Interested"><?= (int) $row['interview_interested'] ?></a></td>
                        <td><a href="/department?name=HR+Calling&amp;source=<?= rawurlencode($src) ?>&amp;stage=Not+Interested"><?= (int) $row['not_interested'] ?></a></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <th class="row-label">TOTAL SUMMARY</th>
                    <td><?= $totalsCall['total_data'] ?></td>
                    <td><?= $totalsCall['total_calls'] ?></td>
                    <td><?= $totalsCall['not_received'] ?></td>
                    <td><?= $totalsCall['call_received'] ?></td>
                    <td><?= $totalsCall['call_failed'] ?></td>
                    <td><?= $totalsCall['wrong_number'] ?></td>
                    <td><?= $totalsCall['interview_interested'] ?></td>
                    <td><?= $totalsCall['not_interested'] ?></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Section 2: HR Interview Pipeline Matrix</h2>
        <a href="/department?name=HR+Interview" class="btn btn-secondary btn-sm">Open HR Interview Workspace</a>
    </div>
    <div tabindex="0" role="region" aria-labelledby="matrix2Caption" class="table-wrapper">
        <table class="matrix-table">
            <caption id="matrix2Caption" class="visually-hidden">Interview pipeline stage summary</caption>
            <thead>
                <tr>
                    <th class="th-src">Pipeline</th>
                    <th class="th-itot">Total Interviews</th>
                    <th class="th-itoday">Today Total</th>
                    <th class="th-iconf">Today Final Confirmed</th>
                    <th class="th-icanc">Cancelled</th>
                    <th class="th-ipend">Old Pending</th>
                    <th class="th-ifoll">Next Follow-Up</th>
                </tr>
            </thead>
            <tbody>
                <tr>
                    <th class="row-label">HR INTERVIEW</th>
                    <td><a href="/department?name=HR+Interview"><?= $ivMatrix['total_interview'] ?></a></td>
                    <td><a href="<?= $e('/department?' . http_build_query(['name' => 'HR Interview', 'stage' => 'Scheduled', 'scheduled_date' => $todayIst])) ?>"><?= $ivMatrix['today_total'] ?></a></td>
                    <td><a href="/department?name=HR+Interview&amp;stage=Today+Final+Confirmed"><?= $ivMatrix['today_confirmed'] ?></a></td>
                    <td><a href="/department?name=HR+Interview&amp;stage=Cancelled"><?= $ivMatrix['cancelled'] ?></a></td>
                    <td><a href="/department?name=HR+Interview&amp;stage=Old+Pending"><?= $ivMatrix['old_pending'] ?></a></td>
                    <td><a href="/department?name=HR+Interview&amp;stage=Next+Followup"><?= $ivMatrix['next_followup'] ?></a></td>
                </tr>
            </tbody>
        </table>
    </div>
</section>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Section 3: Bulk Calling &amp; Active Campaigns Monitor</h2>
        <a href="/department?name=HR+Calling" class="btn btn-primary btn-sm">Start New Bulk Call</a>
    </div>
    <div tabindex="0" role="region" aria-labelledby="matrix3Caption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="matrix3Caption" class="visually-hidden">Bulk calling campaigns</caption>
            <thead>
                <tr>
                    <th>Campaign</th>
                    <th>Department</th>
                    <th>Status</th>
                    <th>Targets</th>
                    <th>Dialed / Queued / Failed</th>
                    <th>Concurrency</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentCampaigns === []): ?>
                    <tr><td colspan="7">No bulk calling campaigns yet. Open any department (e.g. HR Calling) and click <strong>Call</strong> to start.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentCampaigns as $camp):
                        $st = strtolower((string) $camp['status']);
                        $badgeCls = match ($st) {
                            'active' => 'badge-success',
                            'paused' => 'badge-warning',
                            'scheduled' => 'badge-info',
                            'completed' => 'badge-info',
                            default => 'badge-neutral',
                        };
                        ?>
                        <tr>
                            <td data-label="Campaign"><strong><?= $e((string) $camp['name']) ?></strong></td>
                            <td data-label="Department"><?= $e((string) $camp['department_name']) ?></td>
                            <td data-label="Status"><span class="badge <?= $badgeCls ?>"><?= $e(ucfirst($st)) ?></span></td>
                            <td data-label="Targets"><?= (int) $camp['total_targets'] ?></td>
                            <td data-label="Progress" class="mono"><?= (int) $camp['done_jobs'] ?> sent · <?= (int) $camp['queued_jobs'] ?> queued · <?= (int) $camp['failed_jobs'] ?> failed</td>
                            <td data-label="Concurrency"><?= (int) $camp['concurrency'] ?>x</td>
                            <td data-label="Actions">
                                <div class="inline-form">
                                    <?php if (in_array($st, ['active', 'paused', 'scheduled'], true)): ?>
                                        <form method="POST" action="/campaigns/toggle" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="department" value="<?= $e((string) $camp['department_name']) ?>">
                                            <input type="hidden" name="campaign_id" value="<?= (int) $camp['id'] ?>">
                                            <input type="hidden" name="redirect_to" value="/">
                                            <button type="submit" class="btn <?= $st === 'paused' ? 'btn-primary' : 'btn-warning' ?> btn-sm"><?= $st === 'paused' ? 'Resume' : 'Pause' ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <a href="/department?name=<?= rawurlencode((string) $camp['department_name']) ?>" class="btn btn-secondary btn-sm">Open Dept</a>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Section 4: All Departments Live Breakdown</h2>
        <span class="text-muted">Click any department to open its workspace</span>
    </div>
    <div tabindex="0" role="region" aria-labelledby="matrix4Caption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="matrix4Caption" class="visually-hidden">All departments breakdown</caption>
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Total Leads</th>
                    <th>Added Today</th>
                    <th>Pending Call</th>
                    <th>Call Received</th>
                    <th>Call Failed</th>
                    <th>Interested</th>
                    <th>Open</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($deptOverview as $dRow): ?>
                    <tr>
                        <td data-label="Department"><strong><?= $e((string) $dRow['name']) ?></strong></td>
                        <td data-label="Total"><?= (int) $dRow['total_contacts'] ?></td>
                        <td data-label="Today"><?= (int) $dRow['added_today'] ?></td>
                        <td data-label="Pending"><?= (int) $dRow['pending_calls'] ?></td>
                        <td data-label="Received"><?= (int) $dRow['call_received'] ?></td>
                        <td data-label="Failed"><?= (int) ($dRow['call_failed'] ?? 0) ?></td>
                        <td data-label="Interested"><?= (int) $dRow['interested'] ?></td>
                        <td data-label="Open">
                            <a href="/department?name=<?= rawurlencode((string) $dRow['name']) ?>" class="btn btn-secondary btn-sm">Open Workspace</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="flex-between mt-12 text-muted">
        <span>Conversion: <strong><?= $ansConv ?>%</strong> of answered calls (<?= $dialConv ?>% of dialed calls).</span>
        <span>Database Driver: <?= $e(strtoupper((string) ($dbDriver ?? 'mysql'))) ?> (UTC Storage / IST Display)</span>
    </div>
</section>

<?php
$recentCalls = $recentCalls ?? [];
$syncReturnTo = '/';
$recentCallsTitle = 'Section 5: Recent Vozon Calls & Audio Recordings';
require __DIR__ . '/../departments/_recent_calls.php';
?>

<?php require __DIR__ . '/../departments/_transcript_modal.php'; ?>
