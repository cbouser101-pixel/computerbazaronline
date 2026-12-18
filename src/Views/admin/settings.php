<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
?>
<div class="page-header">
    <div>
        <h1>System Settings &amp; Webhook API Keys</h1>
        <p>Configure encrypted Vozon telephony credentials and issue scoped API keys for lead ingestion.</p>
    </div>
</div>

<?php if ($newPlainApiKey !== ''): ?>
    <div class="alert alert-success" role="status">
        <div>
            <strong>Copy your new API Key now (shown once only):</strong>
            <div class="secret-reveal mt-12"><?= $e($newPlainApiKey) ?></div>
        </div>
    </div>
<?php endif; ?>

<div class="grid-2">
    <section class="software-card">
        <div class="card-header-clean">
            <h2 class="card-title-clean">Vozon AI Configuration (AES-256-GCM Encrypted)</h2>
            <div class="flex-gap">
                <button type="button" id="btnTestVozon" class="btn btn-secondary btn-sm">Test Connection</button>
                <form method="POST" action="/calls/sync" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="return_to" value="/settings">
                    <button type="submit" class="btn btn-primary btn-sm">Sync Vozon Calls</button>
                </form>
            </div>
        </div>
        <p id="testVozonResult" class="text-muted mb-12">
            Active Backend API Key: <span class="badge <?= !empty($backendVozonManaged) ? 'badge-success' : 'badge-neutral' ?>"><?= !empty($backendVozonManaged) ? 'Loaded from Backend' : 'Not in Backend' ?></span>
            <span class="mono"><?= $e($maskedVozonKey) ?></span> · Webhook Secret: <span class="mono"><?= $e($maskedWebhookSecret) ?></span>
        </p>
        <p class="text-muted mb-12">Single master Vozon key loaded from backend <code>.env</code> (<code>VOZON_API_KEY</code>) or <code>~/.leadops/vozon-api-key.txt</code> grants access to all agents (HR/HBO &amp; Parcel).</p>
        <?php if (!$cryptoReady): ?>
            <div class="alert alert-danger">Set <code>APP_KEY</code> in <code>.env</code> to enable encrypted credential overrides.</div>
        <?php endif; ?>
        <form method="POST" action="/settings/vozon">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <div class="field">
                <label for="sVozonKey">Optional Vozon API Key Override (leave blank to use backend key)</label>
                <input id="sVozonKey" name="vozon_api_key" type="password" class="form-control" autocomplete="off">
            </div>
            <div class="field">
                <label for="sWebhookSecret">New Vozon Webhook Secret (HMAC-SHA256)</label>
                <input id="sWebhookSecret" name="vozon_webhook_secret" type="password" class="form-control" autocomplete="off">
            </div>
            <button type="submit" class="btn btn-primary" <?= !$cryptoReady ? 'disabled' : '' ?>>Save Encrypted Secrets</button>
        </form>
        <?php $oa = $openAiStats ?? ['configured' => false, 'model' => 'gpt-4.1-mini', 'pending' => 0, 'failed' => 0, 'done' => 0]; ?>
        <hr class="mt-16 mb-12">
        <div class="card-header-clean">
            <h3 class="card-title-clean">OpenAI Conversation Analysis</h3>
            <form method="POST" action="/calls/analyze-pending" class="inline-form">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="return_to" value="/settings">
                <button type="submit" class="btn btn-secondary btn-sm" <?= empty($oa['configured']) ? 'disabled' : '' ?>>
                    Analyze Pending Calls (<?= (int) (($oa['pending'] ?? 0) + ($oa['failed'] ?? 0)) ?>)
                </button>
            </form>
        </div>
        <p class="text-muted">
            Status: <span class="badge <?= !empty($oa['configured']) ? 'badge-success' : 'badge-neutral' ?>"><?= !empty($oa['configured']) ? 'Configured' : 'Not Configured' ?></span>
            · Model: <span class="mono"><?= $e((string) ($oa['model'] ?? 'gpt-4.1-mini')) ?></span>
            · Analyzed: <strong><?= (int) ($oa['done'] ?? 0) ?></strong>
            · Pending: <strong><?= (int) ($oa['pending'] ?? 0) ?></strong>
            <?php if ((int) ($oa['failed'] ?? 0) > 0): ?> · Retry queued: <strong><?= (int) $oa['failed'] ?></strong><?php endif; ?>
        </p>
    </section>

    <section class="software-card">
        <h2 class="card-title-clean mb-12">Create Ingestion API Key</h2>
        <form method="POST" action="/settings/api-keys/create" data-validate="true">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <div class="field">
                <label for="kLabel">Integration Label *</label>
                <input id="kLabel" name="label" type="text" class="form-control" required placeholder="e.g. Facebook Lead Ads Webhook">
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="kDept">Scoped Department</label>
                    <select id="kDept" name="department_id" class="form-control">
                        <option value="0">Allow Payload Department</option>
                        <?php foreach ($departments as $d):
                            $dName = (string) $d['name'];
                            if (in_array(strtolower($dName), ['accounts', 'complaints'], true)) {
                                continue;
                            }
                            $dLabel = strcasecmp($dName, 'Field Payment') === 0
                                ? 'Failed Payment'
                                : (strcasecmp($dName, 'Feedback') === 0 ? 'Feedback & Complaints' : $dName);
                            ?>
                            <option value="<?= (int) $d['id'] ?>"><?= $e($dLabel) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="kSrc">Default source (used when payload omits it)</label>
                    <input id="kSrc" name="default_source" type="text" class="form-control" value="Other Data" maxlength="50" required placeholder="e.g. WorkIndia, Meta Lead Ads, Job Hai">
                </div>
            </div>
            <div class="field">
                <label for="kRate">Rate Limit (Requests / Minute)</label>
                <input id="kRate" name="rate_limit_per_min" type="number" class="form-control" value="120" min="10" max="5000">
            </div>
            <button type="submit" class="btn btn-primary">Generate API Key</button>
        </form>
    </section>
</div>

<section class="software-card flush">
    <div tabindex="0" role="region" aria-labelledby="keysCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="keysCaption">Active &amp; Revoked API Keys</caption>
            <thead>
                <tr>
                    <th>Label</th>
                    <th>Prefix</th>
                    <th>Department</th>
                    <th>Default Source</th>
                    <th>Rate Limit</th>
                    <th>Last Used (IST)</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($apiKeys === []): ?>
                    <tr><td colspan="8">No API keys issued yet. Generate one above to authorize <code>POST /api/v1/leads</code>.</td></tr>
                <?php else: ?>
                    <?php foreach ($apiKeys as $k): ?>
                        <tr>
                            <td data-label="Label"><strong><?= $e((string) $k['label']) ?></strong></td>
                            <td data-label="Prefix" class="mono"><?= $e((string) $k['key_prefix']) ?>...</td>
                            <?php
                            $kDeptRaw = (string) ($k['department_name'] ?: 'Dynamic');
                            $kDeptLabel = strcasecmp($kDeptRaw, 'Field Payment') === 0
                                ? 'Failed Payment'
                                : (strcasecmp($kDeptRaw, 'Feedback') === 0 ? 'Feedback & Complaints' : $kDeptRaw);
                            ?>
                            <td data-label="Department"><?= $e($kDeptLabel) ?></td>
                            <td data-label="Source"><?= $e((string) $k['default_source']) ?></td>
                            <td data-label="Rate"><?= (int) $k['rate_limit_per_min'] ?>/min</td>
                            <td data-label="Last Used"><?= $e(Clock::formatUtcToIst($k['last_used_at'] ? (string) $k['last_used_at'] : null)) ?></td>
                            <td data-label="Status">
                                <span class="badge <?= (int) $k['is_active'] === 1 ? 'badge-success' : 'badge-danger' ?>">
                                    <?= (int) $k['is_active'] === 1 ? 'Active' : 'Revoked' ?>
                                </span>
                            </td>
                            <td data-label="Action">
                                <?php if ((int) $k['is_active'] === 1): ?>
                                    <form method="POST" action="/settings/api-keys/revoke" class="inline-form" data-confirm="Revoke API key '<?= $e((string) $k['label']) ?>'?">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="key_id" value="<?= (int) $k['id'] ?>">
                                        <button type="submit" class="btn btn-danger btn-sm">Revoke</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<section class="software-card">
    <h2 class="card-title-clean mb-12">Webhook Integration Reference</h2>
    <p class="mb-12"><strong>Lead Ingestion:</strong> <code>POST <?= $e($baseUrl) ?>/api/v1/leads</code> with header <code>Authorization: Bearer &lt;API_KEY&gt;</code></p>
    <p class="mb-12">
        <strong>Vozon Call Webhook:</strong> <code>POST <?= $e($baseUrl) ?>/api/v1/webhooks/vozon</code>
        (supports <code>X-AI-Voice-Signature</code>, <code>X-Vozon-Signature</code>, <code>X-Webhook-Signature</code>, or <code>X-Webhook-Secret</code>)
    </p>
    <?php
    $whTotal = (int) ($webhookStats['total'] ?? 0);
    $whLastAt = $webhookStats['last_received_at'] ?? null;
    $whLastType = (string) ($webhookStats['last_event_type'] ?? '');
    $isLocalHost = str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1');
    ?>
    <p class="mb-12">
        <strong>Webhook Status:</strong>
        <span class="badge <?= $whTotal > 0 ? 'badge-success' : 'badge-neutral' ?>">
            <?= $whTotal > 0 ? ($whTotal . ' event(s) received · Last: ' . Clock::formatUtcToIst((string) $whLastAt) . ' IST' . ($whLastType !== '' ? ' (' . $whLastType . ')' : '')) : 'No webhook events received yet' ?>
        </span>
        <?php if ($isLocalHost): ?>
            <span class="text-muted"> · Running locally on <code><?= $e($baseUrl) ?></code>: Vozon cloud requires a public HTTPS domain or tunnel (e.g. Cloudflare Tunnel / ngrok) for push webhooks; automatic live polling syncs calls every few seconds in the meantime.</span>
        <?php endif; ?>
    </p>
    <p><strong>CRM Result Callback:</strong> Set <code>CRM_RESULT_WEBHOOK_URL</code> and <code>CRM_RESULT_WEBHOOK_SECRET</code> in <code>.env</code>; delivery uses signed <code>lead.call_result.updated</code> events.</p>
    <p class="text-muted mt-12">Active database driver: <strong><?= $e(strtoupper($dbDriver)) ?></strong>. DB credentials are managed strictly via <code>.env</code> outside the web root.</p>
</section>
