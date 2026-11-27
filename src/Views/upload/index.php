<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
?>
<div class="page-header">
    <div>
        <h1>CSV Bulk Contact Import</h1>
        <p>Import verified contacts into any department with automatic phone normalization and deduplication.</p>
    </div>
    <div class="header-actions">
        <a href="/upload?download_template=1" class="btn btn-secondary">Download Sample Template (.csv)</a>
    </div>
</div>

<?php if (is_array($uploadResult)): ?>
    <?php if (!empty($uploadResult['success'])): ?>
        <div class="alert alert-success" role="status">
            <span>
                Imported <strong><?= (int) $uploadResult['imported'] ?></strong> new contacts ·
                Deduplicated <strong><?= (int) $uploadResult['deduplicated'] ?></strong> ·
                Skipped <strong><?= (int) $uploadResult['skipped'] ?></strong> ·
                Queued <strong><?= (int) $uploadResult['queued_calls'] ?></strong> auto-calls.
            </span>
        </div>
        <?php if (!empty($uploadResult['errors'])): ?>
            <div class="alert alert-info">
                <div>
                    <strong>Sample skipped row reasons:</strong>
                    <ul>
                        <?php foreach ($uploadResult['errors'] as $errLine): ?>
                            <li><?= $e((string) $errLine) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="alert alert-danger" role="alert"><?= $e((string) ($uploadResult['error'] ?? 'Upload failed.')) ?></div>
    <?php endif; ?>
<?php endif; ?>

<section class="software-card">
    <form method="POST" action="/upload" enctype="multipart/form-data" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">

        <div class="grid-2">
            <div class="field">
                <label for="upSource">Default Source Channel *</label>
                <select id="upSource" name="default_source" class="form-control" required>
                    <?php foreach ($sources as $src): ?>
                        <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="upDept">Default Department *</label>
                <select id="upDept" name="default_department" class="form-control" required>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= $e((string) $d['name']) ?>" <?= $selectedDepartment === $d['name'] ? 'selected' : '' ?>><?= $e((string) $d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <span class="field-hint">A valid <code>Department</code> column in the CSV overrides this default per row.</span>
            </div>
        </div>

        <div class="field">
            <label for="leadsFile">CSV File (max 5 MB) *</label>
            <input id="leadsFile" name="leads_file" type="file" accept=".csv,.txt" class="form-control" required>
        </div>

        <label class="inline-form mb-12">
            <input type="checkbox" name="enqueue_auto_calls" value="1">
            <span>Enqueue newly imported contacts for background auto-calling (never dials synchronously during upload)</span>
        </label>

        <div>
            <button type="submit" class="btn btn-primary">Import Contacts</button>
        </div>
    </form>
</section>
