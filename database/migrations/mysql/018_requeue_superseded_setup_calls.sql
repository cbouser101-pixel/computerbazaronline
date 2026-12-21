-- Requeue calls cancelled/superseded during concurrent call setup so leads dial cleanly 1-by-1 without failing
UPDATE `outbound_call_jobs`
SET `status` = 'queued',
    `attempts` = 0,
    `last_error` = ''
WHERE `status` IN ('failed', 'queued')
  AND `last_error` LIKE '%cancelled or superseded%';
