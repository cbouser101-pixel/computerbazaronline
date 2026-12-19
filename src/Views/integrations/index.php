<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;
use LeadOps\Services\CrmPullService;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();

$activeDept = null;
foreach ($departments as $d) {
    if ((string) $d['slug'] === (string) $activeDeptSlug) {
        $activeDept = $d;
        break;
    }
}
if ($activeDept === null && $departments !== []) {
    $activeDept = $departments[0];
}

$activeDeptId = $activeDept ? (int) $activeDept['id'] : 0;
$activeDeptRawName = $activeDept ? (string) $activeDept['name'] : 'HR Calling';
$activeDeptName = strcasecmp($activeDeptRawName, 'Field Payment') === 0
    ? 'Failed Payment'
    : (strcasecmp($activeDeptRawName, 'Feedback') === 0 ? 'Feedback & Complaints' : $activeDeptRawName);
$activeSlug = $activeDept ? (string) $activeDept['slug'] : 'hr-calling';
$deptKeys = $keysByDept[$activeDeptId] ?? [];
$deptConnectors = $connectorsByDept[$activeDeptId] ?? [];
$endpointUrl = rtrim((string) $baseUrl, '/') . '/api/v1/crm/' . $activeSlug;

$sampleCustomBySlug = [
    'hr-calling' => ['job_title' => 'Customer Support Executive', 'experience_years' => 2, 'preferred_shift' => 'Day'],
    'hr-interview' => ['job_title' => 'Sales Associate', 'interview_round' => 'Round 1', 'interviewer' => 'HR Team'],
    'parcel' => ['order_id' => 'ORD-93831', 'tracking_number' => 'TRK-7812', 'parcel_status' => 'On the Way', 'current_location' => 'Jaipur Hub', 'tracking_updated_at' => Clock::istNow()->format(DATE_ATOM)],
    'accounts' => ['invoice_number' => 'INV-2026-441', 'amount_due' => 14500, 'due_date' => '2026-12-15'],
    'sales' => ['order_id' => 'ORD-93831', 'lead_type' => 'Sales Customer', 'order_status' => 'confirmed', 'order_amount' => 45000],
    'field-payment' => ['order_id' => 'ORD-8812', 'lead_type' => 'Failed Payment', 'payment_status' => 'failed_payment', 'order_amount' => 8200],
    'feedback' => ['order_id' => 'ORD-7712', 'order_status' => 'completed', 'order_completed_at' => Clock::istNow()->format(DATE_ATOM), 'feedback_topic' => 'Delivery experience'],
    'complaints' => ['ticket_id' => 'CMP-5501', 'issue_category' => 'Damaged Item', 'severity' => 'High'],
];
$sampleCustom = $sampleCustomBySlug[$activeSlug] ?? ['crm_tag' => 'priority'];

$sampleSinglePayload = json_encode([
    'external_id' => $activeSlug . ':lead:1001',
    'name' => 'Asha Kumar',
    'phone' => '+919876543210',
    'email' => 'asha@example.com',
    'city' => 'Jaipur',
    'source' => 'Client CRM',
    'followup_consent' => true,
    'custom_fields' => $sampleCustom,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

$sampleCurl = "curl -X POST \"{$endpointUrl}\" \\\n"
    . "  -H \"Authorization: Bearer YOUR_" . strtoupper(str_replace('-', '_', $activeSlug)) . "_API_KEY\" \\\n"
    . "  -H \"Content-Type: application/json\" \\\n"
    . "  -d '" . json_encode([
        'external_id' => $activeSlug . ':lead:1001',
        'name' => 'Asha Kumar',
        'phone' => '+919876543210',
        'city' => 'Jaipur',
        'source' => 'Client CRM',
        'custom_fields' => $sampleCustom,
    ], JSON_UNESCAPED_SLASHES) . "'";

$totalActiveKeys = 0;
foreach ($keysByDept as $list) {
    foreach ($list as $k) {
        if ((int) ($k['is_active'] ?? 0) === 1) {
            $totalActiveKeys++;
        }
    }
}
?>

<div class="page-header">
    <div>
        <h1>CRM Integrations &amp; API Hub</h1>
        <p>Use one common API link with separate department codes &amp; API keys, and configure automatic CRM lead fetch connectors for AI calling.</p>
    </div>
    <div class="flex-gap">
        <a href="/settings" class="btn btn-secondary btn-sm">Vozon &amp; System Settings</a>
    </div>
</div>

<?php if ($newPlainApiKey !== ''): ?>
    <div class="alert alert-success" role="status">
        <div class="integration-key-banner">
            <div>
                <strong>New API Key for <?= $e($newApiKeyDeptName) ?> (<code class="mono"><?= $e($newApiKeyDeptSlug) ?></code>) — copy now (shown once only):</strong>
                <div class="secret-reveal mt-12" id="newGeneratedApiKey"><?= $e($newPlainApiKey) ?></div>
            </div>
            <button type="button" class="btn btn-primary btn-sm" data-copy-text="<?= $e($newPlainApiKey) ?>">Copy API Key</button>
        </div>
    </div>
<?php endif; ?>

<section class="la-kpi-strip" aria-label="Integration metrics">
    <div class="la-kpi kpi-top-blue">
        <div class="la-kpi-lbl">ACTIVE API KEYS</div>
        <div class="la-kpi-val"><?= $totalActiveKeys ?></div>
        <div class="la-kpi-meta">Scoped per department code</div>
    </div>
    <div class="la-kpi kpi-top-emerald">
        <div class="la-kpi-lbl">CRM PULL CONNECTORS</div>
        <div class="la-kpi-val"><?= (int) $stats['active_connectors'] ?> / <?= (int) $stats['total_connectors'] ?></div>
        <div class="la-kpi-meta">Active scheduled fetchers</div>
    </div>
    <div class="la-kpi kpi-top-cyan">
        <div class="la-kpi-lbl">LEADS FETCHED (PULL)</div>
        <div class="la-kpi-val"><?= (int) $stats['synced_created'] ?></div>
        <div class="la-kpi-meta">Imported from external CRMs</div>
    </div>
    <div class="la-kpi kpi-top-amber">
        <div class="la-kpi-lbl">LEADS PUSHED (API)</div>
        <div class="la-kpi-val"><?= (int) $stats['push_created'] ?></div>
        <div class="la-kpi-meta">Received via /api/v1/crm/{code}</div>
    </div>
    <div class="la-kpi kpi-top-rose">
        <div class="la-kpi-lbl">SYNC / PUSH ERRORS</div>
        <div class="la-kpi-val"><?= (int) $stats['recent_errors'] ?></div>
        <div class="la-kpi-meta">Logged failures</div>
    </div>
</section>

<section class="software-card" aria-label="Department integration selector">
    <div class="card-header-clean mb-12">
        <h2 class="card-title-clean">Select Department Type (Separate Code &amp; API Key per Department)</h2>
        <span class="text-muted">Common pattern: <code class="mono">POST <?= $e(rtrim((string) $baseUrl, '/')) ?>/api/v1/crm/{department_code}</code></span>
    </div>
    <div class="integration-dept-tabs" role="tablist">
        <?php foreach ($departments as $d):
            $rawName = (string) $d['name'];
            if (in_array(strtolower($rawName), ['accounts', 'complaints'], true)) {
                continue;
            }
            $tabName = strcasecmp($rawName, 'Field Payment') === 0
                ? 'Failed Payment'
                : (strcasecmp($rawName, 'Feedback') === 0 ? 'Feedback & Complaints' : $rawName);
            $slug = (string) $d['slug'];
            $dId = (int) $d['id'];
            $isCurrent = $slug === $activeSlug;
            $dKeyCount = 0;
            foreach (($keysByDept[$dId] ?? []) as $dk) {
                if ((int) ($dk['is_active'] ?? 0) === 1) {
                    $dKeyCount++;
                }
            }
            $dConnCount = count($connectorsByDept[$dId] ?? []);
            ?>
            <a href="/integrations?dept=<?= rawurlencode($slug) ?>"
               class="integration-dept-tab <?= $isCurrent ? 'active' : '' ?>"
               role="tab"
               aria-selected="<?= $isCurrent ? 'true' : 'false' ?>">
                <span class="integration-tab-name"><?= $e($tabName) ?></span>
                <span class="integration-tab-meta mono"><?= $e($slug) ?> · <?= $dKeyCount ?> key<?= $dKeyCount === 1 ? '' : 's' ?> · <?= $dConnCount ?> pull</span>
            </a>
        <?php endforeach; ?>
    </div>
</section>

<div class="grid-2 integration-main-grid">
    <!-- LEFT: INBOUND COMMON API LINK + DEPARTMENT API KEYS -->
    <section class="software-card">
        <div class="card-header-clean mb-12">
            <div>
                <h2 class="card-title-clean">1. Common API Link — <?= $e($activeDeptName) ?></h2>
                <p class="text-muted">Give this department-specific endpoint &amp; API key to your other CRM to push leads and trigger AI calls.</p>
            </div>
            <span class="badge badge-info mono"><?= $e($activeSlug) ?></span>
        </div>

        <div class="integration-endpoint-box mb-12">
            <div class="integration-endpoint-row">
                <span class="badge badge-success">POST</span>
                <code class="mono integration-endpoint-url" id="deptEndpointUrl"><?= $e($endpointUrl) ?></code>
                <button type="button" class="btn btn-secondary btn-sm" data-copy-text="<?= $e($endpointUrl) ?>">Copy Link</button>
            </div>
            <p class="text-muted mt-12">
                Auth header: <code class="mono">Authorization: Bearer &lt;API_KEY&gt;</code> or <code class="mono">X-API-Key: &lt;API_KEY&gt;</code>.
                Accepts <strong>1 lead</strong> or <strong>bulk leads</strong> (<code class="mono">{"leads": [...]}</code>) and auto-maps common fields (<code class="mono">name</code>/<code class="mono">full_name</code>, <code class="mono">phone</code>/<code class="mono">mobile</code>, <code class="mono">external_id</code>/<code class="mono">id</code>).
            </p>
        </div>

        <?php
        $dedicatedEndpoints = match ($activeSlug) {
            'parcel' => [
                ['label' => 'Parcel On the Way (dedicated)', 'url' => rtrim((string) $baseUrl, '/') . '/api/v1/crm/parcel-on-the-way', 'note' => 'Always routes directly into Parcel On the Way (uses same Parcel API key).'],
                ['label' => 'Parcel Hold (dedicated)', 'url' => rtrim((string) $baseUrl, '/') . '/api/v1/crm/parcel-hold', 'note' => 'Always routes directly into Parcel Hold & HOLD Vozon agent (uses same Parcel API key).'],
            ],
            'sales' => [
                ['label' => 'Sales Customer (dedicated)', 'url' => rtrim((string) $baseUrl, '/') . '/api/v1/crm/sales-customer', 'note' => 'Always routes directly into Sales Customer (uses same Sales API key).'],
                ['label' => 'Sales Failed Payment (dedicated)', 'url' => rtrim((string) $baseUrl, '/') . '/api/v1/crm/sales-failed-payment', 'note' => 'Always routes directly into Sales Failed Payment (uses same Sales API key).'],
            ],
            default => [],
        };
        ?>
        <?php foreach ($dedicatedEndpoints as $de): ?>
            <div class="integration-endpoint-box mb-12">
                <div class="card-header-clean mb-8">
                    <strong><?= $e($de['label']) ?></strong>
                </div>
                <div class="integration-endpoint-row">
                    <span class="badge badge-success">POST</span>
                    <code class="mono integration-endpoint-url"><?= $e($de['url']) ?></code>
                    <button type="button" class="btn btn-secondary btn-sm" data-copy-text="<?= $e($de['url']) ?>">Copy Link</button>
                </div>
                <p class="text-muted mt-8"><?= $e($de['note']) ?></p>
            </div>
        <?php endforeach; ?>

        <div class="integration-snippet-block mb-12">
            <div class="card-header-clean mb-8">
                <strong>cURL Example (<?= $e($activeDeptName) ?>)</strong>
                <button type="button" class="btn btn-secondary btn-sm" data-copy-text="<?= $e($sampleCurl) ?>">Copy cURL</button>
            </div>
            <pre class="integration-code mono"><?= $e($sampleCurl) ?></pre>
        </div>

        <details class="integration-details mb-12">
            <summary>View Sample JSON Payload for <?= $e($activeDeptName) ?></summary>
            <div class="mt-8">
                <button type="button" class="btn btn-secondary btn-sm mb-8" data-copy-text="<?= $e((string) $sampleSinglePayload) ?>">Copy JSON</button>
                <pre class="integration-code mono"><?= $e((string) $sampleSinglePayload) ?></pre>
            </div>
        </details>

        <hr class="integration-divider">

        <h3 class="card-title-clean mb-12">Generate API Key for <?= $e($activeDeptName) ?></h3>
        <form method="POST" action="/integrations/api-keys/create" data-validate="true" class="mb-12">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="department_id" value="<?= $activeDeptId ?>">
            <div class="grid-2">
                <div class="field">
                    <label for="intKeyLabel">Key Label *</label>
                    <input id="intKeyLabel" name="label" type="text" class="form-control" required value="<?= $e($activeDeptName . ' CRM Key') ?>" maxlength="120">
                </div>
                <div class="field">
                    <label for="intKeySource">Default Lead Source</label>
                    <input id="intKeySource" name="default_source" type="text" class="form-control" value="Client CRM" maxlength="50" required>
                </div>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="intKeyRate">Rate Limit (req/min)</label>
                    <input id="intKeyRate" name="rate_limit_per_min" type="number" class="form-control" value="120" min="10" max="5000">
                </div>
                <div class="field integration-align-end">
                    <button type="submit" class="btn btn-primary">Generate <?= $e($activeDeptName) ?> Key</button>
                </div>
            </div>
        </form>

        <div class="table-wrapper">
            <table class="la-table">
                <thead>
                    <tr>
                        <th>Label</th>
                        <th>Prefix</th>
                        <th>Last Used (IST)</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($deptKeys === []): ?>
                        <tr><td colspan="5" class="text-muted">No API key issued for <?= $e($activeDeptName) ?> yet.</td></tr>
                    <?php else: ?>
                        <?php foreach ($deptKeys as $k): ?>
                            <tr>
                                <td><strong><?= $e((string) $k['label']) ?></strong></td>
                                <td class="mono"><?= $e((string) $k['key_prefix']) ?>...</td>
                                <td><?= $e(Clock::formatUtcToIst($k['last_used_at'] ? (string) $k['last_used_at'] : null)) ?></td>
                                <td>
                                    <span class="badge <?= (int) $k['is_active'] === 1 ? 'badge-success' : 'badge-danger' ?>">
                                        <?= (int) $k['is_active'] === 1 ? 'Active' : 'Revoked' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ((int) $k['is_active'] === 1): ?>
                                        <form method="POST" action="/integrations/api-keys/revoke" class="inline-form" data-confirm="Revoke API key '<?= $e((string) $k['label']) ?>'?">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="key_id" value="<?= (int) $k['id'] ?>">
                                            <input type="hidden" name="dept_slug" value="<?= $e($activeSlug) ?>">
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

    <!-- RIGHT: OUTBOUND CRM PULL / FETCH CONNECTORS -->
    <section class="software-card">
        <div class="card-header-clean mb-12">
            <div>
                <h2 class="card-title-clean">2. Fetch Leads from Your CRM — <?= $e($activeDeptName) ?></h2>
                <p class="text-muted">Paste your other CRM's lead API/CSV link here. LeadOps will fetch leads automatically and queue them for calling.</p>
            </div>
        </div>

        <?php if (!$cryptoReady): ?>
            <div class="alert alert-danger mb-12">Set <code>APP_KEY</code> in <code>.env</code> to store encrypted CRM authentication tokens.</div>
        <?php endif; ?>

        <?php if ($deptConnectors !== []): ?>
            <div class="integration-connector-list mb-12">
                <?php foreach ($deptConnectors as $conn):
                    $cId = (int) $conn['id'];
                    $cActive = (int) $conn['is_active'] === 1;
                    $cStatus = (string) ($conn['last_status'] ?? 'idle');
                    $cBadge = $cStatus === 'ok' ? 'badge-success' : ($cStatus === 'error' ? 'badge-danger' : 'badge-neutral');
                    $fMap = CrmPullService::decodeFieldMap((string) ($conn['field_map_json'] ?? '{}'));
                    $editJson = (string) json_encode([
                        'id' => $cId,
                        'department_id' => (int) $conn['department_id'],
                        'name' => (string) $conn['name'],
                        'endpoint_url' => (string) $conn['endpoint_url'],
                        'http_method' => (string) $conn['http_method'],
                        'auth_type' => (string) $conn['auth_type'],
                        'auth_header_name' => (string) $conn['auth_header_name'],
                        'default_source' => (string) $conn['default_source'],
                        'data_path' => (string) $conn['data_path'],
                        'sync_interval_minutes' => (int) $conn['sync_interval_minutes'],
                        'auto_call_enabled' => (int) $conn['auto_call_enabled'] === 1,
                        'is_active' => $cActive,
                        'field_map' => $fMap,
                    ], JSON_UNESCAPED_SLASHES);
                    ?>
                    <div class="integration-connector-card">
                        <div class="card-header-clean mb-8">
                            <div>
                                <strong><?= $e((string) $conn['name']) ?></strong>
                                <span class="badge <?= $cActive ? 'badge-success' : 'badge-neutral' ?>"><?= $cActive ? 'Active' : 'Paused' ?></span>
                                <span class="badge <?= $cBadge ?>">Last: <?= $e(strtoupper($cStatus)) ?></span>
                            </div>
                            <span class="text-muted">Every <?= (int) $conn['sync_interval_minutes'] ?> min</span>
                        </div>
                        <div class="mono integration-conn-url mb-8">
                            <span class="badge badge-info"><?= $e((string) $conn['http_method']) ?></span>
                            <?= $e((string) $conn['endpoint_url']) ?>
                        </div>
                        <div class="text-muted mb-8">
                            Source: <strong><?= $e((string) $conn['default_source']) ?></strong> ·
                            Auto-Call: <strong><?= (int) $conn['auto_call_enabled'] === 1 ? 'On' : 'Off' ?></strong> ·
                            Last Sync: <?= $e(Clock::formatUtcToIst($conn['last_sync_at'] ? (string) $conn['last_sync_at'] : null)) ?> ·
                            Fetched/Created: <?= (int) $conn['last_fetched_count'] ?> / <?= (int) $conn['last_created_count'] ?>
                        </div>
                        <?php if ((string) ($conn['last_error'] ?? '') !== ''): ?>
                            <div class="text-danger mb-8">Error: <?= $e((string) $conn['last_error']) ?></div>
                        <?php endif; ?>
                        <div class="flex-gap">
                            <form method="POST" action="/integrations/connectors/sync" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="connector_id" value="<?= $cId ?>">
                                <input type="hidden" name="dept_slug" value="<?= $e($activeSlug) ?>">
                                <button type="submit" class="btn btn-primary btn-sm">Sync Now</button>
                            </form>
                            <button type="button" class="btn btn-secondary btn-sm" data-test-connector="<?= $cId ?>">Test Fetch</button>
                            <button type="button" class="btn btn-secondary btn-sm" data-edit-connector="<?= $e($editJson) ?>">Edit</button>
                            <form method="POST" action="/integrations/connectors/toggle" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="connector_id" value="<?= $cId ?>">
                                <input type="hidden" name="dept_slug" value="<?= $e($activeSlug) ?>">
                                <button type="submit" class="btn btn-secondary btn-sm"><?= $cActive ? 'Pause' : 'Resume' ?></button>
                            </form>
                            <form method="POST" action="/integrations/connectors/delete" class="inline-form" data-confirm="Delete CRM connector '<?= $e((string) $conn['name']) ?>'?">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="connector_id" value="<?= $cId ?>">
                                <input type="hidden" name="dept_slug" value="<?= $e($activeSlug) ?>">
                                <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div id="connectorTestPreview" class="integration-test-box hidden mb-12" role="status" aria-live="polite"></div>

        <div class="card-header-clean mb-8">
            <h3 class="card-title-clean" id="connectorFormTitle">Add CRM Pull Connector for <?= $e($activeDeptName) ?></h3>
            <button type="button" class="btn btn-secondary btn-sm hidden" id="btnResetConnectorForm" data-reset-connector-form>New Connector</button>
        </div>

        <form method="POST" action="/integrations/connectors/save" id="crmConnectorForm" data-validate="true">
            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
            <input type="hidden" name="connector_id" id="connId" value="0">
            <input type="hidden" name="department_id" id="connDeptId" value="<?= $activeDeptId ?>">

            <div class="grid-2">
                <div class="field">
                    <label for="connName">Connector Name *</label>
                    <input id="connName" name="name" type="text" class="form-control" required placeholder="e.g. Main CRM — <?= $e($activeDeptName) ?>">
                </div>
                <div class="field">
                    <label for="connSource">Default Source Label</label>
                    <input id="connSource" name="default_source" type="text" class="form-control" value="Client CRM" maxlength="60" required>
                </div>
            </div>

            <div class="field">
                <label for="connUrl">CRM Lead Feed / API URL *</label>
                <input id="connUrl" name="endpoint_url" type="url" class="form-control mono" required placeholder="https://your-crm.example/api/leads?type=<?= $e($activeSlug) ?>">
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="connMethod">HTTP Method</label>
                    <select id="connMethod" name="http_method" class="form-control">
                        <option value="GET">GET</option>
                        <option value="POST">POST</option>
                    </select>
                </div>
                <div class="field">
                    <label for="connInterval">Auto-Sync Interval (minutes)</label>
                    <select id="connInterval" name="sync_interval_minutes" class="form-control">
                        <option value="1" selected>Every minute</option>
                        <option value="5">Every 5 minutes</option>
                        <option value="15">Every 15 minutes</option>
                        <option value="30">Every 30 minutes</option>
                        <option value="60">Every 60 minutes</option>
                    </select>
                </div>
            </div>

            <div class="grid-2">
                <div class="field">
                    <label for="connAuthType">Authentication</label>
                    <select id="connAuthType" name="auth_type" class="form-control">
                        <option value="none">None (Public / Token in URL)</option>
                        <option value="bearer">Bearer Token (Authorization header)</option>
                        <option value="api_key_header">Custom API Key Header</option>
                        <option value="basic">Basic Auth (user:pass)</option>
                    </select>
                </div>
                <div class="field">
                    <label for="connAuthHeader">Custom Header Name</label>
                    <input id="connAuthHeader" name="auth_header_name" type="text" class="form-control mono" value="X-API-Key" placeholder="X-API-Key">
                </div>
            </div>

            <div class="field">
                <label for="connAuthSecret">Auth Token / API Key (stored AES-256-GCM encrypted; leave blank to keep existing)</label>
                <input id="connAuthSecret" name="auth_secret" type="password" class="form-control" autocomplete="off" placeholder="Optional CRM token or key">
            </div>

            <details class="integration-details mb-12">
                <summary>Optional: JSON Path &amp; Custom Field Mapping (auto-detects standard fields by default)</summary>
                <div class="mt-12">
                    <div class="field">
                        <label for="connDataPath">Leads Array Path (blank = auto-detect root, <code>leads</code>, <code>data.leads</code>, <code>items</code>)</label>
                        <input id="connDataPath" name="data_path" type="text" class="form-control mono" placeholder="e.g. data.leads">
                    </div>
                    <div class="grid-2">
                        <div class="field">
                            <label for="mapName">Name Field Key</label>
                            <input id="mapName" name="map_name" type="text" class="form-control mono" placeholder="e.g. full_name">
                        </div>
                        <div class="field">
                            <label for="mapPhone">Phone Field Key</label>
                            <input id="mapPhone" name="map_phone" type="text" class="form-control mono" placeholder="e.g. mobile">
                        </div>
                    </div>
                    <div class="grid-2">
                        <div class="field">
                            <label for="mapEmail">Email Field Key</label>
                            <input id="mapEmail" name="map_email" type="text" class="form-control mono" placeholder="e.g. email_address">
                        </div>
                        <div class="field">
                            <label for="mapCity">City Field Key</label>
                            <input id="mapCity" name="map_city" type="text" class="form-control mono" placeholder="e.g. city">
                        </div>
                    </div>
                    <div class="grid-2">
                        <div class="field">
                            <label for="mapExternalId">External Lead ID Key</label>
                            <input id="mapExternalId" name="map_external_id" type="text" class="form-control mono" placeholder="e.g. lead_id">
                        </div>
                        <div class="field">
                            <label for="mapSource">Source Field Key</label>
                            <input id="mapSource" name="map_source" type="text" class="form-control mono" placeholder="e.g. utm_source">
                        </div>
                    </div>
                    <div class="field">
                        <label for="mapStage">Order / shipment status field path</label>
                        <input id="mapStage" name="map_department_stage" type="text" class="form-control mono" placeholder="e.g. shipment.status">
                    </div>
                    <div class="field">
                        <label for="mapCustomFields">Extra Custom Field Keys (comma-separated, passed to Vozon agent)</label>
                        <input id="mapCustomFields" name="map_custom_fields" type="text" class="form-control mono" placeholder="e.g. order_id, tracking_number, delivery_status">
                    </div>
                </div>
            </details>

            <div class="flex-gap mb-12">
                <label class="integration-checkbox">
                    <input type="checkbox" name="auto_call_enabled" id="connAutoCall" value="1" checked>
                    <span>Auto-queue AI outbound calls for fetched leads</span>
                </label>
                <label class="integration-checkbox">
                    <input type="checkbox" name="is_active" id="connIsActive" value="1" checked>
                    <span>Enable scheduled sync</span>
                </label>
            </div>

            <button type="submit" class="btn btn-primary" id="btnSaveConnector">Save CRM Pull Connector</button>
        </form>
    </section>
</div>

<section class="software-card flush">
    <div class="card-header-padded">
        <h2 class="card-title-clean">Recent CRM Sync &amp; API Ingestion Activity</h2>
    </div>
    <div tabindex="0" role="region" aria-label="CRM sync logs" class="table-wrapper">
        <table class="la-table">
            <thead>
                <tr>
                    <th>Time (IST)</th>
                    <th>Direction</th>
                    <th>Department</th>
                    <th>Trigger</th>
                    <th>Status</th>
                    <th>Fetched</th>
                    <th>Created</th>
                    <th>Dedup</th>
                    <th>Failed</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($logs === []): ?>
                    <tr><td colspan="10" class="text-muted">No CRM sync or push events recorded yet.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $log):
                        $st = (string) ($log['status'] ?? 'ok');
                        $stClass = $st === 'ok' ? 'badge-success' : ($st === 'partial' ? 'badge-warning' : 'badge-danger');
                        $dir = strtoupper((string) ($log['direction'] ?? 'pull'));
                        ?>
                        <tr>
                            <td><?= $e(Clock::formatUtcToIst((string) $log['created_at'])) ?></td>
                            <td><span class="badge <?= $dir === 'PULL' ? 'badge-info' : 'badge-neutral' ?>"><?= $e($dir) ?></span></td>
                            <td><?= $e((string) ($log['department_name'] ?? '—')) ?></td>
                            <td class="mono"><?= $e((string) ($log['trigger_type'] ?? '')) ?></td>
                            <td><span class="badge <?= $stClass ?>"><?= $e(strtoupper($st)) ?></span></td>
                            <td><?= (int) $log['fetched_count'] ?></td>
                            <td><strong><?= (int) $log['created_count'] ?></strong></td>
                            <td><?= (int) $log['deduplicated_count'] ?></td>
                            <td><?= (int) $log['failed_count'] ?></td>
                            <td><?= $e((string) ($log['message'] ?? '')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
