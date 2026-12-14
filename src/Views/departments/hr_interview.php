<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$canEdit = RbacPolicy::can($user, 'interviews.edit');
$canCall = RbacPolicy::can($user, 'leads.call');
$canLaunch = RbacPolicy::can($user, 'campaigns.launch');
$canManageCampaigns = RbacPolicy::can($user, 'campaigns.manage');
$deptName = (string) ($dept['name'] ?? 'HR Interview');
$campaigns = $campaigns ?? [];

$stageFilter = (string) ($stageFilter ?? '');
$sourceFilter = (string) ($sourceFilter ?? '');
$scheduledDate = (string) ($scheduledDate ?? '');
$interestDate = (string) ($interestDate ?? '');
$callFilter = (string) ($callFilter ?? '');
$branchFilter = (string) ($branchFilter ?? '');
$branches = $branches ?? ['Azad Nagar', 'Sabzi Mandi'];
$recentCalls = $recentCalls ?? [];
$phoneCallCounts = $phoneCallCounts ?? [];
$search = (string) ($search ?? '');

$currentParams = array_filter([
    'name' => 'HR Interview',
    'stage' => $stageFilter,
    'source' => $sourceFilter,
    'branch' => $branchFilter,
    'scheduled_date' => $scheduledDate,
    'interest_date' => $interestDate,
    'call_filter' => $callFilter,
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
$todayIstDate = Clock::istTodayDate();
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
$boundAgentObj = null;
foreach ($vozonAgents ?? [] as $va) {
    if ((string) ($va['id'] ?? '') === $boundAgentId) {
        $boundAgentObj = $va;
        break;
    }
}
$boundAgentLabel = $boundAgentObj !== null ? (string) ($boundAgentObj['name'] ?? $boundAgentId) : 'HR INTERVIEW CALLING';
$boundAgentPhone = $boundAgentObj !== null ? trim((string) ($boundAgentObj['phone'] ?? '')) : '';
$effectiveDisplayPhone = $boundAgentPhone !== '' ? $boundAgentPhone : trim((string) ($sharedOutboundPhone ?? ''));
$hasOutboundPhone = $effectiveDisplayPhone !== '';
?>
<div class="la-header">
    <div>
        <div class="la-eyebrow">INTERVIEW PIPELINE</div>
        <h1>HR Interview Pipeline</h1>
        <p class="la-subtitle">Track candidate interviews, update statuses directly, and manage scheduled appointments.</p>
    </div>
    <div class="header-actions">
        <span class="stage-pill <?= $hasOutboundPhone ? 'pill-dot-info' : 'pill-dot-muted' ?>" title="<?= $hasOutboundPhone ? 'HR Interview agent &amp; connected outbound number' : 'No phone number connected to HR INTERVIEW CALLING yet — analysis &amp; pipeline active' ?>">
            <i class="dot"></i>
            <span>Agent: <strong><?= $e($boundAgentLabel) ?></strong> · <?= $hasOutboundPhone ? $e($effectiveDisplayPhone) : 'No number connected' ?></span>
        </span>
        <a href="/department?name=HR+Calling" class="btn btn-secondary">← HR Calling</a>
        <a href="/" class="btn btn-secondary">Performance Matrices</a>
        <button type="button" class="btn btn-secondary" data-open-dialog="deptCampaignDrawer">Campaigns (<?= count($campaigns) ?>)</button>
        <?php if ($canLaunch && $hasOutboundPhone): ?>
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
<?php if (!$hasOutboundPhone): ?>
    <div class="hr-scope-bar" role="status">
        <span><strong>Calling paused on HR Interview:</strong> No phone number is connected to <strong><?= $e($boundAgentLabel) ?></strong> in Vozon yet. Analyzed interested candidates and interview updates work normally; calling activates automatically once a number is connected.</span>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/_campaign_banner.php'; ?>

<!-- Compact Toolbar Card: Stage Pills, Date Shortcuts & Search -->
<section class="la-toolbar-card">
    <div class="la-toolbar-row">
        <div class="la-pill-group">
            <a href="<?= $e($filterUrl([], ['stage', 'call_filter'])) ?>" class="la-pill <?= $stageFilter === '' && $callFilter === '' ? 'active' : '' ?>">
                All <span class="la-pill-cnt"><?= (int) $counts['Total Interview'] ?></span>
            </a>
            <?php
            $pillDefs = [
                'Pending Scheduling' => ['cnt' => (int) $counts['Pending Scheduling'], 'dot' => 'dot-warning'],
                'Scheduled' => ['cnt' => (int) $counts['Scheduled'], 'dot' => 'dot-info'],
                'Today Final Confirmed' => ['cnt' => (int) $counts['Today Final Confirmed'], 'dot' => 'dot-success'],
                'Completed' => ['cnt' => (int) $counts['Completed'], 'dot' => 'dot-success'],
                'No Show' => ['cnt' => (int) $counts['No Show'], 'dot' => 'dot-danger'],
                'Next Followup' => ['cnt' => (int) $counts['Next Followup'], 'dot' => 'dot-warning'],
                'Old Pending' => ['cnt' => (int) $counts['Old Pending'], 'dot' => 'dot-warning'],
                'Cancelled' => ['cnt' => (int) $counts['Cancelled'], 'dot' => 'dot-danger'],
            ];
            foreach ($pillDefs as $stName => $meta):
                $removeKeys = $stName === 'Scheduled' ? ['call_filter'] : ['scheduled_date', 'call_filter'];
                ?>
                <a href="<?= $e($filterUrl(['stage' => $stName], $removeKeys)) ?>" class="la-pill <?= $stageFilter === $stName ? 'active' : '' ?>">
                    <span class="dot <?= $meta['dot'] ?>"></span>
                    <span><?= $e($stName) ?></span>
                    <span class="la-pill-cnt"><?= $meta['cnt'] ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="la-toolbar-split">
        <div class="la-pill-group" aria-label="Interested call date shortcuts">
            <span class="text-muted">Interested call:</span>
            <a href="<?= $e($filterUrl([], ['interest_date'])) ?>" class="la-pill <?= $interestDate === '' ? 'active' : '' ?>">All</a>
            <a href="<?= $e($filterUrl(['interest_date' => $todayIstDate], ['scheduled_date'])) ?>" class="la-pill <?= $interestDate === $todayIstDate ? 'active' : '' ?>">Today · <?= $e($todayIstDate) ?> <span class="la-pill-cnt"><?= (int) ($interviewBoard['today_interested'] ?? 0) ?></span></a>
            <a href="<?= $e($filterUrl(['interest_date' => $yesterdayIst], ['scheduled_date'])) ?>" class="la-pill <?= $interestDate === $yesterdayIst ? 'active' : '' ?>">Yesterday</a>
        </div>

        <div class="la-pill-group" aria-label="Interview date shortcuts">
            <span class="text-muted">Scheduled slot:</span>
            <a href="<?= $e($filterUrl([], ['scheduled_date'])) ?>" class="la-pill <?= $scheduledDate === '' ? 'active' : '' ?>">All dates</a>
            <a href="<?= $e($filterUrl(['scheduled_date' => $todayIstDate], $stageFilter === 'Pending Scheduling' ? ['stage', 'interest_date'] : ['interest_date'])) ?>" class="la-pill <?= $scheduledDate === $todayIstDate ? 'active' : '' ?>">Scheduled Today <span class="la-pill-cnt"><?= (int) ($counts['Today Total'] ?? 0) ?></span></a>
            <a href="<?= $e($filterUrl(['scheduled_date' => $yesterdayIst], $stageFilter === 'Pending Scheduling' ? ['stage', 'interest_date'] : ['interest_date'])) ?>" class="la-pill <?= $scheduledDate === $yesterdayIst ? 'active' : '' ?>">Yesterday · <?= $e($yesterdayIst) ?></a>
        </div>
        <div class="la-pill-group" aria-label="Branch filters">
            <span class="text-muted">Branch:</span>
            <a href="<?= $e($filterUrl([], ['branch'])) ?>" class="la-pill <?= $branchFilter === '' ? 'active' : '' ?>">All Branches</a>
            <?php foreach ($branches as $br): ?>
                <a href="<?= $e($filterUrl(['branch' => $br])) ?>" class="la-pill <?= $branchFilter === $br ? 'active' : '' ?>"><?= $e($br) ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <search>
        <form method="GET" action="/department" class="la-search-row">
            <input type="hidden" name="name" value="HR Interview">
            <?php if ($callFilter !== ''): ?>
                <input type="hidden" name="call_filter" value="<?= $e($callFilter) ?>">
            <?php endif; ?>
            <div class="la-search-input-wrap">
                <input id="ivSearchQ" name="q" type="search" value="<?= $e($search) ?>" class="form-control" placeholder="Search candidate, phone, city, notes...">
            </div>
            <input id="ivScheduledDate" name="scheduled_date" type="date" value="<?= $e($scheduledDate) ?>" class="form-control" aria-label="Interview scheduled date" title="Scheduled date">
            <input name="interest_date" type="date" value="<?= $e($interestDate) ?>" class="form-control" aria-label="Interested call date" title="Interested call date">
            <select id="ivBranchSel" name="branch" class="form-control" data-auto-submit="1" aria-label="Branch">
                <option value="">All Branches</option>
                <?php foreach ($branches as $br): ?>
                    <option value="<?= $e($br) ?>" <?= $branchFilter === $br ? 'selected' : '' ?>><?= $e($br) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="ivSourceSel" name="source" class="form-control" data-auto-submit="1" aria-label="Source">
                <option value="">All Sources</option>
                <?php foreach ($sources as $src): ?>
                    <option value="<?= $e($src) ?>" <?= $sourceFilter === $src ? 'selected' : '' ?>><?= $e($src) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="ivStageSel" name="stage" class="form-control" data-auto-submit="1" aria-label="Stage">
                <option value="">All Stages</option>
                <?php if ($stageFilter === 'Today Total'): ?>
                    <option value="Today Total" selected>Scheduled &amp; Confirmed</option>
                <?php elseif ($stageFilter === 'Today Interview Done'): ?>
                    <option value="Today Interview Done" selected>Today Interview Done</option>
                <?php endif; ?>
                <?php foreach ($stages as $st): ?>
                    <option value="<?= $e($st) ?>" <?= $stageFilter === $st ? 'selected' : '' ?>><?= $e($st) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-primary btn-sm">Filter</button>
            <a href="/department?name=HR+Interview" class="btn btn-secondary btn-sm">Reset</a>
        </form>
    </search>
</section>

<?php if ($scheduledDate !== '' && $interviewBoard['total'] === 0): ?>
    <div class="hr-scope-bar" role="status">
        <span>No interviews have a scheduled slot on <?= $e($scheduledDate) ?>. <?= (int) ($pendingInterviewCount ?? 0) ?> candidate(s) still need an interview date.</span>
        <span>
            <a href="<?= $e($filterUrl(['interest_date' => $scheduledDate], ['scheduled_date', 'stage'])) ?>">View interested calls from <?= $e($scheduledDate) ?></a>
            ·
            <a href="<?= $e($filterUrl(['stage' => 'Pending Scheduling'], ['scheduled_date'])) ?>">View candidates needing scheduling</a>
        </span>
    </div>
<?php endif; ?>

<?php
$todayMissedCalls = (int) ($interviewCallToday['Not Received'] ?? 0);
$targetSchedDate = $scheduledDate !== '' ? $scheduledDate : $todayIstDate;
$interviewMetrics = [
    ['Total Interested Interview Candidates', (int) ($interviewBoard['interested'] ?? 0), (int) ($interviewBoard['today_interested'] ?? 0) . ' interested from calls today · IST', 'rose', $filterUrl([], ['stage', 'call_filter', 'scheduled_date', 'interest_date']), $stageFilter === '' && $callFilter === '' && $scheduledDate === '' && $interestDate === ''],
    ['Today Interested', (int) ($interviewBoard['today_interested'] ?? 0), 'Interested on today\'s calls (' . $todayIstDate . ')', 'lime', $filterUrl(['interest_date' => $todayIstDate], ['stage', 'call_filter', 'scheduled_date']), $interestDate === $todayIstDate],
    ['Call Received', (int) ($interviewCallAll['Call Received'] ?? 0), 'Received calls for selected candidates', 'cyan', $filterUrl(['call_filter' => 'received'], ['stage']), $callFilter === 'received'],
    ['Today Call Not Received', $todayMissedCalls, 'Unanswered calls today · IST', 'yellow', $filterUrl(['call_filter' => 'today_not_received'], ['stage']), $callFilter === 'today_not_received'],
    [$scheduledDate !== '' ? 'Interviews on Selected Date' : 'Today Total Interview', (int) ($interviewBoard['scheduled'] ?? 0), $targetSchedDate . ' · scheduled & confirmed', 'indigo', $filterUrl(['stage' => 'Today Total', 'scheduled_date' => $targetSchedDate], ['call_filter']), $stageFilter === 'Today Total' && $scheduledDate === $targetSchedDate],
    [$scheduledDate !== '' ? 'Confirmed on Selected Date' : 'Today Final Confirmation Interview', (int) ($interviewBoard['confirmed'] ?? 0), 'Confirmed interviews in selected view', 'amber', $filterUrl(['stage' => 'Today Final Confirmed'], ['scheduled_date', 'call_filter']), $stageFilter === 'Today Final Confirmed'],
    ['Cancel Interview', (int) ($interviewBoard['cancelled'] ?? 0), 'Cancelled interviews in selected view', 'pink', $filterUrl(['stage' => 'Cancelled'], ['scheduled_date', 'call_filter']), $stageFilter === 'Cancelled'],
    ['Old Pending Interview', (int) ($interviewBoard['old_pending'] ?? 0), 'Old pending in selected view', 'yellow', $filterUrl(['stage' => 'Old Pending'], ['scheduled_date', 'call_filter']), $stageFilter === 'Old Pending'],
    ['Next Followup Interview', (int) ($interviewBoard['next_followup'] ?? 0), 'Follow-ups in selected view', 'cyan', $filterUrl(['stage' => 'Next Followup'], ['scheduled_date', 'call_filter']), $stageFilter === 'Next Followup'],
    ['Today Interview Done', (int) ($interviewBoard['today_completed'] ?? 0), 'Interviews completed today (' . $todayIstDate . ')', 'lime', $filterUrl(['stage' => 'Today Interview Done'], ['scheduled_date', 'call_filter']), $stageFilter === 'Today Interview Done'],
    ['Interview Completed', (int) ($interviewBoard['completed'] ?? 0), 'All completed interviews (moved out of HR Calling)', 'lime', $filterUrl(['stage' => 'Completed'], ['scheduled_date', 'call_filter']), $stageFilter === 'Completed'],
    ['No Show', (int) ($interviewBoard['no_show'] ?? 0), 'Did not attend in selected view', 'red', $filterUrl(['stage' => 'No Show'], ['scheduled_date', 'call_filter']), $stageFilter === 'No Show'],
];
?>
<section class="hr-report-grid hr-interview-report-grid" aria-label="HR Interview report">
    <?php foreach ($interviewMetrics as [$label, $value, $description, $color, $href, $isActive]): ?>
        <a class="hr-report-metric <?= $isActive ? 'kpi-active' : '' ?>" href="<?= $e($href) ?>">
            <div class="hr-report-label hr-report-<?= $color ?>"><?= $e($label) ?></div>
            <div class="hr-report-value"><?= $value ?></div>
            <div class="hr-report-note"><?= $e($description) ?></div>
        </a>
    <?php endforeach; ?>
</section>

<section class="la-kpi-strip interview-schedule-kpis hr-compact-kpis" aria-label="Interview schedule summary">
    <?php foreach ([
        ['value' => $counts['Total Interview'], 'label' => 'IN INTERVIEW PIPELINE', 'meta' => 'routed interview records', 'color' => 'blue', 'href' => $filterUrl([], ['stage', 'call_filter', 'scheduled_date']), 'active' => $stageFilter === '' && $callFilter === '' && $scheduledDate === ''],
        ['value' => $counts['Today Total'], 'label' => 'SCHEDULED TODAY', 'meta' => $todayIstDate . ' · IST', 'color' => 'cyan', 'href' => $filterUrl(['stage' => 'Today Total', 'scheduled_date' => $todayIstDate], ['call_filter']), 'active' => $stageFilter === 'Today Total' && $scheduledDate === $todayIstDate],
        ['value' => $counts['Pending Scheduling'], 'label' => 'NEEDS SCHEDULING', 'meta' => 'no interview slot saved', 'color' => 'amber', 'href' => $filterUrl(['stage' => 'Pending Scheduling'], ['scheduled_date', 'call_filter']), 'active' => $stageFilter === 'Pending Scheduling'],
        ['value' => $counts['Today Final Confirmed'], 'label' => 'CONFIRMED TODAY', 'meta' => 'confirmed interview stage', 'color' => 'emerald', 'href' => $filterUrl(['stage' => 'Today Final Confirmed'], ['scheduled_date', 'call_filter']), 'active' => $stageFilter === 'Today Final Confirmed'],
        ['value' => $counts['Today Interview Done'] ?? 0, 'label' => 'TODAY INTERVIEW DONE', 'meta' => 'completed today · IST', 'color' => 'emerald', 'href' => $filterUrl(['stage' => 'Today Interview Done'], ['scheduled_date', 'call_filter']), 'active' => $stageFilter === 'Today Interview Done'],
        ['value' => $counts['Next Followup'], 'label' => 'NEXT FOLLOW-UP', 'meta' => 'needs another contact', 'color' => 'cyan', 'href' => $filterUrl(['stage' => 'Next Followup'], ['scheduled_date', 'call_filter']), 'active' => $stageFilter === 'Next Followup'],
        ['value' => $counts['Cancelled'], 'label' => 'CANCELLED', 'meta' => 'cancelled interviews', 'color' => 'rose', 'href' => $filterUrl(['stage' => 'Cancelled'], ['scheduled_date', 'call_filter']), 'active' => $stageFilter === 'Cancelled'],
    ] as $metric): ?>
        <a class="la-kpi kpi-top-<?= $metric['color'] ?> <?= $metric['active'] ? 'kpi-active' : '' ?>" href="<?= $e($metric['href']) ?>">
            <div class="la-kpi-lbl"><?= $e($metric['label']) ?></div>
            <div class="la-kpi-val"><?= (int) $metric['value'] ?></div>
            <div class="la-kpi-meta"><?= $e($metric['meta']) ?></div>
        </a>
    <?php endforeach; ?>
</section>

<section class="software-card flush" id="interviewLiveRoot" data-version="<?= $e((string) ($activityVersion ?? '')) ?>">
    <div class="pagination">
        <div class="inline-form">
            <strong>HR Interview · <?= count($interviews) ?> record(s)</strong>
            <label class="inline-form text-muted"><input type="checkbox" id="selectVisibleContacts" aria-label="Select all visible candidates"> Select all callable</label>
            <?php if ($scheduledDate !== ''): ?>
                <span class="la-chip la-chip-blue">Date: <?= $e($scheduledDate) ?></span>
            <?php endif; ?>
            <?php if ($callFilter !== ''): ?>
                <span class="la-chip la-chip-emerald"><?= $callFilter === 'received' ? 'Call Received' : 'Today Call Not Received' ?></span>
            <?php endif; ?>
        </div>
        <span class="text-muted"><?= $hasOutboundPhone ? 'Tick cards or use <strong>Bulk Call</strong> above for follow-up calls' : 'Update stage, schedule slots, or review OpenAI notes &amp; transcripts below' ?></span>
    </div>

    <div class="call-card-grid hr-candidate-grid" role="list" aria-label="HR Interview pipeline">
        <?php if ($interviews === []): ?>
            <div class="call-log-empty">No candidates found in this stage or date.</div>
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
                $displayName = CallClassifier::validContactName((string) ($iv['name'] ?? ''));
                if ($displayName === '') {
                    $displayName = CallClassifier::transcriptContactName($effectiveTranscript);
                }
                if ($displayName === '') {
                    $displayName = 'Name unavailable';
                }
                $leadPayload = Sanitizer::jsonForScript([
                    'id' => $lid,
                    'name' => $displayName,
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
                    'Today Final Confirmed', 'Completed' => 'pill-dot-success',
                    'Cancelled', 'No Show' => 'pill-dot-danger',
                    'Pending Scheduling', 'Old Pending', 'Next Followup' => 'pill-dot-warning',
                    default => 'pill-dot-info',
                };
                $cardTone = match ($displayStage) {
                    'Today Final Confirmed', 'Completed' => 'is-success',
                    'Cancelled', 'No Show' => 'is-failed',
                    'Pending Scheduling', 'Old Pending', 'Next Followup' => 'is-warning',
                    default => '',
                };
                $ivId = (int) $iv['id'];
                $ivDateVal = (string) ($iv['scheduled_date'] ?? '');
                $ivTimeVal = substr((string) ($iv['scheduled_time'] ?? ''), 0, 5);
                $scheduledDisplay = trim($ivDateVal . ' ' . $ivTimeVal);
                $notesText = trim((string) ($iv['interview_notes'] ?? ''));
                $isDnc = (int) ($iv['do_not_call'] ?? 0) === 1;
                ?>
                <article class="call-log-card iv-log-card hr-candidate-card <?= $cardTone ?>" role="listitem">
                    <div class="call-log-cell call-log-call-id">
                        <label class="call-log-select">
                            <input
                                type="checkbox"
                                class="contact-select-check"
                                value="<?= $lid ?>"
                                data-phone="<?= $e((string) $iv['phone']) ?>"
                                data-name="<?= $e($displayName) ?>"
                                data-dnc="<?= $isDnc ? '1' : '0' ?>"
                                <?= $isDnc ? 'disabled' : '' ?>
                                aria-label="Select <?= $e($displayName) ?>"
                            >
                        </label>
                        <div class="call-log-cell-copy">
                            <?php
                            $ivPhoneKey = CallRepository::phoneLookupKey((string) $iv['phone']);
                            $ivPhoneCalls = $ivPhoneKey !== '' ? (int) ($phoneCallCounts[$ivPhoneKey] ?? 0) : 0;
                            ?>
                            <span class="call-log-label">Candidate</span>
                            <strong class="call-log-value"><?= $e($displayName) ?></strong>
                            <div class="phone-line-with-count">
                                <span class="call-log-subvalue mono"><?= $e((string) $iv['phone']) ?></span>
                                <span class="badge <?= $ivPhoneCalls > 0 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $ivPhoneCalls ?> <?= $ivPhoneCalls === 1 ? 'call' : 'calls' ?></span>
                            </div>
                            <?php if (!empty($iv['city'])): ?>
                                <span class="call-log-subvalue iv-subline" title="<?= $e((string) $iv['city']) ?>"><?= $e((string) $iv['city']) ?></span>
                            <?php endif; ?>
                            <?php if ($isDnc): ?>
                                <span class="badge badge-danger">Do Not Call</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Stage &amp; Source</span>
                        <div class="call-log-status-pills">
                            <span class="stage-pill <?= $dotCls ?>"><i class="dot"></i> <?= $e($displayStage) ?></span>
                            <span class="badge badge-info"><?= $e((string) $iv['source']) ?></span>
                            <?php foreach (array_filter(explode(',', (string) ($iv['origin_labels'] ?? ''))) as $origin): ?>
                                <span class="badge <?= $origin === 'crm' ? 'badge-success' : 'badge-info' ?>"><?= $e($origin === 'crm' ? 'From CRM' : ucfirst($origin)) ?></span>
                            <?php endforeach; ?>
                            <?php if (!empty($iv['branch'])): ?>
                                <span class="badge badge-success"><?= $e((string) $iv['branch']) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Scheduled</span>
                        <strong class="call-log-value mono"><?= $scheduledDisplay !== '' ? $e($scheduledDisplay) : 'Not scheduled' ?></strong>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Call Audio</span>
                        <?php if ($transcriptTurns !== [] || $hasRecording): ?>
                            <button type="button" class="btn btn-secondary btn-sm iv-audio-btn" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">
                                <?= $hasRecording ? '▶ Audio &amp; Transcript' : 'View Transcript' ?>
                            </button>
                        <?php else: ?>
                            <span class="call-log-subvalue"><?= $e((string) ($iv['call_status'] ?? 'Routed')) ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="call-log-cell">
                        <span class="call-log-label">Notes</span>
                        <span class="iv-notes-clamp" title="<?= $e($notesText) ?>"><?= $notesText !== '' ? $e($notesText) : '—' ?></span>
                    </div>

                    <div class="call-log-actions hr-candidate-actions">
                        <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">Details</button>
                        <?php if ($canEdit): ?>
                            <div class="status-menu-wrap">
                                <button
                                    type="button"
                                    id="iv-status-trigger-<?= $ivId ?>"
                                    class="btn btn-secondary btn-sm status-menu-trigger"
                                    popovertarget="iv-status-menu-<?= $ivId ?>"
                                    aria-haspopup="menu"
                                    aria-expanded="false"
                                >
                                    Update Status <span class="status-caret" aria-hidden="true">&#9662;</span>
                                </button>
                                <div id="iv-status-menu-<?= $ivId ?>" popover="auto" class="status-menu-popover">
                                    <form method="POST" action="/interviews/update" class="status-menu-form">
                                        <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                        <input type="hidden" name="interview_id" value="<?= $ivId ?>">
                                        <input type="hidden" name="branch" value="<?= $e((string) ($iv['branch'] ?? '')) ?>">
                                        <input type="hidden" name="scheduled_date" value="<?= $e($ivDateVal) ?>">
                                        <input type="hidden" name="scheduled_time" value="<?= $e($ivTimeVal) ?>">
                                        <input type="hidden" name="interview_notes" value="<?= $e((string) $iv['interview_notes']) ?>">
                                        <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                        <div class="status-menu-list" focusgroup="menu nomemory" aria-labelledby="iv-status-trigger-<?= $ivId ?>">
                                            <?php foreach ($stages as $statusOption):
                                                $isCurrent = $displayStage === $statusOption;
                                                $optDot = match ($statusOption) {
                                                    'Today Final Confirmed', 'Completed' => 'dot-success',
                                                    'Cancelled', 'No Show' => 'dot-danger',
                                                    'Pending Scheduling', 'Old Pending', 'Next Followup' => 'dot-warning',
                                                    default => 'dot-info',
                                                };
                                                $needsSchedule = ($statusOption === 'Scheduled' && ($ivDateVal === '' || $ivTimeVal === ''))
                                                    || ($statusOption === 'Today Final Confirmed' && ($ivDateVal !== $todayIstDate || $ivTimeVal === ''));
                                                ?>
                                                <button
                                                    type="submit"
                                                    name="stage"
                                                    value="<?= $e($statusOption) ?>"
                                                    class="status-menu-item<?= $isCurrent ? ' is-current' : '' ?>"
                                                    <?= $isCurrent ? 'aria-current="true"' : '' ?>
                                                    <?php if ($needsSchedule): ?>
                                                        data-requires-schedule="1"
                                                        data-interview-json="<?= $e($ivJson) ?>"
                                                        data-default-date="<?= $e($todayIstDate) ?>"
                                                    <?php endif; ?>
                                                >
                                                    <span class="dot <?= $optDot ?>" aria-hidden="true"></span>
                                                    <span class="status-menu-label"><?= $e($statusOption) ?></span>
                                                </button>
                                            <?php endforeach; ?>
                                        </div>
                                    </form>
                                </div>
                            </div>
                            <button type="button" class="btn btn-secondary btn-sm" data-edit-interview="<?= $e($ivJson) ?>">Schedule</button>
                        <?php endif; ?>
                        <?php if ($canCall && !$isDnc && $hasOutboundPhone): ?>
                            <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="HR Interview" data-lead-name="<?= $e($displayName) ?>" data-lead-phone="<?= $e((string) $iv['phone']) ?>">Call</button>
                        <?php endif; ?>
                        <?php if ($waDigits !== ''): ?>
                            <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm" title="Open WhatsApp">WA</a>
                        <?php endif; ?>
                    </div>
                </article>
            <?php endforeach; ?>
        <?php endif; ?>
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
            <div class="grid-2">
                <div class="field">
                    <label for="ivEditStage">Pipeline Stage *</label>
                    <select id="ivEditStage" name="stage" class="form-control" required>
                        <?php foreach ($stages as $st): ?>
                            <option value="<?= $e($st) ?>"><?= $e($st) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="ivEditBranch">Branch</label>
                    <select id="ivEditBranch" name="branch" class="form-control">
                        <option value="">Unassigned</option>
                        <?php foreach ($branches as $br): ?>
                            <option value="<?= $e($br) ?>"><?= $e($br) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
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
            <div class="text-muted">HR Interview · Window <?= $e(Clock::formatHm12h((string) ($dept['calling_start'] ?? '09:00'))) ?>–<?= $e(Clock::formatHm12h((string) ($dept['calling_end'] ?? '18:00'))) ?> IST</div>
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
        <input type="hidden" name="filter_interest_date" value="<?= $e($interestDate) ?>">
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
                <input type="hidden" name="launch_agent_id" value="<?= $e($boundAgentId) ?>">
                <div class="form-control" aria-label="Fixed HR Interview Vozon agent"><?= $e($boundAgentLabel . ($effectiveDisplayPhone !== '' ? ' · ' . $effectiveDisplayPhone : '')) ?></div>
                <span class="text-muted">Fixed agent &amp; shared outbound number for HR Interview.</span>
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

<?php require __DIR__ . '/_campaign_drawer.php'; ?>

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
