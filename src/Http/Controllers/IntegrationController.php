<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Security\Sanitizer;
use LeadOps\Services\CrmPullService;

final class IntegrationController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function index(Request $req): Response
    {
        $user = $this->c->auth->user() ?? [];
        $departments = $this->c->deptRepo->allEnabledWithCounts();
        $apiKeys = $this->c->apiKeyRepo->listAll();
        $connectors = $this->c->crmConnectorRepo->listAll();
        $logs = $this->c->crmConnectorRepo->recentLogs(40);
        $stats = $this->c->crmConnectorRepo->summaryStats();
        $whatsappWorkflows = $this->c->whatsappWorkflowRepo->listAll();
        $whatsappLogs = $this->c->whatsappWorkflowRepo->recentLogs(30);

        $keysByDept = [];
        foreach ($apiKeys as $k) {
            $deptId = (int) ($k['department_id'] ?? 0);
            $keysByDept[$deptId][] = $k;
        }

        $connectorsByDept = [];
        foreach ($connectors as $conn) {
            $deptId = (int) ($conn['department_id'] ?? 0);
            $connectorsByDept[$deptId][] = $conn;
        }

        $waByDept = [];
        foreach ($whatsappWorkflows as $wf) {
            $deptId = (int) ($wf['department_id'] ?? 0);
            $waByDept[$deptId][] = $wf;
        }

        $newPlainApiKey = (string) ($_SESSION['new_integration_api_key'] ?? '');
        $newApiKeyDeptName = (string) ($_SESSION['new_integration_api_key_dept'] ?? '');
        $newApiKeyDeptSlug = (string) ($_SESSION['new_integration_api_key_slug'] ?? '');
        unset(
            $_SESSION['new_integration_api_key'],
            $_SESSION['new_integration_api_key_dept'],
            $_SESSION['new_integration_api_key_slug']
        );

        $configuredBase = rtrim((string) $this->c->appConfig->get('base_url', ''), '/');
        if ($configuredBase === '' || str_contains($configuredBase, 'your-domain.example')) {
            $scheme = $req->isHttps() ? 'https' : 'http';
            $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8000');
            $baseUrl = $scheme . '://' . $host;
        } else {
            $baseUrl = $configuredBase;
        }

        $activeDeptSlug = strtolower(trim($req->query('dept', '')));
        if ($activeDeptSlug === '' && $newApiKeyDeptSlug !== '') {
            $activeDeptSlug = $newApiKeyDeptSlug;
        }
        if ($activeDeptSlug === '' && $departments !== []) {
            $activeDeptSlug = (string) $departments[0]['slug'];
        }

        $html = $this->c->view->render('integrations/index', [
            'pageTitle' => 'CRM Integrations & API Hub',
            'activeNav' => 'integrations',
            'user' => $user,
            'departments' => $departments,
            'keysByDept' => $keysByDept,
            'connectors' => $connectors,
            'connectorsByDept' => $connectorsByDept,
            'whatsappWorkflows' => $whatsappWorkflows,
            'waByDept' => $waByDept,
            'whatsappLogs' => $whatsappLogs,
            'logs' => $logs,
            'stats' => $stats,
            'baseUrl' => $baseUrl,
            'activeDeptSlug' => $activeDeptSlug,
            'cryptoReady' => $this->c->crypto->isConfigured(),
            'newPlainApiKey' => $newPlainApiKey,
            'newApiKeyDeptName' => $newApiKeyDeptName,
            'newApiKeyDeptSlug' => $newApiKeyDeptSlug,
            'cspNonce' => $this->c->cspNonce,
        ]);

        return Response::html($html);
    }

    public function createDepartmentKey(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $deptId = (int) $req->post('department_id', '0');
        $dept = $deptId > 0 ? $this->c->deptRepo->findById($deptId) : null;
        if ($dept === null) {
            $_SESSION['flash_err'] = 'Select a valid department for this API key.';
            return Response::redirect('/integrations');
        }

        $label = Sanitizer::cleanString($req->post('label', ''), 120);
        if ($label === '') {
            $label = (string) $dept['name'] . ' CRM API Key';
        }
        $defaultSource = Sanitizer::cleanString($req->post('default_source', ''), 50);
        if ($defaultSource === '') {
            $defaultSource = 'Client CRM';
        }
        $rateLimit = max(10, min(5000, (int) $req->post('rate_limit_per_min', '120')));

        $created = $this->c->apiKeyRepo->create(
            $label,
            (int) $dept['id'],
            $defaultSource,
            ['leads:ingest'],
            $rateLimit,
            isset($actor['id']) ? (int) $actor['id'] : null
        );

        $this->c->auditRepo->log(
            isset($actor['id']) ? (int) $actor['id'] : null,
            (string) ($actor['username'] ?? 'admin'),
            'api_key.created',
            'api_key',
            (string) $created['id'],
            ['label' => $label, 'department' => $dept['name'], 'slug' => $dept['slug'], 'prefix' => $created['prefix']],
            $req->ip()
        );

        $_SESSION['new_integration_api_key'] = $created['raw_key'];
        $_SESSION['new_integration_api_key_dept'] = (string) $dept['name'];
        $_SESSION['new_integration_api_key_slug'] = (string) $dept['slug'];
        $_SESSION['flash_msg'] = sprintf('API key generated for %s (%s). Copy it now—it will not be shown again.', (string) $dept['name'], (string) $dept['slug']);
        return Response::redirect('/integrations?dept=' . rawurlencode((string) $dept['slug']));
    }

    public function revokeDepartmentKey(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $keyId = (int) $req->post('key_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);
        if ($keyId > 0) {
            $this->c->apiKeyRepo->revoke($keyId);
            $this->c->auditRepo->log(
                isset($actor['id']) ? (int) $actor['id'] : null,
                (string) ($actor['username'] ?? 'admin'),
                'api_key.revoked',
                'api_key',
                (string) $keyId,
                ['source' => 'integrations'],
                $req->ip()
            );
            $_SESSION['flash_msg'] = 'API key revoked.';
        }
        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function saveConnector(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $connectorId = (int) $req->post('connector_id', '0');
        $deptId = (int) $req->post('department_id', '0');
        $dept = $deptId > 0 ? $this->c->deptRepo->findById($deptId) : null;
        if ($dept === null) {
            $_SESSION['flash_err'] = 'Select a valid department for the CRM fetch connector.';
            return Response::redirect('/integrations');
        }
        $deptSlug = (string) $dept['slug'];

        $name = Sanitizer::cleanString($req->post('name', ''), 120);
        if ($name === '') {
            $name = (string) $dept['name'] . ' CRM Pull';
        }
        $endpointUrl = trim($req->post('endpoint_url', ''));
        $urlCheck = $this->c->crmPullService->validateUrl($endpointUrl);
        if (!$urlCheck['ok']) {
            $_SESSION['flash_err'] = (string) ($urlCheck['error'] ?? 'Invalid CRM URL.');
            return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
        }

        $httpMethod = strtoupper($req->post('http_method', 'GET')) === 'POST' ? 'POST' : 'GET';
        $authType = $req->post('auth_type', 'none');
        if (!in_array($authType, ['none', 'bearer', 'api_key_header', 'basic'], true)) {
            $authType = 'none';
        }
        $authHeaderName = Sanitizer::cleanString($req->post('auth_header_name', 'X-API-Key'), 80);
        if ($authHeaderName === '') {
            $authHeaderName = 'X-API-Key';
        }
        $authSecret = trim($req->post('auth_secret', ''));
        if ($authType !== 'none' && $authSecret !== '' && !$this->c->crypto->isConfigured()) {
            $_SESSION['flash_err'] = 'Set APP_KEY in .env before storing encrypted CRM auth credentials.';
            return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
        }

        $defaultSource = Sanitizer::cleanString($req->post('default_source', 'Client CRM'), 60);
        if ($defaultSource === '') {
            $defaultSource = 'Client CRM';
        }
        $dataPath = Sanitizer::cleanString($req->post('data_path', ''), 120);
        $interval = max(1, min(1440, (int) $req->post('sync_interval_minutes', '1')));
        $autoCall = $req->post('auto_call_enabled', '0') === '1';
        $isActive = $req->post('is_active', '1') === '1';

        $fieldMap = [
            'name' => Sanitizer::cleanString($req->post('map_name', ''), 80),
            'phone' => Sanitizer::cleanString($req->post('map_phone', ''), 80),
            'email' => Sanitizer::cleanString($req->post('map_email', ''), 80),
            'city' => Sanitizer::cleanString($req->post('map_city', ''), 80),
            'external_id' => Sanitizer::cleanString($req->post('map_external_id', ''), 80),
            'source' => Sanitizer::cleanString($req->post('map_source', ''), 80),
            'department_stage' => Sanitizer::cleanString($req->post('map_department_stage', ''), 80),
            'custom_fields' => Sanitizer::cleanString($req->post('map_custom_fields', ''), 300),
        ];
        $fieldMapJson = (string) json_encode($fieldMap, JSON_UNESCAPED_SLASHES);

        $payload = [
            'department_id' => (int) $dept['id'],
            'name' => $name,
            'endpoint_url' => $endpointUrl,
            'http_method' => $httpMethod,
            'auth_type' => $authType,
            'auth_header_name' => $authHeaderName,
            'auth_secret' => $authSecret,
            'default_source' => $defaultSource,
            'data_path' => $dataPath,
            'field_map_json' => $fieldMapJson,
            'sync_interval_minutes' => $interval,
            'auto_call_enabled' => $autoCall,
            'is_active' => $isActive,
        ];

        if ($connectorId > 0) {
            $this->c->crmConnectorRepo->update($connectorId, $payload);
            $action = 'crm_connector.updated';
            $entityId = (string) $connectorId;
            $_SESSION['flash_msg'] = 'CRM pull connector updated for ' . (string) $dept['name'] . '.';
        } else {
            $newId = $this->c->crmConnectorRepo->create($payload, isset($actor['id']) ? (int) $actor['id'] : null);
            $action = 'crm_connector.created';
            $entityId = (string) $newId;
            $_SESSION['flash_msg'] = 'CRM pull connector saved for ' . (string) $dept['name'] . '.';
        }

        $this->c->auditRepo->log(
            isset($actor['id']) ? (int) $actor['id'] : null,
            (string) ($actor['username'] ?? 'admin'),
            $action,
            'crm_connector',
            $entityId,
            ['department' => $dept['name'], 'name' => $name, 'endpoint_url' => $endpointUrl],
            $req->ip()
        );

        return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
    }

    public function toggleConnector(Request $req): Response
    {
        $connectorId = (int) $req->post('connector_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);
        $conn = $connectorId > 0 ? $this->c->crmConnectorRepo->findById($connectorId) : null;
        if ($conn !== null) {
            $nextActive = (int) $conn['is_active'] !== 1;
            $this->c->crmConnectorRepo->toggleActive($connectorId, $nextActive);
            $_SESSION['flash_msg'] = 'CRM connector ' . ($nextActive ? 'resumed.' : 'paused.');
        }
        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function deleteConnector(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $connectorId = (int) $req->post('connector_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);
        if ($connectorId > 0) {
            $this->c->crmConnectorRepo->delete($connectorId);
            $this->c->auditRepo->log(
                isset($actor['id']) ? (int) $actor['id'] : null,
                (string) ($actor['username'] ?? 'admin'),
                'crm_connector.deleted',
                'crm_connector',
                (string) $connectorId,
                [],
                $req->ip()
            );
            $_SESSION['flash_msg'] = 'CRM pull connector deleted.';
        }
        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function syncConnectorNow(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $connectorId = (int) $req->post('connector_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);

        $res = $this->c->crmPullService->syncConnector(
            $connectorId,
            'manual',
            isset($actor['id']) ? (int) $actor['id'] : null,
            (string) ($actor['username'] ?? 'admin'),
            $req->ip()
        );

        if ($res['ok']) {
            $_SESSION['flash_msg'] = sprintf(
                'CRM sync complete: %d fetched, %d new leads created, %d deduplicated, %d calls queued%s.',
                $res['fetched'],
                $res['created'],
                $res['deduplicated'],
                $res['queued_calls'],
                $res['failed'] > 0 ? sprintf(', %d failed', $res['failed']) : ''
            );
        } else {
            $_SESSION['flash_err'] = 'CRM sync failed: ' . (string) ($res['error'] ?? 'Unknown error');
        }

        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function testConnector(Request $req): Response
    {
        $connectorId = (int) $req->post('connector_id', '0');
        if ($connectorId > 0) {
            $conn = $this->c->crmConnectorRepo->findById($connectorId);
            if ($conn === null) {
                return Response::json(['ok' => false, 'error' => 'Connector not found.'], 404);
            }
            $result = $this->c->crmPullService->testConnector($conn);
            return Response::json($result, !empty($result['ok']) ? 200 : 400);
        }

        return Response::json(['ok' => false, 'error' => 'Save the connector first, then click Test Fetch.'], 400);
    }

    public function saveWhatsAppWorkflow(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $wfId = (int) $req->post('workflow_id', '0');
        $deptId = (int) $req->post('department_id', '0');
        $dept = $deptId > 0 ? $this->c->deptRepo->findById($deptId) : null;
        if ($dept === null) {
            $_SESSION['flash_err'] = 'Select a valid department for this WhatsApp workflow.';
            return Response::redirect('/integrations');
        }
        $deptSlug = (string) $dept['slug'];

        $name = Sanitizer::cleanString($req->post('name', ''), 120);
        $templateName = Sanitizer::cleanString($req->post('template_name', ''), 120);
        if ($templateName === '') {
            $_SESSION['flash_err'] = 'Enter the pre-approved WhatsApp template name.';
            return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
        }
        if ($name === '') {
            $name = (string) $dept['name'] . ' — ' . $templateName;
        }

        $webhookUrl = trim($req->post('webhook_url', ''));
        $urlCheck = $this->c->whatsappService->validateUrl($webhookUrl);
        if (!$urlCheck['ok']) {
            $_SESSION['flash_err'] = (string) ($urlCheck['error'] ?? 'Invalid webhook URL.');
            return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
        }

        $httpMethod = strtoupper($req->post('http_method', 'POST')) === 'GET' ? 'GET' : 'POST';
        $authType = $req->post('auth_type', 'none');
        if (!in_array($authType, ['none', 'bearer', 'api_key_header', 'basic'], true)) {
            $authType = 'none';
        }
        $authHeaderName = Sanitizer::cleanString($req->post('auth_header_name', 'Authorization'), 80);
        if ($authHeaderName === '') {
            $authHeaderName = 'Authorization';
        }
        $authSecret = trim($req->post('auth_secret', ''));
        if ($authType !== 'none' && $authSecret !== '' && !$this->c->crypto->isConfigured()) {
            $_SESSION['flash_err'] = 'Set APP_KEY in .env before storing encrypted WhatsApp auth credentials.';
            return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
        }

        $leadTypeFilter = Sanitizer::cleanString($req->post('lead_type_filter', ''), 60);
        $templateLang = Sanitizer::cleanString($req->post('template_language', 'en'), 20);
        if ($templateLang === '') {
            $templateLang = 'en';
        }
        $isActive = $req->post('is_active', '1') === '1';

        $payload = [
            'department_id' => (int) $dept['id'],
            'lead_type_filter' => $leadTypeFilter,
            'name' => $name,
            'webhook_url' => $webhookUrl,
            'http_method' => $httpMethod,
            'auth_type' => $authType,
            'auth_header_name' => $authHeaderName,
            'auth_secret' => $authSecret,
            'template_name' => $templateName,
            'template_language' => $templateLang,
            'is_active' => $isActive,
        ];

        if ($wfId > 0) {
            $this->c->whatsappWorkflowRepo->update($wfId, $payload);
            $action = 'whatsapp_workflow.updated';
            $entityId = (string) $wfId;
            $_SESSION['flash_msg'] = 'WhatsApp template workflow updated for ' . (string) $dept['name'] . '.';
        } else {
            $newId = $this->c->whatsappWorkflowRepo->create($payload, isset($actor['id']) ? (int) $actor['id'] : null);
            $action = 'whatsapp_workflow.created';
            $entityId = (string) $newId;
            $_SESSION['flash_msg'] = 'WhatsApp template workflow saved! New leads will now trigger "' . $templateName . '" immediately.';
        }

        $this->c->auditRepo->log(
            isset($actor['id']) ? (int) $actor['id'] : null,
            (string) ($actor['username'] ?? 'admin'),
            $action,
            'whatsapp_workflow',
            $entityId,
            ['department' => $dept['name'], 'template_name' => $templateName, 'lead_type_filter' => $leadTypeFilter],
            $req->ip()
        );

        return Response::redirect('/integrations?dept=' . rawurlencode($deptSlug));
    }

    public function toggleWhatsAppWorkflow(Request $req): Response
    {
        $wfId = (int) $req->post('workflow_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);
        $wf = $wfId > 0 ? $this->c->whatsappWorkflowRepo->findById($wfId) : null;
        if ($wf !== null) {
            $next = (int) $wf['is_active'] !== 1;
            $this->c->whatsappWorkflowRepo->toggleActive($wfId, $next);
            $_SESSION['flash_msg'] = 'WhatsApp workflow ' . ($next ? 'activated.' : 'paused.');
        }
        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function deleteWhatsAppWorkflow(Request $req): Response
    {
        $actor = $this->c->auth->user() ?? [];
        $wfId = (int) $req->post('workflow_id', '0');
        $deptSlug = Sanitizer::cleanString($req->post('dept_slug', ''), 60);
        if ($wfId > 0) {
            $this->c->whatsappWorkflowRepo->delete($wfId);
            $this->c->auditRepo->log(
                isset($actor['id']) ? (int) $actor['id'] : null,
                (string) ($actor['username'] ?? 'admin'),
                'whatsapp_workflow.deleted',
                'whatsapp_workflow',
                (string) $wfId,
                [],
                $req->ip()
            );
            $_SESSION['flash_msg'] = 'WhatsApp workflow deleted.';
        }
        return Response::redirect('/integrations' . ($deptSlug !== '' ? ('?dept=' . rawurlencode($deptSlug)) : ''));
    }

    public function testWhatsAppWorkflow(Request $req): Response
    {
        $wfId = (int) $req->post('workflow_id', '0');
        $testPhone = trim($req->post('test_phone', ''));
        $testName = trim($req->post('test_name', 'Sumit Test'));
        if ($testPhone === '') {
            return Response::json(['ok' => false, 'error' => 'Enter a test WhatsApp phone number (e.g. +919876543210).'], 400);
        }
        $res = $this->c->whatsappService->testWorkflow($wfId, $testPhone, $testName, ['order_id' => 'TEST-1001', 'amount_due' => 1500]);
        return Response::json($res, !empty($res['ok']) ? 200 : 400);
    }
}
