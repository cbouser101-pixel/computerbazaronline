<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Infrastructure\Persistence\CrmWebhookRepository;
use LeadOps\Core\Logger;
use LeadOps\Security\Sanitizer;

final class CrmWebhookService
{
    private CrmWebhookRepository $events;
    private Logger $logger;
    private string $url;
    private string $secret;

    public function __construct(CrmWebhookRepository $events, Logger $logger, string $url, string $secret)
    {
        $this->events = $events;
        $this->logger = $logger;
        $this->url = trim($url);
        $this->secret = $secret;
    }

    public function deliverDueEvents(int $limit = 10): int
    {
        if ($this->url === '' || $this->secret === '') {
            return 0;
        }
        $parts = parse_url($this->url);
        $host = strtolower((string) (is_array($parts) ? ($parts['host'] ?? '') : ''));
        if (!is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])
            || !Sanitizer::isPublicHostIp($host)
        ) {
            $this->logger->warning('CRM result webhook URL rejected by HTTPS/public-host validation');
            return 0;
        }

        $delivered = 0;
        foreach ($this->events->dueIds($limit) as $id) {
            $event = $this->events->claim($id);
            if ($event === null) {
                continue;
            }
            $body = (string) $event['payload_json'];
            $signature = hash_hmac('sha256', $body, $this->secret);
            $ch = curl_init($this->url);
            if ($ch === false) {
                $this->events->markFailed((int) $event['id'], (int) $event['attempts'], 'Could not initialize webhook request.');
                continue;
            }
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                    'X-LeadOps-Signature: sha256=' . $signature,
                    'X-LeadOps-Event-Id: ' . (string) $event['event_key'],
                    'Idempotency-Key: ' . (string) $event['event_key'],
                ],
            ]);
            curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlError = curl_error($ch);
            curl_close($ch);

            if ($curlError === '' && $httpCode >= 200 && $httpCode < 300) {
                $this->events->markDelivered((int) $event['id']);
                $delivered++;
            } else {
                $error = $curlError !== '' ? $curlError : ('CRM endpoint returned HTTP ' . $httpCode . '.');
                $this->events->markFailed((int) $event['id'], (int) $event['attempts'], $error);
            }
        }
        return $delivered;
    }
}
