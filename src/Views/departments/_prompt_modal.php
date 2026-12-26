<?php
declare(strict_types=1);

use LeadOps\Security\RbacPolicy;

$canEditPrompt = RbacPolicy::can($user ?? null, 'departments.configure') || RbacPolicy::can($user ?? null, 'campaigns.manage');
if ($canEditPrompt):
    $pInfo = is_array($deptPromptInfo ?? null) ? $deptPromptInfo : ['prompt' => '', 'is_custom' => false];
    $pSubType = (string) ($deptPromptSubType ?? '');
    $pLabel = $deptName . ($pSubType !== '' && $deptName === 'Parcel' ? (' · ' . $pSubType) : '');
    $pCustom = !empty($pInfo['is_custom']);
?>
<dialog id="deptPromptDialog" class="app-dialog" aria-labelledby="deptPromptTitle">
    <form method="POST" action="/department/ai-prompt">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e($deptName) ?>">
        <input type="hidden" name="sub_type" value="<?= $e($pSubType) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-header">
            <div>
                <h1 id="deptPromptTitle" class="dialog-title"><?= $e($pLabel) ?> — AI Prompt</h1>
                <div class="text-muted">All calls in this section are analyzed automatically using this prompt.</div>
            </div>
            <span class="badge <?= $pCustom ? 'badge-info' : 'badge-neutral' ?>"><?= $pCustom ? 'Custom Prompt' : 'Default Prompt' ?></span>
        </div>
        <div class="dialog-body">
            <div class="form-group">
                <label for="deptAiPromptText">Prompt Rules</label>
                <textarea id="deptAiPromptText" name="ai_prompt" rows="9" class="form-control" required><?= $e((string) ($pInfo['prompt'] ?? '')) ?></textarea>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" name="action_mode" value="reset" class="btn btn-secondary">Reset Default</button>
            <button type="submit" name="action_mode" value="save" class="btn btn-primary">Save Prompt</button>
        </div>
    </form>
</dialog>
<?php endif; ?>
