<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Infrastructure\Persistence\ApiKeyRepository;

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

        $res = $this->c->ingestionService->ingest(
            $payload,
            true,
            null,
            is_array($apiKey) ? ('api_key:' . $apiKey['key_prefix']) : 'api',
            $req->ip(),
            is_array($apiKey) ? (int) $apiKey['id'] : null
        );

        if (!$res['ok']) {
            return Response::json(['success' => false, 'error' => $res['error'] ?? 'Validation failed.'], 400);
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
        ], !empty($res['deduplicated']) ? 200 : 202);
    }

    public function vozonWebhook(Request $req): Response
    {
        $secret = $this->c->settingsRepo->get(
            'vozon_webhook_secret',
            (string) $this->c->appConfig->get('vozon.webhook_secret', '')
        );
        if ($secret === '') {
            return Response::json(['success' => false, 'error' => 'Webhook secret is not configured.'], 503);
        }

        $rawBody = $req->rawBody();
        $signatureHeaderName = 'X-AI-Voice-Signature';
        $sigHeader = $req->header('X-AI-Voice-Signature');
        if ($sigHeader === '') {
            $signatureHeaderName = 'X-Vozon-Signature';
            $sigHeader = $req->header('X-Vozon-Signature');
        }
        if ($sigHeader === '') {
            $signatureHeaderName = 'X-Webhook-Signature';
            $sigHeader = $req->header('X-Webhook-Signature');
        }
        $secretHeader = $req->header('X-Webhook-Secret');

        $expectedHmac = hash_hmac('sha256', $rawBody, $secret);
        if (str_starts_with($sigHeader, 'sha256=')) {
            $sigNormalized = substr($sigHeader, 7);
        } elseif (str_starts_with($sigHeader, 'v1=')) {
            $sigNormalized = substr($sigHeader, 3);
        } else {
            $sigNormalized = $sigHeader;
        }

        $sigOk = ($sigNormalized !== '' && hash_equals($expectedHmac, strtolower($sigNormalized)))
            || ($secretHeader !== '' && hash_equals($secret, $secretHeader));

        if (!$sigOk) {
            $this->c->logger->warning('Rejected Vozon webhook due to invalid signature', [
                'ip' => $req->ip(),
                'signature_header' => $sigHeader === '' ? 'missing' : $signatureHeaderName,
                'signature_format' => $sigHeader === '' ? 'missing' : (str_starts_with($sigHeader, 'v1=') ? 'v1' : (str_starts_with($sigHeader, 'sha256=') ? 'sha256' : 'plain')),
                'signature_length_valid' => strlen($sigNormalized) === 64,
                'legacy_auth_header_present' => $secretHeader !== '',
                'body_bytes' => strlen($rawBody),
            ]);
            return Response::json(['success' => false, 'error' => 'Invalid webhook signature.'], 401);
        }

        $payload = $req->json();
        if (!is_array($payload)) {
            return Response::json(['success' => false, 'error' => 'Invalid JSON body.'], 400);
        }

        $res = $this->c->syncService->processWebhook($payload, $rawBody);
        return Response::json(['success' => true, 'duplicate' => $res['duplicate'], 'call_id' => $res['call_id'] ?? '']);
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
        $scheduled = $this->c->campaignService->processDueScheduledCampaigns();
        $dispatched = $this->c->dispatchService->dispatchDueJobs((int) $this->c->appConfig->get('worker.batch_size', 10));
        $crmCallbacks = $this->c->crmWebhookService->deliverDueEvents((int) $this->c->appConfig->get('worker.batch_size', 10));
        $analyzed = $this->c->callAnalysisService->processPending(1);
        return Response::json([
            'success' => true,
            'scheduled_started' => $scheduled,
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
        return Response::json($res, $res['success'] ? 200 : 503);
    }
}
