ALTER TABLE `leads`
    ADD COLUMN `api_key_id` INT UNSIGNED NULL,
    ADD COLUMN `external_id` VARCHAR(150) NULL,
    ADD COLUMN `custom_fields_json` TEXT NULL,
    ADD UNIQUE KEY `uq_leads_api_external` (`api_key_id`, `external_id`);

CREATE TABLE IF NOT EXISTS `crm_webhook_outbox` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `event_key` VARCHAR(191) NOT NULL UNIQUE,
    `payload_json` TEXT NOT NULL,
    `status` VARCHAR(20) NOT NULL DEFAULT 'pending',
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    `run_after` DATETIME NOT NULL,
    `locked_until` DATETIME NULL,
    `last_error` TEXT NOT NULL,
    `created_at` DATETIME NOT NULL,
    `updated_at` DATETIME NOT NULL,
    INDEX `idx_crm_webhook_due` (`status`, `run_after`, `locked_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
