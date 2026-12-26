<?php
declare(strict_types=1);

use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$tables = $tables ?? [];
$selectedTable = (string) ($selectedTable ?? '');
$tableSchema = $tableSchema ?? [];
$queueMatrix = $queueMatrix ?? [];
$sqlText = (string) ($sqlText ?? '');
$sqlError = (string) ($sqlError ?? '');
$sqlResult = $sqlResult ?? null;
$dbDriver = (string) ($dbDriver ?? 'mysql');
$dbNameLabel = (string) ($dbNameLabel ?? '');
?>
<div class="la-header">
    <div>
        <div class="la-eyebrow">ADMINISTRATION · REAL-TIME DB</div>
        <h1>Live Database Console</h1>
        <p class="la-subtitle">Driver: <strong><?= $e(strtoupper($dbDriver)) ?></strong><?= $dbNameLabel !== '' ? (' · Database: <strong class="mono">' . $e($dbNameLabel) . '</strong>') : '' ?> · Inspect live tables, monitor call queues, and run SQL queries directly.</p>
    </div>
    <div class="header-actions">
        <a href="/database" class="btn btn-secondary btn-sm">Refresh Live</a>
        <a href="/database?preset=queue" class="btn btn-secondary btn-sm">Queue Jobs</a>
        <a href="/database?preset=calls" class="btn btn-secondary btn-sm">Recent Calls</a>
        <a href="/database?preset=crm_logs" class="btn btn-secondary btn-sm">CRM Logs</a>
        <a href="/database?preset=parcel" class="btn btn-secondary btn-sm">Parcel Leads</a>
        <a href="/database?preset=sales" class="btn btn-secondary btn-sm">Sales &amp; Payment</a>
    </div>
</div>

<?php if ($queueMatrix !== []): ?>
<section class="la-card mb-16">
    <div class="la-card-header">
        <strong>Real-Time Outbound Queue Status by Department</strong>
        <span class="text-muted">Live snapshot</span>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Queued</th>
                    <th>Sending</th>
                    <th>Uncertain</th>
                    <th>Accepted</th>
                    <th>Failed</th>
                    <th>Cancelled</th>
                    <th>Window (IST)</th>
                    <th>Auto-Call</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($queueMatrix as $qm): ?>
                    <tr>
                        <td><strong><?= $e((string) $qm['name']) ?></strong></td>
                        <td class="mono"><?= (int) $qm['queued'] ?></td>
                        <td class="mono"><?= (int) $qm['sending'] ?></td>
                        <td class="mono"><?= (int) $qm['uncertain'] ?></td>
                        <td class="mono"><?= (int) $qm['accepted'] ?></td>
                        <td class="mono"><?= (int) $qm['failed'] ?></td>
                        <td class="mono"><?= (int) $qm['cancelled'] ?></td>
                        <td class="mono"><?= $e((string) $qm['calling_start']) ?>–<?= $e((string) $qm['calling_end']) ?></td>
                        <td><span class="badge <?= (int) $qm['auto_call_enabled'] === 1 ? 'badge-success' : 'badge-neutral' ?>"><?= (int) $qm['auto_call_enabled'] === 1 ? 'ON' : 'OFF' ?></span></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<section class="la-card mb-16">
    <div class="la-card-header">
        <strong>Database Tables (<?= count($tables) ?>)</strong>
        <span class="text-muted">Click any table to inspect schema &amp; newest 100 rows</span>
    </div>
    <div class="la-pill-group">
        <?php foreach ($tables as $tInfo):
            $tName = (string) $tInfo['name'];
            $tCnt = (int) $tInfo['count'];
            ?>
            <a href="/database?table=<?= rawurlencode($tName) ?>" class="la-pill <?= $selectedTable === $tName ? 'active' : '' ?>">
                <span class="mono"><?= $e($tName) ?></span>
                <span class="la-pill-cnt"><?= $tCnt ?></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<section class="la-card mb-16">
    <div class="la-card-header">
        <strong>SQL Query Runner</strong>
        <span class="text-muted">Single SQL statement per run (SELECT, SHOW, DESCRIBE, UPDATE, INSERT, ALTER, DELETE)</span>
    </div>
    <form method="POST" action="/database">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <?php if ($selectedTable !== ''): ?><input type="hidden" name="table" value="<?= $e($selectedTable) ?>"><?php endif; ?>
        <div class="form-group">
            <label for="adminSqlInput">SQL Query</label>
            <textarea id="adminSqlInput" name="sql" rows="5" class="form-control mono" placeholder="SELECT id, department_id, name, phone_e164, call_status, department_stage, created_at FROM leads ORDER BY id DESC LIMIT 50;" required><?= $e($sqlText) ?></textarea>
        </div>
        <div class="header-actions">
            <button type="submit" class="btn btn-primary btn-sm">Run SQL</button>
        </div>
    </form>

    <?php if ($sqlError !== ''): ?>
        <div class="alert alert-danger mt-12" role="alert"><?= $e($sqlError) ?></div>
    <?php endif; ?>
</section>

<?php if ($tableSchema !== []): ?>
<section class="la-card mb-16">
    <div class="la-card-header">
        <strong>Schema: <span class="mono"><?= $e($selectedTable) ?></span></strong>
        <span class="text-muted"><?= count($tableSchema) ?> column(s)</span>
    </div>
    <div class="table-wrap">
        <table class="data-table">
            <thead>
                <tr>
                    <th>Column</th>
                    <th>Type</th>
                    <th>Null</th>
                    <th>Key</th>
                    <th>Default</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($tableSchema as $col): ?>
                    <tr>
                        <td class="mono"><strong><?= $e((string) $col['name']) ?></strong></td>
                        <td class="mono"><?= $e((string) $col['type']) ?></td>
                        <td class="mono"><?= $e((string) $col['nullable']) ?></td>
                        <td class="mono"><?= $e((string) $col['key']) ?></td>
                        <td class="mono"><?= $e((string) $col['default']) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>

<?php if (is_array($sqlResult)): ?>
<section class="la-card">
    <div class="la-card-header">
        <strong><?= $e((string) ($sqlResult['title'] ?? 'Query Result')) ?></strong>
        <span class="text-muted mono">
            <?php if (!empty($sqlResult['is_select'])): ?>
                <?= count($sqlResult['rows'] ?? []) ?> row(s)<?= !empty($sqlResult['truncated']) ? ' (capped at 500)' : '' ?> · <?= $e((string) ($sqlResult['elapsed_ms'] ?? '0')) ?> ms
            <?php else: ?>
                Affected rows: <?= (int) ($sqlResult['affected'] ?? 0) ?> · <?= $e((string) ($sqlResult['elapsed_ms'] ?? '0')) ?> ms
            <?php endif; ?>
        </span>
    </div>
    <?php if (!empty($sqlResult['is_select'])):
        $cols = $sqlResult['columns'] ?? [];
        $rows = $sqlResult['rows'] ?? [];
        if ($rows === []): ?>
            <p class="text-muted">Query returned 0 rows.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <?php foreach ($cols as $colName): ?>
                                <th class="mono"><?= $e((string) $colName) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rows as $r): ?>
                            <tr>
                                <?php foreach ($cols as $colName):
                                    $rawVal = $r[$colName] ?? null;
                                    $strVal = $rawVal === null ? 'NULL' : (string) $rawVal;
                                    if (mb_strlen($strVal, 'UTF-8') > 240) {
                                        $strVal = mb_substr($strVal, 0, 240, 'UTF-8') . '…';
                                    }
                                    ?>
                                    <td class="mono"><?= $e($strVal) ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php endif; ?>
</section>
<?php endif; ?>
