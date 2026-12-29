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
    public string $nextError = '';
    /** @var list<array<string, mixed>> */
    public array $agents = [
        ['id' => 'agent_hr_live', 'name' => 'HR-CBO Live', 'status' => 'Live', 'phone' => '+918071583001'],
        ['id' => 'agent_draft', 'name' => 'Draft Agent', 'status' => 'Draft', 'phone' => ''],
    ];
    /** @var list<array<string, mixed>> */
    public array $phoneNumbers = [
        ['id' => 'pn_shared_1', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'agent_hr_live', 'agent_name' => 'HR-CBO Live', 'status' => 'Ready'],
    ];

    public function isConfigured(): bool { return true; }

    public function listAgents(bool $bypassCache = false): array
    {
        $this->agentCalls++;
        return ['success' => true, 'agents' => $this->agents, 'error' => '', 'http_code' => 200];
    }

    public function cachedPhoneNumbersResult(): array
    {
        return ['success' => true, 'numbers' => $this->phoneNumbers, 'error' => '', 'http_code' => 200];
    }

    /** @return array{id: string, number: string} */
    public function resolveOutboundPhoneNumber(string $agentId = ''): array
    {
        if ($this->phoneNumbers === []) {
            return ['id' => '', 'number' => ''];
        }
        if ($agentId !== '') {
            foreach ($this->phoneNumbers as $num) {
                if ((string) ($num['agent_id'] ?? '') === $agentId) {
                    return ['id' => (string) $num['id'], 'number' => (string) $num['number']];
                }
            }
            return ['id' => '', 'number' => ''];
        }
        return ['id' => (string) $this->phoneNumbers[0]['id'], 'number' => (string) $this->phoneNumbers[0]['number']];
    }

    public function triggerOutboundCall(string $agentId, string $phoneE164, array $metadata = [], string $idempotencyKey = '', string $phoneNumberId = ''): array
    {
        $this->outboundCalls++;
        $this->outboundRequests[] = ['agent_id' => $agentId, 'phone' => $phoneE164, 'metadata' => $metadata, 'phone_number_id' => $phoneNumberId, 'idempotency_key' => $idempotencyKey];
        if ($this->failNextOutbound) {
            return [
                'success' => false,
                'uncertain_timeout' => $this->nextTimeout,
                'http_code' => $this->nextHttpCode,
                'call_id' => '',
                'data' => [],
                'error' => $this->nextTimeout
                    ? 'Operation timed out'
                    : ($this->nextError !== '' ? $this->nextError : ('Upstream error ' . $this->nextHttpCode)),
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

    /** @var list<array<string, mixed>> */
    public array $createdCampaigns = [];
    /** @var list<array{campaign_id: string, leads: list<array<string, mixed>>}> */
    public array $campaignLeadsUploads = [];
    /** @var list<array{campaign_id: string, concurrency: int, options: array<string, mixed>}> */
    public array $campaignLaunches = [];

    public function createCampaign(string $name, string $agentId, array $options = []): array
    {
        $cid = 'vz_camp_' . (count($this->createdCampaigns) + 1);
        $this->createdCampaigns[] = ['id' => $cid, 'name' => $name, 'agentId' => $agentId, 'options' => $options];
        return ['success' => true, 'http_code' => 201, 'campaign_id' => $cid, 'data' => ['id' => $cid, 'name' => $name], 'error' => ''];
    }

    public function addCampaignLeads(string $campaignId, array $leads): array
    {
        $this->campaignLeadsUploads[] = ['campaign_id' => $campaignId, 'leads' => $leads];
        return ['success' => true, 'http_code' => 200, 'data' => ['added' => count($leads)], 'error' => ''];
    }

    public function launchCampaign(string $campaignId, int $concurrency = 3, array $options = []): array
    {
        $this->campaignLaunches[] = ['campaign_id' => $campaignId, 'concurrency' => $concurrency, 'options' => $options];
        return ['success' => true, 'http_code' => 200, 'data' => ['status' => 'running'], 'error' => ''];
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
    $c->dispatchService->configurePacing(0, null, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leadops_test_pace_' . bin2hex(random_bytes(6)) . '.json');
    $c->deptRepo->seedDefaults('agent_hr_live');
    // Set wide calling window for deterministic dispatch tests
    $hr = $c->deptRepo->findByName('HR Calling');
    if ($hr !== null) {
        $c->deptRepo->updateSettings((int) $hr['id'], '00:00', '23:59', 'agent_hr_live', true);
    }
    return [$c, $fakeVozon];
}

$t = new TestRunner();

$t->run('OpenAI transcript analysis stores a structured outcome and does not reprocess unchanged calls', function () use ($t, $root): void {
    [$c] = makeTestContainer($root);
    $callId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'analysis_test_call',
        'agent_id' => 'agent_hr_live',
        'status' => 'completed',
        'transcription' => 'Candidate: I am interested and available for an interview tomorrow.',
        'analysis_json' => '{}',
        'started_at' => Clock::utcNow(),
    ]);
    $requestCount = 0;
    $fakeResponse = static function (array $body) use (&$requestCount): array {
        $requestCount++;
        if (($body['store'] ?? true) !== false || ($body['text']['format']['type'] ?? '') !== 'json_schema') {
            throw new RuntimeException('Structured, non-stored response required');
        }
        return [
            'status' => 'completed',
            'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
                'summary' => 'Candidate is interested and available tomorrow.',
                'interest' => 'interested',
                'interview_ready' => 'yes',
                'reason' => 'Candidate explicitly confirmed availability.',
            ])]]]],
        ];
    };
    $service = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', $fakeResponse);
    $t->assertSame(1, $service->processPending());
    $call = $c->callRepo->findById($callId);
    $analysis = json_decode((string) $call['analysis_json'], true);
    $t->assertSame('done', $call['ai_analysis_status']);
    $t->assertSame('Interview Interested', $analysis['openai']['outcome']);
    $t->assertSame('yes', $analysis['openai']['interview_ready']);
    $t->assertSame(0, $service->processPending());
    $t->assertSame(1, $requestCount);
});

$t->run('HR call analysis routes a real candidate and interview metrics count saved calls and explicit confirmations', function () use ($t, $root): void {
    [$c] = makeTestContainer($root);
    $hr = $c->deptRepo->findByName('HR Calling');
    $leadId = (int) $c->ingestionService->ingest(['name' => 'Candidate', 'phone' => '9812345678', 'source' => 'Job FB Data', 'department' => 'HR Calling'], false)['lead_id'];
    $pdo = $c->db->pdo();
    $pdo->prepare('UPDATE leads SET vozon_call_id = ? WHERE id = ?')->execute(['hr_ai_interested', $leadId]);
    $callId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hr_ai_interested', 'lead_id' => $leadId, 'department_id' => (int) $hr['id'],
        'agent_id' => 'agent_hr_live', 'status' => 'completed',
        'transcription' => 'Candidate: I want an interview tomorrow.', 'started_at' => Clock::utcNow(),
    ]);
    $pdo->prepare("INSERT INTO call_logs (lead_id, call_id, provider_call_id, status_assigned, called_at) VALUES (?, ?, ?, 'Call Received', ?)")
        ->execute([$leadId, $callId, 'hr_ai_interested', Clock::utcNow()]);
    $service = new \LeadOps\Services\OpenAiCallAnalysisService($pdo, $c->logger, 'test-key', 'gpt-4.1-mini', static function (): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Candidate requested an interview.', 'interest' => 'interested', 'interview_ready' => 'yes', 'reason' => 'Explicit request.',
        ])]]]]];
    }, $c->interviewRepo);
    $t->assertSame(1, $service->processPending());
    $t->assertSame('HR Interview', $c->leadRepo->findById($leadId)['department_name']);
    $row = $pdo->query('SELECT * FROM interviews WHERE lead_id = ' . $leadId)->fetch();
    $t->assertSame('Pending Scheduling', $row['stage']);
    $t->assertSame(null, $row['scheduled_date']);
    $t->assertSame(0, $c->interviewRepo->summaryCounts()['Today Total']);
    $funnel = $c->interviewRepo->hrCallingFunnel();
    $t->assertSame(1, $funnel['attempts']);
    $t->assertSame(1, $funnel['connected']);
    $t->assertSame(1, $funnel['interested_calls']);
    $t->assertSame(1, $funnel['interested_candidates']);
    $t->assertSame(1, $funnel['routed_candidates']);
    $t->assertSame(0, $funnel['confirmed_candidates']);
    $c->interviewRepo->updateInterview((int) $row['id'], 'Today Final Confirmed', Clock::istTodayDate(), '15:00', 'Confirmed by HR');
    $t->assertSame(1, $c->interviewRepo->summaryCounts()['Today Final Confirmed']);
    $t->assertSame(1, $c->interviewRepo->hrCallingFunnel()['confirmed_candidates']);
});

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
    $t->assertSame('Referral', SourceCatalog::normalize('Referral'));
    $t->assertSame('Job Hai', SourceCatalog::normalize('Job Hai / Portal'));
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
    $t->assertSame('Not Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 37,
        'structuredOutput' => ['outcome' => 'not_interested'],
    ]));
    $t->assertSame('Wrong Number', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 22,
        'transcript' => "Assistant: नमस्ते।\nUser: रॉन्ग नंबर है मैम।",
    ]));
    $t->assertSame('Not Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 37,
        'transcript' => "Assistant: नमस्ते।\nUser: मेरे को कोई जॉब में इंटरेस्ट ही नहीं है।",
    ]));
    $t->assertSame('Not Received', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 11,
        'transcript' => 'User: You are being forwarded to voicemail. The person you are trying to reach is not available.',
    ]));
    $t->assertSame('Not Received', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 8,
        'transcript' => 'Assistant: नमस्ते, Computer Bazar Online से।',
    ]));
    $t->assertSame('Interview Interested', CallClassifier::classify([
        'status' => 'completed', 'durationSeconds' => 128,
        'transcript' => "Assistant: नमस्ते।\nUser: मेरे को जॉब के लिए अप्लाई करना है।\nUser: हां जी, आ जाऊंगा।\nAssistant: मैंने आपकी इंटरव्यू रिक्वेस्ट नोट कर ली है।",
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
    $t->assertSame('', CallClassifier::validContactName('Customer'));
    $t->assertSame('', CallClassifier::validContactName('Customer 12'));
    $t->assertSame('Sumit Sharma', CallClassifier::transcriptContactName("Assistant: This is Priya from HR.\nUser: My name is Sumit Sharma and I can interview tomorrow."));
    $t->assertSame('', CallClassifier::transcriptContactName("Assistant: My name is Priya from HR.\nUser: Yes, I am interested."));
    $t->assertSame('', CallClassifier::transcriptContactName('User: This is a scam.'));
    $t->assertSame('Asha Verma', CallClassifier::transcriptContactName("Assistant: What is your name?\nCustomer: Asha Verma."));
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
    $vozon->phoneNumbers = [['id' => 'pn_general', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'agent_other_department', 'agent_name' => 'General Support Agent', 'status' => 'Ready']];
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

$t->run('Campaign wizard creates and launches in one step with the department agent', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('wizard_admin', 'wizard_admin@test.local', 'Wizard Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('wizard_admin', 'VeryStrongPass123!', '127.0.0.1');
    $dept = $c->deptRepo->findByName('HR Calling');
    $c->deptRepo->updateSettings((int) $dept['id'], '00:00', '23:59', 'agent_hr_live', true);
    $leadId = (int) $c->ingestionService->ingest([
        'name' => 'Wizard Candidate', 'phone' => '9812345799',
        'source' => 'Job FB Data', 'department' => 'HR Calling',
    ], false)['lead_id'];
    $req = new Request('POST', '/campaigns/create', [], [
        'department' => 'HR Calling', 'source_selection' => 'source',
        'data_type' => 'All Department Contacts', 'name' => 'Wizard One Step Campaign',
        'target_audience' => 'All HR contacts', 'campaign_action' => 'launch',
    ], [], ['REMOTE_ADDR' => '127.0.0.1']);
    $response = (new \LeadOps\Http\Controllers\CampaignController($c))->create($req);
    $t->assertSame(302, $response->status());
    $campaign = $c->campaignRepo->listAll((int) $dept['id'], 'all', 'Wizard One Step Campaign')[0] ?? null;
    $t->assertTrue($campaign !== null, 'Wizard should create the campaign');
    $t->assertSame('active', $campaign['status']);
    $t->assertSame('agent_hr_live', $campaign['vozon_agent_id']);
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM campaign_contacts WHERE campaign_id = ' . (int) $campaign['id'] . ' AND lead_id = ' . $leadId)->fetchColumn());
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE campaign_id = ' . (int) $campaign['id'])->fetchColumn());
    $t->assertSame(1, (int) $campaign['pending_count'], 'Provider acceptance must remain pending until the call finishes');
    $c->db->pdo()->prepare("UPDATE campaign_contacts SET status='completed' WHERE campaign_id=?")->execute([(int) $campaign['id']]);
    $c->campaignRepo->refreshAggregates((int) $campaign['id']);
    $finished = $c->campaignRepo->findById((int) $campaign['id']);
    $t->assertSame('completed', $finished['status']);
    $t->assertSame(0, (int) $finished['pending_count']);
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
        ['/interviews/live-status', []],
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
    file_put_contents($csvFile, "Name,Phone,Email,City,Source,Department,order_id,tracking_number\nAsha,9876512345,asha@example.com,Delhi,Work India Data,Parcel,CSV-ORD-1,CSV-AWB-1\nBadRow,123,bad,,Other Data,HR Calling,,\n");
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

    $blankCsv = tempnam(sys_get_temp_dir(), 'lo_blank_') . '.csv';
    file_put_contents($blankCsv, "Name,phone_number,\n,,\n,,\n");
    $blankResult = $c->csvImportService->importUploadedFile([
        'name' => 'blank.csv', 'tmp_name' => $blankCsv, 'error' => UPLOAD_ERR_OK, 'size' => filesize($blankCsv),
    ], 'Other Data', 'HR Calling', false, 5242880, $uid, 'imp', '127.0.0.1');
    @unlink($blankCsv);
    $t->assertTrue(!$blankResult['success'] && str_contains($blankResult['error'], 'no non-empty contacts'));

    $eightCsv = tempnam(sys_get_temp_dir(), 'lo_eight_') . '.csv';
    $eightRows = ["Name,phone_number,"];
    for ($i = 0; $i < 8; $i++) {
        $eightRows[] = 'Candidate ' . ($i + 1) . ',9198100991' . sprintf('%02d', $i) . ',';
    }
    file_put_contents($eightCsv, implode("\n", $eightRows) . "\n");
    $eightResult = $c->csvImportService->importUploadedFile([
        'name' => 'eight.csv', 'tmp_name' => $eightCsv, 'error' => UPLOAD_ERR_OK, 'size' => filesize($eightCsv),
    ], 'Other Data', 'HR Calling', false, 5242880, $uid, 'imp', '127.0.0.1', true, true);
    @unlink($eightCsv);
    $t->assertSame(8, $eightResult['imported']);
    $hrDept = $c->deptRepo->findByName('HR Calling');

    $parcelSamePhone = $c->ingestionService->ingest([
        'name' => 'Parcel Contact', 'phone' => '9810099211', 'department' => 'Parcel', 'source' => 'Other Data',
    ], false, $uid, 'imp', '127.0.0.1');
    $t->assertTrue($parcelSamePhone['ok']);
    $crossDeptCsv = tempnam(sys_get_temp_dir(), 'lo_cross_') . '.csv';
    file_put_contents($crossDeptCsv, "Name,phone_number\nHR Contact,919810099211\n");
    $crossDeptResult = $c->csvImportService->importUploadedFile([
        'name' => 'cross.csv', 'tmp_name' => $crossDeptCsv, 'error' => UPLOAD_ERR_OK, 'size' => filesize($crossDeptCsv),
    ], 'Other Data', 'HR Calling', false, 5242880, $uid, 'imp', '127.0.0.1', true, true);
    @unlink($crossDeptCsv);
    $t->assertSame(1, $crossDeptResult['imported'], 'Phone in another department must not consume this HR import');
    $t->assertTrue((int) $crossDeptResult['lead_ids'][0] !== (int) $parcelSamePhone['lead_id']);
    $t->assertSame((int) $hrDept['id'], (int) $c->leadRepo->findById((int) $crossDeptResult['lead_ids'][0])['department_id']);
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
            ['speaker' => 'user', 'text' => 'My name is Priya Sharma and yes I am interested!'],
        ]),
        'metadata' => ['candidateName' => 'Customer'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $customerLead = $c->ingestionService->ingest([
        'name' => 'Customer', 'phone' => '9876543210', 'department' => 'HR Calling', 'source' => 'Other Data',
    ], false);
    $t->assertTrue($customerLead['ok']);
    $syncRes = $c->syncService->syncIncremental(false);
    $t->assertTrue($syncRes['success']);
    $t->assertSame(1, $syncRes['calls_synced']);

    $syncedCall = $c->callRepo->findByProviderCallId('vz_real_sync_1');
    $t->assertTrue($syncedCall !== null);
    $t->assertSame('https://api.vozon.ai/api/public/recordings/vz_real_sync_1?expires=9999999999', $syncedCall['recording_url']);
    $t->assertTrue(str_contains((string) $syncedCall['transcription'], 'Assistant: Good morning!'));
    $t->assertSame('Priya Sharma', $c->leadRepo->findById((int) $customerLead['lead_id'])['name'], 'Sync should replace only generic Customer with candidate name from transcript');

    // 3. Render /calls and /contacts views cleanly (speaker bubbles, no raw JSON dump)
    $_SESSION = [];
    $c->userRepo->create('ops', 'ops@test.local', 'Ops', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('ops', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $callsPage = $kernel->handle(new Request('GET', '/calls', [], [], [], []));
    $t->assertSame(200, $callsPage->status());
    $t->assertTrue(str_contains($callsPage->body(), 'AI Voice Agent'));
    $t->assertTrue(!str_contains($callsPage->body(), '{"speaker":'));

    $c->db->pdo()->prepare('UPDATE `leads` SET `name` = ? WHERE `id` = ?')->execute(['Customer', (int) $customerLead['lead_id']]);
    $hrPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $hrPage->status());
    $t->assertTrue(str_contains($hrPage->body(), 'Priya Sharma'), 'Existing Customer call cards should show transcript name immediately');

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
    $vozon->phoneNumbers = [
        ['id' => 'pn_hbo', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'ag_hbo_real', 'agent_name' => 'HBO Recruiting Agent', 'status' => 'Ready'],
        ['id' => 'pn_parcel', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'ag_parcel_real', 'agent_name' => 'Parcel Delivery Support', 'status' => 'Ready'],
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

    // Provider-only history has no order context; CRM must supply it before a new parcel notification.
    $c->db->pdo()->prepare('UPDATE leads SET custom_fields_json=? WHERE id=?')->execute([json_encode(['order_id' => 'POLL-ORDER-1', 'tracking_number' => 'POLL-AWB-1', 'workflow_stage' => 'On the Way']), $parcelLead['id']]);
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
    $t->assertSame(1, $vozon->outboundCalls, 'Launch should serialize 1 active call per Vozon agent');

    $queuedRemaining = (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE campaign_id = {$campaignId} AND status = 'queued'")->fetchColumn();
    $t->assertSame(2, $queuedRemaining, 'Remaining leads stay queued until active call finishes');

    // Finish active call #1 so next resume dispatches #2
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE status = 'queued'");
    $c->jobRepo->releaseConcurrencyWaitingJobs((int) $dept['id']);

    // Pause then resume should immediately dispatch the next queued lead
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
    $t->assertSame(2, $vozon->outboundCalls, 'Resume should dispatch next queued lead once active call finishes');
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

$t->run('Performance counts actual calls by source and rejects stale lead IDs on Vozon sync', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $wrongLead = (int) $c->ingestionService->ingest([
        'name' => 'Sumit', 'phone' => '9810011111', 'source' => 'WorkIndia Data', 'department' => 'HR Calling',
    ], false)['lead_id'];
    $realLead = (int) $c->ingestionService->ingest([
        'name' => 'Actual Contact', 'phone' => '9810022222', 'source' => 'Referral', 'department' => 'HR Calling',
    ], false)['lead_id'];
    $vozon->listedCallsByAgent['agent_hr_live'] = [[
        'id' => 'stale_lead_metadata_call', 'agentId' => 'agent_hr_live',
        'callerNumber' => '+918071583001', 'calledNumber' => '+919810022222',
        'direction' => 'outbound', 'status' => 'completed', 'durationSeconds' => 20,
        'recordingUrl' => 'https://cdn.vozon.ai/stale.mp3',
        'transcript' => [['role' => 'assistant', 'message' => 'Hello']],
        'metadata' => ['leadId' => $wrongLead], 'startedAt' => gmdate('c'),
    ]];
    $t->assertTrue($c->syncService->syncIncremental(false)['success']);
    $synced = $c->callRepo->findByProviderCallId('stale_lead_metadata_call');
    $t->assertSame($realLead, (int) $synced['lead_id'], 'Call must link by actual dialed number');
    $t->assertSame('Pending Call', $c->leadRepo->findById($wrongLead)['call_status'], 'Wrong lead must not receive call outcome');

    $report = $c->analyticsService->performanceReport('all');
    $hr = array_values(array_filter($report['departments'], static fn (array $d): bool => $d['name'] === 'HR Calling'))[0];
    $t->assertSame(2, $hr['leads']);
    $t->assertSame(1, $hr['calls']);
    $t->assertSame(1, $hr['sources']['Referral']['calls']);
    $t->assertSame(0, $hr['sources']['WorkIndia Data']['calls']);
});

$t->run('HR Calling date and outcome filters keep cards, call list, calendar, and performance in sync', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('filter_admin', 'filters@test.local', 'Filter Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('filter_admin', 'VeryStrongPass123!', '127.0.0.1');
    $deptId = (int) $c->deptRepo->findByName('HR Calling')['id'];
    $today = Clock::istTodayDate();
    $yesterday = (new DateTimeImmutable('-1 day', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $todayUtc = Clock::istDateTimeToUtc($today . ' 10:00:00');
    $yesterdayUtc = Clock::istDateTimeToUtc($yesterday . ' 10:00:00');
    $firstLead = (int) $c->ingestionService->ingest(['name' => 'Today Interested', 'phone' => '9811111111', 'source' => 'Job FB Data', 'department' => 'HR Calling'], false)['lead_id'];
    $secondLead = (int) $c->ingestionService->ingest(['name' => 'Today No Answer', 'phone' => '9811111112', 'source' => 'WorkIndia Data', 'department' => 'HR Calling'], false)['lead_id'];
    foreach ([
        ['today_interested', $firstLead, '+919811111111', 'completed', $todayUtc, 'Interview Interested'],
        ['today_no_answer', $secondLead, '+919811111112', 'failed', $todayUtc, 'Not Received'],
        ['yesterday_failed', $firstLead, '+919811111111', 'failed', $yesterdayUtc, 'Call Failed'],
    ] as [$providerId, $leadId, $phone, $status, $startedAt, $outcome]) {
        $callId = $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => $providerId, 'lead_id' => $leadId, 'department_id' => $deptId,
            'agent_id' => 'agent_hr_live', 'to_number' => $phone, 'direction' => 'outbound',
            'status' => $status, 'started_at' => $startedAt,
        ]);
        $c->db->pdo()->prepare('INSERT INTO call_logs (lead_id, call_id, provider_call_id, status_assigned, called_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$leadId, $callId, $providerId, $outcome, $startedAt]);
    }

    $todayFilters = ['agent_id' => 'agent_hr_live', 'date_preset' => 'today'];
    $todaySummary = $c->callRepo->outcomeSummary(null, 'agent_hr_live', $todayFilters);
    $t->assertSame(2, $todaySummary['total']);
    $t->assertSame(0, $todaySummary['Call Received'], 'Interested outcome is counted in its own exclusive bucket');
    $t->assertSame(1, $todaySummary['Not Received'], 'No answer outcome bucket');
    $t->assertSame(1, $todaySummary['Interview Interested'], 'Interested outcome bucket');
    $t->assertSame(0, $todaySummary['Call Failed']);
    $t->assertSame($todaySummary['total'], $todaySummary['Pending Call'] + $todaySummary['Call Received'] + $todaySummary['Call Failed'] + $todaySummary['Not Received'] + $todaySummary['Interview Interested'] + $todaySummary['Not Interested'] + $todaySummary['Wrong Number'], 'Call outcome buckets must account for every attempt exactly once');
    $t->assertSame(1, $c->callRepo->countRecentWithLeads(null, $todayFilters + ['outcome_stage' => 'Not Received']), 'Not Received attempt filter');
    $t->assertSame(1, $c->callRepo->countRecentWithLeads(null, $todayFilters + ['source' => 'Job FB Data']), 'Source scoped attempt filter');
    $t->assertSame(1, $c->callRepo->countRecentWithLeads(null, $todayFilters + ['q' => 'Today Interested']), 'Search scoped attempt filter');
    $ledgerFilter = $c->callRepo->listFiltered(['department_id' => $deptId, 'date_preset' => 'today', 'source' => 'Job FB Data', 'outcome_stage' => 'Interview Interested']);
    $t->assertSame(1, $ledgerFilter['total'], 'Call ledger must honor date, source, and exclusive outcome filters together');
    $t->assertSame('today_interested', $ledgerFilter['rows'][0]['provider_call_id']);
    $t->assertSame(2, $c->callRepo->dailyCountsForMonth(null, 'agent_hr_live', substr($today, 0, 7))[$today]);
    $t->assertSame($todayUtc, $c->callRepo->latestStartedAt(null, 'agent_hr_live'));

    $kernel = new AppKernel($c);
    $todayPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today'], [], [], []));
    $t->assertSame(200, $todayPage->status());
    $t->assertTrue(str_contains($todayPage->body(), 'Today (IST)') && str_contains($todayPage->body(), '2 calls'), 'Today filter pill must label its count as calls');
    $t->assertTrue(str_contains($todayPage->body(), 'hr-report-grid'), 'Unified HR colored report grid must render');
    $t->assertTrue(str_contains($todayPage->body(), 'Call Not Received / Failed') && str_contains($todayPage->body(), 'Not+Received+%2F+Call+Failed'), 'Missed card must keep its original candidate filter');
    $t->assertTrue((bool) preg_match('/<div class="hr-report-label[^\"]*">Today Total Calls<\/div>\s*<div class="hr-report-value">2<\/div>/s', $todayPage->body()), 'Today total card must show saved call attempts');
    $t->assertTrue(str_contains($todayPage->body(), '2 calls = 1 received + 1 not received'), 'Today calls must equal received plus not received');
    $t->assertTrue(str_contains($todayPage->body(), '1 received = 1 interested + 0 not interested + 0 unclear'), 'Received calls must equal the three answered outcomes');
    $allTimePage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertTrue((bool) preg_match('/<div class="hr-report-label[^\"]*">Total Calls<\/div>\s*<div class="hr-report-value">3<\/div>/s', $allTimePage->body()), 'Repeat attempts must raise the call total');
    $t->assertTrue(str_contains($allTimePage->body(), '2 matching candidate(s)') && str_contains($allTimePage->body(), '3 calls = 1 received + 2 not received'), 'Repeat attempts must be counted while candidate filters remain unchanged');
    $t->assertTrue((bool) preg_match('/<div class="hr-report-label[^\"]*">Call Received<\/div>\s*<div class="hr-report-value">1<\/div>.*?<div class="hr-report-label[^\"]*">Call Not Received \/ Failed<\/div>\s*<div class="hr-report-value">2<\/div>/s', $allTimePage->body()), 'Received and not received card totals must equal all saved attempts');
    $t->assertTrue(str_contains($allTimePage->body(), 'data-auto-refresh="0"') && str_contains($allTimePage->body(), 'id="refreshHrActivity"'), 'HR Calling shows a manual refresh control for new live data');
    $t->assertTrue(!str_contains($todayPage->body(), 'aria-label="Stage filters"'), 'HR Calling should not duplicate status filters above the cards');
    $t->assertTrue(str_contains($todayPage->body(), 'yesterday_failed'), 'Candidate history must retain older calls while latest activity matches today');
    $candidateScope = ['hr_calling_activity' => $deptId, 'date_preset' => 'today'];
    $candidateSummary = $c->leadRepo->hrActivitySummary($candidateScope);
    $t->assertSame(2, $candidateSummary['total']);
    $t->assertSame(1, $c->leadRepo->countForFilter($candidateScope + ['stage' => 'Answered']), 'Candidate answered stage count');
    foreach (['Interview Interested' => 1, 'Not Received' => 1, 'Call Failed' => 0, 'Call Received' => 0, 'Not Interested' => 0, 'Wrong Number' => 0] as $stage => $expected) {
        $t->assertSame($expected, $c->leadRepo->countForFilter($candidateScope + ['stage' => $stage]), 'HR card filter must match ' . $stage);
    }
    $missedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'stage' => 'Not Received / Call Failed'], [], [], []));
    $t->assertTrue(str_contains($missedPage->body(), '1 matching candidate(s)') && str_contains($missedPage->body(), 'today_no_answer'));
    $t->assertTrue(!str_contains($missedPage->body(), 'today_interested'), 'Combined missed/failed card must exclude interested candidates');
    $answeredPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'stage' => 'Answered'], [], [], []));
    $t->assertTrue(str_contains($answeredPage->body(), '1 matching candidate(s)') && str_contains($answeredPage->body(), 'today_interested'));
    $t->assertTrue(!str_contains($answeredPage->body(), 'today_no_answer'), 'Answered card must exclude missed candidates');
    $sourcePage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'source' => 'Job FB Data'], [], [], []));
    $t->assertTrue(str_contains($sourcePage->body(), 'Today (IST)') && str_contains($sourcePage->body(), '1 matching candidate(s)'), 'Source and date filters must show one candidate');
    $t->assertTrue(!str_contains($sourcePage->body(), 'today_no_answer'), 'Source filter must also apply to the call list');
    $receivedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'stage' => 'Interview Interested'], [], [], []));
    $t->assertTrue(str_contains($receivedPage->body(), 'today_interested'), 'Interested status must include interested candidate');
    $t->assertTrue(!str_contains($receivedPage->body(), 'today_no_answer'), 'Interested status must exclude missed candidate');
    $customPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'date_mode' => 'call', 'date_from' => $yesterday, 'date_to' => $yesterday], [], [], []));
    $t->assertTrue(str_contains($customPage->body(), 'yesterday_failed'), 'Any call date filter must find an older attempt');
    $t->assertTrue(str_contains($customPage->body(), 'today_interested'), 'Matching candidate must retain complete call history');
    $combinedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'yesterday', 'date_from' => $today, 'date_to' => $today, 'stage' => 'Interview Interested'], [], [], []));
    $t->assertTrue(str_contains($combinedPage->body(), '1 matching candidate(s)'), 'Date and interest filters must show the matching candidate count');
    $t->assertTrue(str_contains($combinedPage->body(), 'today_interested'));
    $t->assertTrue(!str_contains($combinedPage->body(), 'today_no_answer'));

    $report = $c->analyticsService->performanceReport('today');
    $t->assertSame(2, $report['totals']['calls']);
    $t->assertSame(1, $report['totals']['completed']);
    $t->assertSame(1, $report['totals']['no_answer']);
    $t->assertSame(0, $report['totals']['failed']);
    $t->assertSame(1, $report['totals']['interested_calls']);
    $t->assertSame(0, $report['totals']['pending_calls']);
    $unclassifiedLead = (int) $c->ingestionService->ingest(['name' => 'Answered Without Analysis', 'phone' => '9811111113', 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'completed_unclassified', 'lead_id' => $unclassifiedLead, 'department_id' => $deptId, 'agent_id' => 'agent_hr_live', 'to_number' => '+919811111113', 'status' => 'completed', 'started_at' => $todayUtc]);
    $t->assertSame(2, $c->leadRepo->countForFilter($candidateScope + ['stage' => 'Answered']), 'Completed calls without analysis are still answered');
    $pendingLead = (int) $c->ingestionService->ingest(['name' => 'Call Still Ringing', 'phone' => '9811111114', 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'pending_call', 'lead_id' => $pendingLead, 'department_id' => $deptId, 'agent_id' => 'agent_hr_live', 'to_number' => '+919811111114', 'status' => 'ringing', 'started_at' => $todayUtc]);
    $pendingPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today'], [], [], []));
    $t->assertTrue(str_contains($pendingPage->body(), '4 calls = 2 received + 2 not received'), 'Pending attempts must remain in the non-received side of the total');
    $t->assertTrue(str_contains($pendingPage->body(), '2 received = 1 interested + 0 not interested + 1 unclear'), 'Answered outcome cards must reconcile with the received card');
    $t->assertTrue(str_contains($pendingPage->body(), '2 not received = 1 missed + 0 failed + 0 wrong + 1 pending/other'), 'Pending attempts must be visible in the detailed breakdown');
    $wrongLead = (int) $c->ingestionService->ingest(['name' => 'Wrong Number', 'phone' => '9811111115', 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
    $wrongCall = $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'wrong_number_call', 'lead_id' => $wrongLead, 'department_id' => $deptId, 'agent_id' => 'agent_hr_live', 'to_number' => '+919811111115', 'status' => 'completed', 'started_at' => $todayUtc]);
    $c->db->pdo()->prepare('INSERT INTO call_logs (lead_id, call_id, provider_call_id, status_assigned, called_at) VALUES (?, ?, ?, ?, ?)')
        ->execute([$wrongLead, $wrongCall, 'wrong_number_call', 'Wrong Number', $todayUtc]);
    $doneLead = (int) $c->ingestionService->ingest(['name' => 'Interview Completed Today', 'phone' => '9811111116', 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
    $c->interviewRepo->ensureForLead($doneLead, 'Completed');
    $finalPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today'], [], [], []));
    $t->assertTrue(str_contains($finalPage->body(), '5 calls = 2 received + 3 not received'), 'Wrong number attempt must be included in the complete call total');
    $t->assertTrue(str_contains($finalPage->body(), '3 not received = 1 missed + 0 failed + 1 wrong + 1 pending/other'), 'Wrong number must appear in the non-received breakdown');
    $t->assertTrue(!preg_match('/<div class="hr-report-label[^\"]*">Wrong Number<\/div>/', $finalPage->body()), 'HR Calling must not show a Wrong Number report card');
    $t->assertTrue(!preg_match('/<div class="hr-report-label[^\"]*">Today Interview Done<\/div>/', $finalPage->body()), 'HR Calling must not show Today Interview Done report card');
});

$t->run('Executive Performance Matrices, HR Calling Lead Analysis, CSV auto-call, call-batch, and unified HR Interview work end-to-end', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('exec_mgr', 'exec@test.local', 'Exec Manager', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('exec_mgr', 'VeryStrongPass123!', '127.0.0.1');

    // Open calling windows 00:00 - 23:59 for test determinism
    $c->db->pdo()->exec("UPDATE `departments` SET `calling_start` = '00:00', `calling_end` = '23:59'");

    // Seed leads across HR Calling and Field Payment to verify strict isolation
    $hrFailedId = (int) $c->ingestionService->ingest([
        'name' => 'HR Failed Candidate',
        'phone' => '9810011001',
        'source' => 'Job FB Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE `leads` SET `call_status` = 'Call Failed', `department_stage` = 'Call Failed' WHERE `id` = ?")->execute([$hrFailedId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hr_failed_candidate_call', 'lead_id' => $hrFailedId,
        'department_id' => (int) $c->deptRepo->findByName('HR Calling')['id'],
        'agent_id' => 'agent_hr_live', 'agent_name' => 'HR-CBO Live',
        'from_number' => '+918071583001', 'to_number' => '+919810011001',
        'direction' => 'outbound', 'status' => 'failed', 'duration_sec' => 0,
        'started_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hr_failed_candidate_retry', 'lead_id' => $hrFailedId,
        'department_id' => (int) $c->deptRepo->findByName('HR Calling')['id'],
        'agent_id' => 'agent_hr_live', 'agent_name' => 'HR-CBO Live',
        'from_number' => '+918071583001', 'to_number' => '+919810011001',
        'direction' => 'outbound', 'status' => 'failed', 'duration_sec' => 0,
        'started_at' => gmdate('Y-m-d H:i:s'),
    ]);

    $hrInterestedId = (int) $c->ingestionService->ingest([
        'name' => 'HR Interested Candidate',
        'phone' => '9810011002',
        'source' => 'WorkIndia Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];

    $fpId = (int) $c->ingestionService->ingest([
        'name' => 'Field Payment Customer',
        'phone' => '9810011003',
        'source' => 'Other Data',
        'department' => 'Field Payment',
    ], false)['lead_id'];
    $t->assertTrue($fpId > 0);

    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    // 1. Performance Matrices renders the clean two-table source & interview matrix with real DB counts.
    $dashRes = $kernel->handle(new Request('GET', '/', [], [], [], []));
    $t->assertSame(200, $dashRes->status());
    $dashBody = $dashRes->body();
    $t->assertTrue(str_contains($dashBody, 'TODAY TOTAL DATA'), 'Should show source matrix columns');
    $t->assertTrue(str_contains($dashBody, 'Job FB Data'), 'Should show Job FB Data row');
    $t->assertTrue(str_contains($dashBody, 'Job Hai / Apna App / Naukri'), 'Should show merged job portals row');
    $t->assertTrue(str_contains($dashBody, 'TOTAL INTERESTED INTERVIEW CANDIDATE'), 'Should show Interview matrix header');
    $t->assertTrue(str_contains($dashBody, '>INTERVIEW</a>'), 'Should show Interview matrix row');
    $t->assertTrue(!str_contains($dashBody, 'All Contacts Directory'), 'Removed duplicate All Contacts Directory nav');
    $t->assertTrue(!str_contains($dashBody, 'Departments Hub'), 'Removed duplicate Departments Hub nav');
    $t->assertTrue(!str_contains($dashBody, 'Full Analytics'), 'Removed duplicate Full Analytics nav');

    $hrAllRes = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $hrAllRes->status());
    $t->assertTrue(str_contains($hrAllRes->body(), '2 calls'), 'All-time filter pill must label its count as calls');
    $t->assertTrue((bool) preg_match('/<div class="hr-report-label[^\"]*">Total Calls<\/div>\s*<div class="hr-report-value">2<\/div>/s', $hrAllRes->body()), 'All-time total card must show saved call attempts');
    $t->assertTrue(str_contains($hrAllRes->body(), 'Call selected (<span id="callBatchCountBadge">0</span>)'), 'Call button starts at zero until cards are selected');
    $t->assertSame(2, $c->callRepo->countRecentWithLeads(null, ['agent_id' => 'agent_hr_live', 'outcome_stage' => 'Call Failed']));

    $noSelection = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf, 'department' => 'HR Calling', 'selected_ids' => '[]',
        'launch_agent_id' => 'agent_hr_live',
    ], [], []));
    $t->assertSame(302, $noSelection->status());
    $t->assertSame(0, $vozon->outboundCalls, 'Empty HR selection must never dial all leads');
    unset($_SESSION['flash_err']);

    // 2. HR Calling filtered by Call Failed shows ONLY HR Failed Candidate, never Field Payment
    $hrFilterRes = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Call Failed'], [], [], []));
    $t->assertSame(200, $hrFilterRes->status());
    $hrBody = $hrFilterRes->body();
    $t->assertTrue(str_contains($hrBody, 'HR Failed Candidate'), 'Should show matching Call Failed lead');
    $t->assertTrue(!str_contains($hrBody, 'Field Payment Customer'), 'Must isolate HR Calling from Field Payment');

    // 3. HR Calling dials selected cards only.
    $callsBefore = $vozon->outboundCalls;
    $batchRes = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$hrFailedId]),
        'filter_stage' => 'Call Failed',
        'campaign_name' => 'Retry Failed HR Batch',
        'launch_agent_id' => 'agent_hr_live',
        'concurrency' => '3',
        'retry_attempts' => '2',
        'retry_delay_hours' => '12',
    ], [], []));
    $t->assertSame(302, $batchRes->status());
    $t->assertSame($callsBefore + 1, $vozon->outboundCalls, 'call-batch should dial selected lead immediately');

    // Complete first HR call before CSV start_calling dials the same HR Calling agent
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE status = 'queued'");

    // 4. Department CSV Bulk Import with start_calling=1 imports strictly into HR Calling and dials immediately
    $csvTmp = tempnam(sys_get_temp_dir(), 'dept_csv_') . '.csv';
    file_put_contents($csvTmp, "Name,Phone,Email,City,Source,Department\nRohan CSV,9810099001,rohan@example.com,Delhi,Job FB Data,Parcel\n");
    $csvRes = $kernel->handle(new Request('POST', '/department/csv-import', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'default_source' => 'Job FB Data',
        'start_calling' => '1',
        'launch_agent_id' => 'agent_hr_live',
        'concurrency' => '2',
        'retry_attempts' => '1',
        'retry_delay_hours' => '24',
    ], [
        'csv_file' => [
            'name' => 'hr_batch.csv',
            'type' => 'text/csv',
            'tmp_name' => $csvTmp,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($csvTmp),
        ],
    ], []));
    @unlink($csvTmp);
    $t->assertSame(302, $csvRes->status());
    $t->assertSame($callsBefore + 2, $vozon->outboundCalls, 'Department CSV import with start_calling should dial immediately');

    // The Excel-style file supplied by users has phone_number and blank trailing rows.
    // An unchecked auto-call box must still import it without launching a campaign.
    $importOnlyTmp = tempnam(sys_get_temp_dir(), 'dept_csv_') . '.csv';
    file_put_contents($importOnlyTmp, "Name,phone_number,\nJohn CSV,919810099002,\n,,\n,,\n");
    $callsBeforeImportOnly = $vozon->outboundCalls;
    $importOnlyRes = $kernel->handle(new Request('POST', '/department/csv-import', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'default_source' => 'Other Data',
    ], [
        'csv_file' => [
            'name' => 'order_values_clean (1).csv',
            'type' => 'application/csv',
            'tmp_name' => $importOnlyTmp,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($importOnlyTmp),
        ],
    ], []));
    @unlink($importOnlyTmp);
    $t->assertSame(302, $importOnlyRes->status());
    $t->assertSame($callsBeforeImportOnly, $vozon->outboundCalls, 'Unchecked auto-call must not dial');
    $importDept = $c->deptRepo->findByName('HR Calling');
    $importedLead = $c->leadRepo->findByPhoneAndOptionalDepartment('+919810099002', (int) $importDept['id']);
    $t->assertTrue($importedLead !== null, 'CSV with phone_number header and blank rows must import');
    $t->assertTrue(str_contains((string) ($_SESSION['flash_msg'] ?? ''), '1 new'), 'Import feedback must show one new contact');
    $loadedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $loadedPage->status());
    $t->assertTrue(!str_contains($loadedPage->body(), 'Loaded Contacts:'), 'HR Calling must not show a separate loaded contacts table');

    // 5. HR Calling -> Send to HR Interview connects both views
    $sendIvRes = $kernel->handle(new Request('POST', '/department/send-to-interview', [], [
        '_csrf' => $csrf,
        'lead_id' => (string) $hrInterestedId,
    ], [], []));
    $t->assertSame(302, $sendIvRes->status());

    $ivPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertSame(200, $ivPage->status());
    $t->assertTrue(str_contains($ivPage->body(), 'HR Interested Candidate'), 'Unified HR Interview workspace should show connected candidate');
    $t->assertTrue(!str_contains($ivPage->body(), 'Interview Schedule Calendar'), 'HR Interview must not render calendar');

    // HR Interview can call a candidate already moved there and a linked candidate still stored in HR Calling.
    $linkedId = (int) $c->ingestionService->ingest([
        'name' => 'Linked HR Candidate',
        'phone' => '9810011004',
        'source' => 'WorkIndia Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $c->interviewRepo->ensureForLead($linkedId);
    $c->db->pdo()->prepare("UPDATE `departments` SET `vozon_agent_id` = 'agent_hr_live' WHERE `name` = 'HR Interview'")->execute();
    $c->db->pdo()->exec("UPDATE `calls` SET `status` = 'completed' WHERE `status` = 'queued'");
    $beforeLinkedCalls = $vozon->outboundCalls;
    $linkedBatch = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Interview',
        'selected_ids' => json_encode([$linkedId, $hrInterestedId]),
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Interview Followups',
    ], [], []));
    $t->assertSame(302, $linkedBatch->status());
    $t->assertSame($beforeLinkedCalls + 1, $vozon->outboundCalls, 'First linked interview candidate dials immediately (max 1 active per agent)');
    $c->db->pdo()->exec("UPDATE `calls` SET `status` = 'completed' WHERE `status` = 'queued'");
    $c->jobRepo->releaseConcurrencyWaitingJobs();
    $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame($beforeLinkedCalls + 2, $vozon->outboundCalls, 'Second linked interview candidate dials once first completes');
    $t->assertTrue(!isset($_SESSION['flash_err']), 'Linked interview batch must not reject valid contacts');
    $t->assertSame('HR Interview', $vozon->outboundRequests[count($vozon->outboundRequests) - 1]['metadata']['department']);
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'in-progress' WHERE `lead_id` = ?")
        ->execute([$linkedId]);

    $beforeFilteredCalls = $vozon->outboundCalls;
    $filteredInterviewBatch = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Interview',
        'selected_ids' => '[]',
        'filter_q' => 'Linked HR Candidate',
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Filtered Interview Followup',
    ], [], []));
    $t->assertSame(302, $filteredInterviewBatch->status());
    $t->assertSame($beforeFilteredCalls, $vozon->outboundCalls, 'Active interview candidate must not be dialed twice');
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'completed' WHERE `lead_id` IN (?, ?) AND LOWER(`status`) IN ('queued','initiated','ringing','in-progress','in_progress','ongoing')")
        ->execute([$linkedId, $hrInterestedId]);
    unset($_SESSION['flash_err']);
    $filteredInterviewRetry = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Interview',
        'selected_ids' => '[]',
        'filter_q' => 'Linked HR Candidate',
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Filtered Interview Followup Retry',
    ], [], []));
    $t->assertSame(302, $filteredInterviewRetry->status());
    $t->assertSame($beforeFilteredCalls + 1, $vozon->outboundCalls, 'Filtered interview batch should dial after prior call ends');
    $t->assertSame((string) $linkedId, $vozon->outboundRequests[count($vozon->outboundRequests) - 1]['metadata']['leadId']);
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'completed' WHERE `lead_id` = ? AND LOWER(`status`) IN ('queued','initiated','ringing','in-progress','in_progress','ongoing')")
        ->execute([$linkedId]);

    $manualCall = $kernel->handle(new Request('POST', '/calls/trigger', [], [
        '_csrf' => $csrf,
        'lead_id' => (string) $linkedId,
        'department' => 'HR Interview',
    ], [], []));
    $manualResult = json_decode($manualCall->body(), true);
    $t->assertSame(200, $manualCall->status());
    $t->assertTrue(($manualResult['success'] ?? false) === true, 'Single linked interview call should be accepted');
    $t->assertSame('HR Interview', $vozon->outboundRequests[count($vozon->outboundRequests) - 1]['metadata']['department']);
    $c->db->pdo()->exec("UPDATE `calls` SET `status` = 'completed' WHERE `status` = 'queued'");

    $c->db->pdo()->prepare("UPDATE `leads` SET `call_status` = 'Interview Interested' WHERE `id` = ?")->execute([$hrInterestedId]);
    $beforeInterestedCalls = $vozon->outboundCalls;
    $interestedBatch = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$hrInterestedId]),
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Interested HR Followup',
    ], [], []));
    $t->assertSame(302, $interestedBatch->status());
    $t->assertSame($beforeInterestedCalls + 1, $vozon->outboundCalls, 'HR Calling selected interested candidate should dial after transfer');

    $beforeForeignCalls = $vozon->outboundCalls;
    $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$hrFailedId, $fpId]),
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Foreign Department Should Fail',
    ], [], []));
    $t->assertSame($beforeForeignCalls, $vozon->outboundCalls, 'Unrelated department contact must stay blocked');
    $t->assertTrue(str_contains((string) ($_SESSION['flash_err'] ?? ''), 'Only 1 of 2 selected contacts'), 'Mixed-department selection should be rejected clearly');
    unset($_SESSION['flash_err']);

    // Campaign source contacts follow the chosen department, even if stale IDs are submitted.
    $sourceResponse = $kernel->handle(new Request('GET', '/campaigns/contacts', [
        'department' => 'Field Payment', 'source' => 'Other Data',
    ], [], [], []));
    $sourcePayload = json_decode($sourceResponse->body(), true);
    $t->assertSame(200, $sourceResponse->status());
    $t->assertSame([$fpId], array_column($sourcePayload['contacts'] ?? [], 'id'));
    $campaignCreate = $kernel->handle(new Request('POST', '/campaigns/create', [], [
        '_csrf' => $csrf,
        'department' => 'Field Payment',
        'name' => 'Field Payment Source Campaign',
        'target_audience' => 'Field Payment contacts',
        'data_type' => 'Other Data',
        'source_selection' => 'source',
        'contact_ids_json' => json_encode([$hrFailedId]),
    ], [], []));
    $t->assertSame(302, $campaignCreate->status());
    $createdCampaignId = (int) $c->db->pdo()->query("SELECT `id` FROM `campaigns` WHERE `name` = 'Field Payment Source Campaign'")->fetchColumn();
    $t->assertTrue($createdCampaignId > 0, 'Source campaign should be created');
    $createdContactId = (int) $c->db->pdo()->query('SELECT `lead_id` FROM `campaign_contacts` WHERE `campaign_id` = ' . $createdCampaignId)->fetchColumn();
    $t->assertSame($fpId, $createdContactId, 'Source campaign must use the selected department contacts');

    $allSourceResponse = $kernel->handle(new Request('GET', '/campaigns/contacts', [
        'department' => 'Field Payment', 'source' => 'All Department Contacts',
    ], [], [], []));
    $allSourcePayload = json_decode($allSourceResponse->body(), true);
    $t->assertSame(200, $allSourceResponse->status());
    $t->assertTrue(in_array($fpId, array_column($allSourcePayload['contacts'] ?? [], 'id'), true), 'Department-wide preview must include its own callable contact');
    $t->assertTrue(!in_array($hrFailedId, array_column($allSourcePayload['contacts'] ?? [], 'id'), true), 'Department-wide preview must exclude other departments');
    $allCampaignCreate = $kernel->handle(new Request('POST', '/campaigns/create', [], [
        '_csrf' => $csrf,
        'department' => 'Field Payment',
        'name' => 'Field Payment General Campaign',
        'target_audience' => 'All Field Payment contacts',
        'data_type' => 'All Department Contacts',
        'source_selection' => 'source',
        'contact_ids_json' => json_encode([$hrFailedId]),
    ], [], []));
    $t->assertSame(302, $allCampaignCreate->status());
    $allCampaignId = (int) $c->db->pdo()->query("SELECT `id` FROM `campaigns` WHERE `name` = 'Field Payment General Campaign'")->fetchColumn();
    $t->assertTrue($allCampaignId > 0, 'Department-wide campaign should be created');
    $allContactIds = $c->db->pdo()->query('SELECT `lead_id` FROM `campaign_contacts` WHERE `campaign_id` = ' . $allCampaignId)->fetchAll(\PDO::FETCH_COLUMN);
    $t->assertTrue(in_array($fpId, array_map('intval', $allContactIds), true), 'Department-wide campaign must enroll its own contact');
    $t->assertTrue(!in_array($hrFailedId, array_map('intval', $allContactIds), true), 'Department-wide campaign must reject submitted foreign contact IDs');

    $istNow = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Kolkata'));
    $closedStart = $istNow->modify('+1 hour')->format('H:i');
    $closedEnd = $istNow->modify('+2 hours')->format('H:i');
    $c->db->pdo()->prepare('UPDATE `departments` SET `calling_start` = ?, `calling_end` = ? WHERE `name` = ?')
        ->execute([$closedStart, $closedEnd, 'HR Calling']);
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'completed' WHERE `lead_id` = ? AND LOWER(`status`) IN ('queued','initiated','ringing','in-progress','in_progress','ongoing')")
        ->execute([$hrFailedId]);
    $beforeClosedCalls = $vozon->outboundCalls;
    $closedWindowBatch = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$hrFailedId]),
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Closed Window Batch',
    ], [], []));
    $t->assertSame(302, $closedWindowBatch->status());
    $t->assertSame($beforeClosedCalls, $vozon->outboundCalls, 'Closed calling window must not dial');
    $t->assertTrue(str_contains((string) ($_SESSION['flash_msg'] ?? ''), 'no call will be sent outside this window'), 'Queue message must explain calling hours');
    $hrCallingDept = $c->deptRepo->findByName('HR Calling');
    $c->deptRepo->updateSettings((int) $hrCallingDept['id'], '00:00', '23:59', 'agent_hr_live', true);
    $updatedWindow = $c->db->pdo()->query("SELECT `window_end` FROM `campaigns` WHERE `name` = 'Closed Window Batch'")->fetchColumn();
    $t->assertSame('23:59', $updatedWindow, 'Changing department hours should update active queued campaigns');

    $vozon->failNextOutbound = true;
    $vozon->nextTimeout = true;
    $timeoutBatch = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$hrFailedId]),
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'Timeout Feedback Batch',
    ], [], []));
    $t->assertSame(302, $timeoutBatch->status());
    $t->assertTrue(str_contains((string) ($_SESSION['flash_err'] ?? ''), 'queued or active call'), 'Duplicate dial guard must reject a second batch while the prior job is queued');
    unset($_SESSION['flash_err']);
    $vozon->failNextOutbound = false;
    $vozon->nextTimeout = false;

    $ivRoute = $kernel->handle(new Request('GET', '/interviews', [], [], [], []));
    $t->assertSame(200, $ivRoute->status());
    $t->assertTrue(str_contains($ivRoute->body(), 'HR Interview Pipeline'), '/interviews should render unified HR Interview view');
    $t->assertTrue(str_contains($ivRoute->body(), 'hr-interview-report-grid'), 'HR Interview should render colored 10-card report section');
    $t->assertTrue(!str_contains($ivRoute->body(), 'interview-schedule-kpis'), 'HR Interview should remove extra KPI strip');
    $t->assertTrue(str_contains($ivRoute->body(), 'class="status-menu-popover"'), 'HR Interview should render slim Update Status popover menu');
    $t->assertTrue(!str_contains($ivRoute->body(), 'status-update-menu'), 'HR Interview should not render legacy details status menu');

    // Manual Update Status transitions on HR Interview (including slotless No Show, Completed, Cancelled)
    $linkedIvRow = $c->db->pdo()->query('SELECT * FROM `interviews` WHERE `lead_id` = ' . $linkedId)->fetch();
    $t->assertTrue($linkedIvRow !== false, 'Linked interview record must exist');
    $linkedIvId = (int) $linkedIvRow['id'];

    $noShowRes = $kernel->handle(new Request('POST', '/interviews/update', [], [
        '_csrf' => $csrf,
        'interview_id' => (string) $linkedIvId,
        'stage' => 'No Show',
        'scheduled_date' => '',
        'scheduled_time' => '',
        'interview_notes' => 'Candidate did not attend',
    ], [], []));
    $t->assertSame(302, $noShowRes->status());
    $t->assertSame(1, $c->interviewRepo->summaryCounts()['No Show'], 'Slotless No Show update must increment No Show section');
    $noShowPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'No Show'], [], [], []));
    $t->assertTrue(str_contains($noShowPage->body(), 'Linked HR Candidate'), 'Candidate marked No Show must appear in No Show section');

    $cancelRes = $kernel->handle(new Request('POST', '/interviews/update', [], [
        '_csrf' => $csrf,
        'interview_id' => (string) $linkedIvId,
        'stage' => 'Cancelled',
        'scheduled_date' => '',
        'scheduled_time' => '',
        'interview_notes' => 'Cancelled by candidate',
    ], [], []));
    $t->assertSame(302, $cancelRes->status());
    $t->assertSame(1, $c->interviewRepo->summaryCounts()['Cancelled'], 'Manual Cancelled update must increment Cancelled section');
    $cancelPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Cancelled'], [], [], []));
    $t->assertTrue(str_contains($cancelPage->body(), 'Linked HR Candidate'), 'Candidate marked Cancelled must appear in Cancelled section');
    $t->assertTrue(str_contains($cancelPage->body(), 'call_filter=received'), 'Call Received card must be clickable filter link');
    $t->assertTrue(str_contains($cancelPage->body(), 'call_filter=today_not_received'), 'Today Call Not Received card must be clickable filter link');
    $callRecvPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'call_filter' => 'received'], [], [], []));
    $t->assertSame(200, $callRecvPage->status());
    $t->assertTrue(str_contains($callRecvPage->body(), 'HR Interview · 0 record(s)') || str_contains($callRecvPage->body(), 'record(s)'), 'call_filter=received should render cleanly');

    // Scheduled without date/time must still be rejected
    $t->assertSame(false, $c->interviewRepo->updateInterview($linkedIvId, 'Scheduled', null, null, 'Missing slot'));

    // 6. Department bind-agent & Lead Analyzer calendar with unified call history
    $bindRes = $kernel->handle(new Request('POST', '/department/bind-agent', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'vozon_agent_id' => 'agent_hr_live',
    ], [], []));
    $t->assertSame(302, $bindRes->status());
    $t->assertSame('agent_hr_live', $c->deptRepo->findByName('HR Calling')['vozon_agent_id']);

    $hrCalRes = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'cal' => '1'], [], [], []));
    $t->assertSame(200, $hrCalRes->status());
    $t->assertTrue(!str_contains($hrCalRes->body(), 'Pipeline &amp; Calling Analytics'), 'HR Calling should not duplicate Pipeline & Calling Analytics');
    $t->assertTrue(str_contains($hrCalRes->body(), 'hr-report-grid'), 'HR Calling should render colored report grid');
    $t->assertTrue(!str_contains($hrCalRes->body(), 'HR Calling Call Calendar'), 'HR Calling must not render calendar even when cal=1');
    $t->assertTrue(str_contains($hrCalRes->body(), 'aria-label="HR Calling candidate activity"'), 'Should show unified candidate activity');
    $t->assertTrue(str_contains($hrCalRes->body(), 'hr_failed_candidate_call'), 'Synced calls should appear in unified call log');
    $t->assertTrue(str_contains($hrCalRes->body(), 'data-view-transcript') && str_contains($hrCalRes->body(), 'call_history'), 'Details button should retain linked call history');
    $t->assertTrue(!str_contains($hrCalRes->body(), 'status-update-menu'), 'HR Calling should not render legacy details status menu');
    $t->assertTrue(!str_contains($hrCalRes->body(), 'HR Calling Recent Calls &amp; Recordings'), 'Should avoid a duplicate calls section');

    // Finish the queued retry fixture before testing a manual result on the latest call.
    $c->db->pdo()->prepare("UPDATE outbound_call_jobs SET status = 'accepted' WHERE lead_id = ? AND status IN ('queued','sending','uncertain')")->execute([$hrFailedId]);
    $failedCallRow = $c->db->pdo()->query('SELECT * FROM calls WHERE lead_id = ' . $hrFailedId . ' AND deleted_at IS NULL ORDER BY started_at DESC, id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $t->assertTrue($failedCallRow !== null, 'Seeded HR Calling call must exist');
    $outcomeRes = $kernel->handle(new Request('POST', '/calls/outcome', [], [
        '_csrf' => $csrf,
        'call_id' => (string) $failedCallRow['id'],
        'outcome' => 'Not Received',
        'redirect_to' => '/department?name=HR+Calling',
    ], [], []));
    $t->assertSame(302, $outcomeRes->status());
    $updatedHrFilter = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Not Received'], [], [], []));
    $t->assertTrue(str_contains($updatedHrFilter->body(), 'hr_failed_candidate_call'), 'Call manually marked Not Received must appear in Not Received filter');

    // Manual override on a completed call moves it out of Call Received and into Not Received
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'completed' WHERE `id` = ?")->execute([(int) $failedCallRow['id']]);
    $completedNotReceivedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Not Received'], [], [], []));
    $t->assertTrue(str_contains($completedNotReceivedPage->body(), 'hr_failed_candidate_call'), 'Completed call manually marked Not Received must still match Not Received filter');
    $completedReceivedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Call Received'], [], [], []));
    $t->assertTrue(!str_contains($completedReceivedPage->body(), 'hr_failed_candidate_call'), 'Completed call manually marked Not Received must not appear under Call Received');

    // Marking a call Interview Interested routes candidate to HR Interview even if vozon_call_id was unset
    $c->db->pdo()->prepare("UPDATE `leads` SET `vozon_call_id` = '' WHERE `id` = ?")->execute([$hrFailedId]);
    $interestOutcomeRes = $kernel->handle(new Request('POST', '/calls/outcome', [], [
        '_csrf' => $csrf,
        'call_id' => (string) $failedCallRow['id'],
        'outcome' => 'Interview Interested',
        'redirect_to' => '/department?name=HR+Calling',
    ], [], []));
    $t->assertSame(302, $interestOutcomeRes->status());
    $routedFailedLead = $c->db->pdo()->query('SELECT * FROM `interviews` WHERE `lead_id` = ' . $hrFailedId)->fetch();
    $t->assertTrue($routedFailedLead !== false, 'Call marked Interview Interested must route candidate to HR Interview');

    // 7. VozonClient prefers Settings DB key over stale env key
    $c->settingsRepo->set('vozon_api_key', 'db_fresh_key_123', true, $uid);
    $vc = new \LeadOps\Infrastructure\Vozon\VozonClient('https://api.vozon.ai/api/v1', 'stale_env_key', 10, $c->settingsRepo, $c->logger);
    $t->assertSame('db_fresh_key_123', $vc->resolveApiKey(), 'Settings DB Vozon key should override stale env key');

    // 8. Campaign Pause/Resume controls work on HR Interview, HR Calling, Campaigns, and do not starve worker queue
    $hrIvDept = $c->deptRepo->findByName('HR Interview');
    $ivCamp = $c->campaignService->createCampaign([
        'department_id' => (int) $hrIvDept['id'],
        'name' => 'HR Interview Reminder Batch',
        'target_audience' => 'Pending Interview Candidates',
        'source_channel' => 'Job FB Data',
        'daily_limit' => 50,
        'concurrency' => 2,
    ], [$hrFailedId], $uid, 'super', '127.0.0.1');
    $t->assertTrue($ivCamp['ok'], 'HR Interview campaign creation must succeed');
    $ivCid = (int) $ivCamp['campaign_id'];
    $c->campaignService->launchCampaign($ivCid, 'agent_hr_live', null, $uid, 'super', '127.0.0.1');
    $c->db->pdo()->exec("UPDATE outbound_call_jobs SET run_after = '2000-01-01 00:00:00' WHERE campaign_id = {$ivCid}");

    $hrIvWithCamp = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertTrue(str_contains($hrIvWithCamp->body(), 'href="/campaigns"'), 'Sidebar must link to Campaigns');
    $t->assertTrue(str_contains($hrIvWithCamp->body(), 'deptCampaignDrawer'), 'HR Interview must include Campaigns drawer');
    $t->assertTrue(str_contains($hrIvWithCamp->body(), 'HR Interview Reminder Batch'), 'HR Interview must show active batch banner');
    $t->assertTrue(str_contains($hrIvWithCamp->body(), 'Pause'), 'HR Interview must expose Pause button');

    $pauseIvRes = $kernel->handle(new Request('POST', '/campaigns/toggle', [], [
        '_csrf' => $csrf,
        'department' => 'HR Interview',
        'campaign_id' => (string) $ivCid,
        'redirect_to' => '/department?name=HR+Interview',
    ], [], []));
    $t->assertSame(302, $pauseIvRes->status());
    $t->assertSame('paused', $c->campaignRepo->findById($ivCid)['status']);
    $t->assertSame([], $c->jobRepo->fetchDueCandidates(10, $ivCid), 'Paused campaign jobs must be excluded from due candidates');

    $hrIvPaused = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertTrue(str_contains($hrIvPaused->body(), 'Resume'), 'Paused HR Interview campaign must show Resume button');

    // 9. CRM Integrations Hub: per-department common API link, strict key scoping, bulk push, and CRM Pull Connector sync
    $intPage = $kernel->handle(new Request('GET', '/integrations', ['dept' => 'parcel'], [], [], []));
    $t->assertSame(200, $intPage->status(), 'CRM Integrations dashboard must load for admin');
    $t->assertTrue(str_contains($intPage->body(), '/api/v1/crm/parcel'), 'Integrations page must show common endpoint for selected department');

    $parcelDept = $c->deptRepo->findBySlug('parcel');
    $salesDept = $c->deptRepo->findBySlug('sales');
    $t->assertTrue($parcelDept !== null && $salesDept !== null, 'Parcel and Sales departments must exist by slug');
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', '', true);

    $parcelKey = $c->apiKeyRepo->create('Parcel CRM Integration', (int) $parcelDept['id'], 'Client CRM', ['leads:ingest'], 120, $uid);
    $salesKey = $c->apiKeyRepo->create('Sales CRM Integration', (int) $salesDept['id'], 'Sales CRM', ['leads:ingest'], 120, $uid);

    // 9a. Cross-department key misuse must be blocked with 403
    $wrongDeptReq = new Request(
        'POST',
        '/api/v1/crm/sales',
        [],
        [],
        [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'], 'HTTP_ACCEPT' => 'application/json'],
        json_encode(['name' => 'Wrong Dept Lead', 'phone' => '+919876500111'])
    );
    $wrongDeptRes = $kernel->handle($wrongDeptReq);
    $t->assertSame(403, $wrongDeptRes->status(), 'Parcel API key must be rejected when posting to /api/v1/crm/sales');

    // 9b. Valid single push on /api/v1/crm/parcel with alternate CRM field names (full_name, mobile, lead_id) + top-level & nested custom fields
    $parcelPushReq = new Request(
        'POST',
        '/api/v1/crm/parcel',
        [],
        [],
        [],
        ['HTTP_X_API_KEY' => $parcelKey['raw_key'], 'HTTP_ACCEPT' => 'application/json'],
        json_encode([
            'lead_id' => 'prc-9001',
            'full_name' => 'Ravi Parcel',
            'mobile' => '9876500112',
            'city' => 'Pune',
            'tracking_number' => 'TRK-5544',
            'custom_fields' => ['delivery_slot' => 'Evening'],
        ])
    );
    $parcelPushRes = $kernel->handle($parcelPushReq);
    $t->assertSame(202, $parcelPushRes->status(), 'Valid Parcel CRM push must return 202');
    $parcelPushJson = json_decode($parcelPushRes->body(), true);
    $t->assertSame('Parcel', $parcelPushJson['department'] ?? '');
    $t->assertSame('parcel', $parcelPushJson['department_code'] ?? '');
    $t->assertSame('prc-9001', $parcelPushJson['external_id'] ?? '');
    $savedParcelLead = $c->db->pdo()->query('SELECT custom_fields_json FROM `leads` WHERE `id` = ' . (int) ($parcelPushJson['lead_id'] ?? 0))->fetch();
    $savedParcelCustom = json_decode((string) ($savedParcelLead['custom_fields_json'] ?? '{}'), true);
    $t->assertSame('TRK-5544', $savedParcelCustom['tracking_number'] ?? '', 'Top-level custom field must be saved into custom_fields_json');
    $t->assertSame('Evening', $savedParcelCustom['delivery_slot'] ?? '', 'Nested custom field must be preserved in custom_fields_json');

    // 9c. Bulk push on /api/v1/crm/sales with deduplication
    $salesBulkReq = new Request(
        'POST',
        '/api/v1/crm/sales',
        [],
        [],
        [],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'], 'HTTP_ACCEPT' => 'application/json'],
        json_encode([
            'leads' => [
                ['id' => 'sls-1', 'full_name' => 'Priya Sales', 'mobile' => '+919876500201', 'city' => 'Delhi'],
                ['id' => 'sls-2', 'full_name' => 'Amit Sales', 'mobile' => '+919876500202', 'city' => 'Mumbai'],
            ],
        ])
    );
    $salesBulkRes = $kernel->handle($salesBulkReq);
    $t->assertSame(202, $salesBulkRes->status(), 'Bulk Sales CRM push must return 202');
    $salesBulkJson = json_decode($salesBulkRes->body(), true);
    $t->assertSame(2, $salesBulkJson['created'] ?? 0, 'Bulk push must create 2 leads');
    $t->assertSame('sales', $salesBulkJson['department_code'] ?? '');

    // 9d. CRM Pull Connector test + sync + deduplication with mocked HTTP fetcher
    $accountsDept = $c->deptRepo->findBySlug('accounts');
    $connId = $c->crmConnectorRepo->create([
        'department_id' => (int) $accountsDept['id'],
        'name' => 'Accounts Main CRM Feed',
        'endpoint_url' => 'https://crm.example.com/api/leads?type=accounts',
        'http_method' => 'GET',
        'auth_type' => 'bearer',
        'auth_header_name' => 'X-API-Key',
        'auth_secret' => 'crm_secret_tok_999',
        'default_source' => 'Accounts CRM',
        'data_path' => 'data.leads',
        'field_map_json' => json_encode([
            'name' => 'customer_name',
            'phone' => 'mobile_no',
            'external_id' => 'invoice_id',
            'custom_fields' => 'amount_due',
        ]),
        'sync_interval_minutes' => 15,
        'auto_call_enabled' => true,
        'is_active' => true,
    ], $uid);

    $capturedHeaders = [];
    $mockPull = new \LeadOps\Services\CrmPullService(
        $c->crmConnectorRepo,
        $c->ingestionService,
        $c->auditRepo,
        $c->logger,
        false,
        static function (string $url, string $method, array $headers) use (&$capturedHeaders): array {
            $capturedHeaders = $headers;
            return [
                'ok' => true,
                'http_code' => 200,
                'content_type' => 'application/json',
                'error' => '',
                'body' => (string) json_encode([
                    'data' => [
                        'leads' => [
                            ['invoice_id' => 'INV-501', 'customer_name' => 'Neha Accounts', 'mobile_no' => '9876500301', 'amount_due' => 12500],
                            ['invoice_id' => 'INV-502', 'customer_name' => 'Karan Accounts', 'mobile_no' => '9876500302', 'amount_due' => 6400],
                        ],
                    ],
                ]),
            ];
        }
    );

    $connRow = $c->crmConnectorRepo->findById($connId);
    $testRes = $mockPull->testConnector($connRow);
    $t->assertTrue(!empty($testRes['ok']), 'CRM pull testConnector must succeed');
    $t->assertSame(2, $testRes['total_found'] ?? 0, 'Test preview must detect 2 leads');
    $t->assertTrue(in_array('Authorization: Bearer crm_secret_tok_999', $capturedHeaders, true), 'Encrypted Bearer token must be decrypted and sent in Authorization header');

    $syncRes = $mockPull->syncConnector($connId, 'manual', $uid, 'super', '127.0.0.1');
    $t->assertTrue($syncRes['ok'], 'CRM pull sync must succeed');
    $t->assertSame(2, $syncRes['created'], 'First CRM pull sync must create 2 Accounts leads');

    // Second sync should deduplicate the same leads
    $syncRes2 = $mockPull->syncConnector($connId, 'worker', null, 'worker', '');
    $t->assertTrue($syncRes2['ok'], 'Second CRM pull sync must succeed');
    $t->assertSame(0, $syncRes2['created'], 'Second sync must not duplicate existing leads');
    $t->assertSame(2, $syncRes2['deduplicated'], 'Second sync must deduplicate both leads');

    $logs = $c->crmConnectorRepo->recentLogs(10);
    $t->assertTrue(count($logs) >= 4, 'Sync logs must record both push and pull activity');
});

$t->run('Live Vozon webhooks (hex/base64/timestamp/whsec_), live status, and strict connected-agent scoping work together', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'agent_hr_live', 'name' => 'AI HR CALLING', 'status' => 'Live', 'phone' => '+918071583001'],
        ['id' => 'agent_iv_live', 'name' => 'HR INTERVIEW CALLING', 'status' => 'Live', 'phone' => ''],
        ['id' => 'agent_cbo_other', 'name' => 'HR-CBO', 'status' => 'Live', 'phone' => ''],
        ['id' => 'agent_hold', 'name' => 'HOLD', 'status' => 'Live', 'phone' => ''],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('live_admin', 'live@test.local', 'Live Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('live_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $rawKeyBytes = random_bytes(32);
    $whsec = 'whsec_' . rtrim(strtr(base64_encode($rawKeyBytes), '+/', '-_'), '=');
    $c->settingsRepo->set('vozon_webhook_secret', $whsec, true, 1);

    // 1. Live in-progress call arrives via X-AI-Voice-Signature (v1=<hex>) in data wrapper
    $livePayload = json_encode([
        'event' => 'call.started',
        'data' => [
            'id' => 'vz_live_multi_1',
            'agent_id' => 'agent_hr_live',
            'agent' => ['id' => 'agent_hr_live', 'name' => 'HR-CBO Live'],
            'direction' => 'inbound',
            'status' => 'in-progress',
            'callerNumber' => '+919810055551',
            'calledNumber' => '+918071583001',
            'startedAt' => gmdate('c'),
        ],
    ]);
    $v1Hex = 'v1=' . hash_hmac('sha256', $livePayload, $whsec);
    $liveWhResp = $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], [
        'HTTP_X_AI_VOICE_SIGNATURE' => $v1Hex,
    ], $livePayload));
    $t->assertSame(200, $liveWhResp->status());

    $liveCall = $c->callRepo->findByProviderCallId('vz_live_multi_1');
    $t->assertTrue($liveCall !== null && $liveCall['status'] === 'in-progress');
    $t->assertSame('Pending Call', CallClassifier::classify(['status' => 'in-progress']));

    // Live status reports 1 active call
    $statusResp = $kernel->handle(new Request('GET', '/calls/live-status', ['department' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $statusResp->status());
    $statusJson = json_decode($statusResp->body(), true);
    $t->assertSame(1, $statusJson['active_calls']);

    // 2. Completed update arrives via Standard Webhooks (whsec_ decoded base64 + Webhook-Id + Webhook-Timestamp)
    $donePayload = json_encode([
        'event' => 'call.completed',
        'data' => [
            'call' => [
                'id' => 'vz_live_multi_1',
                'agentId' => 'agent_hr_live',
                'agentName' => 'HR-CBO Live',
                'direction' => 'inbound',
                'status' => 'completed',
                'durationSeconds' => 58,
                'callerNumber' => '+919810055551',
                'calledNumber' => '+918071583001',
                'recordingUrl' => 'https://cdn.vozon.ai/audio/vz_live_multi_1.mp3',
                'transcript' => [
                    ['role' => 'assistant', 'text' => 'Hello, interested in the HR role?'],
                    ['role' => 'user', 'text' => 'Yes, I am interested in an interview.'],
                ],
                'startedAt' => gmdate('c'),
            ],
        ],
    ]);
    $whId = 'msg_12345';
    $whTs = (string) time();
    $stdSig = 'v1,' . base64_encode(hash_hmac('sha256', $whId . '.' . $whTs . '.' . $donePayload, $rawKeyBytes, true));
    $doneWhResp = $kernel->handle(new Request('POST', '/api/webhooks/vozon', [], [], [], [
        'HTTP_WEBHOOK_ID' => $whId,
        'HTTP_WEBHOOK_TIMESTAMP' => $whTs,
        'HTTP_WEBHOOK_SIGNATURE' => $stdSig,
    ], $donePayload));
    $t->assertSame(200, $doneWhResp->status());

    $doneCall = $c->callRepo->findByProviderCallId('vz_live_multi_1');
    $t->assertSame('completed', $doneCall['status']);
    $t->assertSame(58, (int) $doneCall['duration_sec']);

    // 3. Timestamped sha256 header format (t=...,sha256=<hex>)
    $oldPayload = json_encode([
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_old_cbo_1',
            'agentId' => 'agent_hr_live',
            'agentName' => 'HR-CBO Live',
            'direction' => 'outbound',
            'status' => 'failed',
            'durationSeconds' => 0,
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919810055551',
            'startedAt' => gmdate('c', time() - 3600),
        ],
    ]);
    $tsHex = 't=' . $whTs . ',sha256=' . hash_hmac('sha256', $whTs . '.' . $oldPayload, $whsec);
    $oldWhResp = $kernel->handle(new Request('POST', '/webhooks/vozon', [], [], [], [
        'HTTP_X_VOZON_SIGNATURE' => $tsHex,
    ], $oldPayload));
    $t->assertSame(200, $oldWhResp->status());

    // Older call must NOT overwrite newer completed call status on the lead
    $leadAfterOld = $c->leadRepo->findById((int) $doneCall['lead_id']);
    $t->assertSame('vz_live_multi_1', $leadAfterOld['vozon_call_id']);
    $t->assertSame('Interview Interested', $leadAfterOld['call_status']);

    // 4. Webhooks for other/unrelated agents (HR-CBO, HOLD) must NOT mix into HR Calling when AI HR CALLING is fixed
    $otherAgentBody = json_encode([
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_other_cbo_1',
            'agentId' => 'agent_cbo_other',
            'agentName' => 'HR-CBO',
            'direction' => 'inbound',
            'status' => 'completed',
            'durationSeconds' => 44,
            'callerNumber' => '+919810066661',
            'calledNumber' => '+918071583001',
            'startedAt' => gmdate('c'),
        ],
    ]);
    $t->assertSame(200, $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], [
        'HTTP_X_VOZON_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $otherAgentBody, $whsec),
    ], $otherAgentBody))->status());

    $holdBody = json_encode([
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_hold_only_1',
            'agentId' => 'agent_hold',
            'agentName' => 'HOLD',
            'direction' => 'web',
            'status' => 'completed',
            'durationSeconds' => 12,
            'startedAt' => gmdate('c'),
        ],
    ]);
    $t->assertSame(200, $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], [
        'HTTP_X_VOZON_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $holdBody, $whsec),
    ], $holdBody))->status());

    $holdCallRow = $c->callRepo->findByProviderCallId('vz_hold_only_1');
    $t->assertSame(null, $holdCallRow['department_id'], 'Unknown agent HOLD must not be dumped into HR Calling');

    // HR Interview auto-bound to HR INTERVIEW CALLING
    $t->assertSame('agent_iv_live', $c->deptRepo->findByName('HR Interview')['vozon_agent_id'], 'HR Interview must auto-bind to HR INTERVIEW CALLING');

    // HR Calling & HR Interview show fixed Agent badge (no selection dropdown) & shared +918071583001 number
    $hrConnectedOnly = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $hrConnectedOnly->status());
    $t->assertTrue(str_contains($hrConnectedOnly->body(), 'vz_live_multi_1'));
    $t->assertTrue(str_contains($hrConnectedOnly->body(), 'vz_old_cbo_1'));
    $t->assertTrue(!str_contains($hrConnectedOnly->body(), 'vz_other_cbo_1'), 'HR Calling must not mix other agent calls');
    $t->assertTrue(!str_contains($hrConnectedOnly->body(), 'vz_hold_only_1'), 'HR Calling must not show HOLD agent calls');
    $t->assertTrue(!str_contains($hrConnectedOnly->body(), 'deptAgentFilterSel'), 'HR Calling must not show extra agent mixer dropdown');
    $t->assertTrue(!str_contains($hrConnectedOnly->body(), 'deptConnectedAgentSelect'), 'HR Calling must lock agent selection (no dropdown)');

    $hrIvPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertSame(200, $hrIvPage->status());
    $t->assertTrue(!str_contains($hrIvPage->body(), 'deptConnectedAgentSelect'), 'HR Interview must lock agent selection (no dropdown)');
    $t->assertTrue(str_contains($hrIvPage->body(), 'HR INTERVIEW CALLING'), 'HR Interview must display fixed interview agent');
    $t->assertTrue(!str_contains($hrIvPage->body(), '+918071583001'), 'HR Interview must NOT display HR Calling number when disconnected');
    $t->assertTrue(str_contains($hrIvPage->body(), 'No number connected'), 'HR Interview must clearly show No number connected');
    $t->assertTrue(!str_contains($hrIvPage->body(), 'id="btnOpenCallBatch"'), 'HR Interview must hide Bulk Call until a phone number is connected');

    // Calling from HR Calling succeeds with its connected number (+918071583001 / pn_shared_1)
    $trigHr = $kernel->handle(new Request('POST', '/calls/trigger', [], [
        '_csrf' => $csrf,
        'lead_id' => (string) $doneCall['lead_id'],
        'department' => 'HR Calling',
    ], [], []));
    $t->assertSame(200, $trigHr->status());
    $lastHrReq = $vozon->outboundRequests[count($vozon->outboundRequests) - 1];
    $t->assertSame('agent_hr_live', $lastHrReq['agent_id']);
    $t->assertSame('pn_shared_1', $lastHrReq['phone_number_id']);

    // Calling from HR Interview is blocked (422) until its own Vozon agent has a phone number connected
    $trigIvBlocked = $kernel->handle(new Request('POST', '/calls/trigger', [], [
        '_csrf' => $csrf,
        'lead_id' => (string) $doneCall['lead_id'],
        'department' => 'HR Interview',
    ], [], []));
    $t->assertSame(422, $trigIvBlocked->status());

    // Once a dedicated phone number is connected to HR INTERVIEW CALLING in Vozon, calling unlocks automatically
    $vozon->agents[2]['phone'] = '+918071599999';
    $vozon->phoneNumbers[] = ['id' => 'pn_iv_2', 'number' => '+918071599999', 'direction' => 'Both', 'agent_id' => 'agent_iv_live', 'agent_name' => 'HR INTERVIEW CALLING', 'status' => 'Ready'];
    $hrIvUnlocked = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertTrue(str_contains($hrIvUnlocked->body(), '+918071599999'), 'HR Interview displays own number once connected');
    $t->assertTrue(str_contains($hrIvUnlocked->body(), 'id="btnOpenCallBatch"'), 'HR Interview unlocks Bulk Call once own number is connected');

    $activeHrCallId = (int) ((json_decode($trigHr->body(), true)['local_call_id'] ?? 0));
    $t->assertTrue($activeHrCallId > 0);
    $c->db->pdo()->prepare("UPDATE `calls` SET `status` = 'completed' WHERE `id` = ?")->execute([$activeHrCallId]);

    $trigIv = $kernel->handle(new Request('POST', '/calls/trigger', [], [
        '_csrf' => $csrf,
        'lead_id' => (string) $doneCall['lead_id'],
        'department' => 'HR Interview',
    ], [], []));
    $t->assertSame(200, $trigIv->status());
    $lastIvReq = $vozon->outboundRequests[count($vozon->outboundRequests) - 1];
    $t->assertSame('agent_iv_live', $lastIvReq['agent_id'], 'HR Interview calls must use HR INTERVIEW CALLING');
    $t->assertSame('pn_iv_2', $lastIvReq['phone_number_id'], 'HR Interview calls must use HR INTERVIEW CALLING own connected phoneNumberId');
});

$t->run('All filters on HR Calling, HR Interview, Calls, and AI call-to-interview enrichment work end-to-end', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('filter_boss', 'filter_boss@test.local', 'Filter Boss', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('filter_boss', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $pdo = $c->db->pdo();

    // 1. Vozon metadata.source='ai_voice_platform' must map to 'Other Data', not 'ai_voice_platform'
    $sig = 'sha256=' . hash_hmac('sha256', $whBody = json_encode([
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_ai_enrich_1',
            'agentId' => 'agent_hr_live',
            'agentName' => 'AI HR CALLING',
            'direction' => 'inbound',
            'status' => 'completed',
            'durationSeconds' => 140,
            'callerNumber' => '+919810077771',
            'calledNumber' => '+918071583001',
            'transcript' => [
                ['role' => 'assistant', 'text' => 'What is your name and city?'],
                ['role' => 'user', 'text' => 'I am Vikram and I stay in Jaipur. I can come tomorrow at 11 AM.'],
            ],
            'metadata' => ['source' => 'ai_voice_platform'],
            'startedAt' => gmdate('c'),
        ],
    ]), 'whsec_test_secret_123456');
    $whResp = $kernel->handle(new Request('POST', '/api/v1/webhooks/vozon', [], [], [], ['HTTP_X_VOZON_SIGNATURE' => $sig], $whBody));
    $t->assertSame(200, $whResp->status());

    $lead1 = $c->leadRepo->findByPhoneAndOptionalDepartment('+919810077771');
    $t->assertTrue($lead1 !== null);
    $t->assertSame('Other Data', $lead1['source'], 'ai_voice_platform metadata source must normalize to Other Data');

    // 2. OpenAI call analysis enriches lead name/city AND interview schedule/notes
    $todayIst = Clock::istTodayDate();
    $tomorrowIst = (new DateTimeImmutable('+1 day', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d');
    $aiService = new \LeadOps\Services\OpenAiCallAnalysisService($pdo, $c->logger, 'test-key', 'gpt-4.1-mini', static function () use ($tomorrowIst): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Vikram from Jaipur is interested in HR role and confirmed tomorrow at 11:00 AM.',
            'interest' => 'interested',
            'interview_ready' => 'yes',
            'reason' => 'Confirmed interest and interview slot.',
            'candidate_name' => 'Vikram Rathore',
            'city' => 'Jaipur',
            'interview_notes' => 'B.Com graduate from Jaipur; confirmed visit at 11:00 AM.',
            'slot_agreed' => true,
            'interview_date' => $tomorrowIst,
            'interview_time' => '11:00',
        ])]]]]];
    }, $c->interviewRepo);
    $t->assertSame(1, $aiService->processPending(5));

    $leadAfterAi = $c->leadRepo->findById((int) $lead1['id']);
    $t->assertSame('HR Interview', $leadAfterAi['department_name']);
    $t->assertSame('Vikram Rathore', $leadAfterAi['name']);
    $t->assertSame('Jaipur', $leadAfterAi['city']);

    $ivRow = $pdo->query('SELECT * FROM interviews WHERE lead_id = ' . (int) $lead1['id'])->fetch(PDO::FETCH_ASSOC);
    $t->assertTrue($ivRow !== false);
    $t->assertSame('Scheduled', $ivRow['stage']);
    $t->assertSame($tomorrowIst, $ivRow['scheduled_date']);
    $t->assertSame('11:00:00', $ivRow['scheduled_time']);
    $t->assertTrue(str_contains((string) $ivRow['interview_notes'], 'B.Com graduate from Jaipur'));

    // 3. HR Interview filters: Today Total, Scheduled, source, search, call_filter, and interviewLiveRoot
    $ivPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertSame(200, $ivPage->status());
    $t->assertTrue(str_contains($ivPage->body(), 'id="interviewLiveRoot"'), 'HR Interview must expose interviewLiveRoot');
    $t->assertTrue(str_contains($ivPage->body(), 'Vikram Rathore'));

    $ivSchedTom = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Today Total', 'scheduled_date' => $tomorrowIst], [], [], []));
    $t->assertSame(200, $ivSchedTom->status());
    $t->assertTrue(str_contains($ivSchedTom->body(), 'Vikram Rathore'), 'Today Total with scheduled_date must match Scheduled record');

    $ivTodayEmpty = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Today Total', 'scheduled_date' => $todayIst], [], [], []));
    $t->assertTrue(!str_contains($ivTodayEmpty->body(), 'Vikram Rathore'), 'Tomorrow interview must not appear under today schedule');

    $ivSearch = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'q' => 'Jaipur', 'source' => 'Other Data'], [], [], []));
    $t->assertTrue(str_contains($ivSearch->body(), 'Vikram Rathore'), 'Combined q + source filter on HR Interview must match');

    // Candidate who missed a call earlier today AND answered later today must NOT appear in today_not_received
    $missedTodayCallId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_missed_earlier',
        'lead_id' => (int) $lead1['id'],
        'department_id' => (int) $c->deptRepo->findByName('HR Calling')['id'],
        'agent_id' => 'agent_hr_live',
        'to_number' => '+919810077771',
        'direction' => 'outbound',
        'status' => 'no-answer',
        'started_at' => Clock::utcNow(),
    ]);
    $pdo->prepare("INSERT INTO call_logs (lead_id, call_id, provider_call_id, status_assigned, called_at) VALUES (?, ?, 'vz_missed_earlier', 'Not Received', ?)")
        ->execute([(int) $lead1['id'], $missedTodayCallId, Clock::utcNow()]);
    $ivNotRecv = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'call_filter' => 'today_not_received'], [], [], []));
    $t->assertTrue(!str_contains($ivNotRecv->body(), 'Vikram Rathore'), 'Candidate who already answered today must not appear in today_not_received');

    // 4. HR Calling filters preserve stage across date pills and support agent_id + source + search
    $hrStageToday = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today'], [], [], []));
    $t->assertSame(200, $hrStageToday->status());
    $t->assertTrue(str_contains($hrStageToday->body(), 'vz_ai_enrich_1'));
    $t->assertTrue(str_contains($hrStageToday->body(), 'Interview: Scheduled'), 'Later call attempts must retain the linked interview stage');

    // 5. /calls ledger filters (status + direction + search)
    $callsFilter = $kernel->handle(new Request('GET', '/calls', ['status' => 'completed', 'direction' => 'inbound', 'search' => '9810077771'], [], [], []));
    $t->assertSame(200, $callsFilter->status());
    $t->assertTrue(str_contains($callsFilter->body(), 'vz_ai_enrich_1'));

    // 6. Interested call today STILL routes & schedules (10:00 default for date window) even if a subsequent short call overwrote leads.vozon_call_id
    $lead2Id = (int) $c->ingestionService->ingest([
        'name' => 'Shivam Window',
        'phone' => '9810077772',
        'source' => 'WorkIndia Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $hrDeptId = (int) $c->deptRepo->findByName('HR Calling')['id'];
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_shivam_int',
        'lead_id' => $lead2Id,
        'department_id' => $hrDeptId,
        'agent_id' => 'agent_hr_live',
        'to_number' => '+919810077772',
        'direction' => 'outbound',
        'status' => 'completed',
        'durationSeconds' => 110,
        'duration_sec' => 110,
        'transcription' => "Assistant: Aaj 10 se 5 baje aa sakte ho?\nUser: Haan aaj aa jaunga.",
        'started_at' => gmdate('Y-m-d H:i:s', time() - 300),
    ]);
    // Newer 5-sec follow-up overwrites vozon_call_id before OpenAI finishes first call
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_shivam_ping',
        'lead_id' => $lead2Id,
        'department_id' => $hrDeptId,
        'agent_id' => 'agent_hr_live',
        'to_number' => '+919810077772',
        'direction' => 'outbound',
        'status' => 'completed',
        'duration_sec' => 5,
        'started_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $pdo->prepare("UPDATE `leads` SET `vozon_call_id` = 'vz_shivam_ping' WHERE `id` = ?")->execute([$lead2Id]);

    $aiWindowService = new \LeadOps\Services\OpenAiCallAnalysisService($pdo, $c->logger, 'test-key', 'gpt-4.1-mini', static function () use ($todayIst): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Shivam agreed to come today between 10 AM and 5 PM.',
            'interest' => 'interested',
            'interview_ready' => 'yes',
            'reason' => 'Candidate confirmed visit today.',
            'candidate_name' => 'Shivam Kumar',
            'city' => 'Bhilwara',
            'interview_notes' => 'Daytime 10-5 window agreed for today.',
            'slot_agreed' => false,
            'interview_date' => $todayIst,
            'interview_time' => '',
        ])]]]]];
    }, $c->interviewRepo);
    $t->assertSame(1, $aiWindowService->processPending(5));
    $t->assertSame('HR Interview', $c->leadRepo->findById($lead2Id)['department_name'], 'Interested lead must route to HR Interview even after newer short call');
    $ivShivam = $pdo->query('SELECT * FROM interviews WHERE lead_id = ' . $lead2Id)->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('Scheduled', $ivShivam['stage']);
    $t->assertSame($todayIst, $ivShivam['scheduled_date']);
    $t->assertSame('10:00:00', $ivShivam['scheduled_time']);

    $boardToday = $c->interviewRepo->filteredBoardCounts('', '', '', '');
    $t->assertTrue(($boardToday['today_interested'] ?? 0) >= 1, 'HR Interview board must count interested candidates with today evidence');
});

$t->run('OpenAI analyzes full conversation before HR Interview routing and processes >10 batch size', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $pdo = $c->db->pdo();

    // Create syncService with openAiEnabled = true
    $syncAiFirst = new \LeadOps\Services\VozonSyncService(
        $c->db,
        $c->vozon,
        $c->callRepo,
        $c->leadRepo,
        $c->deptRepo,
        $c->interviewRepo,
        $c->campaignRepo,
        $c->logger,
        $c->crmWebhookRepo,
        false,
        true
    );

    $leadId = (int) $c->ingestionService->ingest([
        'name' => 'Rohan Singh',
        'phone' => '9810088801',
        'source' => 'WorkIndia',
        'department' => 'HR Calling',
    ], false)['lead_id'];

    $whPayload = [
        'eventId' => 'evt_ai_gate_1',
        'event' => 'call.completed',
        'call' => [
            'id' => 'vz_ai_gate_1',
            'agentId' => 'agent_hr_live',
            'agentName' => 'HR-CBO Live',
            'direction' => 'outbound',
            'status' => 'completed',
            'durationSeconds' => 55,
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919810088801',
            'transcript' => [
                ['role' => 'assistant', 'text' => 'Are you interested in the role?'],
                ['role' => 'user', 'text' => 'Yes, I am interested in this job.'],
            ],
            'metadata' => ['leadId' => (string) $leadId],
        ],
    ];
    $syncAiFirst->processWebhook($whPayload, json_encode($whPayload));

    // Must NOT route to HR Interview until OpenAI analyzes the full conversation
    $leadBefore = $c->leadRepo->findById($leadId);
    $t->assertSame('HR Calling', $leadBefore['department_name']);
    $t->assertSame('Call Received', $leadBefore['call_status']);
    $t->assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM interviews WHERE lead_id = ' . $leadId)->fetchColumn());

    // Now run OpenAI analysis -> moves to HR Interview
    $hrDeptId = (int) $c->deptRepo->findByName('HR Calling')['id'];
    for ($k = 1; $k <= 14; $k++) {
        $lid = (int) $c->ingestionService->ingest([
            'name' => 'BatchLead' . $k,
            'phone' => '98100881' . str_pad((string) $k, 2, '0', STR_PAD_LEFT),
            'source' => 'WorkIndia',
            'department' => 'HR Calling',
        ], false)['lead_id'];
        $cid = $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => 'vz_batch_' . $k,
            'lead_id' => $lid,
            'department_id' => $hrDeptId,
            'agent_id' => 'agent_hr_live',
            'to_number' => '+9198100881' . str_pad((string) $k, 2, '0', STR_PAD_LEFT),
            'direction' => 'outbound',
            'status' => 'completed',
            'duration_sec' => 40,
            'transcription' => 'Assistant: Hello. User: Just checking timing ' . $k,
            'analysis_json' => json_encode(['outcome' => 'Call Received']),
            'started_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $pdo->prepare('UPDATE `leads` SET `vozon_call_id` = ? WHERE `id` = ?')->execute(['vz_batch_' . $k, $lid]);
    }

    $aiService = new \LeadOps\Services\OpenAiCallAnalysisService($pdo, $c->logger, 'test-key', 'gpt-4.1-mini', static function (array $body): array {
        $userPrompt = (string) ($body['input'][2]['content'] ?? '');
        $isRohan = str_contains($userPrompt, 'interested in this job');
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => $isRohan ? 'Interested candidate ready for interview.' : 'Just asked general info.',
            'interest' => $isRohan ? 'interested' : 'not_interested',
            'interview_ready' => $isRohan ? 'yes' : 'no',
            'reason' => 'Full conversation analyzed by OpenAI.',
            'candidate_name' => '',
            'city' => 'Bhilwara',
            'interview_notes' => 'Analyzed by OpenAI.',
            'slot_agreed' => false,
            'interview_date' => '',
            'interview_time' => '',
        ])]]]]];
    }, $c->interviewRepo);

    // 15 pending calls (1 gate + 14 batch) must all be analyzed in a single processPending(25) call (previous cap was 10)
    $t->assertSame(15, $aiService->processPending(25));
    $t->assertSame(0, $aiService->pendingCount());
    $t->assertSame('HR Interview', $c->leadRepo->findById($leadId)['department_name']);
    $t->assertSame('Interview Interested', $c->leadRepo->findById($leadId)['call_status']);
    $t->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM interviews WHERE lead_id = ' . $leadId)->fetchColumn());
    // Non-interested batch call must stay in HR Calling
    $t->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM interviews')->fetchColumn());

    // Transcript change must reset ai_analysis_status back to pending
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_batch_1',
        'lead_id' => $leadId,
        'department_id' => $hrDeptId,
        'transcription' => 'Assistant: Updated call. User: Yes I will come for interview!',
        'analysis_json' => json_encode(['outcome' => 'Call Received']),
    ]);
    $t->assertSame(1, $aiService->pendingCount());
});

$t->run('Department setup AM/PM timing, per-number call count digits, and all-department performance matrix work together', function () use ($root, $t): void {
    // 1. 12-hour AM/PM clock helpers
    $t->assertSame('12:00 AM', Clock::formatHm12h('00:00'));
    $t->assertSame('09:05 AM', Clock::formatHm12h('09:05'));
    $t->assertSame('12:00 PM', Clock::formatHm12h('12:00'));
    $t->assertSame('06:30 PM', Clock::formatHm12h('18:30'));
    $t->assertSame('09:15', Clock::to24hHm('09', '15', 'AM'));
    $t->assertSame('19:45', Clock::to24hHm('07', '45', 'PM'));
    $t->assertSame('00:00', Clock::to24hHm('12', '00', 'AM'));
    $t->assertSame('12:00', Clock::to24hHm('12', '00', 'PM'));
    $t->assertSame('20:05', Clock::parseTimeInputTo24h('08:05 PM'));

    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('setup_admin', 'setup@test.local', 'Setup Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('setup_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    // 2. Department Calling & Agent Setup renders AM/PM selectors and saves 12h AM/PM timing cleanly
    $settingsPage = $kernel->handle(new Request('GET', '/department-settings', [], [], [], []));
    $t->assertSame(200, $settingsPage->status());
    $t->assertTrue(str_contains($settingsPage->body(), 'calling_start_ampm[0]'), 'Settings view should render AM/PM selector for start time');
    $t->assertTrue(str_contains($settingsPage->body(), 'calling_end_ampm[0]'), 'Settings view should render AM/PM selector for end time');

    $allDepts = $c->deptRepo->allEnabledWithCounts();
    $postSettings = [
        '_csrf' => $csrf,
        'name' => [],
        'calling_start_hour' => [],
        'calling_start_minute' => [],
        'calling_start_ampm' => [],
        'calling_end_hour' => [],
        'calling_end_minute' => [],
        'calling_end_ampm' => [],
        'agent_id' => [],
        'auto_call_enabled' => [],
    ];
    foreach ($allDepts as $i => $d) {
        $postSettings['name'][$i] = (string) $d['name'];
        $postSettings['calling_start_hour'][$i] = $i === 0 ? '09' : '10';
        $postSettings['calling_start_minute'][$i] = $i === 0 ? '30' : '00';
        $postSettings['calling_start_ampm'][$i] = 'AM';
        $postSettings['calling_end_hour'][$i] = $i === 0 ? '07' : '06';
        $postSettings['calling_end_minute'][$i] = $i === 0 ? '45' : '00';
        $postSettings['calling_end_ampm'][$i] = 'PM';
        $postSettings['agent_id'][$i] = (string) $d['vozon_agent_id'];
        $postSettings['auto_call_enabled'][$i] = '1';
    }
    $saveRes = $kernel->handle(new Request('POST', '/department-settings', [], $postSettings, [], []));
    $t->assertSame(302, $saveRes->status());
    $hrAfterSave = $c->deptRepo->findByName((string) $allDepts[0]['name']);
    $t->assertSame('09:30', $hrAfterSave['calling_start'], '09:30 AM must save as 09:30');
    $t->assertSame('19:45', $hrAfterSave['calling_end'], '07:45 PM must save as 19:45');

    // 3. Per-number call counts across multiple calls & departments
    $hrCallingId = (int) $c->deptRepo->findByName('HR Calling')['id'];
    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', '', true);

    $leadMulti = (int) $c->ingestionService->ingest([
        'name' => 'Repeat Caller',
        'phone' => '9810090001',
        'source' => 'Job FB Data',
        'department' => 'HR Calling',
    ], false)['lead_id'];
    $leadParcel = (int) $c->ingestionService->ingest([
        'name' => 'Parcel Customer',
        'phone' => '9810090002',
        'source' => 'Other Data',
        'department' => 'Parcel',
    ], false)['lead_id'];
    $c->ingestionService->ingest([
        'name' => 'Sales Prospect',
        'phone' => '9810090003',
        'source' => 'Other Data',
        'department' => 'Sales',
    ], false);

    foreach (['cnt_call_1', 'cnt_call_2', 'cnt_call_3'] as $idx => $cid) {
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => $cid,
            'lead_id' => $leadMulti,
            'department_id' => $hrCallingId,
            'agent_id' => 'agent_hr_live',
            'from_number' => '+918071583001',
            'to_number' => '+919810090001',
            'direction' => 'outbound',
            'status' => $idx === 2 ? 'completed' : 'no-answer',
            'duration_sec' => $idx === 2 ? 45 : 0,
            'started_at' => gmdate('Y-m-d H:i:s', time() - (300 - $idx * 60)),
        ]);
    }
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'parcel_call_1',
        'lead_id' => $leadParcel,
        'department_id' => $parcelId,
        'agent_id' => 'agent_parcel',
        'from_number' => '+918071583009',
        'to_number' => '+919810090002',
        'direction' => 'outbound',
        'status' => 'completed',
        'duration_sec' => 30,
        'started_at' => gmdate('Y-m-d H:i:s'),
    ]);

    $counts = $c->callRepo->countByPhones(['+919810090001', '9810090002', '9810090003']);
    $t->assertSame(3, $counts['9810090001'] ?? 0, 'Repeat number must report 3 calls');
    $t->assertSame(1, $counts['9810090002'] ?? 0, 'Parcel number must report 1 call');
    $t->assertSame(0, $counts['9810090003'] ?? 0, 'Uncalled number must report 0 calls');

    $hrView = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $hrView->status());
    $t->assertTrue(str_contains($hrView->body(), '3 calls'), 'HR Calling card must show 3 calls count digit for repeated number');

    $parcelView = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel'], [], [], []));
    $t->assertSame(200, $parcelView->status());
    $t->assertTrue(str_contains($parcelView->body(), '1 call'), 'Parcel contacts view must show 1 call count digit');

    $callsView = $kernel->handle(new Request('GET', '/calls', [], [], [], []));
    $t->assertSame(200, $callsView->status());
    $t->assertTrue(str_contains($callsView->body(), '3 calls'), '/calls ledger must show 3 calls badge');

    // 4. Performance Matrices & Analytics include ALL departments
    $dashPage = $kernel->handle(new Request('GET', '/', [], [], [], []));
    $t->assertSame(200, $dashPage->status());
    $dashHtml = $dashPage->body();
    $t->assertTrue(str_contains($dashHtml, 'All Departments Performance'), 'Performance Matrices must show All Departments Performance section');
    foreach (['HR Calling', 'HR Interview', 'Parcel', 'Accounts', 'Sales', 'Field Payment', 'Feedback', 'Complaints'] as $deptName) {
        $t->assertTrue(str_contains($dashHtml, $deptName), "Performance Matrices must list {$deptName}");
    }

    $perfReport = $c->analyticsService->performanceReport('all');
    $perfNames = array_column($perfReport['departments'], 'name');
    $t->assertTrue(in_array('Parcel', $perfNames, true) && in_array('Sales', $perfNames, true) && in_array('Accounts', $perfNames, true), 'performanceReport must include all enabled departments');

    // 5. Marking an interested candidate as Interview Completed updates Today Interview Done, filters cleanly, and removes from HR Calling
    $c->interviewRepo->ensureForLead($leadMulti, 'Pending Scheduling', 'Interested in interview.');
    $ivMulti = $c->db->pdo()->query('SELECT * FROM `interviews` WHERE `lead_id` = ' . $leadMulti)->fetch(PDO::FETCH_ASSOC);
    $t->assertTrue($ivMulti !== false, 'Interview record must exist for Repeat Caller');

    $ivBeforePage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertTrue(str_contains($ivBeforePage->body(), '3 calls'), 'HR Interview card must show 3 calls count on candidate phone');
    $t->assertTrue(str_contains($ivBeforePage->body(), 'Today Interview Done'), 'HR Interview must show Today Interview Done card');
    $t->assertTrue(str_contains($ivBeforePage->body(), 'Completed'), 'HR Interview must show Completed filter');

    $completeRes = $kernel->handle(new Request('POST', '/interviews/update', [], [
        '_csrf' => $csrf,
        'interview_id' => (string) $ivMulti['id'],
        'stage' => 'Completed',
        'scheduled_date' => Clock::istTodayDate(),
        'scheduled_time' => '11:30',
        'interview_notes' => 'Interview done today.',
    ], [], []));
    $t->assertSame(302, $completeRes->status());

    $leadMultiAfter = $c->leadRepo->findById($leadMulti);
    $t->assertSame('HR Interview', $leadMultiAfter['department_name'], 'Completed interview lead must belong to HR Interview only');

    $hrCallingAfter = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertTrue(str_contains($hrCallingAfter->body(), 'Repeat Caller'), 'Completed interview candidate call history must remain visible in HR Calling');

    $ivDoneFilter = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Today Interview Done'], [], [], []));
    $t->assertSame(200, $ivDoneFilter->status());
    $t->assertTrue(str_contains($ivDoneFilter->body(), 'Repeat Caller'), 'Today Interview Done filter must show candidate completed today');

    $ivCompFilter = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Completed'], [], [], []));
    $t->assertSame(200, $ivCompFilter->status());
    $t->assertTrue(str_contains($ivCompFilter->body(), 'Repeat Caller'), 'Completed filter must show completed candidate');

    $dashAfter = $kernel->handle(new Request('GET', '/', [], [], [], []));
    $t->assertTrue(!str_contains($dashAfter->body(), 'TODAY INTERVIEW DONE'), 'Performance Matrices must remove TODAY INTERVIEW DONE column');

    // 6. CRM Push to HR Calling -> From CRM filter, Not Called status, and Campaign Call Batch
    $hrCallingDept = $c->deptRepo->findByName('HR Calling');
    $hrKey = $c->apiKeyRepo->create('HR CRM Push', (int) $hrCallingDept['id'], 'Client CRM', ['leads:ingest'], 120, 1);
    $crmPushRes = $kernel->handle(new Request(
        'POST',
        '/api/v1/crm/hr-calling',
        [],
        [],
        [],
        ['HTTP_X_API_KEY' => $hrKey['raw_key'], 'HTTP_ACCEPT' => 'application/json'],
        json_encode([
            'name' => 'CRM Fresh Candidate',
            'phone' => '+919810090999',
            'city' => 'Indore',
            'external_id' => 'crm-hr-999',
        ])
    ));
    $t->assertSame(202, $crmPushRes->status(), 'HR Calling CRM push must return 202');
    $crmPushJson = json_decode($crmPushRes->body(), true);
    $t->assertSame('queued', $crmPushJson['automatic_call_status'] ?? '', 'Fresh CRM lead must queue auto-call');
    $crmLeadId = (int) ($crmPushJson['lead_id'] ?? 0);
    $t->assertTrue($crmLeadId > 0);

    $hrDefaultPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $hrDefaultPage->status());
    $t->assertTrue(str_contains($hrDefaultPage->body(), 'From CRM'), 'HR Calling must display From CRM filter pill');
    $t->assertTrue(str_contains($hrDefaultPage->body(), 'CRM Fresh Candidate'), 'Queued CRM candidate must appear in the default unified list');
    $t->assertTrue(!preg_match('/<div class="hr-report-label[^\"]*">Today Interview Done<\/div>/', $hrDefaultPage->body()), 'HR Calling report must omit the interview completion card');

    $hrCrmPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'crm' => '1'], [], [], []));
    $t->assertSame(200, $hrCrmPage->status());
    $t->assertTrue(str_contains($hrCrmPage->body(), 'CRM Fresh Candidate'), 'From CRM view must list newly pushed uncalled CRM lead');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'Queued'), 'CRM lead with automatic call job must show Queued status');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'badge-success">From CRM</span>'), 'CRM lead must display From CRM badge');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'class="call-card-grid hr-candidate-grid"'), 'From CRM view must render unified call-log-card layout');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'class="hr-report-grid'), 'HR Calling must render the colored report cards');
    $t->assertTrue(!str_contains($hrCrmPage->body(), 'ALL CANDIDATES'), 'Removed redundant Candidate activity filter cards');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'crm-status-menu-' . $crmLeadId), 'HR Calling card must include manual Update Status button');
    $t->assertTrue(str_contains($hrCrmPage->body(), 'origin=crm&amp;view=contacts&amp;date_preset=today') || str_contains($hrCrmPage->body(), 'origin=crm&amp;date_preset=today'), 'Date filters must preserve CRM origin');

    $hrQueuedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'origin' => 'crm', 'stage' => 'Queued'], [], [], []));
    $t->assertSame(200, $hrQueuedPage->status());
    $t->assertTrue(str_contains($hrQueuedPage->body(), 'CRM Fresh Candidate'), 'Queued filter must include the waiting CRM lead');
    $t->assertTrue(!str_contains($hrQueuedPage->body(), 'Repeat Caller'), 'Queued filter must exclude completed candidates');

    $c->deptRepo->updateSettings((int) $hrCallingDept['id'], '00:00', '23:59', 'agent_hr_live', true);
    $beforeCrmBatch = $vozon->outboundCalls;
    $crmBatchRes = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => '[]',
        'filter_crm' => '1',
        'filter_stage' => 'Not Called',
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'CRM Not Called Batch',
    ], [], []));
    $t->assertSame(302, $crmBatchRes->status());
    $t->assertSame($beforeCrmBatch, $vozon->outboundCalls, 'Queued CRM candidate must not be dialed twice by Not Called batch');
    $crmSelectedBatchRes = $kernel->handle(new Request('POST', '/department/call-batch', [], [
        '_csrf' => $csrf,
        'department' => 'HR Calling',
        'selected_ids' => json_encode([$crmLeadId]),
        'filter_crm' => '1',
        'launch_agent_id' => 'agent_hr_live',
        'campaign_name' => 'CRM Selected Batch',
    ], [], []));
    $t->assertSame(302, $crmSelectedBatchRes->status());
    $t->assertSame($beforeCrmBatch, $vozon->outboundCalls, 'Selected queued CRM candidate must not be dialed twice');
});

$t->run('Unified HR activity keeps CRM and manual origin, queue state, and same-phone candidate identity', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('activity_admin', 'activity@test.local', 'Activity Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('activity_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $manual = $c->ingestionService->ingest(['name' => 'Asha Example', 'phone' => '9812345010', 'department' => 'HR Calling'], false, null, 'manual', '', null, 'manual');
    $t->assertTrue($manual['ok']);
    $crm = $c->ingestionService->ingest(['name' => 'Asha Example', 'phone' => '9812345010', 'department' => 'HR Calling'], true, null, 'crm_pull:1', '', null, 'crm', 1);
    $t->assertSame($manual['lead_id'], $crm['lead_id'], 'Matching candidate should keep one record');
    $t->assertSame(1, $c->leadRepo->countForFilter(['hr_calling_activity' => (int) $c->deptRepo->findByName('HR Calling')['id'], 'origin' => 'crm']));
    $other = $c->ingestionService->ingest(['name' => 'Different Applicant', 'phone' => '9812345010', 'department' => 'HR Calling', 'external_id' => 'different-1'], false, null, 'crm_pull:1', '', null, 'crm', 1);
    $t->assertTrue($other['lead_id'] !== $manual['lead_id'], 'Shared phone with distinct CRM identity must remain a separate candidate');
    $page = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling'], [], [], []));
    $t->assertSame(200, $page->status());
    $t->assertTrue(str_contains($page->body(), 'Asha Example') && str_contains($page->body(), 'Different Applicant'));
    $t->assertTrue(str_contains($page->body(), 'From CRM') && str_contains($page->body(), 'Manual'));
    $queued = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Queued'], [], [], []));
    $t->assertTrue(str_contains($queued->body(), 'Asha Example') && !str_contains($queued->body(), 'Different Applicant'));
    $uncalled = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Not Called'], [], [], []));
    $t->assertTrue(str_contains($uncalled->body(), 'Different Applicant') && !str_contains($uncalled->body(), 'Asha Example'));

    // HR Interview Branch filter (Azad Nagar & Sabzi Mandi)
    $csrf = CsrfGuard::token();
    $ivLeadId = (int) $other['lead_id'];
    $c->interviewRepo->ensureForLead($ivLeadId, 'Pending Scheduling', 'Branch test');
    $ivRow = $c->db->pdo()->query('SELECT id FROM interviews WHERE lead_id = ' . $ivLeadId)->fetch(PDO::FETCH_ASSOC);
    $t->assertTrue($ivRow !== false);
    $ivPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview'], [], [], []));
    $t->assertTrue(str_contains($ivPage->body(), 'Azad Nagar') && str_contains($ivPage->body(), 'Sabzi Mandi'), 'HR Interview must render Azad Nagar and Sabzi Mandi branch filters');
    $updRes = $kernel->handle(new Request('POST', '/interviews/update', [], [
        '_csrf' => $csrf,
        'interview_id' => (string) $ivRow['id'],
        'stage' => 'Completed',
        'branch' => 'Azad Nagar',
        'scheduled_date' => Clock::istTodayDate(),
        'scheduled_time' => '11:30',
        'interview_notes' => 'Azad Nagar branch done.',
    ], [], []));
    $t->assertSame(302, $updRes->status());
    $azadPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'branch' => 'Azad Nagar'], [], [], []));
    $t->assertTrue(str_contains($azadPage->body(), 'Different Applicant'), 'Azad Nagar filter must show Azad Nagar candidate');
    $sabziPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'branch' => 'Sabzi Mandi'], [], [], []));
    $t->assertTrue(!str_contains($sabziPage->body(), 'Different Applicant'), 'Sabzi Mandi filter must exclude Azad Nagar candidate');

    // OpenAI transcript analysis auto-extracts Sabzi Mandi branch into HR Interview
    $sabziLeadId = (int) $c->ingestionService->ingest(['name' => 'Sabzi Candidate', 'phone' => '9812345999', 'department' => 'HR Calling'], false)['lead_id'];
    $hrCallingId = (int) $c->deptRepo->findByName('HR Calling')['id'];
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_sabzi_branch_1',
        'lead_id' => $sabziLeadId,
        'department_id' => $hrCallingId,
        'agent_id' => 'agent_hr_live',
        'to_number' => '+919812345999',
        'direction' => 'outbound',
        'status' => 'completed',
        'duration_sec' => 60,
        'transcription' => "Assistant: Kaunsi branch mein interview doge?\nUser: Main Sabzi Mandi branch mein kal aa jaunga.",
        'started_at' => gmdate('Y-m-d H:i:s'),
    ]);
    $branchAi = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', static function (): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Candidate confirmed Sabzi Mandi branch interview.',
            'interest' => 'interested',
            'interview_ready' => 'yes',
            'reason' => 'Confirmed interview at Sabzi Mandi.',
            'candidate_name' => 'Sabzi Candidate',
            'city' => 'Jaipur',
            'branch' => 'Sabzi Mandi',
            'interview_notes' => 'Prefers Sabzi Mandi branch.',
            'slot_agreed' => false,
            'interview_date' => '',
            'interview_time' => '',
        ])]]]]];
    }, $c->interviewRepo);
    $t->assertSame(1, $branchAi->processPending(5));
    $sabziFilteredAfterAi = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'branch' => 'Sabzi Mandi'], [], [], []));
    $t->assertTrue(str_contains($sabziFilteredAfterAi->body(), 'Sabzi Candidate'), 'Sabzi Mandi branch filter must show candidate routed with Sabzi Mandi branch from transcript');
});

$t->run('Sales (Sales Customer + Failed Payment) and Parcel (On the Way + Hold) accept CRM order variables and filter accurately', static function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('sales_parcel_admin', 'sales_parcel@test.local', 'Sales Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_SUPER_ADMIN, null);
    $c->auth->attemptLogin('sales_parcel_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $salesDeptOpen = $c->deptRepo->findByName('Sales');
    $c->deptRepo->updateSettings((int) $salesDeptOpen['id'], '00:00', '23:59', '', true);

    // 1. Ingest Sales Customer + Failed Payment via CRM normalizer
    $salesCust = \LeadOps\Services\CrmPullService::normalizeLeadRow([
        'customer_name' => 'Ravi Sales',
        'mobile' => '9811223344',
        'order' => ['id' => 'ORD-101', 'status' => 'pending', 'amount' => 1100],
        'variables' => ['product_name' => '3 Month Pack'],
    ], [], 'Sales', 'Client CRM');
    $r1 = $c->ingestionService->ingest($salesCust, false, $uid, 'crm', '127.0.0.1', null, 'crm');
    $t->assertTrue(!empty($r1['ok']), 'Sales Customer CRM lead must ingest');

    $failedPay = \LeadOps\Services\CrmPullService::normalizeLeadRow([
        'customer_name' => 'Neha FailedPay',
        'mobile' => '9811223355',
        'payment_status' => 'failed_payment',
        'order_id' => 'ORD-102',
        'order_amount' => '549',
    ], [], 'Sales', 'Client CRM');
    $r2 = $c->ingestionService->ingest($failedPay, false, $uid, 'crm', '127.0.0.1', null, 'crm');
    $t->assertTrue(!empty($r2['ok']), 'Failed Payment CRM lead must ingest');

    $salesAll = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $salesAll->status());
    $t->assertTrue(str_contains($salesAll->body(), 'Ravi Sales') && str_contains($salesAll->body(), 'Neha FailedPay'), 'Sales workspace must show both Sales Customer and Failed Payment');
    $t->assertTrue(str_contains($salesAll->body(), 'ORD-101') && str_contains($salesAll->body(), '3 Month Pack'), 'Sales workspace must show CRM order variables');

    $salesFailedOnly = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales', 'sub_type' => 'Failed Payment'], [], [], []));
    $t->assertTrue(str_contains($salesFailedOnly->body(), 'Neha FailedPay') && !str_contains($salesFailedOnly->body(), 'Ravi Sales'), 'Failed Payment tab must filter to Failed Payment leads');
    $t->assertTrue(str_contains($salesFailedOnly->body(), 'FINAL CUSTOMER ORDER'), 'Failed Payment tab must show Failed Payment card layout');

    // Verify B2B Order, Final Customer Sales, and RTO pages render & ingest cleanly
    foreach (['B2B Order' => 'TODAY FINAL', 'Final Customer Sales' => 'TOTAL FINAL', 'RTO' => 'TOTAL RTO CALL'] as $newDept => $expectedCard) {
        $newPage = $kernel->handle(new Request('GET', '/department', ['name' => $newDept], [], [], []));
        $t->assertSame(200, $newPage->status(), "{$newDept} page must return 200");
        $t->assertTrue(str_contains($newPage->body(), $expectedCard), "{$newDept} page must render {$expectedCard} card");
    }

    // 2. Ingest Parcel On the Way + Hold via CRM normalizer
    $parcelWay = \LeadOps\Services\CrmPullService::normalizeLeadRow([
        'name' => 'Aman ParcelWay',
        'phone' => '9822334455',
        'parcel_status' => 'on_the_way',
        'awb_number' => 'AWB-7788',
    ], [], 'Parcel', 'Client CRM');
    $r3 = $c->ingestionService->ingest($parcelWay, false, $uid, 'crm', '127.0.0.1', null, 'crm');
    $t->assertTrue(!empty($r3['ok']), 'Parcel On the Way lead must ingest');

    $parcelHold = \LeadOps\Services\CrmPullService::normalizeLeadRow([
        'name' => 'Pooja ParcelHold',
        'phone' => '9822334466',
        'parcel_status' => 'hold',
        'awb_number' => 'AWB-9900',
    ], [], 'Parcel', 'Client CRM');
    $r4 = $c->ingestionService->ingest($parcelHold, false, $uid, 'crm', '127.0.0.1', null, 'crm');
    $t->assertTrue(!empty($r4['ok']), 'Parcel Hold lead must ingest');

    $parcelHoldPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold'], [], [], []));
    $t->assertSame(200, $parcelHoldPage->status());
    $t->assertTrue(str_contains($parcelHoldPage->body(), 'Pooja ParcelHold') && !str_contains($parcelHoldPage->body(), 'Aman ParcelWay'), 'Parcel Hold tab must filter to Hold parcels');
    $t->assertTrue(str_contains($parcelHoldPage->body(), 'DELIVERY DONE'), 'Parcel Hold tab must show DELIVERY DONE card');
});

$t->run('Candidate filter totals deduplicate retries and preserve HR date, source, branch and notes', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('count_admin', 'count@test.local', 'Count Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('count_admin', 'VeryStrongPass123!', '127.0.0.1');
    $hr = (int) $c->deptRepo->findByName('HR Calling')['id'];
    $ivDept = (int) $c->deptRepo->findByName('HR Interview')['id'];
    $lead = (int) $c->ingestionService->ingest(['name' => 'Retry Candidate', 'phone' => '9812345432', 'source' => 'WorkIndia Data', 'department' => 'HR Calling'], false)['lead_id'];
    $yesterday = Clock::istNow()->modify('-1 day')->format('Y-m-d');
    [$old] = Clock::istDayRangeUtc($yesterday);
    [$today] = Clock::istDayRangeUtc();
    foreach (['retry_one', 'retry_two'] as $providerId) {
        $c->callRepo->upsertByProviderCallId(['provider_call_id' => $providerId, 'lead_id' => $lead, 'department_id' => $hr, 'status' => 'failed', 'started_at' => $old, 'to_number' => '+919812345432']);
    }
    $filters = ['hr_calling_activity' => $hr, 'source' => 'WorkIndia Data', 'date_preset' => 'yesterday'];
    $summary = $c->leadRepo->hrActivitySummary($filters);
    $t->assertSame(1, $summary['total']);
    $t->assertSame(1, $summary['Call Failed']);
    $t->assertSame(1, $c->leadRepo->countForFilter($filters + ['stage' => 'Retry Needed']));
    // Interview calls must not change the latest HR Calling activity date or outcome.
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'interview_received', 'lead_id' => $lead, 'department_id' => $ivDept, 'status' => 'completed', 'started_at' => $today, 'to_number' => '+919812345432']);
    $t->assertSame(1, $c->leadRepo->countForFilter($filters + ['stage' => 'Call Failed']));
    $c->db->pdo()->prepare('UPDATE leads SET interest_summary = ? WHERE id = ?')->execute(['उम्मीदवार को दोबारा कॉल करें', $lead]);
    $kernel = new AppKernel($c);
    $page = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'stage' => 'Call Failed', 'date_preset' => 'yesterday'], [], [], []));
    $t->assertTrue(str_contains($page->body(), '1 matching candidate(s)'));
    $t->assertTrue(str_contains($page->body(), 'उम्मीदवार को दोबारा कॉल करें'), 'Notes must remain visible independently of audio');
    $c->leadRepo->setComplianceFlags($lead, true, false);
    $t->assertSame(0, $c->leadRepo->countForFilter($filters + ['stage' => 'Retry Needed']));
    $t->assertSame(1, $c->leadRepo->countForFilter($filters + ['stage' => 'Do Not Call']));
    $c->interviewRepo->ensureForLead($lead);
    $c->db->pdo()->prepare('UPDATE interviews SET branch = ?, stage = ?, scheduled_date = ?, scheduled_time = ? WHERE lead_id = ?')->execute(['Azad Nagar', 'Scheduled', Clock::istTodayDate(), '11:30', $lead]);
    $rows = $c->interviewRepo->listFiltered('', 500, 'WorkIndia Data', '', Clock::istTodayDate(), '', 'failed', 'Azad Nagar');
    $count = $c->interviewRepo->listFiltered('', 1, 'WorkIndia Data', '', Clock::istTodayDate(), '', 'failed', 'Azad Nagar', true)[0]['total'];
    $t->assertSame(1, $count);
    $t->assertSame(count($rows), $count);
    $t->assertSame(0, $c->interviewRepo->listFiltered('', 1, 'WorkIndia Data', '', Clock::istTodayDate(), '', 'failed', 'Sabzi Mandi', true)[0]['total']);
});

$t->run('Parcel CRM transitions schedule one current notification and Feedback waits exactly three hours', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_hold', 'name' => 'HOLD', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_hold', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_hold', 'agent_name' => 'HOLD', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $c->db->pdo()->exec("UPDATE departments SET auto_call_enabled=1,vozon_agent_id='agent_hr_live',calling_start='00:00',calling_end='23:59'");
    $send = static function (array $row, string $department = 'Parcel') use ($c): array {
        return $c->ingestionService->ingest(\LeadOps\Services\CrmPullService::normalizeLeadRow($row, [], $department, 'Client CRM'), true, null, 'crm_test', '', null, 'crm', 7);
    };
    $row = ['external_id' => 'order-a', 'name' => 'Parcel Customer', 'phone' => '9812345670', 'order_id' => 'ORD-A', 'tracking_number' => 'AWB-A', 'parcel_status' => 'On the Way', 'current_location' => 'Jaipur Hub'];
    $first = $send($row);
    $t->assertTrue($first['ok'] && $first['auto_call_queued']);
    $leadId = (int) $first['lead_id'];
    $t->assertTrue(!$send($row)['auto_call_queued'], 'Repeated CRM snapshots must not enqueue repeated calls');
    $row['parcel_status'] = 'Hold';
    $row['hold_reason'] = 'Address confirmation required';
    $row['current_location'] = 'Delhi Hub';
    $hold = $send($row);
    $t->assertSame($leadId, (int) $hold['lead_id']);
    $t->assertTrue($hold['auto_call_queued']);
    $t->assertSame('Hold', $c->leadRepo->findById($leadId)['department_stage']);
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=$leadId AND status='queued'")->fetchColumn());
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=$leadId AND status='cancelled'")->fetchColumn());
    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $t->assertSame(0, $c->leadRepo->countForFilter(['department_id' => $parcelId, 'sub_type' => 'On the Way']));
    $t->assertSame(1, $c->leadRepo->countForFilter(['department_id' => $parcelId, 'sub_type' => 'Hold']));
    $dispatch = $c->dispatchService->dispatchDueJobs();
    $t->assertSame(1, $dispatch['sent']);
    $variables = $vozon->outboundRequests[0]['metadata']['variables'];
    $t->assertSame('parcel_hold_notification', $variables['call_purpose']);
    $t->assertSame('ORD-A', $variables['order_id']);
    $t->assertSame('AWB-A', $variables['tracking_number']);
    $t->assertSame('Delhi Hub', $variables['current_location']);
    // A second order for the same phone must get its own record and context.
    $other = $row;
    $other['external_id'] = 'order-b'; $other['order_id'] = 'ORD-B'; $other['tracking_number'] = 'AWB-B';
    $other['do_not_call'] = true;
    $second = $send($other);
    $t->assertTrue((int) $second['lead_id'] !== $leadId);
    $t->assertTrue(!$second['auto_call_queued']);
    // A verified completion event creates Feedback without moving the Parcel record.
    $row['parcel_status'] = 'Delivered';
    $row['delivered_at'] = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    $send($row);
    $feedbackId = (int) $c->deptRepo->findByName('Feedback')['id'];
    $feedback = $c->leadRepo->findByOrderReference($feedbackId, '+919812345670', 'ORD-A');
    $t->assertTrue($feedback !== null);
    $job = $c->db->pdo()->query('SELECT * FROM outbound_call_jobs WHERE lead_id=' . (int) $feedback['id'] . ' ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    $expectedDue = (new DateTimeImmutable($row['delivered_at']))->modify('+3 hours')->format('Y-m-d H:i:s');
    $t->assertSame($expectedDue, $job['run_after']);
    $t->assertSame(0, $c->dispatchService->dispatchDueJobs()['sent']);
    // Even a manually backdated queue row cannot bypass the completion delay.
    $c->db->pdo()->prepare('UPDATE outbound_call_jobs SET run_after=? WHERE id=?')->execute([Clock::utcNow(), $job['id']]);
    $t->assertSame(0, $c->dispatchService->dispatchDueJobs()['sent']);
    $manual = $c->dispatchService->triggerManualCall((int) $feedback['id'], 1, 'test', '127.0.0.1');
    $t->assertSame(422, $manual['http_code']);
    // Corrected CRM completion time is reflected in the existing delayed job.
    $row['delivered_at'] = (new DateTimeImmutable('-4 hours', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    $send($row);
    $t->assertSame(1, $c->dispatchService->dispatchDueJobs()['sent']);
    $t->assertSame('post_delivery_feedback', $vozon->outboundRequests[count($vozon->outboundRequests) - 1]['metadata']['variables']['call_purpose']);
    $send($row);
    $c->orderAutomationService->reconcile();
    $t->assertSame(0, $c->dispatchService->dispatchDueJobs()['sent'], 'Repeated completed events must not call again');
});

$t->run('Feedback requires completion evidence, preserves the original delay and respects automation opt-out', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $row = ['name' => 'Feedback Customer', 'phone' => '9812345671', 'external_id' => 'feedback-order-1', 'department' => 'Feedback', 'custom_fields' => ['order_id' => 'F-1']];
    $pending = $c->ingestionService->ingest($row, true, null, 'crm', '', null, 'crm');
    $t->assertTrue(!$pending['auto_call_queued']);
    $t->assertTrue(str_contains($pending['auto_call_reason'], 'completed/delivered'));
    $row['custom_fields']['order_status'] = 'completed';
    $ready = $c->ingestionService->ingest($row, true, null, 'crm', '', null, 'crm');
    $t->assertTrue($ready['auto_call_queued']);
    $saved = $c->leadRepo->findById((int) $ready['lead_id']);
    $fields = json_decode($saved['custom_fields_json'], true);
    $t->assertTrue(!empty($fields['order_completed_at']), 'Missing completion time uses first confirmed receipt');
    $again = $c->ingestionService->ingest($row, true, null, 'crm', '', null, 'crm');
    $t->assertSame($ready['auto_call_due_at'], $again['auto_call_due_at']);
    $row['custom_fields']['order_id'] = 'F-2'; $row['external_id'] = 'feedback-order-2';
    $optOut = $c->ingestionService->ingest($row, false, null, 'crm', '', null, 'crm');
    $c->orderAutomationService->reconcile();
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . (int) $optOut['lead_id'])->fetchColumn());
    $bad = \LeadOps\Domain\Department\OrderWorkflow::callPlan('Feedback', ['order_id' => 'F-3', 'order_status' => 'completed', 'delivered_at' => '2026-02-31T10:00:00Z']);
    $t->assertTrue(!$bad['eligible']);
    $paidOnly = \LeadOps\Domain\Department\OrderWorkflow::callPlan('Feedback', ['order_id' => 'F-4', 'order_status' => 'paid']);
    $t->assertTrue(!$paidOnly['eligible'], 'Payment success alone is not delivery completion');
});

$t->run('Order API and workspaces preserve department scope, order identity and delayed Feedback', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $uid = $c->userRepo->create('workflow_admin', 'workflow@test.local', 'Workflow Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('workflow_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $key = $c->apiKeyRepo->create('Order workflows', null, 'Client CRM', ['leads:ingest'], 120, $uid);
    $salesWfDept = $c->deptRepo->findByName('Sales');
    $c->deptRepo->updateSettings((int) $salesWfDept['id'], '00:00', '23:59', '', true);
    $push = static function (string $dept, array $payload) use ($kernel, $key): \LeadOps\Core\Response {
        return $kernel->handle(new Request('POST', '/api/v1/crm/' . $dept, [], [], [], ['HTTP_X_API_KEY' => $key['raw_key'], 'REMOTE_ADDR' => '127.0.0.1'], json_encode($payload)));
    };
    $payload = ['external_id' => 'SHARED-ORDER', 'name' => 'Customer One', 'phone' => '9812345672', 'order_id' => 'SHARED-ORDER', 'parcel_status' => 'on_the_way', 'awb' => 'AWB-SHARED'];
    $parcel = $push('parcel', $payload);
    $t->assertSame(202, $parcel->status(), $parcel->body());
    $parcelData = json_decode($parcel->body(), true);
    $t->assertSame('queued', $parcelData['automatic_call_status']);
    $t->assertTrue(isset($parcelData['automatic_call_reason']));
    $feedbackPayload = $payload;
    unset($feedbackPayload['parcel_status']);
    $feedbackPayload['order_status'] = 'completed';
    $feedbackPayload['order_completed_at'] = Clock::istNow()->format(DATE_ATOM);
    $feedback = $push('feedback', $feedbackPayload);
    $t->assertSame(202, $feedback->status(), $feedback->body());
    $feedbackData = json_decode($feedback->body(), true);
    $t->assertTrue($feedbackData['lead_id'] !== $parcelData['lead_id']);
    $t->assertTrue($feedbackData['automatic_call_due_at_utc'] > Clock::utcNow());
    $otherOrder = $payload;
    $otherOrder['order_id'] = 'OTHER-ORDER';
    $t->assertSame(400, $push('parcel', $otherOrder)->status(), 'A stable external reference cannot switch to another order');
    $holdPayload = $payload;
    $holdPayload['external_id'] = 'SECOND-ORDER'; $holdPayload['order_id'] = 'SECOND-ORDER'; $holdPayload['parcel_status'] = 'Hold'; $holdPayload['name'] = 'Customer Two';
    $t->assertSame(202, $push('parcel', $holdPayload)->status());
    $wayPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'On the Way'], [], [], []));
    $t->assertSame(200, $wayPage->status());
    $t->assertTrue(str_contains($wayPage->body(), 'Parcel On the Way') && str_contains($wayPage->body(), 'Parcel Hold'));
    $t->assertTrue(str_contains($wayPage->body(), 'Customer One') && !str_contains($wayPage->body(), 'Customer Two'));
    $t->assertTrue(str_contains($wayPage->body(), 'name="tracking_number"') && str_contains($wayPage->body(), 'name="hold_reason"'));
    $feedbackPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Feedback', 'stage' => 'Scheduled Call'], [], [], []));
    $t->assertSame(200, $feedbackPage->status());
    $t->assertTrue(str_contains($feedbackPage->body(), 'Customer One') && str_contains($feedbackPage->body(), 'Due:'));
    // An older, still-open Sales snapshot must not revoke a delivered Parcel's feedback.
    $sales = $payload; unset($sales['parcel_status']); $sales['order_status'] = 'pending';
    $t->assertSame(202, $push('sales', $sales)->status());
    $c->orderAutomationService->reconcile();
    $feedbackLead = $c->leadRepo->findById((int) $feedbackData['lead_id']);
    $t->assertSame('completed', json_decode($feedbackLead['custom_fields_json'], true)['order_status']);
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . (int) $feedbackData['lead_id'] . " AND status='queued'")->fetchColumn());
    $normal = \LeadOps\Services\CrmPullService::normalizeLeadRow(['name' => 'Tracking', 'phone' => '9812345673', 'order_id' => 'TRACK-1', 'delivery_status' => 'out for delivery'], [], 'Parcel', 'Client CRM');
    $t->assertSame('On the Way', $normal['department_stage']);
    $normal = \LeadOps\Services\CrmPullService::normalizeLeadRow(['name' => 'Tracking', 'phone' => '9812345673', 'order_id' => 'TRACK-1', 'delivery_status' => 'undelivered'], [], 'Parcel', 'Client CRM');
    $t->assertSame('Hold', $normal['department_stage']);
});

$t->run('Feedback result analysis uses customer context and Parcel AI does not invent delivery', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $feedbackDept = (int) $c->deptRepo->findByName('Feedback')['id'];
    $parcelDept = (int) $c->deptRepo->findByName('Parcel')['id'];
    $feedbackId = (int) $c->ingestionService->ingest(['name' => 'Feedback Result', 'phone' => '9812345680', 'department' => 'Feedback', 'custom_fields' => ['order_id' => 'AI-FEEDBACK', 'order_status' => 'completed']], false)['lead_id'];
    $parcelId = (int) $c->ingestionService->ingest(['name' => 'Parcel Result', 'phone' => '9812345681', 'department' => 'Parcel', 'custom_fields' => ['order_id' => 'AI-PARCEL', 'tracking_number' => 'AI-AWB']], false)['lead_id'];
    foreach ([[$feedbackId, $feedbackDept, 'feedback_ai_result'], [$parcelId, $parcelDept, 'parcel_ai_result']] as [$leadId, $deptId, $providerId]) {
        $c->callRepo->upsertByProviderCallId(['provider_call_id' => $providerId, 'lead_id' => $leadId, 'department_id' => $deptId, 'status' => 'completed', 'transcription' => 'Assistant: Your parcel will be delivered. Customer: Thank you, I am happy with the service.', 'started_at' => Clock::utcNow()]);
        $c->db->pdo()->prepare('UPDATE leads SET vozon_call_id=? WHERE id=?')->execute([$providerId, $leadId]);
    }
    $prompts = [];
    $analysis = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'test-model', static function (array $body) use (&$prompts): array {
        $prompts[] = $body['input'][0]['content'];
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'The customer is satisfied. The agent described a future delivery.', 'reason' => 'Explicit customer response.', 'interest' => 'unclear', 'interview_ready' => 'unclear', 'feedback_status' => 'Satisfied', 'slot_agreed' => false,
        ])]]]]];
    }, $c->interviewRepo);
    $t->assertSame(2, $analysis->processPending(10));
    $t->assertSame('Satisfied', $c->leadRepo->findById($feedbackId)['department_stage']);
    $t->assertSame('Other Problem', $c->leadRepo->findById($parcelId)['department_stage']);
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM interviews')->fetchColumn());
    $t->assertTrue(str_contains(implode(' ', $prompts), 'Feedback customer phone call'));
    $t->assertTrue(str_contains(implode(' ', $prompts), 'Parcel customer phone call'));
});

$t->run('Legacy automatic order jobs are adopted without redialing and opted-out jobs can be re-enabled', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $dept = $c->deptRepo->findByName('Parcel');
    $id = $c->leadRepo->create(['department_id' => $dept['id'], 'name' => 'Legacy Order', 'phone_e164' => '+919812345682', 'department_stage' => 'On the Way', 'custom_fields_json' => json_encode(['order_id' => 'LEGACY-1', 'tracking_number' => 'LEGACY-AWB', 'lead_type' => 'On the Way'])]);
    $c->jobRepo->enqueue($id, (int) $dept['id'], null, 'auto:lead:' . $id);
    $jobId = (int) $c->db->pdo()->query('SELECT id FROM outbound_call_jobs WHERE lead_id=' . $id)->fetchColumn();
    $c->jobRepo->markAccepted($jobId, 'legacy_provider_call');
    $c->orderAutomationService->reconcile();
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . $id)->fetchColumn());
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . $id . " AND status='queued'")->fetchColumn());
    $row = ['name' => 'Opt Out Order', 'phone' => '9812345683', 'department' => 'Parcel', 'external_id' => 'OPT-1', 'custom_fields' => ['order_id' => 'OPT-1', 'tracking_number' => 'OPT-AWB']];
    $first = $c->ingestionService->ingest($row, true);
    $t->assertTrue($first['auto_call_queued']);
    $c->ingestionService->ingest($row, false);
    $t->assertSame(0, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . (int) $first['lead_id'] . " AND status='queued'")->fetchColumn());
    $again = $c->ingestionService->ingest($row, true);
    $t->assertTrue($again['auto_call_queued']);
});

$t->run('CRM pull refreshes nested tracking fields and queues only the new parcel status', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $deptId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $connectorId = $c->crmConnectorRepo->create(['department_id' => $deptId, 'name' => 'Parcel test connector', 'endpoint_url' => 'https://crm.example.test/orders', 'auto_call_enabled' => true, 'is_active' => true, 'sync_interval_minutes' => 1, 'field_map_json' => json_encode(['department_stage' => 'shipment.status'])], null);
    $row = ['name' => 'Pull Customer', 'phone' => '9812345684', 'external_id' => 'PULL-1', 'order' => ['id' => 'PULL-1'], 'shipment' => ['status' => 'On the Way', 'tracking_number' => 'PULL-AWB', 'current_location' => 'Jaipur Hub']];
    $pull = new \LeadOps\Services\CrmPullService($c->crmConnectorRepo, $c->ingestionService, $c->auditRepo, $c->logger, false, static function () use (&$row): array {
        return ['ok' => true, 'http_code' => 200, 'content_type' => 'application/json', 'body' => json_encode(['leads' => [$row]]), 'error' => ''];
    });
    $t->assertSame(1, $pull->syncConnector($connectorId)['queued_calls']);
    $t->assertSame(0, $pull->syncConnector($connectorId)['queued_calls']);
    $row['shipment']['status'] = 'Hold'; $row['shipment']['current_location'] = 'Delhi Hub';
    $t->assertSame(1, $pull->syncConnector($connectorId)['queued_calls']);
    $lead = $c->leadRepo->findByOrderReference($deptId, '+919812345684', 'PULL-1');
    $t->assertSame('Hold', $lead['department_stage']);
    $t->assertSame('Delhi Hub', json_decode($lead['custom_fields_json'], true)['current_location']);
    $t->assertSame(1, (int) $c->db->pdo()->query('SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id=' . (int) $lead['id'] . " AND status='queued'")->fetchColumn());
});

$t->run('Dedicated Parcel and Sales CRM endpoints force target workspace stage, transition safely, and enforce key scoping', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $c->userRepo->create('ded_admin', 'ded@test.local', 'Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $_SESSION = [];
    $c->auth->attemptLogin('ded_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $parcelDept = $c->deptRepo->findBySlug('parcel');
    $salesDept = $c->deptRepo->findBySlug('sales');
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', '', true);
    $parcelKey = $c->apiKeyRepo->create('Parcel Key', (int) $parcelDept['id'], 'Client CRM', ['leads:ingest'], 300, null);
    $salesKey = $c->apiKeyRepo->create('Sales Key', (int) $salesDept['id'], 'Client CRM', ['leads:ingest'], 300, null);

    // UI shows dedicated links
    $parcelUi = $kernel->handle(new Request('GET', '/integrations', ['dept' => 'parcel'], [], [], []));
    $t->assertSame(200, $parcelUi->status());
    $t->assertTrue(str_contains($parcelUi->body(), '/api/v1/crm/parcel-on-the-way'));
    $t->assertTrue(str_contains($parcelUi->body(), '/api/v1/crm/parcel-hold'));

    // Sales key must be rejected on /parcel-hold (403)
    $wrongKey = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-hold', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode(['phone' => '+919876540001', 'order_id' => 'ORD-X', 'tracking_number' => 'AWB-X'])));
    $t->assertSame(403, $wrongKey->status());

    // Push to /parcel-on-the-way even with conflicting status wording -> forced to On the Way
    $otwRes = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-on-the-way', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode([
        'external_id' => 'DED-ORD-1',
        'name' => 'Test Buyer',
        'phone' => '+919876540002',
        'order_id' => 'DED-ORD-1',
        'tracking_number' => 'AWB-DED-1',
        'status' => 'hold',
    ])));
    $t->assertSame(202, $otwRes->status());
    $otwJson = json_decode($otwRes->body(), true);
    $t->assertSame('parcel-on-the-way', $otwJson['department_code'] ?? '');
    $t->assertSame('On the Way', $otwJson['department_stage'] ?? '');
    $t->assertSame('queued', $otwJson['automatic_call_status'] ?? '');
    $leadId = (int) $otwJson['lead_id'];
    $t->assertSame('On the Way', $c->leadRepo->findById($leadId)['department_stage']);

    // Partial update on /parcel-hold cancels old On the Way job and moves to Hold
    $holdRes = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-hold', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode([
        'external_id' => 'DED-ORD-1',
        'phone' => '+919876540002',
        'order_id' => 'DED-ORD-1',
        'hold_reason' => 'Address confirm',
        'delivery_status' => 'in_transit',
    ])));
    $t->assertSame(200, $holdRes->status());
    $holdJson = json_decode($holdRes->body(), true);
    $t->assertSame('parcel-hold', $holdJson['department_code'] ?? '');
    $t->assertSame('Hold', $holdJson['department_stage'] ?? '');
    $t->assertSame('queued', $holdJson['automatic_call_status'] ?? '');
    $updatedLead = $c->leadRepo->findById($leadId);
    $t->assertSame('Hold', $updatedLead['department_stage']);
    $t->assertSame('AWB-DED-1', json_decode($updatedLead['custom_fields_json'], true)['tracking_number'] ?? '');
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id={$leadId} AND status='queued'")->fetchColumn());
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id={$leadId} AND status='cancelled'")->fetchColumn());

    // Sales dedicated endpoints force Sales Customer vs Failed Payment
    $sfpRes = $kernel->handle(new Request('POST', '/api/v1/crm/sales-failed-payment', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode(['orders' => [
        ['external_id' => 'SFP-1', 'phone' => '+919876540003', 'order_id' => 'SFP-1', 'order_status' => 'confirmed'],
    ]])));
    $t->assertSame(202, $sfpRes->status());
    $sfpJson = json_decode($sfpRes->body(), true);
    $t->assertSame('sales-failed-payment', $sfpJson['department_code'] ?? '');
    $t->assertSame('Failed Payment', $sfpJson['department_stage'] ?? '');
    $sfpLead = $c->leadRepo->findById((int) $sfpJson['results'][0]['lead_id']);
    $t->assertSame('Failed Payment', $sfpLead['department_stage']);
});

$t->run('Department filters keep B2B age buckets, Accounts metrics, interview links and CSV aligned', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('filter_audit_admin', 'filter_audit@test.local', 'Filter Audit', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('filter_audit_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $b2bToday = (int) $c->ingestionService->ingest(['name' => 'Current B2B Order', 'phone' => '9812300011', 'source' => 'Other Data', 'department' => 'B2B Order'], false)['lead_id'];
    $b2bOld = (int) $c->ingestionService->ingest(['name' => 'Older B2B Order', 'phone' => '9812300012', 'source' => 'Other Data', 'department' => 'B2B Order'], false)['lead_id'];
    [$yesterdayUtc] = Clock::istDayRangeUtc(Clock::istNow()->modify('-1 day')->format('Y-m-d'));
    $c->db->pdo()->prepare('UPDATE leads SET created_at = ? WHERE id = ?')->execute([$yesterdayUtc, $b2bOld]);
    $b2bId = (int) $c->deptRepo->findByName('B2B Order')['id'];
    $onWayFilters = ['department_id' => $b2bId, 'department_name' => 'B2B Order', 'sub_type' => 'On the Way'];
    $oldFilters = ['department_id' => $b2bId, 'department_name' => 'B2B Order', 'sub_type' => 'Old'];
    $t->assertSame(1, $c->leadRepo->countForFilter($onWayFilters));
    $t->assertSame(1, $c->leadRepo->countForFilter($oldFilters));
    foreach (['On the Way' => ['Current B2B Order', 'Older B2B Order'], 'Old' => ['Older B2B Order', 'Current B2B Order']] as $type => [$included, $excluded]) {
        $query = ['name' => 'B2B Order', 'sub_type' => $type];
        $page = $kernel->handle(new Request('GET', '/department', $query, [], [], []));
        $csv = $kernel->handle(new Request('GET', '/department', $query + ['export' => 'csv'], [], [], []));
        ob_start();
        $csv->send();
        $csvBody = (string) ob_get_clean();
        $t->assertSame(200, $page->status());
        $t->assertTrue(str_contains($page->body(), $included) && !str_contains($page->body(), $excluded), 'B2B page must respect ' . $type);
        $t->assertTrue(str_contains($csvBody, $included) && !str_contains($csvBody, $excluded), 'B2B CSV must match ' . $type);
    }

    $accountsLead = (int) $c->ingestionService->ingest(['name' => 'Accounts Payment', 'phone' => '9812300013', 'source' => 'Other Data', 'department' => 'Accounts'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Payment Received' WHERE id = ?")->execute([$accountsLead]);
    $accounts = $kernel->handle(new Request('GET', '/department', ['name' => 'Accounts'], [], [], []));
    $t->assertSame(200, $accounts->status());
    $t->assertTrue(str_contains($accounts->body(), 'PAYMENT RECEIVED') && str_contains($accounts->body(), 'stage=Payment+Received'));
    $received = $kernel->handle(new Request('GET', '/department', ['name' => 'Accounts', 'stage' => 'Payment Received'], [], [], []));
    $t->assertTrue(str_contains($received->body(), 'Accounts Payment'));

    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $missedParcel = (int) $c->ingestionService->ingest(['name' => 'Missed Parcel', 'phone' => '9812300015', 'source' => 'Other Data', 'department' => 'Parcel'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET call_status = 'Not Received', updated_at = ? WHERE id = ?")->execute([Clock::utcNow(), $missedParcel]);
    $parcelFilters = ['department_id' => $parcelId, 'stage' => 'Today Not Received'];
    $t->assertSame(0, $c->leadRepo->countForFilter($parcelFilters), 'Lead update without a call is not a missed call today');
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'parcel_missed_today', 'lead_id' => $missedParcel, 'department_id' => $parcelId, 'status' => 'no-answer', 'started_at' => Clock::utcNow(), 'to_number' => '+919812300015']);
    $t->assertSame(1, $c->leadRepo->countForFilter($parcelFilters));
    $t->assertSame(1, $c->leadRepo->salesParcelBoardCounts(['department_id' => $parcelId])['today_not_received']);
    $parcelMissedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'stage' => 'Today Not Received'], [], [], []));
    $t->assertTrue(str_contains($parcelMissedPage->body(), 'Missed Parcel'));

    $hrCalling = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today', 'stage' => 'Call Failed'], [], [], []));
    $t->assertSame(200, $hrCalling->status());
    $searchStart = strpos($hrCalling->body(), '<search>');
    $searchEnd = strpos($hrCalling->body(), '</search>', $searchStart ?: 0);
    $t->assertTrue($searchStart !== false && $searchEnd !== false);
    $searchForm = substr($hrCalling->body(), $searchStart, $searchEnd - $searchStart);
    $t->assertSame(1, substr_count($searchForm, 'name="stage"'), 'HR Calling form must submit exactly one status value');
    $t->assertTrue(str_contains($searchForm, 'value="Call Failed" selected'), 'Selected HR status must remain selected');
    $t->assertTrue(str_contains($hrCalling->body(), 'Call selected'), 'Batch button must describe its selection count');

    $candidate = (int) $c->ingestionService->ingest(['name' => 'Undated Candidate', 'phone' => '9812300014', 'source' => 'Other Data', 'department' => 'HR Interview'], false)['lead_id'];
    $c->interviewRepo->ensureForLead($candidate, 'Pending Scheduling');
    $dated = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'scheduled_date' => Clock::istTodayDate()], [], [], []));
    $t->assertSame(200, $dated->status());
    $t->assertTrue(str_contains($dated->body(), 'stage=Pending+Scheduling') && str_contains($dated->body(), 'Undated Candidate') === false);
    $t->assertTrue((bool) preg_match('/href="([^"\n]*stage=Pending\+Scheduling[^"\n]*)"/', $dated->body(), $matches));
    $t->assertTrue(!str_contains($matches[1], 'scheduled_date='), 'Pending Scheduling link must clear the scheduled date');
});

$t->run('Every operational department keeps stage counts, cards and CSV in the same scope', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('all_dept_audit', 'all_dept_audit@test.local', 'Department Audit', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('all_dept_audit', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $c->deptRepo->updateSettings((int) $c->deptRepo->findByName('Sales')['id'], '00:00', '23:59', '', true);
    $cases = [
        'Accounts' => 'Payment Received',
        'Sales' => 'Order Done',
        'Parcel' => 'Delivered',
        'RTO' => 'Agree to Order Receive',
        'Field Payment' => 'Order Done',
        'Feedback' => 'Satisfied',
        'Final Customer Sales' => 'Order Done',
        'B2B Order' => 'Order Done',
    ];
    $suffix = 20;
    foreach ($cases as $name => $stage) {
        $label = 'Audit ' . $name;
        $leadId = (int) $c->ingestionService->ingest(['name' => $label, 'phone' => '98123000' . $suffix++, 'source' => 'Other Data', 'department' => $name], false)['lead_id'];
        $c->db->pdo()->prepare('UPDATE leads SET department_stage = ? WHERE id = ?')->execute([$stage, $leadId]);
        $deptId = (int) $c->deptRepo->findByName($name)['id'];
        $t->assertSame(1, $c->leadRepo->countForFilter(['department_id' => $deptId, 'stage' => $stage]), $name . ' stage count');
        $query = ['name' => $name, 'stage' => $stage];
        $page = $kernel->handle(new Request('GET', '/department', $query, [], [], []));
        $t->assertSame(200, $page->status());
        $t->assertTrue(str_contains($page->body(), $label), $name . ' filtered page');
        $csv = $kernel->handle(new Request('GET', '/department', $query + ['export' => 'csv'], [], [], []));
        ob_start();
        $csv->send();
        $csvBody = (string) ob_get_clean();
        $t->assertTrue(str_contains($csvBody, $label), $name . ' filtered CSV');
        $summaryPage = $kernel->handle(new Request('GET', '/department', ['name' => $name], [], [], []));
        preg_match_all('/<a class="hr-report-metric[^\"]*" href="([^\"]+)">\s*<div class="hr-report-label[^\"]*">[^<]+<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $summaryPage->body(), $cardMatches, PREG_SET_ORDER);
        if ($name !== 'Accounts') {
            $t->assertTrue($cardMatches !== [], $name . ' summary cards must render');
        }
        foreach ($cardMatches as $cardMatch) {
            $shown = (int) $cardMatch[2];
            if ($shown === 0) { continue; }
            parse_str((string) parse_url(html_entity_decode($cardMatch[1], ENT_QUOTES), PHP_URL_QUERY), $cardQuery);
            $cardPage = $kernel->handle(new Request('GET', '/department', $cardQuery, [], [], []));
            $t->assertTrue(str_contains($cardPage->body(), $shown . ' matching record(s)'), $name . ' card count must match its opened list');
        }
    }
});

$t->run('All department Call Received cards include answered outcomes, Not Received respects scope, HR Interview stays consistent, and AI classifies all sales/RTO/payment stages', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('consistency_admin', 'consistency@test.local', 'Consistency Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('consistency_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    // 1. HR Calling: 1 unclassified Call Received + 2 Interview Interested today => Call Received card must show 3 (>= 2), never 1
    $hrDept = $c->deptRepo->findByName('HR Calling');
    $hrId = (int) $hrDept['id'];
    $hrAgentId = trim((string) ($hrDept['vozon_agent_id'] ?? ''));
    $todayUtc = Clock::istDateTimeToUtc(Clock::istTodayDate() . ' 11:00:00');
    $hrPhones = ['9899001101', '9899001102', '9899001103'];
    foreach ($hrPhones as $idx => $phone) {
        $lid = (int) $c->ingestionService->ingest(['name' => 'HR Cand ' . $idx, 'phone' => $phone, 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
        $outcome = $idx === 0 ? 'Call Received' : 'Interview Interested';
        $cid = $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => 'hr_cons_' . $idx,
            'lead_id' => $lid,
            'department_id' => $hrId,
            'agent_id' => $hrAgentId,
            'to_number' => '+91' . $phone,
            'status' => 'completed',
            'duration_seconds' => 45,
            'started_at' => $todayUtc,
        ]);
        $c->db->pdo()->prepare('INSERT INTO call_logs (lead_id, call_id, provider_call_id, status_assigned, called_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$lid, $cid, 'hr_cons_' . $idx, $outcome, $todayUtc]);
    }
    $hrPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Calling', 'date_preset' => 'today'], [], [], []));
    $t->assertSame(200, $hrPage->status());
    $t->assertTrue((bool) preg_match('/href="([^"]*stage=Answered[^"]*)"[^>]*>\s*<div class="hr-report-label[^"]*">Call Received<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $hrPage->body(), $mHrRecv));
    $t->assertSame(3, (int) $mHrRecv[2], 'HR Calling Call Received card must count all answered calls (1 + 2 = 3)');
    $t->assertTrue(!str_contains($mHrRecv[1], '/calls?'), 'HR Calling Call Received card must filter inside HR Calling, not open Call Ledger');

    // 2. Non-HR departments: Call Received >= Order Done / Satisfied / Agree to Order Receive / Delivered / Not Interested,
    //    and CALL NOT RECEIVED on Field Payment / RTO / Parcel captures yesterday missed calls too
    $yesterdayUtc = Clock::istDateTimeToUtc((new DateTimeImmutable('-1 day', new DateTimeZone('Asia/Kolkata')))->format('Y-m-d') . ' 15:00:00');
    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', '', true);
    $salesLead = (int) $c->ingestionService->ingest(['name' => 'Sales Order', 'phone' => '9899002101', 'source' => 'Other Data', 'department' => 'Sales'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Order Done', call_status = 'Call Received' WHERE id = ?")->execute([$salesLead]);
    $salesBoard = $c->leadRepo->salesParcelBoardCounts(['department_id' => $salesId, 'department_name' => 'Sales']);
    $t->assertSame(1, $salesBoard['order_done']);
    $t->assertSame(1, $salesBoard['call_received'], 'Sales Call Received must include Order Done');
    $t->assertSame(1, $c->leadRepo->countForFilter(['department_id' => $salesId, 'department_name' => 'Sales', 'stage' => 'Call Received']));

    $fpId = (int) $c->deptRepo->findByName('Field Payment')['id'];
    $fpMissed = (int) $c->ingestionService->ingest(['name' => 'FP Yesterday Missed', 'phone' => '9899002201', 'source' => 'Other Data', 'department' => 'Field Payment'], false)['lead_id'];
    $fpCallId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'fp_yesterday_missed_1',
        'lead_id' => $fpMissed,
        'department_id' => $fpId,
        'to_number' => '+919899002201',
        'status' => 'no-answer',
        'duration_seconds' => 0,
        'started_at' => $yesterdayUtc,
    ]);
    $c->db->pdo()->prepare("UPDATE leads SET call_status = 'Not Received', updated_at = ? WHERE id = ?")->execute([$yesterdayUtc, $fpMissed]);
    $fpPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Field Payment'], [], [], []));
    $t->assertTrue((bool) preg_match('/href="([^"]*stage=Not\+Received[^"]*)"[^>]*>\s*<div class="hr-report-label[^"]*">CALL NOT RECEIVED<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $fpPage->body(), $mFpMissed));
    $t->assertSame(1, (int) $mFpMissed[2], 'Field Payment CALL NOT RECEIVED must reflect all-time Not Received when viewing All time');

    // 2b. Non-HR Today filter includes a lead created yesterday that was called today, and Accounts stats count answered calls
    $rtoId = (int) $c->deptRepo->findByName('RTO')['id'];
    $rtoLead = (int) $c->ingestionService->ingest(['name' => 'RTO Yesterday Lead Called Today', 'phone' => '9899002301', 'source' => 'Other Data', 'department' => 'RTO'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET created_at = ?, department_stage = 'Agree to Order Receive' WHERE id = ?")->execute([$yesterdayUtc, $rtoLead]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'rto_today_call_1',
        'lead_id' => $rtoLead,
        'department_id' => $rtoId,
        'to_number' => '+919899002301',
        'status' => 'completed',
        'duration_seconds' => 30,
        'started_at' => $todayUtc,
    ]);
    $rtoTodayBoard = $c->leadRepo->salesParcelBoardCounts(['department_id' => $rtoId, 'department_name' => 'RTO', 'date_preset' => 'today']);
    $t->assertSame(1, $rtoTodayBoard['total_data'], 'RTO Today filter must include lead created yesterday and called today');
    $t->assertSame(1, $rtoTodayBoard['call_received'], 'RTO Today Call Received must include Agree to Order Receive / completed call');

    // 3. HR Interview: clicking another stage pill must NOT zero out Today Interview Done card
    $candDone = (int) $c->ingestionService->ingest(['name' => 'Done Today Cand', 'phone' => '9899003101', 'source' => 'Other Data', 'department' => 'HR Interview'], false)['lead_id'];
    $c->interviewRepo->syncStageFromLead($candDone, 'Completed');
    $candCancel = (int) $c->ingestionService->ingest(['name' => 'Cancelled Cand', 'phone' => '9899003102', 'source' => 'Other Data', 'department' => 'HR Interview'], false)['lead_id'];
    $c->interviewRepo->syncStageFromLead($candCancel, 'Cancelled');
    $intCancelledPage = $kernel->handle(new Request('GET', '/department', ['name' => 'HR Interview', 'stage' => 'Cancelled'], [], [], []));
    $t->assertTrue((bool) preg_match('/<div class="hr-report-label[^"]*">Today Interview Done<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $intCancelledPage->body(), $mDoneCard));
    $t->assertSame(1, (int) $mDoneCard[1], 'Today Interview Done card must stay 1 when viewing Cancelled stage');

    // 4. OpenAiCallAnalysisService classifies Field Payment, Final Customer Sales, B2B Order, RTO cleanly
    $aiCases = [
        ['Field Payment', '9899004101', 'Customer paid via UPI today, order confirmed', 'Interview Interested', 'Call Received', 'Order Done'],
        ['Final Customer Sales', '9899004102', 'Kal follow up karke confirm karenge', 'Interview Interested', 'Call Received', 'Next Follow-up'],
        ['B2B Order', '9899004103', 'Aaj final dispatch kar dijiye bulk order', 'Interview Interested', 'Call Received', 'Today Final'],
        ['RTO', '9899004104', 'Customer said agree hai parcel receive kar lenge', 'Interview Interested', 'Call Received', 'Agree to Order Receive'],
    ];
    foreach ($aiCases as $idx => [$dept, $phone, $transcript, $aiOutcome, $expectedCallStatus, $expectedStage]) {
        $lid = (int) $c->ingestionService->ingest(['name' => 'AI ' . $dept, 'phone' => $phone, 'source' => 'Other Data', 'department' => $dept], false)['lead_id'];
        $did = (int) $c->deptRepo->findByName($dept)['id'];
        $provId = 'ai_cons_' . $idx;
        $c->db->pdo()->prepare('UPDATE leads SET vozon_call_id = ? WHERE id = ?')->execute([$provId, $lid]);
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => $provId,
            'lead_id' => $lid,
            'department_id' => $did,
            'to_number' => '+91' . $phone,
            'status' => 'completed',
            'duration_seconds' => 60,
            'transcription' => $transcript,
            'started_at' => $todayUtc,
        ]);
        $svc = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', static function () use ($aiOutcome, $transcript): array {
            $interest = $aiOutcome === 'Not Interested' ? 'not_interested' : ($aiOutcome === 'Interview Interested' ? 'interested' : 'unclear');
            return [
                'status' => 'completed',
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => $transcript,
                            'interest' => $interest,
                            'interview_ready' => $interest === 'interested' ? 'yes' : 'no',
                            'reason' => 'confirmed',
                            'candidate_name' => '',
                            'city' => '',
                            'branch' => '',
                            'interview_notes' => '',
                            'slot_agreed' => false,
                            'interview_date' => '',
                            'interview_time' => '',
                            'feedback_status' => '',
                        ]),
                    ]],
                ]],
            ];
        });
        $svc->processPending(5);
        $updated = $c->leadRepo->findById($lid);
        $t->assertSame($expectedCallStatus, $updated['call_status'], $dept . ' call_status must not store Interview Interested');
        $t->assertSame($expectedStage, $updated['department_stage'], $dept . ' stage must match analyzed outcome');
    }
});

$t->run('Blocked jobs never starve ready departments and billing-delayed jobs resume immediately on release', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    [$c] = makeTestContainer($root, $vozon);
    $fpDept = $c->deptRepo->findByName('Field Payment');
    $hrDept = $c->deptRepo->findByName('HR Calling');
    $c->deptRepo->updateSettings((int) $fpDept['id'], '00:00', '23:59', '', true);
    $c->deptRepo->updateSettings((int) $hrDept['id'], '00:00', '23:59', 'agent_hr_live', true);

    // Queue 12 blocked Field Payment jobs ahead of 1 ready HR Calling job
    for ($i = 0; $i < 12; $i++) {
        $lid = (int) $c->ingestionService->ingest(['name' => 'Blocked FP ' . $i, 'phone' => '98765000' . sprintf('%02d', $i), 'source' => 'Other Data', 'department' => 'Field Payment'], true)['lead_id'];
        $t->assertTrue($lid > 0);
    }
    $hrReady = (int) $c->ingestionService->ingest(['name' => 'Ready HR Behind Blocked', 'phone' => '9876500099', 'source' => 'Other Data', 'department' => 'HR Calling'], true)['lead_id'];
    $res = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $res['sent'], 'Ready HR Calling job must dispatch even with 12 blocked jobs ahead of it');
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE status = 'queued'");

    // Simulate a billing/balance failure -> must requeue with short backoff (not permanent failed)
    $vozon->failNextOutbound = true;
    $vozon->nextError = 'Insufficient account balance. Please recharge credits.';
    $hrBilling = (int) $c->ingestionService->ingest(['name' => 'HR Billing Retry', 'phone' => '9876500088', 'source' => 'Other Data', 'department' => 'HR Calling'], true)['lead_id'];
    $bRes = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(0, $bRes['sent']);
    $jobRow = $c->db->pdo()->query("SELECT status, run_after FROM outbound_call_jobs WHERE lead_id = {$hrBilling} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $jobRow['status'], 'Balance error must keep job queued instead of failing permanently');

    // Also insert a recent balance-failed job and a future Feedback job, then call releaseDelayedJobs()
    $hrPrevFail = (int) $c->ingestionService->ingest(['name' => 'HR Prev Balance Fail', 'phone' => '9876500077', 'source' => 'Other Data', 'department' => 'HR Calling'], false)['lead_id'];
    $c->jobRepo->enqueue($hrPrevFail, (int) $hrDept['id'], null, 'auto:bal_fail_test', 'auto_new_lead', 1);
    $c->db->pdo()->prepare("UPDATE outbound_call_jobs SET status = 'failed', last_error = 'Insufficient balance' WHERE lead_id = ?")->execute([$hrPrevFail]);

    $fbLead = (int) $c->ingestionService->ingest(['name' => 'Feedback Future', 'phone' => '9876500066', 'source' => 'Other Data', 'department' => 'Feedback'], false)['lead_id'];
    $fbDept = $c->deptRepo->findByName('Feedback');
    $future3h = Clock::utcAfterSeconds(10800);
    $c->jobRepo->enqueue($fbLead, (int) $fbDept['id'], null, 'auto:fb_delay_test', 'feedback_after_completion', 3, $future3h);

    $released = $c->jobRepo->releaseDelayedJobs();
    $t->assertTrue($released >= 2, 'releaseDelayedJobs must wake both delayed queued and balance-failed jobs');
    $fbAfter = $c->db->pdo()->query("SELECT run_after FROM outbound_call_jobs WHERE lead_id = {$fbLead} LIMIT 1")->fetchColumn();
    $t->assertSame($future3h, $fbAfter, 'releaseDelayedJobs must preserve Feedback 3-hour post-delivery delay');

    // Now balance is recharged -> first HR job dispatches immediately; completing it lets the second dispatch
    $vozon->failNextOutbound = false;
    $vozon->nextError = '';
    $afterRecharge1 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $afterRecharge1['sent'], 'First previously balance-blocked HR job must dispatch immediately after recharge');
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE status = 'queued'");
    $c->jobRepo->releaseConcurrencyWaitingJobs((int) $hrDept['id']);
    $afterRecharge2 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $afterRecharge2['sent'], 'Second previously balance-blocked HR job must dispatch once first completes');
});

$t->run('Sales calling reconciles unqueued leads, dispatches fairly alongside HR backlog, and exposes Sync & Dispatch', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_live', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_1', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_live', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('sales_sync_admin', 'salessync@test.local', 'Sales Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('sales_sync_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $hrDept = $c->deptRepo->findByName('HR Calling');
    $salesDept = $c->deptRepo->findByName('Sales');
    $c->deptRepo->updateSettings((int) $hrDept['id'], '00:00', '23:59', 'agent_hr_live', true);
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', 'agent_sales_live', true);

    // 1. Backlog of 12 HR Calling leads queued ahead of 1 unqueued Sales lead without order_id
    for ($i = 0; $i < 12; $i++) {
        $c->ingestionService->ingest(['name' => 'HR Backlog ' . $i, 'phone' => '98711000' . sprintf('%02d', $i), 'source' => 'Other Data', 'department' => 'HR Calling'], true);
    }
    $salesLeadId = (int) $c->ingestionService->ingest(['name' => 'Unqueued Sales', 'phone' => '9871100099', 'source' => 'Other Data', 'department' => 'Sales'], false)['lead_id'];
    $queuedBefore = (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id = {$salesLeadId}")->fetchColumn();
    $t->assertSame(0, $queuedBefore);

    // Simulate Sales lead eligible for auto-call via reconcile (no order_id needed)
    $c->db->pdo()->prepare("UPDATE leads SET custom_fields_json = '{}' WHERE id = ?")->execute([$salesLeadId]);
    $c->orderAutomationService->reconcile(50);
    $queuedAfter = (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id = {$salesLeadId} AND status = 'queued'")->fetchColumn();
    $t->assertSame(1, $queuedAfter, 'OrderAutomationService::reconcile must enqueue unqueued Sales lead without order_id');

    // 2. Fair dispatch of batchSize=4 must send 1 HR Calling + 1 Sales (respecting max 1 per agent and max 2 workspace)
    $disp = $c->dispatchService->dispatchDueJobs(4);
    $t->assertSame(2, $disp['sent']);
    $sentDepts = array_map(static fn (array $req): string => (string) ($req['metadata']['department'] ?? ''), $vozon->outboundRequests);
    $t->assertTrue(in_array('HR Calling', $sentDepts, true) && in_array('Sales', $sentDepts, true), 'Sales and HR Calling must dispatch 1 each fairly within per-agent/workspace caps');

    // 3. Sales UI renders Sync & Dispatch button
    $salesPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $salesPage->status());
    $t->assertTrue(str_contains($salesPage->body(), 'Sync &amp; Dispatch'), 'Sales workspace must render Sync & Dispatch button');
});

$t->run('Final Customer Sales classifies laptop buyers as Interested, extracts product/budget/requirement into Details, and renders all Update Status options in top filter dropdown', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('fc_admin', 'fc@test.local', 'FC Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('fc_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $fcDept = $c->deptRepo->findByName('Final Customer Sales');
    $fcId = (int) $fcDept['id'];
    $leadId = (int) $c->ingestionService->ingest([
        'name' => 'Laptop Buyer',
        'phone' => '9876512345',
        'source' => 'Other Data',
        'department' => 'Final Customer Sales',
    ], true)['lead_id'];
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE lead_id = {$leadId} AND status = 'queued'")->fetchColumn(), 'Final Customer Sales must queue calling without order_id');

    $provId = 'fc_laptop_call_1';
    $c->db->pdo()->prepare('UPDATE leads SET vozon_call_id = ? WHERE id = ?')->execute([$provId, $leadId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => $provId,
        'lead_id' => $leadId,
        'department_id' => $fcId,
        'to_number' => '+919876512345',
        'status' => 'completed',
        'duration_seconds' => 95,
        'recording_url' => 'https://api.vozon.in/recordings/fc_laptop_call_1.mp3',
        'transcription' => "Agent: Laptop chahiye aapko?\nCustomer: Haan Dell i5 laptop lena hai, budget 28000 hai, showroom aaunga dekhne.",
        'started_at' => Clock::utcNow(),
    ]);

    $prompts = [];
    $svc = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', static function (array $body) use (&$prompts): array {
        $prompts[] = (string) ($body['input'][0]['content'] ?? '');
        return [
            'status' => 'completed',
            'output' => [[
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'summary' => 'Customer wants to buy a Dell i5 laptop within 28000 budget and visit showroom.',
                        'interest' => 'interested',
                        'interview_ready' => 'unclear',
                        'reason' => 'Buyer asked about Dell i5 pricing and showroom visit.',
                        'candidate_name' => 'Ramesh Laptop Buyer',
                        'city' => 'Jaipur',
                        'branch' => '',
                        'interview_notes' => 'Dell i5 budget 28k showroom visit',
                        'slot_agreed' => false,
                        'interview_date' => '',
                        'interview_time' => '',
                        'feedback_status' => '',
                        'interested_product' => 'Dell i5 Laptop',
                        'budget' => '28000',
                        'customer_requirement' => 'Showroom visit for Dell i5 laptop under 28k',
                    ]),
                ]],
            ]],
        ];
    });
    $t->assertSame(1, $svc->processPending(5));
    $t->assertTrue(str_contains($prompts[0] ?? '', 'Final Customer Sales customer phone call'), 'Final Customer Sales must use customer sales analysis prompt');

    $updated = $c->leadRepo->findById($leadId);
    $t->assertSame('Call Received', $updated['call_status']);
    $t->assertSame('Interested', $updated['department_stage'], 'Laptop buyer must move to Interested stage');
    $cf = json_decode((string) ($updated['custom_fields_json'] ?? '{}'), true) ?: [];
    $t->assertSame('Dell i5 Laptop', $cf['interested_product'] ?? '');
    $t->assertSame('28000', $cf['budget'] ?? '');
    $t->assertTrue(str_contains((string) ($updated['ai_notes'] ?? ''), 'Dell i5'));

    $page = $kernel->handle(new Request('GET', '/department', ['name' => 'Final Customer Sales'], [], [], []));
    $t->assertSame(200, $page->status());
    $body = $page->body();
    $t->assertTrue(str_contains($body, 'INTERESTED') && str_contains($body, 'Dell i5 Laptop'), 'Final Customer Sales must show Interested card and product badge');
    $t->assertTrue(str_contains($body, 'Update Status Stages') && str_contains($body, 'option value="Interested"'), 'Top filter dropdown must include all Update Status options');
    $t->assertTrue(str_contains($body, 'fc_laptop_call_1.mp3') && str_contains($body, 'data-view-transcript'), 'Details button and recording audio must render');
});

$t->run('Agent Setup saves per-department Retry Attempts and Retry After gap and drives automatic AI calling retries', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_retry', 'name' => 'Sales Retry Agent', 'status' => 'Live', 'phone' => '+918071583099'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_retry', 'number' => '+918071583099', 'direction' => 'Both', 'agent_id' => 'agent_sales_retry', 'agent_name' => 'Sales Retry Agent', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('retry_admin', 'retry@test.local', 'Retry Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('retry_admin', 'VeryStrongPass123!', '127.0.0.1');
    $csrf = CsrfGuard::token();
    $kernel = new AppKernel($c);

    // 1. Agent Setup page renders Retry Attempts and Retry After controls for departments
    $settingsPage = $kernel->handle(new Request('GET', '/department-settings', [], [], [], []));
    $t->assertSame(200, $settingsPage->status());
    $t->assertTrue(str_contains($settingsPage->body(), 'Retry Attempts') && str_contains($settingsPage->body(), 'Retry After'), 'Agent Setup must show Retry Attempts and Retry After columns');

    // 2. Save Sales with Retry Attempts = 2, Retry After = 30 Minutes; HR Calling with Retry Attempts = 3, Retry After = 2 Hours
    $depts = $c->deptRepo->allEnabledWithCounts();
    $post = [
        '_csrf' => $csrf,
        'name' => [],
        'calling_start_hour' => [],
        'calling_start_minute' => [],
        'calling_start_ampm' => [],
        'calling_end_hour' => [],
        'calling_end_minute' => [],
        'calling_end_ampm' => [],
        'agent_id' => [],
        'auto_call_enabled' => [],
        'auto_retry_attempts' => [],
        'auto_retry_delay_value' => [],
        'auto_retry_delay_unit' => [],
    ];
    foreach ($depts as $i => $d) {
        $dName = (string) $d['name'];
        $post['name'][$i] = $dName;
        $post['calling_start_hour'][$i] = '09';
        $post['calling_start_minute'][$i] = '00';
        $post['calling_start_ampm'][$i] = 'AM';
        $post['calling_end_hour'][$i] = '09';
        $post['calling_end_minute'][$i] = '00';
        $post['calling_end_ampm'][$i] = 'PM';
        $post['agent_id'][$i] = $dName === 'Sales' ? 'agent_sales_retry' : (string) $d['vozon_agent_id'];
        $post['auto_call_enabled'][$i] = '1';
        $post['auto_retry_attempts'][$i] = $dName === 'Sales' ? '2' : ($dName === 'HR Calling' ? '3' : '1');
        $post['auto_retry_delay_value'][$i] = $dName === 'Sales' ? '30' : ($dName === 'HR Calling' ? '2' : '60');
        $post['auto_retry_delay_unit'][$i] = $dName === 'HR Calling' ? 'hours' : 'minutes';
    }
    $saveResp = $kernel->handle(new Request('POST', '/department-settings', [], $post, [], []));
    $t->assertSame(302, $saveResp->status());

    $salesAfter = $c->deptRepo->findByName('Sales');
    $hrAfter = $c->deptRepo->findByName('HR Calling');
    $t->assertSame(2, (int) $salesAfter['auto_retry_attempts']);
    $t->assertSame(30, (int) $salesAfter['auto_retry_delay_minutes']);
    $t->assertSame(3, (int) $hrAfter['auto_retry_attempts']);
    $t->assertSame(120, (int) $hrAfter['auto_retry_delay_minutes']);

    // 3. New automatic lead uses department retry config (max_attempts = 1 + retry_attempts) and schedules 30-min retry on no-answer
    $c->deptRepo->updateSettings((int) $salesAfter['id'], '00:00', '23:59', 'agent_sales_retry', true, 2, 30);
    $leadId = (int) $c->ingestionService->ingest(['name' => 'Retry Sales Lead', 'phone' => '9876543200', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $job = $c->db->pdo()->query("SELECT * FROM outbound_call_jobs WHERE lead_id = {$leadId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame(3, (int) $job['max_attempts'], 'Auto job max_attempts must reflect 1 initial + 2 configured retries');

    // Dispatch first attempt -> simulate missed (no-answer) call synced from Vozon -> auto_retry queued ~30 min later
    $disp = $c->dispatchService->dispatchDueJobs(5);
    $t->assertSame(1, $disp['sent']);
    $provCallId = (string) $c->db->pdo()->query("SELECT vozon_call_id FROM leads WHERE id = {$leadId}")->fetchColumn();
    $whPayload = [
        'event' => 'call.completed',
        'call' => [
            'id' => $provCallId,
            'agentId' => 'agent_sales_retry',
            'status' => 'no-answer',
            'duration' => 0,
            'to' => '+919876543200',
            'startedAt' => Clock::utcNow(),
            'metadata' => ['leadId' => (string) $leadId, 'department' => 'Sales'],
        ],
    ];
    $c->syncService->processWebhook($whPayload, (string) json_encode($whPayload), 'retry-wh-1');
    $retryJob = $c->db->pdo()->query("SELECT * FROM outbound_call_jobs WHERE lead_id = {$leadId} AND trigger_type = 'auto_retry' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertTrue(is_array($retryJob) && $retryJob['status'] === 'queued', 'Unanswered automatic call must enqueue auto_retry job');
    $diffSec = strtotime((string) $retryJob['run_after'] . ' UTC') - time();
    $t->assertTrue($diffSec >= 1700 && $diffSec <= 1900, 'Retry After 30 minutes must schedule run_after ~1800s ahead');
});

$t->run('Sales queue summary separates ready queued jobs from uncertain timeouts and Vozon sync auto-resolves uncertain jobs', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_live', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_1', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_live', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('sales_q_admin', 'salesq@test.local', 'Sales Q Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('sales_q_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesDept = $c->deptRepo->findByName('Sales');
    $salesId = (int) $salesDept['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_live', true);

    // 1. Create 2 queued jobs (ready, empty last_error) and 2 uncertain jobs (provider timeout)
    $lQueued1 = (int) $c->ingestionService->ingest(['name' => 'Ready Sales 1', 'phone' => '9876501101', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $lQueued2 = (int) $c->ingestionService->ingest(['name' => 'Ready Sales 2', 'phone' => '9876501102', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $lPlaced = (int) $c->ingestionService->ingest(['name' => 'Uncertain Placed', 'phone' => '9876501103', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $lMissing = (int) $c->ingestionService->ingest(['name' => 'Uncertain Missing', 'phone' => '9876501104', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];

    $past2m = Clock::utcAfterSeconds(-120);
    $c->db->pdo()->prepare("UPDATE outbound_call_jobs SET status = 'uncertain', attempts = 1, last_error = 'Provider timeout; verify Vozon history before retry.', updated_at = ? WHERE lead_id IN (?, ?)")
        ->execute([$past2m, $lPlaced, $lMissing]);

    $summary = $c->jobRepo->departmentQueueSummary($salesId);
    $t->assertSame(2, $summary['queued']);
    $t->assertSame(2, $summary['uncertain']);
    $t->assertSame('', $summary['waiting_reason'], 'Ready queued jobs must not inherit old uncertain timeout error as waiting_reason');
    $t->assertSame('Provider timeout; verify Vozon history before retry.', $summary['uncertain_reason']);

    $salesPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $salesPage->status());
    $t->assertTrue(!str_contains($salesPage->body(), 'Queue status (') && !str_contains($salesPage->body(), 'Timeout verification ('), 'Sales page must stay clean without noisy Queue status or Timeout yellow banners');

    // 2. Vozon history contains the answered call for lPlaced, and does NOT contain any call for lMissing
    $vozon->listedCallsByAgent['agent_sales_live'] = [[
        'id' => 'vz_uncertain_placed_1',
        'agentId' => 'agent_sales_live',
        'status' => 'completed',
        'durationSeconds' => 35,
        'recordingUrl' => 'https://cdn.vozon.ai/recordings/vz_uncertain_placed_1.mp3',
        'transcript' => [['role' => 'user', 'text' => 'Yes tell me about the laptop offer']],
        'callerNumber' => '+918071583002',
        'calledNumber' => '+919876501103',
        'startedAt' => gmdate('c'),
        'metadata' => ['leadId' => (string) $lPlaced, 'department' => 'Sales'],
    ]];
    $vozon->detailCalls['vz_uncertain_placed_1'] = $vozon->listedCallsByAgent['agent_sales_live'][0];

    $syncRes = $c->syncService->syncIncremental(true);
    $t->assertTrue($syncRes['success']);

    $placedJob = $c->db->pdo()->query("SELECT status, provider_call_id, last_error FROM outbound_call_jobs WHERE lead_id = {$lPlaced} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('accepted', $placedJob['status'], 'Uncertain job found in Vozon history must resolve to accepted');
    $t->assertSame('vz_uncertain_placed_1', $placedJob['provider_call_id']);

    $missingJob = $c->db->pdo()->query("SELECT status, last_error FROM outbound_call_jobs WHERE lead_id = {$lMissing} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $missingJob['status'], 'Uncertain job absent from Vozon history after sync must requeue cleanly');

    $summaryAfter = $c->jobRepo->departmentQueueSummary($salesId);
    $t->assertSame(0, $summaryAfter['uncertain'], 'All uncertain jobs must be resolved after full Vozon sync');
    $t->assertSame(3, $summaryAfter['queued'], '2 ready + 1 requeued job must now be queued');
});

$t->run('Sales workspace renders HR-style activity cards and filters accurately by sub_type, stage, origin, and custom order search', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_ui', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_ui', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_ui', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('sales_ui_admin', 'salesui@test.local', 'Sales UI Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('sales_ui_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesDept = $c->deptRepo->findByName('Sales');
    $salesId = (int) $salesDept['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_ui', true);

    $lFailed = (int) $c->ingestionService->ingest([
        'name' => 'Rahul Sales Failed',
        'phone' => '9876599101',
        'source' => 'Client CRM',
        'department' => 'Sales',
        'custom_fields' => [
            'order_id' => 'ORD-MAC-901',
            'interested_product' => 'MacBook Air M2',
        ],
    ], false, null, 'api', '127.0.0.1', null, 'crm')['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET call_status = 'Call Failed', vozon_call_id = 'vz_sales_fail_1' WHERE id = ?")->execute([$lFailed]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_sales_fail_1',
        'lead_id' => $lFailed,
        'department_id' => $salesId,
        'agent_id' => 'agent_sales_ui',
        'agent_name' => 'Sales +Order Failed',
        'from_number' => '+918071583002',
        'to_number' => '+919876599101',
        'direction' => 'outbound',
        'status' => 'failed',
        'duration_sec' => 0,
        'started_at' => Clock::utcNow(),
    ]);

    $lOrderDone = (int) $c->ingestionService->ingest([
        'name' => 'Priya Order Done',
        'phone' => '9876599102',
        'source' => 'Other Data',
        'department' => 'Sales',
        'department_stage' => 'Order Done',
        'custom_fields' => [
            'lead_type' => 'Failed Payment',
        ],
    ], false, null, 'admin', '127.0.0.1', null, 'manual')['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Order Done', call_status = 'Call Received' WHERE id = ?")->execute([$lOrderDone]);

    // 1. Default Sales page renders HR-style cards and omits HR-only Interview Interested option
    $page = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $page->status());
    $html = $page->body();
    $t->assertTrue(str_contains($html, 'class="call-log-card hr-activity-card hr-candidate-card'), 'Sales must use HR-style horizontal card layout');
    $t->assertTrue(str_contains($html, 'Update Status'), 'Sales card must render Update Status popover trigger');
    $t->assertTrue(str_contains($html, 'Notes / नोट्स'), 'Sales card must render Notes / नोट्स label');
    $t->assertTrue(str_contains($html, 'Call Audio'), 'Sales card must render Call Audio section');
    $t->assertTrue(str_contains($html, 'Latest call: vz_sales_fail_1'), 'Sales card must render latest provider call ID');
    $t->assertTrue(!str_contains($html, 'value="Interview Interested"'), 'Sales stage filter dropdown must not show HR-only Interview Interested option');

    // 2. Search by custom field value (order_id / product) finds exact record
    $searchPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales', 'q' => 'MacBook Air M2'], [], [], []));
    $t->assertTrue(str_contains($searchPage->body(), 'Rahul Sales Failed'), 'Search by custom field product must match Rahul');
    $t->assertTrue(!str_contains($searchPage->body(), 'Priya Order Done'), 'Search by custom field product must exclude Priya');

    // 3. Call Failed filter isolates only Call Failed lead; sub_type=Failed Payment isolates Failed Payment lead
    $failedPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales', 'stage' => 'Call Failed'], [], [], []));
    $t->assertTrue(str_contains($failedPage->body(), 'Rahul Sales Failed'), 'Call Failed filter must match Rahul');
    $t->assertTrue(!str_contains($failedPage->body(), 'Priya Order Done'), 'Call Failed filter must exclude Priya');

    $fpPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales', 'sub_type' => 'Failed Payment', 'origin' => 'manual', 'crm' => '1'], [], [], []));
    $t->assertTrue(str_contains($fpPage->body(), 'Priya Order Done'), 'Explicit origin=manual must override crm=1');
    $t->assertTrue(!str_contains($fpPage->body(), 'Rahul Sales Failed'), 'Failed Payment + manual must exclude Rahul');
});

$t->run('Long 9-minute HR calls enrich delayed transcripts via syncQuickRecent and AI classifies all departments accurately', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [['id' => 'agent_hr_live', 'name' => 'AI HR CALLING', 'status' => 'Live', 'phone' => '+918071583001']];
    $vozon->phoneNumbers = [['id' => 'pn_hr_1', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'agent_hr_live', 'agent_name' => 'AI HR CALLING', 'status' => 'Ready']];
    [$c] = makeTestContainer($root, $vozon);

    $hrDept = $c->deptRepo->findByName('HR Calling');
    $hrId = (int) $hrDept['id'];
    $c->deptRepo->updateSettings($hrId, '00:00', '23:59', 'agent_hr_live', true);

    // 1. A 9-minute (540s) HR call was initially persisted without a transcript (completed 9 min after started_at)
    $started9mAgo = Clock::utcAfterSeconds(-540);
    $lead9m = (int) $c->ingestionService->ingest(['name' => 'Vikram 9m Cand', 'phone' => '9876548901', 'source' => 'Job FB Data', 'department' => 'HR Calling'], false)['lead_id'];
    $localCallId = $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_9min_call_1',
        'lead_id' => $lead9m,
        'department_id' => $hrId,
        'agent_id' => 'agent_hr_live',
        'agent_name' => 'AI HR CALLING',
        'to_number' => '+919876548901',
        'status' => 'completed',
        'duration_sec' => 540,
        'started_at' => $started9mAgo,
    ]);
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'vz_9min_call_1', call_status = 'Call Received' WHERE id = ?")->execute([$lead9m]);
    $c->db->pdo()->prepare('UPDATE calls SET updated_at = ? WHERE id = ?')->execute([Clock::utcAfterSeconds(-20), $localCallId]);

    $vozon->listedCallsByAgent['agent_hr_live'] = [[
        'id' => 'vz_9min_call_1',
        'agentId' => 'agent_hr_live',
        'status' => 'completed',
        'durationSeconds' => 540,
        'to' => '+919876548901',
        'startedAt' => $started9mAgo,
    ]];
    $longPadding = str_repeat("Assistant: Salary aur role discuss kar rahe hain.\nUser: Ji sir samajh gaya.\n", 260); // > 24,000 chars
    $closingHinglish = $longPadding . "User: Hanji sir main interested hu, interview dene kal Azad Nagar aa jaunga 11 baje.\n";
    $vozon->detailCalls['vz_9min_call_1'] = [
        'id' => 'vz_9min_call_1',
        'agentId' => 'agent_hr_live',
        'status' => 'completed',
        'durationSeconds' => 540,
        'recordingUrl' => 'https://cdn.vozon.ai/recordings/vz_9min_call_1.mp3',
        'transcript' => $closingHinglish,
        'startedAt' => $started9mAgo,
    ];

    $syncRes = $c->syncService->syncQuickRecent(20, 10, 10);
    $t->assertTrue($syncRes['success']);
    $leadAfterSync = $c->leadRepo->findById($lead9m);
    $t->assertSame('Interview Interested', $leadAfterSync['call_status'], '9-minute call delayed transcript must sync cleanly and classify Hinglish interest');
    $t->assertSame('HR Interview', $leadAfterSync['department_name'], 'Interested 9-minute HR candidate must move to HR Interview');

    // 2. Head+tail truncation & cross-department recommended_stage without matching agent script words
    $capturedBodies = [];
    $rtoId = (int) $c->deptRepo->findByName('RTO')['id'];
    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $fbId = (int) $c->deptRepo->findByName('Feedback')['id'];
    $rtoLead = (int) $c->ingestionService->ingest(['name' => 'RTO Buyer', 'phone' => '9876548902', 'source' => 'Client CRM', 'department' => 'RTO'], false)['lead_id'];
    $parcelLead = (int) $c->ingestionService->ingest(['name' => 'Parcel Buyer', 'phone' => '9876548903', 'source' => 'Client CRM', 'department' => 'Parcel'], false)['lead_id'];
    $fbLead = (int) $c->ingestionService->ingest(['name' => 'FB Buyer', 'phone' => '9876548904', 'source' => 'Client CRM', 'department' => 'Feedback'], false)['lead_id'];

    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'ai_9m_hr' WHERE id = ?")->execute([$lead9m]);
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'ai_9m_hr', 'lead_id' => $lead9m, 'department_id' => $hrId, 'to_number' => '+919876548901', 'status' => 'completed', 'duration_sec' => 540, 'transcription' => $closingHinglish, 'started_at' => Clock::utcNow()]);
    // Notice agent asks "cancel karna chahte hain ya receive?" while user clearly agrees to receive!
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'ai_rto_1' WHERE id = ?")->execute([$rtoLead]);
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'ai_rto_1', 'lead_id' => $rtoLead, 'department_id' => $rtoId, 'to_number' => '+919876548902', 'status' => 'completed', 'duration_sec' => 45, 'transcription' => "Assistant: Kya aap order cancel karna chahte hain ya receive?\nUser: Nahi cancel mat karo, main parcel receive kar lunga.", 'started_at' => Clock::utcNow()]);
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'ai_parcel_1' WHERE id = ?")->execute([$parcelLead]);
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'ai_parcel_1', 'lead_id' => $parcelLead, 'department_id' => $parcelId, 'to_number' => '+919876548903', 'status' => 'completed', 'duration_sec' => 40, 'transcription' => "Assistant: Aapka parcel on the way hai.\nUser: Box damaged lag raha hai aur address galat hai.", 'started_at' => Clock::utcNow()]);
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'ai_fb_1' WHERE id = ?")->execute([$fbLead]);
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'ai_fb_1', 'lead_id' => $fbLead, 'department_id' => $fbId, 'to_number' => '+919876548904', 'status' => 'completed', 'duration_sec' => 50, 'transcription' => "User: Laptop screen pe scratch hai product issue hai.", 'started_at' => Clock::utcNow()]);

    $aiSvc = new \LeadOps\Services\OpenAiCallAnalysisService(
        $c->db->pdo(),
        $c->logger,
        'test-key',
        'gpt-4.1-mini',
        static function (array $body) use (&$capturedBodies, $t): array {
            $capturedBodies[] = $body;
            $prompt = (string) ($body['input'][0]['content'] ?? '');
            $txt = (string) ($body['input'][2]['content'] ?? '');
            if (str_contains($prompt, 'HR recruitment')) {
                $t->assertTrue(str_contains($txt, 'kal Azad Nagar aa jaunga'), 'Long 9-minute call truncation must preserve the closing tail');
                $payload = ['summary' => 'Candidate agreed for interview at Azad Nagar tomorrow 11 AM', 'interest' => 'interested', 'interview_ready' => 'yes', 'reason' => 'Agreed to visit', 'candidate_name' => '', 'city' => '', 'branch' => 'Azad Nagar', 'interview_notes' => 'Ready at 11 AM', 'slot_agreed' => true, 'interview_date' => Clock::istTodayDate(), 'interview_time' => '11:00', 'recommended_stage' => 'Interview Interested'];
            } elseif (str_contains($prompt, 'Analyze an RTO')) {
                $payload = ['summary' => 'Customer agreed to receive RTO delivery', 'interest' => 'interested', 'interview_ready' => 'unclear', 'reason' => 'Customer agreed to receive', 'candidate_name' => '', 'city' => '', 'branch' => '', 'interview_notes' => '', 'slot_agreed' => false, 'interview_date' => '', 'interview_time' => '', 'recommended_stage' => 'Agree to Order Receive', 'feedback_status' => '', 'interested_product' => '', 'budget' => '', 'customer_requirement' => 'Agree to receive parcel'];
            } elseif (str_contains($prompt, 'Analyze a Parcel')) {
                $payload = ['summary' => 'Customer reported damaged box and wrong address', 'interest' => 'unclear', 'interview_ready' => 'unclear', 'reason' => 'Damage/address issue', 'candidate_name' => '', 'city' => '', 'branch' => '', 'interview_notes' => '', 'slot_agreed' => false, 'interview_date' => '', 'interview_time' => '', 'recommended_stage' => 'Other Problem', 'feedback_status' => ''];
            } else {
                $payload = ['summary' => 'Customer reported product scratch issue', 'interest' => 'unclear', 'interview_ready' => 'unclear', 'reason' => 'Product issue', 'candidate_name' => '', 'city' => '', 'branch' => '', 'interview_notes' => '', 'slot_agreed' => false, 'interview_date' => '', 'interview_time' => '', 'recommended_stage' => 'Product Related Problem', 'feedback_status' => ''];
            }
            return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($payload)]]]]];
        },
        $c->interviewRepo
    );
    $processed = $aiSvc->processPending(20);
    $t->assertSame(5, $processed);
    $t->assertSame('Agree to Order Receive', $c->leadRepo->findById($rtoLead)['department_stage'], 'RTO AI must not get fooled by agent script word cancel');
    $t->assertSame('Other Problem', $c->leadRepo->findById($parcelLead)['department_stage'], 'Parcel AI must classify reported delivery/damage issues');
    $t->assertSame('Product Related Problem', $c->leadRepo->findById($fbLead)['department_stage'], 'Feedback AI must classify Product Related Problem stage');
});

$t->run('Sales enforces 7:00 PM to 9:00 AM IST intake, dashboard visibility, and calling window while excluding daytime data', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_night', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_night', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_night', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('sales_win_admin', 'saleswin@test.local', 'Sales Win Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('sales_win_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    try {
        // 1. Default seeded/migrated Sales window must be 19:00 - 09:00 IST (7:00 PM - 9:00 AM IST)
        $salesDept = $c->deptRepo->findByName('Sales');
        $salesId = (int) $salesDept['id'];
        $t->assertSame('19:00', (string) $salesDept['calling_start'], 'Default Sales calling_start must be 19:00 IST');
        $t->assertSame('09:00', (string) $salesDept['calling_end'], 'Default Sales calling_end must be 09:00 IST');
        $c->deptRepo->updateSettings($salesId, '19:00', '09:00', 'agent_sales_night', true);

        $salesKey = $c->apiKeyRepo->create('Sales Night API', $salesId, 'Client CRM', ['leads:ingest'], 200, $uid);
        $parcelKey = $c->apiKeyRepo->create('Parcel Anytime API', (int) $c->deptRepo->findByName('Parcel')['id'], 'Client CRM', ['leads:ingest'], 200, $uid);

        // Insert a legacy daytime Sales lead (created at 14:30 IST = 09:00 UTC) directly to verify dashboard/queue filtering
        Clock::setTestNowUtc('2026-12-21 09:00:00');
        $legacyDayId = $c->leadRepo->create([
            'department_id' => $salesId,
            'source' => 'Client CRM',
            'name' => 'Daytime Legacy Sales',
            'phone_raw' => '9876509001',
            'phone_e164' => '+919876509001',
            'department_stage' => 'Sales Customer',
            'api_key_id' => (int) $salesKey['id'],
            'external_id' => 'DAY-OLD-1',
        ]);
        $c->db->pdo()->prepare("INSERT INTO outbound_call_jobs (lead_id, department_id, campaign_id, idempotency_key, trigger_type, status, attempts, max_attempts, run_after, created_at, updated_at) VALUES (?, ?, NULL, 'legacy_day_sales_1', 'auto_new_lead', 'queued', 0, 2, ?, ?, ?)")
            ->execute([$legacyDayId, $salesId, Clock::utcNow(), Clock::utcNow(), Clock::utcNow()]);

        // 2. At 14:30 IST (daytime), Sales API pushes MUST be rejected (422) and NOT saved, while Parcel still accepts (202)
        $dayPush = $kernel->handle(new Request('POST', '/api/v1/crm/sales', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['external_id' => 'DAY-API-1', 'name' => 'Daytime Rejected', 'phone' => '9876509002'])));
        $t->assertSame(422, $dayPush->status(), 'Daytime Sales API lead must be rejected outside 7 PM - 9 AM IST');
        $dayJson = json_decode($dayPush->body(), true);
        $t->assertTrue(!empty($dayJson['outside_window']), 'Rejection payload must indicate outside_window');

        $parcelDayPush = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-on-the-way', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['external_id' => 'PARCEL-DAY-1', 'name' => 'Parcel Daytime Ok', 'phone' => '9876509003', 'order_id' => 'P-DAY-1', 'tracking_number' => 'AWB-DAY-1'])));
        $t->assertSame(202, $parcelDayPush->status(), 'Other departments must continue accepting daytime API leads');

        // Dashboard at 14:30 IST must NOT show legacy daytime Sales lead and OrderAutomation/CallDispatch must cancel/skip it
        $c->orderAutomationService->reconcile(50);
        $dispDay = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(0, $dispDay['sent'], 'Daytime legacy Sales lead must never be dialed');
        $dayPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
        $t->assertTrue(!str_contains($dayPage->body(), 'Daytime Legacy Sales'), 'Daytime Sales lead must not appear in Sales dashboard');
        $t->assertTrue(!str_contains($dayPage->body(), 'Daytime Rejected'), 'Rejected daytime API lead must not exist in Sales dashboard');
        $t->assertTrue(str_contains($dayPage->body(), '07:00 PM') && str_contains($dayPage->body(), '09:00 AM'), 'Sales scope bar must show 07:00 PM - 09:00 AM IST window');

        // 3. At 20:15 IST (8:15 PM IST = 14:45 UTC) and 08:15 AM IST (02:45 UTC), Sales API accepts, shows in dashboard, and calls
        Clock::setTestNowUtc('2026-12-21 14:45:00');
        $evePush = $kernel->handle(new Request('POST', '/api/v1/crm/sales-customer', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['external_id' => 'EVE-API-1', 'name' => 'Evening Sales Buyer', 'phone' => '9876509004'])));
        $t->assertSame(202, $evePush->status(), 'Evening 8:15 PM IST Sales API lead must be accepted');

        Clock::setTestNowUtc('2026-12-22 02:45:00');
        $mornPush = $kernel->handle(new Request('POST', '/api/v1/crm/sales-failed-payment', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['external_id' => 'MORN-API-1', 'name' => 'Morning Sales Payment', 'phone' => '9876509005'])));
        $t->assertSame(202, $mornPush->status(), 'Early morning 8:15 AM IST Sales API lead must be accepted');

        // Dashboard shows BOTH night/morning leads, hides legacy daytime lead
        $nightPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
        $t->assertTrue(str_contains($nightPage->body(), 'Evening Sales Buyer'), 'Evening 8:15 PM lead must appear in Sales dashboard');
        $t->assertTrue(str_contains($nightPage->body(), 'Morning Sales Payment'), 'Morning 8:15 AM lead must appear in Sales dashboard');
        $t->assertTrue(!str_contains($nightPage->body(), 'Daytime Legacy Sales'), 'Daytime lead must still be excluded from Sales dashboard');

        // Dispatch at 08:15 AM IST calls evening/morning leads sequentially (1 active per agent at a time)
        $dispNight1 = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(1, $dispNight1['sent'], 'First 7 PM - 9 AM Sales lead must dispatch inside the night calling window');
        $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE status = 'queued'");
        $c->jobRepo->releaseConcurrencyWaitingJobs((int) $salesDept['id']);
        $dispNight2 = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(1, $dispNight2['sent'], 'Second 7 PM - 9 AM Sales lead must dispatch after first call finishes');

        // 4. At 11:00 AM IST (05:30 UTC), any queued night lead stays waiting for 19:00 - 09:00 window instead of dialing during daytime
        Clock::setTestNowUtc('2026-12-21 15:00:00'); // 8:30 PM IST
        $queuedEveLead = (int) $c->ingestionService->ingest(['name' => 'Queued Night Lead', 'phone' => '9876509006', 'source' => 'Client CRM', 'department' => 'Sales'], true, null, 'crm', '127.0.0.1', (int) $salesKey['id'], 'crm')['lead_id'];
        Clock::setTestNowUtc('2026-12-22 05:30:00'); // 11:00 AM IST
        $dispLate = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(0, $dispLate['sent'], 'Queued night Sales lead must wait outside 7 PM - 9 AM IST');
        $waitingErr = (string) $c->db->pdo()->query("SELECT last_error FROM outbound_call_jobs WHERE lead_id = {$queuedEveLead} LIMIT 1")->fetchColumn();
        $t->assertSame('Waiting for calling window 19:00 - 09:00 IST', $waitingErr);
    } finally {
        Clock::setTestNowUtc(null);
    }
});

$t->run('Migration 015 clears all historical Sales data while preserving other departments and blocking pre-reset Vozon re-import', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_reset', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_reset', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_reset', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $pdo = $c->db->pdo();

    $salesDept = $c->deptRepo->findByName('Sales');
    $salesId = (int) $salesDept['id'];
    $c->deptRepo->updateSettings($salesId, '19:00', '09:00', 'agent_sales_reset', true);
    $hrId = (int) $c->deptRepo->findByName('HR Calling')['id'];

    // Create historical Sales lead + call + queued job + campaign + sync log AND an HR Calling lead + call
    $oldSalesId = $c->leadRepo->create(['department_id' => $salesId, 'source' => 'Client CRM', 'name' => 'Old Sales Lead', 'phone_raw' => '9876511101', 'phone_e164' => '+919876511101', 'department_stage' => 'Sales Customer']);
    $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'old_sales_call_1', 'lead_id' => $oldSalesId, 'department_id' => $salesId, 'agent_id' => 'agent_sales_reset', 'status' => 'completed', 'started_at' => Clock::utcAfterSeconds(-3600)]);
    $c->jobRepo->enqueue($oldSalesId, $salesId, null, 'old_sales_job_1', 'auto_new_lead', 2);
    $hrKeepId = (int) $c->ingestionService->ingest(['name' => 'Keep HR Lead', 'phone' => '9876511102', 'source' => 'Job FB Data', 'department' => 'HR Calling'], true)['lead_id'];

    // Simulate pending migration 015 by deleting its version stamp and re-running migrate()
    $pdo->exec("DELETE FROM schema_migrations WHERE version = '015_clear_old_sales_data'");
    $c->db->migrate($root . '/database/migrations');

    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE department_id = {$salesId}")->fetchColumn(), 'All historical Sales leads must be removed');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE department_id = {$salesId}")->fetchColumn(), 'All historical Sales calls must be removed');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE department_id = {$salesId}")->fetchColumn(), 'All historical Sales jobs must be removed');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$hrKeepId}")->fetchColumn(), 'Non-Sales leads must remain untouched');
    $resetStamp = (string) $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'sales_reset_after_utc'")->fetchColumn();
    $t->assertTrue($resetStamp !== '', 'Migration 015 must record sales_reset_after_utc when Sales data is cleared');

    // Subsequent Vozon sync with an older historical Sales call must NOT re-import it
    $vozon->listedCallsByAgent['agent_sales_reset'] = [[
        'id' => 'old_vozon_resurrect_1',
        'agentId' => 'agent_sales_reset',
        'status' => 'completed',
        'durationSeconds' => 25,
        'callerNumber' => '+918071583002',
        'calledNumber' => '+919876511109',
        'startedAt' => gmdate('c', time() - 7200),
    ]];
    $c->syncService->syncIncremental(true);
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE department_id = {$salesId}")->fetchColumn(), 'Pre-reset Vozon Sales history must never be re-imported');
});

$t->run('PhoneNormalizer strictly validates Indian +91 numbers and strips double 91 prefixes', function () use ($t): void {
    $t->assertSame('+919820012345', PhoneNormalizer::toE164('91919820012345'), 'Double 91 prefix should collapse');
    $t->assertSame('+919820012345', PhoneNormalizer::toE164('+91 9198200-12345'), 'Spaced +91 double 91 should collapse');
    $t->assertSame(null, PhoneNormalizer::toE164('+91919896089'), '9 digits after +91 must be rejected');
    $t->assertSame(null, PhoneNormalizer::toE164('919896089'), '9 unprefixed digits must be rejected');
    $t->assertSame(null, PhoneNormalizer::toE164('+912919511576'), 'Invalid Indian starting digit 2 must be rejected');
    $t->assertSame(null, PhoneNormalizer::toE164('2919511576'), 'Invalid 10-digit non-[6-9] number must be rejected');
    $t->assertSame('+447911123456', PhoneNormalizer::toE164('+44 7911 123456'), 'Valid non-Indian E.164 must pass');
});

$t->run('Vozon dispatch enforces per-agent max 1, workspace max 3, global 2.5s pacing, 429/502 retries, and webhook slot unlock', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => '6aae378fec07f05a0f7b435c', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918071583002'],
        ['id' => '6b1645246e45a13723a27a7a', 'name' => 'AI HR CALLING', 'status' => 'Live', 'phone' => '+918071583001'],
        ['id' => '6c0000000000000000000003', 'name' => 'Parcel Hold', 'status' => 'Live', 'phone' => '+918071583003'],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_sales', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => '6aae378fec07f05a0f7b435c', 'agent_name' => 'Sales', 'status' => 'Ready'],
        ['id' => 'pn_hr', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => '6b1645246e45a13723a27a7a', 'agent_name' => 'AI HR CALLING', 'status' => 'Ready'],
        ['id' => 'pn_parcel', 'number' => '+918071583003', 'direction' => 'Both', 'agent_id' => '6c0000000000000000000003', 'agent_name' => 'Parcel Hold', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $uid = $c->userRepo->create('pace_admin', 'pace@test.local', 'Pace Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);

    $hrDept = $c->deptRepo->findByName('HR Calling');
    $salesDept = $c->deptRepo->findByName('Sales');
    $c->deptRepo->updateSettings((int) $hrDept['id'], '00:00', '23:59', '6b1645246e45a13723a27a7a', true);
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', '6aae378fec07f05a0f7b435c', true);

    $sleepMicros = [];
    $paceFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'leadops_pace_verify_' . bin2hex(random_bytes(5)) . '.json';
    $c->dispatchService->configurePacing(2500, static function (int $us) use (&$sleepMicros): void {
        $sleepMicros[] = $us;
    }, $paceFile, 1, 3);

    // Enqueue 2 Sales + 2 HR leads
    $s1 = (int) $c->ingestionService->ingest(['name' => 'Sales One', 'phone' => '9876543210', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $s2 = (int) $c->ingestionService->ingest(['name' => 'Sales Two', 'phone' => '9876543211', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $h1 = (int) $c->ingestionService->ingest(['name' => 'HR One', 'phone' => '9876543212', 'source' => 'Job FB Data', 'department' => 'HR Calling'], true)['lead_id'];
    $h2 = (int) $c->ingestionService->ingest(['name' => 'HR Two', 'phone' => '9876543213', 'source' => 'Job FB Data', 'department' => 'HR Calling'], true)['lead_id'];

    // First dispatch: at most 1 Sales + 1 HR = 2 total, and global pace sleep >= ~2500ms between them
    $d1 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(2, $d1['sent'], 'Workspace must dispatch 1 Sales + 1 HR call concurrently');
    $t->assertTrue(count($sleepMicros) >= 1 && $sleepMicros[0] >= 2300000, 'Second outbound call must pace >= ~2.5s after first');

    // Second dispatch while both agents remain active must send 0
    $d2 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(0, $d2['sent'], 'Additional queued leads must wait while agents already have 1 active call');

    // Simulate active inbound call filling workspace concurrency 3 -> blocks any 4th agent call
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'vz_inbound_busy_3',
        'department_id' => (int) $hrDept['id'],
        'agent_id' => '6c0000000000000000000003',
        'direction' => 'inbound',
        'status' => 'in-progress',
        'started_at' => Clock::utcNow(),
    ]);
    $t->assertSame(3, $c->callRepo->countActiveWorkspace(), 'Workspace active count must reflect 3 concurrent calls (2 outbound + 1 inbound)');
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE provider_call_id = 'vz_inbound_busy_3'");

    // Complete HR call via Vozon webhook -> immediately unlocks h2!
    $hrCallId = (string) $c->db->pdo()->query("SELECT vozon_call_id FROM leads WHERE id = {$h1}")->fetchColumn();
    $whPayload = [
        'event' => 'call.completed',
        'call' => [
            'id' => $hrCallId,
            'agentId' => '6b1645246e45a13723a27a7a',
            'status' => 'completed',
            'durationSeconds' => 25,
            'callerNumber' => '+918071583001',
            'calledNumber' => '+919876543212',
        ],
    ];
    $rawWh = json_encode($whPayload);
    $c->syncService->processWebhook($whPayload, $rawWh);

    // Trigger 429 on HR #2 -> must remain queued (NOT failed) and preserve attempts=0
    $vozon->failNextOutbound = true;
    $vozon->nextHttpCode = 429;
    $vozon->nextError = '429 Too Many Requests - concurrency busy';
    $d3 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(0, $d3['sent']);
    $t->assertSame(0, $d3['failed'], 'HTTP 429 must never count as failed');
    $h2Job = $c->db->pdo()->query("SELECT status, attempts, last_error FROM outbound_call_jobs WHERE lead_id = {$h2} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $h2Job['status'], 'HTTP 429 must keep lead queued');
    $t->assertSame(0, (int) $h2Job['attempts'], 'HTTP 429 must not consume retry attempts');

    // Manual call on 503 transient failure must not mark lead as Call Failed
    $vozon->nextHttpCode = 503;
    $vozon->nextError = '503 Service Unavailable';
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed'");
    $manualLead = (int) $c->ingestionService->ingest(['name' => 'Manual Safe', 'phone' => '9876543214', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $manualRes = $c->dispatchService->triggerManualCall($manualLead, $uid, 'pace_admin', '127.0.0.1');
    $t->assertSame(false, $manualRes['success']);
    $leadAfter = $c->leadRepo->findById($manualLead);
    $t->assertTrue(($leadAfter['call_status'] ?? '') !== 'Call Failed', 'Manual transient 503 must not mark lead Call Failed');

    // Batch Vozon Campaign upload + launch defaults to concurrency=3 and filters invalid numbers locally
    $badLead = $c->leadRepo->create(['department_id' => (int) $salesDept['id'], 'source' => 'Client CRM', 'name' => 'Bad Num', 'phone_raw' => '123', 'phone_e164' => '+912919511576', 'department_stage' => 'Sales Customer']);
    $campCreated = $c->campaignService->createCampaign([
        'department_id' => (int) $salesDept['id'],
        'name' => 'Sales Batch Safe',
        'target_audience' => 'Buyers',
        'source_channel' => 'Client CRM',
        'concurrency' => 3,
    ], [$manualLead, $badLead], $uid, 'pace_admin', '127.0.0.1');
    $t->assertTrue($campCreated['ok'], $campCreated['error'] ?? 'Batch create failed');
    $batchPush = $c->campaignService->pushBatchToVozonCampaign((int) $campCreated['campaign_id']);
    $t->assertTrue($batchPush['ok'], $batchPush['error'] ?? 'pushBatchToVozonCampaign failed');
    $t->assertSame(1, $batchPush['pushed_leads'], 'Valid lead pushed to Vozon campaign');
    $t->assertSame(1, $batchPush['rejected_leads'], 'Invalid number rejected locally before Vozon upload');
    $t->assertSame(3, $vozon->campaignLaunches[0]['concurrency'], 'Vozon campaign launch must use concurrency=3 by default');
    @unlink($paceFile);
});

$t->run('Failed payment accepts phone-only payload and /api/v1/payments/done updates Order Done 24x7 without calling', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_pay', 'name' => 'Sales +Order Failed', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_sales_pay', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_pay', 'agent_name' => 'Sales +Order Failed', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $kernel = new AppKernel($c);

    $salesDept = $c->deptRepo->findByName('Sales');
    $fpDept = $c->deptRepo->findByName('Field Payment');
    $c->deptRepo->updateSettings((int) $salesDept['id'], '19:00', '09:00', 'agent_sales_pay', true);
    $c->deptRepo->updateSettings((int) $fpDept['id'], '00:00', '23:59', 'agent_sales_pay', true);
    $uid = $c->userRepo->create('pay_api_admin', 'payapi@test.local', 'Pay Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $salesKey = $c->apiKeyRepo->create('Sales Payment Key', (int) $salesDept['id'], 'Client CRM', ['leads:ingest'], 200, $uid);
    $fpKey = $c->apiKeyRepo->create('Field Payment Key', (int) $fpDept['id'], 'Client CRM', ['leads:ingest'], 200, $uid);

    try {
        // 1. Phone-only Failed Payment lead pushed at 8:15 PM IST (14:45 UTC) queues call
        Clock::setTestNowUtc('2026-12-21 14:45:00');
        $failRes = $kernel->handle(new Request('POST', '/api/v1/crm/sales-failed-payment', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['phone' => '9876540001'])));
        $t->assertSame(202, $failRes->status(), 'Phone-only failed payment lead must ingest cleanly');
        $failBody = json_decode($failRes->body(), true);
        $salesLeadId = (int) ($failBody['lead_id'] ?? 0);
        $t->assertTrue($salesLeadId > 0);
        $t->assertSame('queued', $failBody['automatic_call_status']);

        // 2. Customer pays next morning at 11:30 AM IST (06:00 UTC, daytime) -> /api/v1/payments/done updates Order Done & cancels queue
        Clock::setTestNowUtc('2026-12-22 06:00:00');
        $callsBefore = $vozon->outboundCalls;
        $doneRes = $kernel->handle(new Request('POST', '/api/v1/payments/done', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $salesKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['phone' => '9876540001', 'transaction_id' => 'TXN_9911'])));
        $t->assertSame(200, $doneRes->status(), 'Daytime payment done update must succeed 24x7');
        $doneBody = json_decode($doneRes->body(), true);
        $t->assertTrue($doneBody['success'] === true && $doneBody['matched'] === true);
        $t->assertSame('Order Done', $doneBody['department_stage']);
        $t->assertSame(false, $doneBody['call_triggered']);
        $t->assertSame(1, (int) $doneBody['cancelled_jobs'], 'Queued retry job must be cancelled on Order Done');
        $t->assertSame($callsBefore, $vozon->outboundCalls, 'Payment done must never trigger any call');

        $updatedLead = $c->leadRepo->findById($salesLeadId);
        $t->assertSame('Order Done', $updatedLead['department_stage']);
        $fields = json_decode((string) ($updatedLead['custom_fields_json'] ?? '{}'), true);
        $t->assertSame('paid', $fields['payment_status'] ?? '');
        $t->assertSame('TXN_9911', $fields['transaction_id'] ?? '');
        $jobState = (string) $c->db->pdo()->query("SELECT status FROM outbound_call_jobs WHERE lead_id = {$salesLeadId} ORDER BY id DESC LIMIT 1")->fetchColumn();
        $t->assertSame('cancelled', $jobState, 'Job must stay cancelled after payment completion');

        // 3. Also sending payment_status=paid to /api/v1/crm/failed-payment matches existing Field Payment lead by phone without calling
        $fpFail = $kernel->handle(new Request('POST', '/api/v1/crm/failed-payment', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $fpKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['name' => 'Amit Verma', 'phone' => '9876540002'])));
        $t->assertSame(202, $fpFail->status());
        $fpLeadId = (int) (json_decode($fpFail->body(), true)['lead_id'] ?? 0);

        $fpPaid = $kernel->handle(new Request('POST', '/api/v1/crm/failed-payment', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $fpKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['phone' => '9876540002', 'payment_status' => 'paid'])));
        $t->assertSame(200, $fpPaid->status());
        $fpPaidBody = json_decode($fpPaid->body(), true);
        $t->assertSame('skipped', $fpPaidBody['automatic_call_status'], 'Paid update via CRM endpoint must skip calling');
        $fpLeadAfter = $c->leadRepo->findById($fpLeadId);
        $t->assertSame('Order Done', $fpLeadAfter['department_stage']);
        $t->assertSame('Amit Verma', $fpLeadAfter['name'], 'Phone-only paid webhook must preserve existing customer name');

        // 4. Unmatched phone on /api/v1/payments/done returns 404 without creating new lead
        $unmatched = $kernel->handle(new Request('POST', '/api/v1/payments/done', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $fpKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode(['phone' => '9876549999'])));
        $t->assertSame(404, $unmatched->status());
    } finally {
        Clock::setTestNowUtc(null);
    }
});

$t->run('HTTP 500 stops bounded by max_attempts without looping and Sales renders Interested & Not Interested cards', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'agent_sales_500', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918071583002'];
    $vozon->phoneNumbers[] = ['id' => 'pn_s500', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_500', 'agent_name' => 'Sales', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('s500_admin', 's500@test.local', 'S500 Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('s500_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesDept = $c->deptRepo->findByName('Sales');
    $salesId = (int) $salesDept['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_500', true);

    $leadId = (int) $c->ingestionService->ingest(['name' => 'Sales 500 Lead', 'phone' => '9876550001', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];

    // First HTTP 500 counts attempt 1 and reschedules with >= 120s backoff (not infinite attempts=0 loop)
    $vozon->failNextOutbound = true;
    $vozon->nextHttpCode = 500;
    $vozon->nextError = 'The server could not complete this request.';
    $c->db->pdo()->prepare('UPDATE outbound_call_jobs SET max_attempts = 1 WHERE lead_id = ?')->execute([$leadId]);
    $d1 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $d1['failed'], 'HTTP 500 on max_attempts=1 must stop as failed instead of looping forever');
    $t->assertSame(1, $vozon->outboundCalls);
    $jobRow = $c->db->pdo()->query("SELECT status, attempts FROM outbound_call_jobs WHERE lead_id = {$leadId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('failed', $jobRow['status']);
    $t->assertSame(1, (int) $jobRow['attempts'], 'HTTP 500 must increment attempts');

    // Excess recent-call circuit breaker prevents dialing any lead that already had >= 3 outbound calls in the last hour
    $loopLead = (int) $c->ingestionService->ingest(['name' => 'Loop Breaker', 'phone' => '9876550002', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    for ($i = 1; $i <= 4; $i++) {
        $c->callRepo->upsertByProviderCallId(['provider_call_id' => 'loop_c_' . $i, 'lead_id' => $loopLead, 'department_id' => $salesId, 'direction' => 'outbound', 'status' => 'failed', 'started_at' => Clock::utcNow()]);
    }
    $beforeBreak = $vozon->outboundCalls;
    $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame($beforeBreak, $vozon->outboundCalls, 'Circuit breaker must stop already-looping lead immediately');

    // Sales page shows both INTERESTED and NOT INTERESTED KPI cards AND quick card buttons
    $salesPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $salesPage->status());
    $t->assertTrue(str_contains($salesPage->body(), 'INTERESTED') && str_contains($salesPage->body(), 'NOT INTERESTED'), 'Sales KPI strip must show both INTERESTED and NOT INTERESTED');
    $t->assertTrue(str_contains($salesPage->body(), 'value="Interested"') && str_contains($salesPage->body(), 'value="Not Interested"'), 'Each Sales card must render Interested & Not Interested buttons');
});

$t->run('Sales and Field Payment AI distinguish Interested buyers from Order Done both via OpenAI and Vozon transcript sync', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [['id' => 'agent_sales_ai', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918071583002']];
    $vozon->phoneNumbers = [['id' => 'pn_sai', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_ai', 'agent_name' => 'Sales', 'status' => 'Ready']];
    [$c] = makeTestContainer($root, $vozon);
    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $fpId = (int) $c->deptRepo->findByName('Field Payment')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_ai', true);

    // 1. Even if GPT returns recommended_stage="Order Done" or "Call Received" when interest="interested" without payment confirmation, Sales & Field Payment must land in Interested
    $sLead = (int) $c->ingestionService->ingest(['name' => 'Interested Sales Buyer', 'phone' => '9876560001', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $fpLead = (int) $c->ingestionService->ingest(['name' => 'Interested FailedPay Link', 'phone' => '9876560002', 'source' => 'Client CRM', 'department' => 'Field Payment'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'sai_1' WHERE id = ?")->execute([$sLead]);
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'fpai_1' WHERE id = ?")->execute([$fpLead]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'sai_1', 'lead_id' => $sLead, 'department_id' => $salesId, 'status' => 'completed', 'duration_seconds' => 60,
        'transcription' => "Agent: Laptop lena hai?\nCustomer: Haan Dell i5 ka price aur details WhatsApp pe bhej do.", 'started_at' => Clock::utcNow(),
    ]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'fpai_1', 'lead_id' => $fpLead, 'department_id' => $fpId, 'status' => 'completed', 'duration_seconds' => 55,
        'transcription' => "Agent: Payment link bheju?\nCustomer: Haan WhatsApp pe link bhej do shaam ko dekhunga.", 'started_at' => Clock::utcNow(),
    ]);
    $aiSvc = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', static function (): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Customer wants pricing/link on WhatsApp.', 'interest' => 'interested', 'interview_ready' => 'unclear',
            'reason' => 'Asked for details on WhatsApp', 'candidate_name' => '', 'city' => '', 'branch' => '',
            'interview_notes' => '', 'slot_agreed' => false, 'interview_date' => '', 'interview_time' => '',
            'feedback_status' => '', 'recommended_stage' => 'Order Done', 'interested_product' => 'Dell i5', 'budget' => '30000', 'customer_requirement' => 'Send WhatsApp details',
        ])]]]]];
    });
    $t->assertSame(2, $aiSvc->processPending(10));
    $t->assertSame('Interested', $c->leadRepo->findById($sLead)['department_stage'], 'Non-paid interested Sales buyer must classify as Interested, not Order Done');
    $t->assertSame('Interested', $c->leadRepo->findById($fpLead)['department_stage'], 'Failed Payment link request must classify as Interested until paid');

    // 2. Direct Vozon sync without OpenAI also detects Hindi Sales interest as Interested
    $sSyncLead = (int) $c->ingestionService->ingest(['name' => 'Sync Sales Buyer', 'phone' => '9876560003', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $vozon->listedCallsByAgent['agent_sales_ai'] = [[
        'id' => 'vz_sales_int_1', 'agentId' => 'agent_sales_ai', 'status' => 'completed', 'durationSeconds' => 50,
        'callerNumber' => '+918071583002', 'calledNumber' => '+919876560003', 'startedAt' => gmdate('c'),
        'transcription' => "Agent: Aapko laptop chahiye?\nCustomer: Haan laptop lena hai price batao aur WhatsApp pe bhej do.",
        'metadata' => ['leadId' => (string) $sSyncLead, 'department' => 'Sales'],
    ]];
    $vozon->detailCalls['vz_sales_int_1'] = $vozon->listedCallsByAgent['agent_sales_ai'][0];
    $c->syncService->syncIncremental(true);
    $t->assertSame('Interested', $c->leadRepo->findById($sSyncLead)['department_stage'], 'Vozon sync must classify Hindi Sales buyer interest into Interested');

    // 3. Stale active call on Sales (>15s old) is polled by worker dispatch, unlocked, and next queued lead dials immediately
    $waitingLead = (int) $c->ingestionService->ingest(['name' => 'Next Queued Buyer', 'phone' => '9876560004', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'stale_sales_active_1',
        'lead_id' => $sLead,
        'department_id' => $salesId,
        'agent_id' => 'agent_sales_ai',
        'status' => 'queued',
        'started_at' => Clock::utcAfterSeconds(-45),
    ]);
    $c->db->pdo()->prepare("UPDATE calls SET updated_at = ? WHERE provider_call_id = 'stale_sales_active_1'")
        ->execute([Clock::utcAfterSeconds(-45)]);
    $c->db->pdo()->prepare("UPDATE outbound_call_jobs SET run_after = ?, last_error = \"Waiting for active call slot on agent 'Sales' (max 1)\" WHERE lead_id = ?")
        ->execute([Clock::utcAfterSeconds(15), $waitingLead]);

    $vozon->detailCalls['stale_sales_active_1'] = [
        'id' => 'stale_sales_active_1',
        'agentId' => 'agent_sales_ai',
        'status' => 'completed',
        'durationSeconds' => 30,
        'callerNumber' => '+918071583002',
        'calledNumber' => '+919876560001',
        'startedAt' => gmdate('c', time() - 45),
    ];
    $kernel = new AppKernel($c);
    $wRes = $kernel->handle(new Request('POST', '/api/v1/worker/dispatch', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer worker-token-secret',
    ]));
    $t->assertSame(200, $wRes->status());
    $wBody = json_decode($wRes->body(), true);
    $t->assertSame(1, (int) ($wBody['sent'] ?? 0), 'Worker dispatch must refresh finished Sales active call and immediately dial next queued lead');
});

$t->run('Sales KPI equations (Total = Received + Not Received, Received = Interested + Not Interested + Final + Order Done) and phone dedup prevent repeat 44x calls', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [['id' => 'agent_sales_math', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918071583002']];
    $vozon->phoneNumbers = [['id' => 'pn_smath', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_math', 'agent_name' => 'Sales', 'status' => 'Ready']];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $uid = $c->userRepo->create('smath_admin', 'smath@test.local', 'SMath Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('smath_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_math', true);

    // 1. Repeated phone-only CRM pushes for the same phone number must deduplicate into 1 lead & 1 queued call (never 10 rows / 44 calls)
    for ($i = 1; $i <= 5; $i++) {
        $c->ingestionService->ingest(['phone' => '9513766321', 'source' => 'Client CRM', 'department' => 'Sales'], true, null, 'crm', '127.0.0.1', null, 'crm');
    }
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM leads WHERE department_id = {$salesId} AND phone_e164 = '+919513766321'")->fetchColumn(), 'Repeated phone pushes without order_id must deduplicate into 1 Sales lead');
    $t->assertSame(1, (int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE department_id = {$salesId}")->fetchColumn(), 'Repeated phone pushes must enqueue only 1 automatic call');

    // Once that phone already has an answered call, any leftover automatic queued job must be cancelled without dialing again
    $dedupLeadId = (int) $c->db->pdo()->query("SELECT id FROM leads WHERE phone_e164 = '+919513766321' LIMIT 1")->fetchColumn();
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'ans_9513_1',
        'lead_id' => $dedupLeadId,
        'department_id' => $salesId,
        'to_number' => '+919513766321',
        'direction' => 'outbound',
        'status' => 'completed',
        'duration_sec' => 83,
        'started_at' => Clock::utcNow(),
    ]);
    $dispSkip = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(0, $dispSkip['sent'], 'Already-answered phone number must never be dialed again automatically');
    $t->assertSame('cancelled', (string) $c->db->pdo()->query("SELECT status FROM outbound_call_jobs WHERE lead_id = {$dedupLeadId} LIMIT 1")->fetchColumn());

    // 2. Build 27 total Sales leads: 21 answered (1 existing unclassified + 7 Interested + 6 Not Interested + 4 Final Customer Order + 3 Order Done)
    //    5 finished non-received (2 Not Received + 2 Call Failed + 1 Wrong Number) + 1 Pending/Queued (must stay in QUEUED, not CALL NOT RECEIVED)
    $makeSalesLead = static function (string $suffix, string $stage, string $callStatus, ?string $provStatus = null, int $dur = 0) use ($c, $salesId): int {
        $lid = (int) $c->ingestionService->ingest(['name' => 'Lead ' . $suffix, 'phone' => '987770' . $suffix, 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
        $c->db->pdo()->prepare('UPDATE leads SET department_stage = ?, call_status = ? WHERE id = ?')->execute([$stage, $callStatus, $lid]);
        if ($provStatus !== null) {
            $c->callRepo->upsertByProviderCallId([
                'provider_call_id' => 'sm_' . $suffix,
                'lead_id' => $lid,
                'department_id' => $salesId,
                'to_number' => '+91987770' . $suffix,
                'status' => $provStatus,
                'duration_sec' => $dur,
                'started_at' => Clock::utcNow(),
            ]);
        }
        return $lid;
    };
    for ($i = 1; $i <= 7; $i++) { $makeSalesLead(sprintf('1%03d', $i), 'Interested', 'Call Received', 'completed', 45); }
    for ($i = 1; $i <= 6; $i++) { $makeSalesLead(sprintf('2%03d', $i), 'Not Interested', 'Not Interested', 'completed', 20); }
    for ($i = 1; $i <= 4; $i++) { $makeSalesLead(sprintf('3%03d', $i), 'Final Customer Order', 'Call Received', 'completed', 60); }
    for ($i = 1; $i <= 3; $i++) { $makeSalesLead(sprintf('4%03d', $i), 'Order Done', 'Call Received', 'completed', 70); }
    // 6 non-received leads:
    $makeSalesLead('5001', 'Sales Customer', 'Not Received', 'no-answer', 0);
    $makeSalesLead('5002', 'Failed Payment', 'Not Received', 'busy', 0);
    $makeSalesLead('5003', 'Sales Customer', 'Call Failed', 'failed', 0);
    $makeSalesLead('5004', 'Sales Customer', 'Call Failed', null, 0);
    $makeSalesLead('5005', 'Wrong Number', 'Wrong Number', 'failed', 0);
    $makeSalesLead('5006', 'Sales Customer', 'Pending Call', null, 0);

    $board = $c->leadRepo->salesParcelBoardCounts(['department_id' => $salesId, 'department_name' => 'Sales']);
    $t->assertSame(27, $board['total_data']);
    $t->assertSame(21, $board['call_received']);
    $t->assertSame(1, $board['queued_pending'], 'Queued/pending uncalled Sales lead must stay in QUEUED');
    $t->assertSame(5, $board['not_received'], 'Call Not Received must count only dialed/failed non-received leads (5), never queued/pending');
    $t->assertSame($board['total_data'], $board['call_received'] + $board['not_received'] + $board['queued_pending'], 'Total Sales Data must equal Call Received + Call Not Received + Queued');
    $t->assertSame(7, $board['interested'], 'Interested must count ONLY actual Interested leads (7), never unclassified Call Received');
    $t->assertSame(6, $board['not_interested']);
    $t->assertSame(4, $board['next_day_followup']);
    $t->assertSame(3, $board['order_done']);
    $t->assertSame(1, $board['other_received'], 'Meaningless/unclassified Call Received lead must go into UNCLEAR');
    $t->assertSame(
        $board['call_received'],
        $board['interested'] + $board['not_interested'] + $board['next_day_followup'] + $board['order_done'] + $board['other_received'],
        'Call Received (21) must equal Interested (7) + Not Interested (6) + Final Customer Order (4) + Order Done (3) + Unclear (1)'
    );

    // Every rendered Sales KPI card count must match the exact list opened when clicked
    $salesView = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []));
    $t->assertSame(200, $salesView->status());
    preg_match_all('/<a class="hr-report-metric[^\"]*" href="([^\"]+)">\s*<div class="hr-report-label[^\"]*">([^<]+)<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $salesView->body(), $cards, PREG_SET_ORDER);
    $t->assertSame(9, count($cards), 'Sales must render 9 KPI cards including QUEUED and UNCLEAR');
    foreach ($cards as $card) {
        $expected = (int) $card[3];
        parse_str((string) parse_url(html_entity_decode($card[1], ENT_QUOTES), PHP_URL_QUERY), $qParams);
        $filtered = $kernel->handle(new Request('GET', '/department', $qParams, [], [], []));
        $t->assertTrue(str_contains($filtered->body(), $expected . ' matching record(s)'), 'Sales card ' . trim($card[2]) . " ({$expected}) must match opened list");
    }
});

$t->run('Vozon nested call envelope unwrap, retry idempotency keys, and clean Sales queue banner prevent HTTP 500 cascades', function () use ($root, $t): void {
    // 1. VozonClient::unwrapCallPayload & extractCallId handle all nested Vozon response envelopes
    $env1 = ['success' => true, 'data' => ['_id' => '6b293ef25ebce33035a00001', 'status' => 'in-progress']];
    $u1 = \LeadOps\Infrastructure\Vozon\VozonClient::unwrapCallPayload($env1);
    $t->assertSame('6b293ef25ebce33035a00001', \LeadOps\Infrastructure\Vozon\VozonClient::extractCallId($env1, $u1));
    $t->assertSame('in-progress', $u1['status']);

    $env2 = ['success' => true, 'data' => ['call' => ['_id' => '6b293ef25ebce33035a00002', 'status' => 'completed']]];
    $u2 = \LeadOps\Infrastructure\Vozon\VozonClient::unwrapCallPayload($env2);
    $t->assertSame('6b293ef25ebce33035a00002', \LeadOps\Infrastructure\Vozon\VozonClient::extractCallId($env2, $u2));
    $t->assertSame('completed', $u2['status']);

    // 2. Retries after HTTP 500 use attempt-scoped Idempotency-Key, respect Retry After delay (not prematurely woken), and never show raw HTTP 500 on Sales Queue banner
    $vozon = new FakeVozonClient();
    $vozon->agents = [['id' => 'agent_sales_env', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918071583002']];
    $vozon->phoneNumbers = [['id' => 'pn_senv', 'number' => '+918071583002', 'direction' => 'Both', 'agent_id' => 'agent_sales_env', 'agent_name' => 'Sales', 'status' => 'Ready']];
    [$c] = makeTestContainer($root, $vozon);
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_500_' . bin2hex(random_bytes(4)) . '.json', 1, 3);
    $_SESSION = [];
    $c->userRepo->create('env500_admin', 'env500@test.local', 'Env500 Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('env500_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'agent_sales_env', true, 2, 10);

    $l1 = (int) $c->ingestionService->ingest(['name' => 'Retry Lead 1', 'phone' => '9876600001', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];
    $l2 = (int) $c->ingestionService->ingest(['name' => 'Ready Lead 2', 'phone' => '9876600002', 'source' => 'Client CRM', 'department' => 'Sales'], true)['lead_id'];

    // Attempt 1 on l1 fails with HTTP 500 -> scheduled retry in 10 min, l2 stays ready
    $vozon->failNextOutbound = true;
    $vozon->nextHttpCode = 500;
    $vozon->nextError = 'The server could not complete this request.';
    $c->dispatchService->dispatchDueJobs(1);
    $t->assertSame(1, $vozon->outboundCalls);
    $firstKey = (string) ($vozon->outboundRequests[0]['idempotency_key'] ?? '');
    $t->assertTrue($firstKey !== '', 'First attempt must send base idempotency key');

    // Concurrency slot unlock must NOT prematurely wake l1's scheduled retry
    $c->jobRepo->releaseConcurrencyWaitingJobs($salesId);
    $j1Row = $c->db->pdo()->query("SELECT status, attempts, run_after, last_error FROM outbound_call_jobs WHERE lead_id = {$l1} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $j1Row['status']);
    $t->assertSame(1, (int) $j1Row['attempts']);
    $t->assertTrue($j1Row['run_after'] > Clock::utcAfterSeconds(60), 'Scheduled carrier retry must not be prematurely woken by concurrency release');

    // Queue summary & Sales banner must NOT display raw HTTP 500 panic error while queue runs
    $qSum = $c->jobRepo->departmentQueueSummary($salesId);
    $t->assertSame('', $qSum['waiting_reason'], 'Scheduled carrier retry must not pollute waiting_reason with HTTP 500 error');
    $pageHtml = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []))->body();
    $t->assertTrue(!str_contains($pageHtml, 'HTTP 500') && !str_contains($pageHtml, 'The server could not complete this request'), 'Sales page must never show raw HTTP 500 banner text');

    // Clear cooldown & advance l1 run_after to simulate Retry After elapsed -> attempt 2 uses distinct attempt-scoped Idempotency-Key and succeeds
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_500_b_' . bin2hex(random_bytes(4)) . '.json', 1, 3);
    $vozon->failNextOutbound = false;
    $c->db->pdo()->prepare('UPDATE outbound_call_jobs SET run_after = ? WHERE lead_id = ?')->execute([Clock::utcAfterSeconds(-5), $l1]);
    $d2 = $c->dispatchService->dispatchDueJobs(1);
    $t->assertSame(1, $d2['sent']);
    $secondKey = (string) ($vozon->outboundRequests[1]['idempotency_key'] ?? '');
    $t->assertTrue($secondKey !== $firstKey && str_starts_with($secondKey, $firstKey . ':a2'), 'Retry attempt must send distinct attempt-scoped Idempotency-Key');

    // 3. "Outbound call setup was cancelled or superseded before dialing" is treated as transient concurrency retry without failing lead or showing Queue banner
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed' WHERE agent_id = 'agent_sales_env'");
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_500_c_' . bin2hex(random_bytes(4)) . '.json', 1, 3);
    $vozon->failNextOutbound = true;
    $vozon->nextHttpCode = 409;
    $vozon->nextError = 'Outbound call setup was cancelled or superseded before dialing';
    $d3 = $c->dispatchService->dispatchDueJobs(1);
    $t->assertSame(0, $d3['failed'], 'Superseded setup must retry automatically instead of failing lead');
    $j2Row = $c->db->pdo()->query("SELECT status, attempts FROM outbound_call_jobs WHERE lead_id = {$l2} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $j2Row['status']);
    $t->assertSame(0, (int) $j2Row['attempts'], 'Superseded setup transient retry must not burn attempt count');
    $t->assertSame('', $d3['last_error'], 'Superseded setup must not be returned as a visible queue error');
    for ($retry = 0; $retry < 4; $retry++) {
        $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_superseded_' . bin2hex(random_bytes(4)) . '.json', 1, 3);
        $c->db->pdo()->prepare('UPDATE outbound_call_jobs SET run_after = ? WHERE lead_id = ?')->execute([Clock::utcAfterSeconds(-5), $l2]);
        $repeat = $c->dispatchService->dispatchDueJobs(1);
        $t->assertSame(0, $repeat['failed'], 'Repeated setup cancellations must remain retryable');
        $t->assertSame('', $repeat['last_error'], 'Repeated setup cancellations must not leak provider error text');
    }
    $j2Row = $c->db->pdo()->query("SELECT status, attempts, last_error FROM outbound_call_jobs WHERE lead_id = {$l2} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $t->assertSame('queued', $j2Row['status']);
    $t->assertSame(0, (int) $j2Row['attempts']);
    $t->assertTrue(!str_contains($j2Row['last_error'], 'cancelled or superseded'), 'Stored queue state must not contain raw provider error text');
    $cleanPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales'], [], [], []))->body();
    $t->assertTrue(!str_contains($cleanPage, 'cancelled or superseded') && !str_contains($cleanPage, 'Queue status ('), 'Sales page and cards must never display Queue status or superseded error text');
});

$t->run('Live Parcel CRM payloads (without order_id/tracking_number) queue daily On the Way & Hold calls, detect Location Changed, and populate Vozon variables', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_way_live', 'name' => 'PARCEL ON THE WEY', 'status' => 'Live', 'phone' => '+918071583010'],
        ['id' => 'ag_hold_live', 'name' => 'Parcel hold', 'status' => 'Live', 'phone' => '+918071583011'],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_way', 'number' => '+918071583010', 'direction' => 'Both', 'agent_id' => 'ag_way_live', 'agent_name' => 'PARCEL ON THE WEY', 'status' => 'Ready'],
        ['id' => 'pn_hold', 'number' => '+918071583011', 'direction' => 'Both', 'agent_id' => 'ag_hold_live', 'agent_name' => 'Parcel hold', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_parcel_loc_' . bin2hex(random_bytes(4)) . '.json', 1, 3);
    $_SESSION = [];
    $uid = $c->userRepo->create('parcel_loc_admin', 'parcel_loc@test.local', 'Parcel Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('parcel_loc_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $parcelDept = $c->deptRepo->findByName('Parcel');
    $parcelId = (int) $parcelDept['id'];
    $c->deptRepo->updateSettings($parcelId, '00:00', '23:59', 'ag_way_live', true);
    $parcelKey = $c->apiKeyRepo->create('Parcel Live CRM', $parcelId, 'Client CRM', ['leads:ingest'], 300, $uid);

    // 1. Live On the Way CRM push WITHOUT order_id or tracking_number (matches real payload)
    $pushWay = static function (array $payload) use ($kernel, $parcelKey): array {
        $res = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-on-the-way', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode($payload)));
        return ['status' => $res->status(), 'json' => json_decode($res->body(), true) ?: []];
    };
    $first = $pushWay([
        'external_id' => 'parcel:lead:27091',
        'name' => 'MANOJ KUMAR',
        'phone' => '+917011969399',
        'parcel_status' => 'On the Way',
        'current_location' => 'Delhi',
    ]);
    $t->assertSame(202, $first['status']);
    $t->assertSame('queued', $first['json']['automatic_call_status'] ?? '', 'Parcel On the Way must queue even without order_id/tracking_number');
    $leadId = (int) ($first['json']['lead_id'] ?? 0);

    // Repeated identical snapshot must NOT enqueue a duplicate call or mark Location Changed
    $repeat = $pushWay([
        'external_id' => 'parcel:lead:27091',
        'name' => 'MANOJ KUMAR',
        'phone' => '+917011969399',
        'parcel_status' => 'On the Way',
        'current_location' => 'Delhi',
    ]);
    $t->assertSame(200, $repeat['status']);
    $t->assertSame('skipped', $repeat['json']['automatic_call_status'] ?? '', 'Unchanged daily location must not redial');

    // Dispatch first daily On the Way call -> sends customer_name, forward_location=Delhi, location_changed=false
    $d1 = $c->dispatchService->dispatchDueJobs(5);
    $t->assertSame(1, $d1['sent']);
    $vars1 = $vozon->outboundRequests[0]['metadata']['variables'] ?? [];
    $t->assertSame('MANOJ KUMAR', $vars1['customer_name'] ?? '');
    $t->assertSame('Delhi', $vars1['forward_location'] ?? '');
    $t->assertSame('false', $vars1['location_changed'] ?? '');

    // Complete first call cleanly
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed', duration_sec = 25 WHERE agent_id = 'ag_way_live'");

    // 2. CRM pushes updated hub location ("Delhi" -> "Jaipur") -> triggers Location Changed + new automatic call!
    $moved = $pushWay([
        'external_id' => 'parcel:lead:27091',
        'name' => 'MANOJ KUMAR',
        'phone' => '+917011969399',
        'parcel_status' => 'On the Way',
        'current_location' => 'Jaipur',
    ]);
    $t->assertSame(200, $moved['status']);
    $t->assertSame('queued', $moved['json']['automatic_call_status'] ?? '', 'Location change must enqueue a new outbound call');

    $movedLead = $c->leadRepo->findById($leadId);
    $movedCf = json_decode((string) $movedLead['custom_fields_json'], true);
    $t->assertSame('Delhi', $movedCf['previous_location'] ?? '');
    $t->assertSame('Jaipur', $movedCf['current_location'] ?? '');
    $t->assertSame('1', (string) ($movedCf['location_changed'] ?? ''));

    // UI shows LOCATION CHANGED card (1), filter opens lead, and card badge shows Delhi → Jaipur
    $board = $c->leadRepo->salesParcelBoardCounts(['department_id' => $parcelId, 'department_name' => 'Parcel', 'sub_type' => 'On the Way']);
    $t->assertSame(1, $board['location_changed']);
    $wayHtml = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'On the Way'], [], [], []))->body();
    $t->assertTrue(str_contains($wayHtml, 'LOCATION CHANGED') && str_contains($wayHtml, 'Location Changed: Delhi → Jaipur'), 'Parcel On the Way must render LOCATION CHANGED card & badge');
    $locFilteredHtml = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'On the Way', 'stage' => 'Location Changed'], [], [], []))->body();
    $t->assertTrue(str_contains($locFilteredHtml, '1 matching record(s)') && str_contains($locFilteredHtml, 'MANOJ KUMAR'));

    // Dispatch location-changed call -> Vozon receives pickup_location=Delhi, forward_location=Jaipur, location_changed=true
    $d2 = $c->dispatchService->dispatchDueJobs(5);
    $t->assertSame(1, $d2['sent']);
    $vars2 = $vozon->outboundRequests[1]['metadata']['variables'] ?? [];
    $t->assertSame('Delhi', $vars2['pickup_location'] ?? '');
    $t->assertSame('Jaipur', $vars2['forward_location'] ?? '');
    $t->assertSame('true', $vars2['location_changed'] ?? '');

    // 3. Live Hold CRM push without order_id/tracking_number and empty location -> routes cleanly to 'Parcel hold' agent!
    $holdRes = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-hold', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
        'HTTP_ACCEPT' => 'application/json',
    ], json_encode([
        'external_id' => 'parcel:lead:26997',
        'name' => 'MANJUNATHA K',
        'phone' => '+919743428105',
        'parcel_status' => 'Hold',
        'current_location' => '',
    ])));
    $t->assertSame(202, $holdRes->status());
    $holdJson = json_decode($holdRes->body(), true);
    $t->assertSame('queued', $holdJson['automatic_call_status'] ?? '');
    $d3 = $c->dispatchService->dispatchDueJobs(5);
    $t->assertSame(1, $d3['sent']);
    $t->assertSame('ag_hold_live', $vozon->outboundRequests[2]['agent_id'] ?? '', 'Hold record must route to live "Parcel hold" Vozon agent');
});

$t->run('Shared single-number dual-purpose agents dial HR+Interview, Parcel+Hold, and Sales+FailedPayment cleanly without mixing departments', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_hr_shared', 'name' => 'AI HR CALLING', 'status' => 'Live', 'phone' => '+918071583001'],
        ['id' => 'ag_iv_nophone', 'name' => 'Interview call agent', 'status' => 'Live', 'phone' => ''],
        ['id' => 'ag_parcel_shared', 'name' => 'PARCEL ON THE WEY', 'status' => 'Live', 'phone' => '+918064272250'],
        ['id' => 'ag_hold_nophone', 'name' => 'Parcel hold', 'status' => 'Live', 'phone' => ''],
        ['id' => 'ag_sales_shared', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918064272204'],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_hr_s', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'ag_hr_shared', 'agent_name' => 'AI HR CALLING', 'status' => 'Ready'],
        ['id' => 'pn_parcel_s', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_shared', 'agent_name' => 'PARCEL ON THE WEY', 'status' => 'Ready'],
        ['id' => 'pn_sales_s', 'number' => '+918064272204', 'direction' => 'Both', 'agent_id' => 'ag_sales_shared', 'agent_name' => 'Sales', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_shared_dual_' . bin2hex(random_bytes(4)) . '.json', 1, 3);

    $hrDept = $c->deptRepo->findByName('HR Calling');
    $ivDept = $c->deptRepo->findByName('HR Interview');
    $parcelDept = $c->deptRepo->findByName('Parcel');
    $salesDept = $c->deptRepo->findByName('Sales');
    $fpDept = $c->deptRepo->findByName('Field Payment');

    $c->deptRepo->updateSettings((int) $hrDept['id'], '00:00', '23:59', 'ag_hr_shared', true);
    $c->deptRepo->updateSettings((int) $ivDept['id'], '00:00', '23:59', 'ag_hr_shared', true);
    $c->deptRepo->updateSettings((int) $parcelDept['id'], '00:00', '23:59', 'ag_parcel_shared', true);
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', 'ag_sales_shared', true);
    $c->deptRepo->updateSettings((int) $fpDept['id'], '00:00', '23:59', 'ag_sales_shared', true);

    // bindDiscoveredAgentsToDepartments MUST NOT overwrite HR Interview away from phone-bearing ag_hr_shared onto phoneless ag_iv_nophone
    $c->syncService->bindDiscoveredAgentsToDepartments($vozon->agents);
    $t->assertSame('ag_hr_shared', $c->deptRepo->findByName('HR Interview')['vozon_agent_id']);

    // 1. HR Calling + HR Interview share ag_hr_shared (+918071583001) with distinct call_purpose
    $hrLead = (int) $c->ingestionService->ingest(['name' => 'Asha Screening', 'phone' => '9876700001', 'department' => 'HR Calling'], true)['lead_id'];
    $ivLead = (int) $c->ingestionService->ingest(['name' => 'Vikram Interview', 'phone' => '9876700002', 'department' => 'HR Interview'], true)['lead_id'];
    $c->interviewRepo->ensureForLead($ivLead, 'Scheduled');
    $c->interviewRepo->scheduleFromEvidence($ivLead, Clock::istTodayDate(), '11:30', 'Azad Nagar confirmed');
    $c->db->pdo()->prepare("UPDATE interviews SET branch = 'Azad Nagar' WHERE lead_id = ?")->execute([$ivLead]);

    // 2. Parcel Hold falls back to ag_parcel_shared (+918064272250) when Parcel hold has no dedicated number
    $holdLead = (int) $c->ingestionService->ingest(['name' => 'Suresh Hold', 'phone' => '9876700003', 'department' => 'Parcel', 'department_stage' => 'Hold', 'external_id' => 'parcel:lead:hold1'], true)['lead_id'];

    // 3. Failed Payment shares ag_sales_shared (+918064272204) with failed_payment_followup purpose
    $fpLead = (int) $c->ingestionService->ingest(['name' => 'Ramesh RetryPay', 'phone' => '9876700004', 'department' => 'Field Payment', 'department_stage' => 'Failed Payment'], true)['lead_id'];

    $d = $c->dispatchService->dispatchDueJobs(10);
    // Max 1 concurrent call per agent: HR Calling dispatches 1 on ag_hr_shared, Parcel dispatches 1 on ag_parcel_shared, Field Payment dispatches 1 on ag_sales_shared -> 3 sent in round 1
    $t->assertSame(3, $d['sent']);
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed', duration_sec = 30");
    // Round 2 dispatches HR Interview on the same ag_hr_shared number!
    $d2 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $d2['sent']);

    $reqByLead = [];
    foreach ($vozon->outboundRequests as $req) {
        $reqByLead[(int) ($req['metadata']['leadId'] ?? 0)] = $req;
    }
    $t->assertSame('candidate_followup', $reqByLead[$hrLead]['metadata']['variables']['call_purpose'] ?? '');
    $t->assertSame('interview_confirmation', $reqByLead[$ivLead]['metadata']['variables']['call_purpose'] ?? '');
    $t->assertSame('11:30 AM', $reqByLead[$ivLead]['metadata']['variables']['interview_time'] ?? '');
    $t->assertSame('ag_parcel_shared', $reqByLead[$holdLead]['agent_id'] ?? '');
    $t->assertSame('pn_parcel_s', $reqByLead[$holdLead]['phone_number_id'] ?? '');
    $t->assertSame('parcel_hold_notification', $reqByLead[$holdLead]['metadata']['variables']['call_purpose'] ?? '');
    $t->assertSame('ag_sales_shared', $reqByLead[$fpLead]['agent_id'] ?? '');
    $t->assertSame('failed_payment_followup', $reqByLead[$fpLead]['metadata']['variables']['call_purpose'] ?? '');

    // Sync/webhook on shared agents keeps HR Interview call in HR Interview & Failed Payment call in Field Payment
    $ivCallId = (string) $c->db->pdo()->query("SELECT provider_call_id FROM calls WHERE lead_id = {$ivLead} LIMIT 1")->fetchColumn();
    $fpCallId = (string) $c->db->pdo()->query("SELECT provider_call_id FROM calls WHERE lead_id = {$fpLead} LIMIT 1")->fetchColumn();
    $vozon->detailCalls[$ivCallId] = ['id' => $ivCallId, 'agentId' => 'ag_hr_shared', 'status' => 'completed', 'durationSeconds' => 45, 'calledNumber' => '+919876700002', 'metadata' => ['leadId' => (string) $ivLead, 'department' => 'HR Interview']];
    $vozon->detailCalls[$fpCallId] = ['id' => $fpCallId, 'agentId' => 'ag_sales_shared', 'status' => 'completed', 'durationSeconds' => 40, 'calledNumber' => '+919876700004', 'metadata' => ['leadId' => (string) $fpLead, 'department' => 'Field Payment']];
    $c->syncService->refreshSingleCallById($ivCallId);
    $c->syncService->refreshSingleCallById($fpCallId);
    $t->assertSame((int) $ivDept['id'], (int) $c->callRepo->findByProviderCallId($ivCallId)['department_id']);
    $t->assertSame((int) $fpDept['id'], (int) $c->callRepo->findByProviderCallId($fpCallId)['department_id']);
});

$t->run('Queue fairness prevents backlog starvation and Failed Payment sends dedicated guidance without laptop pitch', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_sales_live', 'name' => 'Sales', 'status' => 'Live', 'phone' => '+918064272204'],
        ['id' => 'ag_parcel_live', 'name' => 'PARCEL ON THE WEY', 'status' => 'Live', 'phone' => '+918064272250'],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_sales_f', 'number' => '+918064272204', 'direction' => 'Both', 'agent_id' => 'ag_sales_live', 'agent_name' => 'Sales', 'status' => 'Ready'],
        ['id' => 'pn_parcel_f', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_live', 'agent_name' => 'PARCEL ON THE WEY', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_fair_' . bin2hex(random_bytes(4)) . '.json', 1, 3);

    $fpDept = $c->deptRepo->findByName('Field Payment');
    $parcelDept = $c->deptRepo->findByName('Parcel');
    $c->deptRepo->updateSettings((int) $fpDept['id'], '00:00', '23:59', 'ag_sales_live', true);
    $c->deptRepo->updateSettings((int) $parcelDept['id'], '00:00', '23:59', 'ag_parcel_live', true);

    // Enqueue 220 older Field Payment jobs ahead of Parcel to reproduce >200 queue backlog
    for ($i = 1; $i <= 220; $i++) {
        $phone = '+9198765' . str_pad((string) $i, 5, '0', STR_PAD_LEFT);
        $lid = $c->leadRepo->create([
            'department_id' => (int) $fpDept['id'],
            'source' => 'CRM API',
            'name' => 'Customer ' . $i,
            'phone_raw' => $phone,
            'phone_e164' => $phone,
            'call_status' => 'Pending Call',
            'department_stage' => 'Failed Payment',
            'custom_fields_json' => json_encode(['lead_type' => 'Failed Payment']),
        ]);
        $c->jobRepo->enqueue($lid, (int) $fpDept['id'], null, 'auto:lead:' . $lid, 'auto_new_lead', 1, '2026-12-23 01:00:00');
    }

    // Ingest newer Parcel On the Way lead
    $parcelLeadId = (int) $c->ingestionService->ingest([
        'name' => 'Priya Parcel',
        'phone' => '9876600999',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'current_location' => 'Jaipur',
        'external_id' => 'parcel:lead:fair-1',
    ], true)['lead_id'];

    $d = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(2, $d['sent'], 'Both Field Payment and newer Parcel job must dispatch without backlog starvation');

    $reqByDept = [];
    foreach ($vozon->outboundRequests as $req) {
        $reqByDept[(string) ($req['metadata']['department'] ?? '')] = $req;
    }
    $t->assertTrue(isset($reqByDept['Parcel']), 'Parcel must not be starved by 220 older Field Payment jobs');
    $t->assertTrue(isset($reqByDept['Field Payment']), 'Field Payment must also dispatch');

    $fpVars = $reqByDept['Field Payment']['metadata']['variables'] ?? [];
    $t->assertSame('failed_payment_followup', $reqByDept['Field Payment']['metadata']['call_purpose'] ?? '');
    $t->assertSame('failed_payment_followup', $fpVars['call_purpose'] ?? '');
    $t->assertSame('failed_payment', $fpVars['payment_status'] ?? '');
    $t->assertTrue(str_contains((string) ($fpVars['data_guidance'] ?? ''), 'FAILED PAYMENT FOLLOW-UP MODE'), 'Field Payment guidance must instruct Failed Payment mode');
    $t->assertTrue(!str_contains((string) ($fpVars['data_guidance'] ?? ''), 'Assist the customer with laptop options'), 'Field Payment guidance must not pitch new laptops');

    $t->assertSame('outbound', $fpVars['CallDirection'] ?? '');
    $t->assertSame('', $fpVars['name'] ?? '', 'Generic "Customer N" placeholder must become empty string');
});

$t->run('HR Calling scheduled interview auto-queues confirmation call on scheduled date and updates Today Final Confirmed metric', function () use ($root, $t): void {
    Clock::setTestNowUtc('2026-12-23 06:00:00');
    try {
        $vozon = new FakeVozonClient();
        $vozon->agents = [
            ['id' => 'ag_hr_c', 'name' => 'AI HR CALLING', 'status' => 'Live', 'phone' => '+918071583001'],
        ];
        $vozon->phoneNumbers = [
            ['id' => 'pn_hr_c', 'number' => '+918071583001', 'direction' => 'Both', 'agent_id' => 'ag_hr_c', 'agent_name' => 'AI HR CALLING', 'status' => 'Ready'],
        ];
        [$c] = makeTestContainer($root, $vozon);
        $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_iv_day_' . bin2hex(random_bytes(4)) . '.json', 1, 3);

        $hrDept = $c->deptRepo->findByName('HR Calling');
        $ivDept = $c->deptRepo->findByName('HR Interview');
        $c->deptRepo->updateSettings((int) $hrDept['id'], '09:00', '18:00', 'ag_hr_c', true);
        $c->deptRepo->updateSettings((int) $ivDept['id'], '09:00', '18:00', 'ag_hr_c', true);

        // 1. Candidate screened on HR Calling agrees to interview tomorrow (2026-12-24 11:00 AM Azad Nagar)
        $leadId = (int) $c->ingestionService->ingest([
            'name' => 'Rohit Sharma',
            'phone' => '9876123450',
            'department' => 'HR Calling',
            'source' => 'Work India',
        ], false)['lead_id'];
        $screenCallId = 'vz_screen_1';
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => $screenCallId,
            'lead_id' => $leadId,
            'department_id' => (int) $hrDept['id'],
            'agent_id' => 'ag_hr_c',
            'agent_name' => 'AI HR CALLING',
            'from_number' => '+918071583001',
            'to_number' => '+919876123450',
            'direction' => 'outbound',
            'status' => 'completed',
            'duration_sec' => 95,
            'transcription' => "Agent: Interview kab denge?\nCustomer: Kal 24 Dec ko subah 11 baje Azad Nagar branch aa jaunga.",
            'started_at' => '2026-12-23 05:55:00',
        ]);

        $openAiScreen = new \LeadOps\Services\OpenAiCallAnalysisService(
            $c->db->pdo(),
            $c->logger,
            'test-openai-key',
            'gpt-4.1-mini',
            static function (array $body): array {
                return [
                    'status' => 'completed',
                    'output' => [[
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'summary' => 'Candidate interested; confirmed 24 Dec 11 AM at Azad Nagar.',
                                'interest' => 'interested',
                                'interview_ready' => 'yes',
                                'reason' => 'Candidate confirmed tomorrow morning visit.',
                                'candidate_name' => 'Rohit Sharma',
                                'city' => 'Bhilwara',
                                'branch' => 'Azad Nagar',
                                'interview_notes' => 'Scheduled for 2026-12-24 11:00 AM Azad Nagar.',
                                'slot_agreed' => true,
                                'interview_date' => '2026-12-24',
                                'interview_time' => '11:00',
                                'recommended_stage' => 'Interview Interested',
                            ]),
                        ]],
                    ]],
                ];
            },
            $c->interviewRepo
        );
        $t->assertSame(1, $openAiScreen->processPending(5));

        $leadAfterScreen = $c->leadRepo->findById($leadId);
        $t->assertSame((int) $ivDept['id'], (int) $leadAfterScreen['department_id']);
        $ivRow = $c->db->pdo()->query("SELECT * FROM interviews WHERE lead_id = {$leadId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $t->assertSame('Scheduled', $ivRow['stage'] ?? '');
        $t->assertSame('2026-12-24', $ivRow['scheduled_date'] ?? '');

        // Future interview-day confirmation job must exist and NOT dispatch early on 2026-12-23
        $jobRow = $c->db->pdo()->query("SELECT * FROM outbound_call_jobs WHERE lead_id = {$leadId} AND trigger_type = 'interview_day_confirmation' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $t->assertTrue(is_array($jobRow), 'HR Interview day confirmation job must be queued automatically');
        $t->assertSame('2026-12-24 03:30:00', $jobRow['run_after'] ?? '', 'Must schedule for 09:00 AM IST on scheduled date');
        $earlyDispatch = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(0, $earlyDispatch['sent'], 'Must not dial before scheduled interview date');

        // 2. Advance clock to morning of scheduled interview (2026-12-24 09:30 IST = 04:00 UTC) -> automatically dispatches HR Interview confirmation call
        Clock::setTestNowUtc('2026-12-24 04:00:00');
        $dayDispatch = $c->dispatchService->dispatchDueJobs(10);
        $t->assertSame(1, $dayDispatch['sent'], 'Scheduled interview confirmation call must fire on interview morning');
        $t->assertSame('interview_confirmation', $vozon->outboundRequests[0]['metadata']['variables']['call_purpose'] ?? '');
        $t->assertSame('Azad Nagar', $vozon->outboundRequests[0]['metadata']['variables']['branch'] ?? '');

        // 3. Confirmation call completes ("Haan aaj 11 baje aa raha hoon") -> OpenAI updates Today Final Confirmed + metrics
        $confirmCallId = $vozon->outboundRequests[0]['metadata']['leadId'] === (string) $leadId
            ? (string) $c->db->pdo()->query("SELECT provider_call_id FROM calls WHERE lead_id = {$leadId} ORDER BY id DESC LIMIT 1")->fetchColumn()
            : '';
        $t->assertTrue($confirmCallId !== '');
        $c->db->pdo()->prepare("UPDATE calls SET status = 'completed', duration_sec = 42, transcription = ? WHERE provider_call_id = ?")
            ->execute(["Agent: Aaj aapka interview confirm karna tha, kitne baje aa payenge?\nCustomer: Haan aaj 11 baje Azad Nagar aa raha hoon.", $confirmCallId]);

        $seenSystemPrompt = '';
        $openAiConfirm = new \LeadOps\Services\OpenAiCallAnalysisService(
            $c->db->pdo(),
            $c->logger,
            'test-openai-key',
            'gpt-4.1-mini',
            static function (array $body) use (&$seenSystemPrompt): array {
                $seenSystemPrompt = (string) ($body['input'][0]['content'] ?? '');
                return [
                    'status' => 'completed',
                    'output' => [[
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'summary' => 'Candidate confirmed coming today at 11 AM at Azad Nagar.',
                                'interest' => 'interested',
                                'interview_ready' => 'yes',
                                'reason' => 'Confirmed same-day attendance.',
                                'candidate_name' => 'Rohit Sharma',
                                'city' => 'Bhilwara',
                                'branch' => 'Azad Nagar',
                                'interview_notes' => 'Confirmed coming today at 11:00 AM.',
                                'slot_agreed' => true,
                                'interview_date' => '2026-12-24',
                                'interview_time' => '11:00',
                                'recommended_stage' => 'Today Final Confirmed',
                            ]),
                        ]],
                    ]],
                ];
            },
            $c->interviewRepo
        );
        $t->assertSame(1, $openAiConfirm->processPending(5));
        $t->assertTrue(str_contains($seenSystemPrompt, 'HR Interview Confirmation phone call'), 'HR Interview must use confirmation-specific OpenAI prompt');

        $ivConfirmed = $c->db->pdo()->query("SELECT * FROM interviews WHERE lead_id = {$leadId} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $t->assertSame('Today Final Confirmed', $ivConfirmed['stage'] ?? '');
        $leadConfirmed = $c->leadRepo->findById($leadId);
        $t->assertSame('Today Final Confirmed', $leadConfirmed['department_stage'] ?? '');

        $summary = $c->interviewRepo->summaryCounts();
        $t->assertSame(1, $summary['Today Final Confirmed'], 'Today Final Confirmation Interview metric must show confirmed candidate');
        $t->assertSame(1, $c->interviewRepo->hrCallingFunnel()['confirmed_candidates']);

        // 4. Another candidate reschedules to 2026-12-26 -> moves to Next Followup and queues reminder for 2026-12-26 09:00 IST
        $leadId2 = (int) $c->ingestionService->ingest([
            'name' => 'Amit Verma',
            'phone' => '9876123451',
            'department' => 'HR Interview',
            'custom_fields' => ['interview_date' => '2026-12-24', 'interview_time' => '12:00'],
        ], false)['lead_id'];
        $reschedCallId = 'vz_resched_1';
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => $reschedCallId,
            'lead_id' => $leadId2,
            'department_id' => (int) $ivDept['id'],
            'agent_id' => 'ag_hr_c',
            'agent_name' => 'AI HR CALLING',
            'from_number' => '+918071583001',
            'to_number' => '+919876123451',
            'direction' => 'outbound',
            'status' => 'completed',
            'duration_sec' => 38,
            'transcription' => "Agent: Aaj interview hai, aa rahe hain?\nCustomer: Aaj nahi aa paunga, 26 Dec ko aaunga.",
            'started_at' => '2026-12-24 04:10:00',
        ]);
        $openAiResched = new \LeadOps\Services\OpenAiCallAnalysisService(
            $c->db->pdo(),
            $c->logger,
            'test-openai-key',
            'gpt-4.1-mini',
            static function (array $body): array {
                return [
                    'status' => 'completed',
                    'output' => [[
                        'content' => [[
                            'type' => 'output_text',
                            'text' => json_encode([
                                'summary' => 'Rescheduled to 26 Dec.',
                                'interest' => 'interested',
                                'interview_ready' => 'unclear',
                                'reason' => 'Busy today, requested 26 Dec.',
                                'candidate_name' => 'Amit Verma',
                                'city' => '',
                                'branch' => '',
                                'interview_notes' => 'Follow up on 2026-12-26.',
                                'slot_agreed' => false,
                                'interview_date' => '2026-12-26',
                                'interview_time' => '',
                                'recommended_stage' => 'Next Follow-up Interview',
                            ]),
                        ]],
                    ]],
                ];
            },
            $c->interviewRepo
        );
        $t->assertSame(1, $openAiResched->processPending(5));
        $iv2 = $c->db->pdo()->query("SELECT * FROM interviews WHERE lead_id = {$leadId2} LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $t->assertSame('Next Followup', $iv2['stage'] ?? '');
        $t->assertSame('2026-12-26', $iv2['scheduled_date'] ?? '');
        $jobRow2 = $c->db->pdo()->query("SELECT * FROM outbound_call_jobs WHERE lead_id = {$leadId2} AND trigger_type = 'interview_day_confirmation' AND status = 'queued' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        $t->assertTrue(is_array($jobRow2) && ($jobRow2['run_after'] ?? '') === '2026-12-26 03:30:00', 'Rescheduled follow-up date must auto-queue call for 2026-12-26 09:00 IST');
    } finally {
        Clock::setTestNowUtc(null);
    }
});

$t->run('Parcel On the Way and Parcel Hold stay isolated with exact KPI equations and 1:1 card filtration', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('parcel_iso_admin', 'parceliso@test.local', 'Parcel ISO Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('parcel_iso_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $parcelDept = $c->deptRepo->findByName('Parcel');
    $parcelDeptId = (int) $parcelDept['id'];
    $agentId = trim((string) ($parcelDept['vozon_agent_id'] ?? ''));

    // --- Parcel On the Way fixtures (4 leads total: 2 Not Received + 2 Call Received) ---
    Clock::setTestNowUtc('2026-12-26 04:00:00');
    try {
    // 1) Location Changed + older completed call + latest call failed ('Not Received') => MUST be CALL NOT RECEIVED, NOT CALL RECEIVED
    $otwLocFailedId = (int) $c->ingestionService->ingest([
        'name' => 'Mukesh Jaiswal Test',
        'phone' => '9893369612',
        'source' => 'Client CRM',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'custom_fields' => [
            'parcel_status' => 'On the Way',
            'lead_type' => 'On the Way',
            'current_location' => 'Banswara',
            'previous_location' => 'Dahod',
            'location_changed' => true,
        ],
        'external_id' => 'crm_otw_1',
    ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'On the Way', call_status = 'Not Received', created_at = '2026-12-26 02:00:00' WHERE id = ?")->execute([$otwLocFailedId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'otw_old_done',
        'lead_id' => $otwLocFailedId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919893369612',
        'status' => 'completed',
        'duration_seconds' => 32,
        'started_at' => '2026-12-25 06:00:00',
    ]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'otw_latest_failed',
        'lead_id' => $otwLocFailedId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919893369612',
        'status' => 'failed',
        'duration_seconds' => 10,
        'started_at' => '2026-12-26 04:18:00',
    ]);

    // 2) Active queued On the Way lead (non-CRM) => MUST stay in QUEUED, never CALL NOT RECEIVED
    $otwUncalledId = (int) $c->ingestionService->ingest([
        'name' => 'Ramesh OTW Uncalled',
        'phone' => '9893369613',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'custom_fields' => [
            'parcel_status' => 'On the Way',
            'lead_type' => 'On the Way',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'On the Way', call_status = 'Pending Call', created_at = '2026-12-26 02:10:00' WHERE id = ?")->execute([$otwUncalledId]);
    $c->jobRepo->enqueue($otwUncalledId, $parcelDeptId, null, 'otw_queued_iso_1', 'auto_new_lead', 2);

    // 3) Answered On the Way -> Other Problem (Location Changed, CRM)
    $otwProblemId = (int) $c->ingestionService->ingest([
        'name' => 'Suresh OTW Problem',
        'phone' => '9893369614',
        'source' => 'Client CRM',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'custom_fields' => [
            'parcel_status' => 'On the Way',
            'lead_type' => 'On the Way',
            'current_location' => 'Jaipur',
            'previous_location' => 'Delhi',
            'location_changed' => true,
        ],
        'external_id' => 'crm_otw_3',
    ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Other Problem', call_status = 'Call Received', call_duration = 40, created_at = '2026-12-26 02:20:00' WHERE id = ?")->execute([$otwProblemId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'otw_prob_call',
        'lead_id' => $otwProblemId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919893369614',
        'status' => 'completed',
        'duration_seconds' => 40,
        'started_at' => '2026-12-26 04:30:00',
    ]);

    // 4) Answered On the Way -> Explicit All Done (counts under ALL DONE NO PROBLEM)
    $otwAllDoneId = (int) $c->ingestionService->ingest([
        'name' => 'Dinesh OTW AllDone',
        'phone' => '9893369615',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'custom_fields' => [
            'parcel_status' => 'On the Way',
            'lead_type' => 'On the Way',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'All Done', call_status = 'Call Received', call_duration = 52, created_at = '2026-12-26 02:30:00' WHERE id = ?")->execute([$otwAllDoneId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'otw_done_call',
        'lead_id' => $otwAllDoneId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919893369615',
        'status' => 'completed',
        'duration_seconds' => 52,
        'started_at' => '2026-12-26 04:40:00',
    ]);

    // 4c) Answered On the Way -> Unclear Call Received (CALL_RECEIVED must render/count as Other Problem, never Call Received card badge or All Done)
    $otwUnclearId = (int) $c->ingestionService->ingest([
        'name' => 'Ramesh OTW Unclear',
        'phone' => '9893369618',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
        'custom_fields' => [
            'parcel_status' => 'On the Way',
            'lead_type' => 'On the Way',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Call Received', call_status = 'Call Received', call_duration = 28, created_at = '2026-12-26 02:32:00' WHERE id = ?")->execute([$otwUnclearId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'otw_unclear_call',
        'lead_id' => $otwUnclearId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919893369618',
        'status' => 'completed',
        'duration_seconds' => 28,
        'started_at' => '2026-12-26 04:42:00',
    ]);

    // 4b) Answered On the Way -> Delivered (DELIVERY DONE)
    $otwDeliveredId = (int) $c->ingestionService->ingest([
        'name' => 'Vikas OTW Delivered',
        'phone' => '9893369616',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'Delivered',
        'custom_fields' => [
            'parcel_status' => 'Delivered',
            'lead_type' => 'On the Way',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Delivered', call_status = 'Call Received', call_duration = 41, created_at = '2026-12-26 02:35:00' WHERE id = ?")->execute([$otwDeliveredId]);

    // 4c) NULL custom_fields_json & NULL call_status with Call Failed stage -> MUST remain in OTW + CALL NOT RECEIVED (no SQL UNKNOWN drop)
    $otwNullId = (int) $c->ingestionService->ingest([
        'name' => 'Nitin OTW NullFailed',
        'phone' => '9893369617',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'On the Way',
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Call Failed', call_status = '', custom_fields_json = NULL, created_at = '2026-12-26 02:36:00' WHERE id = ?")->execute([$otwNullId]);

    // --- Parcel Hold fixtures (4 leads total: 1 Not Received + 3 Call Received, incl. Delivered) ---
    // 5) Hold uncalled CRM lead
    $holdUncalledId = (int) $c->ingestionService->ingest([
        'name' => 'Manjunatha Hold Uncalled',
        'phone' => '9743428105',
        'source' => 'Client CRM',
        'department' => 'Parcel',
        'department_stage' => 'Hold',
        'custom_fields' => [
            'parcel_status' => 'Hold',
            'lead_type' => 'Hold',
        ],
        'external_id' => 'crm_hold_1',
    ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Hold', call_status = 'Pending Call', created_at = '2026-12-26 02:40:00' WHERE id = ?")->execute([$holdUncalledId]);
    $c->jobRepo->enqueue($holdUncalledId, $parcelDeptId, null, 'hold_queued_iso_1', 'auto_new_lead', 2);

    // 6) Hold CRM lead that got answered and classified as Order Cancelled
    $holdCancelledId = (int) $c->ingestionService->ingest([
        'name' => 'Satish Hold Cancelled',
        'phone' => '8421474201',
        'source' => 'Client CRM',
        'department' => 'Parcel',
        'department_stage' => 'Hold',
        'custom_fields' => [
            'parcel_status' => 'Hold',
            'lead_type' => 'Hold',
        ],
        'external_id' => 'crm_hold_2',
    ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Order Cancelled', call_status = 'Call Received', call_duration = 35, created_at = '2026-12-26 02:50:00' WHERE id = ?")->execute([$holdCancelledId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hold_cancel_call',
        'lead_id' => $holdCancelledId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+918421474201',
        'status' => 'completed',
        'duration_seconds' => 35,
        'started_at' => '2026-12-26 04:50:00',
    ]);

    // 7) Hold non-CRM lead that got answered and classified as All Done
    $holdAllDoneId = (int) $c->ingestionService->ingest([
        'name' => 'Kamlesh Hold AllDone',
        'phone' => '8421474202',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'Hold',
        'custom_fields' => [
            'parcel_status' => 'Hold',
            'lead_type' => 'Hold',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'All Done', call_status = 'Call Received', call_duration = 48, created_at = '2026-12-26 03:00:00' WHERE id = ?")->execute([$holdAllDoneId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hold_done_call',
        'lead_id' => $holdAllDoneId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+918421474202',
        'status' => 'completed',
        'duration_seconds' => 48,
        'started_at' => '2026-12-26 05:00:00',
    ]);

    // 7b) Hold lead marked Delivered -> stays inside Parcel Hold under DELIVERY DONE
    $holdDeliveredId = (int) $c->ingestionService->ingest([
        'name' => 'Pankaj Hold Delivered',
        'phone' => '8421474203',
        'source' => 'Other Data',
        'department' => 'Parcel',
        'department_stage' => 'Hold',
        'custom_fields' => [
            'parcel_status' => 'Hold',
            'lead_type' => 'Hold',
        ],
    ], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Delivered', call_status = 'Call Received', call_duration = 39, created_at = '2026-12-26 03:05:00' WHERE id = ?")->execute([$holdDeliveredId]);

    // Verify Parcel On the Way default page (/department?name=Parcel)
    $otwPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel'], [], [], []));
    $t->assertSame(200, $otwPage->status());
    $otwHtml = $otwPage->body();
    $otwMain = explode('<main class="content-area">', $otwHtml, 2)[1] ?? $otwHtml;
    $t->assertTrue(!str_contains($otwMain, 'All Parcel'), 'Parcel On the Way must NOT show All Parcel tab');
    $t->assertTrue(!str_contains($otwMain, 'sub_type=Hold'), 'Parcel On the Way main workspace must NOT link Hold switcher tab');
    preg_match('/<span>From CRM<\/span>\s*<span class="la-pill-cnt">(\d+)<\/span>/', $otwMain, $otwCrmM);
    $t->assertSame(2, (int) ($otwCrmM[1] ?? -1), 'Parcel On the Way From CRM pill must count only On the Way CRM leads (2, not 4)');
    $t->assertTrue(!str_contains($otwMain, '>Hold ('), 'Parcel On the Way dropdown must NOT include Hold stage');
    $t->assertTrue(str_contains($otwHtml, 'Mukesh Jaiswal Test') && !str_contains($otwHtml, 'Manjunatha Hold Uncalled'), 'Parcel On the Way list must exclude Hold leads');

    preg_match_all('/<a class="hr-report-metric[^"]*" href="([^"]+)">\s*<div class="hr-report-label[^"]*">([^<]+)<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $otwHtml, $otwCards, PREG_SET_ORDER);
    $otwMap = [];
    foreach ($otwCards as $card) {
        $label = trim($card[2]);
        $val = (int) $card[3];
        $otwMap[$label] = $val;
        parse_str((string) parse_url(html_entity_decode($card[1], ENT_QUOTES), PHP_URL_QUERY), $q);
        $subPage = $kernel->handle(new Request('GET', '/department', $q, [], [], []));
        $t->assertSame(200, $subPage->status());
        $t->assertTrue(str_contains($subPage->body(), $val . ' matching record(s)'), "OTW card '{$label}' ({$val}) must match opened list count");
    }
    $t->assertSame(7, $otwMap['TOTAL ON THE WAY'] ?? -1);
    $t->assertSame(2, $otwMap['LOCATION CHANGED'] ?? -1);
    $t->assertSame(1, $otwMap['QUEUED'] ?? -1, 'Queued OTW lead must count in QUEUED');
    $t->assertSame(4, $otwMap['CALL RECEIVED'] ?? -1);
    $t->assertSame(2, $otwMap['CALL NOT RECEIVED'] ?? -1, 'Queued OTW lead must NOT be counted in CALL NOT RECEIVED');
    $t->assertSame(0, $otwMap['ORDER CANCELLED'] ?? -1);
    $t->assertSame(2, $otwMap['OTHER PROBLEM'] ?? -1);
    $t->assertSame(1, $otwMap['ALL DONE NO PROBLEM'] ?? -1);
    $t->assertSame(1, $otwMap['DELIVERY DONE'] ?? -1);
    $t->assertTrue(str_contains($otwMain, '>All Done (1)<') && str_contains($otwMain, '>Delivered (1)<') && str_contains($otwMain, '>Other Problem (2)<'), 'OTW dropdown counts must match card counts');
    $t->assertTrue(!str_contains($otwMain, '<i class="dot"></i> Call Received') && !str_contains($otwMain, 'CALL_RECEIVED'), 'Parcel cards must never render Call Received / CALL_RECEIVED status pill');
    $t->assertSame(
        $otwMap['TOTAL ON THE WAY'],
        ($otwMap['CALL RECEIVED'] ?? 0) + ($otwMap['CALL NOT RECEIVED'] ?? 0) + ($otwMap['QUEUED'] ?? 0),
        'OTW Total must equal Call Received + Call Not Received + Queued'
    );
    $t->assertSame(
        $otwMap['CALL RECEIVED'],
        ($otwMap['ORDER CANCELLED'] ?? 0) + ($otwMap['OTHER PROBLEM'] ?? 0) + ($otwMap['ALL DONE NO PROBLEM'] ?? 0) + ($otwMap['DELIVERY DONE'] ?? 0),
        'OTW Call Received must equal sum of outcome cards'
    );

    // Verify Parcel Hold page (/department?name=Parcel&sub_type=Hold)
    $holdPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold'], [], [], []));
    $t->assertSame(200, $holdPage->status());
    $holdHtml = $holdPage->body();
    $holdMain = explode('<main class="content-area">', $holdHtml, 2)[1] ?? $holdHtml;
    $t->assertTrue(!str_contains($holdMain, 'All Parcel'), 'Parcel Hold must NOT show All Parcel tab');
    $t->assertTrue(!str_contains($holdMain, 'sub_type=On'), 'Parcel Hold main workspace must NOT link On the Way switcher tab');
    preg_match('/<span>From CRM<\/span>\s*<span class="la-pill-cnt">(\d+)<\/span>/', $holdMain, $holdCrmM);
    $t->assertSame(2, (int) ($holdCrmM[1] ?? -1), 'Parcel Hold From CRM pill must count only Hold CRM leads (2)');
    $t->assertTrue(!str_contains($holdMain, '>On the Way ('), 'Parcel Hold dropdown must NOT include On the Way stage');
    $t->assertTrue(
        str_contains($holdHtml, 'Manjunatha Hold Uncalled') && str_contains($holdHtml, 'Satish Hold Cancelled') && str_contains($holdHtml, 'Kamlesh Hold AllDone') && !str_contains($holdHtml, 'Mukesh Jaiswal Test'),
        'Parcel Hold must include all Hold leads (even after post-call stage transitions) and exclude On the Way leads'
    );

    preg_match_all('/<a class="hr-report-metric[^"]*" href="([^"]+)">\s*<div class="hr-report-label[^"]*">([^<]+)<\/div>\s*<div class="hr-report-value">(\d+)<\/div>/s', $holdHtml, $holdCards, PREG_SET_ORDER);
    $holdMap = [];
    foreach ($holdCards as $card) {
        $label = trim($card[2]);
        $val = (int) $card[3];
        $holdMap[$label] = $val;
        parse_str((string) parse_url(html_entity_decode($card[1], ENT_QUOTES), PHP_URL_QUERY), $q);
        $subPage = $kernel->handle(new Request('GET', '/department', $q, [], [], []));
        $t->assertSame(200, $subPage->status());
        $t->assertTrue(str_contains($subPage->body(), $val . ' matching record(s)'), "Hold card '{$label}' ({$val}) must match opened list count");
    }
    $t->assertSame(4, $holdMap['TOTAL HOLD'] ?? -1);
    $t->assertSame(1, $holdMap['QUEUED'] ?? -1, 'Queued Hold lead must count in QUEUED');
    $t->assertSame(3, $holdMap['CALL RECEIVED'] ?? -1);
    $t->assertSame(0, $holdMap['CALL NOT RECEIVED'] ?? -1, 'Queued Hold lead must NOT appear in CALL NOT RECEIVED before call finishes');
    $t->assertSame(1, $holdMap['ORDER CANCELLED'] ?? -1);
    $t->assertSame(0, $holdMap['OTHER PROBLEM'] ?? -1);
    $t->assertSame(1, $holdMap['ALL DONE NO PROBLEM'] ?? -1);
    $t->assertSame(1, $holdMap['DELIVERY DONE'] ?? -1);
    $t->assertTrue(str_contains($holdMain, '>Delivered (1)<') && str_contains($holdMain, '>Order Cancelled (1)<'), 'Hold dropdown counts must match card counts');

    // Verify date-filtered OTW view keeps equations exact and CSV export matches filtered count
    $otwDatePage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'date_from' => '2026-12-26', 'date_to' => '2026-12-26'], [], [], []));
    $t->assertSame(200, $otwDatePage->status());
    $t->assertTrue(str_contains($otwDatePage->body(), '7 matching record(s)'), 'Date-filtered OTW total must remain exact');
    $otwDelCsv = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'stage' => 'Delivered', 'export' => 'csv'], [], [], []));
    ob_start();
    $otwDelCsv->send();
    $otwDelCsvBody = (string) ob_get_clean();
    $t->assertTrue(str_contains($otwDelCsvBody, 'Vikas OTW Delivered') && !str_contains($otwDelCsvBody, 'Pankaj Hold Delivered'), 'OTW Delivered CSV must stay strictly isolated from Hold Delivered');
    $t->assertSame(
        $holdMap['TOTAL HOLD'],
        ($holdMap['CALL RECEIVED'] ?? 0) + ($holdMap['CALL NOT RECEIVED'] ?? 0) + ($holdMap['QUEUED'] ?? 0),
        'Hold Total must equal Call Received + Call Not Received + Queued'
    );
    $t->assertSame(
        $holdMap['CALL RECEIVED'],
        ($holdMap['ORDER CANCELLED'] ?? 0) + ($holdMap['OTHER PROBLEM'] ?? 0) + ($holdMap['ALL DONE NO PROBLEM'] ?? 0) + ($holdMap['DELIVERY DONE'] ?? 0),
        'Hold Call Received must equal sum of outcome cards'
    );

    // Once the queued Hold lead actually finishes a missed call (job accepted + call_status Not Received), it transitions from QUEUED (1->0) to CALL NOT RECEIVED (0->1)
    $c->db->pdo()->prepare("UPDATE outbound_call_jobs SET status = 'accepted' WHERE lead_id = ?")->execute([$holdUncalledId]);
    $c->db->pdo()->prepare("UPDATE leads SET call_status = 'Not Received' WHERE id = ?")->execute([$holdUncalledId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'hold_missed_after_call',
        'lead_id' => $holdUncalledId,
        'department_id' => $parcelDeptId,
        'agent_id' => $agentId,
        'to_number' => '+919743428105',
        'status' => 'no-answer',
        'duration_seconds' => 0,
        'started_at' => '2026-12-26 05:10:00',
    ]);
    $holdAfterMissed = $c->leadRepo->salesParcelBoardCounts(['department_id' => $parcelDeptId, 'department_name' => 'Parcel', 'sub_type' => 'Hold']);
    $t->assertSame(0, $holdAfterMissed['queued_pending'], 'Completed missed Hold call must leave QUEUED');
    $t->assertSame(1, $holdAfterMissed['not_received'], 'Completed missed Hold call must move into CALL NOT RECEIVED');
    } finally {
        Clock::setTestNowUtc(null);
    }

    // Old On-the-Way lead deduplicated onto Hold today must appear in Today filter immediately (via crm_synced_at)
    $parcelKey = $c->apiKeyRepo->create('Parcel Today Sync', $parcelDeptId, 'Client CRM', ['leads:ingest'], 120, 1);
    Clock::setTestNowUtc('2026-12-20 06:00:00');
    try {
        $oldOtw = $c->ingestionService->ingest([
            'name' => 'Old 1516 Hold ReSync',
            'phone' => '8421474999',
            'source' => 'Client CRM',
            'department' => 'Parcel',
            'department_stage' => 'On the Way',
            'external_id' => 'parcel:lead:1516',
            'custom_fields' => ['parcel_status' => 'On the Way', 'lead_type' => 'On the Way'],
        ], false, null, 'crm', '', (int) $parcelKey['id'], 'crm');
        $oldId = (int) ($oldOtw['lead_id'] ?? 0);
        $c->db->pdo()->prepare("UPDATE leads SET created_at = '2026-12-20 06:00:00', updated_at = '2026-12-20 06:00:00' WHERE id = ?")->execute([$oldId]);

        Clock::setTestNowUtc('2026-12-26 07:40:00');
        $resync = $kernel->handle(new Request('POST', '/api/v1/crm/parcel-hold', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $parcelKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode([
            'external_id' => 'parcel:lead:1516',
            'name' => 'Old 1516 Hold ReSync',
            'phone' => '+918421474999',
            'parcel_status' => 'Hold',
        ])));
        $t->assertSame(200, $resync->status(), 'Dedup Hold push must return 200');
        $holdTodayPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold', 'date_preset' => 'today'], [], [], []));
        $t->assertSame(200, $holdTodayPage->status());
        $t->assertTrue(str_contains($holdTodayPage->body(), 'Old 1516 Hold ReSync'), 'Dedup Hold lead synced today must appear in Today 26 Dec view');

        // Also verify Failed Payment (#597 style) deduplicated CRM push + /api/v1/payments/done appears in Today view
        $fpDept = $c->deptRepo->findByName('Field Payment');
        $fpId = (int) $fpDept['id'];
        $fpKey = $c->apiKeyRepo->create('FP Today Sync', $fpId, 'Client CRM', ['leads:ingest'], 120, 1);
        Clock::setTestNowUtc('2026-12-20 06:00:00');
        $oldFp = $c->ingestionService->ingest([
            'name' => 'Old 597 FailedPay ReSync',
            'phone' => '8421474888',
            'source' => 'Client CRM',
            'department' => 'Field Payment',
            'external_id' => 'fp:lead:597',
        ], false, null, 'crm', '', (int) $fpKey['id'], 'crm');
        $oldFpId = (int) ($oldFp['lead_id'] ?? 0);
        $c->db->pdo()->prepare("UPDATE leads SET created_at = '2026-12-20 06:00:00', updated_at = '2026-12-20 06:00:00' WHERE id = ?")->execute([$oldFpId]);

        Clock::setTestNowUtc('2026-12-26 08:00:00');
        $fpResync = $kernel->handle(new Request('POST', '/api/v1/crm/field-payment', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $fpKey['raw_key'],
            'HTTP_ACCEPT' => 'application/json',
        ], json_encode([
            'external_id' => 'fp:lead:597',
            'name' => 'Old 597 FailedPay ReSync',
            'phone' => '+918421474888',
        ])));
        $t->assertSame(200, $fpResync->status(), 'Dedup Field Payment push must return 200');
        $fpTodayPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Field Payment', 'date_preset' => 'today'], [], [], []));
        $t->assertSame(200, $fpTodayPage->status());
        $t->assertTrue(str_contains($fpTodayPage->body(), 'Old 597 FailedPay ReSync'), 'Dedup Failed Payment lead synced today must appear in Today 26 Dec view');
    } finally {
        Clock::setTestNowUtc(null);
    }
});

$t->run('Final Customer Sales aggregates Interested leads from Sales and Failed Payment with origin labels and removes B2B/B2C', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_sales_fc', 'name' => 'Sales +Failed Payment', 'status' => 'Live', 'phone' => '+918064272204'],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_sfc', 'number' => '+918064272204', 'direction' => 'Both', 'agent_id' => 'ag_sales_fc', 'agent_name' => 'Sales +Failed Payment', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $_SESSION = [];
    $c->userRepo->create('fcs_admin', 'fcs@test.local', 'FCS Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('fcs_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $salesDept = $c->deptRepo->findByName('Sales');
    $fpDept = $c->deptRepo->findByName('Field Payment');
    $fcDept = $c->deptRepo->findByName('Final Customer Sales');
    $salesId = (int) $salesDept['id'];
    $fpId = (int) $fpDept['id'];
    $fcId = (int) $fcDept['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', 'ag_sales_fc', true);
    $c->deptRepo->updateSettings($fpId, '00:00', '23:59', 'ag_sales_fc', true);
    $c->deptRepo->updateSettings($fcId, '00:00', '23:59', '', true);

    // 1. Existing Interested lead in Sales + Call Received stage in Sales + Field Payment lead with SAME PHONE as Rohan
    $sExistingLead = (int) $c->ingestionService->ingest(['name' => 'Rohan Sales Int', 'phone' => '9876600001', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Interested', call_status = 'Call Received' WHERE id = ?")->execute([$sExistingLead]);

    $sCallRecvLead = (int) $c->ingestionService->ingest(['name' => 'Vikram Sales CallRecv', 'phone' => '9876600003', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Call Received', call_status = 'Call Received', call_duration = 40 WHERE id = ?")->execute([$sCallRecvLead]);

    $fpCallLead = (int) $c->ingestionService->ingest(['name' => 'Meena FailedPay Int', 'phone' => '9876600001', 'source' => 'Client CRM', 'department' => 'Field Payment'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET vozon_call_id = 'fp_int_route_1' WHERE id = ?")->execute([$fpCallLead]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'fp_int_route_1', 'lead_id' => $fpCallLead, 'department_id' => $fpId, 'status' => 'completed', 'duration_seconds' => 45,
        'transcription' => "Agent: Payment link bheju?\nCustomer: Haan bhej do, mujhe Dell laptop lena hai 35000 budget me.", 'started_at' => Clock::utcNow(),
    ]);
    $aiSvc = new \LeadOps\Services\OpenAiCallAnalysisService($c->db->pdo(), $c->logger, 'test-key', 'gpt-4.1-mini', static function (): array {
        return ['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode([
            'summary' => 'Interested in Dell laptop after payment call.', 'interest' => 'interested', 'interview_ready' => 'unclear',
            'reason' => 'Wants Dell laptop 35k', 'candidate_name' => '', 'city' => '', 'branch' => '',
            'interview_notes' => '', 'slot_agreed' => false, 'interview_date' => '', 'interview_time' => '',
            'feedback_status' => '', 'recommended_stage' => 'Interested', 'interested_product' => 'Dell Laptop', 'budget' => '35000', 'customer_requirement' => '35k Dell laptop',
        ])]]]]];
    });
    $t->assertSame(1, $aiSvc->processPending(5));
    $t->assertSame('Interested', $c->leadRepo->findById($fpCallLead)['department_stage']);

    $salesBoard = $c->leadRepo->salesParcelBoardCounts(['department_id' => $salesId, 'department_name' => 'Sales']);
    $fpBoard = $c->leadRepo->salesParcelBoardCounts(['department_id' => $fpId, 'department_name' => 'Field Payment']);
    $t->assertSame(1, $salesBoard['interested'], 'Unclear Call Received lead must NOT be counted as Sales Interested');
    $t->assertSame(1, $salesBoard['other_received'], 'Unclear Call Received lead must go to Sales UNCLEAR column');
    $expectedTotalFinal = $salesBoard['interested'] + $fpBoard['interested'];
    $t->assertSame(2, $expectedTotalFinal, 'Sales (1) + Field Payment (1) genuinely interested must equal 2');

    // 2. Render Final Customer Sales: must include ONLY genuine Interested leads (never generic Call Received)
    $fcPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Final Customer Sales'], [], [], []));
    $t->assertSame(200, $fcPage->status());
    $fcMain = explode('<main class="content-area">', $fcPage->body(), 2)[1] ?? $fcPage->body();
    $t->assertTrue(!str_contains($fcMain, 'B2B') && !str_contains($fcMain, 'B2C'), 'Final Customer Sales must NOT contain B2B or B2C');
    $t->assertTrue(str_contains($fcMain, '+918064272204'), 'Final Customer Sales must display shared Sales/Failed Payment outbound number');
    $t->assertTrue(str_contains($fcMain, 'TOTAL FINAL') && str_contains($fcMain, $expectedTotalFinal . ' matching record(s)'), 'TOTAL FINAL must equal Sales INTERESTED + Failed Payment INTERESTED exactly');
    $t->assertTrue(str_contains($fcMain, 'Rohan Sales Int') && !str_contains($fcMain, 'Vikram Sales CallRecv') && str_contains($fcMain, 'From Sales'), 'Only genuinely interested Sales leads must route to Final Customer Sales');
    $t->assertTrue(str_contains($fcMain, 'Meena FailedPay Int') && str_contains($fcMain, 'From Failed Payment'), 'Failed Payment interested lead must show From Failed Payment badge even if sharing phone with Sales');

    // Filter tabs: From Sales (1) vs From Failed Payment (1)
    $fcSalesOnly = $kernel->handle(new Request('GET', '/department', ['name' => 'Final Customer Sales', 'sub_type' => 'Sales'], [], [], []));
    $t->assertTrue(str_contains($fcSalesOnly->body(), 'Rohan Sales Int') && !str_contains($fcSalesOnly->body(), 'Vikram Sales CallRecv') && !str_contains($fcSalesOnly->body(), 'Meena FailedPay Int') && str_contains($fcSalesOnly->body(), '1 matching record(s)'));
    $fcFpOnly = $kernel->handle(new Request('GET', '/department', ['name' => 'Final Customer Sales', 'sub_type' => 'Failed Payment'], [], [], []));
    $t->assertTrue(str_contains($fcFpOnly->body(), 'Meena FailedPay Int') && !str_contains($fcFpOnly->body(), 'Rohan Sales Int') && str_contains($fcFpOnly->body(), '1 matching record(s)'));

    // 3. Final Customer Sales dials via shared Sales/Failed Payment agent + number, and updates its own stage cleanly
    $fcRows = $c->leadRepo->searchDirectory(['department_id' => $fcId, 'department_name' => 'Final Customer Sales'], 1, 10)['rows'];
    $rohanFcId = 0;
    foreach ($fcRows as $r) {
        if ($r['name'] === 'Rohan Sales Int') {
            $rohanFcId = (int) $r['id'];
        }
    }
    $t->assertTrue($rohanFcId > 0);
    $t->assertTrue((int) $c->db->pdo()->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE department_id = {$fcId} AND status = 'queued'")->fetchColumn() >= 1, 'Routed Final Customer Sales leads must queue calling');
    $fcDisp = $c->dispatchService->dispatchDueJobs(1);
    $t->assertSame(1, $fcDisp['sent'], 'Final Customer Sales must dispatch using shared Sales/Failed Payment number');
    $fcCallReq = $vozon->outboundRequests[0] ?? [];
    $t->assertSame('ag_sales_fc', $fcCallReq['agent_id'] ?? '');
    $t->assertSame('pn_sfc', $fcCallReq['phone_number_id'] ?? '');
    $t->assertSame('final_customer_laptop_sales', $fcCallReq['metadata']['call_purpose'] ?? '');

    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Today Final Order', call_status = 'Call Received', call_duration = 60 WHERE id = ?")->execute([$rohanFcId]);
    $fcBoard = $c->leadRepo->salesParcelBoardCounts(['department_id' => $fcId, 'department_name' => 'Final Customer Sales']);
    $t->assertSame(2, $fcBoard['total_data']);
    $t->assertSame(1, $fcBoard['call_received']);
    $t->assertSame(1, $fcBoard['queued_pending'], 'Queued Final Customer Sales lead must stay in QUEUED before calling');
    $t->assertSame(0, $fcBoard['not_received'], 'Queued Final Customer Sales lead must NOT appear in CALL NOT RECEIVED');
    $t->assertSame('Interested', $c->leadRepo->findById($sExistingLead)['department_stage'], 'Source Sales lead stage must stay Interested for Sales KPI parity');
});

$t->run('Migration 020 clears pre-26-Dec historical Parcel data while keeping 26-Dec Parcel leads, other departments, and blocking pre-reset Vozon calls', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'ag_parcel_mig', 'name' => 'PARCEL ON WEY/HOLD', 'status' => 'Live', 'phone' => '+918064272250'];
    $vozon->phoneNumbers[] = ['id' => 'pn_pmig', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_mig', 'agent_name' => 'PARCEL ON WEY/HOLD', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $pdo = $c->db->pdo();

    $parcelDept = $c->deptRepo->findByName('Parcel');
    $parcelId = (int) $parcelDept['id'];
    $c->deptRepo->updateSettings($parcelId, '09:00', '18:00', 'ag_parcel_mig', true);
    $hrId = (int) $c->deptRepo->findByName('HR Calling')['id'];

    // Old Parcel lead + call + job before 2026-12-26 00:00 IST (2026-12-25 18:30:00 UTC)
    $oldParcelId = $c->leadRepo->create([
        'department_id' => $parcelId, 'source' => 'Client CRM', 'name' => 'Old Dec23 Parcel',
        'phone_raw' => '9876544101', 'phone_e164' => '+919876544101', 'department_stage' => 'Hold',
        'created_at' => '2026-12-23 06:00:00',
    ]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'old_parcel_call_1', 'lead_id' => $oldParcelId, 'department_id' => $parcelId,
        'agent_id' => 'ag_parcel_mig', 'status' => 'completed', 'started_at' => '2026-12-23 06:10:00',
    ]);
    $pdo->prepare("INSERT INTO outbound_call_jobs (lead_id, department_id, campaign_id, idempotency_key, trigger_type, status, attempts, max_attempts, run_after, created_at, updated_at)
                   VALUES (?, ?, NULL, 'old_parcel_job_1', 'auto_new_lead', 'queued', 0, 2, '2026-12-23 06:00:00', '2026-12-23 06:00:00', '2026-12-23 06:00:00')")
        ->execute([$oldParcelId, $parcelId]);

    // Today's (2026-12-26 IST) Parcel lead + Non-Parcel HR lead must BOTH survive
    $todayParcelId = $c->leadRepo->create([
        'department_id' => $parcelId, 'source' => 'Client CRM', 'name' => 'Today Dec26 Hold',
        'phone_raw' => '9876544102', 'phone_e164' => '+919876544102', 'department_stage' => 'Hold',
        'custom_fields_json' => json_encode(['lead_type' => 'Hold', 'parcel_status' => 'Hold']),
        'created_at' => '2026-12-26 04:00:00',
    ]);
    $hrOldId = $c->leadRepo->create([
        'department_id' => $hrId, 'source' => 'Job FB Data', 'name' => 'Old HR Keep',
        'phone_raw' => '9876544103', 'phone_e164' => '+919876544103', 'department_stage' => 'Pending Call',
        'created_at' => '2026-12-20 06:00:00',
    ]);

    $pdo->exec("DELETE FROM schema_migrations WHERE version = '020_clear_old_parcel_data'");
    $c->db->migrate($root . '/database/migrations');

    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$oldParcelId}")->fetchColumn(), 'Old pre-26-Dec Parcel lead must be deleted');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE provider_call_id = 'old_parcel_call_1'")->fetchColumn(), 'Old pre-26-Dec Parcel call must be deleted');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM outbound_call_jobs WHERE idempotency_key = 'old_parcel_job_1'")->fetchColumn(), 'Old pre-26-Dec Parcel job must be deleted');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$todayParcelId}")->fetchColumn(), 'Today 26-Dec Parcel lead must be preserved');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$hrOldId}")->fetchColumn(), 'Other departments must remain untouched');
    $t->assertSame('2026-12-25 18:30:00', (string) $pdo->query("SELECT setting_value FROM system_settings WHERE setting_key = 'parcel_reset_after_utc'")->fetchColumn());

    // Historical pre-reset Vozon call for Parcel must NOT resurrect a lead
    $vozon->listedCallsByAgent['ag_parcel_mig'] = [[
        'id' => 'old_parcel_vozon_resurrect',
        'agentId' => 'ag_parcel_mig',
        'status' => 'completed',
        'durationSeconds' => 22,
        'callerNumber' => '+918064272250',
        'calledNumber' => '+919876544109',
        'startedAt' => '2026-12-24T10:00:00Z',
    ]];
    $c->syncService->syncIncremental(true);
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE department_id = {$parcelId}")->fetchColumn(), 'Pre-reset Parcel Vozon call must not resurrect lead');
});

$t->run('Migration 021 removes orphan Vozon ghost Parcel leads while keeping CRM/manual leads and blocking morning Vozon re-import', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'ag_parcel_21', 'name' => 'PARCEL ON WEY/HOLD', 'status' => 'Live', 'phone' => '+918064272250'];
    $vozon->phoneNumbers[] = ['id' => 'pn_p21', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_21', 'agent_name' => 'PARCEL ON WEY/HOLD', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $pdo = $c->db->pdo();

    $parcelDept = $c->deptRepo->findByName('Parcel');
    $parcelId = (int) $parcelDept['id'];
    $c->deptRepo->updateSettings($parcelId, '09:00', '18:00', 'ag_parcel_21', true);
    $hrId = (int) $c->deptRepo->findByName('HR Calling')['id'];

    $uid = $c->userRepo->create('mig21_admin', 'mig21@test.local', 'Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $apiKey = $c->apiKeyRepo->create('Parcel Ghost Test', $parcelId, 'Client CRM', ['leads:ingest'], 120, $uid);
    $crmRes = $c->ingestionService->ingest([
        'name' => 'Real CRM Parcel',
        'phone' => '9876545201',
        'department' => 'Parcel',
        'external_id' => 'parcel:real:201',
        'custom_fields' => ['parcel_status' => 'On the Way', 'order_id' => 'ORD-201'],
    ], false, null, 'crm', '', (int) $apiKey['id'], 'crm');
    $t->assertTrue($crmRes['ok']);
    $crmLeadId = (int) $crmRes['lead_id'];

    $manualRes = $c->ingestionService->ingest([
        'name' => 'Manual Parcel Order',
        'phone' => '9876545202',
        'department' => 'Parcel',
        'source' => 'Other Data',
        'ai_notes' => 'Manual Entry',
        'custom_fields' => ['parcel_status' => 'Hold', 'order_id' => 'MAN-202'],
    ], false, $uid, 'admin', '', null, 'manual');
    $t->assertTrue($manualRes['ok']);
    $manualLeadId = (int) $manualRes['lead_id'];

    $morningUtcIso = gmdate('Y-m-d\TH:i:s\Z', time() - 3600);
    $morningUtc = gmdate('Y-m-d H:i:s', time() - 3600);
    // Vozon-reimported ghost lead (like 10:42 AM IST morning call)
    $ghostId = $c->leadRepo->create([
        'department_id' => $parcelId, 'source' => 'Other Data', 'name' => 'NIVRUTI GHOST',
        'phone_raw' => '9881534121', 'phone_e164' => '+919881534121', 'department_stage' => 'On the Way',
        'vozon_call_id' => 'ghost_call_1042', 'ai_notes' => 'Synced from Vozon',
        'created_at' => $morningUtc,
    ]);
    $c->leadRepo->recordOrigin($ghostId, 'vozon', 'vozon:call:ghost_call_1042');
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'ghost_call_1042', 'lead_id' => $ghostId, 'department_id' => $parcelId,
        'agent_id' => 'ag_parcel_21', 'status' => 'completed', 'started_at' => $morningUtc,
    ]);

    // Non-Parcel Vozon lead must stay untouched
    $hrGhostId = $c->leadRepo->create([
        'department_id' => $hrId, 'source' => 'Other Data', 'name' => 'HR Vozon Keep',
        'phone_raw' => '9876545209', 'phone_e164' => '+919876545209', 'department_stage' => 'Pending Call',
        'vozon_call_id' => 'hr_call_keep_1',
    ]);
    $c->leadRepo->recordOrigin($hrGhostId, 'vozon', 'vozon:call:hr_call_keep_1');

    $pdo->exec("DELETE FROM schema_migrations WHERE version = '021_clear_parcel_vozon_ghosts'");
    $c->db->migrate($root . '/database/migrations');

    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$ghostId}")->fetchColumn(), 'Orphan Vozon Parcel ghost lead must be deleted');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE provider_call_id = 'ghost_call_1042'")->fetchColumn(), 'Orphan Vozon Parcel ghost call must be deleted');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$crmLeadId}")->fetchColumn(), 'Real CRM Parcel lead must survive');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$manualLeadId}")->fetchColumn(), 'Manual Parcel lead must survive');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE id = {$hrGhostId}")->fetchColumn(), 'Non-Parcel Vozon lead must survive');

    // Re-syncing that earlier morning call (before migration time) must NOT resurrect the ghost lead
    $vozon->listedCallsByAgent['ag_parcel_21'] = [[
        'id' => 'ghost_call_1042',
        'agentId' => 'ag_parcel_21',
        'status' => 'completed',
        'durationSeconds' => 3,
        'callerNumber' => '+918064272250',
        'calledNumber' => '+919881534121',
        'startedAt' => $morningUtcIso,
    ]];
    $c->syncService->syncIncremental(true);
    $t->assertSame(2, (int) $pdo->query("SELECT COUNT(*) FROM leads WHERE department_id = {$parcelId}")->fetchColumn(), 'Morning pre-cleanup Parcel Vozon call must not resurrect ghost lead');
});

$t->run('VozonSyncService and Migration 022 prevent old Vozon calls from attaching to new Parcel Hold/On the Way orders', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'ag_parcel_22', 'name' => 'PARCEL ON WEY/HOLD', 'status' => 'Live', 'phone' => '+918064272250'];
    $vozon->phoneNumbers[] = ['id' => 'pn_p22', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_22', 'agent_name' => 'PARCEL ON WEY/HOLD', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);
    $pdo = $c->db->pdo();

    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $c->deptRepo->updateSettings($parcelId, '09:00', '18:00', 'ag_parcel_22', true);

    $uid = $c->userRepo->create('mig22_admin', 'mig22@test.local', 'Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $apiKey = $c->apiKeyRepo->create('Parcel PreCall Test', $parcelId, 'Client CRM', ['leads:ingest'], 120, $uid);

    // 1. New Parcel Hold order created just now; Vozon already has 5 morning failed calls (8h earlier) for same phone
    $holdRes = $c->ingestionService->ingest([
        'name' => 'SHASHIKANT PATIL',
        'phone' => '8275591577',
        'department' => 'Parcel',
        'external_id' => 'parcel:hold:4449',
        'custom_fields' => ['parcel_status' => 'Hold', 'order_id' => 'HOLD-4449'],
    ], false, null, 'crm', '', (int) $apiKey['id'], 'crm');
    $t->assertTrue($holdRes['ok']);
    $holdLeadId = (int) $holdRes['lead_id'];

    $oldMorningIso = gmdate('Y-m-d\TH:i:s\Z', time() - 28800);
    $vozon->listedCallsByAgent['ag_parcel_22'] = [
        [
            'id' => 'old_morning_fail_1',
            'agentId' => 'ag_parcel_22',
            'status' => 'failed',
            'durationSeconds' => 6,
            'callerNumber' => '+918064272250',
            'calledNumber' => '+918275591577',
            'startedAt' => $oldMorningIso,
        ],
    ];
    $c->syncService->syncIncremental(true);

    $afterSync = $c->leadRepo->findById($holdLeadId);
    $t->assertSame('Pending Call', (string) ($afterSync['call_status'] ?? ''), 'Old morning Vozon call must not overwrite brand-new Parcel Hold lead status');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE lead_id = {$holdLeadId}")->fetchColumn(), 'Old morning Vozon call must not attach to new Parcel Hold lead');

    // 2. Simulate pre-022 polluted lead + legitimate post-creation lead and run Migration 022
    $oldMorningUtc = gmdate('Y-m-d H:i:s', time() - 28800);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'old_morning_fail_polluted',
        'lead_id' => $holdLeadId,
        'department_id' => $parcelId,
        'agent_id' => 'ag_parcel_22',
        'to_number' => '+918275591577',
        'status' => 'failed',
        'duration_sec' => 6,
        'started_at' => $oldMorningUtc,
    ]);
    $pdo->prepare("UPDATE leads SET call_status = 'Not Received', vozon_call_id = 'old_morning_fail_polluted', call_duration = 6 WHERE id = ?")
        ->execute([$holdLeadId]);

    $legitRes = $c->ingestionService->ingest([
        'name' => 'SANDIP LEGIT',
        'phone' => '7698026822',
        'department' => 'Parcel',
        'external_id' => 'parcel:way:3915',
        'custom_fields' => ['parcel_status' => 'On the Way', 'order_id' => 'WAY-3915'],
    ], false, null, 'crm', '', (int) $apiKey['id'], 'crm');
    $legitId = (int) $legitRes['lead_id'];
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'legit_parcel_call_1',
        'lead_id' => $legitId,
        'department_id' => $parcelId,
        'agent_id' => 'ag_parcel_22',
        'to_number' => '+917698026822',
        'status' => 'completed',
        'duration_sec' => 25,
        'started_at' => gmdate('Y-m-d H:i:s', time() + 60),
    ]);
    $pdo->prepare("UPDATE leads SET call_status = 'Call Received', department_stage = 'All Done', vozon_call_id = 'legit_parcel_call_1' WHERE id = ?")
        ->execute([$legitId]);

    $pdo->exec("DELETE FROM schema_migrations WHERE version = '022_strip_pre_reset_parcel_calls'");
    $c->db->migrate($root . '/database/migrations');

    $repairedHold = $c->leadRepo->findById($holdLeadId);
    $t->assertSame('Pending Call', (string) ($repairedHold['call_status'] ?? ''), 'Migration 022 must reset polluted Hold lead back to Pending Call');
    $t->assertSame('', (string) ($repairedHold['vozon_call_id'] ?? ''), 'Migration 022 must clear old vozon_call_id on polluted Hold lead');
    $t->assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE lead_id = {$holdLeadId}")->fetchColumn(), 'Migration 022 must remove pre-creation calls');

    $preservedLegit = $c->leadRepo->findById($legitId);
    $t->assertSame('All Done', (string) ($preservedLegit['department_stage'] ?? ''), 'Migration 022 must preserve legitimate post-creation Parcel calls');
    $t->assertSame(1, (int) $pdo->query("SELECT COUNT(*) FROM calls WHERE lead_id = {$legitId}")->fetchColumn());
});

$t->run('Parcel CALL_RECEIVED and unclear answered calls map to Other Problem across Vozon sync, OpenAI analysis, KPIs and cards', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents[] = ['id' => 'ag_parcel_op', 'name' => 'PARCEL ON WEY/HOLD', 'status' => 'Live', 'phone' => '+918064272250'];
    $vozon->phoneNumbers[] = ['id' => 'pn_pop', 'number' => '+918064272250', 'direction' => 'Both', 'agent_id' => 'ag_parcel_op', 'agent_name' => 'PARCEL ON WEY/HOLD', 'status' => 'Ready'];
    [$c] = makeTestContainer($root, $vozon);

    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    $c->deptRepo->updateSettings($parcelId, '09:00', '18:00', 'ag_parcel_op', true);

    $lead1 = (int) $c->ingestionService->ingest([
        'name' => 'Unclear Vozon Parcel',
        'phone' => '9876546301',
        'department' => 'Parcel',
        'custom_fields' => ['parcel_status' => 'On the Way'],
    ], false)['lead_id'];
    $lead2 = (int) $c->ingestionService->ingest([
        'name' => 'Unclear OpenAI Parcel',
        'phone' => '9876546302',
        'department' => 'Parcel',
        'department_stage' => 'Hold',
        'custom_fields' => ['parcel_status' => 'Hold', 'lead_type' => 'Hold'],
    ], false)['lead_id'];

    // 1. Vozon returns completed call with CALL_RECEIVED / no clear stage -> must map directly to Other Problem
    $nowIso = gmdate('Y-m-d\TH:i:s\Z', time() + 60);
    $vozon->listedCallsByAgent['ag_parcel_op'] = [
        [
            'id' => 'parcel_vz_call_received_1',
            'agentId' => 'ag_parcel_op',
            'status' => 'completed',
            'durationSeconds' => 24,
            'callerNumber' => '+918064272250',
            'calledNumber' => '+919876546301',
            'structuredOutput' => ['parcel_call_status' => 'CALL_RECEIVED'],
            'metadata' => ['leadId' => (string) $lead1],
            'startedAt' => $nowIso,
        ],
    ];
    $c->syncService->syncIncremental(true);
    $t->assertSame('Other Problem', (string) $c->leadRepo->findById($lead1)['department_stage'], 'Vozon CALL_RECEIVED must resolve to Other Problem');

    // 2. OpenAI returns unclear / Call Received recommendation -> must resolve to Other Problem (never All Done or On the Way/Hold)
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'parcel_oa_unclear_2',
        'lead_id' => $lead2,
        'department_id' => $parcelId,
        'agent_id' => 'ag_parcel_op',
        'to_number' => '+919876546302',
        'status' => 'completed',
        'duration_sec' => 19,
        'transcription' => "Assistant: Aapka parcel hold par hai.\nUser: Haan hello awaaz cut rahi hai",
        'started_at' => gmdate('Y-m-d H:i:s', time() + 60),
    ]);
    $oa = new \LeadOps\Services\OpenAiCallAnalysisService(
        $c->db->pdo(),
        $c->logger,
        'sk-test',
        'gpt-4o-mini',
        static fn (array $body): array => [
            'status' => 'completed',
            'output' => [[
                'content' => [[
                    'type' => 'output_text',
                    'text' => json_encode([
                        'summary' => 'Voice broke off; outcome unclear.',
                        'interest' => 'unclear',
                        'interview_ready' => 'unclear',
                        'reason' => 'Unclear response',
                        'candidate_name' => '',
                        'city' => '',
                        'branch' => '',
                        'interview_notes' => '',
                        'slot_agreed' => false,
                        'interview_date' => '',
                        'interview_time' => '',
                        'recommended_stage' => 'Call Received',
                        'feedback_status' => '',
                    ]),
                ]],
            ]],
        ],
        $c->interviewRepo
    );
    $processed = $oa->processPending(5);
    $t->assertSame(1, $processed);
    $t->assertSame('Other Problem', (string) $c->leadRepo->findById($lead2)['department_stage'], 'Unclear OpenAI Parcel Hold classification must resolve to Other Problem');
    $holdBoardAfter = $c->leadRepo->salesParcelBoardCounts(['department_id' => $parcelId, 'department_name' => 'Parcel', 'sub_type' => 'Hold']);
    $t->assertSame(1, $holdBoardAfter['hold_count'] ?? -1, 'Hold lead mapped to Other Problem must remain in Parcel Hold');
    $t->assertSame(1, $holdBoardAfter['other_problem'] ?? -1, 'Unclear Hold call must count under Parcel Hold OTHER PROBLEM');
});

$t->run('Per-department AI Prompt modal saves custom prompts, routes unclear Call Received to UNCLEAR, and re-analyzes full transcripts', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('prompt_admin', 'prompt@test.local', 'Prompt Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('prompt_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', '', true);

    // 1. UI renders AI Prompt button & modal (with Save Prompt only, no manual analyzer button) across departments
    foreach ([
        ['name' => 'Sales'],
        ['name' => 'Parcel', 'sub_type' => 'Hold'],
        ['name' => 'HR Calling'],
        ['name' => 'HR Interview'],
    ] as $qView) {
        $html = $kernel->handle(new Request('GET', '/department', $qView, [], [], []))->body();
        $t->assertTrue(str_contains($html, 'data-open-dialog="deptPromptDialog"') && str_contains($html, 'id="deptPromptDialog"'), 'Department view must render AI Prompt button and dialog: ' . json_encode($qView));
        $t->assertTrue(!str_contains($html, 'Re-Analyze Calls') && !str_contains($html, 'Save &amp; Re-Analyze'), 'Prompt modal must NOT show manual analyzer buttons');
    }

    // 2. Save custom prompt & requeue an already-'done' Sales call whose transcript is vague ("hello...")
    $leadId = (int) $c->ingestionService->ingest(['name' => 'Vague Sales Call', 'phone' => '9876547401', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $c->db->pdo()->prepare("UPDATE leads SET department_stage = 'Interested', call_status = 'Call Received', vozon_call_id = 'sales_reanalyze_1' WHERE id = ?")->execute([$leadId]);
    $c->callRepo->upsertByProviderCallId([
        'provider_call_id' => 'sales_reanalyze_1',
        'lead_id' => $leadId,
        'department_id' => $salesId,
        'to_number' => '+919876547401',
        'status' => 'completed',
        'duration_sec' => 14,
        'transcription' => "Agent: Namaste Computer Bazar se baat kar rahe hain.\nCustomer: Hello hello awaz nahi aa rahi.",
        'started_at' => Clock::utcNow(),
    ]);
    $c->db->pdo()->prepare("UPDATE calls SET ai_analysis_status = 'done', ai_analysis_hash = 'old_hash' WHERE provider_call_id = 'sales_reanalyze_1'")->execute();

    $customPrompt = 'CUSTOM SALES RULE: Put short or unclear calls in Call Received, NEVER Interested unless customer asks to buy a laptop.';
    $saveRes = $kernel->handle(new Request('POST', '/department/ai-prompt', [], [
        '_csrf' => $csrf,
        'department' => 'Sales',
        'sub_type' => '',
        'action_mode' => 'save',
        'ai_prompt' => $customPrompt,
        'redirect_to' => '/department?name=Sales',
    ], [], []));
    $t->assertSame(302, $saveRes->status());

    // Prompt saved cleanly in system_settings and saving automatically resets existing calls to pending for re-analysis
    $t->assertSame($customPrompt, $c->settingsRepo->get('dept_ai_prompt:sales'));
    $t->assertSame('pending', (string) $c->db->pdo()->query("SELECT ai_analysis_status FROM calls WHERE provider_call_id = 'sales_reanalyze_1'")->fetchColumn(), 'Saving prompt must automatically mark existing calls pending for re-analysis');

    // 3. Running OpenAiCallAnalysisService sends custom prompt + reclassifies unclear call from Interested -> Call Received (OTHER CALLS)
    $seenPrompt = '';
    $oa = new \LeadOps\Services\OpenAiCallAnalysisService(
        $c->db->pdo(),
        $c->logger,
        'sk-test',
        'gpt-4.1-mini',
        static function (array $body) use (&$seenPrompt): array {
            $seenPrompt = (string) ($body['input'][0]['content'] ?? '');
            return [
                'status' => 'completed',
                'output' => [[
                    'content' => [[
                        'type' => 'output_text',
                        'text' => json_encode([
                            'summary' => 'Voice unclear; no buying interest expressed.',
                            'interest' => 'unclear',
                            'interview_ready' => 'unclear',
                            'reason' => 'Short unclear call',
                            'candidate_name' => '',
                            'city' => '',
                            'branch' => '',
                            'interview_notes' => '',
                            'slot_agreed' => false,
                            'interview_date' => '',
                            'interview_time' => '',
                            'recommended_stage' => 'Call Received',
                            'feedback_status' => '',
                            'interested_product' => '',
                            'budget' => '',
                            'customer_requirement' => '',
                        ]),
                    ]],
                ]],
            ];
        },
        $c->interviewRepo
    );
    $t->assertSame(1, $oa->processPending(5, true, $salesId));
    $t->assertTrue(str_contains($seenPrompt, $customPrompt), 'OpenAI call analysis must use saved custom department prompt');
    $updatedLead = $c->leadRepo->findById($leadId);
    $t->assertSame('Call Received', (string) ($updatedLead['department_stage'] ?? ''), 'Re-analyzed vague call must move out of Interested to Call Received');
    $board = $c->leadRepo->salesParcelBoardCounts(['department_id' => $salesId, 'department_name' => 'Sales']);
    $t->assertSame(0, $board['interested'], 'Unclear Call Received lead must NOT count under INTERESTED');
    $t->assertSame(1, $board['other_received'], 'Unclear Call Received lead must count under UNCLEAR');
    $unclearPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Sales', 'stage' => 'Unclear'], [], [], []))->body();
    $t->assertTrue(str_contains($unclearPage, '>UNCLEAR<') && str_contains($unclearPage, '1 matching record(s)'), 'Clicking UNCLEAR card must open Unclear leads');
});

$t->run('Today and Yesterday date filters keep previous-day Parcel/Sales leads out of Today even when called today after midnight IST', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('date_iso_admin', 'dateiso@test.local', 'Date Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('date_iso_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);

    $parcelId = (int) $c->deptRepo->findByName('Parcel')['id'];
    Clock::setTestNowUtc('2026-12-27 05:00:00'); // 27 Dec 10:30 AM IST
    try {
        // 1. Parcel On the Way + Hold leads created YESTERDAY (26 Dec 16:00 IST = 10:30 UTC), called TODAY (27 Dec 10:15 IST)
        Clock::setTestNowUtc('2026-12-26 10:30:00');
        $yestWayId = (int) $c->ingestionService->ingest([
            'name' => 'Yesterday OTW Lead', 'phone' => '9876591001', 'source' => 'Client CRM',
            'department' => 'Parcel', 'department_stage' => 'On the Way',
            'custom_fields' => ['parcel_status' => 'On the Way', 'lead_type' => 'On the Way'],
        ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];
        $yestHoldId = (int) $c->ingestionService->ingest([
            'name' => 'Yesterday Hold Lead', 'phone' => '9876591002', 'source' => 'Client CRM',
            'department' => 'Parcel', 'department_stage' => 'Hold',
            'custom_fields' => ['parcel_status' => 'Hold', 'lead_type' => 'Hold'],
        ], false, null, 'crm', '', null, 'crm', 1)['lead_id'];

        // Simulate morning calls placed TODAY (27 Dec 10:15 IST = 04:45 UTC) on yesterday's leads
        Clock::setTestNowUtc('2026-12-27 04:45:00');
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => 'yest_otw_called_today', 'lead_id' => $yestWayId, 'department_id' => $parcelId,
            'to_number' => '+919876591001', 'status' => 'completed', 'duration_seconds' => 20, 'started_at' => '2026-12-27 04:45:00',
        ]);
        $c->callRepo->upsertByProviderCallId([
            'provider_call_id' => 'yest_hold_called_today', 'lead_id' => $yestHoldId, 'department_id' => $parcelId,
            'to_number' => '+919876591002', 'status' => 'completed', 'duration_seconds' => 22, 'started_at' => '2026-12-27 04:46:00',
        ]);

        // 2. Fresh leads created TODAY after 12:00 AM IST (27 Dec 01:00 IST = 26 Dec 19:30 UTC)
        Clock::setTestNowUtc('2026-12-26 19:30:00');
        $c->ingestionService->ingest([
            'name' => 'Today OTW Fresh', 'phone' => '9876591003', 'source' => 'Client CRM',
            'department' => 'Parcel', 'department_stage' => 'On the Way',
            'custom_fields' => ['parcel_status' => 'On the Way', 'lead_type' => 'On the Way'],
        ], false, null, 'crm', '', null, 'crm', 1);
        $c->ingestionService->ingest([
            'name' => 'Today Hold Fresh', 'phone' => '9876591004', 'source' => 'Client CRM',
            'department' => 'Parcel', 'department_stage' => 'Hold',
            'custom_fields' => ['parcel_status' => 'Hold', 'lead_type' => 'Hold'],
        ], false, null, 'crm', '', null, 'crm', 1);

        Clock::setTestNowUtc('2026-12-27 05:00:00'); // Now = 27 Dec 10:30 AM IST

        // Parcel On the Way: All=2, Today=1 (only after midnight IST), Yesterday=1 (stays in Yesterday despite 27 Dec call)
        $otwAll = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel'], [], [], []))->body();
        $otwToday = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'date_preset' => 'today'], [], [], []))->body();
        $otwYest = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'date_preset' => 'yesterday'], [], [], []))->body();
        $t->assertTrue(str_contains($otwAll, '2 matching record(s)'));
        $t->assertTrue(str_contains($otwToday, '1 matching record(s)') && str_contains($otwToday, 'Today OTW Fresh') && !str_contains($otwToday, 'Yesterday OTW Lead'), 'Today filter must ONLY include post-midnight 27 Dec OTW leads');
        $t->assertTrue(str_contains($otwYest, '1 matching record(s)') && str_contains($otwYest, 'Yesterday OTW Lead') && !str_contains($otwYest, 'Today OTW Fresh'), 'Yesterday filter must preserve 26 Dec OTW leads even if called today');

        // Parcel Hold: All=2, Today=1, Yesterday=1
        $holdAll = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold'], [], [], []))->body();
        $holdToday = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold', 'date_preset' => 'today'], [], [], []))->body();
        $holdYest = $kernel->handle(new Request('GET', '/department', ['name' => 'Parcel', 'sub_type' => 'Hold', 'date_preset' => 'yesterday'], [], [], []))->body();
        $t->assertTrue(str_contains($holdAll, '2 matching record(s)'));
        $t->assertTrue(str_contains($holdToday, '1 matching record(s)') && str_contains($holdToday, 'Today Hold Fresh') && !str_contains($holdToday, 'Yesterday Hold Lead'), 'Today filter must ONLY include post-midnight 27 Dec Hold leads');
        $t->assertTrue(str_contains($holdYest, '1 matching record(s)') && str_contains($holdYest, 'Yesterday Hold Lead') && !str_contains($holdYest, 'Today Hold Fresh'), 'Yesterday filter must preserve 26 Dec Hold leads even if called today');
    } finally {
        Clock::setTestNowUtc(null);
    }
});

$t->run('Final Customer Sales shares Sales/Failed Payment number and Feedback + RTO share one agent/number across UI, dispatch, settings, and sync', function () use ($root, $t): void {
    $vozon = new FakeVozonClient();
    $vozon->agents = [
        ['id' => 'ag_sales_shared', 'name' => 'Sales +Failed Payment', 'status' => 'Live', 'phone' => '+918064272204'],
        ['id' => 'ag_fc_separate', 'name' => 'Final Customer Separate', 'status' => 'Live', 'phone' => '+918064272211'],
        ['id' => 'ag_fb_rto', 'name' => 'Feedback + RTO', 'status' => 'Live', 'phone' => '+918064272299'],
        ['id' => 'ag_rto_old', 'name' => 'RTO Legacy NoPhone', 'status' => 'Live', 'phone' => ''],
    ];
    $vozon->phoneNumbers = [
        ['id' => 'pn_sales_shared', 'number' => '+918064272204', 'direction' => 'Both', 'agent_id' => 'ag_sales_shared', 'agent_name' => 'Sales +Failed Payment', 'status' => 'Ready'],
        ['id' => 'pn_fc_sep', 'number' => '+918064272211', 'direction' => 'Both', 'agent_id' => 'ag_fc_separate', 'agent_name' => 'Final Customer Separate', 'status' => 'Ready'],
        ['id' => 'pn_fb_rto', 'number' => '+918064272299', 'direction' => 'Both', 'agent_id' => 'ag_fb_rto', 'agent_name' => 'Feedback + RTO', 'status' => 'Ready'],
    ];
    [$c] = makeTestContainer($root, $vozon);
    $c->dispatchService->configurePacing(0, static function (): void {}, sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pace_shared_fb_rto_' . bin2hex(random_bytes(4)) . '.json', 1, 5);
    $_SESSION = [];
    $c->userRepo->create('wire_admin', 'wire@test.local', 'Wire Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('wire_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $salesDept = $c->deptRepo->findByName('Sales');
    $fpDept = $c->deptRepo->findByName('Field Payment');
    $fcDept = $c->deptRepo->findByName('Final Customer Sales');
    $fbDept = $c->deptRepo->findByName('Feedback');
    $rtoDept = $c->deptRepo->findByName('RTO');
    $complaintsDept = $c->deptRepo->findByName('Complaints');

    // Start with stale/separate agents on Final Customer Sales & RTO
    $c->deptRepo->updateSettings((int) $salesDept['id'], '00:00', '23:59', 'ag_sales_shared', true);
    $c->deptRepo->updateSettings((int) $fpDept['id'], '00:00', '23:59', 'ag_sales_shared', true);
    $c->deptRepo->updateSettings((int) $fcDept['id'], '00:00', '23:59', 'ag_fc_separate', true);
    $c->deptRepo->updateSettings((int) $fbDept['id'], '00:00', '23:59', 'ag_fb_rto', true);
    $c->deptRepo->updateSettings((int) $rtoDept['id'], '00:00', '23:59', 'ag_rto_old', true);

    // 1. UI header must ALWAYS show Sales + Failed Payment number on Final Customer Sales and unified Feedback + RTO on both
    $fcUi = $kernel->handle(new Request('GET', '/department', ['name' => 'Final Customer Sales'], [], [], []))->body();
    $fbUi = $kernel->handle(new Request('GET', '/department', ['name' => 'Feedback'], [], [], []))->body();
    $rtoUi = $kernel->handle(new Request('GET', '/department', ['name' => 'RTO'], [], [], []))->body();
    $t->assertTrue(str_contains($fcUi, '+918064272204') && str_contains($fcUi, 'Sales +Failed Payment'), 'Final Customer Sales UI must attach to Sales + Failed Payment agent/number');
    $t->assertTrue(str_contains($fbUi, '+918064272299') && str_contains($fbUi, 'Feedback + RTO'), 'Feedback UI must show shared Feedback + RTO number');
    $t->assertTrue(str_contains($rtoUi, '+918064272299') && str_contains($rtoUi, 'Feedback + RTO'), 'RTO UI must show shared Feedback + RTO number');

    // 2. Auto-discovery & sync unifies Final Customer Sales onto ag_sales_shared and Feedback + Complaints + RTO onto ag_fb_rto
    $c->syncService->bindDiscoveredAgentsToDepartments($vozon->agents);
    $t->assertSame('ag_sales_shared', $c->deptRepo->findByName('Final Customer Sales')['vozon_agent_id']);
    $t->assertSame('ag_fb_rto', $c->deptRepo->findByName('Feedback')['vozon_agent_id']);
    $t->assertSame('ag_fb_rto', $c->deptRepo->findByName('RTO')['vozon_agent_id']);
    if ($complaintsDept !== null) {
        $t->assertSame('ag_fb_rto', $c->deptRepo->findByName('Complaints')['vozon_agent_id']);
    }

    // 3. Re-test dispatch override even if Final Customer Sales was temporarily bound to ag_fc_separate
    $c->deptRepo->updateSettings((int) $fcDept['id'], '00:00', '23:59', 'ag_fc_separate', true);
    $fcLead = (int) $c->ingestionService->ingest(['name' => 'Final Laptop Buyer', 'phone' => '9876810001', 'source' => 'Client CRM', 'department' => 'Final Customer Sales'], true)['lead_id'];
    $fbLead = (int) $c->ingestionService->ingest([
        'name' => 'Feedback Customer', 'phone' => '9876810002', 'source' => 'Client CRM', 'department' => 'Feedback',
        'custom_fields' => ['order_id' => 'ORD-FB-99', 'order_status' => 'completed', 'delivered_at' => gmdate('Y-m-d\TH:i:s\Z', time() - 14400)],
    ], true)['lead_id'];
    $rtoLead = (int) $c->ingestionService->ingest([
        'name' => 'RTO Customer', 'phone' => '9876810003', 'source' => 'Client CRM', 'department' => 'RTO',
        'custom_fields' => ['order_id' => 'ORD-RTO-77', 'parcel_status' => 'RTO'],
    ], true)['lead_id'];

    $d1 = $c->dispatchService->dispatchDueJobs(10);
    // Round 1: Final Customer Sales dispatches on ag_sales_shared; Feedback dispatches on ag_fb_rto -> 2 sent (1 concurrency/agent)
    $t->assertSame(2, $d1['sent']);
    $c->db->pdo()->exec("UPDATE calls SET status = 'completed', duration_sec = 25");
    // Round 2: RTO dispatches on the exact same ag_fb_rto agent!
    $d2 = $c->dispatchService->dispatchDueJobs(10);
    $t->assertSame(1, $d2['sent']);

    $reqByLead = [];
    foreach ($vozon->outboundRequests as $req) {
        $reqByLead[(int) ($req['metadata']['leadId'] ?? 0)] = $req;
    }
    $t->assertSame('ag_sales_shared', $reqByLead[$fcLead]['agent_id'] ?? '', 'Final Customer Sales auto-call must use Sales/Failed Payment shared agent');
    $t->assertSame('pn_sales_shared', $reqByLead[$fcLead]['phone_number_id'] ?? '', 'Final Customer Sales auto-call must use Sales/Failed Payment shared phone');
    $t->assertSame('ag_fb_rto', $reqByLead[$fbLead]['agent_id'] ?? '', 'Feedback auto-call must use shared Feedback + RTO agent');
    $t->assertSame('pn_fb_rto', $reqByLead[$fbLead]['phone_number_id'] ?? '');
    $t->assertSame('post_delivery_feedback', $reqByLead[$fbLead]['metadata']['variables']['call_purpose'] ?? '');
    $t->assertTrue(str_contains((string) ($reqByLead[$fbLead]['metadata']['variables']['data_guidance'] ?? ''), 'POST-DELIVERY FEEDBACK'));
    $t->assertSame('ag_fb_rto', $reqByLead[$rtoLead]['agent_id'] ?? '', 'RTO auto-call must use shared Feedback + RTO agent');
    $t->assertSame('pn_fb_rto', $reqByLead[$rtoLead]['phone_number_id'] ?? '');
    $t->assertSame('rto_confirmation', $reqByLead[$rtoLead]['metadata']['variables']['call_purpose'] ?? '');
    $t->assertTrue(str_contains((string) ($reqByLead[$rtoLead]['metadata']['variables']['data_guidance'] ?? ''), 'RTO CONFIRMATION MODE'));

    // Manual call on Final Customer Sales also strictly uses Sales/Failed Payment agent + number
    $fcManualLead = (int) $c->ingestionService->ingest(['name' => 'Manual Final Buyer', 'phone' => '9876810004', 'source' => 'Manual', 'department' => 'Final Customer Sales'], false)['lead_id'];
    $manRes = $c->dispatchService->triggerManualCall($fcManualLead, 1, 'admin', '127.0.0.1');
    $t->assertTrue($manRes['success']);
    $lastReq = $vozon->outboundRequests[count($vozon->outboundRequests) - 1] ?? [];
    $t->assertSame('ag_sales_shared', $lastReq['agent_id'] ?? '', 'Final Customer Sales manual call must use Sales/Failed Payment shared agent');
    $t->assertSame('pn_sales_shared', $lastReq['phone_number_id'] ?? '');

    // 4. Webhook/sync without metadata.department keeps RTO call inside RTO and Feedback call inside Feedback on shared agent
    $rtoCallId = (string) $c->db->pdo()->query("SELECT provider_call_id FROM calls WHERE lead_id = {$rtoLead} LIMIT 1")->fetchColumn();
    $vozon->detailCalls[$rtoCallId] = [
        'id' => $rtoCallId, 'agentId' => 'ag_fb_rto', 'status' => 'completed', 'durationSeconds' => 33,
        'calledNumber' => '+919876810003', 'metadata' => ['leadId' => (string) $rtoLead],
    ];
    $c->syncService->refreshSingleCallById($rtoCallId);
    $t->assertSame((int) $rtoDept['id'], (int) $c->callRepo->findByProviderCallId($rtoCallId)['department_id'], 'Synced RTO call on shared agent must stay in RTO');

    // 5. Settings page shows shared group hints & binding Feedback syncs RTO cleanly
    $settingsHtml = $kernel->handle(new Request('GET', '/department-settings', [], [], [], []))->body();
    $t->assertTrue(str_contains($settingsHtml, 'Shared number: uses Sales + Failed Payment Vozon agent/number'));
    $t->assertTrue(str_contains($settingsHtml, 'Shared: Feedback &amp; Complaints + RTO use 1 agent/number'));

    $bindRes = $kernel->handle(new Request('POST', '/department/bind-agent', [], [
        '_csrf' => $csrf, 'department' => 'RTO', 'vozon_agent_id' => 'ag_fb_rto', 'redirect_to' => '/department?name=RTO',
    ], [], []));
    $t->assertSame(302, $bindRes->status());
    $t->assertSame('ag_fb_rto', $c->deptRepo->findByName('Feedback')['vozon_agent_id'], 'Binding RTO must sync Feedback');
    $t->assertSame('ag_fb_rto', $c->deptRepo->findByName('RTO')['vozon_agent_id']);
});

$t->run('SaaS dashboard audit: every Update Status option exists in top filter, RTO/Feedback/Sales/HR KPI equations match 1:1, and Performance Matrices stay accurate', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $_SESSION = [];
    $c->userRepo->create('saas_audit', 'saas@test.local', 'SaaS Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $c->auth->attemptLogin('saas_audit', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $csrf = CsrfGuard::token();

    $salesId = (int) $c->deptRepo->findByName('Sales')['id'];
    $c->deptRepo->updateSettings($salesId, '00:00', '23:59', '', true);

    // 1. Seed a lead in each department so every workspace renders rows + Update Status menus + filters
    $deptsToCheck = ['HR Calling', 'Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order', 'Feedback', 'RTO', 'Parcel'];
    foreach ($deptsToCheck as $idx => $dName) {
        $lid = (int) $c->ingestionService->ingest([
            'name' => 'Parity Lead ' . $idx,
            'phone' => '98769100' . str_pad((string) $idx, 2, '0', STR_PAD_LEFT),
            'source' => 'Client CRM',
            'department' => $dName,
            'custom_fields' => ['order_id' => 'ORD-PAR-' . $idx],
        ], false)['lead_id'];
        if ($dName === 'HR Calling') {
            $c->callRepo->upsertByProviderCallId([
                'provider_call_id' => 'par_hr_call',
                'lead_id' => $lid,
                'department_id' => (int) $c->deptRepo->findByName('HR Calling')['id'],
                'to_number' => '+919876910000',
                'status' => 'completed',
                'duration_sec' => 30,
                'started_at' => Clock::utcNow(),
            ]);
        }
    }

    // 2. Assert every Update Status option on each page exists inside that page's top filter <select>
    foreach ($deptsToCheck as $dName) {
        $html = $kernel->handle(new Request('GET', '/department', ['name' => $dName], [], [], []))->body();
        preg_match('/<select[^>]*id="deptStageSel"[^>]*>(.*?)<\/select>/s', $html, $selMatch);
        $t->assertTrue(!empty($selMatch[1]), $dName . ' must render top stage filter select');
        $filterSelectHtml = (string) ($selMatch[1] ?? '');

        if ($dName === 'HR Calling') {
            foreach (['Calling', 'Dispatch Failed', 'Pending Call', 'Call Received', 'Not Received', 'Call Failed', 'Interview Interested', 'Not Interested', 'Wrong Number', 'Not Called', 'Queued'] as $hrOpt) {
                $t->assertTrue(str_contains($filterSelectHtml, 'value="' . htmlspecialchars($hrOpt, ENT_QUOTES) . '"'), "HR Calling top filter missing {$hrOpt}");
            }
        } else {
            preg_match_all('/name="department_stage"\s+value="([^"]+)"/s', $html, $btnMatches);
            $rowUpdateOpts = array_values(array_unique($btnMatches[1] ?? []));
            $t->assertTrue($rowUpdateOpts !== [], $dName . ' must render row Update Status buttons');
            foreach ($rowUpdateOpts as $optRaw) {
                $optDecoded = html_entity_decode($optRaw, ENT_QUOTES);
                $t->assertTrue(
                    str_contains($filterSelectHtml, 'value="' . $optRaw . '"') || str_contains($filterSelectHtml, 'value="' . $optDecoded . '"'),
                    "{$dName}: Update Status option '{$optDecoded}' missing from top filter dropdown"
                );
            }
        }
    }

    // 3. Feedback -> Resolved counts inside CALL RECEIVED; RTO -> Pending Call from yesterday matches OLD CUSTOMER PENDING CALL 1:1
    $fbLead = (int) $c->ingestionService->ingest(['name' => 'FB Resolved Test', 'phone' => '9876910055', 'source' => 'Client CRM', 'department' => 'Feedback', 'custom_fields' => ['order_id' => 'ORD-FB-RES']], false)['lead_id'];
    $resUpd = $kernel->handle(new Request('POST', '/department/stage', [], [
        '_csrf' => $csrf, 'department' => 'Feedback', 'lead_id' => (string) $fbLead, 'department_stage' => 'Resolved',
    ], [], []));
    $t->assertSame(302, $resUpd->status());
    $fbRecvPage = $kernel->handle(new Request('GET', '/department', ['name' => 'Feedback', 'stage' => 'Call Received'], [], [], []))->body();
    $t->assertTrue(str_contains($fbRecvPage, 'FB Resolved Test'), 'Feedback Resolved stage must appear under CALL RECEIVED');

    $yestUtc = Clock::istDateTimeToUtc(Clock::istNow()->modify('-1 day')->format('Y-m-d') . ' 11:00:00');
    $rtoOldId = (int) $c->ingestionService->ingest(['name' => 'RTO Yesterday Pending', 'phone' => '9876910066', 'source' => 'Client CRM', 'department' => 'RTO'], false)['lead_id'];
    $c->db->pdo()->prepare('UPDATE leads SET created_at = ? WHERE id = ?')->execute([$yestUtc, $rtoOldId]);
    $rtoPage = $kernel->handle(new Request('GET', '/department', ['name' => 'RTO'], [], [], []))->body();
    $t->assertTrue(str_contains($rtoPage, 'QUEUED') && str_contains($rtoPage, 'OLD CUSTOMER PENDING CALL'));
    $rtoOldList = $kernel->handle(new Request('GET', '/department', ['name' => 'RTO', 'stage' => 'Old Customer Pending Call'], [], [], []))->body();
    $t->assertTrue(str_contains($rtoOldList, 'RTO Yesterday Pending'), 'RTO OLD CUSTOMER PENDING CALL filter must show previous-day pending RTO leads');

    // 4. Executive Performance Matrices shows Sales Interested & excludes closed Order Done from Pending Calls
    $salesIntLead = (int) $c->ingestionService->ingest(['name' => 'Matrix Sales Buyer', 'phone' => '9876910077', 'source' => 'Client CRM', 'department' => 'Sales'], false)['lead_id'];
    $kernel->handle(new Request('POST', '/department/stage', [], [
        '_csrf' => $csrf, 'department' => 'Sales', 'lead_id' => (string) $salesIntLead, 'department_stage' => 'Interested',
    ], [], []));
    $matrices = $c->analyticsService->executiveMatrices('all', false);
    $salesOverview = null;
    foreach ($matrices['department_overview'] as $dRow) {
        if ($dRow['name'] === 'Sales') {
            $salesOverview = $dRow;
        }
    }
    $t->assertTrue($salesOverview !== null && (int) $salesOverview['interested'] >= 1, 'Executive Matrices must count Sales Interested leads');

    // 5. /calls ledger exposes Outcome filter and filters accurately
    $callsPage = $kernel->handle(new Request('GET', '/calls', [], [], [], []))->body();
    $t->assertTrue(str_contains($callsPage, 'name="outcome_stage"'), '/calls page must expose Outcome filter dropdown');
});

$t->run('WhatsApp template workflows trigger immediately on Sales and Field Payment lead arrival and support live test API', function () use ($root, $t): void {
    [$c] = makeTestContainer($root);
    $c->db->pdo()->exec("UPDATE departments SET calling_start = '00:00', calling_end = '23:59' WHERE slug = 'sales'");
    $sentRequests = [];
    $waService = new \LeadOps\Services\WhatsAppWorkflowService(
        $c->whatsappWorkflowRepo,
        $c->logger,
        false,
        static function (string $url, string $method, array $headers, string $body) use (&$sentRequests): array {
            $sentRequests[] = ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => json_decode($body, true)];
            return ['ok' => true, 'http_code' => 200, 'body' => '{"status":"queued"}', 'error' => ''];
        }
    );
    $ingestion = new \LeadOps\Services\LeadIngestionService($c->db, $c->leadRepo, $c->deptRepo, $c->jobRepo, $c->auditRepo, $waService);

    $salesDept = $c->deptRepo->findBySlug('sales');
    $fpDept = $c->deptRepo->findBySlug('field-payment');
    $salesWfId = $c->whatsappWorkflowRepo->create([
        'department_id' => (int) $salesDept['id'],
        'lead_type_filter' => '',
        'name' => 'GoZone Sales Template',
        'webhook_url' => 'https://wa.vozon.ai/flow/gozone-sales',
        'http_method' => 'POST',
        'auth_type' => 'bearer',
        'auth_secret' => 'wa_secret_123',
        'template_name' => 'gozone_welcome',
        'template_language' => 'en',
        'is_active' => true,
    ], null);
    $fpWfId = $c->whatsappWorkflowRepo->create([
        'department_id' => (int) $fpDept['id'],
        'lead_type_filter' => '',
        'name' => 'Field Payment Template',
        'webhook_url' => 'https://wa.vozon.ai/flow/field-payment',
        'http_method' => 'POST',
        'auth_type' => 'none',
        'template_name' => 'field_payment_reminder',
        'template_language' => 'en',
        'is_active' => true,
    ], null);

    // Sales lead triggers GoZone template immediately
    $sRes = $ingestion->ingest([
        'external_id' => 'wa:sales:1',
        'name' => 'Sumit Buyer',
        'phone' => '+919876511111',
        'department' => 'Sales',
        'custom_fields' => ['order_id' => 'ORD-S1'],
    ], false);
    $t->assertSame(1, $sRes['whatsapp_sent']);
    $t->assertSame(1, count($sentRequests));
    $t->assertSame('gozone_welcome', $sentRequests[0]['body']['template_name'] ?? '');
    $t->assertSame('+919876511111', $sentRequests[0]['body']['phone'] ?? '');

    // Duplicate Sales lead must not re-send
    $sDup = $ingestion->ingest([
        'external_id' => 'wa:sales:1',
        'name' => 'Sumit Buyer',
        'phone' => '+919876511111',
        'department' => 'Sales',
    ], false);
    $t->assertSame(0, $sDup['whatsapp_sent']);
    $t->assertSame(1, count($sentRequests));

    // Field Payment lead triggers Field Payment template immediately
    $fpRes = $ingestion->ingest([
        'external_id' => 'wa:fp:1',
        'name' => 'Rohan Payer',
        'phone' => '+919876522222',
        'department' => 'Field Payment',
        'custom_fields' => ['order_id' => 'INV-F1', 'amount_due' => 4500],
    ], false);
    $t->assertSame(1, $fpRes['whatsapp_sent']);
    $t->assertSame(2, count($sentRequests));
    $t->assertSame('field_payment_reminder', $sentRequests[1]['body']['template_name'] ?? '');
    $t->assertSame('4500', (string) ($sentRequests[1]['body']['variables']['amount'] ?? ''));

    // Test API endpoint works via workflow_id
    $testRes = $waService->testWorkflow($salesWfId, '9876533333', 'Test User');
    $t->assertTrue($testRes['ok']);
    $t->assertSame(3, count($sentRequests));
    $t->assertSame('lead.whatsapp.test', $sentRequests[2]['body']['event'] ?? '');
    $t->assertTrue(count($c->whatsappWorkflowRepo->recentLogs(10)) >= 3);

    // Integrations page renders WhatsApp section cleanly
    $c->userRepo->create('wa_admin', 'wa@test.local', 'Admin', 'VeryStrongPass123!', RbacPolicy::ROLE_ADMIN, null);
    $_SESSION = [];
    $c->auth->attemptLogin('wa_admin', 'VeryStrongPass123!', '127.0.0.1');
    $kernel = new AppKernel($c);
    $ui = $kernel->handle(new Request('GET', '/integrations', ['dept' => 'sales'], [], [], []));
    $t->assertSame(200, $ui->status());
    $t->assertTrue(str_contains($ui->body(), 'WhatsApp Flow &amp; Template Webhook'));
    $t->assertTrue(str_contains($ui->body(), 'gozone_welcome'));
});

echo PHP_EOL . "Summary: {$t->passed} passed, {$t->failed} failed." . PHP_EOL;
exit($t->failed > 0 ? 1 : 0);
