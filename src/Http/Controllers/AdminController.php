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

    public function database(Request $req): Response
    {
        $user = $this->c->auth->user();
        if ($user === null || !RbacPolicy::isAdmin($user)) {
            return Response::html('<h1>403 Forbidden</h1><p>Admin access required.</p>', 403);
        }

        $pdo = $this->c->db->pdo();
        $driver = $this->c->db->driver();
        $dbNameLabel = $driver === 'mysql' ? (string) ($this->c->dbConfig->get('mysql.database', '') ?? '') : 'sqlite';

        $tableNames = [];
        if ($driver === 'sqlite') {
            $tableNames = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name ASC")->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        } else {
            $tableNames = $pdo->query('SHOW TABLES')->fetchAll(\PDO::FETCH_COLUMN) ?: [];
        }
        $tables = [];
        foreach ($tableNames as $tName) {
            $tStr = (string) $tName;
            if (!preg_match('/^[A-Za-z0-9_]+$/', $tStr)) {
                continue;
            }
            $cnt = 0;
            try {
                $cnt = (int) $pdo->query('SELECT COUNT(*) FROM `' . $tStr . '`')->fetchColumn();
            } catch (\Throwable $e) {
                $cnt = 0;
            }
            $tables[] = ['name' => $tStr, 'count' => $cnt];
        }
        $allowedTableSet = array_column($tables, 'name');

        $queueMatrix = $pdo->query(
            "SELECT d.`name`, d.`calling_start`, d.`calling_end`, d.`auto_call_enabled`,
                    SUM(CASE WHEN j.`status` = 'queued' THEN 1 ELSE 0 END) AS queued,
                    SUM(CASE WHEN j.`status` = 'sending' THEN 1 ELSE 0 END) AS sending,
                    SUM(CASE WHEN j.`status` = 'uncertain' THEN 1 ELSE 0 END) AS uncertain,
                    SUM(CASE WHEN j.`status` = 'accepted' THEN 1 ELSE 0 END) AS accepted,
                    SUM(CASE WHEN j.`status` = 'failed' THEN 1 ELSE 0 END) AS failed,
                    SUM(CASE WHEN j.`status` = 'cancelled' THEN 1 ELSE 0 END) AS cancelled
             FROM `departments` d
             LEFT JOIN `outbound_call_jobs` j ON j.`department_id` = d.`id`
             WHERE d.`enabled` = 1
             GROUP BY d.`id`, d.`name`, d.`calling_start`, d.`calling_end`, d.`auto_call_enabled`
             ORDER BY d.`id` ASC"
        )->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $presetMap = [
            'queue' => "SELECT j.id, d.name AS department, j.lead_id, j.trigger_type, j.status, j.attempts, j.max_attempts, j.run_after, j.last_error, j.updated_at\nFROM outbound_call_jobs j\nJOIN departments d ON d.id = j.department_id\nORDER BY j.id DESC LIMIT 100",
            'calls' => "SELECT c.id, d.name AS department, c.lead_id, c.provider_call_id, c.to_number, c.status, c.duration_sec, c.ai_analysis_status, c.started_at\nFROM calls c\nLEFT JOIN departments d ON d.id = c.department_id\nWHERE c.deleted_at IS NULL\nORDER BY c.id DESC LIMIT 100",
            'crm_logs' => "SELECT l.id, d.name AS department, l.direction, l.trigger_type, l.status, l.fetched_count, l.created_count, l.dedup_count, l.failed_count, l.message, l.created_at\nFROM crm_sync_logs l\nLEFT JOIN departments d ON d.id = l.department_id\nORDER BY l.id DESC LIMIT 100",
            'parcel' => "SELECT id, name, phone_e164, call_status, department_stage, vozon_call_id, created_at, updated_at, custom_fields_json\nFROM leads\nWHERE deleted_at IS NULL AND department_id = (SELECT id FROM departments WHERE name = 'Parcel' LIMIT 1)\nORDER BY id DESC LIMIT 100",
            'sales' => "SELECT l.id, d.name AS department, l.name, l.phone_e164, l.call_status, l.department_stage, l.created_at, l.updated_at\nFROM leads l\nJOIN departments d ON d.id = l.department_id\nWHERE l.deleted_at IS NULL AND d.name IN ('Sales', 'Field Payment', 'Final Customer Sales')\nORDER BY l.id DESC LIMIT 100",
        ];

        $selectedTable = trim($req->query('table', $req->postString('table', '')));
        if (!in_array($selectedTable, $allowedTableSet, true)) {
            $selectedTable = '';
        }
        $preset = trim($req->query('preset', ''));
        $sqlText = '';
        $sqlError = '';
        $sqlResult = null;
        $tableSchema = [];

        if ($selectedTable !== '') {
            if ($driver === 'sqlite') {
                $colsRaw = $pdo->query('PRAGMA table_info(`' . $selectedTable . '`)')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($colsRaw as $cr) {
                    $tableSchema[] = [
                        'name' => (string) ($cr['name'] ?? ''),
                        'type' => (string) ($cr['type'] ?? ''),
                        'nullable' => !empty($cr['notnull']) ? 'NO' : 'YES',
                        'key' => !empty($cr['pk']) ? 'PRI' : '',
                        'default' => $cr['dflt_value'] === null ? 'NULL' : (string) $cr['dflt_value'],
                    ];
                }
            } else {
                $colsRaw = $pdo->query('SHOW COLUMNS FROM `' . $selectedTable . '`')->fetchAll(\PDO::FETCH_ASSOC) ?: [];
                foreach ($colsRaw as $cr) {
                    $tableSchema[] = [
                        'name' => (string) ($cr['Field'] ?? ''),
                        'type' => (string) ($cr['Type'] ?? ''),
                        'nullable' => (string) ($cr['Null'] ?? ''),
                        'key' => (string) ($cr['Key'] ?? ''),
                        'default' => $cr['Default'] === null ? 'NULL' : (string) $cr['Default'],
                    ];
                }
            }
        }

        if ($req->isPost()) {
            $sqlText = trim($req->postString('sql', ''));
        } elseif ($preset !== '' && isset($presetMap[$preset])) {
            $sqlText = $presetMap[$preset];
        } elseif ($selectedTable !== '') {
            $sqlText = $selectedTable === 'system_settings'
                ? "SELECT setting_key, CASE WHEN is_encrypted = 1 THEN '[ENCRYPTED]' ELSE setting_value END AS setting_value, is_encrypted, updated_at FROM `system_settings` ORDER BY updated_at DESC LIMIT 100"
                : 'SELECT * FROM `' . $selectedTable . '` ORDER BY 1 DESC LIMIT 100';
        } else {
            $sqlText = $presetMap['queue'];
        }

        $shouldExecute = $req->isPost() || $selectedTable !== '' || $preset !== '' || $sqlText !== '';
        if ($shouldExecute && $sqlText !== '') {
            $normalizedSql = trim(rtrim($sqlText, "; \t\n\r\0\x0B"));
            // Guard against stacked statements while allowing single SQL queries cleanly
            $withoutStrings = (string) preg_replace(["/'(?:\\\\.|[^'\\\\])*'/", '/"(?:\\\\.|[^"\\\\])*"/'], ['', ''], $normalizedSql);
            if ($normalizedSql === '') {
                $sqlError = 'Please enter a SQL statement.';
            } elseif (str_contains($withoutStrings, ';')) {
                $sqlError = 'Only one SQL statement can be executed at a time.';
            } elseif (preg_match('/^\s*(DROP\s+DATABASE|TRUNCATE\s+DATABASE)/i', $normalizedSql)) {
                $sqlError = 'Blocked dangerous database-wide statement.';
            } else {
                $t0 = microtime(true);
                try {
                    $isSelectLike = (bool) preg_match('/^\s*(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN|PRAGMA|WITH)\b/i', $normalizedSql);
                    if ($req->isPost()) {
                        $this->c->auditRepo->log((int) ($user['id'] ?? 0), (string) ($user['username'] ?? ''), 'admin_sql_query', 'database', $selectedTable, [
                            'sql' => mb_substr($normalizedSql, 0, 500),
                            'read_only' => $isSelectLike,
                        ], $req->ip());
                    }
                    if ($isSelectLike) {
                        $stmt = $pdo->query($normalizedSql);
                        $rows = [];
                        $truncated = false;
                        while (($r = $stmt->fetch(\PDO::FETCH_ASSOC)) !== false) {
                            if (isset($r['is_encrypted'], $r['setting_value']) && (int) $r['is_encrypted'] === 1) {
                                $r['setting_value'] = '[ENCRYPTED]';
                            }
                            if (count($rows) >= 500) {
                                $truncated = true;
                                break;
                            }
                            $rows[] = $r;
                        }
                        $cols = $rows !== [] ? array_keys($rows[0]) : [];
                        $sqlResult = [
                            'title' => $selectedTable !== '' && !$req->isPost() ? ('Rows: ' . $selectedTable) : 'Query Result',
                            'is_select' => true,
                            'columns' => $cols,
                            'rows' => $rows,
                            'truncated' => $truncated,
                            'elapsed_ms' => number_format((microtime(true) - $t0) * 1000, 1),
                        ];
                    } else {
                        $affected = $pdo->exec($normalizedSql);
                        $sqlResult = [
                            'title' => 'Execution Complete',
                            'is_select' => false,
                            'affected' => $affected === false ? 0 : (int) $affected,
                            'elapsed_ms' => number_format((microtime(true) - $t0) * 1000, 1),
                        ];
                    }
                } catch (\Throwable $e) {
                    $sqlError = $e->getMessage();
                }
            }
        }

        return Response::html($this->c->view->render('admin/database', [
            'pageTitle' => 'Live Database Console',
            'activeNav' => 'database',
            'tables' => $tables,
            'selectedTable' => $selectedTable,
            'tableSchema' => $tableSchema,
            'queueMatrix' => $queueMatrix,
            'sqlText' => $sqlText,
            'sqlError' => $sqlError,
            'sqlResult' => $sqlResult,
            'dbDriver' => $driver,
            'dbNameLabel' => $dbNameLabel,
            'user' => $user,
            'departments' => $this->c->deptRepo->allEnabledWithCounts(),
            'cspNonce' => $this->c->cspNonce,
        ]));
    }
}
