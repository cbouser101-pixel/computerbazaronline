ALTER TABLE `departments` ADD COLUMN `auto_retry_attempts` INTEGER NOT NULL DEFAULT 1;
ALTER TABLE `departments` ADD COLUMN `auto_retry_delay_minutes` INTEGER NOT NULL DEFAULT 60;
