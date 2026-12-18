DROP INDEX IF EXISTS `uq_leads_api_external`;
CREATE UNIQUE INDEX `uq_leads_api_external` ON `leads` (`api_key_id`, `department_id`, `external_id`);
