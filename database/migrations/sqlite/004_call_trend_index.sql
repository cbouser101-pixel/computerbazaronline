CREATE INDEX IF NOT EXISTS `idx_calls_trend_started` ON `calls` (`started_at`, `direction`, `deleted_at`);
