<?php
declare(strict_types=1);

namespace LeadOps\Http\Controllers;

use LeadOps\Core\Container;
use LeadOps\Core\Request;
use LeadOps\Core\Response;
use LeadOps\Domain\Lead\SourceCatalog;
use LeadOps\Infrastructure\Persistence\SettingsRepository;
use LeadOps\Security\RbacPolicy;
use LeadOps\Security\Sanitizer;

final class AdminController
{
    private Container $c;

    public function __construct(Container $c)
    {
        $this->c = $c;
    }

    public function users(Request $req): Response
    {
        $search = $req->query('q');
        return Response::html($this->c->view->render('admin/users', [
            'pageTitle' => 'User & Access Management',
            'activeNav' => 'users',
            'usersList' => $this->c->userRepo->listAll($search),
            'search' => $search,
            'roles' => RbacPolicy::ALL_ROLES,
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function createUser(Request $req): Response
    {
        $actor = $this->c->auth->user();
        $username = $req->postString('username');
        $email = $req->postString('email');
        $fullName = Sanitizer::cleanString($req->postString('full_name'), 120);
        $password = (string) $req->post('password', '');
        $role = $req->postString('role', RbacPolicy::ROLE_OPERATOR);
        $deptIdRaw = (int) $req->postString('department_id', '0');
        $deptId = $deptIdRaw > 0 ? $deptIdRaw : null;

        if (!preg_match('/^[A-Za-z0-9_.@-]{3,80}$/', $username) || !filter_var($email, FILTER_VALIDATE_EMAIL) || $fullName === '') {
            $_SESSION['flash_err'] = 'Provide a valid username (3-80 chars), full name, and email address.';
            return Response::redirect('/users');
        }
        if (strlen($password) < 12) {
            $_SESSION['flash_err'] = 'Password must be at least 12 characters.';
            return Response::redirect('/users');
        }
        if (!in_array($role, RbacPolicy::ALL_ROLES, true)) {
            $role = RbacPolicy::ROLE_OPERATOR;
        }
        if ($role === RbacPolicy::ROLE_SUPER_ADMIN && ($actor['role'] ?? '') !== RbacPolicy::ROLE_SUPER_ADMIN) {
            $_SESSION['flash_err'] = 'Only a Super Admin can create another Super Admin.';
            return Response::redirect('/users');
        }

        try {
            $newId = $this->c->userRepo->create($username, $email, $fullName, $password, $role, $deptId, true);
            $this->c->auditRepo->log((int) ($actor['id'] ?? 0), (string) ($actor['username'] ?? ''), 'user_created', 'user', (string) $newId, ['username' => $username, 'role' => $role], $req->ip());
            $_SESSION['flash_msg'] = "User '{$username}' created.";
        } catch (\Throwable $e) {
            $_SESSION['flash_err'] = 'Unable to create user (username or email may already exist).';
        }
        return Response::redirect('/users');
    }

    public function updateUser(Request $req): Response
    {
        $actor = $this->c->auth->user();
        $targetId = (int) $req->postString('user_id', '0');
        $target = $targetId > 0 ? $this->c->userRepo->findById($targetId) : null;
        if ($target === null || $actor === null) {
            return Response::redirect('/users');
        }
        $role = $req->postString('role', (string) $target['role']);
        if (!in_array($role, RbacPolicy::ALL_ROLES, true)) {
            $role = (string) $target['role'];
        }
        if (($target['role'] === RbacPolicy::ROLE_SUPER_ADMIN || $role === RbacPolicy::ROLE_SUPER_ADMIN) && $actor['role'] !== RbacPolicy::ROLE_SUPER_ADMIN) {
            $_SESSION['flash_err'] = 'Only Super Admin can modify Super Admin accounts.';
            return Response::redirect('/users');
        }
        $deptRaw = (int) $req->postString('department_id', '0');
        $deptId = $deptRaw > 0 ? $deptRaw : null;
        $isActive = $req->postString('is_active') === '1';
        if ($targetId === (int) $actor['id'] && !$isActive) {
            $_SESSION['flash_err'] = 'You cannot deactivate your own active session.';
            return Response::redirect('/users');
        }

        $this->c->userRepo->updateStatusAndRole($targetId, $role, $deptId, $isActive);
        $this->c->auditRepo->log((int) $actor['id'], (string) $actor['username'], 'user_updated', 'user', (string) $targetId, ['role' => $role, 'active' => $isActive], $req->ip());
        $_SESSION['flash_msg'] = 'User updated.';
        return Response::redirect('/users');
    }

    public function deleteUser(Request $req): Response
    {
        $actor = $this->c->auth->user();
        $targetId = (int) $req->postString('user_id', '0');
        $target = $targetId > 0 ? $this->c->userRepo->findById($targetId) : null;
        if ($target !== null && $actor !== null) {
            if ($targetId === (int) $actor['id']) {
                $_SESSION['flash_err'] = 'You cannot delete your own account.';
                return Response::redirect('/users');
            }
            if ($target['role'] === RbacPolicy::ROLE_SUPER_ADMIN && $actor['role'] !== RbacPolicy::ROLE_SUPER_ADMIN) {
                $_SESSION['flash_err'] = 'Forbidden.';
                return Response::redirect('/users');
            }
            $this->c->userRepo->delete($targetId);
            $this->c->auditRepo->log((int) $actor['id'], (string) $actor['username'], 'user_deleted', 'user', (string) $targetId, ['username' => $target['username']], $req->ip());
            $_SESSION['flash_msg'] = 'User removed.';
        }
        return Response::redirect('/users');
    }

    public function settings(Request $req): Response
    {
        $newPlainApiKey = (string) ($_SESSION['new_api_key_once'] ?? '');
        unset($_SESSION['new_api_key_once']);

        $backendVozonKey = (string) $this->c->appConfig->get('vozon.api_key', '');
        $storedVozonKey = $this->c->settingsRepo->get('vozon_api_key', '');
        $effectiveVozonKey = $storedVozonKey !== '' ? $storedVozonKey : $backendVozonKey;
        $webhookSecret = $this->c->settingsRepo->get('vozon_webhook_secret', (string) $this->c->appConfig->get('vozon.webhook_secret', ''));

        $configuredBaseUrl = (string) $this->c->appConfig->get('base_url');
        $hostHeader = $req->header('Host');
        $effectiveBaseUrl = $configuredBaseUrl;
        if (($configuredBaseUrl === '' || str_contains($configuredBaseUrl, 'your-domain.example')) && $hostHeader !== '') {
            $effectiveBaseUrl = ($req->isHttps() ? 'https://' : 'http://') . $hostHeader;
        }
        $whStats = $this->c->db->pdo()->query(
            "SELECT COUNT(*) AS total_events, MAX(`received_at`) AS last_received_at FROM `webhook_events` WHERE `provider` = 'vozon'"
        )->fetch(\PDO::FETCH_ASSOC) ?: ['total_events' => 0, 'last_received_at' => null];
        $whLastEvent = $this->c->db->pdo()->query(
            "SELECT `event_type`, `received_at` FROM `webhook_events` WHERE `provider` = 'vozon' ORDER BY `id` DESC LIMIT 1"
        )->fetch(\PDO::FETCH_ASSOC) ?: null;

        return Response::html($this->c->view->render('admin/settings', [
            'pageTitle' => 'System Settings & API Keys',
            'activeNav' => 'settings',
            'backendVozonManaged' => $storedVozonKey === '' && $backendVozonKey !== '',
            'maskedVozonKey' => SettingsRepository::maskSecret($effectiveVozonKey),
            'maskedWebhookSecret' => SettingsRepository::maskSecret($webhookSecret),
            'cryptoReady' => $this->c->crypto->isConfigured(),
            'apiKeys' => $this->c->apiKeyRepo->listAll(),
            'newPlainApiKey' => $newPlainApiKey,
            'sources' => SourceCatalog::CANONICAL_SOURCES,
            'baseUrl' => $effectiveBaseUrl,
            'webhookStats' => [
                'total' => (int) ($whStats['total_events'] ?? 0),
                'last_received_at' => $whStats['last_received_at'] ?? null,
                'last_event_type' => $whLastEvent['event_type'] ?? '',
            ],
            'openAiStats' => $this->c->callAnalysisService->stats(),
            'dbDriver' => $this->c->db->driver(),
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }

    public function saveVozonSettings(Request $req): Response
    {
        $user = $this->c->auth->user();
        if (!$this->c->crypto->isConfigured()) {
            $_SESSION['flash_err'] = 'APP_KEY must be set in .env before storing encrypted secrets in the database.';
            return Response::redirect('/settings');
        }
        $apiKey = $req->postString('vozon_api_key');
        $webhookSecret = $req->postString('vozon_webhook_secret');
        $uid = (int) ($user['id'] ?? 0);

        if ($apiKey !== '') {
            $this->c->settingsRepo->set('vozon_api_key', $apiKey, true, $uid);
        }
        if ($webhookSecret !== '') {
            $this->c->settingsRepo->set('vozon_webhook_secret', $webhookSecret, true, $uid);
        }
        $this->c->auditRepo->log($uid, (string) ($user['username'] ?? ''), 'vozon_settings_updated', 'settings', 'vozon', [], $req->ip());
        $_SESSION['flash_msg'] = 'Encrypted Vozon configuration updated (secrets are never written to PHP source files).';
        return Response::redirect('/settings');
    }

    public function testVozon(Request $req): Response
    {
        $res = $this->c->vozon->listAgents(true);
        return Response::json([
            'success' => $res['success'],
            'agent_count' => count($res['agents']),
            'error' => $res['error'],
        ], $res['success'] ? 200 : ($res['http_code'] ?: 503));
    }

    public function createApiKey(Request $req): Response
    {
        $user = $this->c->auth->user();
        $label = Sanitizer::cleanString($req->postString('label'), 100);
        $deptRaw = (int) $req->postString('department_id', '0');
        $deptId = $deptRaw > 0 ? $deptRaw : null;
        $source = SourceCatalog::normalize($req->postString('default_source', SourceCatalog::SOURCE_OTHER));
        $rate = (int) $req->postString('rate_limit_per_min', '120');

        if ($label === '') {
            $_SESSION['flash_err'] = 'API key label is required.';
            return Response::redirect('/settings');
        }
        $created = $this->c->apiKeyRepo->create($label, $deptId, $source, ['leads:ingest'], $rate, (int) ($user['id'] ?? 0));
        $_SESSION['new_api_key_once'] = $created['raw_key'];
        $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'api_key_created', 'api_key', (string) $created['id'], ['label' => $label, 'prefix' => $created['prefix']], $req->ip());
        $_SESSION['flash_msg'] = 'New API key created. Copy it now—it will not be shown again.';
        return Response::redirect('/settings');
    }

    public function revokeApiKey(Request $req): Response
    {
        $user = $this->c->auth->user();
        $id = (int) $req->postString('key_id', '0');
        if ($id > 0) {
            $this->c->apiKeyRepo->revoke($id);
            $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'api_key_revoked', 'api_key', (string) $id, [], $req->ip());
            $_SESSION['flash_msg'] = 'API key revoked.';
        }
        return Response::redirect('/settings');
    }

    public function auditLogs(Request $req): Response
    {
        $actionFilter = $req->query('action');
        $page = max(1, (int) $req->query('page', '1'));
        $perPage = 35;
        $result = $this->c->auditRepo->list($actionFilter, $page, $perPage);
        $totalPages = max(1, (int) ceil($result['total'] / $perPage));

        return Response::html($this->c->view->render('admin/audit', [
            'pageTitle' => 'Security & Audit Trail',
            'activeNav' => 'audit',
            'logs' => $result['rows'],
            'total' => $result['total'],
            'page' => min($page, $totalPages),
            'totalPages' => $totalPages,
            'actionFilter' => $actionFilter,
            'actions' => $this->c->auditRepo->distinctActions(),
            'user' => $this->c->auth->user(),
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }
}
