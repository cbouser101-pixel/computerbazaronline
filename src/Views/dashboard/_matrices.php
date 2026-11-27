<?php
declare(strict_types=1);

use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$callMatrix = $data['call_matrix'];
$totalsCall = $data['totals_call'];
$ivMatrix = $data['interview_matrix'];
$timeframe = (string) $data['timeframe'];
$tfLabel = match ($timeframe) {
    'today' => 'Today (IST)',
    '7d' => 'Last 7 Days (IST)',
    '30d' => 'Last 30 Days (IST)',
    default => 'All Time',
};
$answeredTotal = $totalsCall['call_received'] + $totalsCall['interview_interested'] + $totalsCall['not_interested'];
$ansConv = $answeredTotal > 0 ? round(($totalsCall['interview_interested'] / $answeredTotal) * 100, 1) : 0;
$dialConv = $totalsCall['total_calls'] > 0 ? round(($totalsCall['interview_interested'] / $totalsCall['total_calls']) * 100, 1) : 0;
?>
<div class="tabs" role="navigation" aria-label="Timeframe filter">
    <?php foreach (['all' => 'All Time', 'today' => 'Today (IST)', '7d' => 'Last 7 Days', '30d' => 'Last 30 Days'] as $key => $label): ?>
        <a href="?timeframe=<?= $e($key) ?>" class="tab-link <?= $timeframe === $key ? 'active' : '' ?>"><?= $e($label) ?></a>
    <?php endforeach; ?>
</div>

<div class="kpi-grid">
    <div class="kpi-card">
        <span class="kpi-label">Total Leads (<?= $e($tfLabel) ?>)</span>
        <div class="kpi-value"><?= $totalsCall['total_data'] ?></div>
        <div class="kpi-meta">Across all 3 source channels</div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Calls Processed</span>
        <div class="kpi-value"><?= $totalsCall['total_calls'] ?></div>
        <div class="kpi-meta">Dial coverage: <?= $totalsCall['total_data'] > 0 ? round(($totalsCall['total_calls'] / $totalsCall['total_data']) * 100) : 0 ?>%</div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Interview Interested</span>
        <div class="kpi-value"><?= $totalsCall['interview_interested'] ?></div>
        <div class="kpi-meta">Qualified for HR Interview</div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Final Confirmed</span>
        <div class="kpi-value"><?= $ivMatrix['today_confirmed'] ?></div>
        <div class="kpi-meta">Confirmed interview slots</div>
    </div>
</div>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Section 1: AI Call Performance Report Matrix (<?= $e($tfLabel) ?>)</h2>
        <span class="text-muted">Canonical Channels: Job FB Data · WorkIndia Data · Other Data</span>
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
                    <th class="th-wrong">Wrong Number</th>
                    <th class="th-intint">Interview Interested</th>
                    <th class="th-notint">Not Interested</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($callMatrix as $src => $row): ?>
                    <tr>
                        <th class="row-label"><?= $e($src) ?></th>
                        <td><?= (int) $row['total_data'] ?></td>
                        <td><?= (int) $row['total_calls'] ?></td>
                        <td><?= (int) $row['not_received'] ?></td>
                        <td><?= (int) $row['call_received'] ?></td>
                        <td><?= (int) $row['wrong_number'] ?></td>
                        <td><?= (int) $row['interview_interested'] ?></td>
                        <td><?= (int) $row['not_interested'] ?></td>
                    </tr>
                <?php endforeach; ?>
                <tr class="total-row">
                    <th class="row-label">TOTAL SUMMARY</th>
                    <td><?= $totalsCall['total_data'] ?></td>
                    <td><?= $totalsCall['total_calls'] ?></td>
                    <td><?= $totalsCall['not_received'] ?></td>
                    <td><?= $totalsCall['call_received'] ?></td>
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
        <h2 class="card-title-clean">Section 2: Candidate Interview Pipeline Matrix</h2>
        <a href="/interviews" class="btn btn-secondary btn-sm">Manage Interview Schedule</a>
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
                    <th class="row-label">INTERVIEW</th>
                    <td><a href="/interviews"><?= $ivMatrix['total_interview'] ?></a></td>
                    <td><a href="/interviews?stage=Today+Total"><?= $ivMatrix['today_total'] ?></a></td>
                    <td><a href="/interviews?stage=Today+Final+Confirmed"><?= $ivMatrix['today_confirmed'] ?></a></td>
                    <td><a href="/interviews?stage=Cancelled"><?= $ivMatrix['cancelled'] ?></a></td>
                    <td><a href="/interviews?stage=Old+Pending"><?= $ivMatrix['old_pending'] ?></a></td>
                    <td><a href="/interviews?stage=Next+Followup"><?= $ivMatrix['next_followup'] ?></a></td>
                </tr>
            </tbody>
        </table>
    </div>
    <div class="flex-between mt-12 text-muted">
        <span>Conversion: <strong><?= $ansConv ?>%</strong> of answered calls (<?= $dialConv ?>% of dialed calls).</span>
        <span>Database Driver: <?= $e(strtoupper((string) ($dbDriver ?? 'mysql'))) ?> (UTC Storage / IST Display)</span>
    </div>
</section>
