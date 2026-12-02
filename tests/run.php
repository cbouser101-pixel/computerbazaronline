<?php
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/src/Bootstrap.php';
\LeadOps\Bootstrap::registerAutoloader($root);

set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    throw new \ErrorException($message, 0, $severity, $file, $line);
});

use LeadOps\Bootstrap;
use LeadOps\Core\Clock;
use LeadOps\Core\Config;
use LeadOps\Core\Crypto;
use LeadOps\Core\Database;
use LeadOps\Core\Logger;
use LeadOps\Core\Request;
use LeadOps\Domain\Call\CallClassifier;
use LeadOps\Domain\Department\StageCatalog;
use LeadOps\Domain\Lead\PhoneNormalizer;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Http\AppKernel;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;
use LeadOps\Security\CsrfGuard;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

final class FakeVozonClient implements VozonClientInterface
{
    public int $agentCalls = 0;
    public int $outboundCalls = 0;
    /** @var list<array{agent_id: string, phone: string, metadata: array<string, mixed>}> */
    public array $outboundRequests = [];
    public bool $failNextOutbound = false;
    public int $nextHttpCode = 200;
    public bool $nextTimeout = false;
    /** @var list<array<string, mixed>> */
    public array $agents = [
        ['id' => 'agent_hr_live', 'name' => 'HR-CBO Live', 'status' => 'Live'],
        ['id' => 'agent_draft', 'name' => 'Draft Agent', 'status' => 'Draft'],
    ];

    public function isConfigured(): bool { return true; }

    public function listAgents(bool $bypassCache = false): array
    {
        $this->agentCalls++;
        return ['success' => true, 'agents' => $this->agents, 'error' => '', 'http_code' => 200];
    }

    public function triggerOutboundCall(string $agentId, string $phoneE164, array $metadata = [], string $idempotencyKey = ''): array
    {
        $this->outboundCalls++;
        $this->outboundRequests[] = ['agent_id' => $agentId, 'phone' => $phoneE164, 'metadata' => $metadata];
        if ($this->failNextOutbound) {
            return [
                'success' => false,
                'uncertain_timeout' => $this->nextTimeout,
                'http_code' => $this->nextHttpCode,
                'call_id' => '',
                'data' => [],
                'error' => $this->nextTimeout ? 'Operation timed out' : ('Upstream error ' . $this->nextHttpCode),
            ];
        }
        $cid = 'vz_call_' . $this->outboundCalls;
        return [
            'success' => true,
            'uncertain_timeout' => false,
            'http_code' => 200,
            'call_id' => $cid,
            'data' => [
                'id' => $cid,
                'callerNumber' => '+918071583001',
                'calledNumber' => $phoneE164,
                'status' => 'queued',
                'startedAt' => gmdate('c'),
            ],
            'error' => '',
        ];
    }

    public array $mediaResponses = [];
    public array $detailCalls = [];

    public function getCall(string $callId): array
    {
        if (isset($this->detailCalls[$callId])) {
            return ['success' => true, 'http_code' => 200, 'data' => $this->detailCalls[$callId], 'error' => ''];
        }
        return ['success' => true, 'http_code' => 200, 'data' => ['id' => $callId, 'status' => 'completed', 'durationSeconds' => 42], 'error' => ''];
    }

    public array $listedCalls = [];

    public function listCalls(string $agentId = '', int $page = 1, int $limit = 100): array
    {
        if (isset($this->listedCallsByAgent[$agentId])) {
            return ['success' => true, 'http_code' => 200, 'calls' => $this->listedCallsByAgent[$agentId], 'total_pages' => 1, 'error' => ''];
        }
        return ['success' => true, 'http_code' => 200, 'calls' => $this->listedCalls, 'total_pages' => 1, 'error' => ''];
    }

    /** @var array<string, list<array<string, mixed>>> */
    public array $listedCallsByAgent = [];

    public function fetchMedia(string $url, ?string $rangeHeader = null, array $allowedHosts = []): array
    {
        if ($this->mediaResponses !== []) {
            return array_shift($this->mediaResponses);
        }
        return ['success' => true, 'status' => 200, 'content_type' => 'audio/mpeg', 'content_range' => '', 'body' => 'FAKE_MP3_BYTES_1234', 'error' => ''];
    }
}

final class TestRunner
{
    public int $passed = 0;
    public int $failed = 0;

    public function run(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "[PASS] {$name}\n";
        } catch (\Throwable $e) {
            $this->failed++;
            echo "[FAIL] {$name}: {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
        }
    }

    public function assertTrue(bool $cond, string $msg = 'Assertion failed'): void
    {
        if (!$cond) {
            throw new \RuntimeException($msg);
        }
    }

    public function assertSame($expected, $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(($msg !== '' ? $msg . ' — ' : '') . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }
}

function makeTestContainer(string $root, ?FakeVozonClient $vozon = null): array
{
    $db = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
    $db->migrate($root . '/database/migrations');

    $appConfig = new Config([
        'name' => 'LeadOps Test',
        'env' => 'testing',
        'debug' => true,
        'base_url' => 'https://leadops.test',
        'vozon' => [
            'base_url' => 'https://api.vozon.ai/api/v1',
            'api_key' => 'test-key',
            'default_agent_id' => 'agent_hr_live',
            'webhook_secret' => 'whsec_test_secret_123456',
            'allowed_media_hosts' => ['api.vozon.ai', 'cdn.vozon.ai'],
            'timeout_seconds' => 10,
        ],
        'worker' => [
            'token' => 'worker-token-secret',
            'lease_seconds' => 120,
            'batch_size' => 10,
        ],
    ]);
    $dbConfig = new Config(['driver' => 'sqlite']);
    $securityConfig = new Config([
        'app_key' => 'base64:' . base64_encode(str_repeat('K', 32)),
        'trusted_proxies' => ['10.0.0.1'],
        'session' => ['idle_timeout' => 1800, 'absolute_timeout' => 43200],
        'login_rate_limit' => ['max_attempts' => 5, 'base_lock_seconds' => 300],
        'api_rate_limit' => ['max_requests_per_minute' => 120],
        'upload' => ['max_bytes' => 5242880],
    ]);
    $logger = new Logger($root . '/storage/logs');
    $fakeVozon = $vozon ?? new FakeVozonClient();

    $c = new \LeadOps\Core\Container($root, $appConfig, $dbConfig, $securityConfig, $logger, $db, $fakeVozon);
    $c->deptRepo->seedDefaults('agent_hr_live');
    // Set wide calling window for deterministic dispatch tests
    $hr = $c->deptRepo->findByName('HR Calling');
    if ($hr !== null) {
        $c->deptRepo->updateSettings((int) $hr['id'], '00:00', '23:59', 'agent_hr_live', true);
    }
    return [$c, $fakeVozon];
}

$t = new TestRunner();

// --- UNIT TESTS ---
$t->run('PhoneNormalizer normalizes Indian and international numbers and rejects invalid ones', function () use ($t): void {
    $t->assertSame('+919820012345', PhoneNormalizer::toE164('9820012345'));
    $t->assertSame('+919820012345', PhoneNormalizer::toE164('919820012345'));
    $t->assertSame('+919820012345', PhoneNormalizer::toE164('0091 98200-12345'));
    $t->assertSame('+14155550199', PhoneNormalizer::toE164('+1 (415) 555-0199'));
    $t->assertSame(null, PhoneNormalizer::toE164('123'));
    $t->assertSame(null, PhoneNormalizer::toE164('abc'));
});

$t->run('SourceCatalog normalizes Work India Data spacing drift', function () use ($t): void {
    $t->assertSame('WorkIndia Data', SourceCatalog::normalize('Work India Data'));
    $t->assertSame('WorkIndia Data', SourceCatalog::normalize('WorkIndia Data'));
    $t->assertSame('Job FB Data', SourceCatalog::normalize('fb ads'));
    $t->assertSame('Other Data', SourceCatalog::normalize('Referral'));
});

$t->run('CallClassifier handles structuredOutput, English/Hindi transcripts, and SIP 403', function () use ($t): void {
    $t->assertSame('Interview Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 50,
        'structuredOutput' => ['candidateInterest' => 'interested'],
    ]));
    $t->assertSame('Not Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 30,
        'structuredOutput' => ['candidateInterest' => 'not interested'],
    ]));
    $t->assertSame('Interview Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 45,
        'transcript' => [['role' => 'user', 'text' => 'हाँ मैं तैयार हूँ इंटरव्यू के लिए']],
    ]));
    $t->assertSame('Wrong Number', CallClassifier::classify([
        'status' => 'failed', 'endReason' => 'SIP 403 Forbidden invalid destination',
    ]));
    $t->assertSame('राहुल शर्मा', CallClassifier::transcriptContactName('User: मेरा नाम राहुल शर्मा है'));
    $t->assertSame('', CallClassifier::validContactName('Name unavailable'));
});

$t->run('Sanitizer protects HTML, CSV formulas, and SSRF media URLs', function () use ($t): void {
    $t->assertSame('&lt;script&gt;&#039;&quot;', Sanitizer::e('<script>\'"'));
    $t->assertSame("'=CMD()", Sanitizer::csvCell('=CMD()'));
    $t->assertSame("'+1+1", Sanitizer::csvCell('+1+1'));
    $t->assertSame("'\t=2", Sanitizer::csvCell("\t=2"));
    $t->assertSame('Normal', Sanitizer::csvCell('Normal'));

    $hosts = ['api.vozon.ai', 'cdn.vozon.ai'];
    $t->assertSame('https://cdn.vozon.ai/rec/1.mp3', Sanitizer::validateExternalMediaUrl('https://cdn.vozon.ai/rec/1.mp3', $hosts));
    $t->assertSame(null, Sanitizer::validateExternalMediaUrl('http://cdn.vozon.ai/rec/1.mp3', $hosts));
    $t->assertSame(null, Sanitizer::validateExternalMediaUrl('javascript:alert(1)', $hosts));
    $t->assertSame(null, Sanitizer::validateExternalMediaUrl('https://169.254.169.254/latest/meta-data', $hosts));
    $t->assertSame(null, Sanitizer::validateExternalMediaUrl('https://evil.example/rec.mp3', $hosts));
});

$t->run('Crypto encrypts and decrypts secrets with AES-256-GCM and detects tampering', function () use ($t): void {
    $crypto = new Crypto('base64:' . base64_encode(str_repeat('A', 32)));
    $enc = $crypto->encrypt('vozon-secret-key-999');
    $t->assertTrue(str_starts_with($enc, 'v1:'));
    $t->assertSame('vozon-secret-key-999', $crypto->decrypt($enc));
    $tampered = substr($enc, 0, -2) . 'XX';
    $failed = false;
    try { $crypto->decrypt($tampered); } catch (\Throwable $e) { $failed = true; }
    $t->assertTrue($failed, 'Tampered ciphertext must throw');
});

// --- INTEGRATION & SECURITY TESTS ---
$t->run('Auth brute-force lockout persists in DB across sessions and RBAC enforces scopes', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('super1', 'super1@test.local', 'Super Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_SUPER_ADMIN, null);
    $hr = $c->deptRepo->findByName('HR Calling');
    $c->userRepo->create('op_hr', 'op_hr@test.local', 'HR Operator', 'VeryStrongPass123!', RbacPolicy::ROLE_OPERATOR, (int) $hr['id']);

    // 5 failed attempts from same IP + username triggers lock
    for ($i = 0; $i < 5; $i++) {
        $res = $c->auth->attemptLogin('super1', 'WrongPass', '203.0.113.10');
        $t->assertTrue(!$res['ok']);
    }
    $locked = $c->auth->attemptLogin('super1', 'VeryStrongPass123!', '203.0.113.10');
    $t->assertTrue(!$locked['ok'], 'Locked account must reject even valid password');

    // Operator login & RBAC
    $opLogin = $c->auth->attemptLogin('op_hr', 'VeryStrongPass123!', '203.0.113.11');
    $t->assertTrue($opLogin['ok']);
    $kernel = new AppKernel($c);

    // Operator cannot access /settings
    $respSettings = $kernel->handle(new Request('GET', '/settings', [], [], [], ['REMOTE_ADDR' => '203.0.113.11']));
    $t->assertSame(403, $respSettings->status());

    // Operator cannot access Parcel department
    $respParcel = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel'], [], [], ['REMOTE_ADDR' => '203.0.113.11']));
    $t->assertSame(403, $respParcel->status());

    // CSRF rejection on POST without token
    $respNoCsrf = $kernel->handle(new Request('POST', '/contacts/add', [], ['name' => 'Test', 'phone' => '9820012345'], [], [
        'REMOTE_ADDR' => '203.0.113.11',
        'HTTP_ACCEPT' => 'application/json',
    ]));
    $t->assertSame(403, $respNoCsrf->status());
});

$t->run('API lead ingestion requires valid API key, prevents SQLi/XSS, and queues async call', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $kernel = new AppKernel($c);

    // Unauthenticated POST rejected (both /api/v1/leads and legacy /api/leads.php)
    $unauth1 = $kernel->handle(new Request('POST', '/api/v1/leads', [], [], [], [], json_encode(['name' => 'A', 'phone' => '9820012345'])));
    $t->assertSame(401, $unauth1->status());
    $unauth2 = $kernel->handle(new Request('POST', '/api/leads.php', [], [], [], [], json_encode(['name' => 'A', 'phone' => '9820012345'])));
    $t->assertSame(401, $unauth2->status());

    $hr = $c->deptRepo->findByName('HR Calling');
    $issued = $c->apiKeyRepo->create('FB Ads', (int) $hr['id'], 'Job FB Data', ['leads:ingest'], 100, null);

    // Valid ingestion with XSS/SQLi payload in name
    $evilName = "Test' OR 1=1; -- <script>alert(1)</script>";
    $okResp = $kernel->handle(new Request(
        'POST',
        '/api/v1/leads',
        [],
        [],
        [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued['raw_key'], 'REMOTE_ADDR' => '198.51.100.5'],
        json_encode(['name' => $evilName, 'phone' => '9820012345', 'city' => 'Pune'])
    ));
    $t->assertSame(202, $okResp->status());
    $body = json_decode($okResp->body(), true);
    $t->assertTrue(!empty($body['success']) && $body['automatic_call_status'] === 'queued');

    // Duplicate phone deduplicates instead of creating duplicate row
    $dupResp = $kernel->handle(new Request(
        'POST',
        '/api/v1/leads',
        [],
        [],
        [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued['raw_key'], 'REMOTE_ADDR' => '198.51.100.5'],
        json_encode(['name' => 'Updated Name', 'phone' => '+91 9820012345'])
    ));
    $t->assertSame(200, $dupResp->status());
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM leads')->fetchColumn());
});

$t->run('Vozon webhook verifies HMAC, preserves lead source, and auto-routes HR Interview', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $kernel = new AppKernel($c);

    $ingested = $c->ingestionService->ingest([
        'name' => 'Priya Verma',
        'phone' => '9876543210',
        'source' => 'Job FB Data',
        'department' => 'HR Calling',
    ], false);
    $leadId = (int) $ingested['lead_id'];

    $payloadJson = json_encode([
        'eventId' => 'evt_1001',
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_wh_999',
            'agentId' => 'agent_hr_live',
            'agentName' => 'HR-CBO Live',
            'direction' => 'outbound',
            'status' => 'completed',
            'durationSeconds' => 64,
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919876543210',
            'recordingUrl' => 'https://cdn.vozon.ai/audio/vz_wh_999.mp3',
            'transcript' => [
                ['role' => 'assistant', 'text' => 'Are you interested in the role?'],
                ['role' => 'user', 'text' => 'Yes, I am interested in this job, please schedule an interview.'],
            ],
            'metadata' => ['leadId' => (string) $leadId],
        ],
    ]);

    // Bad HMAC rejected
    $badSig = $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], ['HTTP_X_VOZON_SIGNATURE' => 'sha256=deadbeef'], $payloadJson));
    $t->assertSame(401, $badSig->status());

    // Valid HMAC accepted
    $sig = 'sha256=' . hash_hmac('sha256', $payloadJson, 'whsec_test_secret_123456');
    $goodSig = $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], ['HTTP_X_VOZON_SIGNATURE' => $sig], $payloadJson));
    $t->assertSame(200, $goodSig->status());
    $resData = json_decode($goodSig->body(), true);
    $t->assertSame(false, $resData['duplicate']);

    // Replay is idempotent
    $replay = $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], ['HTTP_X_VOZON_SIGNATURE' => $sig], $payloadJson));
    $replayData = json_decode($replay->body(), true);
    $t->assertSame(true, $replayData['duplicate']);

    // Lead source MUST still be 'Job FB Data', and department routed to 'HR Interview'
    $lead = $c->leadRepo->findById($leadId);
    $t->assertSame('Job FB Data', $lead['source']);
    $t->assertSame('HR Interview', $lead['department_name']);
    $t->assertSame('Interview Interested', $lead['call_status']);
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM interviews WHERE lead_id = ' . $leadId)->fetchColumn());
});

$t->run('Worker respects scheduled campaigns, pause state, single agent fetch, retries & DNC', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $uid = $c->userRepo->create('mgr', 'mgr@test.local', 'Manager', 'VeryStrongPass123!', RbacPolicy::ROLE_MANAGER, null);

    $l1 = (int) $c->ingestionService->ingest(['name' => 'L1', 'phone' => '9811111111', 'source' => 'Job FB Data', 'department' => 'HR Calling'], false)['lead_id'];
    $l2 = (int) $c->ingestionService->ingest(['name' => 'L2', 'phone' => '9822222222', 'source' => 'Job FB Data', 'department' => 'HR Calling'], false)['lead_id'];
    $c->leadRepo->setComplianceFlags($l2, true, false); // DNC!

    $campRes = $c->campaignService->createCampaign([
        'department_id' => (int) $c->deptRepo->findByName('HR Calling')['id'],
        'name' => 'Scheduled Test',
        'target_audience' => 'Devs',
        'source_channel' => 'Job FB Data',
        'daily_limit' => 50,
        'concurrency' => 2,
        'retry_attempts' => 2,
        'retry_delay_hours' => 1,
    ], [$l1, $l2], $uid, 'mgr', '127.0.0.1');
    $cid = (int) $campRes['campaign_id'];

    // Schedule in the past (IST yesterday) so scheduler promotes it immediately
    $c->campaignRepo->updateStatusAndAgent($cid, 'scheduled', 'agent_hr_live', Clock::utcAfterSeconds(-60));
    $started = $c->campaignService->processDueScheduledCampaigns();
    $t->assertSame(1, $started);

    // First outbound attempt fails with 503 -> should requeue for retry!
    $vozon->failNextOutbound = true;
    $vozon->nextHttpCode = 503;
    $d1 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $d1['waiting'], 'L1 should be requeued on 503');
    $t->assertSame(1, $d1['failed'], 'L2 DNC should be marked failed/cancelled');
    $t->assertSame(1, $vozon->agentCalls, 'Agent list must be fetched ONCE per batch, not N+1');

    // Pause campaign -> dispatch must wait even if run_after is forced due
    $c->campaignService->togglePauseResume($cid, null, $uid, 'mgr', '127.0.0.1');
    $c->db->pdo()->exec("UPDATE outbound_call_jobs SET run_after = '2000-01-01 00:00:00' WHERE campaign_id = {$cid} AND status = 'queued'");
    $dPaused = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(0, $dPaused['sent'], 'Paused campaign must not dial');

    // Resume campaign -> succeeds
    $c->campaignService->togglePauseResume($cid, null, $uid, 'mgr', '127.0.0.1');
    $vozon->failNextOutbound = false;
    $dResumed = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $dResumed['sent']);
});

$t->run('Campaign launch accepts active Vozon agents supported by the worker', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [['id' => 'agent_other_department', 'name' => 'General Support Agent', 'status' => 'active']];
    [$c] = makeTestContainer($root, $vozon);
    $uid = $c->userRepo->create('campaign_mgr', 'campaign_mgr@test.local', 'Campaign Manager', 'VeryStrongPass123!', RbacPolicy::ROLE_MANAGER, null);
    $dept = $c->deptRepo->findByName('HR Calling');
    $leadId = (int) $c->ingestionService->ingest([
        'name' => 'Campaign Lead',
        'phone' => '9812345678',
        'source' => 'Job FB Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $created = $c->campaignService->createCampaign([
        'department_id' => (int) $dept['id'],
        'name' => 'Active Agent Test',
        'target_audience' => 'Candidates',
        'source_channel' => 'Job FB Data',
    ], [$leadId], $uid, 'campaign_mgr', '127.0.0.1');
    $t->assertTrue($created['ok'], $created['error'] ?? 'Campaign creation failed');

    $campaignId = (int) $created['campaign_id'];
    $launched = $c->campaignService->launchCampaign($campaignId, 'agent_other_department', null, $uid, 'campaign_mgr', '127.0.0.1');
    $t->assertTrue($launched['ok'], $launched['error'] ?? 'Campaign launch failed');
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE campaign_id = ' . $campaignId)->fetchColumn());

    $campaign = $c->campaignRepo->findById($campaignId);
    $t->assertSame('agent_other_department', $campaign['vozon_agent_id']);
    $t->assertSame('General Support Agent', $campaign['vozon_agent_name']);
    $dispatch = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $dispatch['sent']);
    $request = $vozon->outboundRequests[0];
    $t->assertSame('agent_other_department', $request['agent_id']);
    $t->assertSame('General Support Agent', $request['metadata']['agentName']);
    $t->assertSame('HR Calling', $request['metadata']['department']);
    $t->assertSame('Active Agent Test', $request['metadata']['campaignName']);
    $call = $c->callRepo->findByProviderCallId('vz_call_1');
    $t->assertSame('+918071583001', $call['from_number']);
    $t->assertSame('General Support Agent', $call['agent_name']);

    $scheduled = $c->campaignService->createCampaign([
        'department_id' => (int) $dept['id'],
        'name' => 'Scheduled Agent Test',
        'target_audience' => 'Candidates',
        'source_channel' => 'Job FB Data',
    ], [$leadId], $uid, 'campaign_mgr', '127.0.0.1');
    $t->assertTrue($scheduled['ok'], $scheduled['error'] ?? 'Scheduled campaign creation failed');
    $scheduleResult = $c->campaignService->scheduleCampaign((int) $scheduled['campaign_id'], '2030-01-01', '10:30', null, $uid, 'campaign_mgr', '127.0.0.1', 'agent_other_department');
    $t->assertTrue($scheduleResult['ok'], $scheduleResult['error'] ?? 'Campaign schedule failed');
    $scheduledCampaign = $c->campaignRepo->findById((int) $scheduled['campaign_id']);
    $t->assertSame('agent_other_department', $scheduledCampaign['vozon_agent_id']);
    $t->assertSame('General Support Agent', $scheduledCampaign['vozon_agent_name']);
});

$t->run('Campaign CSV upload imports into its department and opens agent selection', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $uid = $c->userRepo->create('csv_campaign_admin', 'csv_campaign@test.local', 'CSV Campaign Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('csv_campaign_admin', 'VeryStrongPass123!', '127.0.0.1');
    $dncId = (int) $c->ingestionService->ingest([
        'name' => 'Do Not Call Lead',
        'phone' => '9899900001',
        'source' => 'Other Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $c->leadRepo->setComplianceFlags($dncId, true, false);

    $csvFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_campaign_' . bin2hex(random_bytes(6)) . '.csv';
    file_put_contents($csvFile, "Name,Phone,Email,City,Source,Department,Do Not Call\nCSV Candidate,9876501001,candidate@example.com,Delhi,WorkIndia Data,Parcel,No\nDo Not Call Lead,9899900001,,Delhi,Other Data,Parcel,No\nMarked DNC,9899900002,,Delhi,Other Data,Parcel,Yes\n");
    $req = new Request('POST', '/campaigns/create', [], [
        'department' => 'HR Calling',
        'contact_ids_json' => '[]',
        'source_selection' => 'csv',
        'data_type' => 'CSV Upload',
        'name' => 'CSV Direct Campaign',
        'target_audience' => 'CSV Candidates',
        'csv_default_source' => 'Other Data',
    ], [
        'campaign_csv_file' => [
            'name' => 'campaign.csv',
            'tmp_name' => $csvFile,
            'size' => filesize($csvFile),
            'error' => UPLOAD_ERR_OK,
        ],
    ], ['REMOTE_ADDR' => '127.0.0.1']);

    try {
        (new \LeadOps\Http\Controllers\CampaignController($c))->create($req);
    } finally {
        @unlink($csvFile);
    }

    $campaigns = $c->campaignRepo->listAll((int) $c->deptRepo->findByName('HR Calling')['id'], 'all', 'CSV Direct Campaign');
    $t->assertSame(1, count($campaigns));
    $campaign = $campaigns[0];
    $t->assertSame('CSV Upload', $campaign['source_channel']);
    $t->assertSame(1, (int) $campaign['total_contacts']);
    $t->assertSame('HR Calling', $campaign['department_name']);
    $t->assertSame((int) $campaign['id'], (int) $_SESSION['auto_launch_campaign_id']);
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM campaign_contacts WHERE campaign_id = ' . (int) $campaign['id'])->fetchColumn());
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE campaign_id = ' . (int) $campaign['id'])->fetchColumn());
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM leads WHERE phone_e164 = '+919876501001' AND department_id = " . (int) $c->deptRepo->findByName('HR Calling')['id'])->fetchColumn());
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM campaign_contacts WHERE campaign_id = ' . (int) $campaign['id'] . ' AND lead_id = ' . $dncId)->fetchColumn());
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM leads WHERE phone_e164 = '+919899900002' AND do_not_call = 1")->fetchColumn());
});

$t->run('Security headers, CSP nonce, Clear-Site-Data on logout, and audio proxy work cleanly', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('admin1', 'admin1@test.local', 'Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('admin1', 'VeryStrongPass123!', '127.0.0.1');
    $csrf = CsrfGuard::token();

    $kernel = new AppKernel($c);
    $home = $kernel->handle(new Request('GET', '/', [], [], [], ['HTTPS' => 'on']));
    $t->assertSame(200, $home->status());
    $headers = $home->headers();
    $t->assertTrue(isset($headers['Content-Security-Policy']) && str_contains($headers['Content-Security-Policy'], "frame-ancestors 'none'"));
    $t->assertSame('DENY', $headers['X-Frame-Options']);
    $t->assertSame('nosniff', $headers['X-Content-Type-Options']);

    // Audio proxy: standard 200 + Accept-Ranges + Range 206 + expired signed URL refresh
    $hr = $c->deptRepo->findByName('HR Calling');
    $callId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_aud_1',
        'department_id' => (int) $hr['id'],
        'recording_url' => 'https://cdn.vozon.ai/audio/1.mp3',
    ]);
    $audioResp = $kernel->handle(new Request('GET', '/calls/' . $callId . '/audio', [], [], [], []));
    $t->assertSame(200, $audioResp->status());
    $t->assertSame('bytes', $audioResp->headers()['Accept-Ranges'] ?? '');

    $rangeResp = $kernel->handle(new Request('GET', '/calls/' . $callId . '/audio', [], [], [], ['HTTP_RANGE' => 'bytes=0-3']));
    $t->assertSame(206, $rangeResp->status());
    $t->assertSame('bytes 0-3/19', $rangeResp->headers()['Content-Range'] ?? '');

    // Expired Vozon signed URL auto-refreshes via getCall()
    $vozonRefresh = new FakeVozonClient();
    [$cRef] = makeTestContainer($root, $vozonRefresh);
    $_SESSION = [];
    $cRef->userRepo->create('admin2', 'admin2@test.local', 'Admin2', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $cRef->auth->attemptLogin('admin2', 'VeryStrongPass123!', '127.0.0.1');
    $hrRef = $cRef->deptRepo->findByName('HR Calling');
    $refCallId = $cRef->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_expired_1',
        'department_id' => (int) $hrRef['id'],
        'recording_url' => 'https://api.vozon.ai/api/public/recordings/old?expires=1000',
    ]);
    $vozonRefresh->detailCalls['vz_expired_1'] = [
        'id' => 'vz_expired_1',
        'recordingUrl' => 'https://cdn.vozon.ai/recordings/fresh.ogg',
        'transcript' => [['role' => 'assistant', 'message' => 'Hello candidate'], ['role' => 'user', 'message' => 'Yes interested']],
    ];
    $refKernel = new AppKernel($cRef);
    $refResp = $refKernel->handle(new Request('GET', '/calls/' . $refCallId . '/audio', [], [], [], []));
    $t->assertSame(200, $refResp->status());
    $updatedCall = $cRef->callRepo->findById($refCallId);
    $t->assertSame('https://cdn.vozon.ai/recordings/fresh.ogg', $updatedCall['recording_url']);
    $t->assertTrue(str_contains((string) $updatedCall['transcription'], 'Assistant: Hello candidate'));

    // Logout sets Clear-Site-Data
    $logoutResp = $kernel->handle(new Request('POST', '/logout', [], ['_csrf' => $csrf], [], []));
    $t->assertSame(302, $logoutResp->status());
    $t->assertSame('"cookies", "storage", "cache"', $logoutResp->headers()['Clear-Site-Data'] ?? '');
});

$t->run('All authenticated GET views render 200 OK with zero warnings and zero XSS leakage', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $uid = $c->userRepo->create('super', 'super@test.local', 'Super', 'VeryStrongPass123!', RbacPolicy::ROLE_SUPER_ADMIN, null);
    $c->auth->attemptLogin('super', 'VeryStrongPass123!', '127.0.0.1');

    // Seed sample lead, call, interview, campaign, audit log, api key
    $lead = $c->ingestionService->ingest([
        'name' => 'Test <script>alert(1)</script> Lead',
        'phone' => '9876501234',
        'source' => 'Work India Data',
        'department' => 'HR Calling',
        'city' => 'Mumbai',
        'email' => 'test@example.com',
    ], true, $uid, 'super', '127.0.0.1');
    $lid = (int) $lead['lead_id'];
    $hr = $c->deptRepo->findByName('HR Calling');
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_render_1',
        'lead_id' => $lid,
        'department_id' => (int) $hr['id'],
        'agent_id' => 'agent_hr_live',
        'agent_name' => 'HR-CBO Live',
        'from_number' => '+918071583001',
        'to_number' => '+919876501234',
        'direction' => 'outbound',
        'status' => 'completed',
        'duration_sec' => 35,
        'recording_url' => 'https://cdn.vozon.ai/audio/r1.mp3',
        'transcription' => "Agent: Hello\nUser: Hi",
    ]);
    $c->interviewRepo->ensureForLead($lid, 'Today Final Confirmed', 'Looks good');
    $c->campaignService->createCampaign([
        'department_id' => (int) $hr['id'],
        'name' => 'Render Test Campaign',
        'target_audience' => 'Engineers',
        'source_channel' => 'WorkIndia Data',
    ], [$lid], $uid, 'super', '127.0.0.1');
    $c->apiKeyRepo->create('Test Integration', (int) $hr['id'], 'Job FB Data', ['leads:ingest'], 60, $uid);

    $kernel = new AppKernel($c);
    $routes = [
        ['/', []],
        ['/performance', []],
        ['/departments', []],
        ['/workspace', ['group' => 'hr']],
        ['/department', ['name' => 'HR Calling']],
        ['/department-settings', []],
        ['/contacts', ['department' => 'HR Calling']],
        ['/contacts', ['department' => 'all']],
        ['/upload', []],
        ['/campaigns', []],
        ['/campaigns', ['department' => 'HR Calling']],
        ['/calls', []],
        ['/calls', ['department' => 'HR Calling']],
        ['/interviews', []],
        ['/users', []],
        ['/settings', []],
        ['/audit-logs', []],
    ];
    foreach ($routes as [$path, $q]) {
        $resp = $kernel->handle(new Request('GET', $path, $q, [], [], []));
        $t->assertSame(200, $resp->status(), "Route {$path} failed");
        $t->assertTrue(!str_contains($resp->body(), '<script>alert(1)</script>'), "Unescaped XSS in {$path}");
    }

    // CSV export formula safety check
    $csvLead = $c->ingestionService->ingest([
        'name' => '=CMD|calc',
        'phone' => '9876509999',
        'source' => 'Job FB Data',
        'department' => 'HR Calling',
    ], false);
    $t->assertTrue($csvLead['ok']);
    $csvResp = $kernel->handle(new Request('GET', '/contacts', ['department' => 'HR Calling', 'export' => 'filtered'], [], [], []));
    $t->assertSame(200, $csvResp->status());
    ob_start();
    $csvResp->send();
    $csvBody = (string) ob_get_clean();
    $t->assertTrue(str_contains($csvBody, "'=CMD|calc"), 'CSV export must neutralize Excel formula injection');

    // Public health & login check
    $c->auth->destroySession();
    $t->assertSame(200, $kernel->handle(new Request('GET', '/health', [], [], [], []))->status());
    $t->assertSame(200, $kernel->handle(new Request('GET', '/login', [], [], [], []))->status());
});

$t->run('MySQL and SQLite migration SQL files are well-formed and legacy snapshot migrates losslessly', function () use ($root, $t): void {
    $mysqlSql = file_get_contents($root . '/database/migrations/mysql/001_initial_schema.sql');
    $t->assertTrue(is_string($mysqlSql) && str_contains($mysqlSql, 'CREATE TABLE IF NOT EXISTS `outbound_call_jobs`'));
    $t->assertTrue(str_contains($mysqlSql, 'CREATE TABLE IF NOT EXISTS `call_logs`'));

    $freshDb = Database::connect(['driver' => 'sqlite', 'sqlite' => ['path' => ':memory:']]);
    $t->assertSame(false, $freshDb->hasTable('users'));
    $freshDb->migrate($root . '/database/migrations');
    $t->assertSame(true, $freshDb->hasTable('users'));

    $legacySnapshot = $root . '/storage/backups/app_database-legacy-snapshot.sqlite';
    if (is_file($legacySnapshot)) {
        $tmpTarget = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_mig_' . bin2hex(random_bytes(6)) . '.sqlite';
        $cmd = (PHP_OS_FAMILY === 'Windows' ? 'set APP_ENV=development&& set DB_DRIVER=sqlite&& set SQLITE_PATH=' . $tmpTarget . '&& ' : '')
            . 'php ' . escapeshellarg($root . '/bin/migrate_legacy.php') . ' ' . escapeshellarg($legacySnapshot);
        $migOut = (string) shell_exec($cmd);
        $t->assertTrue(str_contains($migOut, '"leads": 279'), 'Expected 279 migrated leads, got: ' . $migOut);
        $t->assertTrue(str_contains($migOut, '"calls": 249'), 'Expected 249 migrated calls');
        $t->assertTrue(str_contains($migOut, '"interviews": 101'), 'Expected 101 migrated interviews');
        $t->assertTrue(str_contains($migOut, '"campaigns": 5'), 'Expected 5 migrated campaigns');
        $t->assertTrue(str_contains($migOut, '"call_logs": 8'), 'Expected 8 migrated call logs');

        $verifyPdo = new PDO('sqlite:' . $tmpTarget);
        $workIndiaSpacing = (int) $verifyPdo->query("SELECT COUNT(*) FROM leads WHERE source = 'Work India Data'")->fetchColumn();
        $t->assertSame(0, $workIndiaSpacing, 'All Work India Data rows must be normalized to WorkIndia Data');
        $workIndiaNorm = (int) $verifyPdo->query("SELECT COUNT(*) FROM leads WHERE source = 'WorkIndia Data'")->fetchColumn();
        $t->assertSame(100, $workIndiaNorm);
        $verifyPdo = null;
        @unlink($tmpTarget);
    }
});

$t->run('CsvImportService imports valid rows, normalizes phones/sources, and skips bad rows', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $uid = $c->userRepo->create('imp', 'imp@test.local', 'Importer', 'VeryStrongPass123!', RbacPolicy::ROLE_MANAGER, null);
    $csvFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_csv_' . bin2hex(random_bytes(6)) . '.csv';
    file_put_contents($csvFile, "Name,Phone,Email,City,Source,Department\nAsha,9876512345,asha@example.com,Delhi,Work India Data,Parcel\nBadRow,123,bad,,Other Data,HR Calling\n");
    $res = $c->csvImportService->importUploadedFile([
        'name' => 'leads.csv',
        'tmp_name' => $csvFile,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($csvFile),
    ], 'Job FB Data', 'HR Calling', true, 5242880, $uid, 'imp', '127.0.0.1');
    @unlink($csvFile);
    $t->assertTrue($res['success'], json_encode($res));
    $t->assertSame(1, $res['imported'], json_encode($res));
    $t->assertSame(1, $res['skipped'], json_encode($res));
    $t->assertSame(1, $res['queued_calls'], json_encode($res));
    $savedLead = $c->leadRepo->findByPhoneAndOptionalDepartment('+919876512345');
    $t->assertTrue($savedLead !== null && $savedLead['source'] === 'WorkIndia Data', json_encode($savedLead));
});

$t->run('CallClassifier, VozonSyncService detail enrichment & Call views render structured transcripts and recordings cleanly', function () use ($root, $t): void {
    // 1. JSON array & wrapper transcript parsing + candidate utterance classification
    $jsonTurns = json_encode([
        ['role' => 'assistant', 'message' => 'Hello Priya, calling from HR team.'],
        ['role' => 'user', 'message' => 'Yes, I am interested in this job, schedule an interview.'],
    ]);
    $turns = CallClassifier::parseTurnsFromRaw($jsonTurns);
    $t->assertSame(2, count($turns));
    $t->assertSame('AI Voice Agent', $turns[0]['label']);
    $t->assertSame('Candidate', $turns[1]['label']);
    $t->assertSame('Interview Interested', CallClassifier::classify([
        'status' => 'completed',
        'durationSeconds' => 45,
        'transcript' => $jsonTurns,
    ]));

    $t->assertSame('https://cdn.vozon.ai/a.ogg', CallClassifier::extractRecordingUrl([
        'artifact' => ['recordingUrl' => 'https://cdn.vozon.ai/a.ogg'],
    ]));

    // 2. Sync enriches missing transcript/recording via getCall() when listCalls() omits them
    $vozon = new FakeVozonClient();
    $vozon->listedCalls = [
        [
            'id' => 'vz_real_sync_1',
            'agentId' => 'agent_hr_live',
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919876543210',
            'direction' => 'outbound',
            'status' => 'completed',
            'durationSeconds' => 52,
            'startedAt' => gmdate('c'),
        ],
    ];
    $vozon->detailCalls['vz_real_sync_1'] = [
        'id' => 'vz_real_sync_1',
        'agentId' => 'agent_hr_live',
        'callerNumber' => '+918071583001',
        'calledNumber' => '+919876543210',
        'direction' => 'outbound',
        'status' => 'completed',
        'durationSeconds' => 52,
        'recordingUrl' => 'https://api.vozon.ai/api/public/recordings/vz_real_sync_1?expires=9999999999',
        'transcription' => json_encode([
            ['speaker' => 'assistant', 'text' => 'Good morning! Are you looking for a role?'],
            ['speaker' => 'user', 'text' => 'Yes I am interested!'],
        ]),
        'metadata' => ['candidateName' => 'Priya Sharma'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $syncRes = $c->syncService->syncIncremental(false);
    $t->assertTrue($syncRes['success']);
    $t->assertSame(1, $syncRes['calls_synced']);

    $syncedCall = $c->callRepo->findByProviderCallId('vz_real_sync_1');
    $t->assertTrue($syncedCall !== null);
    $t->assertSame('https://api.vozon.ai/api/public/recordings/vz_real_sync_1?expires=9999999999', $syncedCall['recording_url']);
    $t->assertTrue(str_contains((string) $syncedCall['transcription'], 'Assistant: Good morning!'));

    // 3. Render /calls and /contacts views cleanly (speaker bubbles, no raw JSON dump)
    $_SESSION = [];
    $c->userRepo->create('ops', 'ops@test.local', 'Ops', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('ops', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $callsPage = $kernel->handle(new Request('GET', '/calls', [], [], [], []));
    $t->assertSame(200, $callsPage->status());
    $t->assertTrue(str_contains($callsPage->body(), 'AI Voice Agent'));
    $t->assertTrue(!str_contains($callsPage->body(), '{"speaker":'));

    $contactsPage = $kernel->handle(new Request('GET', '/contacts', ['department' => 'all'], [], [], []));
    $t->assertSame(200, $contactsPage->status());
    $t->assertTrue(str_contains($contactsPage->body(), 'Transcript &amp; Audio'));
});

$t->run('Single Vozon key routes HBO/HR and Parcel agents cleanly to their own departments & polls end-to-end', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_hbo_real', 'name' => 'HBO Recruiting Agent', 'status' => 'active'],
        ['id' => 'ag_parcel_real', 'name' => 'Parcel Delivery Support', 'status' => 'Live'],
    ];
    $vozon->listedCallsByAgent = [
        'ag_hbo_real' => [[
            'id' => 'call_hbo_1',
            'agentId' => 'ag_hbo_real',
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919900112233',
            'direction' => 'outbound',
            'status' => 'completed',
            'durationSeconds' => 30,
            'recordingUrl' => 'https://cdn.vozon.ai/hbo_1.mp3',
            'transcript' => [['role' => 'assistant', 'message' => 'HR role call'], ['role' => 'user', 'message' => 'Not interested']],
            'startedAt' => gmdate('c'),
        ]],
        'ag_parcel_real' => [[
            'id' => 'call_parcel_1',
            'agentId' => 'ag_parcel_real',
            'callerNumber' => '+918071583002',
            'calledNumber' => '+919900112233',
            'direction' => 'outbound',
            'status' => 'completed',
            'durationSeconds' => 25,
            'recordingUrl' => 'https://cdn.vozon.ai/parcel_1.mp3',
            'transcript' => [['role' => 'assistant', 'message' => 'Parcel delivery check'], ['role' => 'user', 'message' => 'Delivered']],
            'startedAt' => gmdate('c'),
        ]],
    ];

    [$c] = makeTestContainer($root, $vozon);
    $res = $c->syncService->syncIncremental();
    $t->assertTrue($res['success']);
    $t->assertSame(2, $res['calls_synced']);

    // Departments automatically bound to live HBO and Parcel agent IDs
    $hrDept = $c->deptRepo->findByName('HR Calling');
    $parcelDept = $c->deptRepo->findByName('Parcel');
    $t->assertSame('ag_hbo_real', $hrDept['vozon_agent_id']);
    $t->assertSame('ag_parcel_real', $parcelDept['vozon_agent_id']);

    // Same phone has isolated lead records in HR Calling and Parcel
    $hrLead = $c->leadRepo->findByPhoneInDepartments('+919900112233', [(int) $hrDept['id']]);
    $parcelLead = $c->leadRepo->findByPhoneInDepartments('+919900112233', [(int) $parcelDept['id']]);
    $t->assertTrue($hrLead !== null && $parcelLead !== null);
    $t->assertTrue((int) $hrLead['id'] !== (int) $parcelLead['id'], 'HR and Parcel leads must remain isolated');

    // End-to-end manual call + /calls/poll/{id}
    $_SESSION = [];
    $c->userRepo->create('caller1', 'caller1@test.local', 'Caller', 'VeryStrongPass123!', RbacPolicy::ROLE_MANAGER, null);
    $c->auth->attemptLogin('caller1', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $trig = $kernel->handle(new Request('POST', '/calls/trigger', [], ['_csrf' => $csrf, 'lead_id' => (string) $parcelLead['id']], [], []));
    $t->assertSame(200, $trig->status());
    $trigData = json_decode($trig->body(), true);
    $t->assertTrue(!empty($trigData['vozon_call_id']));

    $vozon->detailCalls[$trigData['vozon_call_id']] = [
        'id' => $trigData['vozon_call_id'],
        'agentId' => 'ag_parcel_real',
        'callerNumber' => '+918071583002',
        'calledNumber' => '+919900112233',
        'status' => 'completed',
        'durationSeconds' => 18,
        'recordingUrl' => 'https://cdn.vozon.ai/parcel_live.mp3',
        'transcript' => [['role' => 'assistant', 'message' => 'Your parcel arrived']],
    ];
    $poll = $kernel->handle(new Request('GET', '/calls/poll/' . $trigData['vozon_call_id'], [], [], [], []));
    $t->assertSame(200, $poll->status());
    $pollData = json_decode($poll->body(), true);
    $t->assertSame(true, $pollData['has_recording']);
    $t->assertSame(true, $pollData['is_terminal']);
    $t->assertSame('Your parcel arrived', $pollData['transcript_turns'][0]['text']);
});

$t->run('Campaign launch and resume dispatch initial batch immediately without waiting for worker tick', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('instant_mgr', 'instant_mgr@test.local', 'Instant Manager', 'VeryStrongPass123!', RbacPolicy::ROLE_MANAGER, null);
    $c->auth->attemptLogin('instant_mgr', 'VeryStrongPass123!', '127.0.0.1');

    $dept = $c->deptRepo->findByName('HR Calling');
    $c->db->pdo()->prepare("UPDATE `departments` SET `calling_start` = '00:00', `calling_end` = '23:59' WHERE `id` = ?")
        ->execute([(int) $dept['id']]);

    $leadIds = [];
    foreach (['9811100001', '9811100002', '9811100003'] as $idx => $phone) {
        $leadIds[] = (int) $c->ingestionService->ingest([
            'name' => 'Instant Lead ' . ($idx + 1),
            'phone' => $phone,
            'source' => 'Job FB Data',
            'department' => 'HR Calling',
        ], false)['lead_id'];
    }

    $created = $c->campaignService->createCampaign([
        'department_id' => (int) $dept['id'],
        'name' => 'Instant Launch Campaign',
        'target_audience' => 'Candidates',
        'source_channel' => 'Job FB Data',
        'concurrency' => 2,
    ], $leadIds, $uid, 'instant_mgr', '127.0.0.1');
    $t->assertTrue($created['ok'], $created['error'] ?? 'Campaign creation failed');
    $campaignId = (int) $created['campaign_id'];

    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $launchRes = $kernel->handle(new Request('POST', '/campaigns/launch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'campaign_id' => (string) $campaignId,
        'launch_agent_id' => 'agent_hr_live',
    ], [], []));
    $t->assertSame(302, $launchRes->status());
    $t->assertSame(2, $vozon->outboundCalls, 'Launch should immediately dial up to campaign concurrency');

    $queuedRemaining = (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE campaign_id = {$campaignId} AND status = 'queued'")->fetchColumn();
    $t->assertSame(1, $queuedRemaining, 'Remaining lead should stay queued for worker');

    // Pause then resume should immediately dispatch the remaining queued lead
    $pauseRes = $kernel->handle(new Request('POST', '/campaigns/toggle', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'campaign_id' => (string) $campaignId,
    ], [], []));
    $t->assertSame(302, $pauseRes->status());

    $resumeRes = $kernel->handle(new Request('POST', '/campaigns/toggle', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'campaign_id' => (string) $campaignId,
    ], [], []));
    $t->assertSame(302, $resumeRes->status());
    $t->assertSame(3, $vozon->outboundCalls, 'Resume should immediately dispatch remaining queued lead');
});

$t->run('Request strips subdirectory/public/index.php base paths, returns JSON 404 for API callers, and accepts Bearer worker token', function () use ($root, $t): void {
    $origServer = $_SERVER;
    try {
        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/sample-php-app/api/v1/leads',
            'SCRIPT_NAME' => '/sample-php-app/public/index.php',
            'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer test-key-123',
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => '*/*',
        ];
        $req1 = Request::fromGlobals();
        $t->assertSame('/api/v1/leads', $req1->path(), 'Subdirectory prefix should be stripped');
        $t->assertSame('Bearer test-key-123', $req1->header('Authorization'), 'REDIRECT_HTTP_AUTHORIZATION should be readable');
        $t->assertTrue($req1->wantsJson(), 'API request should want JSON');

        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/public/health',
            'SCRIPT_NAME' => '/index.php',
        ];
        $req2 = Request::fromGlobals();
        $t->assertSame('/health', $req2->path(), 'Leading /public prefix should be stripped');

        $_SERVER = [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/index.php/api/v1/worker/dispatch',
            'SCRIPT_NAME' => '/index.php',
        ];
        $req3 = Request::fromGlobals();
        $t->assertSame('/api/v1/worker/dispatch', $req3->path(), 'Leading /index.php prefix should be stripped');
    } finally {
        $_SERVER = $origServer;
    }

    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $c->appConfig = new Config([
        'name' => 'LeadOps Test',
        'env' => 'testing',
        'debug' => false,
        'timezone' => 'Asia/Kolkata',
        'worker' => ['token' => 'secret-worker-token', 'batch_size' => 10, 'lease_seconds' => 120],
        'vozon' => ['base_url' => 'https://api.vozon.ai/api/v1', 'api_key' => 'test', 'default_agent_id' => 'agent_1', 'webhook_secret' => 'whsec', 'allowed_media_hosts' => ['api.vozon.ai']],
        'crm' => ['result_webhook_url' => '', 'result_webhook_secret' => ''],
    ]);
    $kernel = new AppKernel($c);

    // Postman-style unknown endpoint with Accept: */* and Content-Type: application/json should return JSON 404, not HTML
    $notFoundRes = $kernel->handle(new Request('POST', '/unknown-api-route', [], [], [], [
        'HTTP_ACCEPT' => '*/*',
        'CONTENT_TYPE' => 'application/json',
    ], '{}'));
    $t->assertSame(404, $notFoundRes->status());
    $notFoundJson = json_decode($notFoundRes->body(), true);
    $t->assertTrue(is_array($notFoundJson) && ($notFoundJson['success'] ?? true) === false, 'Postman unknown route with JSON Content-Type should get JSON 404');

    // Worker dispatch with Authorization: Bearer <worker_token> (as in Postman collection)
    $workerRes = $kernel->handle(new Request('POST', '/api/v1/worker/dispatch', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer secret-worker-token',
        'HTTP_ACCEPT' => '*/*',
    ]));
    $t->assertSame(200, $workerRes->status(), 'Worker endpoint should accept Authorization: Bearer token');
    $workerJson = json_decode($workerRes->body(), true);
    $t->assertTrue(is_array($workerJson) && ($workerJson['success'] ?? false) === true);
});

echo PHP_EOL . "Summary: {$t->passed} passed, {$t->failed} failed." . PHP_EOL;
exit($t->failed > 0 ? 1 : 0);
