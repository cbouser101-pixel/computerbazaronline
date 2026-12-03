<?php
declare(strict_types=1);

use LeadOps\Core\Env;

$root = dirname(__DIR__);
$sqlitePath = trim(Env::get('SQLITE_PATH', ''));

return [
    'driver' => Env::get('DB_DRIVER', 'mysql'),
    'mysql' => [
        'host' => Env::get('DB_HOST', '127.0.0.1'),
        'port' => (int) Env::get('DB_PORT', '3306'),
        'database' => Env::get('DB_NAME', 'dashboard_db'),
        'username' => Env::get('DB_USER', 'root'),
        'password' => Env::get('DB_PASS', ''),
        'charset' => 'utf8mb4',
    ],
    'sqlite' => [
        'path' => $sqlitePath !== '' ? $sqlitePath : $root . '/storage/leadops_v4.sqlite',
    ],
    'allow_sqlite_fallback' => Env::get('APP_ENV', 'production') !== 'production',
];
