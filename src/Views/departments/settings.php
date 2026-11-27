<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
?>
<div class="page-header">
    <div>
        <h1>Department Calling &amp; Agent Setup</h1>
        <p>Assign Vozon AI agents per department, define IST calling hours, and toggle automatic dialing for new contacts.</p>
    </div>
</div>

<form method="POST" action="/department-settings" class="software-card flush" data-validate="true">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div tabindex="0" role="region" aria-labelledby="deptSetupCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="deptSetupCaption" class="visually-hidden">Department calling settings</caption>
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Contacts</th>
                    <th>Start (IST)</th>
                    <th>End (IST)</th>
                    <th>Vozon Agent</th>
                    <th>Auto-Call New Leads</th>
                    <th>Workspace</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($departments as $i => $d): ?>
                    <tr>
                        <td data-label="Department">
                            <strong><?= $e((string) $d['name']) ?></strong>
                            <input type="hidden" name="name[<?= $i ?>]" value="<?= $e((string) $d['name']) ?>">
                        </td>
                        <td data-label="Contacts"><?= (int) $d['contact_count'] ?></td>
                        <td data-label="Start">
                            <input type="time" class="form-control" name="calling_start[<?= $i ?>]" value="<?= $e((string) $d['calling_start']) ?>" required aria-label="<?= $e((string) $d['name']) ?> start time">
                        </td>
                        <td data-label="End">
                            <input type="time" class="form-control" name="calling_end[<?= $i ?>]" value="<?= $e((string) $d['calling_end']) ?>" required aria-label="<?= $e((string) $d['name']) ?> end time">
                        </td>
                        <td data-label="Vozon Agent">
                            <select class="form-control department-agent-select" name="agent_id[<?= $i ?>]" data-selected="<?= $e((string) $d['vozon_agent_id']) ?>" aria-label="<?= $e((string) $d['name']) ?> agent">
                                <option value="">Loading agents...</option>
                            </select>
                        </td>
                        <td data-label="Auto-Call">
                            <input type="hidden" name="auto_call_enabled[<?= $i ?>]" value="0">
                            <label class="inline-form">
                                <input type="checkbox" name="auto_call_enabled[<?= $i ?>]" value="1" <?= (int) $d['auto_call_enabled'] === 1 ? 'checked' : '' ?>>
                                <span>Enabled</span>
                            </label>
                        </td>
                        <td data-label="Workspace">
                            <a class="btn btn-secondary btn-sm" href="/department?name=<?= rawurlencode((string) $d['name']) ?>">Open</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="pagination">
        <span class="text-muted">Only Live Vozon agents will accept outbound jobs.</span>
        <button type="submit" class="btn btn-primary">Save Department Setup</button>
    </div>
</form>
