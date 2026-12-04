<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;
use LeadOps\Domain\Interview\ScheduleEvidence;

$container = Bootstrap::boot($root);
$container->db->migrate($root . '/database/migrations');
$apply = in_array('--apply', $argv, true);
$stmt = $container->db->pdo()->query(
    "SELECT i.lead_id, l.custom_fields_json, l.vozon_call_id, c.analysis_json
     FROM interviews i INNER JOIN leads l ON l.id = i.lead_id AND l.deleted_at IS NULL
     LEFT JOIN calls c ON c.provider_call_id = l.vozon_call_id AND c.lead_id = i.lead_id AND c.deleted_at IS NULL
     WHERE i.stage = 'Pending Scheduling' AND i.scheduled_date IS NULL"
);
$reviewed = 0;
$eligible = 0;
$updated = 0;
foreach ($stmt->fetchAll() as $row) {
    $reviewed++;
    $custom = json_decode((string) ($row['custom_fields_json'] ?? ''), true);
    $custom = is_array($custom) ? $custom : [];
    $slot = ScheduleEvidence::validate((string) ($custom['interview_date'] ?? ''), (string) ($custom['interview_time'] ?? ''));
    $source = 'saved HR Interview CRM fields';
    if ($slot === null) {
        $analysis = json_decode((string) ($row['analysis_json'] ?? ''), true);
        $analysis = is_array($analysis) ? $analysis : [];
        $slot = ScheduleEvidence::fromProvider(is_array($analysis['structuredOutput'] ?? null) ? $analysis['structuredOutput'] : []);
        $source = 'saved Vozon structured result';
        if ($slot === null) {
            $slot = ScheduleEvidence::fromAnalysis(is_array($analysis['openai'] ?? null) ? $analysis['openai'] : []);
            $source = 'saved analyzed call';
        }
    }
    if ($slot === null) {
        continue;
    }
    $eligible++;
    if ($apply && $container->interviewRepo->scheduleFromEvidence((int) $row['lead_id'], $slot['date'], $slot['time'], 'Reconciled from ' . $source . '.')) {
        $updated++;
    }
}
echo ($apply ? 'Applied' : 'Dry run') . ": reviewed $reviewed pending interviews; $eligible have an explicit saved date and time; $updated updated.\n";
