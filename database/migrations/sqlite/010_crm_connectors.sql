CREATE TABLE IF NOT EXISTS `crm_connectors` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `department_id` INTEGER NOT NULL,
    `name` VARCHAR(120) NOT NULL,
    `endpoint_url` TEXT NOT NULL,
    `http_method` VARCHAR(10) NOT NULL DEFAULT 'GET',
    `auth_type` VARCHAR(20) NOT NULL DEFAULT 'none',
    `auth_header_name` VARCHAR(80) NOT NULL DEFAULT 'X-API-Key',
    `auth_secret_encrypted` TEXT NOT NULL DEFAULT '',
    `default_source` VARCHAR(60) NOT NULL DEFAULT 'Client CRM',
    `data_path` VARCHAR(120) NOT NULL DEFAULT '',
    `field_map_json` TEXT NOT NULL DEFAULT '{}',
    `sync_interval_minutes` INTEGER NOT NULL DEFAULT 15,
    `auto_call_enabled` INTEGER NOT NULL DEFAULT 1,
    `is_active` INTEGER NOT NULL DEFAULT 1,
    `last_sync_at` DATETIME NULL,
    `next_sync_at` DATETIME NULL,
    `last_status` VARCHAR(20) NOT NULL DEFAULT 'idle',
    `last_error` TEXT NOT NULL DEFAULT '',
    `last_fetched_count` INTEGER NOT NULL DEFAULT 0,
    `last_created_count` INTEGER NOT NULL DEFAULT 0,
    `created_by` INTEGER NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS `idx_crm_connectors_dept` ON `crm_connectors` (`department_id`, `is_active`);
CREATE INDEX IF NOT EXISTS `idx_crm_connectors_due` ON `crm_connectors` (`is_active`, `next_sync_at`);

CREATE TABLE IF NOT EXISTS `crm_sync_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `connector_id` INTEGER NULL,
    `department_id` INTEGER NULL,
    `direction` VARCHAR(16) NOT NULL DEFAULT 'pull',
    `trigger_type` VARCHAR(20) NOT NULL DEFAULT 'manual',
    `status` VARCHAR(20) NOT NULL DEFAULT 'ok',
    `fetched_count` INTEGER NOT NULL DEFAULT 0,
    `created_count` INTEGER NOT NULL DEFAULT 0,
    `deduplicated_count` INTEGER NOT NULL DEFAULT 0,
    `failed_count` INTEGER NOT NULL DEFAULT 0,
    `message` TEXT NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL,
    FOREIGN KEY (`connector_id`) REFERENCES `crm_connectors`(`id`) ON DELETE SET NULL,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS `idx_crm_sync_logs_created` ON `crm_sync_logs` (`created_at`);
CREATE INDEX IF NOT EXISTS `idx_crm_sync_logs_dept` ON `crm_sync_logs` (`department_id`, `created_at`);
