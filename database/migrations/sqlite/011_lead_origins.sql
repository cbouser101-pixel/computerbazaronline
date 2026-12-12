CREATE TABLE IF NOT EXISTS `lead_origins` (
    `id` INTEGER PRIMARY KEY AUTOINCREMENT,
    `lead_id` INTEGER NOT NULL,
    `origin` VARCHAR(20) NOT NULL,
    `origin_key` VARCHAR(220) NOT NULL UNIQUE,
    `connector_id` INTEGER NULL,
    `external_id` VARCHAR(150) NULL,
    `created_at` DATETIME NOT NULL,
    FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS `idx_lead_origins_lead` ON `lead_origins` (`lead_id`, `origin`);

INSERT INTO `lead_origins` (`lead_id`, `origin`, `origin_key`, `external_id`, `created_at`)
SELECT l.id,
       CASE WHEN l.api_key_id IS NOT NULL OR (l.external_id IS NOT NULL AND l.external_id <> '') THEN 'crm'
            WHEN l.ai_notes = 'Manual Entry' THEN 'manual'
            WHEN l.ai_notes LIKE 'Ingested via CSV%' THEN 'csv'
            ELSE 'vozon' END,
       'legacy:' || l.id, l.external_id, l.created_at
FROM `leads` l;
