<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Vozon;

use LeadOps\Core\Logger;
use LeadOps\Infrastructure\Persistence\SettingsRepository;

final class VozonClient implements VozonClientInterface
{
    private string $baseUrl;
    private string $envApiKey;
    private int $timeoutSeconds;
    private SettingsRepository $settings;
    private Logger $logger;

    /** @var array{fetched_at: int, agents: list<array{id: string, name: string, status: string}>}|null */
    private ?array $agentsCache = null;

    public function __construct(
        string $baseUrl,
        string $envApiKey,
        int $timeoutSeconds,
        SettingsRepository $settings,
        Logger $logger
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->envApiKey = trim($envApiKey);
        $this->timeoutSeconds = max(5, $timeoutSeconds);
        $this->settings = $settings;
        $this->logger = $logger;
    }

    public function resolveApiKey(): string
    {
        $stored = $this->settings->get('vozon_api_key', '');
        if ($stored !== '') {
            return $stored;
        }
        return $this->envApiKey;
    }

    public function isConfigured(): bool
    {
        return $this->resolveApiKey() !== '';
    }

    public function listAgents(bool $bypassCache = false): array
    {
        if (!$bypassCache && $this->agentsCache !== null && (time() - $this->agentsCache['fetched_at']) < 60) {
            return ['success' => true, 'agents' => $this->agentsCache['agents'], 'error' => '', 'http_code' => 200];
        }

        $res = $this->request('GET', 'agents');
        if (!$res['success']) {
            return ['success' => false, 'agents' => [], 'error' => $res['error'], 'http_code' => $res['http_code']];
        }

        $rawItems = self::extractItems($res['data'], ['agents', 'data', 'results']);
        $agents = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? ($item['agentId'] ?? ($item['_id'] ?? '')));
            if ($id === '') {
                continue;
            }
            $agents[] = [
                'id' => $id,
                'name' => (string) ($item['name'] ?? ($item['agentName'] ?? $id)),
                'status' => (string) ($item['status'] ?? ($item['deploymentStatus'] ?? '')),
            ];
        }

        $this->agentsCache = ['fetched_at' => time(), 'agents' => $agents];
        return ['success' => true, 'agents' => $agents, 'error' => '', 'http_code' => 200];
    }

    public function triggerOutboundCall(string $agentId, string $phoneE164, array $metadata = [], string $idempotencyKey = ''): array
    {
        $payload = [
            'agentId' => $agentId,
            'phoneNumber' => $phoneE164,
            'metadata' => $metadata,
        ];
        $headers = [];
        if ($idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $res = $this->request('POST', 'calls/outbound', $payload, $headers);
        $callData = isset($res['data']['call']) && is_array($res['data']['call'])
            ? $res['data']['call']
            : ($res['data'] ?? []);
        $callId = (string) ($callData['id'] ?? ($callData['callId'] ?? ($callData['_id'] ?? '')));

        return [
            'success' => $res['success'],
            'uncertain_timeout' => $res['curl_errno'] === 28,
            'http_code' => $res['http_code'],
            'call_id' => $callId,
            'data' => is_array($callData) ? $callData : [],
            'error' => $res['error'],
        ];
    }

    public function getCall(string $callId): array
    {
        $res = $this->request('GET', 'calls/' . rawurlencode($callId));
        $call = isset($res['data']['call']) && is_array($res['data']['call'])
            ? $res['data']['call']
            : ($res['data'] ?? []);
        return [
            'success' => $res['success'],
            'http_code' => $res['http_code'],
            'data' => is_array($call) ? $call : [],
            'error' => $res['error'],
        ];
    }

    public function listCalls(string $agentId, int $page = 1, int $limit = 100): array
    {
        $query = 'calls?' . http_build_query(['agentId' => $agentId, 'limit' => $limit, 'page' => $page]);
        $res = $this->request('GET', $query);
        if (!$res['success']) {
            return ['success' => false, 'http_code' => $res['http_code'], 'calls' => [], 'total_pages' => 1, 'error' => $res['error']];
        }
        $calls = self::extractItems($res['data'], ['calls', 'data', 'results']);
        $totalPages = (int) ($res['data']['pagination']['pages'] ?? 1);
        return [
            'success' => true,
            'http_code' => $res['http_code'],
            'calls' => $calls,
            'total_pages' => max(1, $totalPages),
            'error' => '',
        ];
    }

    public function fetchMedia(string $url): array
    {
        $ch = curl_init($url);
        if ($ch === false) {
            return ['success' => false, 'status' => 502, 'content_type' => '', 'body' => '', 'error' => 'Failed to initialize media fetch.'];
        }
        $headers = [];
        $apiKey = $this->resolveApiKey();
        if ($apiKey !== '' && str_contains(strtolower($url), 'vozon.ai')) {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($body === false || $status < 200 || $status >= 300) {
            return [
                'success' => false,
                'status' => $status > 0 ? $status : 502,
                'content_type' => '',
                'body' => '',
                'error' => $err !== '' ? $err : ('Media upstream HTTP ' . $status),
            ];
        }
        return [
            'success' => true,
            'status' => 200,
            'content_type' => $contentType !== '' ? $contentType : 'audio/mpeg',
            'body' => (string) $body,
            'error' => '',
        ];
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<string> $extraHeaders
     * @return array{success: bool, http_code: int, curl_errno: int, data: array<string, mixed>, error: string}
     */
    private function request(string $method, string $endpoint, ?array $payload = null, array $extraHeaders = []): array
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            return [
                'success' => false,
                'http_code' => 503,
                'curl_errno' => 0,
                'data' => [],
                'error' => 'Vozon API key is not configured.',
            ];
        }
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['success' => false, 'http_code' => 0, 'curl_errno' => 0, 'data' => [], 'error' => 'Failed to initialize HTTP client.'];
        }

        $headers = array_merge([
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ], $extraHeaders);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => $headers,
        ]);

        $upper = strtoupper($method);
        if ($upper === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($payload !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE));
            }
        } elseif ($upper !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $upper);
        }

        $raw = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrno = curl_errno($ch);
        $curlErr = curl_error($ch);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $data = is_array($decoded) ? $decoded : [];
        $ok = $raw !== false && $code >= 200 && $code < 300;
        $errMsg = '';
        if (!$ok) {
            if ($raw === false) {
                $errMsg = 'Vozon network error: ' . $curlErr;
            } elseif (!empty($data['message'])) {
                $errMsg = (string) $data['message'];
            } elseif (!empty($data['error']) && is_string($data['error'])) {
                $errMsg = $data['error'];
            } else {
                $errMsg = 'Vozon HTTP ' . $code;
            }
            if ($code === 403) {
                $errMsg .= ' (API key requires read and calls:trigger scopes)';
            }
            $this->logger->warning('Vozon API request failed', ['endpoint' => $endpoint, 'http_code' => $code, 'error' => $errMsg]);
        }

        return [
            'success' => $ok,
            'http_code' => $code,
            'curl_errno' => $curlErrno,
            'data' => $data,
            'error' => $errMsg,
        ];
    }

    /**
     * @param array<mixed> $payload
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    public static function extractItems(array $payload, array $keys, int $depth = 0): array
    {
        if ($depth > 3) {
            return [];
        }
        foreach ($keys as $key) {
            if (isset($payload[$key]) && is_array($payload[$key])) {
                if (isset($payload[$key][0])) {
                    return array_values(array_filter($payload[$key], 'is_array'));
                }
                $nested = self::extractItems($payload[$key], $keys, $depth + 1);
                if ($nested !== []) {
                    return $nested;
                }
            }
        }
        if (isset($payload[0])) {
            return array_values(array_filter($payload, 'is_array'));
        }
        return [];
    }
}
