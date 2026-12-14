<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Campaign\CampaignState;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$canManage = RbacPolicy::can($user, 'campaigns.manage');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');
$deptQuery = $selectedDept ? ('&department=' . rawurlencode((string) $selectedDept['name'])) : '';

$countByStatus = ['all' => count($allCampaigns), 'active' => 0, 'scheduled' => 0, 'paused' => 0, 'completed' => 0, 'draft' => 0];
$totalReach = 0;
$departmentAgents = [];
foreach ($departments as $department) {
    if (RbacPolicy::canAccessDepartment($user, (int) $department['id'])) {
        $departmentAgents[(string) $department['name']] = (string) ($department['vozon_agent_id'] ?? '');
    }
}
foreach ($allCampaigns as $c) {
    $st = strtolower((string) $c['status']);
    if (isset($countByStatus[$st])) {
        $countByStatus[$st]++;
    }
    $totalReach += (int) $c['total_contacts'];
}

$bootPayload = Sanitizer::jsonForScript([
    'selectedDeptName' => $selectedDept ? (string) $selectedDept['name'] : '',
    'prefilledContacts' => $prefilledContacts,
    'autoOpenWizard' => $autoOpenWizard,
    'autoLaunchCampaign' => $autoLaunchCampaign,
    'deptAgentId' => $selectedDept ? (string) $selectedDept['vozon_agent_id'] : '',
    'departmentAgents' => $departmentAgents,
]);
?>
<script type="application/json" id="campaignPageState"><?= $bootPayload ?></script>

<div class="page-header">
    <div>
        <h1><?= $e($pageTitle) ?></h1>
        <p>Choose a department and its contacts, review the configured Vozon agent, then launch or schedule bulk calls.</p>
    </div>
    <div class="header-actions">
        <?php if ($canManage): ?>
            <button type="button" class="btn btn-primary" data-open-campaign-wizard>+ New Campaign</button>
        <?php endif; ?>
    </div>
</div>

<div class="kpi-grid">
    <div class="kpi-card"><span class="kpi-label">Total Campaigns</span><div class="kpi-value"><?= $countByStatus['all'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Active</span><div class="kpi-value"><?= $countByStatus['active'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Scheduled</span><div class="kpi-value"><?= $countByStatus['scheduled'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Paused / Draft</span><div class="kpi-value"><?= $countByStatus['paused'] + $countByStatus['draft'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Total Reach</span><div class="kpi-value"><?= number_format($totalReach) ?></div></div>
</div>

<section class="software-card">
    <div class="flex-between">
        <div class="tabs">
            <?php foreach (['all', 'active', 'scheduled', 'paused', 'completed', 'draft'] as $tab): ?>
                <a href="/campaigns?status=<?= $tab . $e($deptQuery) ?>" class="tab-link <?= $statusFilter === $tab ? 'active' : '' ?>">
                    <?= ucfirst($tab) ?> (<?= $countByStatus[$tab] ?>)
                </a>
            <?php endforeach; ?>
        </div>
        <search>
            <form method="GET" action="/campaigns" class="inline-form">
                <?php if ($selectedDept): ?><input type="hidden" name="department" value="<?= $e((string) $selectedDept['name']) ?>"><?php endif; ?>
                <input type="hidden" name="status" value="<?= $e($statusFilter) ?>">
                <input type="search" name="search" value="<?= $e($search) ?>" class="form-control" placeholder="Search campaign...">
                <button type="submit" class="btn btn-secondary">Find</button>
            </form>
        </search>
    </div>
</section>

<?php if ($campaigns === []): ?>
    <div class="software-card">No campaigns match the current filter.</div>
<?php else: ?>
    <?php foreach ($campaigns as $camp):
        $cid = (int) $camp['id'];
        $st = strtolower((string) $camp['status']);
        $tot = max(1, (int) $camp['total_contacts']);
        $done = (int) $camp['contacted_count'];
        $badgeCls = match ($st) {
            'active' => 'badge-success',
            'scheduled' => 'badge-info',
            'paused' => 'badge-warning',
            'completed' => 'badge-neutral',
            default => 'badge-neutral',
        };
        $campJson = Sanitizer::jsonForScript($camp);
        ?>
        <article class="software-card">
            <div class="flex-between">
                <div>
                    <div class="flex-gap">
                        <strong><?= $e((string) $camp['name']) ?></strong>
                        <span class="badge <?= $badgeCls ?>"><?= ucfirst($e($st)) ?></span>
                        <span class="badge badge-info"><?= $e((string) $camp['department_name']) ?></span>
                        <span class="badge badge-neutral">Agent: <?= $e((string) (($camp['vozon_agent_name'] ?? '') ?: (($camp['vozon_agent_id'] ?? '') ?: 'Choose at launch'))) ?></span>
                    </div>
                    <div class="text-muted mt-12">
                        Target: <strong><?= $e((string) $camp['target_audience']) ?></strong> ·
                        Channel: <?= $e((string) $camp['source_channel']) ?> ·
                        Limit: <?= (int) $camp['daily_limit'] ?>/day ·
                        Concurrency: <?= (int) $camp['concurrency'] ?> ·
                        Retries: <?= (int) $camp['retry_attempts'] ?> (<?= (int) $camp['retry_delay_hours'] ?>h)
                        <?php if ($st === 'scheduled' && !empty($camp['scheduled_at'])): ?>
                            · Scheduled: <strong><?= $e(Clock::formatUtcToIst((string) $camp['scheduled_at'])) ?> IST</strong>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="flex-gap">
                    <?php if ($st === CampaignState::DRAFT && $canLaunch): ?>
                        <button type="button" class="btn btn-primary btn-sm" data-launch-campaign="<?= $e($campJson) ?>">Launch</button>
                        <button type="button" class="btn btn-secondary btn-sm" data-schedule-campaign data-camp-id="<?= $cid ?>" data-camp-name="<?= $e((string) $camp['name']) ?>" data-camp-agent="<?= $e((string) ($camp['vozon_agent_id'] ?? '')) ?>" data-camp-department="<?= $e((string) $camp['department_name']) ?>">Schedule</button>
                    <?php elseif (in_array(strtolower($st), [CampaignState::ACTIVE, CampaignState::PAUSED, CampaignState::SCHEDULED], true) && ($canManage || $canLaunch)): ?>
                        <form method="POST" action="/campaigns/toggle" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="campaign_id" value="<?= $cid ?>">
                            <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? '')) ?>">
                            <input type="hidden" name="redirect_to" value="/campaigns?status=<?= $e($statusFilter) . $e($deptQuery) ?>">
                            <button type="submit" class="btn <?= strtolower($st) === 'paused' ? 'btn-primary' : 'btn-warning' ?> btn-sm"><?= strtolower($st) === 'paused' ? 'Resume Campaign' : 'Pause Campaign' ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ($canManage): ?>
                        <button type="button" class="btn btn-secondary btn-sm" data-edit-campaign="<?= $e($campJson) ?>">Edit</button>
                        <form method="POST" action="/campaigns/delete" class="inline-form" data-confirm="Delete campaign '<?= $e((string) $camp['name']) ?>'?">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="campaign_id" value="<?= $cid ?>">
                            <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? '')) ?>">
                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
            <div class="mt-12">
                <div class="flex-between text-muted">
                    <span>Processed: <?= $done ?> / <?= (int) $camp['total_contacts'] ?> (Success: <?= (int) $camp['successful_count'] ?>, Failed: <?= (int) $camp['failed_count'] ?>, Pending: <?= (int) $camp['pending_count'] ?>)</span>
                    <span><?= min(100, (int) round(($done / $tot) * 100)) ?>%</span>
                </div>
                <progress class="campaign-progress" value="<?= $done ?>" max="<?= $tot ?>"></progress>
            </div>
        </article>
    <?php endforeach; ?>
<?php endif; ?>

<dialog id="campaignWizardDialog" class="app-dialog wide" aria-labelledby="wizTitle">
    <div class="dialog-header">
        <h1 id="wizTitle" class="dialog-title">New Voice Campaign</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/campaigns/create" enctype="multipart/form-data" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <?php if ($selectedDept !== null): ?>
            <input type="hidden" name="department" value="<?= $e((string) $selectedDept['name']) ?>">
        <?php endif; ?>
        <input type="hidden" name="contact_ids_json" id="wizContactIdsJson" value="[]">
        <input type="hidden" name="source_selection" id="wizSourceSelection" value="">

        <div class="dialog-body">
            <ol class="campaign-wizard-steps" aria-label="Campaign setup steps">
                <li class="is-current" aria-current="step"><span>1</span> Department &amp; data</li>
                <li><span>2</span> Preview contacts</li>
                <li><span>3</span> Agent &amp; launch</li>
            </ol>
            <div id="wizStep1">
                <?php if ($selectedDept === null): ?>
                    <div class="field">
                        <label for="wizDept">Department *</label>
                        <select id="wizDept" name="department" class="form-control" required>
                            <option value="">-- Choose Department --</option>
                            <?php foreach ($departments as $d): ?>
                                <?php if (!RbacPolicy::canAccessDepartment($user, (int) $d['id'])) continue; ?>
                                <option value="<?= $e((string) $d['name']) ?>" <?= (($prefilledContacts[0]['department_name'] ?? '') === $d['name']) ? 'selected' : '' ?>><?= $e((string) $d['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                <?php endif; ?>
                <div class="field">
                    <label for="wizDataType">Lead Data Source *</label>
                    <select id="wizDataType" name="data_type" class="form-control" required>
                        <option value="">-- Choose Data Channel --</option>
                        <option value="All Department Contacts">All callable contacts in department (latest 500)</option>
                        <?php foreach (SourceCatalog::CANONICAL_SOURCES as $src): ?>
                            <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                        <?php endforeach; ?>
                        <option value="Selected Contacts">Selected Contacts from Directory</option>
                        <option value="CSV Upload">Upload a CSV file</option>
                    </select>
                </div>
                <div id="wizCsvUpload" class="hidden">
                    <div class="grid-2">
                        <div class="field">
                            <label for="campaignCsvFile">Campaign CSV (.csv, max 5 MB) *</label>
                            <input id="campaignCsvFile" name="campaign_csv_file" type="file" accept=".csv,.txt,text/csv" class="form-control">
                        </div>
                        <div class="field">
                            <label for="campaignCsvDefaultSource">Fallback source for rows without Source</label>
                            <select id="campaignCsvDefaultSource" name="csv_default_source" class="form-control">
                                <?php foreach (SourceCatalog::CANONICAL_SOURCES as $src): ?>
                                    <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <p class="text-muted">Use Name and Phone columns. Email, City, Source, and Do Not Call are optional. Every row will go to this campaign's department. Rows marked Yes/1 in Do Not Call are excluded from dialing.</p>
                    <a href="/upload?download_template=1" class="btn btn-secondary btn-sm" target="_blank" rel="noopener">Download CSV template</a>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="wizName">Campaign Name *</label>
                        <input id="wizName" name="name" type="text" class="form-control" required maxlength="150">
                    </div>
                    <div class="field">
                        <label for="wizAudience">Target Audience *</label>
                        <input id="wizAudience" name="target_audience" type="text" class="form-control" required maxlength="150">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="wizLimit">Daily Limit</label>
                        <input id="wizLimit" name="daily_limit" type="number" class="form-control" value="250" min="1" max="100000">
                    </div>
                    <div class="field">
                        <label for="wizConc">Concurrency</label>
                        <input id="wizConc" name="concurrency" type="number" class="form-control" value="3" min="1" max="50">
                    </div>
                </div>
                <div class="grid-2">
                    <div class="field">
                        <label for="wizRetry">Retry Attempts</label>
                        <input id="wizRetry" name="retry_attempts" type="number" class="form-control" value="1" min="1" max="10">
                    </div>
                    <div class="field">
                        <label for="wizDelay">Retry Delay (Hours)</label>
                        <input id="wizDelay" name="retry_delay_hours" type="number" class="form-control" value="24" min="1" max="720">
                    </div>
                </div>
            </div>

            <div id="wizStep2" class="hidden">
                <strong id="wizContactCount">0 contacts loaded</strong>
                <div id="wizContactsPreview" class="software-card mt-12"></div>
            </div>

            <div id="wizStep3" class="hidden">
                <p>Department: <strong id="wizRevDepartment"></strong></p>
                <p>Default agent: <strong id="wizRevAgent"></strong></p>
                <p>Name: <strong id="wizRevName"></strong></p>
                <p>Data Source: <strong id="wizRevSource"></strong></p>
                <p>Contacts Enrolled: <strong id="wizRevCount"></strong></p>
                <div class="field mt-12">
                    <label for="wizAgentSelect">Vozon agent for this campaign</label>
                    <select id="wizAgentSelect" name="launch_agent_id" class="form-control"></select>
                    <span id="wizAgentError" class="field-error"></span>
                    <p class="text-muted">The department agent is selected automatically. Calls start only after you choose Create &amp; Launch and only within IST calling hours.</p>
                </div>
            </div>
        </div>

        <div class="dialog-footer">
            <button type="button" id="wizBack" class="btn btn-secondary hidden">Back</button>
            <button type="button" id="wizNext" class="btn btn-primary">Next</button>
            <button type="submit" id="wizSaveDraft" name="campaign_action" value="draft" class="btn btn-secondary hidden">Save Draft</button>
            <button type="submit" id="wizSubmit" name="campaign_action" value="launch" class="btn btn-success hidden">Create &amp; Launch</button>
        </div>
    </form>
</dialog>

<dialog id="launchCampaignDialog" class="app-dialog" aria-labelledby="launchDlgTitle">
    <div class="dialog-header">
        <h1 id="launchDlgTitle" class="dialog-title">Confirm &amp; Launch Campaign</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/campaigns/launch" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="campaign_id" id="launchCampId">
        <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? '')) ?>">
        <div class="dialog-body">
            <p>Campaign: <strong id="launchCampName"></strong> (<span id="launchCampContacts"></span>)</p>
            <p>Department: <strong id="launchCampDepartment"></strong></p>
            <div class="field mt-12">
                <label for="launchAgentSelect">Vozon Agent (department default selected) *</label>
                <select id="launchAgentSelect" name="launch_agent_id" class="form-control" required></select>
                <span id="launchAgentError" class="field-error"></span>
            </div>
            <p class="text-muted">Calls use the phone number configured for the selected Vozon agent and run inside IST calling hours.</p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-success">Launch Campaign</button>
        </div>
    </form>
</dialog>

<dialog id="editCampaignDialog" class="app-dialog" closedby="any" aria-labelledby="editCampTitle">
    <div class="dialog-header">
        <h1 id="editCampTitle" class="dialog-title">Edit Campaign</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/campaigns/edit" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="campaign_id" id="editCampId">
        <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? '')) ?>">
        <div class="dialog-body">
            <div class="field"><label for="editCampName">Name *</label><input id="editCampName" name="name" class="form-control" required></div>
            <div class="field"><label for="editCampAudience">Audience *</label><input id="editCampAudience" name="target_audience" class="form-control" required></div>
            <div class="grid-2">
                <div class="field"><label for="editCampLimit">Daily Limit</label><input id="editCampLimit" name="daily_limit" type="number" class="form-control" min="1"></div>
                <div class="field"><label for="editCampConcurrency">Concurrency</label><input id="editCampConcurrency" name="concurrency" type="number" class="form-control" min="1" max="50"></div>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Save</button>
        </div>
    </form>
</dialog>

<dialog id="scheduleCampaignDialog" class="app-dialog" closedby="any" aria-labelledby="schedCampTitle">
    <div class="dialog-header">
        <h1 id="schedCampTitle" class="dialog-title">Schedule Launch (IST)</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/campaigns/schedule" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="campaign_id" id="schedCampId">
        <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? '')) ?>">
        <div class="dialog-body">
            <p class="mb-12">Schedule <strong id="schedCampName"></strong> for <strong id="schedCampDepartment"></strong>:</p>
            <div class="grid-2">
                <div class="field"><label for="schedDate">Date (IST)</label><input id="schedDate" name="schedule_date" type="date" class="form-control" value="<?= date('Y-m-d', strtotime('+1 day')) ?>" required></div>
                <div class="field"><label for="schedTime">Time (IST)</label><input id="schedTime" name="schedule_time" type="time" class="form-control" value="10:00" required></div>
            </div>
            <div class="field mt-12">
                <label for="scheduleAgentSelect">Vozon Agent (department default selected) *</label>
                <select id="scheduleAgentSelect" name="schedule_agent_id" class="form-control" required></select>
                <span id="scheduleAgentError" class="field-error"></span>
            </div>
            <p class="text-muted">Calls use the phone number configured for the selected Vozon agent.</p>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Schedule</button>
        </div>
    </form>
</dialog>
