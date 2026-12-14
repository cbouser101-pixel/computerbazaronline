<?php
declare(strict_types=1);
?>
<!-- Campaigns drawer shared across departments (HR Calling & HR Interview) -->
<dialog id="deptCampaignDrawer" class="app-dialog campaign-drawer" closedby="any" aria-labelledby="deptCampaignDrawerTitle">
    <div class="dialog-header">
        <h2 id="deptCampaignDrawerTitle" class="dialog-title"><?= $e($deptName) ?> Campaigns</h2>
        <div class="inline-form">
            <a href="/campaigns?department=<?= rawurlencode($deptName) ?>" class="btn btn-secondary btn-sm">Full View</a>
            <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
        </div>
    </div>
    <div class="dialog-body">
        <?php if (!empty($canLaunch)): ?>
            <?php if (!empty($showRecentCalls) && empty($isHrCalling)): ?>
                <a href="<?= $e($contactsUrl ?? '/contacts') ?>" class="btn btn-primary btn-sm">+ Select contacts to call</a>
            <?php else: ?>
                <button type="button" class="btn btn-primary btn-sm" data-trigger-call-batch>+ New Bulk Call Batch</button>
            <?php endif; ?>
        <?php endif; ?>
        <div tabindex="0" role="region" aria-labelledby="deptCampsCaption" class="table-wrapper responsive-stack mt-12">
            <table class="la-table">
                <caption id="deptCampsCaption" class="visually-hidden"><?= $e($deptName) ?> campaigns</caption>
                <thead>
                    <tr>
                        <th>Campaign Name</th>
                        <th>Status</th>
                        <th>Contacts</th>
                        <th>Progress</th>
                        <th>Config</th>
                        <th>Agent</th>
                        <th>Controls</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (($campaigns ?? []) === []): ?>
                        <tr><td colspan="7">No campaigns in <?= $e($deptName) ?> yet. Filter leads above and click <strong>Call</strong> to start.</td></tr>
                    <?php else: ?>
                        <?php foreach ($campaigns as $camp):
                            $cid = (int) $camp['id'];
                            $cst = strtolower((string) ($camp['status'] ?? ''));
                            $cBadge = match ($cst) {
                                'active' => 'pill-dot-success',
                                'paused' => 'pill-dot-warning',
                                'completed' => 'pill-dot-info',
                                default => 'pill-dot-muted',
                            };
                            ?>
                            <tr>
                                <td data-label="Name"><strong><?= $e((string) $camp['name']) ?></strong></td>
                                <td data-label="Status"><span class="stage-pill <?= $cBadge ?>"><i class="dot"></i> <?= $e(ucfirst($cst)) ?></span></td>
                                <td data-label="Contacts"><?= (int) $camp['total_contacts'] ?></td>
                                <td data-label="Progress" class="mono"><?= (int) $camp['contacted_count'] ?> dialed · <?= (int) $camp['pending_count'] ?> pending · <?= (int) $camp['failed_count'] ?> failed</td>
                                <td data-label="Config" class="mono"><?= (int) $camp['concurrency'] ?>x · <?= (int) $camp['retry_attempts'] ?> retries (<?= (int) $camp['retry_delay_hours'] ?>h)</td>
                                <td data-label="Agent" class="mono"><?= $e((string) ($camp['vozon_agent_name'] ?: ($camp['vozon_agent_id'] ?: 'Default'))) ?></td>
                                <td data-label="Controls">
                                    <div class="inline-form">
                                        <?php if ((!empty($canManageCampaigns) || !empty($canLaunch)) && in_array($cst, ['active', 'paused', 'scheduled'], true)): ?>
                                            <form method="POST" action="/campaigns/toggle" class="inline-form">
                                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                                <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                                <input type="hidden" name="campaign_id" value="<?= $cid ?>">
                                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                                <button type="submit" class="btn btn-sm <?= $cst === 'paused' ? 'btn-primary' : 'btn-warning' ?>"><?= $cst === 'paused' ? 'Resume' : 'Pause' ?></button>
                                            </form>
                                        <?php endif; ?>
                                        <?php if (!empty($canManageCampaigns)): ?>
                                            <form method="POST" action="/campaigns/delete" class="inline-form" data-confirm="Delete campaign <?= $e((string) $camp['name']) ?>?">
                                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                                <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                                <input type="hidden" name="campaign_id" value="<?= $cid ?>">
                                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                                <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</dialog>
