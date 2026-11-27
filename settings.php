<?php
/**
 * Settings & Ingestion API Hub - Enterprise Software Edition
 * Core PHP 5.6 - 8.2 Compatible
 */

define('APP_INIT', true);
$page_title = 'Settings & API Webhooks';

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';

// Handle Save DB Credentials
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_db_config') {
    $host = isset($_POST['db_host']) ? trim($_POST['db_host']) : '127.0.0.1';
    $user = isset($_POST['db_user']) ? trim($_POST['db_user']) : 'root';
    $pass = isset($_POST['db_pass']) ? $_POST['db_pass'] : '';
    $port = isset($_POST['db_port']) ? (int)$_POST['db_port'] : 3306;
    $db   = isset($_POST['db_name']) ? trim($_POST['db_name']) : 'dashboard_db';

    $test = @new mysqli($host, $user, $pass, '', $port);
    if ($test->connect_errno) {
        $_SESSION['flash_msg'] = "MySQL Connection Failed: " . $test->connect_error;
    } else {
        $test->close();
        $content = "<?php\n"
            . "if (!defined('APP_INIT')) define('APP_INIT', true);\n"
            . "define('APP_NAME', 'LeadOps');\n"
            . "define('APP_SUBTITLE', 'Enterprise Lead Ingestion & AI Calling Engine');\n"
            . "define('APP_VERSION', '2.5.0');\n\n"
            . "define('DB_HOST', " . var_export($host, true) . ");\n"
            . "define('DB_USER', " . var_export($user, true) . ");\n"
            . "define('DB_PASS', " . var_export($pass, true) . ");\n"
            . "define('DB_NAME', " . var_export($db, true) . ");\n"
            . "define('DB_PORT', " . $port . ");\n"
            . "\$vozon_api_key = getenv('VOZON_API_KEY') ? getenv('VOZON_API_KEY') : '';\n"
            . "if (\$vozon_api_key === '' && getenv('USERPROFILE')) {\n"
            . "    \$vozon_key_path = rtrim(getenv('USERPROFILE'), '\\\\/') . DIRECTORY_SEPARATOR . '.leadops' . DIRECTORY_SEPARATOR . 'vozon-api-key.txt';\n"
            . "    if (is_file(\$vozon_key_path) && is_readable(\$vozon_key_path)) { \$vozon_api_key = trim((string)file_get_contents(\$vozon_key_path)); }\n"
            . "}\n"
            . "define('VOZON_API_KEY', \$vozon_api_key);\n"
            . "define('VOZON_AGENT_ID', getenv('VOZON_AGENT_ID') ? getenv('VOZON_AGENT_ID') : '6aae3770ec07f05a0f7b4172');\n"
            . "define('VOZON_BASE_URL', 'https://api.vozon.ai/api/v1');\n\n"
            . "\$sess_dir = __DIR__ . '/storage/sessions';\n"
            . "if (!is_dir(\$sess_dir)) { @mkdir(\$sess_dir, 0777, true); }\n"
            . "if (is_dir(\$sess_dir) && is_writable(\$sess_dir)) { session_save_path(\$sess_dir); }\n"
            . "if (session_status() === PHP_SESSION_NONE) { session_start(); }\n";

        file_put_contents(__DIR__ . '/config.php', $content);
        $_SESSION['flash_msg'] = "Database credentials saved and verified!";
    }
    header("Location: settings.php");
    exit;
}

require_once __DIR__ . '/includes/header.php';
?>

<!-- Header -->
<div style="display:flex; justify-content:space-between; align-items:center; margin-bottom: 22px; padding-bottom: 16px; border-bottom: 1px solid var(--border);">
    <div>
        <h1 style="font-size: 20px; font-weight: 800; color: var(--text-heading); letter-spacing: -0.4px;">System Settings & API Webhook Integration</h1>
        <p style="font-size: 13px; color: var(--text-secondary); margin-top: 2px;">Configure REST Webhooks for Facebook Ads / WorkIndia, monitor database and webhook status.</p>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
