<?php
declare(strict_types=1);

namespace LeadOps\Http;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Core\Router;
use LeadOps\Http\Controllers\AdminController;
use LeadOps\Http\Controllers\ApiController;
use LeadOps\Http\Controllers\AuthController;
use LeadOps\Http\Controllers\CallController;
use LeadOps\Http\Controllers\CampaignController;
use LeadOps\Http\Controllers\DashboardController;
use LeadOps\Http\Controllers\DepartmentController;
use LeadOps\Http\Controllers\IntegrationController;
use LeadOps\Http\Controllers\InterviewController;
use LeadOps\Http\Controllers\LeadController;
use LeadOps\Http\Controllers\UploadController;
use LeadOps\Http\Middleware\MiddlewareStack;
use LeadOps\Security\SecurityHeaders;

final class AppKernel
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function handle(Request $req): Response
    {
        $nonce = SecurityHeaders::generateNonce();
        $this->c->cspNonce = $nonce;
        $isLogout = in_array($req->path(), ['/logout', '/logout.php'], true) && $req->isPost();

        try {
            $router = $this->buildRouter();
            $response = $router->dispatch($req);
        } catch (\Throwable $e) {
            $this->c->logger->error('Unhandled application exception', [
                'path' => $req->path(),
                'method' => $req->method(),
                'error' => $e->getMessage(),
                'file' => $e->getFile() . ':' . $e->getLine(),
            ]);
            if ($req->wantsJson()) {
                $response = Response::json(['success' => false, 'error' => 'An internal server error occurred.'], 500);
            } else {
                $debug = (bool) $this->c->appConfig->get('debug', false);
                $msg = $debug ? htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : 'An unexpected error occurred. Please try again.';
                $response = Response::html('<h1>500 Internal Server Error</h1><p>' . $msg . '</p>', 500);
            }
        }

        return SecurityHeaders::apply($req, $response, $nonce, $isLogout);
    }

    public function buildRouter(): Router
    {
        $c = $this->c;
        $r = new Router();

        $fetchGuard = MiddlewareStack::fetchMetadataGuard();
        $csrf = MiddlewareStack::requireCsrf($c);

        $auth = static fn (?string $perm = null): array => [
            $fetchGuard,
            MiddlewareStack::requireAuth($c, $perm),
            $csrf,
        ];

        $authCtrl = new AuthController($c);
        $dashCtrl = new DashboardController($c);
        $deptCtrl = new DepartmentController($c);
        $leadCtrl = new LeadController($c);
        $uploadCtrl = new UploadController($c);
        $campCtrl = new CampaignController($c);
        $callCtrl = new CallController($c);
        $intCtrl = new InterviewController($c);
        $adminCtrl = new AdminController($c);
        $integrationCtrl = new IntegrationController($c);
        $apiCtrl = new ApiController($c);

        // Public health & auth
        $r->get('/health', [$apiCtrl, 'health']);
        $r->get('/favicon.ico', static fn (): Response => Response::html('', 204));
        $r->get('/login', [$authCtrl, 'showLogin'], [$fetchGuard]);
        $r->get('/login.php', [$authCtrl, 'showLogin'], [$fetchGuard]);
        $r->post('/login', [$authCtrl, 'handleLogin'], [$fetchGuard, $csrf]);
        $r->post('/login.php', [$authCtrl, 'handleLogin'], [$fetchGuard, $csrf]);
        $r->post('/logout', [$authCtrl, 'handleLogout'], $auth());
        $r->post('/logout.php', [$authCtrl, 'handleLogout'], $auth());

        // Dashboards
        $r->get('/', [$dashCtrl, 'index'], $auth('dashboard.view'));
        $r->get('/index.php', [$dashCtrl, 'index'], $auth('dashboard.view'));
        $r->get('/performance', [$dashCtrl, 'performance'], $auth('dashboard.view'));
        $r->get('/performance.php', [$dashCtrl, 'performance'], $auth('dashboard.view'));
        $r->get('/departments', [$dashCtrl, 'departments'], $auth('dashboard.view'));
        $r->get('/departments.php', [$dashCtrl, 'departments'], $auth('dashboard.view'));
        $r->get('/workspace', [$dashCtrl, 'workspace'], $auth('dashboard.view'));
        $r->get('/workspace.php', [$dashCtrl, 'workspace'], $auth('dashboard.view'));
        $r->get('/orders.php', static fn (): Response => Response::redirect('/department?name=Accounts'), $auth('dashboard.view'));

        // Department workspaces & setup
        $r->get('/department', [$deptCtrl, 'show'], $auth('leads.view'));
        $r->get('/department.php', [$deptCtrl, 'show'], $auth('leads.view'));
        $r->post('/department/stage', [$deptCtrl, 'updateStage'], $auth('leads.edit'));
        $r->post('/department/move', [$deptCtrl, 'moveDepartment'], $auth('leads.transfer'));
        $r->post('/department/call-batch', [$deptCtrl, 'callBatch'], $auth('campaigns.launch'));
        $r->post('/department/csv-import', [$deptCtrl, 'csvImport'], $auth('leads.import'));
        $r->post('/department/send-to-interview', [$deptCtrl, 'sendToInterview'], $auth('leads.edit'));
        $r->post('/department/bind-agent', [$deptCtrl, 'bindAgent'], $auth('campaigns.manage'));
        $r->post('/department/ai-prompt', [$deptCtrl, 'saveAiPrompt'], $auth('campaigns.manage'));
        $r->get('/department-settings', [$deptCtrl, 'settings'], $auth('departments.configure'));
        $r->get('/department_settings.php', [$deptCtrl, 'settings'], $auth('departments.configure'));
        $r->post('/department-settings', [$deptCtrl, 'saveSettings'], $auth('departments.configure'));

        // Contacts directory
        $r->get('/contacts', [$leadCtrl, 'directory'], $auth('leads.view'));
        $r->get('/contacts.php', [$leadCtrl, 'directory'], $auth('leads.view'));
        $r->post('/contacts/add', [$leadCtrl, 'quickAdd'], $auth('leads.create'));
        $r->post('/contacts/name', [$leadCtrl, 'updateName'], $auth('leads.edit'));
        $r->post('/contacts/delete', [$leadCtrl, 'delete'], $auth('leads.delete'));
        $r->post('/contacts/followups', [$leadCtrl, 'queueFollowups'], $auth('leads.edit'));
        $r->post('/contacts/dnc', [$leadCtrl, 'toggleDnc'], $auth('leads.edit'));
        $r->post('/contacts/campaign-prefill', [$leadCtrl, 'campaignPrefill'], $auth('campaigns.manage'));

        // CSV upload
        $r->get('/upload', [$uploadCtrl, 'index'], $auth('leads.import'));
        $r->get('/upload.php', [$uploadCtrl, 'index'], $auth('leads.import'));
        $r->post('/upload', [$uploadCtrl, 'handleUpload'], $auth('leads.import'));

        // Campaigns
        $r->get('/campaigns', [$campCtrl, 'index'], $auth('campaigns.view'));
        $r->get('/campaigns.php', [$campCtrl, 'index'], $auth('campaigns.view'));
        $r->get('/campaigns/contacts', [$campCtrl, 'contactsForSource'], $auth('campaigns.manage'));
        $r->post('/campaigns/create', [$campCtrl, 'create'], $auth('campaigns.manage'));
        $r->post('/campaigns/launch', [$campCtrl, 'launch'], $auth('campaigns.launch'));
        $r->post('/campaigns/toggle', [$campCtrl, 'toggle'], $auth('campaigns.manage'));
        $r->post('/campaigns/schedule', [$campCtrl, 'schedule'], $auth('campaigns.manage'));
        $r->post('/campaigns/edit', [$campCtrl, 'edit'], $auth('campaigns.manage'));
        $r->post('/campaigns/delete', [$campCtrl, 'delete'], $auth('campaigns.manage'));

        // Calls & Audio Proxy
        $r->get('/calls', [$callCtrl, 'index'], $auth('calls.view'));
        $r->get('/calls.php', [$callCtrl, 'index'], $auth('calls.view'));
        $r->get('/calls/live-status', [$callCtrl, 'liveStatus'], $auth('calls.view'));
        $r->post('/calls/sync', [$callCtrl, 'syncNow'], $auth('leads.call'));
        $r->post('/calls/analyze-pending', [$callCtrl, 'analyzePending'], $auth('leads.call'));
        $r->post('/calls/delete', [$callCtrl, 'delete'], $auth('calls.delete'));
        $r->post('/calls/outcome', [$callCtrl, 'saveOutcome'], $auth('leads.edit'));
        $r->post('/calls/trigger', [$callCtrl, 'triggerManual'], $auth('leads.call'));
        $r->get('/calls/poll/{id}', [$callCtrl, 'pollCall'], $auth('leads.call'));
        $r->get('/calls/{id}/audio', [$callCtrl, 'streamAudio'], $auth('calls.view'));

        // Interviews
        $r->get('/interviews', [$intCtrl, 'index'], $auth('interviews.view'));
        $r->get('/interviews.php', [$intCtrl, 'index'], $auth('interviews.view'));
        $r->get('/interviews/live-status', [$intCtrl, 'liveStatus'], $auth('leads.view'));
        $r->post('/interviews/update', [$intCtrl, 'update'], $auth('interviews.edit'));

        // Admin: users, settings, API keys, audit trail
        $r->get('/users', [$adminCtrl, 'users'], $auth('users.manage'));
        $r->get('/users.php', [$adminCtrl, 'users'], $auth('users.manage'));
        $r->post('/users/create', [$adminCtrl, 'createUser'], $auth('users.manage'));
        $r->post('/users/update', [$adminCtrl, 'updateUser'], $auth('users.manage'));
        $r->post('/users/delete', [$adminCtrl, 'deleteUser'], $auth('users.manage'));

        $r->get('/settings', [$adminCtrl, 'settings'], $auth('settings.manage'));
        $r->get('/settings.php', [$adminCtrl, 'settings'], $auth('settings.manage'));
        $r->post('/settings/vozon', [$adminCtrl, 'saveVozonSettings'], $auth('settings.manage'));
        $r->post('/settings/test-vozon', [$adminCtrl, 'testVozon'], $auth('settings.manage'));
        $r->post('/settings/api-keys/create', [$adminCtrl, 'createApiKey'], $auth('api_keys.manage'));
        $r->post('/settings/api-keys/revoke', [$adminCtrl, 'revokeApiKey'], $auth('api_keys.manage'));
        $r->get('/audit-logs', [$adminCtrl, 'auditLogs'], $auth('audit.view'));

        // CRM Integrations & API Hub
        $r->get('/integrations', [$integrationCtrl, 'index'], $auth('api_keys.manage'));
        $r->post('/integrations/api-keys/create', [$integrationCtrl, 'createDepartmentKey'], $auth('api_keys.manage'));
        $r->post('/integrations/api-keys/revoke', [$integrationCtrl, 'revokeDepartmentKey'], $auth('api_keys.manage'));
        $r->post('/integrations/connectors/save', [$integrationCtrl, 'saveConnector'], $auth('api_keys.manage'));
        $r->post('/integrations/connectors/toggle', [$integrationCtrl, 'toggleConnector'], $auth('api_keys.manage'));
        $r->post('/integrations/connectors/delete', [$integrationCtrl, 'deleteConnector'], $auth('api_keys.manage'));
        $r->post('/integrations/connectors/sync', [$integrationCtrl, 'syncConnectorNow'], $auth('api_keys.manage'));
        $r->post('/integrations/connectors/test', [$integrationCtrl, 'testConnector'], $auth('api_keys.manage'));
        $r->post('/integrations/whatsapp/save', [$integrationCtrl, 'saveWhatsAppWorkflow'], $auth('api_keys.manage'));
        $r->post('/integrations/whatsapp/toggle', [$integrationCtrl, 'toggleWhatsAppWorkflow'], $auth('api_keys.manage'));
        $r->post('/integrations/whatsapp/delete', [$integrationCtrl, 'deleteWhatsAppWorkflow'], $auth('api_keys.manage'));
        $r->post('/integrations/whatsapp/test', [$integrationCtrl, 'testWhatsAppWorkflow'], $auth('api_keys.manage'));

        // Authenticated internal JSON endpoints
        $r->get('/api/v1/vozon/agents', [$apiCtrl, 'vozonAgents'], $auth('campaigns.view'));

        // Secured external Ingestion & Webhook endpoints (API Key / HMAC, no session/FetchMetadata block)
        $r->post('/api/v1/leads', [$apiCtrl, 'ingestLead'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/api/v1/crm/{department_code}', [$apiCtrl, 'ingestDepartmentCrm'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/api/v1/payments/done', [$apiCtrl, 'paymentStatus'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/api/v1/payments/status', [$apiCtrl, 'paymentStatus'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/api/leads.php', [$apiCtrl, 'ingestLead'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/api/v1/webhooks/vozon', [$apiCtrl, 'vozonWebhook']);
        $r->post('/api/webhooks/vozon', [$apiCtrl, 'vozonWebhook']);
        $r->post('/webhooks/vozon', [$apiCtrl, 'vozonWebhook']);

        // Worker endpoints (Worker Token or Admin+CSRF)
        $r->post('/api/v1/worker/dispatch', [$apiCtrl, 'dispatchWorker'], [MiddlewareStack::requireWorkerOrAdmin($c)]);
        $r->post('/api/v1/worker/sync', [$apiCtrl, 'syncVozon'], [MiddlewareStack::requireWorkerOrAdmin($c)]);
        $r->post('/api/v1/whatsapp/test', [$apiCtrl, 'testWhatsAppWebhook'], [MiddlewareStack::requireApiKey($c, 'leads:ingest')]);
        $r->post('/auto_call_worker.php', [$apiCtrl, 'dispatchWorker'], [MiddlewareStack::requireWorkerOrAdmin($c)]);

        return $r;
    }
}
