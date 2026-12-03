<?php
declare(strict_types=1);

use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
?>
<div class="page-header">
    <div>
        <h1>Full Analytics</h1>
        <p>Department contacts, calling activity, and interview pipeline overview.</p>
    </div>
    <div class="header-actions">
        <a href="/departments" class="btn btn-secondary">Departments Hub</a>
        <a href="/department-settings" class="btn btn-secondary">Calling Setup</a>
    </div>
</div>

<?php require __DIR__ . '/_performance_report.php'; ?>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Department Dashboards</h2>
    </div>
    <div class="grid-3">
        <?php foreach ($data['business_overview'] as $ov): ?>
            <article class="software-card group-card <?= $e((string) $ov['badge_class']) ?>">
                <div class="flex-between mb-12">
                    <strong><?= $e((string) $ov['label']) ?></strong>
                    <span class="badge badge-neutral"><?= count($ov['departments']) ?> team(s)</span>
                </div>
                <div class="grid-3 mb-12">
                    <div><span class="kpi-label">Contacts</span><strong><?= (int) $ov['total_contacts'] ?></strong></div>
                    <div><span class="kpi-label">Today</span><strong><?= (int) $ov['added_today'] ?></strong></div>
                    <div><span class="kpi-label">Pending</span><strong><?= (int) $ov['pending_calls'] ?></strong></div>
                    <div><span class="kpi-label">Received</span><strong><?= (int) $ov['call_received'] ?></strong></div>
                    <div><span class="kpi-label">Not Recv</span><strong><?= (int) $ov['not_received'] ?></strong></div>
                    <div><span class="kpi-label">Interested</span><strong><?= (int) $ov['interested'] ?></strong></div>
                </div>
                <div class="flex-gap">
                    <?php foreach ($ov['departments'] as $dName): ?>
                        <a href="/department?name=<?= rawurlencode((string) $dName) ?>" class="btn btn-secondary btn-sm"><?= $e((string) $dName) ?></a>
                    <?php endforeach; ?>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
</section>
