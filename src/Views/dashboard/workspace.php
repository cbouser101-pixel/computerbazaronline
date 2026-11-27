<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
?>
<div class="page-header">
    <div>
        <h1><?= $e((string) $group['label']) ?> Workspace</h1>
        <p><?= $e((string) $group['description']) ?></p>
    </div>
    <div class="header-actions">
        <?php foreach ($groupDepartments as $gd): ?>
            <a href="/department?name=<?= rawurlencode((string) $gd['name']) ?>" class="btn btn-primary"><?= $e((string) $gd['name']) ?></a>
        <?php endforeach; ?>
        <a href="/calls?group=<?= rawurlencode((string) $currentGroupKey) ?>" class="btn btn-secondary">Call Ledger</a>
    </div>
</div>

<div class="kpi-grid">
    <div class="kpi-card">
        <span class="kpi-label"><?= $e((string) $group['short']) ?> Contacts</span>
        <div class="kpi-value"><?= (int) $agg['total'] ?></div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Added Today (IST)</span>
        <div class="kpi-value"><?= (int) $agg['added_today'] ?></div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Pending Calls</span>
        <div class="kpi-value"><?= (int) $agg['pending'] ?></div>
    </div>
</div>

<section class="software-card flush">
    <div tabindex="0" role="region" aria-labelledby="wsRecentCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="wsRecentCaption">Recent <?= $e((string) $group['short']) ?> Contacts</caption>
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Phone</th>
                    <th>Department</th>
                    <th>Stage</th>
                    <th>Call Result</th>
                    <th>Added (IST)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentLeads === []): ?>
                    <tr><td colspan="6">No contacts have arrived for this workspace yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentLeads as $lead): ?>
                        <tr>
                            <td data-label="Name">
                                <a href="/contacts?department=<?= rawurlencode((string) $lead['department_name']) ?>&amp;q=<?= rawurlencode((string) $lead['phone_e164']) ?>">
                                    <?= $e((string) $lead['name']) ?>
                                </a>
                            </td>
                            <td data-label="Phone" class="mono"><?= $e((string) $lead['phone_e164']) ?></td>
                            <td data-label="Department"><?= $e((string) $lead['department_name']) ?></td>
                            <td data-label="Stage"><span class="badge badge-neutral"><?= $e((string) $lead['department_stage']) ?></span></td>
                            <td data-label="Call Result"><?= $e((string) $lead['call_status']) ?></td>
                            <td data-label="Added"><?= $e(Clock::formatUtcToIst((string) $lead['created_at'])) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
