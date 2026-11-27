<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
?>
<div class="page-header">
    <div>
        <h1>Security &amp; Operations Audit Trail</h1>
        <p>Immutable event log of logins, stage changes, deletions, API keys, and settings updates.</p>
    </div>
    <search>
        <form method="GET" action="/audit-logs" class="inline-form">
            <select name="action" class="form-control" aria-label="Filter by action">
                <option value="">All Actions</option>
                <?php foreach ($actions as $act): ?>
                    <option value="<?= $e($act) ?>" <?= $actionFilter === $act ? 'selected' : '' ?>><?= $e($act) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        </form>
    </search>
</div>

<section class="software-card flush">
    <div tabindex="0" role="region" aria-labelledby="auditCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="auditCaption" class="visually-hidden">Audit trail</caption>
            <thead>
                <tr>
                    <th>Time (IST)</th>
                    <th>Actor</th>
                    <th>Action</th>
                    <th>Entity</th>
                    <th>Metadata</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($logs === []): ?>
                    <tr><td colspan="6">No audit entries recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $log): ?>
                        <tr>
                            <td data-label="Time" class="mono"><?= $e(Clock::formatUtcToIst((string) $log['created_at'], 'Y-m-d H:i:s')) ?></td>
                            <td data-label="Actor"><strong><?= $e((string) $log['username']) ?></strong></td>
                            <td data-label="Action"><span class="badge badge-neutral"><?= $e((string) $log['action']) ?></span></td>
                            <td data-label="Entity" class="mono"><?= $e(trim((string) $log['entity_type'] . ' #' . (string) $log['entity_id'])) ?></td>
                            <td data-label="Metadata" class="mono"><?= $e((string) ($log['metadata_json'] ?? '')) ?></td>
                            <td data-label="IP" class="mono"><?= $e((string) $log['ip_address']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <span>Page <?= $page ?> of <?= $totalPages ?> (<?= $total ?> total)</span>
            <div class="page-links">
                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                    <a href="/audit-logs?<?= $e(http_build_query(array_merge($_GET, ['page' => $p]))) ?>" class="tab-link <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
