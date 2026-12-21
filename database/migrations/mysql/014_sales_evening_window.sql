UPDATE `departments` SET `calling_start` = '19:00', `calling_end` = '09:00' WHERE `name` = 'Sales';
UPDATE `campaigns` SET `window_start` = '19:00', `window_end` = '09:00'
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Sales' LIMIT 1)
  AND `status` IN ('draft', 'scheduled', 'active', 'paused');
UPDATE `outbound_call_jobs` j
INNER JOIN `leads` l ON l.id = j.lead_id
INNER JOIN `departments` d ON d.id = j.department_id
SET j.status = 'cancelled', j.last_error = 'Outside Sales 7:00 PM - 9:00 AM IST intake window'
WHERE d.name = 'Sales' AND j.campaign_id IS NULL AND j.status = 'queued'
  AND DATE_FORMAT(DATE_ADD(l.created_at, INTERVAL 330 MINUTE), '%H:%i') > '09:00'
  AND DATE_FORMAT(DATE_ADD(l.created_at, INTERVAL 330 MINUTE), '%H:%i') < '19:00';
