<?php
declare(strict_types=1);

namespace LeadOps\Services;

use LeadOps\Core\Logger;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Infrastructure\Persistence\WhatsAppWorkflowRepository;
use LeadOps\Security\Sanitizer;

final class WhatsAppWorkflowService
{
    private WhatsAppWorkflowRepository $workflows;
    private Logger $logger;
    private bool $isProduction;
    /** @var callable|null */
    private $httpSender;

    public function __construct(
        WhatsAppWorkflowRepository $workflows,
        Logger $logger,
        bool $isProduction = false,
        ?callable $httpSender = null
    ) {
        $this->workflows = $workflows;
        $this->logger = $logger;
        $this->isProduction = $isProduction;
        $this->httpSender = $httpSender;
    }

    /**
     * @return array{ok: bool, error?: string}
     */
    public function validateUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return ['ok' => false, 'error' => 'Enter a valid http:// or https:// WhatsApp webhook URL.'];
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return ['ok' => false, 'error' => 'Webhook URL must use http:// or https://.'];
        }
        if ($this->isProduction && $scheme !== 'https') {
            return ['ok' => false, 'error' => 'HTTPS is required for WhatsApp webhooks in production.'];
        }
        if ($this->isProduction) {
            if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true) || str_ends_with($host, '.local')) {
                return ['ok' => false, 'error' => 'Private or local hosts are blocked in production.'];
            }
            $ip = filter_var($host, FILTER_VALIDATE_IP) !== false ? $host : gethostbyname($host);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return ['ok' => false, 'error' => 'Webhook URL resolves to a private or reserved IP address.'];
            }
        }
        return ['ok' => true];
    }

    /**
     * Trigger matching WhatsApp workflows immediately when a lead arrives.
     *
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $customFields
     * @return array{triggered: int, sent: int, failed: int}
     */
    public function triggerForLead(array $lead, array $customFields = []): array
    {
        $deptId = (int) ($lead['department_id'] ?? 0);
        $leadId = (int) ($lead['id'] ?? 0);
        if ($deptId <= 0 || $leadId <= 0 || (int) ($lead['do_not_call'] ?? 0) === 1) {
            return ['triggered' => 0, 'sent' => 0, 'failed' => 0];
        }

        $active = $this->workflows->listActiveForDepartment($deptId);
        if ($active === []) {
            return ['triggered' => 0, 'sent' => 0, 'failed' => 0];
        }

        $stage = trim((string) ($lead['department_stage'] ?? ''));
        $leadType = trim((string) ($customFields['lead_type'] ?? ''));

        $triggered = 0;
        $sent = 0;
        $failed = 0;

        foreach ($active as $wf) {
            $filter = trim((string) ($wf['lead_type_filter'] ?? ''));
            if ($filter !== '' && strcasecmp($filter, $stage) !== 0 && strcasecmp($filter, $leadType) !== 0) {
                continue;
            }

            $wfId = (int) $wf['id'];
            if ($this->workflows->wasAlreadySent($wfId, $leadId)) {
                continue;
            }

            $payload = $this->buildPayload($wf, $lead, $customFields, false);
            $res = $this->sendWebhook($wf, $payload);
            $this->workflows->recordDispatch(
                $wfId,
                $leadId,
                $deptId,
                (string) ($lead['phone_e164'] ?? ''),
                (string) ($wf['template_name'] ?? ''),
                $res['ok'],
                $res['http_code'],
                $res['body'],
                $res['error'],
                false
            );

            $triggered++;
            if ($res['ok']) {
                $sent++;
            } else {
                $failed++;
                $this->logger->warning('WhatsApp workflow trigger failed', [
                    'workflow_id' => $wfId,
                    'lead_id' => $leadId,
                    'http_code' => $res['http_code'],
                    'error' => $res['error'],
                ]);
            }
        }

        return ['triggered' => $triggered, 'sent' => $sent, 'failed' => $failed];
    }

    /**
     * Send a test payload to a configured WhatsApp workflow URL.
     *
     * @return array{ok: bool, http_code: int, body: string, error: string, payload?: array<string, mixed>}
     */
    public function testWorkflow(int $workflowId, string $phone, string $name = 'Test Lead', array $extraFields = []): array
    {
        $wf = $this->workflows->findById($workflowId);
        if ($wf === null) {
            return ['ok' => false, 'http_code' => 404, 'body' => '', 'error' => 'WhatsApp workflow not found.'];
        }
        $phoneE164 = PhoneNormalizer::toE164($phone);
        if ($phoneE164 === null) {
            return ['ok' => false, 'http_code' => 400, 'body' => '', 'error' => 'Enter a valid 10-digit or E.164 test phone number.'];
        }

        $lead = [
            'id' => 0,
            'external_id' => 'test:wa:' . time(),
            'department_id' => (int) $wf['department_id'],
            'department_name' => (string) ($wf['department_name'] ?? ''),
            'department_stage' => (string) ($wf['lead_type_filter'] !== '' ? $wf['lead_type_filter'] : 'Test'),
            'phone_e164' => $phoneE164,
            'name' => trim($name) !== '' ? trim($name) : 'Test Lead',
            'email' => '',
            'city' => 'Jaipur',
            'source' => 'Workflow Test',
        ];
        $payload = $this->buildPayload($wf, $lead, $extraFields, true);
        $res = $this->sendWebhook($wf, $payload);

        $this->workflows->recordDispatch(
            $workflowId,
            null,
            (int) $wf['department_id'],
            $phoneE164,
            (string) ($wf['template_name'] ?? ''),
            $res['ok'],
            $res['http_code'],
            $res['body'],
            $res['error'],
            true
        );

        return $res + ['payload' => $payload];
    }

    /**
     * @param array<string, mixed> $wf
     * @param array<string, mixed> $lead
     * @param array<string, mixed> $customFields
     * @return array<string, mixed>
     */
    private function buildPayload(array $wf, array $lead, array $customFields, bool $isTest): array
    {
        $phoneE164 = (string) ($lead['phone_e164'] ?? '');
        $waDigits = PhoneNormalizer::whatsappDigits($phoneE164);
        $name = (string) ($lead['name'] ?? '');
        $orderId = (string) ($customFields['order_id'] ?? ($lead['external_id'] ?? ''));
        $amount = (string) ($customFields['amount_due'] ?? ($customFields['order_amount'] ?? ''));

        $variables = [
            '1' => $name,
            '2' => $orderId,
            '3' => $amount,
            'name' => $name,
            'phone' => $phoneE164,
            'order_id' => $orderId,
            'amount' => $amount,
        ];
        foreach ($customFields as $k => $v) {
            if (is_string($k) && (is_scalar($v) || $v === null) && !isset($variables[$k])) {
                $variables[$k] = (string) $v;
            }
        }

        return [
            'event' => $isTest ? 'lead.whatsapp.test' : 'lead.whatsapp.trigger',
            'is_test' => $isTest,
            'lead_id' => (int) ($lead['id'] ?? 0),
            'external_id' => (string) ($lead['external_id'] ?? ''),
            'department' => (string) ($wf['department_name'] ?? ($lead['department_name'] ?? '')),
            'department_code' => (string) ($wf['department_slug'] ?? ''),
            'department_stage' => (string) ($lead['department_stage'] ?? ''),
            'template_name' => (string) ($wf['template_name'] ?? ''),
            'template_language' => (string) ($wf['template_language'] ?? 'en'),
            'phone' => $phoneE164,
            'whatsapp_number' => $waDigits,
            'name' => $name,
            'email' => (string) ($lead['email'] ?? ''),
            'city' => (string) ($lead['city'] ?? ''),
            'source' => (string) ($lead['source'] ?? ''),
            'custom_fields' => $customFields,
            'variables' => $variables,
        ];
    }

    /**
     * @param array<string, mixed> $wf
     * @param array<string, mixed> $payload
     * @return array{ok: bool, http_code: int, body: string, error: string}
     */
    private function sendWebhook(array $wf, array $payload): array
    {
        $url = (string) ($wf['webhook_url'] ?? '');
        $valid = $this->validateUrl($url);
        if (!$valid['ok']) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'error' => (string) ($valid['error'] ?? 'Invalid URL.')];
        }

        $method = strtoupper((string) ($wf['http_method'] ?? 'POST')) === 'GET' ? 'GET' : 'POST';
        $authType = (string) ($wf['auth_type'] ?? 'none');
        $headerName = Sanitizer::cleanString((string) ($wf['auth_header_name'] ?? 'Authorization'), 80);
        if ($headerName === '' || !preg_match('/^[A-Za-z0-9\-_]+$/', $headerName)) {
            $headerName = 'Authorization';
        }
        $secret = $this->workflows->decryptSecret($wf);

        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: LeadOps-WhatsApp-Flow/4.0',
        ];
        if ($authType === 'bearer' && $secret !== '') {
            $headers[] = 'Authorization: Bearer ' . $secret;
        } elseif ($authType === 'api_key_header' && $secret !== '') {
            $headers[] = $headerName . ': ' . $secret;
        } elseif ($authType === 'basic' && $secret !== '') {
            $encoded = str_contains($secret, ':') ? base64_encode($secret) : $secret;
            $headers[] = 'Authorization: Basic ' . $encoded;
        }

        $jsonBody = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($this->httpSender !== null) {
            return ($this->httpSender)($url, $method, $headers, $jsonBody);
        }

        $targetUrl = $url;
        if ($method === 'GET') {
            $sep = str_contains($targetUrl, '?') ? '&' : '?';
            $targetUrl .= $sep . http_build_query([
                'phone' => (string) ($payload['phone'] ?? ''),
                'whatsapp_number' => (string) ($payload['whatsapp_number'] ?? ''),
                'name' => (string) ($payload['name'] ?? ''),
                'template_name' => (string) ($payload['template_name'] ?? ''),
                'department' => (string) ($payload['department'] ?? ''),
                'external_id' => (string) ($payload['external_id'] ?? ''),
            ]);
        }

        $ch = curl_init($targetUrl);
        if ($ch === false) {
            return ['ok' => false, 'http_code' => 0, 'body' => '', 'error' => 'Failed to initialize HTTP client.'];
        }
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POSTFIELDS] = $jsonBody;
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $err !== '') {
            return ['ok' => false, 'http_code' => $code, 'body' => '', 'error' => 'Network error: ' . ($err !== '' ? $err : 'Request failed')];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'http_code' => $code, 'body' => (string) $body, 'error' => 'WhatsApp webhook returned HTTP ' . $code . '.'];
        }

        return ['ok' => true, 'http_code' => $code, 'body' => (string) $body, 'error' => ''];
    }
}
