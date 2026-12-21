-- Restore calls that never reached dialing and remove the provider's setup error from visible records.
UPDATE `campaign_contacts`
SET `status` = 'retry_wait', `last_error` = 'Waiting for Vozon call setup - retry scheduled.', `next_attempt_at` = CURRENT_TIMESTAMP
WHERE `status` IN ('failed', 'retry_wait')
  AND `last_error` LIKE '%cancelled or superseded%';

UPDATE `outbound_call_jobs`
SET `status` = 'queued', `attempts` = 0, `last_error` = '', `run_after` = CURRENT_TIMESTAMP, `locked_until` = NULL
WHERE `status` IN ('failed', 'queued')
  AND `last_error` LIKE '%cancelled or superseded%';

UPDATE `leads`
SET `ai_notes` = 'Call setup interrupted - retry available.'
WHERE `ai_notes` LIKE '%cancelled or superseded%';
