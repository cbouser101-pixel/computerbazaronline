ALTER TABLE `leads` ADD COLUMN `api_key_id` INTEGER NULL;
ALTER TABLE `leads` ADD COLUMN `external_id` VARCHAR(150) NULL;
ALTER TABLE `leads` ADD COLUMN `custom_fields_json` TEXT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS `uq_leads_api_external` ON `leads` (`api_key_id`, `external_id`);

CREATE TABLE IF NOT EXISTS `crm_webhook_outbox` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `event_key` VARCHAR(191) NOT NULL UNIQUE,
    `payload_json` TEXT NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `attempts` INTEGER NOT NULL DEFAULT 0,
    `run_after` DATETIME NOT NULL,
    `locked_until` DATETIME NULL,
    `last_error` TEXT NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL
);
CREATE INDEX IF NOT EXISTS `idx_crm_webhook_due` ON `crm_webhook_outbox` (`status`, `run_after`, `locked_until`);
