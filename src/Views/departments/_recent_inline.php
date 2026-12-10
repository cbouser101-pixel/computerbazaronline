<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\Sanitizer;

/** @var list<array<string, mixed>> $recentCalls */
$recentCalls = $recentCalls ?? [];
$phoneCallCounts = $phoneCallCounts ?? [];
$callPage = max(1, (int) ($callPage ?? 1));
$callPageCount = max(1, (int) ($callPageCount ?? 1));
$callPageSize = max(1, (int) ($callPageSize ?? 50));
$totalCallsCount = max(0, (int) ($totalCallsCount ?? count($recentCalls)));
$showingFrom = $totalCallsCount > 0 ? (($callPage - 1) * $callPageSize) + 1 : 0;
$showingTo = min($totalCallsCount, $callPage * $callPageSize);
$pagerStart = max(1, $callPage - 2);
$pagerEnd = min($callPageCount, $callPage + 2);
$callPageUrl = static function (int $page) use ($currentParams): string {
    return '/department?' . http_build_query(array_merge($currentParams, ['call_page' => $page]));
};
?>
<div class="call-card-grid" role="list" aria-label="Call log">
    <?php if ($recentCalls === []): ?>
        <div class="call-log-empty">
            <?php if ($totalCallsCount === 0 && ($stageFilter !== '' || $sourceFilter !== '' || $search !== '' || $datePreset !== '' || $dateFrom !== '' || $dateTo !== '')): ?>
                No calls match the selected filters. Adjust or clear the filters to see more calls.
            <?php else: ?>
                No calls have been synced for this department yet. Use Sync Vozon to fetch the agent's call records.
            <?php endif; ?>
        </div>
    <?php else: ?>
        <?php foreach ($recentCalls as $rc):
            $callId = (int) $rc['id'];
            $leadId = (int) ($rc['lead_id'] ?? 0);
            $storedName = trim((string) ($rc['lead_name'] ?? ''));
            $leadName = CallClassifier::validContactName($storedName);
            if ($leadName === '') {
                $leadName = CallClassifier::transcriptContactName((string) ($rc['transcription'] ?? ''));
            }
            if ($leadName === '') {
                $leadName = 'Name unavailable';
            }
            $phoneShown = (string) (($rc['direction'] ?? 'outbound') === 'inbound' ? ($rc['from_number'] ?: $rc['to_number']) : ($rc['to_number'] ?: $rc['from_number']));
            $leadPhone = (string) ($rc['lead_phone_e164'] ?? '');
            $phoneMismatch = $leadId > 0 && PhoneNormalizer::toE164($phoneShown) !== PhoneNormalizer::toE164($leadPhone);
            if ($phoneMismatch) {
                $leadName = 'Name unavailable';
            }
            $status = strtolower((string) ($rc['status'] ?? 'unknown'));
            $isLiveCall = CallClassifier::isActiveStatus($status);
            $statusClass = match (true) {
                in_array($status, CallClassifier::TERMINAL_SUCCESS_STATUSES, true) => 'pill-dot-success',
                in_array($status, CallClassifier::TERMINAL_FAILURE_STATUSES, true) => 'pill-dot-danger',
                $isLiveCall => 'pill-dot-warning',
                default => 'pill-dot-info',
            };
            $analysis = json_decode((string) ($rc['analysis_json'] ?? ''), true);
            $analysis = is_array($analysis) ? $analysis : [];
            $aiAnalysis = is_array($analysis['openai'] ?? null) ? $analysis['openai'] : [];
            if (($aiAnalysis['transcript_hash'] ?? '') !== hash('sha256', trim((string) ($rc['transcription'] ?? '')))) {
                if ($aiAnalysis !== []) {
                    unset($analysis['outcome'], $analysis['summary']);
                }
                $aiAnalysis = [];
            }
            $structured = is_array($analysis['structuredOutput'] ?? null) ? $analysis['structuredOutput'] : [];
            $outcome = trim((string) ($rc['outcome_stage'] ?? ''));
            if (!in_array($outcome, ['Pending Call', 'Call Received', 'Call Failed', 'Not Received', 'Interview Interested', 'Not Interested', 'Wrong Number'], true)) {
                $outcome = trim((string) ($aiAnalysis['outcome'] ?? $analysis['outcome'] ?? ''));
            }
            if ($outcome === '') {
                $outcome = CallClassifier::classify([
                    'status' => $status,
                    'durationSeconds' => (int) ($rc['duration_sec'] ?? 0),
                    'structuredOutput' => $structured,
                    'transcript' => (string) ($rc['transcription'] ?? ''),
                ]);
            }
            $summary = trim((string) ($aiAnalysis['summary'] ?? $analysis['summary'] ?? $structured['summary'] ?? $structured['call_summary'] ?? ''));
            if ($summary === '') {
                $summary = $outcome;
            }
            $hasRecording = !empty($rc['recording_url']);
            $startedIst = Clock::formatUtcToIst((string) $rc['started_at'], 'd M, H:i');
            $agentShown = (string) ($rc['agent_name'] ?: ($rc['agent_id'] ?: 'Vozon Agent'));
            $providerCallId = (string) ($rc['provider_call_id'] ?? ('call-' . $callId));
            $duration = (int) ($rc['duration_sec'] ?? 0);
            $durationShown = $duration > 0 ? sprintf('%d:%02d', intdiv($duration, 60), $duration % 60) : 'N/A';
            $leadCanBeCalled = $leadId > 0 && !$phoneMismatch && (int) ($rc['lead_do_not_call'] ?? 0) === 0
                && ((int) ($rc['lead_department_id'] ?? 0) === (int) $dept['id']
                    || ($deptName === 'HR Calling'
                        && ((string) ($rc['lead_call_status'] ?? '') === 'Interview Interested' || !empty($rc['lead_has_interview']))));
            $canDialLead = $canCall && $leadCanBeCalled;
            $payload = Sanitizer::jsonForScript([
                'id' => $leadId,
                'name' => $leadName,
                'phone_e164' => $phoneShown,
                'source' => (string) ($rc['lead_source'] ?? ''),
                'interest_summary' => $summary,
                'interview_ready' => (string) ($aiAnalysis['interview_ready'] ?? ''),
                'analysis_reason' => (string) ($aiAnalysis['reason'] ?? ''),
                'transcript' => (string) ($rc['transcription'] ?? ''),
                'has_recording' => $hasRecording,
                'call_id' => $callId,
                'call_status' => (string) $rc['status'],
                'call_duration' => (int) ($rc['duration_sec'] ?? 0),
                'call_started' => $startedIst,
                'agent_name' => (string) ($rc['agent_name'] ?? ''),
            ]);
            ?>
            <article class="call-log-card <?= $statusClass === 'pill-dot-success' ? 'is-success' : ($statusClass === 'pill-dot-danger' ? 'is-failed' : '') ?>" role="listitem">
                <div class="call-log-cell call-log-call-id">
                    <?php if ($leadId > 0): ?>
                        <label class="call-log-select">
                            <input type="checkbox" class="contact-select-check" value="<?= $leadId ?>"
                                data-phone="<?= Sanitizer::e($phoneShown) ?>" data-name="<?= Sanitizer::e($leadName) ?>"
                                data-dnc="<?= (int) ($rc['lead_do_not_call'] ?? 0) === 1 ? '1' : '0' ?>"
                                data-callable="<?= $leadCanBeCalled ? '1' : '0' ?>"
                                <?= !$leadCanBeCalled ? 'disabled' : '' ?>
                                aria-label="Select <?= Sanitizer::e($leadName) ?> to call">
                        </label>
                    <?php endif; ?>
                    <span class="call-direction-icon <?= ($rc['direction'] ?? '') === 'inbound' ? 'is-inbound' : 'is-outbound' ?>" aria-label="<?= ($rc['direction'] ?? '') === 'inbound' ? 'Inbound call' : 'Outbound call' ?>">
                        &#9742;
                    </span>
                    <div class="call-log-cell-copy">
                        <span class="call-log-label">ID</span>
                        <strong class="call-log-value" title="<?= Sanitizer::e($providerCallId) ?>"><?= Sanitizer::e($providerCallId) ?></strong>
                    </div>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label">Agent</span>
                    <strong class="call-log-value"><?= Sanitizer::e($agentShown) ?></strong>
                </div>
                <div class="call-log-cell">
                    <?php
                    $phoneLookupKey = CallRepository::phoneLookupKey($phoneShown);
                    $phoneCallCount = $phoneLookupKey !== '' ? (int) ($phoneCallCounts[$phoneLookupKey] ?? 1) : 0;
                    ?>
                    <span class="call-log-label"><?= ($rc['direction'] ?? '') === 'inbound' ? 'Caller' : 'Called to' ?></span>
                    <strong class="call-log-value"><?= Sanitizer::e($leadName) ?></strong>
                    <div class="phone-line-with-count">
                        <span class="call-log-subvalue mono"><?= Sanitizer::e($phoneShown ?: 'Unknown number') ?></span>
                        <?php if ($phoneShown !== ''): ?>
                            <span class="badge <?= $phoneCallCount > 1 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $phoneCallCount ?> <?= $phoneCallCount === 1 ? 'call' : 'calls' ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($phoneMismatch): ?><span class="call-log-subvalue">Linked contact number differs; redial unavailable</span><?php endif; ?>
                </div>
                <div class="call-log-cell call-log-status">
                    <span class="call-log-label">Status / Outcome</span>
                    <div class="call-log-status-pills">
                        <span class="stage-pill <?= $statusClass ?>"><i class="dot"></i> <?= Sanitizer::e(strtoupper($status)) ?></span>
                        <span class="call-interest"><?= Sanitizer::e($outcome) ?></span>
                        <?php if (in_array($aiAnalysis['interview_ready'] ?? '', ['yes', 'no', 'unclear'], true)): ?>
                            <span class="call-interest" title="AI assessment from transcript">Interview: <?= Sanitizer::e((string) $aiAnalysis['interview_ready']) ?></span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label">Duration</span>
                    <strong class="call-log-value"><?= Sanitizer::e($durationShown) ?></strong>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label">Timestamp</span>
                    <strong class="call-log-value"><?= Sanitizer::e($startedIst) ?> IST</strong>
                </div>
                <div class="call-log-recording" aria-label="Call recording">
                    <?php if ($hasRecording): ?>
                        <audio controls preload="none" class="mini-audio" src="/calls/<?= $callId ?>/audio" data-audio-player aria-label="Call recording for <?= Sanitizer::e($leadName) ?>"></audio>
                    <?php else: ?>
                        <span class="call-log-no-audio" title="Recording not available">No recording</span>
                    <?php endif; ?>
                </div>
                <div class="call-log-actions">
                    <?php if ($deptName === 'HR Calling' && $canEdit):
                        $outcomeRedirect = $callPage > 1 ? $callPageUrl($callPage) : $recentUrl;
                        ?>
                        <div class="status-menu-wrap">
                            <button
                                type="button"
                                id="call-status-trigger-<?= $callId ?>"
                                class="btn btn-secondary btn-sm status-menu-trigger"
                                popovertarget="call-status-menu-<?= $callId ?>"
                                aria-haspopup="menu"
                                aria-expanded="false"
                            >
                                Update Status <span class="status-caret" aria-hidden="true">&#9662;</span>
                            </button>
                            <div id="call-status-menu-<?= $callId ?>" popover="auto" class="status-menu-popover">
                                <form method="POST" action="/calls/outcome" class="status-menu-form">
                                    <input type="hidden" name="_csrf" value="<?= Sanitizer::e($csrf) ?>">
                                    <input type="hidden" name="call_id" value="<?= $callId ?>">
                                    <input type="hidden" name="redirect_to" value="<?= Sanitizer::e($outcomeRedirect) ?>">
                                    <div class="status-menu-list" focusgroup="menu nomemory" aria-labelledby="call-status-trigger-<?= $callId ?>">
                                        <?php foreach (StageCatalog::CALL_STATUSES as $outcomeOption):
                                            $isCurrent = $outcome === $outcomeOption;
                                            $optDot = match ($outcomeOption) {
                                                'Interview Interested' => 'dot-success',
                                                'Call Failed', 'Wrong Number', 'Not Interested' => 'dot-danger',
                                                'Pending Call', 'Not Received' => 'dot-warning',
                                                default => 'dot-info',
                                            };
                                            ?>
                                            <button
                                                type="submit"
                                                name="outcome"
                                                value="<?= Sanitizer::e($outcomeOption) ?>"
                                                class="status-menu-item<?= $isCurrent ? ' is-current' : '' ?>"
                                                <?= $isCurrent ? 'aria-current="true"' : '' ?>
                                            >
                                                <span class="dot <?= $optDot ?>" aria-hidden="true"></span>
                                                <span class="status-menu-label"><?= Sanitizer::e($outcomeOption) ?></span>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($canDialLead): ?>
                        <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $leadId ?>" data-call-department="<?= Sanitizer::e($deptName) ?>" data-lead-name="<?= Sanitizer::e($leadName) ?>" data-lead-phone="<?= Sanitizer::e($phoneShown) ?>">Call</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= Sanitizer::e($payload) ?>">Details</button>
                    <?php if ($canDeleteCall): ?>
                        <form method="POST" action="/calls/delete" class="inline-form" data-confirm="Delete this call record?">
                            <input type="hidden" name="_csrf" value="<?= Sanitizer::e($csrf) ?>">
                            <input type="hidden" name="call_id" value="<?= $callId ?>">
                            <input type="hidden" name="department" value="<?= Sanitizer::e($deptName) ?>">
                            <input type="hidden" name="return_to" value="<?= Sanitizer::e($recentUrl) ?>">
                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<div class="call-log-pagination">
    <span>Showing <strong><?= $showingFrom ?>–<?= $showingTo ?></strong> of <strong><?= $totalCallsCount ?></strong> calls</span>
    <?php if ($callPageCount > 1): ?>
        <nav class="call-log-page-links" aria-label="Call log pages">
            <?php if ($callPage > 1): ?>
                <a class="btn btn-secondary btn-sm" href="<?= Sanitizer::e($callPageUrl($callPage - 1)) ?>" rel="prev">Previous</a>
            <?php endif; ?>
            <?php for ($pageNumber = $pagerStart; $pageNumber <= $pagerEnd; $pageNumber++): ?>
                <a class="btn btn-sm <?= $pageNumber === $callPage ? 'btn-primary' : 'btn-secondary' ?>" href="<?= Sanitizer::e($callPageUrl($pageNumber)) ?>" <?= $pageNumber === $callPage ? 'aria-current="page"' : '' ?>><?= $pageNumber ?></a>
            <?php endfor; ?>
            <?php if ($callPage < $callPageCount): ?>
                <a class="btn btn-secondary btn-sm" href="<?= Sanitizer::e($callPageUrl($callPage + 1)) ?>" rel="next">Next</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</div>
