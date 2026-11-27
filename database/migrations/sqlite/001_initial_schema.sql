-- LeadOps Enterprise SQLite 3 Initial Schema (UTC Timestamps, Foreign Keys Enforced)

CREATE TABLE IF NOT EXISTS `schema_migrations` (
    `version` VARCHAR(100) NOT NULL PRIMARY KEY,
    `applied_at` DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS `departments` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `slug` VARCHAR(64) NOT NULL UNIQUE,
    `name` VARCHAR(100) NOT NULL UNIQUE,
    `group_key` VARCHAR(64) NOT NULL,
    `calling_start` CHAR(5) NOT NULL DEFAULT '09:00',
    `calling_end` CHAR(5) NOT NULL DEFAULT '18:00',
    `vozon_agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `auto_call_enabled` INTEGER NOT NULL DEFAULT 1,
    `enabled` INTEGER NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_departments_group` ON `departments` (`group_key`, `enabled`);

CREATE TABLE IF NOT EXISTS `users` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `username` VARCHAR(80) NOT NULL UNIQUE,
    `email` VARCHAR(150) NOT NULL UNIQUE,
    `full_name` VARCHAR(120) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `role` VARCHAR(32) NOT NULL DEFAULT 'operator',
    `department_id` INTEGER NULL REFERENCES `departments` (`id`) ON DELETE SET NULL,
    `is_active` INTEGER NOT NULL DEFAULT 1,
    `last_login_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_users_role_active` ON `users` (`role`, `is_active`);

CREATE TABLE IF NOT EXISTS `login_attempts` (
    `attempt_key` CHAR(64) NOT NULL PRIMARY KEY,
    `username` VARCHAR(80) NOT NULL DEFAULT '',
    `ip_address` VARCHAR(64) NOT NULL DEFAULT '',
    `failures` INTEGER NOT NULL DEFAULT 0,
    `locked_until` DATETIME NULL,
    `last_attempt_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_login_attempts_locked` ON `login_attempts` (`locked_until`);

CREATE TABLE IF NOT EXISTS `api_keys` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `label` VARCHAR(100) NOT NULL,
    `key_prefix` VARCHAR(16) NOT NULL,
    `key_hash` CHAR(64) NOT NULL UNIQUE,
    `department_id` INTEGER NULL REFERENCES `departments` (`id`) ON DELETE SET NULL,
    `default_source` VARCHAR(50) NOT NULL DEFAULT 'Other Data',
    `scopes_json` TEXT NOT NULL,
    `rate_limit_per_min` INTEGER NOT NULL DEFAULT 120,
    `is_active` INTEGER NOT NULL DEFAULT 1,
    `last_used_at` DATETIME NULL,
    `created_by` INTEGER NULL REFERENCES `users` (`id`) ON DELETE SET NULL,
    `created_at` DATETIME NOT NULL,
    `revoked_at` DATETIME NULL
);

CREATE TABLE IF NOT EXISTS `leads` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `department_id` INTEGER NOT NULL REFERENCES `departments` (`id`) ON DELETE RESTRICT,
    `source` VARCHAR(50) NOT NULL DEFAULT 'Other Data',
    `name` VARCHAR(120) NOT NULL,
    `phone_raw` VARCHAR(40) NOT NULL,
    `phone_e164` VARCHAR(24) NOT NULL,
    `email` VARCHAR(150) NOT NULL DEFAULT '',
    `city` VARCHAR(80) NOT NULL DEFAULT '',
    `call_status` VARCHAR(50) NOT NULL DEFAULT 'Pending Call',
    `department_stage` VARCHAR(100) NOT NULL DEFAULT 'Pending Call',
    `call_duration` INTEGER NOT NULL DEFAULT 0,
    `ai_notes` TEXT NULL,
    `interest_summary` TEXT NULL,
    `vozon_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `recording_url` TEXT NULL,
    `transcript` TEXT NULL,
    `follow_up_date` DATE NULL,
    `followup_consent` INTEGER NOT NULL DEFAULT 0,
    `do_not_call` INTEGER NOT NULL DEFAULT 0,
    `deleted_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_leads_dept_stage` ON `leads` (`department_id`, `department_stage`, `deleted_at`);
CREATE INDEX IF NOT EXISTS `idx_leads_dept_status` ON `leads` (`department_id`, `call_status`, `deleted_at`);
CREATE INDEX IF NOT EXISTS `idx_leads_phone_e164` ON `leads` (`phone_e164`);
CREATE INDEX IF NOT EXISTS `idx_leads_source_created` ON `leads` (`source`, `created_at`);
CREATE INDEX IF NOT EXISTS `idx_leads_created` ON `leads` (`created_at`);
CREATE INDEX IF NOT EXISTS `idx_leads_followup` ON `leads` (`follow_up_date`);
CREATE INDEX IF NOT EXISTS `idx_leads_vozon_call` ON `leads` (`vozon_call_id`);

CREATE TABLE IF NOT EXISTS `campaigns` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `department_id` INTEGER NOT NULL REFERENCES `departments` (`id`) ON DELETE RESTRICT,
    `name` VARCHAR(150) NOT NULL,
    `source_channel` VARCHAR(50) NOT NULL DEFAULT 'Job FB Data',
    `status` VARCHAR(32) NOT NULL DEFAULT 'draft',
    `target_audience` VARCHAR(150) NOT NULL,
    `outbound_provider` VARCHAR(50) NOT NULL DEFAULT 'vozon',
    `vozon_agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `daily_limit` INTEGER NOT NULL DEFAULT 250,
    `concurrency` INTEGER NOT NULL DEFAULT 3,
    `window_start` CHAR(5) NOT NULL DEFAULT '09:00',
    `window_end` CHAR(5) NOT NULL DEFAULT '18:00',
    `retry_attempts` INTEGER NOT NULL DEFAULT 1,
    `retry_delay_hours` INTEGER NOT NULL DEFAULT 24,
    `first_message_mode` VARCHAR(50) NOT NULL DEFAULT 'model-generated',
    `detect_voicemail` INTEGER NOT NULL DEFAULT 0,
    `total_contacts` INTEGER NOT NULL DEFAULT 0,
    `contacted_count` INTEGER NOT NULL DEFAULT 0,
    `successful_count` INTEGER NOT NULL DEFAULT 0,
    `failed_count` INTEGER NOT NULL DEFAULT 0,
    `pending_count` INTEGER NOT NULL DEFAULT 0,
    `scheduled_at` DATETIME NULL,
    `created_by` INTEGER NULL REFERENCES `users` (`id`) ON DELETE SET NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_campaigns_dept_status` ON `campaigns` (`department_id`, `status`);
CREATE INDEX IF NOT EXISTS `idx_campaigns_scheduled` ON `campaigns` (`status`, `scheduled_at`);

CREATE TABLE IF NOT EXISTS `campaign_contacts` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `campaign_id` INTEGER NOT NULL REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    `lead_id` INTEGER NOT NULL REFERENCES `leads` (`id`) ON DELETE CASCADE,
    `status` VARCHAR(32) NOT NULL DEFAULT 'pending',
    `attempts` INTEGER NOT NULL DEFAULT 0,
    `last_error` TEXT NULL,
    `next_attempt_at` DATETIME NULL,
    `last_attempt_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    UNIQUE (`campaign_id`, `lead_id`)
);
CREATE INDEX IF NOT EXISTS `idx_cc_status_next` ON `campaign_contacts` (`campaign_id`, `status`, `next_attempt_at`);

CREATE TABLE IF NOT EXISTS `calls` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `provider_call_id` VARCHAR(100) NOT NULL UNIQUE,
    `lead_id` INTEGER NULL REFERENCES `leads` (`id`) ON DELETE SET NULL,
    `department_id` INTEGER NULL REFERENCES `departments` (`id`) ON DELETE SET NULL,
    `campaign_id` INTEGER NULL REFERENCES `campaigns` (`id`) ON DELETE SET NULL,
    `agent_id` VARCHAR(100) NOT NULL DEFAULT '',
    `agent_name` VARCHAR(100) NOT NULL DEFAULT '',
    `from_number` VARCHAR(50) NOT NULL DEFAULT '',
    `to_number` VARCHAR(50) NOT NULL DEFAULT '',
    `direction` VARCHAR(20) NOT NULL DEFAULT 'outbound',
    `status` VARCHAR(50) NOT NULL DEFAULT 'queued',
    `duration_sec` INTEGER NOT NULL DEFAULT 0,
    `recording_url` TEXT NULL,
    `transcription` TEXT NULL,
    `analysis_json` TEXT NULL,
    `started_at` DATETIME NOT NULL,
    `deleted_at` DATETIME NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_calls_dept_started` ON `calls` (`department_id`, `started_at`, `deleted_at`);
CREATE INDEX IF NOT EXISTS `idx_calls_status` ON `calls` (`status`, `started_at`);
CREATE INDEX IF NOT EXISTS `idx_calls_lead` ON `calls` (`lead_id`);

CREATE TABLE IF NOT EXISTS `call_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `lead_id` INTEGER NULL REFERENCES `leads` (`id`) ON DELETE SET NULL,
    `call_id` INTEGER NULL REFERENCES `calls` (`id`) ON DELETE SET NULL,
    `provider_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `duration_sec` INTEGER NOT NULL DEFAULT 0,
    `status_assigned` VARCHAR(50) NOT NULL,
    `recording_url` TEXT NULL,
    `transcript` TEXT NULL,
    `called_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_call_logs_lead` ON `call_logs` (`lead_id`, `called_at`);

CREATE TABLE IF NOT EXISTS `interviews` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `lead_id` INTEGER NOT NULL UNIQUE REFERENCES `leads` (`id`) ON DELETE CASCADE,
    `stage` VARCHAR(50) NOT NULL DEFAULT 'Today Total',
    `scheduled_date` DATE NULL,
    `scheduled_time` TIME NULL,
    `interview_notes` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_interviews_stage_date` ON `interviews` (`stage`, `scheduled_date`);

CREATE TABLE IF NOT EXISTS `outbound_call_jobs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `lead_id` INTEGER NOT NULL REFERENCES `leads` (`id`) ON DELETE CASCADE,
    `department_id` INTEGER NOT NULL REFERENCES `departments` (`id`) ON DELETE CASCADE,
    `campaign_id` INTEGER NULL REFERENCES `campaigns` (`id`) ON DELETE CASCADE,
    `idempotency_key` VARCHAR(120) NOT NULL UNIQUE,
    `trigger_type` VARCHAR(32) NOT NULL DEFAULT 'auto_new_lead',
    `status` VARCHAR(32) NOT NULL DEFAULT 'queued',
    `attempts` INTEGER NOT NULL DEFAULT 0,
    `max_attempts` INTEGER NOT NULL DEFAULT 1,
    `run_after` DATETIME NOT NULL,
    `locked_until` DATETIME NULL,
    `worker_id` VARCHAR(64) NOT NULL DEFAULT '',
    `provider_call_id` VARCHAR(100) NOT NULL DEFAULT '',
    `last_error` TEXT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_jobs_dispatch` ON `outbound_call_jobs` (`status`, `run_after`, `locked_until`);
CREATE INDEX IF NOT EXISTS `idx_jobs_campaign` ON `outbound_call_jobs` (`campaign_id`, `status`);

CREATE TABLE IF NOT EXISTS `webhook_events` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `provider` VARCHAR(40) NOT NULL,
    `external_event_id` VARCHAR(120) NOT NULL,
    `event_type` VARCHAR(64) NOT NULL DEFAULT '',
    `payload_hash` CHAR(64) NOT NULL,
    `status` VARCHAR(32) NOT NULL DEFAULT 'processed',
    `error_message` TEXT NULL,
    `received_at` DATETIME NOT NULL,
    `processed_at` DATETIME NULL,
    UNIQUE (`provider`, `external_event_id`)
);
CREATE INDEX IF NOT EXISTS `idx_webhook_received` ON `webhook_events` (`received_at`);

CREATE TABLE IF NOT EXISTS `audit_logs` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `user_id` INTEGER NULL REFERENCES `users` (`id`) ON DELETE SET NULL,
    `username` VARCHAR(80) NOT NULL DEFAULT 'system',
    `action` VARCHAR(80) NOT NULL,
    `entity_type` VARCHAR(50) NOT NULL DEFAULT '',
    `entity_id` VARCHAR(64) NOT NULL DEFAULT '',
    `metadata_json` TEXT NULL,
    `ip_address` VARCHAR(64) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_audit_created` ON `audit_logs` (`created_at`);
CREATE INDEX IF NOT EXISTS `idx_audit_entity` ON `audit_logs` (`entity_type`, `entity_id`);
CREATE INDEX IF NOT EXISTS `idx_audit_action` ON `audit_logs` (`action`);

CREATE TABLE IF NOT EXISTS `system_settings` (
    `setting_key` VARCHAR(100) NOT NULL PRIMARY KEY,
    `setting_value` TEXT NOT NULL,
    `is_encrypted` INTEGER NOT NULL DEFAULT 0,
    `updated_by` INTEGER NULL REFERENCES `users` (`id`) ON DELETE SET NULL,
    `updated_at` DATETIME NOT NULL
);

CREATE TABLE IF NOT EXISTS `rate_limit_buckets` (
    `bucket_key` CHAR(64) NOT NULL PRIMARY KEY,
    `hit_count` INTEGER NOT NULL DEFAULT 0,
    `window_expires_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_rate_bucket_exp` ON `rate_limit_buckets` (`window_expires_at`);
