ALTER TABLE `leads` DROP INDEX `uq_leads_api_external`, ADD UNIQUE KEY `uq_leads_api_external` (`api_key_id`, `department_id`, `external_id`);
