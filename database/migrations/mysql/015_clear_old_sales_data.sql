-- Clear all existing historical Sales department data once so Sales restarts cleanly with 7:00 PM - 9:00 AM IST data only.
REPLACE INTO `system_settings` (`setting_key`, `setting_value`, `is_encrypted`, `updated_by`, `updated_at`)
SELECT 'sales_reset_after_utc', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'), 0, NULL, DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')
FROM `departments` d
WHERE d.`name` = 'Sales'
  AND (
      EXISTS (SELECT 1 FROM `leads` l WHERE l.`department_id` = d.`id`)
      OR EXISTS (SELECT 1 FROM `calls` c WHERE c.`department_id` = d.`id`)
      OR EXISTS (SELECT 1 FROM `outbound_call_jobs` j WHERE j.`department_id` = d.`id`)
  )
LIMIT 1;

DELETE FROM `call_logs`
WHERE `lead_id` IN (SELECT l.`id` FROM `leads` l INNER JOIN `departments` d ON d.`id` = l.`department_id` WHERE d.`name` = 'Sales')
   OR `call_id` IN (SELECT c.`id` FROM `calls` c INNER JOIN `departments` d ON d.`id` = c.`department_id` WHERE d.`name` = 'Sales');

DELETE FROM `calls`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1)
   OR `lead_id` IN (SELECT l.`id` FROM `leads` l INNER JOIN `departments` d ON d.`id` = l.`department_id` WHERE d.`name` = 'Sales');

DELETE FROM `outbound_call_jobs`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1);

DELETE FROM `campaign_contacts`
WHERE `campaign_id` IN (SELECT cp.`id` FROM `campaigns` cp INNER JOIN `departments` d ON d.`id` = cp.`department_id` WHERE d.`name` = 'Sales')
   OR `lead_id` IN (SELECT l.`id` FROM `leads` l INNER JOIN `departments` d ON d.`id` = l.`department_id` WHERE d.`name` = 'Sales');

DELETE FROM `campaigns`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1);

DELETE FROM `lead_origins`
WHERE `lead_id` IN (SELECT l.`id` FROM `leads` l INNER JOIN `departments` d ON d.`id` = l.`department_id` WHERE d.`name` = 'Sales');

DELETE FROM `interviews`
WHERE `lead_id` IN (SELECT l.`id` FROM `leads` l INNER JOIN `departments` d ON d.`id` = l.`department_id` WHERE d.`name` = 'Sales');

DELETE FROM `leads`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1);

DELETE FROM `crm_sync_logs`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1);
