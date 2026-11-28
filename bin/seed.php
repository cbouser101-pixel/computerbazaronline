<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;
use LeadOps\Core\Env;

$container = Bootstrap::boot($root);
$container->db->migrate($root . '/database/migrations');
$container->deptRepo->seedDefaults((string) $container->appConfig->get('vozon.default_agent_id', ''));
$createdAdmin = $container->userRepo->seedInitialAdmin(
    Env::get('DASHBOARD_ADMIN_USER', ''),
    Env::get('DASHBOARD_ADMIN_PASSWORD', '')
);

$syncCount = 0;
if ($container->vozon->isConfigured()) {
    $syncRes = $container->syncService->syncIncremental(true, 40, 45);
    $syncCount = (int) ($syncRes['calls_synced'] ?? 0);
}

echo "Seed complete. Departments ready. Initial admin created: " . ($createdAdmin ? 'yes' : 'no (already exists or env password < 12 chars)') . ". Vozon calls synced: {$syncCount}." . PHP_EOL;
