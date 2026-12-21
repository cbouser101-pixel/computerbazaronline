<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

/** @var list<array<string, mixed>> $leads */
$leads = $leads ?? [];
$callHistory = $callHistory ?? [];
$phoneCallCounts = $phoneCallCounts ?? [];
?>
<div class="call-card-grid hr-candidate-grid" role="list" aria-label="HR Calling candidate activity">
    <?php if ($leads === []): ?>
        <div class="call-log-empty">
            No candidates match the selected filters in <?= $e($deptName) ?>.
        </div>
    <?php else: ?>
        <?php foreach ($leads as $lead):
            $lid = (int) $lead['id'];
            $st = (string) ($lead['activity_state'] ?? $lead['call_status'] ?? 'Not Called');
            $leadCalls = $callHistory[$lid] ?? [];
            $latestHrCall = $leadCalls[0] ?? null;
            $lead['call_id'] = $latestHrCall['id'] ?? null;
            $lead['call_recording_url'] = $latestHrCall['recording_url'] ?? '';
            $lead['recording_url'] = $latestHrCall['recording_url'] ?? '';
            $lead['call_duration'] = $latestHrCall['duration_sec'] ?? 0;
            $lead['latest_call_at'] = $latestHrCall['started_at'] ?? null;
            $leadPhoneCalls = count($leadCalls);
            $isUncalled = $st === 'Not Called';
            $displayStage = $st;
            $origins = array_values(array_filter(explode(',', (string) ($lead['origin_labels'] ?? ''))));
            $dialBlocked = in_array($displayStage, ['Queued', 'Calling'], true);
            $canEditLead = $canEdit && RbacPolicy::canAccessDepartment($user, (int) $lead['department_id']);
            $statusClass = match ($displayStage) {
                'Interview Interested', 'Call Received' => 'pill-dot-success',
                'Call Failed', 'Wrong Number', 'Not Interested' => 'pill-dot-danger',
                'Not Received', 'Pending Call', 'Queued', 'Dispatch Failed' => 'pill-dot-warning',
                default => 'pill-dot-muted',
            };
            $durSec = (int) ($lead['call_duration'] ?? 0);
            $durShown = $durSec > 0 ? sprintf('%d:%02d', intdiv($durSec, 60), $durSec % 60) : '—';
            $waDigits = PhoneNormalizer::whatsappDigits((string) $lead['phone_e164']);
            $effectiveTranscript = trim((string) ($lead['transcript'] ?: ($lead['call_transcription'] ?? '')));
            $transcriptTurns = CallClassifier::parseTurnsFromRaw($effectiveTranscript);
            $hasRecording = !empty($lead['call_id']) && (!empty($lead['call_recording_url']) || !empty($lead['recording_url']));
            $summaryText = trim((string) ($lead['interest_summary'] ?: ($lead['ai_notes'] ?: ($isUncalled ? 'Not called yet — ready for campaign' : 'Pending call result'))));
            if ($displayStage === 'Dispatch Failed' && !empty($lead['latest_job_error'])) {
                $summaryText = (string) $lead['latest_job_error'];
            }
            $activityTs = (string) (!empty($lead['latest_call_at']) ? $lead['latest_call_at'] : $lead['created_at']);
            $startedIst = Clock::formatUtcToIst($activityTs, 'd M, h:i A');
            $isDnc = (int) ($lead['do_not_call'] ?? 0) === 1;

            $historyItems = [];
            foreach ($leadCalls as $historyCall) {
                $historyAnalysis = json_decode((string) ($historyCall['analysis_json'] ?? ''), true);
                $historyAnalysis = is_array($historyAnalysis) ? $historyAnalysis : [];
                $historyTranscript = trim((string) ($historyCall['transcription'] ?? ''));
                $historyStructured = $historyAnalysis['structuredOutput'] ?? [];
                $historyStructured = is_array($historyStructured) ? $historyStructured : [];
                $historySummary = trim((string) ($historyStructured['summary'] ?? $historyStructured['call_summary'] ?? $historyAnalysis['summary'] ?? ''));
                if ($historySummary === '') {
                    $historySummary = 'Call status: ' . (string) $historyCall['status'];
                }
                $historyItems[] = [
                    'call_id' => (int) $historyCall['id'],
                    'provider_call_id' => (string) $historyCall['provider_call_id'],
                    'call_status' => (string) $historyCall['status'],
                    'call_duration' => (int) ($historyCall['duration_sec'] ?? 0),
                    'call_started' => Clock::formatUtcToIst((string) $historyCall['started_at'], 'M d, h:i A'),
                    'agent_name' => (string) ($historyCall['agent_name'] ?? ''),
                    'interest_summary' => $historySummary,
                    'transcript' => $historyTranscript,
                    'transcript_turns' => CallClassifier::parseTurnsFromRaw($historyTranscript),
                    'has_recording' => !empty($historyCall['recording_url']),
                ];
            }
            $primaryCall = $historyItems[0] ?? null;
            $leadPayload = Sanitizer::jsonForScript([
                'id' => $lid,
                'name' => $lead['name'],
                'phone_e164' => $lead['phone_e164'],
                'city' => $lead['city'],
                'source' => $lead['source'],
                'interest_summary' => $primaryCall['interest_summary'] ?? $summaryText,
                'ai_notes' => $lead['ai_notes'],
                'transcript' => $primaryCall['transcript'] ?? $effectiveTranscript,
                'transcript_turns' => $primaryCall['transcript_turns'] ?? $transcriptTurns,
                'has_recording' => $primaryCall ? $primaryCall['has_recording'] : $hasRecording,
                'call_id' => $primaryCall ? $primaryCall['call_id'] : ($lead['call_id'] ? (int) $lead['call_id'] : null),
                'call_status' => $primaryCall['call_status'] ?? $displayStage,
                'call_duration' => $primaryCall['call_duration'] ?? $durSec,
                'call_started' => $primaryCall['call_started'] ?? $startedIst,
                'agent_name' => $primaryCall['agent_name'] ?? '',
                'call_history' => $historyItems,
            ]);
            ?>
            <article class="call-log-card hr-activity-card hr-candidate-card <?= $statusClass === 'pill-dot-success' ? 'is-success' : ($statusClass === 'pill-dot-danger' ? 'is-failed' : '') ?>" role="listitem">
                <div class="call-log-cell call-log-call-id">
                    <label class="call-log-select">
                        <input
                            type="checkbox"
                            class="contact-select-check"
                            value="<?= $lid ?>"
                            data-phone="<?= $e((string) $lead['phone_e164']) ?>"
                            data-name="<?= $e((string) $lead['name']) ?>"
                            data-dnc="<?= $isDnc ? '1' : '0' ?>"
                            <?= $isDnc || $dialBlocked ? 'disabled' : '' ?>
                            aria-label="Select <?= $e((string) $lead['name']) ?>"
                        >
                    </label>
                    <div class="call-log-cell-copy">
                        <span class="call-log-label">Record</span>
                        <strong class="call-log-value">#<?= $lid ?></strong>
                        <?php foreach ($origins as $origin): ?>
                            <span class="badge <?= $origin === 'crm' ? 'badge-success' : 'badge-info' ?>"><?= $e($origin === 'crm' ? 'From CRM' : ucfirst($origin)) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label">Candidate</span>
                    <strong class="call-log-value"><?= $e((string) $lead['name']) ?></strong>
                    <div class="phone-line-with-count">
                        <span class="call-log-subvalue mono"><?= $e((string) $lead['phone_e164']) ?></span>
                        <span class="badge <?= $leadPhoneCalls > 0 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $leadPhoneCalls ?> <?= $leadPhoneCalls === 1 ? 'call' : 'calls' ?></span>
                    </div>
                    <span class="call-log-subvalue">
                        <?= $e((string) $lead['source']) ?><?= !empty($lead['city']) ? ' · ' . $e((string) $lead['city']) : '' ?>
                    </span>
                    <?php if ($primaryCall !== null): ?>
                        <span class="call-log-subvalue mono hr-activity-call-id" title="<?= $e((string) ($leadCalls[0]['provider_call_id'] ?? '')) ?>">Latest call: <?= $e((string) ($leadCalls[0]['provider_call_id'] ?? '')) ?></span>
                    <?php endif; ?>
                </div>
                <div class="call-log-cell call-log-status">
                    <span class="call-log-label">Status</span>
                    <div class="call-log-status-pills">
                        <span class="stage-pill <?= $statusClass ?>"><i class="dot"></i> <?= $e($displayStage) ?></span>
                        <?php if (isset($interviewMap[$lid])): ?>
                            <span class="badge badge-info">Interview: <?= $e((string) $interviewMap[$lid]['stage']) ?></span>
                        <?php endif; ?>
                        <?php if ($isDnc): ?>
                            <span class="badge badge-danger">Do Not Call</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label">Duration</span>
                    <strong class="call-log-value"><?= $e($durShown) ?></strong>
                </div>
                <div class="call-log-cell">
                    <span class="call-log-label"><?= !empty($lead['latest_call_at']) ? 'Last Call' : 'Added' ?></span>
                    <strong class="call-log-value"><?= $e($startedIst) ?> IST</strong>
                </div>
                <div class="call-log-recording">
                    <span class="call-log-label">Notes / नोट्स</span>
                    <p class="hr-candidate-notes"><?= nl2br($e($summaryText)) ?></p>
                    <span class="call-log-label">Call Audio</span>
                    <?php if ($hasRecording): ?>
                        <audio controls preload="none" class="mini-audio" src="/calls/<?= (int) ($primaryCall['call_id'] ?? $lead['call_id']) ?>/audio" data-audio-player aria-label="Call recording for <?= $e((string) $lead['name']) ?>"></audio>
                    <?php else: ?>
                        <span class="call-log-no-audio">No recording</span>
                    <?php endif; ?>
                </div>
                <div class="call-log-actions hr-activity-actions" aria-label="Actions for <?= $e((string) $lead['name']) ?>">
                    <?php if ($canEditLead): ?>
                        <?php
                        $rowDeptName = (string) ($lead['department_name'] ?? $deptName);
                        if ($rowDeptName === 'HR Calling'): ?>
                            <form method="POST" action="/department/stage" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="department" value="<?= $e($rowDeptName) ?>">
                                <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                <button type="submit" name="department_stage" value="Interview Interested" class="btn btn-sm <?= $st === 'Interview Interested' ? 'btn-success' : 'btn-secondary' ?>">Interested</button>
                            </form>
                            <form method="POST" action="/department/stage" class="inline-form">
                                <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                <input type="hidden" name="department" value="<?= $e($rowDeptName) ?>">
                                <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                <button type="submit" name="department_stage" value="Not Interested" class="btn btn-sm <?= $st === 'Not Interested' ? 'btn-danger' : 'btn-secondary' ?>">Not Interested</button>
                            </form>
                        <?php endif; ?>
                        <div class="status-menu-wrap">
                            <button
                                type="button"
                                id="crm-status-trigger-<?= $lid ?>"
                                class="btn btn-secondary btn-sm status-menu-trigger"
                                popovertarget="crm-status-menu-<?= $lid ?>"
                                aria-haspopup="menu"
                                aria-expanded="false"
                            >
                                Update Status <span class="status-caret" aria-hidden="true">&#9662;</span>
                            </button>
                            <div id="crm-status-menu-<?= $lid ?>" popover="auto" class="status-menu-popover">
                                <form method="POST" action="/department/stage" class="status-menu-form">
                                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                                    <input type="hidden" name="department" value="<?= $e((string) ($lead['department_name'] ?? $deptName)) ?>">
                                    <input type="hidden" name="lead_id" value="<?= $lid ?>">
                                    <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                                    <div class="status-menu-list" focusgroup="menu nomemory" aria-labelledby="crm-status-trigger-<?= $lid ?>">
                                        <?php foreach (StageCatalog::CALL_STATUSES as $outcomeOption):
                                            $isCurrent = $st === $outcomeOption;
                                            $optDot = match ($outcomeOption) {
                                                'Interview Interested' => 'dot-success',
                                                'Call Failed', 'Wrong Number', 'Not Interested' => 'dot-danger',
                                                'Pending Call', 'Not Received' => 'dot-warning',
                                                default => 'dot-info',
                                            };
                                            ?>
                                            <button
                                                type="submit"
                                                name="department_stage"
                                                value="<?= $e($outcomeOption) ?>"
                                                class="status-menu-item<?= $isCurrent ? ' is-current' : '' ?>"
                                                <?= $isCurrent ? 'aria-current="true"' : '' ?>
                                            >
                                                <span class="dot <?= $optDot ?>" aria-hidden="true"></span>
                                                <span class="status-menu-label"><?= $e($outcomeOption) ?></span>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </form>
                            </div>
                        </div>
                    <?php endif; ?>
                    <?php if ($canCall && !$isDnc && !$dialBlocked): ?>
                        <button type="button" class="btn btn-primary btn-sm" data-trigger-call data-lead-id="<?= $lid ?>" data-call-department="<?= $e($deptName) ?>" data-lead-name="<?= $e((string) $lead['name']) ?>" data-lead-phone="<?= $e((string) $lead['phone_e164']) ?>">Call</button>
                    <?php endif; ?>
                    <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($leadPayload) ?>">Details</button>
                    <?php if (isset($interviewMap[$lid])): ?>
                        <a class="btn btn-secondary btn-sm" href="/department?name=HR+Interview&amp;q=<?= rawurlencode((string) $lead['phone_e164']) ?>">Interview</a>
                    <?php endif; ?>
                    <?php if ($waDigits !== ''): ?>
                        <a href="https://wa.me/<?= $e($waDigits) ?>" target="_blank" rel="noopener noreferrer" class="btn btn-secondary btn-sm" title="Open WhatsApp">WA</a>
                    <?php endif; ?>
                    <?php if ($canEditLead): ?>
                        <form method="POST" action="/contacts/dnc" class="inline-form">
                            <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                            <input type="hidden" name="lead_id" value="<?= $lid ?>">
                            <input type="hidden" name="department" value="<?= $e((string) $lead['department_name']) ?>">
                            <input type="hidden" name="redirect_to" value="<?= $e($currentUrl) ?>">
                            <button type="submit" class="btn btn-secondary btn-sm"><?= $isDnc ? 'Allow' : 'DNC' ?></button>
                        </form>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
    <?php endif; ?>
</div>
<?php if ($isHrCalling && (int) ($activityPageCount ?? 1) > 1): ?>
    <nav class="pagination" aria-label="Candidate pages">
        <span class="text-muted">Page <?= (int) $activityPage ?> of <?= (int) $activityPageCount ?></span>
        <?php if ((int) $activityPage > 1): ?>
            <a class="btn btn-secondary btn-sm" href="<?= $e('/department?' . http_build_query(array_merge($currentParams, ['activity_page' => (int) $activityPage - 1]))) ?>">Previous</a>
        <?php endif; ?>
        <?php if ((int) $activityPage < (int) $activityPageCount): ?>
            <a class="btn btn-secondary btn-sm" href="<?= $e('/department?' . http_build_query(array_merge($currentParams, ['activity_page' => (int) $activityPage + 1]))) ?>">Next</a>
        <?php endif; ?>
    </nav>
<?php endif; ?>
