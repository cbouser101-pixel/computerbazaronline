<?php
/**
 * Application Configuration
 * Core PHP 5.6 - 8.2 Compatible
 */

if (!defined('APP_INIT')) {
    define('APP_INIT', true);
}

define('APP_NAME', 'LeadOps Enterprise');
define('APP_SUBTITLE', 'Candidate Calling & Dual-Pipeline CRM');
define('APP_VERSION', '3.1.0');

// Database Configuration
define('DB_HOST', getenv('DB_HOST') !== false ? getenv('DB_HOST') : '127.0.0.1');
define('DB_USER', getenv('DB_USER') !== false ? getenv('DB_USER') : 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_NAME', getenv('DB_NAME') !== false ? getenv('DB_NAME') : 'dashboard_db');
define('DB_PORT', getenv('DB_PORT') !== false ? (int)getenv('DB_PORT') : 3306);

// Vozon AI Calling Engine Configuration
// Prefer process environment; local Settings may keep the key in the user profile,
// outside the project and web root.
$vozon_api_key = getenv('VOZON_API_KEY') ? getenv('VOZON_API_KEY') : '';
if ($vozon_api_key === '') {
    $profile_dir = getenv('USERPROFILE') ? getenv('USERPROFILE') : getenv('HOME');
    if ($profile_dir) {
        $key_path = rtrim($profile_dir, '\\/') . DIRECTORY_SEPARATOR . '.leadops' . DIRECTORY_SEPARATOR . 'vozon-api-key.txt';
        if (is_file($key_path) && is_readable($key_path)) {
            $vozon_api_key = trim((string)file_get_contents($key_path));
        }
    }
}
define('VOZON_API_KEY', $vozon_api_key);
define('VOZON_AGENT_ID', getenv('VOZON_AGENT_ID') ? getenv('VOZON_AGENT_ID') : '6aae3770ec07f05a0f7b4172');
define('VOZON_BASE_URL', 'https://api.vozon.ai/api/v1');

// Session initialization with local safe fallback
if (session_status() === PHP_SESSION_NONE) {
    $sess_dir = __DIR__ . '/storage/sessions';
    if (!is_dir($sess_dir)) {
        @mkdir($sess_dir, 0777, true);
    }
    if (is_dir($sess_dir) && is_writable($sess_dir)) {
        @ini_set('session.save_path', $sess_dir);
    }
    @session_start();
}
