<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';

use LeadOps\Bootstrap;

$container = Bootstrap::boot($root);
$container->db->migrate($root . '/database/migrations');

echo "Migrations applied cleanly on driver: " . $container->db->driver() . PHP_EOL;
