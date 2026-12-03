ALTER TABLE `calls` ADD COLUMN `ai_analysis_status` VARCHAR(16) NOT NULL DEFAULT 'pending';
ALTER TABLE `calls` ADD COLUMN `ai_analysis_hash` CHAR(64) NULL;
ALTER TABLE `calls` ADD COLUMN `ai_analysis_attempts` INTEGER NOT NULL DEFAULT 0;
ALTER TABLE `calls` ADD COLUMN `ai_analysis_locked_until` DATETIME NULL;
ALTER TABLE `calls` ADD COLUMN `ai_analysis_error` VARCHAR(255) NULL;
CREATE INDEX IF NOT EXISTS `idx_calls_ai_analysis` ON `calls` (`ai_analysis_status`, `ai_analysis_locked_until`, `deleted_at`);
