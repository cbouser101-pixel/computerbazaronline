<?php
declare(strict_types=1);

use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$kpis = $result['kpis'];
$rows = $result['rows'];
$total = (int) $result['total'];
$cities = $result['cities'];
$phoneCallCounts = $phoneCallCounts ?? [];
$canCreate = RbacPolicy::can($user, 'leads.create');
$canEdit = RbacPolicy::can($user, 'leads.edit');
$canDelete = RbacPolicy::can($user, 'leads.delete');
$canCall = RbacPolicy::can($user, 'leads.call');
$canCamp = RbacPolicy::can($user, 'campaigns.manage');
?>
<div class="page-header">
    <div>
        <h1><?= $e($selectedDept ? ((string) $selectedDept['name'] . ' Directory') : 'All Contacts Directory') ?></h1>
        <p>Filter, review call transcripts &amp; recordings, schedule follow-ups, or launch campaigns.</p>
    </div>
    <div class="header-actions">
        <a href="/contacts?<?= $e(http_build_query(array_merge($_GET, ['department' => $deptParam, 'export' => 'filtered']))) ?>" class="btn btn-secondary">Export Filtered CSV</a>
        <a href="/contacts?department=<?= rawurlencode($deptParam) ?>&amp;export=full" class="btn btn-secondary">Export All CSV</a>
        <?php if ($selectedDept && $canEdit): ?>
            <form method="POST" action="/contacts/followups" class="inline-form" data-confirm="Queue 2-day follow-ups for Not Interested contacts in <?= $e((string) $selectedDept['name']) ?>?">
                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                <input type="hidden" name="department" value="<?= $e((string) $selectedDept['name']) ?>">
                <button type="submit" class="btn btn-warning">Queue 2-Day Follow-Ups</button>
            </form>
        <?php endif; ?>
        <?php if ($canCreate): ?>
            <button type="button" class="btn btn-primary" data-open-dialog="quickAddLeadDialog">+ Add Contact</button>
        <?php endif; ?>
    </div>
</div>

<div class="kpi-grid">
    <div class="kpi-card"><span class="kpi-label">Total Contacts</span><div class="kpi-value"><?= $kpis['total'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Interview Interested</span><div class="kpi-value"><?= $kpis['interested'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Not Interested</span><div class="kpi-value"><?= $kpis['not_interested'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Follow-Ups Scheduled</span><div class="kpi-value"><?= $kpis['followups'] ?></div></div>
    <div class="kpi-card"><span class="kpi-label">Auto-Calls Queued</span><div class="kpi-value"><?= $kpis['queued'] ?></div></div>
</div>

<section class="software-card">
    <search>
        <form method="GET" action="/contacts" class="filter-bar">
            <?php if (RbacPolicy::isAdmin($user)): ?>
            <div class="field">
                <label for="fDept">Department</label>
                <select id="fDept" name="department" class="form-control">
                    <option value="all" <?= $deptParam === 'all' ? 'selected' : '' ?>>All Departments</option>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= $e((string) $d['name']) ?>" <?= $deptParam === $d['name'] ? 'selected' : '' ?>><?= $e((string) $d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php else: ?>
                <input type="hidden" name="department" value="<?= $e($deptParam) ?>">
            <?php endif; ?>
            <div class="field">
                <label for="fQ">Search</label>
                <input id="fQ" name="q" type="search" value="<?= $e((string) $filters['q']) ?>" class="form-control" placeholder="Name, phone, email..." spellcheck="false">
            </div>
            <div class="field">
                <label for="fSource">Source</label>
                <select id="fSource" name="source" class="form-control">
                    <option value="">All Sources</option>
                    <?php foreach ($sources as $src): ?>
                        <option value="<?= $e($src) ?>" <?= $filters['source'] === $src ? 'selected' : '' ?>><?= $e($src) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="fStatus">Call Status</label>
                <select id="fStatus" name="status" class="form-control">
                    <option value="">All Statuses</option>
                    <?php foreach (StageCatalog::CALL_STATUSES as $st): ?>
                        <option value="<?= $e($st) ?>" <?= $filters['status'] === $st ? 'selected' : '' ?>><?= $e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="fCity">City</label>
                <select id="fCity" name="city" class="form-control">
                    <option value="">All Cities</option>
                    <?php foreach ($cities as $ct): ?>
                        <option value="<?= $e($ct) ?>" <?= $filters['city'] === $ct ? 'selected' : '' ?>><?= $e($ct) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="fFrom">Added From (IST)</label>
                <input id="fFrom" name="date_from" type="date" value="<?= $e((string) $filters['date_from']) ?>" class="form-control">
            </div>
            <div class="field">
                <label for="fTo">Added To (IST)</label>
                <input id="fTo" name="date_to" type="date" value="<?= $e((string) $filters['date_to']) ?>" class="form-control">
            </div>
            <div class="field">
                <label for="fSort">Sort</label>
                <select id="fSort" name="sort" class="form-control">
                    <option value="id_desc" <?= $filters['sort'] === 'id_desc' ? 'selected' : '' ?>>Newest</option>
                    <option value="id_asc" <?= $filters['sort'] === 'id_asc' ? 'selected' : '' ?>>Oldest</option>
                    <option value="name_asc" <?= $filters['sort'] === 'name_asc' ? 'selected' : '' ?>>Name A-Z</option>
                    <option value="duration_desc" <?= $filters['sort'] === 'duration_desc' ? 'selected' : '' ?>>Duration</option>
                </select>
            </div>
            <div class="flex-gap">
                <button type="submit" class="btn btn-primary">Apply</button>
                <a href="/contacts?department=<?= rawurlencode($deptParam) ?>" class="btn btn-secondary">Reset</a>
            </div>
        </form>
    </search>
</section>

<section class="software-card flush">
    <div class="pagination">
        <span>Showing <strong><?= $total === 0 ? 0 : (($page - 1) * $perPage + 1) ?>–<?= min($page * $perPage, $total) ?></strong> of <strong><?= $total ?></strong> contacts</span>
        <div class="flex-gap">
            <?php if ($selectedDept && $canCamp): ?>
                <button type="button" id="btnCreateCampaignFromSelected" class="btn btn-primary btn-sm">Create Campaign from Selected</button>
            <?php endif; ?>
        </div>
    </div>

    <form id="campaignPrefillForm" method="POST" action="/contacts/campaign-prefill" class="hidden">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="<?= $e((string) ($selectedDept['name'] ?? 'HR Calling')) ?>">
        <input type="hidden" name="selected_ids" id="campaignPrefillIds" value="[]">
    </form>

    <div tabindex="0" role="region" aria-labelledby="contactsDirCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="contactsDirCaption" class="visually-hidden">Contacts directory</caption>
            <thead>
                <tr>
                    <th><input type="checkbox" id="selectVisibleContacts" aria-label="Select all visible contacts"></th>
                    <th>Source &amp; Dept</th>
                    <th>Candidate</th>
                    <th>Call Outcome</th>
                    <th>AI Summary &amp; Follow-Up</th>
                    <th>Transcript</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr><td colspan="7">No matching contacts found.</td></tr>
                <?php else: ?>
                    <?php foreach ($rows as $l):
                        $lid = (int) $l['id'];
                        $st = (string) $l['call_status'];
                        $badgeClass = match ($st) {
                            'Interview Interested' => 'badge-success',
                            'Not Interested', 'Wrong Number', 'Call Failed' => 'badge-danger',
                            'Not Received' => 'badge-warning',
                            'Call Received' => 'badge-info',
                            default => 'badge-neutral',
                        };
                        $effectiveTranscript = trim((string) ($l['transcript'] ?: ($l['call_transcription'] ?? '')));
                        $transcriptTurns = CallClassifier::parseTurnsFromRaw($effectiveTranscript);
                        $hasRecording = !empty($l['call_id']) && (!empty($l['call_recording_url']) || !empty($l['recording_url']));
                        $leadPayload = Sanitizer::jsonForScript([
                            'id' => $lid,
                            'name' => $l['name'],
                            'phone_e164' => $l['phone_e164'],
                            'city' => $l['city'],
                            'source' => $l['source'],
                            'interest_summary' => $l['interest_summary'],
                            'ai_notes' => $l['ai_notes'],
                            'transcript' => $effectiveTranscript,
                            'transcript_turns' => $transcriptTurns,
                            'has_recording' => $hasRecording,
                            'call_id' => $l['call_id'] ? (int) $l['call_id'] : null,
                        ]);
                        ?>
                        <tr>
                            <td data-label="Select">
                                <input type="checkbox" class="contact-select-check" value="<?= $lid ?>" aria-label="Select <?= $e((string) $l['name']) ?>">
                                <div class="text-muted">#<?= $lid ?></div>
                            </td>
                            <td data-label="Source">
                                <span class="badge badge-info"><?= $e((string) $l['source']) ?></span>
                                <?php if (!empty($l['api_key_id']) || !empty($l['external_id'])): ?>
                                    <span class="badge badge-success">From CRM</span>
                                <?php endif; ?>
                                <div class="text-muted"><?= $e((string) $l['department_name']) ?></div>
                            </td>
                            <td data-label="Candidate">
                                <strong><?= $e((string) $l['name']) ?></strong>
                                <?php if ($l['name'] === 'Name unavailable' && $canEdit): ?>
                                    <form method="POST" action="/contacts/name" class="inline-form mt-12">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                        <input type="hidden" name="department" value="<?= $e((string) $l['department_name']) ?>">
                                        <input type="text" name="name" required maxlength="120" placeholder="Verified name" class="form-control">
                                        <button type="submit" class="btn btn-secondary btn-sm">Save</button>
                                    </form>
                                <?php endif; ?>
                                <?php
                                $contactPhoneKey = CallRepository::phoneLookupKey((string) $l['phone_e164']);
                                $contactPhoneCalls = $contactPhoneKey !== '' ? (int) ($phoneCallCounts[$contactPhoneKey] ?? 0) : 0;
                                ?>
                                <div class="phone-line-with-count">
                                    <span class="mono"><?= $e((string) $l['phone_e164']) ?></span>
                                    <span class="badge <?= $contactPhoneCalls > 0 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $contactPhoneCalls ?> <?= $contactPhoneCalls === 1 ? 'call' : 'calls' ?></span>
                                </div>
                                <div class="text-muted"><?= $e((string) ($l['city'] ?: 'City not specified')) ?></div>
                                <?php if ((int) $l['do_not_call'] === 1): ?>
                                    <span class="badge badge-danger">Do Not Call</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Outcome">
                                <?php
                                $isUncalledCrm = ($contactPhoneCalls === 0 && $st === 'Pending Call');
                                $outcomeDisplay = $isUncalledCrm ? 'Not Called' : $st;
                                ?>
                                <span class="badge <?= $isUncalledCrm ? 'badge-neutral' : $badgeClass ?>"><?= $e($outcomeDisplay) ?></span>
                                <?php if ((int) $l['call_duration'] > 0): ?>
                                    <div class="text-muted mono"><?= (int) $l['call_duration'] ?>s</div>
                                <?php endif; ?>
                            </td>
                            <td data-label="Summary">
                                <div><?= $e((string) ($l['interest_summary'] ?: ($l['ai_notes'] ?: 'Pending call'))) ?></div>
                                <?php if (!empty($l['follow_up_date'])): ?>
                                    <span class="badge badge-warning">Follow-up: <?= $e((string) $l['follow_up_date']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Transcript">
                                <?php if ($transcriptTurns !== [] || $hasRecording): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">
                                        <?= $hasRecording && $transcriptTurns !== [] ? 'Transcript &amp; Audio' : ($hasRecording ? 'Play Recording' : 'View Transcript') ?>
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted">None yet</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Actions">
                                <div class="flex-gap">
                                    <?php if ($canCall && (int) $l['do_not_call'] === 0): ?>
                                        <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-lead-name="<?= $e((string) $l['name']) ?>" data-lead-phone="<?= $e((string) $l['phone_e164']) ?>">AI Call</button>
                                    <?php endif; ?>
                                    <?php if ($canEdit): ?>
                                        <form method="POST" action="/contacts/dnc" class="inline-form">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                            <input type="hidden" name="department" value="<?= $e((string) $l['department_name']) ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm"><?= (int) $l['do_not_call'] === 1 ? 'Allow Calls' : 'Mark DNC' ?></button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($canDelete): ?>
                                        <form method="POST" action="/contacts/delete" class="inline-form" data-confirm="Archive contact #<?= $lid ?>?">
                                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                            <input type="hidden" name="department" value="<?= $e((string) $l['department_name']) ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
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
                    <a href="/contacts?<?= $e(http_build_query(array_merge($_GET, ['page' => $p]))) ?>" class="tab-link <?= $p === $page ? 'active' : '' ?>"><?= $p ?></a>
                <?php endfor; ?>
            </div>
        </div>
    <?php endif; ?>
</section>

<dialog id="quickAddLeadDialog" class="app-dialog" closedby="any" aria-labelledby="quickAddTitle">
    <div class="dialog-header">
        <h1 id="quickAddTitle" class="dialog-title">Add Contact Record</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/contacts/add" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <div class="dialog-body">
            <div class="field">
                <label for="addDept">Department *</label>
                <select id="addDept" name="department" class="form-control" required>
                    <?php foreach ($departments as $d): ?>
                        <option value="<?= $e((string) $d['name']) ?>" <?= ($selectedDept && $selectedDept['name'] === $d['name']) ? 'selected' : '' ?>><?= $e((string) $d['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="addSource">Source Channel *</label>
                <select id="addSource" name="source" class="form-control" required>
                    <?php foreach ($sources as $src): ?>
                        <option value="<?= $e($src) ?>"><?= $e($src) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label for="addName">Candidate Full Name *</label>
                <input id="addName" name="name" type="text" class="form-control" autocomplete="name" required autofocus maxlength="120">
            </div>
            <div class="field">
                <label for="addPhone">Phone Number *</label>
                <input id="addPhone" name="phone" type="tel" class="form-control" autocomplete="tel" required placeholder="+91 9820012345">
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="addCity">City</label>
                    <input id="addCity" name="city" type="text" class="form-control" maxlength="80">
                </div>
                <div class="field">
                    <label for="addEmail">Email</label>
                    <input id="addEmail" name="email" type="email" class="form-control" autocomplete="email" maxlength="150">
                </div>
            </div>
            <label class="inline-form">
                <input type="checkbox" name="auto_call" value="1" checked>
                <span>Queue automatic AI call (respecting department calling window)</span>
            </label>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Contact</button>
        </div>
    </form>
</dialog>

<dialog id="transcriptModal" class="app-dialog wide" closedby="any" aria-labelledby="tModalName">
    <div class="dialog-header">
        <div>
            <h1 id="tModalName" class="dialog-title">Candidate Transcript</h1>
            <div id="tModalMeta" class="text-muted"></div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog autofocus>Close</button>
    </div>
    <div class="dialog-body">
        <div class="software-card">
            <strong class="kpi-label">AI Summary</strong>
            <p id="tModalSummary" class="mt-12"></p>
        </div>
        <div id="tModalAudioBox" class="software-card hidden">
            <strong class="kpi-label mb-12">Call Recording</strong>
            <audio id="tModalAudio" controls preload="metadata" class="audio-player" data-audio-player></audio>
            <div class="flex-between mt-12">
                <span id="tModalAudioErr" class="text-muted audio-error-msg hidden"></span>
                <a id="tModalAudioDownload" href="#" class="btn btn-secondary btn-sm hidden">Download Audio</a>
            </div>
        </div>
        <div id="tModalTurns" class="transcript-thread"></div>
    </div>
</dialog>

<dialog id="aiCallDialog" class="app-dialog" aria-labelledby="aiCallName">
    <div class="dialog-header">
        <div>
            <h1 id="aiCallName" class="dialog-title">Triggering Call</h1>
            <div id="aiCallPhone" class="text-muted mono"></div>
        </div>
        <span id="aiCallTimer" class="badge badge-success mono">00:00</span>
    </div>
    <div class="dialog-body">
        <p id="aiCallStatus"><strong>Connecting...</strong></p>
        <p id="aiCallNotes" class="text-muted mt-12"></p>
        <div id="aiCallLiveBox" class="mt-12 hidden">
            <audio id="aiCallAudio" controls preload="metadata" class="audio-player mb-12 hidden" data-audio-player></audio>
            <div id="aiCallTurns" class="transcript-thread"></div>
        </div>
    </div>
    <div class="dialog-footer">
        <button type="button" class="btn btn-primary" data-close-dialog autofocus>Close</button>
    </div>
</dialog>
