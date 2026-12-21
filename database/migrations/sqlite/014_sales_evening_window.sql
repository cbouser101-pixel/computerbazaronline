UPDATE `departments` SET `calling_start` = '19:00', `calling_end` = '09:00' WHERE `name` = 'Sales';
UPDATE `campaigns` SET `window_start` = '19:00', `window_end` = '09:00'
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1)
  AND `status` IN ('draft', 'scheduled', 'active', 'paused');
UPDATE `outbound_call_jobs`
SET `status` = 'cancelled', `last_error` = 'Outside Sales 7:00 PM - 9:00 AM IST intake window'
WHERE `campaign_id` IS NULL AND `status` = 'queued'
  AND `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1)
  AND EXISTS (
      SELECT 1 FROM `leads` l
      WHERE l.id = `outbound_call_jobs`.lead_id
        AND strftime('%H:%M', datetime(l.created_at, '+330 minutes')) > '09:00'
        AND strftime('%H:%M', datetime(l.created_at, '+330 minutes')) < '19:00'
  );
