CREATE TABLE IF NOT EXISTS `whatsapp_workflows` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `department_id` INTEGER NOT NULL,
    `lead_type_filter` VARCHAR(60) NOT NULL DEFAULT '',
    `name` VARCHAR(120) NOT NULL,
    `webhook_url` TEXT NOT NULL,
    `http_method` VARCHAR(10) NOT NULL DEFAULT 'POST',
    `auth_type` VARCHAR(20) NOT NULL DEFAULT 'none',
    `auth_header_name` VARCHAR(80) NOT NULL DEFAULT 'Authorization',
    `auth_secret_encrypted` TEXT NOT NULL DEFAULT '',
    `template_name` VARCHAR(120) NOT NULL,
    `template_language` VARCHAR(20) NOT NULL DEFAULT 'en',
    `is_active` INTEGER NOT NULL DEFAULT 1,
    `sent_count` INTEGER NOT NULL DEFAULT 0,
    `last_triggered_at` DATETIME NULL,
    `last_status` VARCHAR(20) NOT NULL DEFAULT 'idle',
    `last_error` TEXT NOT NULL DEFAULT '',
    `created_by` INTEGER NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    FOREIGN KEY (`department_id`) REFERENCES `departments`(`id`) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS `idx_wa_workflows_dept` ON `whatsapp_workflows` (`department_id`, `is_active`);

CREATE TABLE IF NOT EXISTS `whatsapp_dispatch_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `workflow_id` INTEGER NOT NULL,
    `lead_id` INTEGER NULL,
    `department_id` INTEGER NULL,
    `phone_e164` VARCHAR(32) NOT NULL DEFAULT '',
    `template_name` VARCHAR(120) NOT NULL DEFAULT '',
    `status` VARCHAR(20) NOT NULL DEFAULT 'sent',
    `http_code` INTEGER NOT NULL DEFAULT 0,
    `response_body` TEXT NOT NULL DEFAULT '',
    `error_message` TEXT NOT NULL DEFAULT '',
    `is_test` INTEGER NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL,
    FOREIGN KEY (`workflow_id`) REFERENCES `whatsapp_workflows`(`id`) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS `idx_wa_logs_workflow_lead` ON `whatsapp_dispatch_logs` (`workflow_id`, `lead_id`, `is_test`);
CREATE INDEX IF NOT EXISTS `idx_wa_logs_created` ON `whatsapp_dispatch_logs` (`created_at`);
