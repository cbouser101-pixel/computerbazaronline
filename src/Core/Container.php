<?php
declare(strict_types=1);

namespace LeadOps\Core;

use LeadOps\Infrastructure\Persistence\ApiKeyRepository;
use LeadOps\Infrastructure\Persistence\AuditRepository;
use LeadOps\Infrastructure\Persistence\CallRepository;
use LeadOps\Infrastructure\Persistence\CrmConnectorRepository;
use LeadOps\Infrastructure\Persistence\CrmWebhookRepository;
use LeadOps\Infrastructure\Persistence\CampaignRepository;
use LeadOps\Infrastructure\Persistence\DepartmentRepository;
use LeadOps\Infrastructure\Persistence\InterviewRepository;
use LeadOps\Infrastructure\Persistence\JobRepository;
use LeadOps\Infrastructure\Persistence\LeadRepository;
use LeadOps\Infrastructure\Persistence\SettingsRepository;
use LeadOps\Infrastructure\Persistence\UserRepository;
use LeadOps\Infrastructure\Persistence\WhatsAppWorkflowRepository;
use LeadOps\Infrastructure\Vozon\VozonClient;
use LeadOps\Infrastructure\Vozon\VozonClientInterface;
use LeadOps\Security\AuthService;
use LeadOps\Security\RateLimiter;
use LeadOps\Services\AnalyticsService;
use LeadOps\Services\CallDispatchService;
use LeadOps\Services\CampaignService;
use LeadOps\Services\CrmPullService;
use LeadOps\Services\CrmWebhookService;
use LeadOps\Services\CsvImportService;
use LeadOps\Services\LeadIngestionService;
use LeadOps\Services\OrderAutomationService;
use LeadOps\Services\OpenAiCallAnalysisService;
use LeadOps\Services\VozonSyncService;
use LeadOps\Services\WhatsAppWorkflowService;

final class Container
{
    public string $rootPath;
    public Config $appConfig;
    public Config $dbConfig;
    public Config $securityConfig;
    public Logger $logger;
    public Crypto $crypto;
    public Database $db;
    public View $view;

    public SettingsRepository $settingsRepo;
    public AuditRepository $auditRepo;
    public DepartmentRepository $deptRepo;
    public UserRepository $userRepo;
    public ApiKeyRepository $apiKeyRepo;
    public CrmConnectorRepository $crmConnectorRepo;
    public CrmWebhookRepository $crmWebhookRepo;
    public LeadRepository $leadRepo;
    public CallRepository $callRepo;
    public InterviewRepository $interviewRepo;
    public CampaignRepository $campaignRepo;
    public JobRepository $jobRepo;
    public WhatsAppWorkflowRepository $whatsappWorkflowRepo;

    public RateLimiter $rateLimiter;
    public AuthService $auth;
    public VozonClientInterface $vozon;

    public LeadIngestionService $ingestionService;
    public OrderAutomationService $orderAutomationService;
    public CallDispatchService $dispatchService;
    public VozonSyncService $syncService;
    public CrmPullService $crmPullService;
    public CrmWebhookService $crmWebhookService;
    public CampaignService $campaignService;
    public CsvImportService $csvImportService;
    public AnalyticsService $analyticsService;
    public OpenAiCallAnalysisService $callAnalysisService;
    public WhatsAppWorkflowService $whatsappService;

    public string $cspNonce = '';

    public function __construct(
        string $rootPath,
        Config $appConfig,
        Config $dbConfig,
        Config $securityConfig,
        Logger $logger,
        Database $db,
        ?VozonClientInterface $vozonOverride = null
    ) {
        $this->rootPath = $rootPath;
        $this->appConfig = $appConfig;
        $this->dbConfig = $dbConfig;
        $this->securityConfig = $securityConfig;
        $this->logger = $logger;
        $this->db = $db;
        $this->crypto = new Crypto((string) $securityConfig->get('app_key', ''));
        $this->view = new View($rootPath . '/src/Views');

        $pdo = $db->pdo();
        $this->settingsRepo = new SettingsRepository($pdo, $this->crypto);
        $this->auditRepo = new AuditRepository($pdo);
        $this->deptRepo = new DepartmentRepository($pdo);
        $this->userRepo = new UserRepository($pdo);
        $this->apiKeyRepo = new ApiKeyRepository($pdo);
        $this->crmConnectorRepo = new CrmConnectorRepository($pdo, $this->crypto);
        $this->crmWebhookRepo = new CrmWebhookRepository($pdo);
        $this->leadRepo = new LeadRepository($pdo);
        $this->callRepo = new CallRepository($pdo);
        $this->interviewRepo = new InterviewRepository($pdo);
        $this->campaignRepo = new CampaignRepository($pdo);
        $this->jobRepo = new JobRepository($pdo);
        $this->whatsappWorkflowRepo = new WhatsAppWorkflowRepository($pdo, $this->crypto);
        $this->whatsappService = new WhatsAppWorkflowService(
            $this->whatsappWorkflowRepo,
            $logger,
            (string) $appConfig->get('env', 'production') === 'production'
        );
        $this->orderAutomationService = new OrderAutomationService($pdo, $this->leadRepo, $this->deptRepo, $this->jobRepo, $this->settingsRepo);

        $this->rateLimiter = new RateLimiter($pdo);
        $this->auth = new AuthService($pdo, $securityConfig, $this->rateLimiter);

        $this->vozon = $vozonOverride ?? new VozonClient(
            (string) $appConfig->get('vozon.base_url', 'https://api.vozon.ai/api/v1'),
            (string) $appConfig->get('vozon.api_key', ''),
            (int) $appConfig->get('vozon.timeout_seconds', 40),
            $this->settingsRepo,
            $logger
        );

        $isTesting = strtolower((string) $appConfig->get('env', 'production')) === 'testing';
        $maxAgentConc = max(1, (int) $appConfig->get('vozon.max_agent_concurrency', 1));
        $maxWorkspaceConc = max(1, (int) $appConfig->get('vozon.max_workspace_concurrency', 3));
        $minDispatchIntervalMs = $isTesting ? 0 : max(0, (int) $appConfig->get('vozon.min_dispatch_interval_ms', 2500));

        $this->ingestionService = new LeadIngestionService($db, $this->leadRepo, $this->deptRepo, $this->jobRepo, $this->auditRepo, $this->whatsappService);
        $this->dispatchService = new CallDispatchService(
            $db,
            $this->jobRepo,
            $this->leadRepo,
            $this->callRepo,
            $this->campaignRepo,
            $this->vozon,
            $this->auditRepo,
            $logger,
            (string) $appConfig->get('vozon.default_agent_id', ''),
            (int) $appConfig->get('worker.lease_seconds', 120),
            $maxAgentConc,
            $maxWorkspaceConc,
            $minDispatchIntervalMs
        );
        $openAiKey = trim($this->settingsRepo->get('openai_api_key', (string) $appConfig->get('openai.api_key', '')));
        $openAiModel = trim($this->settingsRepo->get('openai_model', (string) $appConfig->get('openai.model', 'gpt-4.1-mini'))) ?: 'gpt-4.1-mini';
        $this->syncService = new VozonSyncService(
            $db,
            $this->vozon,
            $this->callRepo,
            $this->leadRepo,
            $this->deptRepo,
            $this->interviewRepo,
            $this->campaignRepo,
            $logger,
            $this->crmWebhookRepo,
            (string) $appConfig->get('crm.result_webhook_url', '') !== ''
                && (string) $appConfig->get('crm.result_webhook_secret', '') !== '',
            $openAiKey !== ''
        );
        $this->crmPullService = new CrmPullService(
            $this->crmConnectorRepo,
            $this->ingestionService,
            $this->auditRepo,
            $logger,
            (string) $appConfig->get('env', 'production') === 'production'
        );
        $this->crmWebhookService = new CrmWebhookService(
            $this->crmWebhookRepo,
            $logger,
            (string) $appConfig->get('crm.result_webhook_url', ''),
            (string) $appConfig->get('crm.result_webhook_secret', '')
        );
        $this->campaignService = new CampaignService(
            $db,
            $this->campaignRepo,
            $this->deptRepo,
            $this->leadRepo,
            $this->jobRepo,
            $this->vozon,
            $this->auditRepo
        );
        $this->csvImportService = new CsvImportService($this->ingestionService, $this->deptRepo);
        $this->analyticsService = new AnalyticsService($pdo, $this->interviewRepo);
        $this->callAnalysisService = new OpenAiCallAnalysisService(
            $pdo,
            $logger,
            $openAiKey,
            $openAiModel,
            null,
            $this->interviewRepo
        );
    }
}
