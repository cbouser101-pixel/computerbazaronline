<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

/**
 * Reusable Recent Calls & Recordings card.
 * Expects: $recentCalls (list<array>), $syncReturnTo (string), $recentCallsTitle (string)
 */
$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$recentCalls = $recentCalls ?? [];
$phoneCallCounts = $phoneCallCounts ?? [];
$syncReturnTo = $syncReturnTo ?? '/';
$recentCallsTitle = $recentCallsTitle ?? 'Recent Calls & Recordings';
$hideSyncButton = !empty($hideSyncButton);
?>
<section class="software-card flush" id="recentCallsSection" data-live-sync-section>
    <div class="card-header-clean card-header-padded">
        <div>
            <h2 class="card-title-clean"><?= $e($recentCallsTitle) ?></h2>
            <span class="text-muted">Live Vozon AI calls · Direct audio playback &amp; transcripts</span>
        </div>
        <div class="inline-form">
            <span id="liveSyncStatusBadge" class="la-chip la-chip-emerald">Background sync</span>
            <?php if (!$hideSyncButton): ?>
                <form method="POST" action="/calls/sync" class="inline-form">
                    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
                    <input type="hidden" name="return_to" value="<?= $e($syncReturnTo) ?>">
                    <button type="submit" class="btn btn-secondary btn-sm">Sync Vozon</button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div tabindex="0" role="region" aria-labelledby="recentCallsCaption" class="table-wrapper responsive-stack">
        <table class="la-table">
            <caption id="recentCallsCaption" class="visually-hidden">Recent calls and audio recordings</caption>
            <thead>
                <tr>
                    <th>Lead / Number</th>
                    <th>Agent &amp; Dept</th>
                    <th>Status</th>
                    <th>Duration</th>
                    <th>Audio Recording</th>
                    <th>Transcript</th>
                    <th>Started (IST)</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($recentCalls === []): ?>
                    <tr><td colspan="7">No calls synced yet. Click <strong>Sync Vozon Calls</strong> above to fetch recent calls and recordings from Vozon.</td></tr>
                <?php else: ?>
                    <?php foreach ($recentCalls as $rc):
                        $cid = (int) $rc['id'];
                        $dur = (int) ($rc['duration_sec'] ?? 0);
                        $durFmt = $dur > 0 ? sprintf('%d:%02d', intdiv($dur, 60), $dur % 60) : '0:00';
                        $st = strtolower((string) ($rc['status'] ?? 'queued'));
                        $stBadge = match (true) {
                            in_array($st, ['completed', 'ended', 'user-ended', 'agent-ended', 'success'], true) => 'pill-dot-success',
                            in_array($st, ['failed', 'error', 'busy', 'no-answer'], true) => 'pill-dot-danger',
                            default => 'pill-dot-info',
                        };
                        $hasRec = !empty($rc['recording_url']);
                        $rawTrans = trim((string) ($rc['transcription'] ?? ''));
                        $turns = CallClassifier::parseTurnsFromRaw($rawTrans);
                        $leadName = trim((string) ($rc['lead_name'] ?? ''));
                        if ($leadName === '') {
                            $leadName = 'Caller';
                        }
                        $phoneShown = (string) ($rc['direction'] === 'inbound' ? ($rc['from_number'] ?: $rc['to_number']) : ($rc['to_number'] ?: $rc['from_number']));
                        $leadPhone = (string) ($rc['lead_phone_e164'] ?? '');
                        $phoneMismatch = !empty($rc['lead_id']) && PhoneNormalizer::toE164($phoneShown) !== PhoneNormalizer::toE164($leadPhone);
                        if ($phoneMismatch) {
                            $leadName = 'Name unavailable';
                        }
                        $modalPayload = Sanitizer::jsonForScript([
                            'id' => (int) ($rc['lead_id'] ?? 0),
                            'name' => $leadName,
                            'phone_e164' => $phoneShown,
                            'city' => (string) ($rc['lead_city'] ?? ''),
                            'source' => (string) ($rc['lead_source'] ?? ($rc['department_name'] ?? '')),
                            'interest_summary' => (string) ($rc['lead_call_status'] ?? $rc['status']),
                            'ai_notes' => '',
                            'transcript' => $rawTrans,
                            'transcript_turns' => $turns,
                            'has_recording' => $hasRec,
                            'call_id' => $cid,
                        ]);
                        ?>
                        <tr>
                            <td data-label="Lead / Number">
                                <?php
                                $rcPhoneKey = CallRepository::phoneLookupKey($phoneShown);
                                $rcPhoneCalls = $rcPhoneKey !== '' ? (int) ($phoneCallCounts[$rcPhoneKey] ?? 1) : 0;
                                ?>
                                <div class="phone-line-with-count">
                                    <strong class="mono"><?= $e($phoneShown ?: 'Unknown') ?></strong>
                                    <?php if ($phoneShown !== ''): ?>
                                        <span class="badge <?= $rcPhoneCalls > 1 ? 'badge-info' : 'badge-neutral' ?> call-count-badge" title="Total calls to this number"><?= $rcPhoneCalls ?> <?= $rcPhoneCalls === 1 ? 'call' : 'calls' ?></span>
                                    <?php endif; ?>
                                </div>
                                <?php if ($phoneMismatch): ?><div class="text-muted">Linked contact number differs</div><?php endif; ?>
                                <div class="text-muted"><?= $e($leadName) ?> · <?= $e(ucfirst((string) ($rc['direction'] ?? 'outbound'))) ?></div>
                            </td>
                            <td data-label="Agent &amp; Dept">
                                <div><?= $e((string) ($rc['agent_name'] ?: ($rc['agent_id'] ?: 'Vozon Agent'))) ?></div>
                                <div class="text-muted"><?= $e((string) ($rc['department_name'] ?: 'Unassigned')) ?></div>
                            </td>
                            <td data-label="Status">
                                <span class="stage-pill <?= $stBadge ?>"><i class="dot"></i> <?= $e(ucfirst($st)) ?></span>
                            </td>
                            <td data-label="Duration" class="mono"><?= $e($durFmt) ?></td>
                            <td data-label="Recording">
                                <?php if ($hasRec): ?>
                                    <audio controls preload="none" class="mini-audio" src="/calls/<?= $cid ?>/audio" data-audio-player></audio>
                                <?php else: ?>
                                    <span class="text-muted">No audio</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Transcript">
                                <?php if ($turns !== [] || $hasRec): ?>
                                    <button type="button" class="btn btn-secondary btn-sm" data-view-transcript data-lead-json="<?= $e($modalPayload) ?>">
                                        <?= $turns !== [] ? 'View Transcript' : 'Open Audio' ?>
                                    </button>
                                <?php else: ?>
                                    <span class="text-muted">—</span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Started" class="text-muted"><?= $e(Clock::formatUtcToIst((string) $rc['started_at'], 'M d, H:i')) ?></td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</section>
