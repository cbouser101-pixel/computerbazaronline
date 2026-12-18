<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
require $root . '/src/Bootstrap.php';
\LeadOps\Bootstrap::registerAutoloader($root);
\LeadOps\Core\Env::load($root . '/.env');
$stamp = $root . '/storage/worker-heartbeat.json';
$heartbeat = is_file($stamp) ? (json_decode((string) file_get_contents($stamp), true) ?: []) : [];
$report = ['worker_checked_in_recently' => time() - (int) ($heartbeat['ts'] ?? 0) < 180];
try {
    $db = \LeadOps\Core\Database::connect(require $root . '/config/database.php');
    $pdo = $db->pdo();
    $report['database'] = 'connected';
    $report['departments'] = $pdo->query("SELECT d.name,d.auto_call_enabled,d.calling_start,d.calling_end,CASE WHEN d.vozon_agent_id IS NULL OR d.vozon_agent_id='' THEN 0 ELSE 1 END AS agent_configured FROM departments d WHERE d.enabled=1")->fetchAll();
    $report['queue'] = $pdo->query("SELECT d.name,j.status,j.trigger_type,COUNT(*) AS total,MIN(j.run_after) AS earliest_due_utc FROM outbound_call_jobs j JOIN departments d ON d.id=j.department_id GROUP BY d.name,j.status,j.trigger_type")->fetchAll();
    $report['feedback_waiting'] = [];
    $stmt = $pdo->query("SELECT l.department_stage,l.custom_fields_json,l.do_not_call FROM leads l JOIN departments d ON d.id=l.department_id WHERE d.name='Feedback' AND l.deleted_at IS NULL AND l.department_stage='Pending Feedback'");
    foreach ($stmt->fetchAll() as $row) {
        $plan = \LeadOps\Domain\Department\OrderWorkflow::callPlan('Feedback', json_decode((string) ($row['custom_fields_json'] ?? '{}'), true) ?: [], (string) $row['department_stage']);
        $reason = (int) $row['do_not_call'] === 1 ? 'Do Not Call' : (string) $plan['reason'];
        $report['feedback_waiting'][$reason] = ($report['feedback_waiting'][$reason] ?? 0) + 1;
    }
} catch (\Throwable $e) {
    $report['database'] = 'unavailable';
    $report['database_error_code'] = $e->getPrevious() !== null ? $e->getPrevious()->getCode() : $e->getCode();
    $report['action'] = 'Verify the configured MySQL service/connection before running migrations and the automatic calling worker.';
}
echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
exit($report['database'] === 'connected' ? 0 : 1);
