<?php
declare(strict_types=1);

use LeadOps\Bootstrap;
use LeadOps\Core\Env;
use LeadOps\Core\Request;
use LeadOps\Http\AppKernel;

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

$container = Bootstrap::boot($root);

$proxies = $container->securityConfig->get('trusted_proxies', []);
$request = Request::fromGlobals(is_array($proxies) ? $proxies : []);

// Start hardened session only for non-external API routes (prevents empty session proliferation on bot/webhook hits)
$isExternalEndpoint = in_array($request->path(), ['/health', '/api/v1/leads', '/api/leads.php', '/api/v1/webhooks/vozon'], true);
if (!$isExternalEndpoint) {
    $container->auth->startSession($request, $root . '/storage/sessions');
}

// Self-bootstrap schema on a blank database & create initial admin/departments if missing
if (!$container->db->hasTable('users')) {
    $container->db->migrate($root . '/database/migrations');
}
if ($container->auth->userCount() === 0) {
    $container->deptRepo->seedDefaults((string) $container->appConfig->get('vozon.default_agent_id', ''));
    $container->userRepo->seedInitialAdmin(
        Env::get('DASHBOARD_ADMIN_USER', ''),
        Env::get('DASHBOARD_ADMIN_PASSWORD', '')
    );
}

$kernel = new AppKernel($container);
$response = $kernel->handle($request);
$response->send();
