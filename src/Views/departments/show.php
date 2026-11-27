<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$deptName = (string) $dept['name'];
$canManageCampaigns = RbacPolicy::can($user, 'campaigns.manage');
$canTransfer = RbacPolicy::can($user, 'leads.transfer');
$canEdit = RbacPolicy::can($user, 'leads.edit');
?>
<div class="page-header">
    <div>
        <h1><?= $e($deptName) ?> Workspace</h1>
        <p>
            Auto-calling: <strong><?= (int) $dept['auto_call_enabled'] === 1 ? 'Enabled' : 'Disabled' ?></strong> ·
            Window: <strong><?= $e((string) $dept['calling_start']) ?>–<?= $e((string) $dept['calling_end']) ?> IST</strong> ·
            Agent: <span class="mono"><?= $e((string) ($dept['vozon_agent_id'] ?: 'Unassigned')) ?></span>
        </p>
    </div>
    <div class="header-actions">
        <a class="btn btn-secondary" href="/contacts?department=<?= rawurlencode($deptName) ?>">Full Directory</a>
        <a class="btn btn-secondary" href="/campaigns?department=<?= rawurlencode($deptName) ?>">Voice Campaigns</a>
        <a class="btn btn-secondary" href="/calls?department=<?= rawurlencode($deptName) ?>">Call Ledger</a>
        <?php if (RbacPolicy::can($user, 'departments.configure')): ?>
            <a class="btn btn-primary" href="/department-settings">Agent Setup</a>
        <?php endif; ?>
    </div>
</div>

<div class="kpi-grid">
    <a class="kpi-card" href="/department?name=<?= rawurlencode($deptName) ?>">
        <span class="kpi-label">All Contacts</span>
        <div class="kpi-value"><?= (int) $stats['total'] ?></div>
    </a>
    <div class="kpi-card">
        <span class="kpi-label">Added Today (IST)</span>
        <div class="kpi-value"><?= (int) $stats['added_today'] ?></div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Calls Today (IST)</span>
        <div class="kpi-value"><?= (int) $stats['today_calls'] ?></div>
    </div>
    <div class="kpi-card">
        <span class="kpi-label">Pending Call</span>
        <div class="kpi-value"><?= (int) $stats['pending'] ?></div>
    </div>
    <?php if ($deptName === 'HR Calling'): ?>
        <a class="kpi-card" href="/department?name=HR+Calling&amp;stage=Interview+Interested">
            <span class="kpi-label">Interview Interested</span>
            <div class="kpi-value"><?= (int) $stats['interested'] ?></div>
        </a>
    <?php endif; ?>
</div>

<section class="software-card">
    <div class="card-header-clean">
        <h2 class="card-title-clean">Workflow Stages</h2>
        <a href="/department?name=<?= rawurlencode($deptName) ?>" class="btn btn-secondary btn-sm">Clear Filter</a>
    </div>
    <div class="tabs">
        <?php foreach ($allowedStages as $st): ?>
            <a href="/department?name=<?= rawurlencode($deptName) ?>&amp;stage=<?= rawurlencode($st) ?>" class="tab-link <?= $stageFilter === $st ? 'active' : '' ?>">
                <?= $e($st) ?> (<?= (int) ($stageCounts[$st] ?? 0) ?>)
            </a>
        <?php endforeach; ?>
    </div>

    <search>
        <form method="GET" action="/department" class="filter-bar">
            <input type="hidden" name="name" value="<?= $e($deptName) ?>">
            <div class="field">
                <label for="deptSearchQ">Search name or phone</label>
                <input id="deptSearchQ" name="q" type="search" value="<?= $e($search) ?>" class="form-control" placeholder="Name, phone, email...">
            </div>
            <div class="field">
                <label for="deptStageSel">Stage</label>
                <select id="deptStageSel" name="stage" class="form-control">
                    <option value="">All stages</option>
                    <?php foreach ($allowedStages as $st): ?>
                        <option value="<?= $e($st) ?>" <?= $stageFilter === $st ? 'selected' : '' ?>><?= $e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-primary">Filter</button>
        </form>
    </search>
</section>

<section class="software-card flush">
    <div class="pagination">
        <strong><?= count($leads) ?> contacts shown</strong>
        <?php if ($canManageCampaigns): ?>
            <button type="button" id="btnCreateCampaignFromSelected" class="btn btn-primary btn-sm">Create campaign from selected</button>
        <?php endif; ?>
    </div>
    <form id="campaignPrefillForm" method="POST" action="/contacts/campaign-prefill" class="hidden">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="selected_ids" id="campaignPrefillIds" value="[]">
    </form>

    <div tabindex="0" role="region" aria-labelledby="deptContactsCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="deptContactsCaption" class="visually-hidden"><?= $e($deptName) ?> workflow contacts</caption>
            <thead>
                <tr>
                    <th><input type="checkbox" id="selectVisibleContacts" aria-label="Select all visible contacts"></th>
                    <th>Name</th>
                    <th>Phone</th>
                    <th>Source</th>
                    <th>Department Stage</th>
                    <th>Call Outcome</th>
                    <th>Added (IST)</th>
                    <th>Transfer / WhatsApp</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($leads === []): ?>
                    <tr><td colspan="8">No contacts match this department filter.</td></tr>
                <?php else: ?>
                    <?php foreach ($leads as $lead):
                        $lid = (int) $lead['id'];
                        $waDigits = PhoneNormalizer::whatsappDigits((string) $lead['phone_e164']);
                        ?>
                        <tr>
                            <td data-label="Select">
                                <input type="checkbox" class="contact-select-check" value="<?= $lid ?>" aria-label="Select <?= $e((string) $lead['name']) ?>">
                            </td>
                            <td data-label="Name"><strong><?= $e((string) $lead['name']) ?></strong></td>
                            <td data-label="Phone" class="mono"><?= $e((string) $lead['phone_e164']) ?></td>
                            <td data-label="Source"><span class="badge badge-info"><?= $e((string) $lead['source']) ?></span></td>
                            <td data-label="Stage">
                                <?php if ($canEdit): ?>
                                    <form method="POST" action="/department/stage" class="inline-form">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                        <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                        <select name="department_stage" class="form-control" aria-label="Stage for <?= $e((string) $lead['name']) ?>">
                                            <?php foreach ($allowedStages as $st): ?>
                                                <option value="<?= $e($st) ?>" <?= $lead['department_stage'] === $st ? 'selected' : '' ?>><?= $e($st) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-secondary btn-sm">Save</button>
                                    </form>
                                <?php else: ?>
                                    <span class="badge badge-neutral"><?= $e((string) $lead['department_stage']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Call Outcome"><?= $e((string) $lead['call_status']) ?></td>
                            <td data-label="Added"><?= $e(Clock::formatUtcToIst((string) $lead['created_at'])) ?></td>
                            <td data-label="Actions">
                                <?php if ($canTransfer): ?>
                                    <form method="POST" action="/department/move" class="inline-form mb-12">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                        <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                        <select name="target_department" class="form-control" aria-label="Move <?= $e((string) $lead['name']) ?> to department">
                                            <?php foreach ($allDepartments as $targetDept): ?>
                                                <option value="<?= $e((string) $targetDept['name']) ?>" <?= $targetDept['name'] === $deptName ? 'selected' : '' ?>><?= $e((string) $targetDept['name']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-secondary btn-sm">Move</button>
                                    </form>
                                <?php endif; ?>
                                <?php if ($waDigits !== ''): ?>
                                    <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">WhatsApp</a>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
