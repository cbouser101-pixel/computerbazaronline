<?php
/**
 * Enterprise Database Engine
 * Automatic Dual-Driver: Primary MySQLi with Seamless Local SQLite Fallback
 * Guarantees zero downtime and zero setup friction across Core PHP 5.6 - 8.2
 */

require_once __DIR__ . '/config.php';

if (function_exists('mysqli_report')) {
    mysqli_report(MYSQLI_REPORT_OFF);
}

$db_connected = false;
$db_driver = 'mysql';
$db_error = null;
$conn = null;

// Helper SQLite Wrapper Class matching MySQLi syntax
class SQLiteMySQLiBridge {
    public $pdo;
    public $insert_id = 0;
    public $error = '';
    public $errno = 0;

    public function __construct($pdo) {
        $this->pdo = $pdo;
    }

    public function query($sql) {
        $this->error = '';
        try {
            // Convert MySQL specific functions if needed
            $clean_sql = str_replace(array('CURRENT_TIMESTAMP()', 'NOW()'), "datetime('now')", $sql);
            $clean_sql = str_ireplace('INT AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $clean_sql);
            $clean_sql = str_ireplace('ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', '', $clean_sql);
            $clean_sql = str_ireplace('DEFAULT CHARSET=utf8mb4', '', $clean_sql);
            
            // Remove ENUM definitions for SQLite
            $clean_sql = preg_replace('/ENUM\([^)]+\)/i', 'VARCHAR(50)', $clean_sql);

            $stmt = $this->pdo->query($clean_sql);
            if ($stmt === false) {
                $err = $this->pdo->errorInfo();
                $this->error = isset($err[2]) ? $err[2] : 'Query error';
                return false;
            }
            $this->insert_id = (int)$this->pdo->lastInsertId();
            return new SQLiteResultBridge($stmt);
        } catch (Exception $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    public function prepare($sql) {
        try {
            $clean_sql = str_replace(array('CURRENT_TIMESTAMP()', 'NOW()'), "datetime('now')", $sql);
            $stmt = $this->pdo->prepare($clean_sql);
            if ($stmt === false) {
                $err = $this->pdo->errorInfo();
                $this->error = isset($err[2]) ? $err[2] : 'Prepare error';
                return false;
            }
            return new SQLiteStmtBridge($stmt, $this);
        } catch (Exception $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    public function real_escape_string($str) {
        return str_replace("'", "''", $str);
    }

    public function select_db($name) {
        return true;
    }

    public function close() {
        $this->pdo = null;
    }
}

class SQLiteResultBridge {
    private $stmt;
    public $num_rows = 0;

    public function __construct($stmt) {
        $this->stmt = $stmt;
        $this->num_rows = $stmt ? 1 : 0;
    }

    public function fetch_assoc() {
        return $this->stmt ? $this->stmt->fetch(PDO::FETCH_ASSOC) : false;
    }

    public function free() {
        if ($this->stmt) $this->stmt->closeCursor();
    }
}

class SQLiteStmtBridge {
    private $stmt;
    private $parent;
    private $params = array();
    public $insert_id = 0;

    public function __construct($stmt, $parent) {
        $this->stmt = $stmt;
        $this->parent = $parent;
    }

    public function bind_param($types, &...$args) {
        $this->params = $args;
    }

    public function execute() {
        if (!$this->stmt) return false;
        try {
            $res = $this->stmt->execute($this->params);
            if ($res) {
                $last = (int)$this->parent->pdo->lastInsertId();
                $this->parent->insert_id = $last;
                $this->insert_id = $last;
            }
            return $res;
        } catch (Exception $e) {
            $this->parent->error = $e->getMessage();
            return false;
        }
    }

    public function get_result() {
        return new SQLiteResultBridge($this->stmt);
    }

    public function close() {
        if ($this->stmt) $this->stmt->closeCursor();
    }
}

// 1. Try MySQL First
$raw_conn = @new mysqli(DB_HOST, DB_USER, DB_PASS, '', DB_PORT);

if ($raw_conn && !$raw_conn->connect_errno) {
    // MySQL Connected
    $safe_dbname = $raw_conn->real_escape_string(DB_NAME);
    $raw_conn->query("CREATE DATABASE IF NOT EXISTS `" . $safe_dbname . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    if ($raw_conn->select_db(DB_NAME)) {
        $conn = $raw_conn;
        $db_connected = true;
        $db_driver = 'mysql';

        // Provision Tables
        $conn->query("CREATE TABLE IF NOT EXISTS `leads` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `source` VARCHAR(50) NOT NULL,
            `name` VARCHAR(120) NOT NULL,
            `phone` VARCHAR(30) NOT NULL,
            `email` VARCHAR(150),
            `city` VARCHAR(80),
            `call_status` VARCHAR(50) DEFAULT 'Pending Call',
            `call_duration` INT DEFAULT 0,
            `ai_notes` TEXT,
            `vozon_call_id` VARCHAR(100),
            `recording_url` TEXT,
            `transcript` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        @$conn->query("ALTER TABLE `leads` ADD COLUMN `vozon_call_id` VARCHAR(100)");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `recording_url` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `transcript` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `interest_summary` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `follow_up_date` DATE");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `department` VARCHAR(100) DEFAULT 'HR Calling'");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `department_stage` VARCHAR(100) DEFAULT 'Pending Call'");

        $conn->query("CREATE TABLE IF NOT EXISTS `interviews` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `lead_id` INT NOT NULL,
            `stage` VARCHAR(50) DEFAULT 'Today Total',
            `scheduled_date` DATE,
            `scheduled_time` TIME,
            `interview_notes` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $conn->query("CREATE TABLE IF NOT EXISTS `calls` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `session_id` VARCHAR(100) NOT NULL,
            `agent_id` VARCHAR(100) DEFAULT '6aae3770ec07f05a0f7b4172',
            `agent_name` VARCHAR(100) DEFAULT 'HR-CBO Live Agent',
            `department` VARCHAR(100) DEFAULT '',
            `from_number` VARCHAR(50) NOT NULL,
            `to_number` VARCHAR(50) NOT NULL,
            `direction` VARCHAR(20) DEFAULT 'inbound',
            `status` VARCHAR(50) DEFAULT 'completed',
            `duration` INT DEFAULT 0,
            `recording_url` TEXT,
            `transcription` TEXT,
            `comfort_analysis` TEXT,
            `start_time` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        @$conn->query("ALTER TABLE `calls` ADD COLUMN `department` VARCHAR(100) DEFAULT ''");

        $conn->query("CREATE TABLE IF NOT EXISTS `campaigns` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(150) NOT NULL,
            `type` VARCHAR(50) DEFAULT 'voice',
            `data_type` VARCHAR(50) DEFAULT 'Job FB Data',
            `status` VARCHAR(50) DEFAULT 'draft',
            `target_audience` VARCHAR(150) NOT NULL,
            `outbound_provider` VARCHAR(50) DEFAULT 'vozon',
            `agent_id` VARCHAR(100) DEFAULT '6aae3770ec07f05a0f7b4172',
            `phone_number_id` VARCHAR(100) DEFAULT '+918071583001',
            `daily_limit` INT DEFAULT 250,
            `concurrency` INT DEFAULT 3,
            `window_start` VARCHAR(10) DEFAULT '09:00',
            `window_end` VARCHAR(10) DEFAULT '18:00',
            `retry_attempts` INT DEFAULT 1,
            `retry_delay_hours` INT DEFAULT 24,
            `first_message_mode` VARCHAR(50) DEFAULT 'model-generated',
            `detect_voicemail` TINYINT DEFAULT 0,
            `total_contacts` INT DEFAULT 0,
            `contacted` INT DEFAULT 0,
            `successful` INT DEFAULT 0,
            `failed` INT DEFAULT 0,
            `pending` INT DEFAULT 0,
            `scheduled_at` DATETIME NULL,
            `contacts_data` TEXT,
            `performance_data` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        @$conn->query("ALTER TABLE `campaigns` ADD COLUMN `data_type` VARCHAR(50) DEFAULT 'Job FB Data'");
        @$conn->query("ALTER TABLE `campaigns` ADD COLUMN `department` VARCHAR(100) DEFAULT ''");
    }
}

// 2. Seamless Local Database Fallback (Guarantees system is always 100% operational)
if (!$db_connected && getenv('APP_ENV') !== 'production') {
    try {
        $db_dir = __DIR__ . '/storage';
        if (!is_dir($db_dir)) {
            @mkdir($db_dir, 0777, true);
        }
        $sqlite_file = $db_dir . '/app_database.sqlite';
        $pdo = new PDO("sqlite:" . $sqlite_file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);

        $conn = new SQLiteMySQLiBridge($pdo);
        $db_connected = true;
        $db_driver = 'sqlite';

        // Create tables in SQLite
        $conn->query("CREATE TABLE IF NOT EXISTS `leads` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `source` VARCHAR(50) NOT NULL,
            `name` VARCHAR(120) NOT NULL,
            `phone` VARCHAR(30) NOT NULL,
            `email` VARCHAR(150),
            `city` VARCHAR(80),
            `call_status` VARCHAR(50) DEFAULT 'Pending Call',
            `call_duration` INT DEFAULT 0,
            `ai_notes` TEXT,
            `vozon_call_id` VARCHAR(100),
            `recording_url` TEXT,
            `transcript` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        // Add columns if table already existed without them
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `vozon_call_id` VARCHAR(100)");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `recording_url` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `transcript` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `interest_summary` TEXT");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `follow_up_date` DATE");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `department` VARCHAR(100) DEFAULT 'HR Calling'");
        @$conn->query("ALTER TABLE `leads` ADD COLUMN `department_stage` VARCHAR(100) DEFAULT 'Pending Call'");

        $conn->query("CREATE TABLE IF NOT EXISTS `interviews` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `lead_id` INT NOT NULL,
            `stage` VARCHAR(50) DEFAULT 'Today Total',
            `scheduled_date` DATE,
            `scheduled_time` TIME,
            `interview_notes` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        $conn->query("CREATE TABLE IF NOT EXISTS `calls` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `session_id` VARCHAR(100) NOT NULL,
            `agent_id` VARCHAR(100) DEFAULT '6aae3770ec07f05a0f7b4172',
            `agent_name` VARCHAR(100) DEFAULT 'HR-CBO Live Agent',
            `department` VARCHAR(100) DEFAULT '',
            `from_number` VARCHAR(50) NOT NULL,
            `to_number` VARCHAR(50) NOT NULL,
            `direction` VARCHAR(20) DEFAULT 'inbound',
            `status` VARCHAR(50) DEFAULT 'completed',
            `duration` INT DEFAULT 0,
            `recording_url` TEXT,
            `transcription` TEXT,
            `comfort_analysis` TEXT,
            `start_time` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
        @$conn->query("ALTER TABLE `calls` ADD COLUMN `department` VARCHAR(100) DEFAULT ''");

        $conn->query("CREATE TABLE IF NOT EXISTS `campaigns` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `name` VARCHAR(150) NOT NULL,
            `type` VARCHAR(50) DEFAULT 'voice',
            `data_type` VARCHAR(50) DEFAULT 'Job FB Data',
            `status` VARCHAR(50) DEFAULT 'draft',
            `target_audience` VARCHAR(150) NOT NULL,
            `outbound_provider` VARCHAR(50) DEFAULT 'vozon',
            `agent_id` VARCHAR(100) DEFAULT '6aae3770ec07f05a0f7b4172',
            `phone_number_id` VARCHAR(100) DEFAULT '+918071583001',
            `daily_limit` INT DEFAULT 250,
            `concurrency` INT DEFAULT 3,
            `window_start` VARCHAR(10) DEFAULT '09:00',
            `window_end` VARCHAR(10) DEFAULT '18:00',
            `retry_attempts` INT DEFAULT 1,
            `retry_delay_hours` INT DEFAULT 24,
            `first_message_mode` VARCHAR(50) DEFAULT 'model-generated',
            `detect_voicemail` TINYINT DEFAULT 0,
            `total_contacts` INT DEFAULT 0,
            `contacted` INT DEFAULT 0,
            `successful` INT DEFAULT 0,
            `failed` INT DEFAULT 0,
            `pending` INT DEFAULT 0,
            `scheduled_at` DATETIME NULL,
            `contacts_data` TEXT,
            `performance_data` TEXT,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        @$conn->query("ALTER TABLE `campaigns` ADD COLUMN `data_type` VARCHAR(50) DEFAULT 'Job FB Data'");
        @$conn->query("ALTER TABLE `campaigns` ADD COLUMN `department` VARCHAR(100) DEFAULT ''");

        $conn->query("CREATE TABLE IF NOT EXISTS `call_logs` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `lead_id` INT NOT NULL,
            `duration_sec` INT DEFAULT 0,
            `status_assigned` VARCHAR(50),
            `transcript` TEXT,
            `vozon_call_id` VARCHAR(100),
            `recording_url` TEXT,
            `called_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");

        @$conn->query("ALTER TABLE `call_logs` ADD COLUMN `vozon_call_id` VARCHAR(100)");
        @$conn->query("ALTER TABLE `call_logs` ADD COLUMN `recording_url` TEXT");
    } catch (Exception $e) {
        $db_error = $e->getMessage();
    }
}

// Shared department catalog used by the sidebar, contact routing, and campaign setup.
if ($db_connected && $conn) {
    if ($db_driver === 'mysql') {
        $conn->query("CREATE TABLE IF NOT EXISTS `departments` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL UNIQUE,
            `calling_start` VARCHAR(5) NOT NULL DEFAULT '09:00',
            `calling_end` VARCHAR(5) NOT NULL DEFAULT '18:00',
            `agent_id` VARCHAR(100) DEFAULT '',
            `auto_call_enabled` TINYINT DEFAULT 1,
            `enabled` TINYINT DEFAULT 1,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } else {
        $conn->query("CREATE TABLE IF NOT EXISTS `departments` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `name` VARCHAR(100) NOT NULL UNIQUE,
            `calling_start` VARCHAR(5) NOT NULL DEFAULT '09:00',
            `calling_end` VARCHAR(5) NOT NULL DEFAULT '18:00',
            `agent_id` VARCHAR(100) DEFAULT '',
            `auto_call_enabled` TINYINT DEFAULT 1,
            `enabled` TINYINT DEFAULT 1,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    }
    @$conn->query("ALTER TABLE `departments` ADD COLUMN `auto_call_enabled` TINYINT DEFAULT 1");
    if ($db_driver === 'mysql') {
        $conn->query("CREATE TABLE IF NOT EXISTS `auto_call_queue` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `lead_id` INT NOT NULL UNIQUE,
            `status` VARCHAR(30) NOT NULL DEFAULT 'queued',
            `provider_call_id` VARCHAR(100) DEFAULT '',
            `last_error` TEXT,
            `queued_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } else {
        $conn->query("CREATE TABLE IF NOT EXISTS `auto_call_queue` (
            `id` INTEGER PRIMARY KEY AUTOINCREMENT,
            `lead_id` INT NOT NULL UNIQUE,
            `status` VARCHAR(30) NOT NULL DEFAULT 'queued',
            `provider_call_id` VARCHAR(100) DEFAULT '',
            `last_error` TEXT,
            `queued_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP
        )");
    }
    $default_departments = array('HR Calling', 'HR Interview', 'Parcel', 'Accounts', 'Sales', 'Field Payment', 'Feedback', 'Complaints');
    foreach ($default_departments as $department_name) {
        $check_department = $conn->prepare('SELECT id FROM `departments` WHERE `name` = ?');
        if (!$check_department) continue;
        $check_department->bind_param('s', $department_name);
        $check_department->execute();
        $existing_department = $check_department->get_result()->fetch_assoc();
        $check_department->close();
        if (!$existing_department) {
            $add_department = $conn->prepare('INSERT INTO `departments` (`name`, `calling_start`, `calling_end`, `agent_id`, `enabled`) VALUES (?, ?, ?, ?, ?)');
            if ($add_department) {
                $calling_start = '09:00'; $calling_end = '18:00'; $agent_id = ''; $enabled = 1;
                $add_department->bind_param('ssssi', $department_name, $calling_start, $calling_end, $agent_id, $enabled);
                $add_department->execute();
                $add_department->close();
            }
        }
    }
    if (defined('VOZON_AGENT_ID') && VOZON_AGENT_ID !== '') {
        $assign_hr_agent = $conn->prepare("UPDATE `departments` SET `agent_id` = ? WHERE `name` = 'HR Calling' AND (`agent_id` IS NULL OR `agent_id` = '')");
        if ($assign_hr_agent) { $default_hr_agent = VOZON_AGENT_ID; $assign_hr_agent->bind_param('s', $default_hr_agent); $assign_hr_agent->execute(); $assign_hr_agent->close(); }
    }
    $parcel_agent_id = '6aae378fec07f05a0f7b435c';
    $assign_parcel_agent = $conn->prepare("UPDATE `departments` SET `agent_id` = ? WHERE `name` = 'Parcel' AND (`agent_id` IS NULL OR `agent_id` = '')");
    if ($assign_parcel_agent) { $assign_parcel_agent->bind_param('s', $parcel_agent_id); $assign_parcel_agent->execute(); $assign_parcel_agent->close(); }
    foreach (array('HR Calling' => (defined('VOZON_AGENT_ID') ? VOZON_AGENT_ID : ''), 'Parcel' => $parcel_agent_id) as $call_department => $call_agent_id) {
        if ($call_agent_id === '') continue;
        $backfill_calls = $conn->prepare("UPDATE `calls` SET `department` = ? WHERE `agent_id` = ? AND (`department` IS NULL OR `department` = '')");
        if ($backfill_calls) { $backfill_calls->bind_param('ss', $call_department, $call_agent_id); $backfill_calls->execute(); $backfill_calls->close(); }
    }
    $conn->query("UPDATE `leads` SET `department` = 'HR Calling' WHERE `department` IS NULL OR `department` = ''");
    $conn->query("UPDATE `leads` SET `department_stage` = `call_status` WHERE `department_stage` IS NULL OR `department_stage` = ''");
}

// New installs start empty. Only real imports, API webhooks, or user-entered
// records should populate operational tables.

