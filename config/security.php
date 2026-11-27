<?php
declare(strict_types=1);

use LeadOps\Core\Env;

return [
    'app_key' => Env::get('APP_KEY', ''),
    'trusted_proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', Env::get('TRUSTED_PROXIES', ''))
    ))),
    'session' => [
        'idle_timeout' => (int) Env::get('SESSION_IDLE_TIMEOUT', '1800'),
        'absolute_timeout' => (int) Env::get('SESSION_ABSOLUTE_TIMEOUT', '43200'),
        'name_http' => 'leadops_sid',
        'name_https' => '__Host-leadops_sid',
    ],
    'login_rate_limit' => [
        'max_attempts' => 5,
        'base_lock_seconds' => 300,
    ],
    'api_rate_limit' => [
        'max_requests_per_minute' => (int) Env::get('API_RATE_LIMIT_PER_MIN', '120'),
    ],
    'upload' => [
        'max_bytes' => 5 * 1024 * 1024,
        'allowed_extensions' => ['csv', 'txt'],
    ],
];
