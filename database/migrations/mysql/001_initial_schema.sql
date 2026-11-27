-- LeadOps Enterprise MySQL 8 / MariaDB 10.6+ Initial Schema (UTC Timestamps)

CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(100) NOT NULL PRIMARY KEY,
    `applied_at` DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `departments` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `slug` VARCHAR(64) NOT NULL UNIQUE,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `group_key` VARCHAR(64) NOT NULL,
    `calling_start` CHAR(5) NOT NULL DEFAULT '09:00',
    `calling_end` CHAR(5) NOT NULL DEFAULT '18:00',
    `vozon_agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `auto_call_enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    INDEX `idx_departments_group` (`group_key`, `enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(80) NOT NULL UNIQUE,
    `email` VARCHAR(150) NOT NULL UNIQUE,
    `full_name` VARCHAR(120) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(32) NOT NULL DEFAULT 'operator',
    `department_id` INT UNSIGNED NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_users_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
    INDEX `idx_users_role_active` (`role`, `is_active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `attempt_key` CHAR(64) NOT NULL PRIMARY KEY,
    `username` VARCHAR(80) NOT NULL DEFAULT '',
    `ip_address` VARCHAR(64) NOT NULL DEFAULT '',
    `failures` INT UNSIGNED NOT NULL DEFAULT 0,
    `locked_until` DATETIME NULL,
    `last_attempt_at` DATETIME NOT NULL,
    INDEX `idx_login_attempts_locked` (`locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `api_keys` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `label` VARCHAR(100) NOT NULL,
    `key_prefix` VARCHAR(16) NOT NULL,
    `key_hash` CHAR(64) NOT NULL UNIQUE,
    `department_id` INT UNSIGNED NULL,
    `default_source` VARCHAR(50) NOT NULL DEFAULT 'Other Data',
    `scopes_json` TEXT NOT NULL,
    `rate_limit_per_min` INT UNSIGNED NOT NULL DEFAULT 120,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `last_used_at` DATETIME NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL,
    CONSTRAINT `fk_api_keys_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_api_keys_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `leads` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `department_id` INT UNSIGNED NOT NULL,
    `source` VARCHAR(50) NOT NULL DEFAULT 'Other Data',
    `name` VARCHAR(120) NOT NULL,
    `phone_raw` VARCHAR(40) NOT NULL,
    `phone_e164` VARCHAR(24) NOT NULL,
    `email` VARCHAR(150) NOT NULL DEFAULT '',
    `city` VARCHAR(80) NOT NULL DEFAULT '',
    `call_status` VARCHAR(50) NOT NULL DEFAULT 'Pending Call',
    `department_stage` VARCHAR(100) NOT NULL DEFAULT 'Pending Call',
    `call_duration` INT UNSIGNED NOT NULL DEFAULT 0,
    `ai_notes` TEXT NULL,
    `interest_summary` TEXT NULL,
    `vozon_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `recording_url` TEXT NULL,
    `transcript` MEDIUMTEXT NULL,
    `follow_up_date` DATE NULL,
    `followup_consent` TINYINT(1) NOT NULL DEFAULT 0,
    `do_not_call` TINYINT(1) NOT NULL DEFAULT 0,
    `deleted_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_leads_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE RESTRICT,
    INDEX `idx_leads_dept_stage` (`department_id`, `department_stage`, `deleted_at`),
    INDEX `idx_leads_dept_status` (`department_id`, `call_status`, `deleted_at`),
    INDEX `idx_leads_phone_e164` (`phone_e164`),
    INDEX `idx_leads_source_created` (`source`, `created_at`),
    INDEX `idx_leads_created` (`created_at`),
    INDEX `idx_leads_followup` (`follow_up_date`),
    INDEX `idx_leads_vozon_call` (`vozon_call_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaigns` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `department_id` INT UNSIGNED NOT NULL,
    `name` VARCHAR(150) NOT NULL,
    `source_channel` VARCHAR(50) NOT NULL DEFAULT 'Job FB Data',
    `status` VARCHAR(32) NOT NULL DEFAULT 'draft',
    `target_audience` VARCHAR(150) NOT NULL,
    `outbound_provider` VARCHAR(50) NOT NULL DEFAULT 'vozon',
    `vozon_agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `daily_limit` INT UNSIGNED NOT NULL DEFAULT 250,
    `concurrency` INT UNSIGNED NOT NULL DEFAULT 3,
    `window_start` CHAR(5) NOT NULL DEFAULT '09:00',
    `window_end` CHAR(5) NOT NULL DEFAULT '18:00',
    `retry_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `retry_delay_hours` SMALLINT UNSIGNED NOT NULL DEFAULT 24,
    `first_message_mode` VARCHAR(50) NOT NULL DEFAULT 'model-generated',
    `detect_voicemail` TINYINT(1) NOT NULL DEFAULT 0,
    `total_contacts` INT UNSIGNED NOT NULL DEFAULT 0,
    `contacted_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `successful_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `failed_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `pending_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `scheduled_at` DATETIME NULL,
    `created_by` INT UNSIGNED NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_campaigns_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE RESTRICT,
    CONSTRAINT `fk_campaigns_user` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    INDEX `idx_campaigns_dept_status` (`department_id`, `status`),
    INDEX `idx_campaigns_scheduled` (`status`, `scheduled_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `campaign_contacts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `campaign_id` INT UNSIGNED NOT NULL,
    `lead_id` INT UNSIGNED NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `last_error` TEXT NULL,
    `next_attempt_at` DATETIME NULL,
    `last_attempt_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    UNIQUE KEY `uq_campaign_lead` (`campaign_id`, `lead_id`),
    CONSTRAINT `fk_cc_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_cc_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE CASCADE,
    INDEX `idx_cc_status_next` (`campaign_id`, `status`, `next_attempt_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `calls` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `provider_call_id` VARCHAR(100) NOT NULL UNIQUE,
    `lead_id` INT UNSIGNED NULL,
    `department_id` INT UNSIGNED NULL,
    `campaign_id` INT UNSIGNED NULL,
    `agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `agent_name` VARCHAR(100) NOT NULL DEFAULT '',
    `from_number` VARCHAR(50) NOT NULL DEFAULT '',
    `to_number` VARCHAR(50) NOT NULL DEFAULT '',
    `direction` VARCHAR(20) NOT NULL DEFAULT 'outbound',
    `status` VARCHAR(50) NOT NULL DEFAULT 'queued',
    `duration_sec` INT UNSIGNED NOT NULL DEFAULT 0,
    `recording_url` TEXT NULL,
    `transcription` MEDIUMTEXT NULL,
    `analysis_json` MEDIUMTEXT NULL,
    `started_at` DATETIME NOT NULL,
    `deleted_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_calls_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_calls_department` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_calls_campaign` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE SET NULL,
    INDEX `idx_calls_dept_started` (`department_id`, `started_at`, `deleted_at`),
    INDEX `idx_calls_status` (`status`, `started_at`),
    INDEX `idx_calls_lead` (`lead_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `call_logs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `lead_id` INT UNSIGNED NULL,
    `call_id` INT UNSIGNED NULL,
    `provider_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `duration_sec` INT UNSIGNED NOT NULL DEFAULT 0,
    `status_assigned` VARCHAR(50) NOT NULL,
    `recording_url` TEXT NULL,
    `transcript` MEDIUMTEXT NULL,
    `called_at` DATETIME NOT NULL,
    CONSTRAINT `fk_call_logs_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_call_logs_call` FOREIGN KEY (`call_id`) REFERENCES `calls` (`id`) ON DELETE SET NULL,
    INDEX `idx_call_logs_lead` (`lead_id`, `called_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `interviews` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `lead_id` INT UNSIGNED NOT NULL,
    `stage` VARCHAR(50) NOT NULL DEFAULT 'Today Total',
    `scheduled_date` DATE NULL,
    `scheduled_time` TIME NULL,
    `interview_notes` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    UNIQUE KEY `uq_interviews_lead` (`lead_id`),
    CONSTRAINT `fk_interviews_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE CASCADE,
    INDEX `idx_interviews_stage_date` (`stage`, `scheduled_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `outbound_call_jobs` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `lead_id` INT UNSIGNED NOT NULL,
    `department_id` INT UNSIGNED NOT NULL,
    `campaign_id` INT UNSIGNED NULL,
    `idempotency_key` VARCHAR(120) NOT NULL UNIQUE,
    `trigger_type` VARCHAR(32) NOT NULL DEFAULT 'auto_new_lead',
    `status` VARCHAR(32) NOT NULL DEFAULT 'queued',
    `attempts` TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `max_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `run_after` DATETIME NOT NULL,
    `locked_until` DATETIME NULL,
    `worker_id` VARCHAR(64) NOT NULL DEFAULT '',
    `provider_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `last_error` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_jobs_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_jobs_dept` FOREIGN KEY (`department_id`) REFERENCES `departments` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_jobs_camp` FOREIGN KEY (`campaign_id`) REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    INDEX `idx_jobs_dispatch` (`status`, `run_after`, `locked_until`),
    INDEX `idx_jobs_campaign` (`campaign_id`, `status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `webhook_events` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `provider` VARCHAR(40) NOT NULL,
    `external_event_id` VARCHAR(120) NOT NULL,
    `event_type` VARCHAR(64) NOT NULL DEFAULT '',
    `payload_hash` CHAR(64) NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'processed',
    `error_message` TEXT NULL,
    `received_at` DATETIME NOT NULL,
    `processed_at` DATETIME NULL,
    UNIQUE KEY `uq_webhook_provider_event` (`provider`, `external_event_id`),
    INDEX `idx_webhook_received` (`received_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `user_id` INT UNSIGNED NULL,
    `username` VARCHAR(80) NOT NULL DEFAULT 'system',
    `action` VARCHAR(80) NOT NULL,
    `entity_type` VARCHAR(50) NOT NULL DEFAULT '',
    `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
    `metadata_json` TEXT NULL,
    `ip_address` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL,
    CONSTRAINT `fk_audit_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    INDEX `idx_audit_created` (`created_at`),
    INDEX `idx_audit_entity` (`entity_type`, `entity_id`),
    INDEX `idx_audit_action` (`action`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` TEXT NOT NULL,
    `is_encrypted` TINYINT(1) NOT NULL DEFAULT 0,
    `updated_by` INT UNSIGNED NULL,
    `updated_at` DATETIME NOT NULL,
    CONSTRAINT `fk_settings_user` FOREIGN KEY (`updated_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rate_limit_buckets` (
    `bucket_key` CHAR(64) NOT NULL PRIMARY KEY,
    `hit_count` INT UNSIGNED NOT NULL DEFAULT 0,
    `window_expires_at` DATETIME NOT NULL,
    INDEX `idx_rate_bucket_exp` (`window_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
