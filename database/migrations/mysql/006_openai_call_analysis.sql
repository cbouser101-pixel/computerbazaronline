ALTER TABLE `calls`
    ADD COLUMN `ai_analysis_status` VARCHAR(16) NOT NULL DEFAULT 'pending',
    ADD COLUMN `ai_analysis_hash` CHAR(64) NULL,
    ADD COLUMN `ai_analysis_attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    ADD COLUMN `ai_analysis_locked_until` DATETIME NULL,
    ADD COLUMN `ai_analysis_error` VARCHAR(255) NULL;
CREATE INDEX `idx_calls_ai_analysis` ON `calls` (`ai_analysis_status`, `ai_analysis_locked_until`, `deleted_at`);
