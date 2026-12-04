<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;
use LeadOps\Domain\Call\CallClassifier;

$container = Bootstrap::boot($root);
$container->db->migrate($root . '/database/migrations');
$apply = in_array('--apply', $argv, true);
$pdo = $container->db->pdo();

$manualRows = $pdo->query("SELECT entity_id FROM `audit_logs` WHERE `action` = 'call_outcome_manually_marked' AND `entity_type` = 'call'")->fetchAll(PDO::FETCH_COLUMN);
$manualIds = array_flip(array_map('intval', $manualRows));

$hrCalling = $container->deptRepo->findByName('HR Calling');
$hrInterview = $container->deptRepo->findByName('HR Interview');
$hrCallingId = $hrCalling ? (int) $hrCalling['id'] : 0;
$hrInterviewId = $hrInterview ? (int) $hrInterview['id'] : 0;

$stmt = $pdo->query(
    "SELECT c.*,
            (SELECT cl.id FROM `call_logs` cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1) AS latest_log_id,
            (SELECT cl.status_assigned FROM `call_logs` cl WHERE cl.call_id = c.id ORDER BY cl.id DESC LIMIT 1) AS latest_outcome
     FROM `calls` c
     WHERE c.deleted_at IS NULL
     ORDER BY c.id ASC"
);

$reviewed = 0;
$changed = 0;
$inserted = 0;
$routed = 0;
$transitions = [];

foreach ($stmt->fetchAll() as $call) {
    $callId = (int) $call['id'];
    if (isset($manualIds[$callId])) {
        continue;
    }
    $analysis = json_decode((string) ($call['analysis_json'] ?? ''), true);
    $analysis = is_array($analysis) ? $analysis : [];
    if (!empty($analysis['openai']['outcome']) && ($call['ai_analysis_status'] ?? '') === 'done') {
        continue;
    }

    $reviewed++;
    $newOutcome = CallClassifier::classify([
        'status' => (string) ($call['status'] ?? ''),
        'durationSeconds' => (int) ($call['duration_sec'] ?? 0),
        'endReason' => (string) ($analysis['endReason'] ?? ''),
        'recordingUrl' => (string) ($call['recording_url'] ?? ''),
        'structuredOutput' => is_array($analysis['structuredOutput'] ?? null) ? $analysis['structuredOutput'] : [],
        'transcript' => (string) ($call['transcription'] ?? ''),
    ]);

    $oldOutcome = (string) ($call['latest_outcome'] ?? '');
    if ($oldOutcome !== '' && $oldOutcome === $newOutcome) {
        continue;
    }

    $key = ($oldOutcome !== '' ? $oldOutcome : '(none)') . ' -> ' . $newOutcome;
    $transitions[$key] = ($transitions[$key] ?? 0) + 1;
    $changed++;

    if (!$apply) {
        continue;
    }

    $logId = (int) ($call['latest_log_id'] ?? 0);
    if ($logId > 0) {
        $pdo->prepare('UPDATE `call_logs` SET `status_assigned` = ? WHERE `id` = ?')
            ->execute([$newOutcome, $logId]);
    } else {
        $pdo->prepare('INSERT INTO `call_logs` (`lead_id`, `call_id`, `provider_call_id`, `duration_sec`, `status_assigned`, `recording_url`, `transcript`, `called_at`) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([
                $call['lead_id'],
                $callId,
                $call['provider_call_id'],
                $call['duration_sec'],
                $newOutcome,
                $call['recording_url'],
                $call['transcription'],
                $call['started_at'],
            ]);
        $inserted++;
    }

    $leadId = (int) ($call['lead_id'] ?? 0);
    if ($leadId > 0 && (int) ($call['department_id'] ?? 0) === $hrCallingId) {
        if ($newOutcome === 'Interview Interested') {
            if ($container->interviewRepo->ensureForLead($leadId, 'Pending Scheduling', 'Identified Interview Interested from call transcript.')) {
                $routed++;
            }
            if ($hrInterviewId > 0) {
                $lead = $container->leadRepo->findById($leadId);
                if ($lead !== null && (int) $lead['department_id'] === $hrCallingId) {
                    $container->leadRepo->moveDepartment($leadId, $hrCallingId, $hrInterviewId, 'Interview Pending');
                }
            }
        } elseif ($oldOutcome === 'Interview Interested') {
            $stillInterestedStmt = $pdo->prepare(
                "SELECT COUNT(*) FROM `calls` c INNER JOIN `call_logs` cl ON cl.call_id = c.id
                 WHERE c.lead_id = ? AND c.deleted_at IS NULL
                   AND cl.id = (SELECT MAX(cl2.id) FROM `call_logs` cl2 WHERE cl2.call_id = c.id)
                   AND cl.status_assigned = 'Interview Interested'"
            );
            $stillInterestedStmt->execute([$leadId]);
            if ((int) $stillInterestedStmt->fetchColumn() === 0) {
                $pdo->prepare("DELETE FROM `interviews` WHERE `lead_id` = ? AND `stage` = 'Pending Scheduling' AND `scheduled_date` IS NULL")
                    ->execute([$leadId]);
                if ($hrInterviewId > 0) {
                    $lead = $container->leadRepo->findById($leadId);
                    if ($lead !== null && (int) $lead['department_id'] === $hrInterviewId) {
                        $container->leadRepo->moveDepartment($leadId, $hrInterviewId, $hrCallingId, $newOutcome);
                    }
                }
            }
        }
    }
}

echo ($apply ? 'Applied' : 'Dry run') . ": reviewed {$reviewed} calls; {$changed} updated ({$inserted} missing call_logs created; {$routed} new interviews routed).\n";
foreach ($transitions as $label => $cnt) {
    echo "  {$label}: {$cnt}\n";
}
