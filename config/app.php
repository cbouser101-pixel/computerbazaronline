<?php
declare(strict_types=1);

$resolveVozonBackendKey = static function (): string {
    $envKey = \LeadOps\Core\Env::get('VOZON_API_KEY', '');
    if ($envKey !== '') {
        return $envKey;
    }
    $profileDir = (string) (getenv('USERPROFILE') ?: (getenv('HOME') ?: ''));
    if ($profileDir !== '') {
        $keyPath = rtrim($profileDir, "\\/") . DIRECTORY_SEPARATOR . '.leadops' . DIRECTORY_SEPARATOR . 'vozon-api-key.txt';
        if (is_file($keyPath)) {
            $raw = (string) @file_get_contents($keyPath);
            $raw = (string) preg_replace('/^\xEF\xBB\xBF/', '', $raw);
            $firstLine = trim((string) strtok($raw, "\r\n"));
            if (stripos($firstLine, 'VOZON_API_KEY=') === 0) {
                $firstLine = trim(substr($firstLine, 14));
            }
            $fileKey = trim($firstLine, " \t\n\r\0\x0B\"'");
            if ($fileKey !== '') {
                return $fileKey;
            }
        }
    }
    return '';
};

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
        'api_key' => $resolveVozonBackendKey(),
        'default_agent_id' => \LeadOps\Core\Env::get('VOZON_AGENT_ID', ''),
        'webhook_secret' => \LeadOps\Core\Env::get('VOZON_WEBHOOK_SECRET', ''),
        'allowed_media_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', \LeadOps\Core\Env::get(
                'VOZON_ALLOWED_MEDIA_HOSTS',
                'api.vozon.ai,vozon.ai,cdn.vozon.ai,livekit.cloud,amazonaws.com,storage.googleapis.com,cloudflarestorage.com,r2.dev,digitaloceanspaces.com'
            ))
        ))),
        'timeout_seconds' => 40,
        'max_agent_concurrency' => 1,
        'max_workspace_concurrency' => 3,
        'min_dispatch_interval_ms' => 2500,
    ],
    'worker' => [
        'token' => \LeadOps\Core\Env::get('LEADOPS_WORKER_TOKEN', ''),
        'lease_seconds' => 120,
        'batch_size' => 10,
    ],
    'openai' => [
        'api_key' => \LeadOps\Core\Env::get('OPENAI_API_KEY', ''),
        'model' => \LeadOps\Core\Env::get('OPENAI_MODEL', 'gpt-4.1-mini'),
    ],
    'crm' => [
        'result_webhook_url' => \LeadOps\Core\Env::get('CRM_RESULT_WEBHOOK_URL', ''),
        'result_webhook_secret' => \LeadOps\Core\Env::get('CRM_RESULT_WEBHOOK_SECRET', ''),
    ],
];
