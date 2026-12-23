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
    private const AGENTS_CACHE_TTL_SECONDS = 60;

    /** @var array{fetched_at: int, agents: list<array{id: string, name: string, status: string, phone: string}>}|null */
    private ?array $agentsCache = null;

    /** @var array{fetched_at: int, numbers: list<array{id: string, number: string, direction: string, agent_id: string, agent_name: string, status: string}>}|null */
    private ?array $phoneNumbersCache = null;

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
        $dbKey = $this->settings->get('vozon_api_key', '');
        if ($dbKey !== '') {
            return $dbKey;
        }
        return $this->envApiKey;
    }

    public function isConfigured(): bool
    {
        return $this->resolveApiKey() !== '';
    }

    public function listAgents(bool $bypassCache = false): array
    {
        if (!$bypassCache) {
            if ($this->agentsCache !== null && (time() - $this->agentsCache['fetched_at']) < self::AGENTS_CACHE_TTL_SECONDS) {
                return ['success' => true, 'agents' => $this->withAssignedPhones($this->agentsCache['agents']), 'error' => '', 'http_code' => 200];
            }
            $cached = $this->readSharedAgentsCache();
            if ($cached !== null) {
                $this->agentsCache = $cached;
                return ['success' => true, 'agents' => $this->withAssignedPhones($cached['agents']), 'error' => '', 'http_code' => 200];
            }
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
                'phone' => trim((string) ($item['phone'] ?? ($item['phoneNumber'] ?? ''))),
            ];
        }

        $this->agentsCache = ['fetched_at' => time(), 'agents' => $agents];
        $this->writeSharedAgentsCache($this->agentsCache);
        return ['success' => true, 'agents' => $this->withAssignedPhones($agents), 'error' => '', 'http_code' => 200];
    }

    /** @param list<array<string, mixed>> $agents */
    private function withAssignedPhones(array $agents): array
    {
        $numbers = $this->listPhoneNumbers(false);
        if (!$numbers['success']) {
            return $agents;
        }
        $phones = [];
        foreach ($numbers['numbers'] as $number) {
            $direction = strtolower(trim((string) ($number['direction'] ?? '')));
            $status = strtolower(trim((string) ($number['status'] ?? '')));
            $agentId = trim((string) ($number['agent_id'] ?? ''));
            if ($agentId !== '' && in_array($direction, ['outbound', 'both'], true)
                && in_array($status, ['ready', 'active'], true)) {
                $phones[$agentId] = trim((string) ($number['number'] ?? ''));
            }
        }
        foreach ($agents as &$agent) {
            $aid = (string) ($agent['id'] ?? '');
            if (isset($phones[$aid]) && $phones[$aid] !== '') {
                $agent['phone'] = $phones[$aid];
            }
        }
        unset($agent);
        return $agents;
    }

    /**
     * @return array{success: bool, numbers: list<array{id: string, number: string, direction: string, agent_id: string, agent_name: string, status: string}>, error: string, http_code: int}
     */
    public function listPhoneNumbers(bool $bypassCache = false): array
    {
        if (!$bypassCache) {
            if ($this->phoneNumbersCache !== null && (time() - $this->phoneNumbersCache['fetched_at']) < 300) {
                return ['success' => true, 'numbers' => $this->phoneNumbersCache['numbers'], 'error' => '', 'http_code' => 200];
            }
            $cached = $this->readSharedJsonCache($this->sharedPhoneNumbersCachePath(), 300);
            if ($cached !== null && is_array($cached['numbers'] ?? null)) {
                $this->phoneNumbersCache = ['fetched_at' => (int) ($cached['fetched_at'] ?? time()), 'numbers' => $cached['numbers']];
                return ['success' => true, 'numbers' => $cached['numbers'], 'error' => '', 'http_code' => 200];
            }
        }
        $res = $this->request('GET', 'phone-numbers');
        if (!$res['success']) {
            return ['success' => false, 'numbers' => [], 'error' => $res['error'], 'http_code' => $res['http_code']];
        }
        $rawItems = self::extractItems($res['data'], ['numbers', 'phoneNumbers', 'data', 'results']);
        $numbers = [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $agentObj = isset($item['agentId']) && is_array($item['agentId'])
                ? $item['agentId']
                : (isset($item['agent']) && is_array($item['agent']) ? $item['agent'] : []);
            $agentId = (string) ($agentObj['_id'] ?? ($agentObj['id'] ?? (is_string($item['agentId'] ?? null) ? $item['agentId'] : '')));
            $agentName = (string) ($agentObj['name'] ?? '');
            $numbers[] = [
                'id' => (string) ($item['_id'] ?? ($item['id'] ?? '')),
                'number' => trim((string) ($item['number'] ?? ($item['phoneNumber'] ?? ''))),
                'direction' => trim((string) ($item['direction'] ?? '')),
                'agent_id' => $agentId,
                'agent_name' => $agentName,
                'status' => trim((string) ($item['status'] ?? ($item['lifecycle'] ?? ''))),
            ];
        }
        $this->phoneNumbersCache = ['fetched_at' => time(), 'numbers' => $numbers];
        $this->writeSharedJsonCache($this->sharedPhoneNumbersCachePath(), $this->phoneNumbersCache);
        return ['success' => true, 'numbers' => $numbers, 'error' => '', 'http_code' => 200];
    }

    /** Non-blocking cache lookup for phone numbers during interactive page renders. */
    public function cachedPhoneNumbersResult(): ?array
    {
        if ($this->phoneNumbersCache !== null) {
            return ['success' => true, 'numbers' => $this->phoneNumbersCache['numbers'], 'error' => '', 'http_code' => 200];
        }
        $cached = $this->readSharedJsonCache($this->sharedPhoneNumbersCachePath(), 0, true);
        if ($cached !== null && is_array($cached['numbers'] ?? null)) {
            $this->phoneNumbersCache = ['fetched_at' => (int) ($cached['fetched_at'] ?? time()), 'numbers' => $cached['numbers']];
            return ['success' => true, 'numbers' => $cached['numbers'], 'error' => '', 'http_code' => 200];
        }
        return null;
    }

    /**
     * Resolves an Outbound/Both Ready phone number ID strictly belonging to the target agent
     * (or the first organization number only when no target agent ID is specified).
     *
     * @return array{id: string, number: string}
     */
    public function resolveOutboundPhoneNumber(string $agentId = ''): array
    {
        $res = $this->listPhoneNumbers(false);
        if (!$res['success'] || $res['numbers'] === []) {
            return ['id' => '', 'number' => ''];
        }
        $eligible = [];
        foreach ($res['numbers'] as $num) {
            $id = trim((string) ($num['id'] ?? ''));
            if ($id === '') {
                continue;
            }
            $dir = strtolower(trim((string) ($num['direction'] ?? '')));
            if ($dir !== '' && !in_array($dir, ['outbound', 'both'], true)) {
                continue;
            }
            $st = strtolower(trim((string) ($num['status'] ?? '')));
            if ($st !== '' && !in_array($st, ['ready', 'active'], true)) {
                continue;
            }
            $eligible[] = $num;
        }
        if ($eligible === []) {
            return ['id' => '', 'number' => ''];
        }
        if ($agentId !== '') {
            foreach ($eligible as $num) {
                if ((string) ($num['agent_id'] ?? '') === $agentId) {
                    return ['id' => (string) $num['id'], 'number' => (string) ($num['number'] ?? '')];
                }
            }
            return ['id' => '', 'number' => ''];
        }
        return ['id' => (string) $eligible[0]['id'], 'number' => (string) ($eligible[0]['number'] ?? '')];
    }

    /** Non-blocking cache lookup for interactive page renders. */
    public function cachedAgentsResult(): ?array
    {
        if ($this->agentsCache !== null) {
            return ['success' => true, 'agents' => $this->agentsCache['agents'], 'error' => '', 'http_code' => 200];
        }
        $cached = $this->readSharedAgentsCache(true);
        if ($cached !== null) {
            $this->agentsCache = $cached;
            return ['success' => true, 'agents' => $cached['agents'], 'error' => '', 'http_code' => 200];
        }
        return null;
    }

    /** @return array{fetched_at: int, agents: list<array{id: string, name: string, status: string, phone: string}>}|null */
    private function readSharedAgentsCache(bool $allowStale = false): ?array
    {
        $path = $this->sharedAgentsCachePath();
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $cached = json_decode($raw, true);
        if (!is_array($cached) || !is_array($cached['agents'] ?? null)) {
            return null;
        }
        if (!$allowStale && !empty($cached['agents']) && !array_key_exists('phone', $cached['agents'][0])) {
            return null;
        }
        $fetchedAt = (int) ($cached['fetched_at'] ?? 0);
        if ($fetchedAt <= 0 || (!$allowStale && (time() - $fetchedAt) >= self::AGENTS_CACHE_TTL_SECONDS)) {
            return null;
        }
        return ['fetched_at' => $fetchedAt, 'agents' => $cached['agents']];
    }

    /** @param array{fetched_at: int, agents: list<array{id: string, name: string, status: string, phone: string}>} $cache */
    private function writeSharedAgentsCache(array $cache): void
    {
        $path = $this->sharedAgentsCachePath();
        $json = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }
        if (@file_put_contents($path, $json, LOCK_EX) !== false) {
            @chmod($path, 0600);
        }
    }

    private function sharedAgentsCachePath(): string
    {
        $scope = hash('sha256', $this->baseUrl . '|' . $this->resolveApiKey());
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'leadops_agents_' . substr($scope, 0, 24) . '.json';
    }

    private function sharedPhoneNumbersCachePath(): string
    {
        $scope = hash('sha256', $this->baseUrl . '|' . $this->resolveApiKey());
        return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'leadops_phones_' . substr($scope, 0, 24) . '.json';
    }

    /** @return array<string, mixed>|null */
    private function readSharedJsonCache(string $path, int $ttlSeconds, bool $allowStale = false): ?array
    {
        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $cached = json_decode($raw, true);
        if (!is_array($cached)) {
            return null;
        }
        $fetchedAt = (int) ($cached['fetched_at'] ?? 0);
        if ($fetchedAt <= 0 || (!$allowStale && $ttlSeconds > 0 && (time() - $fetchedAt) >= $ttlSeconds)) {
            return null;
        }
        return $cached;
    }

    /** @param array<string, mixed> $cache */
    private function writeSharedJsonCache(string $path, array $cache): void
    {
        $json = json_encode($cache, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            return;
        }
        if (@file_put_contents($path, $json, LOCK_EX) !== false) {
            @chmod($path, 0600);
        }
    }

    /**
     * Unwraps Vozon API call response envelopes ({data: {call: ...}}, {data: {...}}, {call: ...}).
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function unwrapCallPayload(array $raw): array
    {
        if (isset($raw['call']) && is_array($raw['call'])) {
            return $raw['call'];
        }
        if (isset($raw['data']) && is_array($raw['data'])) {
            if (isset($raw['data']['call']) && is_array($raw['data']['call'])) {
                return $raw['data']['call'];
            }
            if (isset($raw['data']['data']) && is_array($raw['data']['data'])) {
                return $raw['data']['data'];
            }
            return $raw['data'];
        }
        if (isset($raw['payload']) && is_array($raw['payload'])) {
            if (isset($raw['payload']['call']) && is_array($raw['payload']['call'])) {
                return $raw['payload']['call'];
            }
            return $raw['payload'];
        }
        return $raw;
    }

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $callData
     */
    public static function extractCallId(array $raw, array $callData): string
    {
        foreach ([$callData, $raw['data'] ?? [], $raw] as $candidate) {
            if (!is_array($candidate)) {
                continue;
            }
            foreach (['id', 'callId', 'call_id', '_id'] as $key) {
                if (isset($candidate[$key]) && is_scalar($candidate[$key])) {
                    $val = trim((string) $candidate[$key]);
                    if ($val !== '') {
                        return $val;
                    }
                }
            }
        }
        return '';
    }

    public function triggerOutboundCall(string $agentId, string $phoneE164, array $metadata = [], string $idempotencyKey = '', string $phoneNumberId = ''): array
    {
        $payload = [
            'agentId' => $agentId,
            'phoneNumber' => $phoneE164,
            'metadata' => $metadata,
        ];
        $vars = [];
        if (isset($metadata['variables']) && is_array($metadata['variables'])) {
            $vars = $metadata['variables'];
        } elseif (isset($metadata['customFields']) && is_array($metadata['customFields'])) {
            $vars = $metadata['customFields'];
        }
        if ($vars !== []) {
            $payload['variables'] = $vars;
            $payload['customFields'] = $vars;
        }
        if (trim($phoneNumberId) !== '') {
            $payload['phoneNumberId'] = trim($phoneNumberId);
        }
        $headers = [];
        if ($idempotencyKey !== '') {
            $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
        }
        $res = $this->request('POST', 'calls/outbound', $payload, $headers);
        $rawBody = is_array($res['data'] ?? null) ? $res['data'] : [];
        $callData = self::unwrapCallPayload($rawBody);
        $callId = self::extractCallId($rawBody, $callData);

        return [
            'success' => $res['success'],
            'uncertain_timeout' => $res['curl_errno'] === 28 && empty($res['connect_timeout']),
            'http_code' => $res['http_code'],
            'call_id' => $callId,
            'data' => is_array($callData) ? $callData : [],
            'error' => $res['error'],
        ];
    }

    public function getCall(string $callId): array
    {
        $res = $this->request('GET', 'calls/' . rawurlencode($callId));
        $rawBody = is_array($res['data'] ?? null) ? $res['data'] : [];
        $call = self::unwrapCallPayload($rawBody);
        return [
            'success' => $res['success'],
            'http_code' => $res['http_code'],
            'data' => is_array($call) ? $call : [],
            'error' => $res['error'],
        ];
    }

    public function listCalls(string $agentId = '', int $page = 1, int $limit = 100): array
    {
        $params = ['limit' => $limit, 'page' => $page];
        if (trim($agentId) !== '') {
            $params['agentId'] = trim($agentId);
        }
        $query = 'calls?' . http_build_query($params);
        $res = $this->request('GET', $query);
        if (!$res['success']) {
            return ['success' => false, 'http_code' => $res['http_code'], 'calls' => [], 'total_pages' => 1, 'error' => $res['error']];
        }
        $calls = self::extractItems($res['data'], ['calls', 'data', 'results']);
        $paging = $res['data']['pagination'] ?? ($res['data']['meta'] ?? []);
        $totalPages = (int) ($paging['pages'] ?? ($paging['totalPages'] ?? ($paging['total_pages'] ?? ($paging['last_page'] ?? ($res['data']['totalPages'] ?? 1)))));
        if ($totalPages <= 1 && count($calls) >= $limit) {
            $totalPages = $page + 1;
        }
        return [
            'success' => true,
            'http_code' => $res['http_code'],
            'calls' => $calls,
            'total_pages' => max(1, $totalPages),
            'error' => '',
        ];
    }

    public function createCampaign(string $name, string $agentId, array $options = []): array
    {
        $payload = array_merge($options, [
            'name' => $name,
            'agentId' => $agentId,
            'concurrency' => max(1, min(10, (int) ($options['concurrency'] ?? 3))),
        ]);
        $res = $this->request('POST', 'campaigns', $payload);
        $campData = isset($res['data']['campaign']) && is_array($res['data']['campaign'])
            ? $res['data']['campaign']
            : (isset($res['data']['data']) && is_array($res['data']['data']) ? $res['data']['data'] : ($res['data'] ?? []));
        $campaignId = (string) ($campData['id'] ?? ($campData['campaignId'] ?? ($campData['_id'] ?? '')));

        return [
            'success' => $res['success'],
            'http_code' => $res['http_code'],
            'campaign_id' => $campaignId,
            'data' => is_array($campData) ? $campData : [],
            'error' => $res['error'],
        ];
    }

    public function addCampaignLeads(string $campaignId, array $leads): array
    {
        $res = $this->request('POST', 'campaigns/' . rawurlencode($campaignId) . '/leads', [
            'leads' => array_values($leads),
        ]);
        return [
            'success' => $res['success'],
            'http_code' => $res['http_code'],
            'data' => is_array($res['data']) ? $res['data'] : [],
            'error' => $res['error'],
        ];
    }

    public function launchCampaign(string $campaignId, int $concurrency = 3, array $options = []): array
    {
        $payload = array_merge($options, [
            'concurrency' => max(1, min(10, $concurrency)),
        ]);
        $res = $this->request('POST', 'campaigns/' . rawurlencode($campaignId) . '/launch', $payload);
        return [
            'success' => $res['success'],
            'http_code' => $res['http_code'],
            'data' => is_array($res['data']) ? $res['data'] : [],
            'error' => $res['error'],
        ];
    }

    /**
     * @param list<string> $allowedHosts
     * @return array{success: bool, status: int, content_type: string, content_range?: string, body: string, error: string}
     */
    public function fetchMedia(string $url, ?string $rangeHeader = null, array $allowedHosts = []): array
    {
        $currentUrl = $url;
        $apiKey = $this->resolveApiKey();
        $maxRedirects = 5;

        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $host = strtolower((string) (parse_url($currentUrl, PHP_URL_HOST) ?? ''));
            if (!\LeadOps\Security\Sanitizer::isPublicHostIp($host)) {
                return ['success' => false, 'status' => 403, 'content_type' => '', 'body' => '', 'error' => 'Media host failed public IP check.'];
            }

            $ch = curl_init($currentUrl);
            if ($ch === false) {
                return ['success' => false, 'status' => 502, 'content_type' => '', 'body' => '', 'error' => 'Failed to initialize media fetch.'];
            }

            $headers = ['Accept: audio/*,application/octet-stream,*/*'];
            if ($apiKey !== '' && ($host === 'vozon.ai' || str_ends_with($host, '.vozon.ai'))) {
                $headers[] = 'Authorization: Bearer ' . $apiKey;
            }
            if ($rangeHeader !== null && preg_match('/^bytes=\d*-\d*$/', trim($rangeHeader))) {
                $headers[] = 'Range: ' . trim($rangeHeader);
            }

            $respHeaders = [];
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $headerLine) use (&$respHeaders): int {
                    $len = strlen($headerLine);
                    $parts = explode(':', $headerLine, 2);
                    if (count($parts) === 2) {
                        $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return $len;
                },
            ]);

            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $err = curl_error($ch);
            curl_close($ch);

            if (in_array($status, [301, 302, 303, 307, 308], true) && !empty($respHeaders['location'])) {
                $nextUrl = self::resolveRedirectUrl($currentUrl, $respHeaders['location']);
                $validatedNext = \LeadOps\Security\Sanitizer::validateExternalMediaUrl($nextUrl, $allowedHosts);
                if ($validatedNext === null) {
                    return ['success' => false, 'status' => 403, 'content_type' => '', 'body' => '', 'error' => 'Redirect target rejected by media host allowlist.'];
                }
                $currentUrl = $validatedNext;
                continue;
            }

            if ($body === false || ($status !== 200 && $status !== 206)) {
                return [
                    'success' => false,
                    'status' => $status > 0 ? $status : 502,
                    'content_type' => '',
                    'body' => '',
                    'error' => $err !== '' ? $err : ('Media upstream HTTP ' . $status),
                ];
            }

            $rawBody = (string) $body;
            $mimeLower = strtolower(trim(explode(';', $contentType)[0]));
            if ($mimeLower === 'application/json' || $mimeLower === 'text/html' || $mimeLower === 'text/plain' || str_starts_with(ltrim($rawBody), '<!DOCTYPE') || str_starts_with(ltrim($rawBody), '<html')) {
                return [
                    'success' => false,
                    'status' => 502,
                    'content_type' => '',
                    'body' => '',
                    'error' => 'Media endpoint returned non-audio content (' . ($mimeLower ?: 'unknown') . ').',
                ];
            }

            $resolvedType = self::resolveAudioContentType($contentType, $currentUrl, $rawBody);
            return [
                'success' => true,
                'status' => $status,
                'content_type' => $resolvedType,
                'content_range' => (string) ($respHeaders['content-range'] ?? ''),
                'body' => $rawBody,
                'error' => '',
            ];
        }

        return ['success' => false, 'status' => 502, 'content_type' => '', 'body' => '', 'error' => 'Too many media redirects.'];
    }

    private static function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        $location = trim($location);
        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return $location;
        }
        $origin = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $basePath = (string) ($parts['path'] ?? '/');
        $dir = rtrim(dirname($basePath), '/\\');
        return $origin . ($dir !== '' ? '/' . ltrim($dir, '/') : '') . '/' . $location;
    }

    private static function resolveAudioContentType(string $headerType, string $url, string $bytes): string
    {
        $clean = strtolower(trim(explode(';', $headerType)[0]));
        if ($clean !== '' && $clean !== 'application/octet-stream' && $clean !== 'binary/octet-stream') {
            return $headerType;
        }
        if (str_starts_with($bytes, 'OggS')) {
            return 'audio/ogg';
        }
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE') {
            return 'audio/wav';
        }
        if (str_starts_with($bytes, 'ID3') || (strlen($bytes) >= 2 && ord($bytes[0]) === 0xFF && (ord($bytes[1]) & 0xE0) === 0xE0)) {
            return 'audio/mpeg';
        }
        if (strlen($bytes) >= 12 && substr($bytes, 4, 4) === 'ftyp') {
            return 'audio/mp4';
        }
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        return match (true) {
            str_ends_with($path, '.ogg'), str_ends_with($path, '.opus') => 'audio/ogg',
            str_ends_with($path, '.wav') => 'audio/wav',
            str_ends_with($path, '.m4a'), str_ends_with($path, '.mp4') => 'audio/mp4',
            str_ends_with($path, '.webm') => 'audio/webm',
            default => 'audio/mpeg',
        };
    }

    /**
     * @param array<string, mixed>|null $payload
     * @param list<string> $extraHeaders
     * @return array{success: bool, http_code: int, curl_errno: int, connect_timeout: bool, data: array<string, mixed>, error: string}
     */
    private function request(string $method, string $endpoint, ?array $payload = null, array $extraHeaders = []): array
    {
        $apiKey = $this->resolveApiKey();
        if ($apiKey === '') {
            return [
                'success' => false,
                'http_code' => 503,
                'curl_errno' => 0,
                'connect_timeout' => false,
                'data' => [],
                'error' => 'Vozon API key is not configured.',
            ];
        }
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        $ch = curl_init($url);
        if ($ch === false) {
            return ['success' => false, 'http_code' => 0, 'curl_errno' => 0, 'connect_timeout' => false, 'data' => [], 'error' => 'Failed to initialize HTTP client.'];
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
        $pretransferTime = (float) curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME);
        $sizeUpload = (float) curl_getinfo($ch, CURLINFO_SIZE_UPLOAD);
        curl_close($ch);

        // If curl timed out before TCP/TLS finished or any request bytes were sent, Vozon never received the request.
        $connectTimeout = ($curlErrno === 28) && (
            ($pretransferTime === 0.0 && $sizeUpload === 0.0)
            || stripos($curlErr, 'connection timed out') !== false
            || stripos($curlErr, 'resolving timed out') !== false
            || stripos($curlErr, 'ssl connection timeout') !== false
        );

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
            'connect_timeout' => $connectTimeout,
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
