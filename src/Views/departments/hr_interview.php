<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$canEdit = RbacPolicy::can($user, 'interviews.edit');
$canCall = RbacPolicy::can($user, 'leads.call');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');

$stageFilter = (string) ($stageFilter ?? '');
$sourceFilter = (string) ($sourceFilter ?? '');
$scheduledDate = (string) ($scheduledDate ?? '');
$calMonth = (string) ($calMonth ?? substr(Clock::istTodayDate(), 0, 7));
$calendarDays = $calendarDays ?? [];
$recentCalls = $recentCalls ?? [];
$search = (string) ($search ?? '');

$currentParams = array_filter([
    'name' => 'HR Interview',
    'stage' => $stageFilter,
    'source' => $sourceFilter,
    'scheduled_date' => $scheduledDate,
    'q' => $search,
], static fn (string $v): bool => $v !== '');
$currentUrl = '/department?' . http_build_query($currentParams);
$filterUrl = static function (array $overrides = [], array $remove = []) use ($currentParams): string {
    $params = $currentParams;
    foreach ($remove as $key) {
        unset($params[$key]);
    }
    foreach ($overrides as $key => $value) {
        if ($value === '') {
            unset($params[$key]);
        } else {
            $params[$key] = $value;
        }
    }
    return '/department?' . http_build_query($params);
};
$yesterdayIst = Clock::istNow()->modify('-1 day')->format('Y-m-d');

$callableCount = 0;
foreach ($interviews as $ivRow) {
    if ((int) ($ivRow['do_not_call'] ?? 0) === 0) {
        $callableCount++;
    }
}
$defaultCampName = 'HR Interview Follow-up'
    . ($stageFilter !== '' ? ' · ' . $stageFilter : '')
    . ' · ' . Clock::formatUtcToIst(Clock::utcNow(), 'd M H:i');
$boundAgentId = (string) ($dept['vozon_agent_id'] ?? '');
?>
<div class="la-header">
    <div>
        <div class="la-eyebrow">INTERVIEW SCHEDULING</div>
        <h1>HR Interview Lead Analysis &amp; Calendar</h1>
        <p class="la-subtitle">Schedule candidate interviews, track each interview status, and review upcoming appointments.</p>
    </div>
    <div class="header-actions">
        <a href="/department?name=HR+Calling" class="btn btn-secondary">← HR Calling</a>
        <a href="/" class="btn btn-secondary">Performance Matrices</a>
        <?php if ($canLaunch): ?>
            <button type="button" id="btnOpenCallBatch" class="btn la-btn-call" data-default-count="<?= $callableCount ?>">
                <span class="dot dot-warning"></span>
                Bulk Call (<span id="callBatchCountBadge"><?= $callableCount ?></span>)
            </button>
        <?php endif; ?>
    </div>
</div>

<?php if (!empty($syncStatus['error'])): ?>
    <p class="hr-sync-warning" role="status">Call sync unavailable; interview counts show saved records.</p>
<?php endif; ?>

<!-- Toolbar Card with colored-dot Stage Pills & Date Filter -->
<section class="la-toolbar-card">
    <div class="la-toolbar-row">
        <div class="la-pill-group">
            <a href="<?= $e($filterUrl([], ['stage'])) ?>" class="la-pill <?= $stageFilter === '' ? 'active' : '' ?>">
                All <span class="la-pill-cnt"><?= (int) $counts['Total Interview'] ?></span>
            </a>
            <?php
            $pillDefs = [
                'Pending Scheduling' => ['cnt' => (int) $counts['Pending Scheduling'], 'dot' => 'dot-warning'],
                'Scheduled' => ['cnt' => (int) $counts['Scheduled'], 'dot' => 'dot-info'],
                'Today Final Confirmed' => ['cnt' => (int) $counts['Today Final Confirmed'], 'dot' => 'dot-success'],
                'Next Followup' => ['cnt' => (int) $counts['Next Followup'], 'dot' => 'dot-warning'],
                'Old Pending' => ['cnt' => (int) $counts['Old Pending'], 'dot' => 'dot-warning'],
                'Cancelled' => ['cnt' => (int) $counts['Cancelled'], 'dot' => 'dot-danger'],
            ];
            foreach ($pillDefs as $stName => $meta): ?>
                <a href="<?= $e($filterUrl(['stage' => $stName], $stName === 'Pending Scheduling' ? ['scheduled_date'] : [])) ?>" class="la-pill <?= $stageFilter === $stName ? 'active' : '' ?>">
                    <span class="dot <?= $meta['dot'] ?>"></span>
                    <span><?= $e($stName) ?></span>
                    <span class="la-pill-cnt"><?= $meta['cnt'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="la-toolbar-row" aria-label="Interview date shortcuts">
        <div class="la-pill-group">
            <span class="text-muted">Scheduled date:</span>
            <a href="<?= $e($filterUrl([], ['scheduled_date'])) ?>" class="la-pill <?= $scheduledDate === '' ? 'active' : '' ?>">All dates</a>
            <a href="<?= $e($filterUrl(['scheduled_date' => Clock::istTodayDate()], $stageFilter === 'Pending Scheduling' ? ['stage'] : [])) ?>" class="la-pill <?= $scheduledDate === Clock::istTodayDate() ? 'active' : '' ?>">Interviews Today · <?= $e(Clock::istTodayDate()) ?></a>
            <a href="<?= $e($filterUrl(['scheduled_date' => $yesterdayIst], $stageFilter === 'Pending Scheduling' ? ['stage'] : [])) ?>" class="la-pill <?= $scheduledDate === $yesterdayIst ? 'active' : '' ?>">Interviews Yesterday · <?= $e($yesterdayIst) ?></a>
        </div>
    </div>

    <search>
        <form method="GET" action="/department" class="la-search-row">
            <input type="hidden" name="name" value="HR Interview">
            <div class="la-search-input-wrap">
                <input id="ivSearchQ" name="q" type="search" value="<?= $e($search) ?>" class="form-control" placeholder="Search candidate, phone, city, notes...">
            </div>
            <input id="ivScheduledDate" name="scheduled_date" type="date" value="<?= $e($scheduledDate) ?>" class="form-control" aria-label="Interview scheduled date">
            <select id="ivSourceSel" name="source" class="form-control" aria-label="Source">
                <option value="">All Sources</option>
                <?php foreach ($sources as $src): ?>
                    <option value="<?= $e($src) ?>" <?= $sourceFilter === $src ? 'selected' : '' ?>><?= $e($src) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="ivStageSel" name="stage" class="form-control" aria-label="Stage">
                <option value="">All Stages</option>
                <?php foreach ($stages as $st): ?>
                    <option value="<?= $e($st) ?>" <?= $stageFilter === $st ? 'selected' : '' ?>><?= $e($st) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary">Filter</button>
            <a href="/department?name=HR+Interview" class="btn btn-secondary">Reset</a>
        </form>
    </search>
</section>

<?php if ($scheduledDate !== '' && $interviewBoard['total'] === 0): ?>
    <div class="hr-scope-bar" role="status">
        <span>No interviews are scheduled for <?= $e($scheduledDate) ?>. <?= (int) ($pendingInterviewCount ?? 0) ?> candidate(s) still need an interview date.</span>
        <a href="<?= $e($filterUrl(['stage' => 'Pending Scheduling'], ['scheduled_date'])) ?>">View candidates needing scheduling</a>
    </div>
<?php endif; ?>

<?php $interviewMetrics = [
    ['Total Interested Interview Candidates', (int) ($interviewBoard['interested'] ?? 0), 'Interested in selected view · ' . (int) ($counts['Interested Candidates'] ?? 0) . ' across all dates', 'rose'],
    ['Call Received', (int) ($interviewCallAll['Call Received'] ?? 0), 'Received calls for selected candidates', 'cyan'],
    ['Today Call Not Received', max(0, (int) ($interviewCallToday['total'] ?? 0) - (int) ($interviewCallToday['Call Received'] ?? 0) - (int) ($interviewCallToday['Pending Call'] ?? 0)), 'Finished calls today not answered · IST', 'yellow'],
    [$scheduledDate !== '' ? 'Interviews on Selected Date' : 'Today Total Interview', (int) ($interviewBoard['scheduled'] ?? 0), ($scheduledDate !== '' ? $scheduledDate : Clock::istTodayDate()) . ' · scheduled interviews', 'indigo'],
    [$scheduledDate !== '' ? 'Confirmed on Selected Date' : 'Today Final Confirmation Interview', (int) ($interviewBoard['confirmed'] ?? 0), 'Confirmed interviews in selected view', 'amber'],
    ['Cancel Interview', (int) ($interviewBoard['cancelled'] ?? 0), 'Cancelled interviews in selected view', 'pink'],
    ['Old Pending Interview', (int) ($interviewBoard['old_pending'] ?? 0), 'Old pending in selected view', 'yellow'],
    ['Next Followup Interview', (int) ($interviewBoard['next_followup'] ?? 0), 'Follow-ups in selected view', 'cyan'],
]; ?>
<section class="hr-report-grid" aria-label="HR Interview report">
    <?php foreach ($interviewMetrics as [$label, $value, $description, $color]): ?>
        <div class="hr-report-metric">
            <div class="hr-report-label hr-report-<?= $color ?>"><?= $e($label) ?></div>
            <div class="hr-report-value"><?= $value ?></div>
            <div class="hr-report-note"><?= $e($description) ?></div>
        </div>
    <?php endforeach; ?>
</section>

<section class="la-kpi-strip interview-schedule-kpis" aria-label="Interview schedule summary">
    <?php foreach ([
        ['value' => $counts['Total Interview'], 'label' => 'IN INTERVIEW PIPELINE', 'meta' => 'routed interview records', 'color' => 'blue'],
        ['value' => $counts['Today Total'], 'label' => 'SCHEDULED TODAY', 'meta' => Clock::istTodayDate() . ' · IST', 'color' => 'cyan'],
        ['value' => $counts['Pending Scheduling'], 'label' => 'NEEDS SCHEDULING', 'meta' => 'no interview slot saved', 'color' => 'amber'],
        ['value' => $counts['Today Final Confirmed'], 'label' => 'CONFIRMED TODAY', 'meta' => 'confirmed interview stage', 'color' => 'emerald'],
        ['value' => $counts['Next Followup'], 'label' => 'NEXT FOLLOW-UP', 'meta' => 'needs another contact', 'color' => 'cyan'],
        ['value' => $counts['Cancelled'], 'label' => 'CANCELLED', 'meta' => 'cancelled interviews', 'color' => 'rose'],
    ] as $metric): ?>
        <div class="la-kpi kpi-top-<?= $metric['color'] ?>">
            <div class="la-kpi-lbl"><?= $e($metric['label']) ?></div>
            <div class="la-kpi-val"><?= (int) $metric['value'] ?></div>
            <div class="la-kpi-meta"><?= $e($metric['meta']) ?></div>
        </div>
    <?php endforeach; ?>
</section>

<!-- Monthly Interview Schedule Calendar -->
<?php
$calBaseParams = $currentParams;
if ($stageFilter === 'Today Total' || $stageFilter === 'Pending Scheduling') { unset($calBaseParams['stage']); }
$calDateParam = 'scheduled_date';
$selectedDate = $scheduledDate;
$calTitle = 'Interview Schedule Calendar';
$calHint = 'Choose a date to see its interviews, then use Schedule / Edit on a candidate to set the time and status.';
require __DIR__ . '/_calendar.php';
?>

<section class="software-card flush">
        <div class="pagination">
            <div>
                <strong><?= count($interviews) ?> interview record(s)</strong>
                <?php if ($scheduledDate !== ''): ?>
                    <span class="la-chip la-chip-blue">Date: <?= $e($scheduledDate) ?></span>
                <?php endif; ?>
            </div>
            <span class="text-muted">Tick rows or use <strong>Bulk Call</strong> above for follow-up calls</span>
        </div>
    <div tabindex="0" role="region" aria-labelledby="ivTableCaption" class="table-wrapper responsive-stack">
        <table class="la-table">
            <caption id="ivTableCaption" class="visually-hidden">HR Interview pipeline</caption>
            <thead>
                <tr>
                    <th><input type="checkbox" id="selectVisibleContacts" aria-label="Select all visible candidates"></th>
                    <th>Candidate</th>
                    <th>Source</th>
                    <th>Stage</th>
                    <th>Scheduled</th>
                    <th>HR Call Recording &amp; Transcript</th>
                    <th>Notes</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($interviews === []): ?>
                    <tr><td colspan="8">No candidates found in this stage or date.</td></tr>
                <?php else: ?>
                    <?php foreach ($interviews as $iv):
                        $lid = (int) $iv['lead_id'];
                        $displayStage = (string) $iv['stage'] === 'Today Total' ? 'Scheduled' : (string) $iv['stage'];
                        $ivForEdit = $iv;
                        $ivForEdit['stage'] = $displayStage;
                        $ivJson = Sanitizer::jsonForScript($ivForEdit);
                        $waDigits = PhoneNormalizer::whatsappDigits((string) $iv['phone']);
                        $effectiveTranscript = trim((string) ($iv['transcript'] ?: ($iv['call_transcription'] ?? '')));
                        $transcriptTurns = CallClassifier::parseTurnsFromRaw($effectiveTranscript);
                        $hasRecording = !empty($iv['call_id']) && (!empty($iv['call_recording_url']) || !empty($iv['recording_url']));
                        $leadPayload = Sanitizer::jsonForScript([
                            'id' => $lid,
                            'name' => $iv['name'],
                            'phone_e164' => $iv['phone'],
                            'city' => $iv['city'],
                            'source' => $iv['source'],
                            'interest_summary' => $iv['interest_summary'] ?? '',
                            'ai_notes' => $iv['ai_notes'] ?? '',
                            'transcript' => $effectiveTranscript,
                            'transcript_turns' => $transcriptTurns,
                            'has_recording' => $hasRecording,
                            'call_id' => !empty($iv['call_id']) ? (int) $iv['call_id'] : null,
                        ]);
                        $dotCls = match ($displayStage) {
                            'Today Final Confirmed' => 'pill-dot-success',
                            'Cancelled' => 'pill-dot-danger',
                            'Old Pending', 'Next Followup' => 'pill-dot-warning',
                            default => 'pill-dot-info',
                        };
                        ?>
                        <tr>
                            <td data-label="Select">
                                <input
                                    type="checkbox"
                                    class="contact-select-check"
                                    value="<?= $lid ?>"
                                    data-phone="<?= $e((string) $iv['phone']) ?>"
                                    data-name="<?= $e((string) $iv['name']) ?>"
                                    data-dnc="<?= (int) ($iv['do_not_call'] ?? 0) === 1 ? '1' : '0' ?>"
                                    aria-label="Select <?= $e((string) $iv['name']) ?>"
                                >
                            </td>
                            <td data-label="Candidate">
                                <strong class="mono"><?= $e((string) $iv['phone']) ?></strong>
                                <div class="text-muted"><?= $e((string) $iv['name']) ?><?= !empty($iv['city']) ? ' · ' . $e((string) $iv['city']) : '' ?></div>
                            </td>
                            <td data-label="Source"><span class="badge badge-info"><?= $e((string) $iv['source']) ?></span></td>
                            <td data-label="Stage"><span class="stage-pill <?= $dotCls ?>"><i class="dot"></i> <?= $e($displayStage) ?></span></td>
                            <td data-label="Scheduled" class="mono"><?= $e(trim(((string) $iv['scheduled_date']) . ' ' . substr((string) $iv['scheduled_time'], 0, 5))) ?></td>
                            <td data-label="Recording">
                                <?php if ($transcriptTurns !== [] || $hasRecording): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">
                                        <?= $hasRecording ? '▶ Audio &amp; Transcript' : 'View Transcript' ?>
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted"><?= $e((string) ($iv['call_status'] ?? 'Routed')) ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Notes"><?= $e((string) $iv['interview_notes']) ?></td>
                            <td data-label="Actions">
                                <div class="flex-gap">
                                    <?php if ($canEdit): ?>
                                        <button type="button" class="btn btn-secondary btn-sm" data-edit-interview="<?= $e($ivJson) ?>">Schedule / Edit</button>
                                    <?php endif; ?>
                                    <?php if ($canCall && (int) ($iv['do_not_call'] ?? 0) === 0): ?>
                                        <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="HR Interview" data-lead-name="<?= $e((string) $iv['name']) ?>" data-lead-phone="<?= $e((string) $iv['phone']) ?>">Call</button>
                                    <?php endif; ?>
                                    <?php if ($waDigits !== ''): ?>
                                        <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm">WhatsApp</a>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>

<!-- Interview Edit Dialog -->
<dialog id="interviewEditDialog" class="app-dialog" closedby="any" aria-labelledby="ivEditTitle">
    <div class="dialog-header">
        <h1 id="ivEditTitle" class="dialog-title">Update Interview</h1>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/interviews/update" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="interview_id" id="ivEditId">
        <input type="hidden" name="return_stage" value="<?= $e($stageFilter) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="field">
                <label for="ivEditStage">Pipeline Stage *</label>
                <select id="ivEditStage" name="stage" class="form-control" required>
                    <?php foreach ($stages as $st): ?>
                        <option value="<?= $e($st) ?>"><?= $e($st) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid-2">
                <div class="field"><label for="ivEditDate">Date</label><input id="ivEditDate" name="scheduled_date" type="date" class="form-control"></div>
                <div class="field"><label for="ivEditTime">Time</label><input id="ivEditTime" name="scheduled_time" type="time" class="form-control"></div>
            </div>
            <div class="field">
                <label for="ivEditNotes">Interview Notes</label>
                <textarea id="ivEditNotes" name="interview_notes" rows="3" class="form-control"></textarea>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Save Changes</button>
        </div>
    </form>
</dialog>

<!-- Call Batch Dialog for HR Interview Reminder / Follow-up Calls -->
<dialog id="deptCallBatchDialog" class="app-dialog" closedby="any" aria-labelledby="deptCallBatchTitle">
    <div class="dialog-header">
        <div>
            <h1 id="deptCallBatchTitle" class="dialog-title">Start Interview Follow-Up Calls</h1>
            <div class="text-muted">HR Interview · Window <?= $e((string) ($dept['calling_start'] ?? '09:00')) ?>–<?= $e((string) ($dept['calling_end'] ?? '18:00')) ?> IST</div>
        </div>
        <button type="button" class="btn btn-secondary btn-sm" data-close-dialog>Close</button>
    </div>
    <form method="POST" action="/department/call-batch" data-validate="true">
        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
        <input type="hidden" name="department" value="HR Interview">
        <input type="hidden" name="selected_ids" id="callBatchSelectedIds" value="[]">
        <input type="hidden" name="filter_stage" value="<?= $e($stageFilter) ?>">
        <input type="hidden" name="filter_source" value="<?= $e($sourceFilter) ?>">
        <input type="hidden" name="filter_q" value="<?= $e($search) ?>">
        <input type="hidden" name="filter_scheduled_date" value="<?= $e($scheduledDate) ?>">
        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
        <div class="dialog-body">
            <div class="software-card">
                <strong id="callBatchSummary">All <?= $callableCount ?> filtered candidate(s) auto-selected</strong>
                <div id="callBatchNumbersPreview" class="text-muted mono mt-12"></div>
            </div>
            <div class="field">
                <label for="cbName">Batch Name *</label>
                <input id="cbName" name="campaign_name" type="text" class="form-control" required maxlength="150" value="<?= $e($defaultCampName) ?>">
            </div>
            <div class="field">
                <label for="cbAgentSelect">Vozon AI Voice Agent *</label>
                <select id="cbAgentSelect" name="launch_agent_id" class="form-control department-agent-select" data-selected="<?= $e($boundAgentId) ?>">
                    <option value="<?= $e($boundAgentId) ?>">Loading Vozon agents...</option>
                </select>
            </div>
            <div class="grid-2">
                <div class="field">
                    <label for="cbConcurrency">Concurrency</label>
                    <input id="cbConcurrency" name="concurrency" type="number" min="1" max="10" value="3" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbDailyLimit">Daily Limit</label>
                    <input id="cbDailyLimit" name="daily_limit" type="number" min="1" max="5000" value="250" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbRetries">Retry Attempts</label>
                    <input id="cbRetries" name="retry_attempts" type="number" min="0" max="5" value="1" class="form-control" required>
                </div>
                <div class="field">
                    <label for="cbRetryDelay">Retry After (Hours)</label>
                    <input id="cbRetryDelay" name="retry_delay_hours" type="number" min="1" max="168" value="24" class="form-control" required>
                </div>
            </div>
        </div>
        <div class="dialog-footer">
            <button type="button" class="btn btn-secondary" data-close-dialog>Cancel</button>
            <button type="submit" class="btn btn-primary">Launch &amp; Call Now</button>
        </div>
    </form>
</dialog>

<?php require __DIR__ . '/_transcript_modal.php'; ?>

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
