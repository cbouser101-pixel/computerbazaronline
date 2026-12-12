CREATE TABLE IF NOT EXISTS `lead_origins` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `lead_id` INT UNSIGNED NOT NULL,
    `origin` VARCHAR(20) NOT NULL,
    `origin_key` VARCHAR(220) NOT NULL,
    `connector_id` BIGINT UNSIGNED NULL,
    `external_id` VARCHAR(150) NULL,
    `created_at` DATETIME NOT NULL,
    UNIQUE KEY `uq_lead_origins_key` (`origin_key`),
    INDEX `idx_lead_origins_lead` (`lead_id`, `origin`),
    CONSTRAINT `fk_lead_origins_lead` FOREIGN KEY (`lead_id`) REFERENCES `leads` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `lead_origins` (`lead_id`, `origin`, `origin_key`, `external_id`, `created_at`)
SELECT l.id,
       CASE WHEN l.api_key_id IS NOT NULL OR (l.external_id IS NOT NULL AND l.external_id <> '') THEN 'crm'
            WHEN l.ai_notes = 'Manual Entry' THEN 'manual'
            WHEN l.ai_notes LIKE 'Ingested via CSV%' THEN 'csv'
            ELSE 'vozon' END,
       CONCAT('legacy:', l.id), l.external_id, l.created_at
FROM `leads` l;
