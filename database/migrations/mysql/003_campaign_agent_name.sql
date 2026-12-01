ALTER TABLE `campaigns`
    ADD COLUMN `vozon_agent_name` VARCHAR(120) NOT NULL DEFAULT '' AFTER `vozon_agent_id`;
