<?php
declare(strict_types=1);

namespace LeadOps\Infrastructure\Vozon;

interface VozonClientInterface
{
    public function isConfigured(): bool;

    /**
     * @return array{success: bool, agents: list<array{id: string, name: string, status: string, phone?: string}>, error: string, http_code: int}
     */
    public function listAgents(bool $bypassCache = false): array;

    /**
     * @param array<string, mixed> $metadata
     * @return array{success: bool, uncertain_timeout: bool, http_code: int, call_id: string, data: array<string, mixed>, error: string}
     */
    public function triggerOutboundCall(string $agentId, string $phoneE164, array $metadata = [], string $idempotencyKey = '', string $phoneNumberId = ''): array;

    /**
     * @return array{success: bool, http_code: int, data: array<string, mixed>, error: string}
     */
    public function getCall(string $callId): array;

    /**
     * @return array{success: bool, http_code: int, calls: list<array<string, mixed>>, total_pages: int, error: string}
     */
    public function listCalls(string $agentId = '', int $page = 1, int $limit = 100): array;

    /**
     * @param list<string> $allowedHosts
     * @return array{success: bool, status: int, content_type: string, content_range?: string, body: string, error: string}
     */
    public function fetchMedia(string $url, ?string $rangeHeader = null, array $allowedHosts = []): array;
}
