<?php
declare(strict_types=1);

use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
?>
<div class="page-header">
    <div>
        <h1>Departments Hub</h1>
        <p>Open executive performance matrices or enter a department workspace.</p>
    </div>
    <div class="header-actions">
        <a href="/" class="btn btn-primary">Performance Matrices</a>
        <a href="/performance" class="btn btn-secondary">Full Analytics</a>
    </div>
</div>

<div class="grid-3">
    <?php foreach ($businessOverview as $ov): ?>
        <article class="software-card group-card <?= $e((string) $ov['badge_class']) ?>">
            <div class="flex-between mb-12">
                <h2 class="card-title-clean"><?= $e((string) $ov['label']) ?></h2>
                <span class="badge badge-info"><?= (int) $ov['added_today'] ?> today</span>
            </div>
            <p class="text-muted mb-12"><?= $e((string) $ov['description']) ?></p>
            <div class="flex-between mb-12">
                <span><strong><?= (int) $ov['total_contacts'] ?></strong> total contacts</span>
                <span><strong><?= (int) $ov['pending_calls'] ?></strong> pending calls</span>
            </div>
            <div class="flex-gap">
                <a href="/workspace?group=<?= rawurlencode((string) $ov['key']) ?>" class="btn btn-primary btn-sm">Open Workspace</a>
                <?php foreach ($ov['departments'] as $dName): ?>
                    <a href="/department?name=<?= rawurlencode((string) $dName) ?>" class="btn btn-secondary btn-sm"><?= $e((string) $dName) ?></a>
                <?php endforeach; ?>
            </div>
        </article>
    <?php endforeach; ?>
</div>
