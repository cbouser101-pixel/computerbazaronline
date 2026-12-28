<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Http\Controllers\CallController;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$summary = $data['summary'];
$rows = $data['rows'];
$agents = $data['agents'];
$phoneCallCounts = $phoneCallCounts ?? [];
$total = (int) $data['total'];
$canDelete = RbacPolicy::can($user, 'calls.delete');
$canSync = RbacPolicy::can($user, 'leads.call');
$deptName = $selectedDept ? (string) $selectedDept['name'] : '';
?>
<div class="page-header">
    <div>
        <h1><?= $e($pageTitle) ?></h1>
        <p id="callRefreshStatus">Live Call Ledger · All timestamps rendered in IST</p>
    </div>
    <div class="header-actions">
        <?php if ($canSync): ?>
            <form method="POST" action="/calls/sync" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="return_to" value="/calls">
                <button type="submit" class="btn btn-primary">Sync Vozon Calls</button>
            </form>
        <?php endif; ?>
        <button type="button" id="btnRefreshCalls" class="btn btn-secondary">Refresh Metrics</button>
        <a href="/calls?<?= $e(http_build_query(array_merge($_GET, ['export' => 'csv']))) ?>" class="btn btn-secondary">Export CSV</a>
    </div>
</div>

<div class="kpi-grid">
    <div class="kpi-card"><span class="kpi-label">Total Calls</span><div id="metricTotal" class="kpi-value"><?= (int) $summary['total'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Completed</span><div id="metricDone" class="kpi-value"><?= (int) $summary['done'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Avg Duration</span><div id="metricAvg" class="kpi-value mono"><?= $e(CallController::formatMmss((int) $summary['avg_sec'])) ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Inbound Calls</span><div id="metricInbound" class="kpi-value"><?= (int) $summary['inbound'] ?></div></div>
</div>

<section class="software-card">
    <search>
        <form method="GET" action="/calls" class="filter-bar">
            <?php if ($deptName !== ''): ?><input type="hidden" name="department" value="<?= $e($deptName) ?>"><?php endif; ?>
            <?php if ($groupKey !== ''): ?><input type="hidden" name="group" value="<?= $e($groupKey) ?>"><?php endif; ?>
            <div class="field">
                <label for="callSearch">Search</label>
                <input id="callSearch" name="search" type="search" value="<?= $e((string) $filters['search']) ?>" class="form-control" placeholder="Session ID, phone, agent...">
            </div>
            <div class="field">
                <label for="callAgent">Agent</label>
                <select id="callAgent" name="agent_id" class="form-control" data-auto-submit="1">
                    <option value="">All Agents</option>
                    <?php foreach ($agents as $ag): ?>
                        <option value="<?= $e((string) $ag['agent_id']) ?>" <?= $filters['agent_id'] === $ag['agent_id'] ? 'selected' : '' ?>><?= $e((string) ($ag['agent_name'] ?: $ag['agent_id'])) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="callStatus">Status</label>
                <select id="callStatus" name="status" class="form-control" data-auto-submit="1">
                    <option value="">All Status</option>
                    <?php foreach (['completed', 'in-progress', 'ringing', 'ended', 'agent-ended', 'user-ended', 'missed', 'no-answer', 'busy', 'cancelled', 'failed', 'queued'] as $stOpt): ?>
                        <option value="<?= $stOpt ?>" <?= strtolower((string) $filters['status']) === $stOpt ? 'selected' : '' ?>><?= ucfirst($stOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="callOutcome">Outcome</label>
                <select id="callOutcome" name="outcome_stage" class="form-control" data-auto-submit="1">
                    <option value="">All Outcomes</option>
                    <?php foreach (\LeadOps\Domain\Department\StageCatalog::CALL_STATUSES as $outOpt): ?>
                        <option value="<?= $e($outOpt) ?>" <?= (string) ($filters['outcome_stage'] ?? '') === $outOpt ? 'selected' : '' ?>><?= $e($outOpt) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="callDir">Direction</label>
                <select id="callDir" name="direction" class="form-control" data-auto-submit="1">
                    <option value="">All</option>
                    <option value="inbound" <?= strtolower((string) $filters['direction']) === 'inbound' ? 'selected' : '' ?>>Inbound</option>
                    <option value="outbound" <?= strtolower((string) $filters['direction']) === 'outbound' ? 'selected' : '' ?>>Outbound</option>
                    <option value="web" <?= strtolower((string) $filters['direction']) === 'web' ? 'selected' : '' ?>>Web</option>
                </select>
            </div>
            <div class="field">
                <label for="callStart">From (IST)</label>
                <input id="callStart" name="start_date" type="date" value="<?= $e((string) $filters['start_date']) ?>" class="form-control">
            </div>
            <div class="field">
                <label for="callEnd">To (IST)</label>
                <input id="callEnd" name="end_date" type="date" value="<?= $e((string) $filters['end_date']) ?>" class="form-control">
            </div>
            <div class="flex-gap">
                <button type="submit" class="btn btn-primary">Filter</button>
                <a href="/calls<?= $deptName !== '' ? '?department=' . rawurlencode($deptName) : ($groupKey !== '' ? '?group=' . rawurlencode($groupKey) : '') ?>" class="btn btn-secondary">Clear</a>
            </div>
        </form>
    </search>
</section>

<section
    class="software-card flush"
    data-live-calls-root="1"
    data-version="<?= $e((string) ($liveSig['version'] ?? '')) ?>"
    data-dept="<?= $e($deptName) ?>"
    data-agent-id="<?= $e((string) $filters['agent_id']) ?>"
    data-sync-due="<?= !empty($syncStatus['due']) ? '1' : '0' ?>"
    data-can-sync="<?= $canSync ? '1' : '0' ?>"
>
    <div class="pagination">
        <span>Showing <strong><?= $total === 0 ? 0 : (($page - 1) * $perPage + 1) ?>–<?= min($page * $perPage, $total) ?></strong> of <strong><?= $total ?></strong> calls</span>
    </div>

    <div tabindex="0" role="region" aria-labelledby="callsTableCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="callsTableCaption" class="visually-hidden">Call ledger</caption>
            <thead>
                <tr>
                    <th>Session ID</th>
                    <th>Agent / Dept</th>
                    <th>From / To</th>
                    <th>Status</th>
                    <th>Duration</th>
                    <th>Started (IST)</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr><td colspan="7">No Vozon call records synced yet. Configure your Vozon API key in <a href="/settings">System Settings</a> and click <strong>Sync Vozon Calls</strong> above.</td></tr>
                <?php else: ?>
                    <?php foreach ($rows as $c):
                        $cid = (int) $c['id'];
                        $analysis = !empty($c['analysis_json']) ? json_decode((string) $c['analysis_json'], true) : null;
                        $transcript = trim((string) ($c['transcription'] ?? ''));
                        ?>
                        <tr>
                            <td data-label="Call ID" class="mono"><?= $e((string) $c['provider_call_id']) ?></td>
                            <td data-label="Agent">
                                <strong><?= $e((string) ($c['agent_name'] ?: $c['agent_id'])) ?></strong>
                                <div class="text-muted"><?= $e((string) ($c['department_name'] ?: 'Unassigned')) ?> · <?= ucfirst($e((string) $c['direction'])) ?></div>
                            </td>
                            <td data-label="From / To" class="mono">
                                <?php
                                $callContactNum = strtolower((string) ($c['direction'] ?? 'outbound')) === 'inbound'
                                    ? (string) ($c['from_number'] ?: $c['to_number'])
                                    : (string) ($c['to_number'] ?: $c['from_number']);
                                $callPhoneKey = CallRepository::phoneLookupKey($callContactNum);
                                $callPhoneCount = $callPhoneKey !== '' ? (int) ($phoneCallCounts[$callPhoneKey] ?? 1) : 0;
                                ?>
                                <div><span class="text-muted">From:</span> <?= $e((string) $c['from_number']) ?></div>
                                <div class="phone-line-with-count">
                                    <span><span class="text-muted">To:</span> <?= $e((string) $c['to_number']) ?></span>
                                    <?php if ($callContactNum !== ''): ?>
                                        <span class="badge <?= $callPhoneCount > 1 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $callPhoneCount ?> <?= $callPhoneCount === 1 ? 'call' : 'calls' ?></span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td data-label="Status"><span class="badge badge-info"><?= $e((string) $c['status']) ?></span></td>
                            <td data-label="Duration" class="mono"><?= $e(CallController::formatMmss((int) $c['duration_sec'])) ?></td>
                            <td data-label="Started"><?= $e(Clock::formatUtcToIst((string) $c['started_at'], 'M d, g:i A')) ?></td>
                            <td data-label="Details">
                                <div class="flex-gap">
                                    <button type="button" class="btn btn-secondary btn-sm" data-toggle-drawer="call-drawer-<?= $cid ?>" aria-expanded="false" aria-controls="call-drawer-<?= $cid ?>">Inspect</button>
                                    <?php if ($canDelete): ?>
                                        <form method="POST" action="/calls/delete" class="inline-form" data-confirm="Archive call record #<?= $cid ?>?">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="call_id" value="<?= $cid ?>">
                                            <input type="hidden" name="department" value="<?= $e($deptName) ?>">
                                            <input type="hidden" name="group" value="<?= $e($groupKey) ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <tr id="call-drawer-<?= $cid ?>" class="hidden">
                            <td colspan="7">
                                <div class="grid-2 mb-12">
                                    <div><strong>From:</strong> <span class="mono"><?= $e((string) $c['from_number']) ?></span></div>
                                    <div><strong>To:</strong> <span class="mono"><?= $e((string) $c['to_number']) ?></span></div>
                                </div>
                                <?php if (is_array($analysis) && !empty($analysis['reason'])): ?>
                                    <p class="mb-12"><strong>Analysis:</strong> <?= $e((string) $analysis['reason']) ?></p>
                                <?php endif; ?>
                                <?php if (!empty($c['recording_url'])): ?>
                                    <div class="mb-12">
                                        <audio controls preload="metadata" src="/calls/<?= $cid ?>/audio" class="audio-player" data-audio-player></audio>
                                        <div class="flex-between mt-12">
                                            <span class="text-muted audio-error-msg hidden"></span>
                                            <a href="/calls/<?= $cid ?>/audio?download=1" class="btn btn-secondary btn-sm">Download Audio</a>
                                        </div>
                                    </div>
                                <?php else: ?>
                                    <p class="text-muted mb-12">No voice recording URL returned for this call.</p>
                                <?php endif; ?>
                                <?php $turns = CallClassifier::parseTurnsFromRaw($transcript); ?>
                                <?php if ($turns !== []): ?>
                                    <div class="transcript-thread">
                                        <?php foreach ($turns as $turn):
                                            $turnCls = $turn['role'] === 'assistant' ? 'agent' : ($turn['role'] === 'user' ? 'customer' : '');
                                            ?>
                                            <div class="transcript-turn <?= $turnCls ?>">
                                                <div class="transcript-speaker"><?= $e($turn['label']) ?></div>
                                                <p class="transcript-message"><?= $e($turn['text']) ?></p>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php else: ?>
                                    <span class="text-muted">No transcript recorded.</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <span>Page <?= $page ?> of <?= $totalPages ?></span>
            <div class="page-links">
                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                    <a href="/calls?<?= $e(http_build_query(array_merge($_GET, ['page' => $p]))) ?>" class="tab-link <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
            </div>
        </div>
    <?php endif; ?>
</section>
