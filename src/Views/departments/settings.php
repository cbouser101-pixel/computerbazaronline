<?php
declare(strict_types=1);

use LeadOps\Core\Clock;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\Sanitizer;

$e = static fn (?string $v): string => Sanitizer::e($v);
$csrf = CsrfGuard::token();
$hours12 = ['12', '01', '02', '03', '04', '05', '06', '07', '08', '09', '10', '11'];
$minutes60 = array_map(static fn (int $m): string => str_pad((string) $m, 2, '0', STR_PAD_LEFT), range(0, 59));
?>
<div class="page-header">
    <div>
        <h1>Department Calling &amp; Agent Setup</h1>
        <p>Assign Vozon AI agents per department, define IST calling hours (AM / PM), and toggle automatic dialing for new contacts.</p>
    </div>
</div>

<form method="POST" action="/department-settings" class="software-card flush" data-validate="true">
    <input type="hidden" name="_csrf" value="<?= $e($csrf) ?>">
    <div tabindex="0" role="region" aria-labelledby="deptSetupCaption" class="table-wrapper responsive-stack">
        <table class="software-table">
            <caption id="deptSetupCaption" class="visually-hidden">Department calling settings</caption>
            <thead>
                <tr>
                    <th>Department</th>
                    <th>Contacts</th>
                    <th>Start (IST)</th>
                    <th>End (IST)</th>
                    <th>Vozon Agent</th>
                    <th>Retry Attempts</th>
                    <th>Retry After</th>
                    <th>Auto-Call New Leads</th>
                    <th>Workspace</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($departments as $i => $d):
                    $startParts = Clock::splitHm12h((string) $d['calling_start']) ?? ['hour' => '09', 'minute' => '00', 'ampm' => 'AM'];
                    $endParts = Clock::splitHm12h((string) $d['calling_end']) ?? ['hour' => '06', 'minute' => '00', 'ampm' => 'PM'];
                    $deptLabel = (string) $d['name'];
                    if (in_array(strtolower($deptLabel), ['accounts', 'complaints'], true)) {
                        continue;
                    }
                    $deptDisplay = strcasecmp($deptLabel, 'Field Payment') === 0
                        ? 'Failed Payment'
                        : (strcasecmp($deptLabel, 'Feedback') === 0 ? 'Feedback & Complaints' : $deptLabel);
                    ?>
                    <tr>
                        <td data-label="Department">
                            <strong><?= $e($deptDisplay) ?></strong>
                            <?php $sharedHint = \LeadOps\Domain\Department\SharedAgentGroups::settingsHint($deptLabel); ?>
                            <?php if ($sharedHint !== ''): ?>
                                <div class="text-muted" style="font-size:11px;margin-top:2px;"><?= $e($sharedHint) ?></div>
                            <?php endif; ?>
                            <input type="hidden" name="name[<?= $i ?>]" value="<?= $e($deptLabel) ?>">
                        </td>
                        <td data-label="Contacts"><?= (int) $d['contact_count'] ?></td>
                        <td data-label="Start">
                            <div class="time-12h-group" role="group" aria-label="<?= $e($deptLabel) ?> start time">
                                <select class="form-control time-12h-select" name="calling_start_hour[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> start hour">
                                    <?php foreach ($hours12 as $h): ?>
                                        <option value="<?= $h ?>" <?= $startParts['hour'] === $h ? 'selected' : '' ?>><?= $h ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="time-12h-sep" aria-hidden="true">:</span>
                                <select class="form-control time-12h-select" name="calling_start_minute[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> start minute">
                                    <?php foreach ($minutes60 as $m): ?>
                                        <option value="<?= $m ?>" <?= $startParts['minute'] === $m ? 'selected' : '' ?>><?= $m ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select class="form-control time-12h-ampm" name="calling_start_ampm[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> start AM or PM">
                                    <option value="AM" <?= $startParts['ampm'] === 'AM' ? 'selected' : '' ?>>AM</option>
                                    <option value="PM" <?= $startParts['ampm'] === 'PM' ? 'selected' : '' ?>>PM</option>
                                </select>
                            </div>
                        </td>
                        <td data-label="End">
                            <div class="time-12h-group" role="group" aria-label="<?= $e($deptLabel) ?> end time">
                                <select class="form-control time-12h-select" name="calling_end_hour[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> end hour">
                                    <?php foreach ($hours12 as $h): ?>
                                        <option value="<?= $h ?>" <?= $endParts['hour'] === $h ? 'selected' : '' ?>><?= $h ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <span class="time-12h-sep" aria-hidden="true">:</span>
                                <select class="form-control time-12h-select" name="calling_end_minute[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> end minute">
                                    <?php foreach ($minutes60 as $m): ?>
                                        <option value="<?= $m ?>" <?= $endParts['minute'] === $m ? 'selected' : '' ?>><?= $m ?></option>
                                    <?php endforeach; ?>
                                </select>
                                <select class="form-control time-12h-ampm" name="calling_end_ampm[<?= $i ?>]" required aria-label="<?= $e($deptLabel) ?> end AM or PM">
                                    <option value="AM" <?= $endParts['ampm'] === 'AM' ? 'selected' : '' ?>>AM</option>
                                    <option value="PM" <?= $endParts['ampm'] === 'PM' ? 'selected' : '' ?>>PM</option>
                                </select>
                            </div>
                        </td>
                        <td data-label="Vozon Agent">
                            <select class="form-control department-agent-select" name="agent_id[<?= $i ?>]" data-selected="<?= $e((string) $d['vozon_agent_id']) ?>" aria-label="<?= $e($deptLabel) ?> agent">
                                <option value="">Loading agents...</option>
                            </select>
                        </td>
                        <?php
                        $retryCount = max(0, min(10, (int) ($d['auto_retry_attempts'] ?? 1)));
                        $retryMinutes = max(1, (int) ($d['auto_retry_delay_minutes'] ?? 60));
                        $isHoursUnit = $retryMinutes >= 60 && ($retryMinutes % 60) === 0;
                        $retryDisplayVal = $isHoursUnit ? (int) ($retryMinutes / 60) : $retryMinutes;
                        ?>
                        <td data-label="Retry Attempts">
                            <input type="number" class="form-control retry-count-input" name="auto_retry_attempts[<?= $i ?>]" min="0" max="10" value="<?= $retryCount ?>" aria-label="<?= $e($deptLabel) ?> retry attempts">
                        </td>
                        <td data-label="Retry After">
                            <div class="time-12h-group">
                                <input type="number" class="form-control retry-delay-input" name="auto_retry_delay_value[<?= $i ?>]" min="1" max="1440" value="<?= $retryDisplayVal ?>" aria-label="<?= $e($deptLabel) ?> retry after duration">
                                <select class="form-control retry-unit-select" name="auto_retry_delay_unit[<?= $i ?>]" aria-label="<?= $e($deptLabel) ?> retry unit">
                                    <option value="minutes" <?= !$isHoursUnit ? 'selected' : '' ?>>Minutes</option>
                                    <option value="hours" <?= $isHoursUnit ? 'selected' : '' ?>>Hours</option>
                                </select>
                            </div>
                        </td>
                        <td data-label="Auto-Call">
                            <input type="hidden" name="auto_call_enabled[<?= $i ?>]" value="0">
                            <label class="inline-form">
                                <input type="checkbox" name="auto_call_enabled[<?= $i ?>]" value="1" <?= (int) $d['auto_call_enabled'] === 1 ? 'checked' : '' ?>>
                                <span>Enabled</span>
                            </label>
                        </td>
                        <td data-label="Workspace">
                            <a class="btn btn-secondary btn-sm" href="/department?name=<?= rawurlencode($deptLabel) ?>">Open</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="pagination">
        <span class="text-muted">Only Live Vozon agents will accept outbound jobs.</span>
        <button type="submit" class="btn btn-primary">Save Department Setup</button>
    </div>
</form>
