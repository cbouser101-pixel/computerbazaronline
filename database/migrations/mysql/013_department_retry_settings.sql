ALTER TABLE `departments` ADD COLUMN `auto_retry_attempts` TINYINT UNSIGNED NOT NULL DEFAULT 1 AFTER `auto_call_enabled`;
ALTER TABLE `departments` ADD COLUMN `auto_retry_delay_minutes` SMALLINT UNSIGNED NOT NULL DEFAULT 60 AFTER `auto_retry_attempts`;
