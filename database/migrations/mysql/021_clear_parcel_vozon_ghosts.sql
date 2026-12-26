-- Remove orphan Vozon-synced ghost leads/calls from Parcel while preserving CRM, manual, and CSV leads,
-- and advance parcel_reset_after_utc to migration execution time so pre-cleanup Vozon calls are not re-imported.
REPLACE INTO `system_settings` (`setting_key`, `setting_value`, `is_encrypted`, `updated_by`, `updated_at`)
SELECT 'parcel_reset_after_utc', DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s'), 0, NULL, DATE_FORMAT(UTC_TIMESTAMP(), '%Y-%m-%d %H:%i:%s')
FROM `departments` d
WHERE d.`name` = 'Parcel'
  AND EXISTS (
      SELECT 1
      FROM `leads` l
      WHERE l.`department_id` = d.`id`
        AND l.`api_key_id` IS NULL
        AND (l.`external_id` IS NULL OR l.`external_id` = '')
        AND l.`ai_notes` <> 'Manual Entry'
        AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
        AND (
            l.`source` = 'Other Data'
            OR EXISTS (
                SELECT 1 FROM `lead_origins` lo
                WHERE lo.`lead_id` = l.`id` AND lo.`origin` = 'vozon'
            )
        )
        AND NOT EXISTS (
            SELECT 1 FROM `lead_origins` lo
            WHERE lo.`lead_id` = l.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
        )
  )
LIMIT 1;

DELETE FROM `call_logs`
WHERE `lead_id` IN (
    SELECT l.`id`
    FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel'
      AND l.`api_key_id` IS NULL
      AND (l.`external_id` IS NULL OR l.`external_id` = '')
      AND l.`ai_notes` <> 'Manual Entry'
      AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
      AND (
          l.`source` = 'Other Data'
          OR EXISTS (
              SELECT 1 FROM `lead_origins` lo
              WHERE lo.`lead_id` = l.`id` AND lo.`origin` = 'vozon'
          )
      )
      AND NOT EXISTS (
          SELECT 1 FROM `lead_origins` lo
          WHERE lo.`lead_id` = l.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
      )
);

DELETE FROM `calls`
WHERE `lead_id` IN (
    SELECT l.`id`
    FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel'
      AND l.`api_key_id` IS NULL
      AND (l.`external_id` IS NULL OR l.`external_id` = '')
      AND l.`ai_notes` <> 'Manual Entry'
      AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
      AND (
          l.`source` = 'Other Data'
          OR EXISTS (
              SELECT 1 FROM `lead_origins` lo
              WHERE lo.`lead_id` = l.`id` AND lo.`origin` = 'vozon'
          )
      )
      AND NOT EXISTS (
          SELECT 1 FROM `lead_origins` lo
          WHERE lo.`lead_id` = l.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
      )
) OR (
    `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
    AND `lead_id` IS NULL
);

DELETE FROM `outbound_call_jobs`
WHERE `lead_id` IN (
    SELECT l.`id`
    FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel'
      AND l.`api_key_id` IS NULL
      AND (l.`external_id` IS NULL OR l.`external_id` = '')
      AND l.`ai_notes` <> 'Manual Entry'
      AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
      AND (
          l.`source` = 'Other Data'
          OR EXISTS (
              SELECT 1 FROM `lead_origins` lo
              WHERE lo.`lead_id` = l.`id` AND lo.`origin` = 'vozon'
          )
      )
      AND NOT EXISTS (
          SELECT 1 FROM `lead_origins` lo
          WHERE lo.`lead_id` = l.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
      )
);

DELETE FROM `campaign_contacts`
WHERE `lead_id` IN (
    SELECT l.`id`
    FROM `leads` l
    INNER JOIN `departments` d ON d.`id` = l.`department_id`
    WHERE d.`name` = 'Parcel'
      AND l.`api_key_id` IS NULL
      AND (l.`external_id` IS NULL OR l.`external_id` = '')
      AND l.`ai_notes` <> 'Manual Entry'
      AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
      AND (
          l.`source` = 'Other Data'
          OR EXISTS (
              SELECT 1 FROM `lead_origins` lo
              WHERE lo.`lead_id` = l.`id` AND lo.`origin` = 'vozon'
          )
      )
      AND NOT EXISTS (
          SELECT 1 FROM `lead_origins` lo
          WHERE lo.`lead_id` = l.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
      )
);

DELETE FROM `lead_origins`
WHERE `origin` = 'vozon'
  AND `lead_id` IN (
      SELECT l.`id`
      FROM `leads` l
      INNER JOIN `departments` d ON d.`id` = l.`department_id`
      WHERE d.`name` = 'Parcel'
        AND l.`api_key_id` IS NULL
        AND (l.`external_id` IS NULL OR l.`external_id` = '')
        AND l.`ai_notes` <> 'Manual Entry'
        AND l.`ai_notes` NOT LIKE 'Ingested via CSV%'
  );

DELETE FROM `leads`
WHERE `department_id` = (SELECT `id` FROM `departments` WHERE `name` = 'Parcel' LIMIT 1)
  AND `api_key_id` IS NULL
  AND (`external_id` IS NULL OR `external_id` = '')
  AND `ai_notes` <> 'Manual Entry'
  AND `ai_notes` NOT LIKE 'Ingested via CSV%'
  AND (
      `source` = 'Other Data'
      OR EXISTS (
          SELECT 1 FROM `lead_origins` lo
          WHERE lo.`lead_id` = `leads`.`id` AND lo.`origin` = 'vozon'
      )
  )
  AND NOT EXISTS (
      SELECT 1 FROM `lead_origins` lo
      WHERE lo.`lead_id` = `leads`.`id` AND lo.`origin` IN ('crm', 'api', 'manual', 'csv')
  );
