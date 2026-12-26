-- Remove historical Vozon calls attached to newer Parcel leads whose started_at predates the lead creation (or reset cutoff),
-- and reset affected leads back to Pending Call so brand-new Hold / On the Way orders start with 0 calls.
DELETE FROM `call_logs`
WHERE `call_id` IN (
    SELECT c.`id`
    FROM `calls` c
    INNER JOIN `leads` l ON l.`id` = c.`lead_id`
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel'
      AND c.`started_at` < DATE_SUB(l.`created_at`, INTERVAL 60 SECOND)
);

DELETE FROM `calls`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND (
      `lead_id` IS NULL
      OR EXISTS (
          SELECT 1
          FROM `leads` l
          WHERE l.`id` = `calls`.`lead_id`
            AND l.`department_id` = `calls`.`department_id`
            AND `calls`.`started_at` < DATE_SUB(l.`created_at`, INTERVAL 60 SECOND)
      )
  );

UPDATE `leads`
SET `vozon_call_id` = '',
    `call_status` = 'Pending Call',
    `call_duration` = 0,
    `recording_url` = NULL,
    `transcript` = NULL,
    `ai_notes` = 'Ingested into LeadOps',
    `interest_summary` = NULL,
    `updated_at` = `created_at`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND `vozon_call_id` IS NOT NULL
  AND `vozon_call_id` <> ''
  AND `department_stage` IN ('On the Way', 'Hold', 'Pending Call')
  AND NOT EXISTS (
      SELECT 1 FROM `calls` c
      WHERE c.`provider_call_id` = `leads`.`vozon_call_id`
        AND c.`deleted_at` IS NULL
  );
