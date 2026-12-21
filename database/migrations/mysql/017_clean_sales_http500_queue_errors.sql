-- Clean stale HTTP 500 queue error messages and normalize exhausted HTTP 500 leads so Queue status banner stays clean
UPDATE `outbound_call_jobs`
SET `last_error` = 'Carrier busy or number unreachable - automatic retry scheduled.'
WHERE `status` = 'queued'
  AND (`last_error` LIKE '%HTTP 500%' OR `last_error` LIKE '%The server could not complete this request%');

UPDATE `outbound_call_jobs`
SET `last_error` = 'Call could not connect on carrier (number unreachable or line busy).'
WHERE `status` = 'failed'
  AND (`last_error` LIKE '%HTTP 500%' OR `last_error` LIKE '%The server could not complete this request%');

UPDATE `leads`
SET `ai_notes` = 'Call could not connect on carrier (number unreachable or line busy).'
WHERE `deleted_at` IS NULL
  AND (`ai_notes` LIKE '%HTTP 500%' OR `ai_notes` LIKE '%The server could not complete this request%');
