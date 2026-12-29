<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Infrastructure\Persistence\ApiKeyRepository;
use LeadOps\Services\CrmPullService;

final class ApiController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function health(Request $req): Response
    {
        return Response::json(['status' => 'ok']);
    }

    public function ingestLead(Request $req): Response
    {
        $payload = $req->json() ?? $req->allPost();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid request payload.'], 400);
        }

        $apiKey = $_REQUEST['_api_key_record'] ?? null;
        if (is_array($apiKey)) {
            if (!empty($apiKey['department_name'])) {
                $payload['department'] = (string) $apiKey['department_name'];
            }
            if (empty($payload['source']) && !empty($apiKey['default_source'])) {
                $payload['source'] = (string) $apiKey['default_source'];
            }
        }

        $targetDept = trim((string) ($payload['department'] ?? 'HR Calling'));
        $defaultSrc = trim((string) ($payload['source'] ?? (is_array($apiKey) ? (string) ($apiKey['default_source'] ?? '') : '')));
        $normalized = CrmPullService::normalizeLeadRow($payload, [], $targetDept, $defaultSrc !== '' ? $defaultSrc : 'Other Data');
        if (isset($payload['custom_fields']) && is_array($payload['custom_fields'])) {
            $normalized['custom_fields'] = array_merge($normalized['custom_fields'] ?? [], $payload['custom_fields']);
        }
        $normalized['department'] = $targetDept;

        $res = $this->c->ingestionService->ingest(
            $normalized,
            true,
            null,
            is_array($apiKey) ? ('api_key:' . $apiKey['key_prefix']) : 'api',
            $req->ip(),
            is_array($apiKey) ? (int) $apiKey['id'] : null
        );

        if (!$res['ok']) {
            return Response::json([
                'success' => false,
                'outside_window' => !empty($res['outside_window']),
                'error' => $res['error'] ?? 'Validation failed.',
            ], !empty($res['outside_window']) ? 422 : 400);
        }

        return Response::json([
            'success' => true,
            'lead_id' => $res['lead_id'],
            'deduplicated' => $res['deduplicated'],
            'department' => $res['department'],
            'source' => $res['source'],
            'external_id' => $res['external_id'],
            'automatic_call_status' => !empty($res['auto_call_queued']) ? 'queued' : 'skipped',
            'do_not_call' => !empty($res['do_not_call']),
            'automatic_call_reason' => $res['auto_call_reason'] ?? '',
            'automatic_call_due_at_utc' => $res['auto_call_due_at'] ?? null,
            'whatsapp_triggered' => (int) ($res['whatsapp_triggered'] ?? 0),
            'whatsapp_sent' => (int) ($res['whatsapp_sent'] ?? 0),
        ], !empty($res['deduplicated']) ? 200 : 202);
    }

    public function ingestDepartmentCrm(Request $req): Response
    {
        $requestedCode = strtolower(trim($req->param('department_code')));
        $dedicatedRoutes = [
            'parcel-on-the-way' => ['slug' => 'parcel', 'stage' => 'On the Way'],
            'parcel-hold' => ['slug' => 'parcel', 'stage' => 'Hold'],
            'sales-customer' => ['slug' => 'sales', 'stage' => 'Sales Customer'],
            'sales-failed-payment' => ['slug' => 'sales', 'stage' => 'Failed Payment'],
        ];
        $forcedStage = '';
        if (isset($dedicatedRoutes[$requestedCode])) {
            $deptCode = $dedicatedRoutes[$requestedCode]['slug'];
            $forcedStage = $dedicatedRoutes[$requestedCode]['stage'];
        } else {
            $deptCodeAliases = [
                'failed-payment' => 'field-payment',
                'feedback-complaints' => 'feedback',
                'complaints' => 'feedback',
            ];
            $deptCode = $deptCodeAliases[$requestedCode] ?? $requestedCode;
        }
        $responseCode = $forcedStage !== '' ? $requestedCode : null;
        $dept = $this->c->deptRepo->findBySlug($deptCode);
        if ($dept === null) {
            return Response::json([
                'success' => false,
                'error' => 'Unknown or disabled department code: ' . $deptCode,
            ], 404);
        }

        $apiKey = $_REQUEST['_api_key_record'] ?? null;
        if (!is_array($apiKey)) {
            return Response::json(['success' => false, 'error' => 'Unauthorized API key.'], 401);
        }

        $keyDeptId = (int) ($apiKey['department_id'] ?? 0);
        if ($keyDeptId > 0 && $keyDeptId !== (int) $dept['id']) {
            return Response::json([
                'success' => false,
                'error' => sprintf(
                    'API key is scoped to %s (%s) and cannot ingest into %s (%s).',
                    (string) ($apiKey['department_name'] ?? 'another department'),
                    (string) ($apiKey['department_slug'] ?? ''),
                    (string) $dept['name'],
                    (string) $dept['slug']
                ),
            ], 403);
        }

        $payload = $req->json() ?? $req->allPost();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid JSON request payload.'], 400);
        }

        $deptName = (string) $dept['name'];
        $deptId = (int) $dept['id'];
        $defaultSource = (string) ($apiKey['default_source'] ?? 'Client CRM');
        $actorName = 'api_key:' . (string) ($apiKey['key_prefix'] ?? 'unknown');
        $apiKeyId = (int) ($apiKey['id'] ?? 0) ?: null;

        $isBulk = false;
        $rows = [];
        foreach (['leads', 'orders', 'data', 'records', 'items', 'results', 'parcels', 'customers'] as $listKey) {
            if (isset($payload[$listKey]) && is_array($payload[$listKey]) && CrmPullService::isListArray($payload[$listKey])) {
                $isBulk = true;
                $rows = $payload[$listKey];
                break;
            }
        }
        if (!$isBulk && CrmPullService::isListArray($payload) && $payload !== [] && is_array($payload[0])) {
            $isBulk = true;
            $rows = $payload;
        }

        if ($isBulk) {
            if (count($rows) > 1000) {
                return Response::json(['success' => false, 'error' => 'Maximum 1000 leads allowed per bulk request.'], 400);
            }
            $created = 0;
            $dedup = 0;
            $failed = 0;
            $queuedCalls = 0;
            $results = [];
            foreach ($rows as $idx => $rawRow) {
                if (!is_array($rawRow)) {
                    $failed++;
                    $results[] = ['index' => $idx, 'ok' => false, 'error' => 'Row must be an object.'];
                    continue;
                }
                $normalized = CrmPullService::normalizeLeadRow($rawRow, [], $deptName, $defaultSource);
                if ($forcedStage !== '') {
                    $normalized = self::applyForcedStage($normalized, $deptName, $forcedStage);
                }
                $res = $this->c->ingestionService->ingest($normalized, true, null, $actorName, $req->ip(), $apiKeyId, 'crm');
                if (!$res['ok']) {
                    $failed++;
                    $results[] = ['index' => $idx, 'ok' => false, 'error' => $res['error'] ?? 'Validation failed.'];
                    continue;
                }
                if (!empty($res['deduplicated'])) {
                    $dedup++;
                } else {
                    $created++;
                }
                if (!empty($res['auto_call_queued'])) {
                    $queuedCalls++;
                }
                $results[] = [
                    'index' => $idx,
                    'ok' => true,
                    'lead_id' => $res['lead_id'],
                    'external_id' => $res['external_id'] ?? '',
                    'deduplicated' => !empty($res['deduplicated']),
                    'automatic_call_status' => !empty($res['auto_call_queued']) ? 'queued' : 'skipped',
                    'automatic_call_reason' => $res['auto_call_reason'] ?? '',
                    'automatic_call_due_at_utc' => $res['auto_call_due_at'] ?? null,
                ];
            }

            $status = $failed > 0 && $created === 0 && $dedup === 0 ? 'error' : ($failed > 0 ? 'partial' : 'ok');
            $logCode = $responseCode ?? (string) $dept['slug'];
            $this->c->crmConnectorRepo->logSync(
                null,
                $deptId,
                'push',
                'api',
                $status,
                count($rows),
                $created,
                $dedup,
                $failed,
                sprintf('Bulk push via /api/v1/crm/%s (%s): %d created, %d deduplicated, %d failed, %d calls queued', $logCode, $actorName, $created, $dedup, $failed, $queuedCalls)
            );

            $bulkResp = [
                'success' => $status !== 'error',
                'department' => $deptName,
                'department_code' => $logCode,
                'total' => count($rows),
                'created' => $created,
                'deduplicated' => $dedup,
                'failed' => $failed,
                'queued_calls' => $queuedCalls,
                'results' => $results,
            ];
            if ($forcedStage !== '') {
                $bulkResp['department_stage'] = $forcedStage;
            }
            return Response::json($bulkResp, $created > 0 ? 202 : 200);
        }

        // Single lead push with smart field normalization
        $normalized = CrmPullService::normalizeLeadRow($payload, [], $deptName, $defaultSource);
        if ($forcedStage !== '') {
            $normalized = self::applyForcedStage($normalized, $deptName, $forcedStage);
        }
        $res = $this->c->ingestionService->ingest($normalized, true, null, $actorName, $req->ip(), $apiKeyId, 'crm');
        $logCode = $responseCode ?? (string) $dept['slug'];
        if (!$res['ok']) {
            $this->c->crmConnectorRepo->logSync(
                null,
                $deptId,
                'push',
                'api',
                'error',
                1,
                0,
                0,
                1,
                'Push rejected on /api/v1/crm/' . $logCode . ': ' . (string) ($res['error'] ?? 'Validation failed.')
            );
            return Response::json([
                'success' => false,
                'outside_window' => !empty($res['outside_window']),
                'error' => $res['error'] ?? 'Validation failed.',
            ], !empty($res['outside_window']) ? 422 : 400);
        }

        $isDedup = !empty($res['deduplicated']);
        $this->c->crmConnectorRepo->logSync(
            null,
            $deptId,
            'push',
            'api',
            'ok',
            1,
            $isDedup ? 0 : 1,
            $isDedup ? 1 : 0,
            0,
            sprintf('Lead push via /api/v1/crm/%s (%s): lead #%d %s', $logCode, $actorName, (int) $res['lead_id'], $isDedup ? 'deduplicated' : 'created')
        );

        $singleResp = [
            'success' => true,
            'lead_id' => $res['lead_id'],
            'deduplicated' => $isDedup,
            'department' => $res['department'],
            'department_code' => $logCode,
            'source' => $res['source'],
            'external_id' => $res['external_id'],
            'automatic_call_status' => !empty($res['auto_call_queued']) ? 'queued' : 'skipped',
            'do_not_call' => !empty($res['do_not_call']),
            'automatic_call_reason' => $res['auto_call_reason'] ?? '',
            'automatic_call_due_at_utc' => $res['auto_call_due_at'] ?? null,
            'whatsapp_triggered' => (int) ($res['whatsapp_triggered'] ?? 0),
            'whatsapp_sent' => (int) ($res['whatsapp_sent'] ?? 0),
        ];
        if ($forcedStage !== '') {
            $singleResp['department_stage'] = $forcedStage;
        }
        return Response::json($singleResp, $isDedup ? 200 : 202);
    }

    public function paymentStatus(Request $req): Response
    {
        $apiKey = $_REQUEST['_api_key_record'] ?? null;
        if (!is_array($apiKey)) {
            return Response::json(['success' => false, 'error' => 'Unauthorized API key.'], 401);
        }

        $scopedDeptId = null;
        $keyDeptId = (int) ($apiKey['department_id'] ?? 0);
        if ($keyDeptId > 0) {
            $keyDeptName = (string) ($apiKey['department_name'] ?? '');
            if (!in_array($keyDeptName, ['Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order', 'Accounts'], true)) {
                return Response::json([
                    'success' => false,
                    'error' => sprintf('API key is scoped to %s and cannot update payment status.', $keyDeptName),
                ], 403);
            }
            $scopedDeptId = $keyDeptName === 'Accounts' ? null : $keyDeptId;
        }

        $payload = $req->json() ?? $req->allPost();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid JSON request payload.'], 400);
        }

        $actorName = 'api_key:' . (string) ($apiKey['key_prefix'] ?? 'unknown');

        $rows = [];
        $isBulk = false;
        foreach (['payments', 'leads', 'data', 'records', 'items'] as $listKey) {
            if (isset($payload[$listKey]) && is_array($payload[$listKey]) && CrmPullService::isListArray($payload[$listKey])) {
                $isBulk = true;
                $rows = $payload[$listKey];
                break;
            }
        }
        if (!$isBulk && CrmPullService::isListArray($payload) && $payload !== [] && is_array($payload[0])) {
            $isBulk = true;
            $rows = $payload;
        }
        if (!$isBulk) {
            $rows = [$payload];
        }
        if (count($rows) > 1000) {
            return Response::json(['success' => false, 'error' => 'Maximum 1000 records allowed per request.'], 400);
        }

        $updated = 0;
        $notFound = 0;
        $results = [];
        foreach ($rows as $idx => $row) {
            if (!is_array($row)) {
                $notFound++;
                $results[] = ['index' => $idx, 'ok' => false, 'error' => 'Row must be an object.'];
                continue;
            }
            $rawPhone = '';
            foreach (['phone', 'mobile', 'phone_number', 'mobile_number', 'whatsapp', 'phone_e164'] as $pk) {
                if (!empty($row[$pk]) && is_scalar($row[$pk])) {
                    $rawPhone = trim((string) $row[$pk]);
                    break;
                }
            }
            $rawStatus = strtolower(trim((string) ($row['payment_status'] ?? ($row['status'] ?? ($row['stage'] ?? 'paid')))));
            if ($rawStatus === '') {
                $rawStatus = 'paid';
            }
            if (!in_array($rawStatus, ['paid', 'done', 'success', 'captured', 'completed', 'order done', 'order_done', 'payment done', 'payment_done', 'payment_success'], true)) {
                $notFound++;
                $results[] = ['index' => $idx, 'ok' => false, 'phone' => $rawPhone, 'error' => 'Unsupported payment_status for completion: ' . $rawStatus];
                continue;
            }
            $res = $this->c->ingestionService->markPaymentDoneByPhone($rawPhone, $rawStatus, $scopedDeptId, $row, $actorName, $req->ip());
            if (!$res['ok']) {
                $notFound++;
                $results[] = ['index' => $idx, 'ok' => false, 'phone' => $res['phone'] ?? $rawPhone, 'error' => $res['error'] ?? 'Lead not found.'];
                continue;
            }
            $updated++;
            $results[] = [
                'index' => $idx,
                'ok' => true,
                'matched' => true,
                'lead_id' => $res['lead_id'],
                'phone' => $res['phone'],
                'department' => $res['department'],
                'department_stage' => $res['department_stage'],
                'cancelled_jobs' => $res['cancelled_jobs'],
                'call_triggered' => false,
            ];
        }

        $this->c->crmConnectorRepo->logSync(
            null,
            $scopedDeptId,
            'push',
            'api',
            $updated > 0 ? 'ok' : 'error',
            count($rows),
            0,
            $updated,
            $notFound,
            sprintf('Payment done update (%s): %d updated to Order Done, %d unmatched', $actorName, $updated, $notFound)
        );

        if (!$isBulk) {
            $first = $results[0] ?? ['ok' => false, 'error' => 'Empty payload.'];
            $statusCode = !empty($first['ok']) ? 200 : (str_contains((string) ($first['error'] ?? ''), 'required') || str_contains((string) ($first['error'] ?? ''), 'Unsupported') ? 400 : 404);
            return Response::json([
                'success' => !empty($first['ok']),
                'matched' => !empty($first['matched']),
                'lead_id' => $first['lead_id'] ?? null,
                'phone' => $first['phone'] ?? '',
                'department' => $first['department'] ?? '',
                'department_stage' => $first['department_stage'] ?? '',
                'cancelled_jobs' => $first['cancelled_jobs'] ?? 0,
                'call_triggered' => false,
                'error' => $first['error'] ?? '',
            ], $statusCode);
        }

        return Response::json([
            'success' => $updated > 0,
            'total' => count($rows),
            'updated' => $updated,
            'unmatched' => $notFound,
            'call_triggered' => false,
            'results' => $results,
        ], $updated > 0 ? 200 : 404);
    }

    /**
     * Pin a normalized payload to a dedicated workspace stage (e.g. parcel-on-the-way, parcel-hold).
     *
     * @param array<string, mixed> $normalized
     * @return array<string, mixed>
     */
    private static function applyForcedStage(array $normalized, string $deptName, string $forcedStage): array
    {
        $normalized['department_stage'] = $forcedStage;
        $fields = is_array($normalized['custom_fields'] ?? null) ? $normalized['custom_fields'] : [];
        if (strcasecmp($deptName, 'Parcel') === 0) {
            $fields['lead_type'] = $forcedStage;
            $fields['parcel_status'] = $forcedStage;
            $fields['delivery_status'] = $forcedStage;
        } elseif (strcasecmp($deptName, 'Sales') === 0) {
            $fields['lead_type'] = $forcedStage;
            if ($forcedStage === 'Failed Payment' && trim((string) ($fields['payment_status'] ?? '')) === '') {
                $fields['payment_status'] = 'failed_payment';
            }
        }
        $normalized['custom_fields'] = $fields;
        return $normalized;
    }

    public function vozonWebhook(Request $req): Response
    {
        $secret = trim($this->c->settingsRepo->get(
            'vozon_webhook_secret',
            (string) $this->c->appConfig->get('vozon.webhook_secret', '')
        ));
        if ($secret === '') {
            return Response::json(['success' => false, 'error' => 'Webhook secret is not configured.'], 503);
        }

        $rawBody = $req->rawBody();
        $signatureHeaderName = '';
        $sigHeader = '';
        foreach (['X-AI-Voice-Signature', 'X-Vozon-Signature', 'X-Webhook-Signature', 'Webhook-Signature', 'X-Signature'] as $hdrName) {
            $val = $req->header($hdrName);
            if ($val !== '') {
                $signatureHeaderName = $hdrName;
                $sigHeader = $val;
                break;
            }
        }

        $secretHeader = '';
        foreach (['X-Webhook-Secret', 'X-Vozon-Secret', 'X-AI-Voice-Secret'] as $secHdr) {
            $val = $req->header($secHdr);
            if ($val !== '') {
                $secretHeader = $val;
                break;
            }
        }

        $timestampHeader = '';
        foreach (['X-AI-Voice-Timestamp', 'X-Vozon-Timestamp', 'X-Webhook-Timestamp', 'Webhook-Timestamp'] as $tsHdr) {
            $val = $req->header($tsHdr);
            if ($val !== '') {
                $timestampHeader = $val;
                break;
            }
        }
        $webhookIdHeader = '';
        foreach (['Webhook-Id', 'X-Webhook-Id', 'X-AI-Voice-Delivery', 'X-Vozon-Delivery'] as $idHdr) {
            $val = $req->header($idHdr);
            if ($val !== '') {
                $webhookIdHeader = $val;
                break;
            }
        }

        $sigOk = ($secretHeader !== '' && hash_equals($secret, $secretHeader))
            || self::verifyWebhookHmacSignature($rawBody, $sigHeader, $secret, $timestampHeader, $webhookIdHeader);

        if (!$sigOk) {
            $sigPreview = $sigHeader;
            if (str_starts_with($sigHeader, 'sha256=')) {
                $sigPreview = substr($sigHeader, 7);
            } elseif (str_starts_with($sigHeader, 'v1=')) {
                $sigPreview = substr($sigHeader, 3);
            }
            $this->c->logger->warning('Rejected Vozon webhook due to invalid signature', [
                'ip' => $req->ip(),
                'signature_header' => $signatureHeaderName === '' ? 'missing' : $signatureHeaderName,
                'signature_format' => $sigHeader === '' ? 'missing' : (str_starts_with($sigHeader, 'v1=') ? 'v1' : (str_starts_with($sigHeader, 'sha256=') ? 'sha256' : 'plain')),
                'signature_length_valid' => strlen($sigPreview) === 64,
                'legacy_auth_header_present' => $secretHeader !== '',
                'body_bytes' => strlen($rawBody),
            ]);
            return Response::json(['success' => false, 'error' => 'Invalid webhook signature.'], 401);
        }

        $payload = $req->json();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid JSON body.'], 400);
        }

        $res = $this->c->syncService->processWebhook($payload, $rawBody, $webhookIdHeader);
        if (empty($res['duplicate']) && $this->c->callAnalysisService->pendingCount() > 0) {
            $this->c->callAnalysisService->processPending(5);
        }
        if ($this->c->rootPath !== '') {
            @file_put_contents(
                $this->c->rootPath . '/storage/vozon_sync.stamp',
                (string) json_encode(['ts' => time(), 'error' => '', 'source' => 'webhook'])
            );
        }
        return Response::json([
            'success' => true,
            'duplicate' => $res['duplicate'],
            'call_id' => $res['call_id'] ?? '',
        ]);
    }

    /**
     * Verifies HMAC-SHA256 signatures across hex, base64, timestamped, and Standard Webhooks (whsec_) formats.
     */
    private static function verifyWebhookHmacSignature(
        string $rawBody,
        string $sigHeader,
        string $secret,
        string $timestampHeader = '',
        string $webhookIdHeader = ''
    ): bool {
        if ($sigHeader === '' || $secret === '') {
            return false;
        }

        $candidateSecrets = [$secret];
        if (str_starts_with($secret, 'whsec_')) {
            $b64 = strtr(substr($secret, 6), '-_', '+/');
            $pad = strlen($b64) % 4;
            if ($pad > 0) {
                $b64 .= str_repeat('=', 4 - $pad);
            }
            $decoded = base64_decode($b64, true);
            if ($decoded !== false && $decoded !== '') {
                $candidateSecrets[] = $decoded;
            }
        }

        $timestamps = [];
        if ($timestampHeader !== '') {
            $timestamps[] = trim($timestampHeader);
        }

        $candidateSigs = [];
        $tokens = preg_split('/[\s,]+/', trim($sigHeader)) ?: [];
        foreach ($tokens as $tok) {
            if ($tok === '') {
                continue;
            }
            if (preg_match('/^t=(.+)$/i', $tok, $m)) {
                $timestamps[] = trim($m[1]);
                continue;
            }
            if (preg_match('/^(?:sha256|v1)=(.+)$/i', $tok, $m)) {
                $candidateSigs[] = trim($m[1]);
                continue;
            }
            if (preg_match('/^v1$/i', $tok)) {
                continue;
            }
            $candidateSigs[] = trim($tok);
        }
        // Also handle standard comma-separated "v1,<base64>" where split already separated v1 and <base64>
        if ($candidateSigs === []) {
            $candidateSigs[] = trim($sigHeader);
        }

        $messages = [$rawBody];
        foreach (array_unique(array_filter($timestamps, static fn (string $v): bool => $v !== '')) as $ts) {
            $messages[] = $ts . '.' . $rawBody;
            if ($webhookIdHeader !== '') {
                $messages[] = $webhookIdHeader . '.' . $ts . '.' . $rawBody;
            }
        }

        foreach ($candidateSecrets as $key) {
            foreach ($messages as $msg) {
                $rawMac = hash_hmac('sha256', $msg, $key, true);
                $hexMac = bin2hex($rawMac);
                $b64Mac = base64_encode($rawMac);
                $b64UrlMac = rtrim(strtr($b64Mac, '+/', '-_'), '=');
                foreach ($candidateSigs as $sig) {
                    if ($sig === '') {
                        continue;
                    }
                    if (hash_equals($hexMac, strtolower($sig))
                        || hash_equals($b64Mac, $sig)
                        || hash_equals($b64UrlMac, rtrim($sig, '='))
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    public function vozonAgents(Request $req): Response
    {
        $res = $this->c->vozon->listAgents($req->query('refresh') === '1');
        if (!$res['success']) {
            return Response::json(['success' => false, 'error' => $res['error'], 'agents' => []], $res['http_code'] ?: 503);
        }
        return Response::json(['success' => true, 'agents' => $res['agents']]);
    }

    public function dispatchWorker(Request $req): Response
    {
        $crmPull = $this->c->crmPullService->syncDueConnectors(5);
        $ordersQueued = $this->c->orderAutomationService->reconcile();
        $scheduled = $this->c->campaignService->processDueScheduledCampaigns();
        if ($this->c->vozon->isConfigured()) {
            $this->c->syncService->refreshActiveCalls(10, 15);
        }
        $dispatched = $this->c->dispatchService->dispatchDueJobs((int) $this->c->appConfig->get('worker.batch_size', 10));
        $crmCallbacks = $this->c->crmWebhookService->deliverDueEvents((int) $this->c->appConfig->get('worker.batch_size', 10));
        $analyzed = $this->c->callAnalysisService->processPending(15);
        if ($this->c->appConfig->get('env') !== 'testing') {
            @file_put_contents($this->c->rootPath . '/storage/worker-heartbeat.json', json_encode(['ts' => time(), 'last_error' => $dispatched['last_error'] ?? '']), LOCK_EX);
        }
        return Response::json([
            'success' => true,
            'scheduled_started' => $scheduled,
            'crm_connectors_synced' => $crmPull['connectors_run'] ?? 0,
            'order_calls_queued' => $ordersQueued,
            'sent' => $dispatched['sent'],
            'waiting' => $dispatched['waiting'],
            'failed' => $dispatched['failed'],
            'reclaimed' => $dispatched['reclaimed'],
            'crm_callbacks_delivered' => $crmCallbacks,
            'calls_analyzed' => $analyzed,
        ]);
    }

    public function syncVozon(Request $req): Response
    {
        $full = $req->query('full') === '1';
        $res = $this->c->syncService->syncIncremental($full);
        if (!empty($res['success']) && $this->c->callAnalysisService->pendingCount($full) > 0) {
            $res['calls_analyzed'] = $this->c->callAnalysisService->processPending($full ? 50 : 15, $full);
        }
        return Response::json($res, $res['success'] ? 200 : 503);
    }

    public function testWhatsAppWebhook(Request $req): Response
    {
        $payload = $req->json() ?? $req->allPost();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid JSON payload.'], 400);
        }

        $workflowId = (int) ($payload['workflow_id'] ?? 0);
        $phone = trim((string) ($payload['phone'] ?? ''));
        $name = trim((string) ($payload['name'] ?? 'Sumit Test'));
        $extra = is_array($payload['custom_fields'] ?? null) ? $payload['custom_fields'] : [];

        if ($workflowId <= 0 || $phone === '') {
            return Response::json([
                'success' => false,
                'error' => 'Both workflow_id and phone are required to test a WhatsApp workflow.',
            ], 400);
        }

        $res = $this->c->whatsappService->testWorkflow($workflowId, $phone, $name, $extra);
        return Response::json([
            'success' => !empty($res['ok']),
            'http_code' => $res['http_code'],
            'error' => $res['error'],
            'response_body' => $res['body'],
            'sent_payload' => $res['payload'] ?? null,
        ], !empty($res['ok']) ? 200 : 400);
    }
}
