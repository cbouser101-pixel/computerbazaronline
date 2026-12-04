CREATE INDEX IF NOT EXISTS `idx_calls_deleted_agent_dept_started` ON `calls` (`deleted_at`, `agent_id`, `department_id`, `started_at`, `id`);
CREATE INDEX IF NOT EXISTS `idx_calls_deleted_lead_started` ON `calls` (`deleted_at`, `lead_id`, `started_at`, `id`);
CREATE INDEX IF NOT EXISTS `idx_calls_deleted_started` ON `calls` (`deleted_at`, `started_at`, `id`);
CREATE INDEX IF NOT EXISTS `idx_interviews_lead_updated` ON `interviews` (`lead_id`, `updated_at`, `id`);
CREATE INDEX IF NOT EXISTS `idx_leads_deleted_dept_source_created` ON `leads` (`deleted_at`, `department_id`, `source`, `created_at`);
