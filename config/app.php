<?php
declare(strict_types=1);

return [
    'name' => \LeadOps\Core\Env::get('APP_NAME', 'LeadOps Enterprise'),
    'subtitle' => 'Candidate Calling & Multi-Department CRM',
    'version' => '4.0.0',
    'env' => \LeadOps\Core\Env::get('APP_ENV', 'production'),
    'debug' => \LeadOps\Core\Env::bool('APP_DEBUG', false),
    'base_url' => rtrim(\LeadOps\Core\Env::get('LEADOPS_BASE_URL', 'http://localhost:8000'), '/'),
    'timezone' => 'Asia/Kolkata',
    'storage_timezone' => 'UTC',
    'vozon' => [
        'base_url' => rtrim(\LeadOps\Core\Env::get('VOZON_BASE_URL', 'https://api.vozon.ai/api/v1'), '/'),
        'api_key' => \LeadOps\Core\Env::get('VOZON_API_KEY', ''),
        'default_agent_id' => \LeadOps\Core\Env::get('VOZON_AGENT_ID', ''),
        'webhook_secret' => \LeadOps\Core\Env::get('VOZON_WEBHOOK_SECRET', ''),
        'allowed_media_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', \LeadOps\Core\Env::get('VOZON_ALLOWED_MEDIA_HOSTS', 'api.vozon.ai,vozon.ai,cdn.vozon.ai,storage.googleapis.com,s3.amazonaws.com'))
        ))),
        'timeout_seconds' => 25,
    ],
    'worker' => [
        'token' => \LeadOps\Core\Env::get('LEADOPS_WORKER_TOKEN', ''),
        'lease_seconds' => 120,
        'batch_size' => 10,
    ],
];
