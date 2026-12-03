<?php
declare(strict_types=1);

use LeadOps\Security\Sanitizer;

$escape = static fn (string $value): string => Sanitizer::e($value);
$report = $data['performance_report'];
$totals = $report['totals'];
$timeframe = $report['timeframe'];
$trend = $data['daily_trend'] ?? [];
$trendMax = 1;
$sourceNames = [];
foreach ($report['departments'] as $department) {
    foreach (array_keys($department['sources']) as $sourceName) {
        if ($sourceName !== 'Unattributed') { $sourceNames[$sourceName] = true; }
    }
}
foreach ($trend as $day) {
    $trendMax = max($trendMax, (int) $day['leads'], (int) $day['calls']);
}
?>
<div class="tabs" role="navigation" aria-label="Performance timeframe">
    <?php foreach (['all' => 'All time', 'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => 'Last 7 days', '30d' => 'Last 30 days'] as $key => $label): ?>
        <a class="tab-link <?= $timeframe === $key ? 'active' : '' ?>" href="?timeframe=<?= $key ?>"><?= $label ?></a>
    <?php endforeach; ?>
</div>

<div class="kpi-grid kpi-grid-dense performance-kpis">
    <div class="kpi-card kpi-accent-primary"><span class="kpi-label">Call attempts</span><div class="kpi-value"><?= (int) $totals['calls'] ?></div><div class="kpi-meta">Actual Vozon call records in period</div></div>
    <div class="kpi-card kpi-accent-success"><span class="kpi-label">Call received</span><div class="kpi-value"><?= (int) $totals['completed'] ?></div><div class="kpi-meta">Completed provider calls</div></div>
    <div class="kpi-card kpi-accent-danger"><span class="kpi-label">Call failed</span><div class="kpi-value"><?= (int) $totals['failed'] ?></div><div class="kpi-meta">Failed or busy, excluding not received outcomes</div></div>
    <div class="kpi-card kpi-accent-warning"><span class="kpi-label">Not received</span><div class="kpi-value"><?= (int) $totals['no_answer'] ?></div><div class="kpi-meta">No answer or verified not received outcome</div></div>
    <div class="kpi-card kpi-accent-success"><span class="kpi-label">Interested calls</span><div class="kpi-value"><?= (int) $totals['interested_calls'] ?></div><div class="kpi-meta">Latest saved call outcome</div></div>
    <div class="kpi-card kpi-accent-info"><span class="kpi-label">New leads</span><div class="kpi-value"><?= (int) $totals['leads'] ?></div><div class="kpi-meta">Created in selected period</div></div>
    <div class="kpi-card kpi-accent-warning"><span class="kpi-label">Sources</span><div class="kpi-value"><?= count($sourceNames) ?></div><div class="kpi-meta">Stored source channels</div></div>
    <div class="kpi-card kpi-accent-success"><span class="kpi-label">Interview records</span><div class="kpi-value"><?= (int) $totals['interviews'] ?></div><div class="kpi-meta">Created in selected period</div></div>
</div>

<section class="software-card performance-section">
    <div class="card-header-clean"><div><h2 class="card-title-clean">Department performance</h2><p class="text-muted">Leads and interviews use creation date; calls use call start date. All dates are IST.</p></div></div>
    <div class="table-wrapper performance-scroll" tabindex="0" role="region" aria-label="Department performance matrix">
        <table class="matrix-table performance-table">
            <thead><tr><th>Department</th><th>New leads</th><th>Sources</th><th>Call attempts</th><th>Call received</th><th>Call failed</th><th>Not received</th><th>Recordings</th><th>Interview records</th><th>Confirmed</th><th>Manual verified</th></tr></thead>
            <tbody>
            <?php foreach ($report['departments'] as $dept): ?>
                <tr>
                    <th class="row-label"><a href="/department?name=<?= rawurlencode($dept['name']) ?>"><?= $escape($dept['name']) ?></a></th>
                    <td><?= (int) $dept['leads'] ?></td><td><?= count($dept['sources']) - (isset($dept['sources']['Unattributed']) ? 1 : 0) ?></td>
                    <?php foreach (['calls', 'completed', 'failed', 'no_answer', 'recorded', 'interviews', 'confirmed'] as $key): ?><td><?= (int) $dept[$key] ?></td><?php endforeach; ?>
                    <td class="text-muted">Not tracked</td>
                </tr>
            <?php endforeach; ?>
            <?php if ($report['unassigned_calls'] > 0): ?><tr><th class="row-label">Unassigned department</th><td colspan="2">&mdash;</td><td><?= (int) $report['unassigned_calls'] ?></td><td colspan="7">Department was not provided by the call record</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<?php foreach ($report['departments'] as $dept): ?>
<section class="software-card performance-section">
    <div class="card-header-clean"><div><h2 class="card-title-clean"><?= $escape($dept['name']) ?> by source</h2><p class="text-muted">New leads use creation date. Calls use start date (IST) and the latest saved outcome. Outcome columns may overlap provider status columns.</p></div><a class="btn btn-secondary btn-sm" href="/department?name=<?= rawurlencode($dept['name']) ?>">Open calls</a></div>
    <div class="table-wrapper performance-scroll" tabindex="0" role="region" aria-label="<?= $escape($dept['name']) ?> source matrix">
        <table class="matrix-table performance-table">
            <thead><tr><th>Source</th><th>New leads</th><th>Call attempts</th><th>Call received</th><th>Call failed</th><th>Not received</th><th>Pending calls</th><th>Interested calls</th><th>Not interested calls</th><th>Wrong number calls</th><th>Recordings</th></tr></thead>
            <tbody>
            <?php if ($dept['sources'] === []): ?><tr><td colspan="11" class="text-muted">No leads or calls in this period.</td></tr><?php endif; ?>
            <?php foreach ($dept['sources'] as $source => $row): ?>
                <tr>
                    <th class="row-label"><?= $escape((string) $source) ?></th>
                    <?php foreach (['leads', 'calls', 'completed', 'failed', 'no_answer', 'pending_calls', 'interested_calls', 'not_interested_calls', 'wrong_number_calls', 'recorded'] as $key): ?><td><?= (int) $row[$key] ?></td><?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endforeach; ?>

<section class="software-card performance-section">
    <div class="card-header-clean"><div><h2 class="card-title-clean">Interview pipeline</h2><p class="text-muted">Real interview records by their current stage; records created in the selected period.</p></div></div>
    <div class="table-wrapper performance-scroll" tabindex="0" role="region" aria-label="Interview stages by department">
        <table class="matrix-table performance-table"><thead><tr><th>Department</th><th>Total interview records</th><th>Today total</th><th>Final confirmed</th><th>Cancelled</th><th>Old pending</th><th>Next follow-up</th></tr></thead><tbody>
        <?php foreach ($report['departments'] as $dept): ?>
            <?php if ($dept['interviews'] === 0) { continue; } ?>
            <tr><th class="row-label"><?= $escape($dept['name']) ?></th><td><?= (int) $dept['interviews'] ?></td><td><?= (int) ($dept['interview_stages']['Today Total'] ?? 0) ?></td><td><?= (int) ($dept['interview_stages']['Today Final Confirmed'] ?? 0) ?></td><td><?= (int) ($dept['interview_stages']['Cancelled'] ?? 0) ?></td><td><?= (int) ($dept['interview_stages']['Old Pending'] ?? 0) ?></td><td><?= (int) ($dept['interview_stages']['Next Followup'] ?? 0) ?></td></tr>
        <?php endforeach; ?>
        <?php if ($totals['interviews'] === 0): ?><tr><td colspan="7" class="text-muted">No interview records in this period.</td></tr><?php endif; ?>
        </tbody></table>
    </div>
</section>

<section class="software-card performance-section">
    <div class="card-header-clean"><div><h2 class="card-title-clean">Data coverage</h2><p class="text-muted">These limits are shown so counts are not mistaken for verified data.</p></div></div>
    <div class="performance-notes">
        <span><strong>Manual verification:</strong> Not tracked in the database.</span>
        <span><strong>Source attribution:</strong> grouped by the source saved on each lead.</span>
        <span><strong>Unattributed calls:</strong> calls without a matching lead or source appear as Unattributed.</span>
        <span><strong>Historical sources:</strong> only the source currently stored on each lead is available.</span>
    </div>
</section>

<section class="software-card performance-section">
    <div class="card-header-clean"><div><h2 class="card-title-clean">Last 7 days</h2><p class="text-muted">Daily new leads and actual outbound call attempts, IST. This chart always shows the last 7 days.</p></div></div>
    <div class="performance-trend" role="img" aria-label="Daily leads and outbound calls over the last seven days">
        <?php foreach ($trend as $day): ?>
        <div class="performance-day"><span class="performance-day-label"><?= $escape((string) $day['label']) ?></span><div class="performance-bars"><div class="performance-bar performance-bar-leads" style="width:<?= round(100 * (int) $day['leads'] / $trendMax, 1) ?>%" title="<?= (int) $day['leads'] ?> new leads"></div><div class="performance-bar performance-bar-calls" style="width:<?= round(100 * (int) $day['calls'] / $trendMax, 1) ?>%" title="<?= (int) $day['calls'] ?> calls"></div></div><span class="performance-day-values"><?= (int) $day['leads'] ?> / <?= (int) $day['calls'] ?></span></div>
        <?php endforeach; ?>
    </div>
    <div class="text-muted">Blue: new leads &nbsp; Green: outbound calls</div>
</section>

<?php if (!empty($data['recent_campaigns'])): ?>
<section class="software-card performance-section">
    <div class="card-header-clean"><h2 class="card-title-clean">Recent campaigns</h2><a class="btn btn-secondary btn-sm" href="/campaigns">All campaigns</a></div>
    <div class="table-wrapper"><table class="software-table"><thead><tr><th>Campaign</th><th>Department</th><th>Status</th><th>Targets</th><th>Sent</th><th>Queued</th><th>Failed</th></tr></thead><tbody>
        <?php foreach ($data['recent_campaigns'] as $campaign): ?><tr><td><?= $escape((string) $campaign['name']) ?></td><td><?= $escape((string) $campaign['department_name']) ?></td><td><?= $escape((string) $campaign['status']) ?></td><td><?= (int) $campaign['total_targets'] ?></td><td><?= (int) $campaign['done_jobs'] ?></td><td><?= (int) $campaign['queued_jobs'] ?></td><td><?= (int) $campaign['failed_jobs'] ?></td></tr><?php endforeach; ?>
    </tbody></table></div>
</section>
<?php endif; ?>
