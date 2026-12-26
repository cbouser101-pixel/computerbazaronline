-- Clear historical Parcel data created before 2026-12-26 00:00:00 IST (2026-12-25 18:30:00 UTC) so Parcel starts clean from today.
REPLACE INTO `system_settings` (`setting_key`, `setting_value`, `is_encrypted`, `updated_by`, `updated_at`)
SELECT 'parcel_reset_after_utc', '2026-12-25 18:30:00', 0, NULL, DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')
FROM `departments` d
WHERE d.`name` = 'Parcel'
  AND (
      EXISTS (SELECT 1 FROM `leads` l WHERE l.`department_id` = d.`id` AND l.`created_at` < '2026-12-25 18:30:00')
      OR EXISTS (SELECT 1 FROM `calls` c WHERE c.`department_id` = d.`id` AND c.`started_at` < '2026-12-25 18:30:00')
      OR EXISTS (SELECT 1 FROM `outbound_call_jobs` j WHERE j.`department_id` = d.`id` AND j.`created_at` < '2026-12-25 18:30:00')
  )
LIMIT 1;

DELETE FROM `call_logs`
WHERE `lead_id` IN (
    SELECT l.`id` FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel' AND l.`created_at` < '2026-12-25 18:30:00'
) OR `call_id` IN (
    SELECT c.`id` FROM `calls` c
    INNER JOIN `departments` d ON d.`id` = c.`department_id`
    WHERE d.`name` = 'Parcel' AND c.`started_at` < '2026-12-25 18:30:00'
);

DELETE FROM `calls`
WHERE (
    `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
    AND `started_at` < '2026-12-25 18:30:00'
) OR `lead_id` IN (
    SELECT l.`id` FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel' AND l.`created_at` < '2026-12-25 18:30:00'
);

DELETE FROM `outbound_call_jobs`
WHERE (
    `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
    AND `created_at` < '2026-12-25 18:30:00'
) OR `lead_id` IN (
    SELECT l.`id` FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel' AND l.`created_at` < '2026-12-25 18:30:00'
);

DELETE FROM `campaign_contacts`
WHERE `campaign_id` IN (
    SELECT cp.`id` FROM `campaigns` cp
    INNER JOIN `departments` d ON d.`id` = cp.`department_id`
    WHERE d.`name` = 'Parcel' AND cp.`created_at` < '2026-12-25 18:30:00'
) OR `lead_id` IN (
    SELECT l.`id` FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel' AND l.`created_at` < '2026-12-25 18:30:00'
);

DELETE FROM `campaigns`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND `created_at` < '2026-12-25 18:30:00';

DELETE FROM `lead_origins`
WHERE `lead_id` IN (
    SELECT l.`id` FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel' AND l.`created_at` < '2026-12-25 18:30:00'
);

DELETE FROM `leads`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND `created_at` < '2026-12-25 18:30:00';

DELETE FROM `crm_sync_logs`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND `created_at` < '2026-12-25 18:30:00';
