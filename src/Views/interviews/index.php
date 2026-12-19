<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$canEdit = RbacPolicy::can($user, 'interviews.edit');
?>
<div class="page-header">
    <div>
        <h1>Candidate Interview Pipeline</h1>
        <p>Track interview confirmations, cancellations, pending follow-ups, and schedule slots.</p>
    </div>
    <div class="header-actions">
        <a href="/performance" class="btn btn-secondary">View Analytics</a>
    </div>
</div>

<div class="kpi-grid">
    <a href="/interviews" class="kpi-card"><span class="kpi-label">Total Interviews</span><div class="kpi-value"><?= (int) $counts['Total Interview'] ?></div></a>
    <a href="/interviews?stage=Today+Total" class="kpi-card"><span class="kpi-label">Today Total</span><div class="kpi-value"><?= (int) $counts['Today Total'] ?></div></a>
    <a href="/interviews?stage=Today+Final+Confirmed" class="kpi-card"><span class="kpi-label">Confirmed</span><div class="kpi-value"><?= (int) $counts['Today Final Confirmed'] ?></div></a>
    <a href="/interviews?stage=Cancelled" class="kpi-card"><span class="kpi-label">Cancelled</span><div class="kpi-value"><?= (int) $counts['Cancelled'] ?></div></a>
    <a href="/interviews?stage=Old+Pending" class="kpi-card"><span class="kpi-label">Old Pending</span><div class="kpi-value"><?= (int) $counts['Old Pending'] ?></div></a>
    <a href="/interviews?stage=Next+Followup" class="kpi-card"><span class="kpi-label">Next Follow-Up</span><div class="kpi-value"><?= (int) $counts['Next Followup'] ?></div></a>
</div>

<section class="software-card flush">
    <div tabindex="0" role="region" aria-labelledby="ivTableCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="ivTableCaption" class="visually-hidden">Interview pipeline</caption>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Candidate</th>
                    <th>Source</th>
                    <th>Stage</th>
                    <th>Scheduled</th>
                    <th>Notes</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($interviews === []): ?>
                    <tr><td colspan="7">No candidates found in this stage.</td></tr>
                <?php else: ?>
                    <?php foreach ($interviews as $iv):
                        $ivJson = Sanitizer::jsonForScript($iv);
                        ?>
                        <tr>
                            <td data-label="ID">#<?= (int) $iv['id'] ?></td>
                            <td data-label="Candidate">
                                <strong><?= $e((string) $iv['name']) ?></strong>
                                <div class="text-muted mono"><?= $e((string) $iv['phone']) ?> · <?= $e((string) $iv['city']) ?></div>
                            </td>
                            <td data-label="Source"><span class="badge badge-info"><?= $e((string) $iv['source']) ?></span></td>
                            <td data-label="Stage"><span class="badge badge-warning"><?= $e((string) $iv['stage']) ?></span></td>
                            <td data-label="Scheduled" class="mono"><?= $e(trim(((string) $iv['scheduled_date']) . ' ' . ($iv['scheduled_time'] ? Clock::formatHm12h(substr((string) $iv['scheduled_time'], 0, 5)) : ''))) ?></td>
                            <td data-label="Notes"><?= $e((string) $iv['interview_notes']) ?></td>
                            <td data-label="Actions">
                                <?php if ($canEdit): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" data-edit-interview="<?= $e($ivJson) ?>">Edit</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<dialog id="interviewEditDialog" class="app-dialog" closedby="any" aria-labelledby="ivEditTitle">
    <div class="dialog-header">
        <h1 id="ivEditTitle" class="dialog-title">Update Interview</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/interviews/update" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="interview_id" id="ivEditId">
        <input type="hidden" name="return_stage" value="<?= $e((string) $stageFilter) ?>">
        <div class="dialog-body">
            <div class="field">
                <label for="ivEditStage">Pipeline Stage *</label>
                <select id="ivEditStage" name="stage" class="form-control" required>
                    <?php foreach ($stages as $st): ?>
                        <option value="<?= $e($st) ?>"><?= $e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid-2">
                <div class="field"><label for="ivEditDate">Date</label><input id="ivEditDate" name="scheduled_date" type="date" class="form-control"></div>
                <div class="field"><label for="ivEditTime">Time</label><input id="ivEditTime" name="scheduled_time" type="time" class="form-control"></div>
            </div>
            <div class="field">
                <label for="ivEditNotes">Interview Notes</label>
                <textarea id="ivEditNotes" name="interview_notes" rows="3" class="form-control"></textarea>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
    </form>
</dialog>
