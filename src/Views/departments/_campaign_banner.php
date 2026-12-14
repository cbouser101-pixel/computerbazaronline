<?php
declare(strict_types=1);

$activeOrPausedCamps = array_values(array_filter(
    $campaigns ?? [],
    static fn (array $c): bool => in_array(strtolower((string) ($c['status'] ?? '')), ['active', 'paused', 'scheduled'], true)
));
if ($activeOrPausedCamps !== []):
?>
<section class="dept-camp-strip" aria-label="Running and paused campaigns">
    <div class="dept-camp-strip-list">
        <?php foreach (array_slice($activeOrPausedCamps, 0, 3) as $camp):
            $cid = (int) $camp['id'];
            $cst = strtolower((string) ($camp['status'] ?? ''));
            $badgeCls = match ($cst) {
                'active' => 'pill-dot-success',
                'paused' => 'pill-dot-warning',
                default => 'pill-dot-info',
            };
            ?>
            <div class="dept-camp-item">
                <span class="stage-pill <?= $badgeCls ?>"><i class="dot"></i> <?= $e(ucfirst($cst)) ?></span>
                <strong><?= $e((string) $camp['name']) ?></strong>
                <span class="text-muted mono"><?= (int) ($camp['contacted_count'] ?? 0) ?>/<?= (int) ($camp['total_contacts'] ?? 0) ?> dialed</span>
                <?php if (!empty($canManageCampaigns) || !empty($canLaunch)): ?>
                    <form method="POST" action="/campaigns/toggle" class="inline-form">
                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                        <input type="hidden" name="campaign_id" value="<?= $cid ?>">
                        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                        <button type="submit" class="btn btn-sm <?= $cst === 'paused' ? 'btn-primary' : 'btn-warning' ?>">
                            <?= $cst === 'paused' ? 'Resume' : 'Pause' ?>
                        </button>
                    </form>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-secondary btn-sm" data-open-dialog="deptCampaignDrawer">All Campaigns (<?= count($campaigns) ?>)</button>
</section>
<?php endif; ?>
