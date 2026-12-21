-- Clean up stale concurrency-wait queue noise, cancel duplicate automatic calls on already-answered contacts,
-- and queue unclassified answered Sales/Payment calls for clean AI classification.
UPDATE `outbound_call_jobs`
SET `last_error` = ''
WHERE `status` = 'queued'
  AND (`last_error` LIKE 'Waiting for active call%' OR `last_error` LIKE 'Waiting for workspace%');

UPDATE `outbound_call_jobs`
SET `status` = 'cancelled',
    `last_error` = 'Skipped duplicate automatic call on already-called contact'
WHERE `status` = 'queued'
  AND `campaign_id` IS NULL
  AND (
      EXISTS (
          SELECT 1 FROM `calls` c_ans
          WHERE c_ans.`lead_id` = `outbound_call_jobs`.`lead_id`
            AND c_ans.`deleted_at` IS NULL
            AND c_ans.`duration_sec` > 0
            AND LOWER(c_ans.`status`) IN ('completed', 'ended', 'user-ended', 'agent-ended', 'success')
      )
      OR (
          SELECT COUNT(*) FROM `calls` c_cnt
          WHERE c_cnt.`lead_id` = `outbound_call_jobs`.`lead_id`
            AND c_cnt.`deleted_at` IS NULL
      ) >= 3
  );

UPDATE `calls`
SET `ai_analysis_status` = 'pending',
    `ai_analysis_locked_until` = NULL,
    `ai_analysis_error` = NULL
WHERE `deleted_at` IS NULL
  AND `transcription` IS NOT NULL
  AND TRIM(`transcription`) <> ''
  AND LOWER(`status`) IN ('completed', 'ended', 'user-ended', 'agent-ended', 'success')
  AND `lead_id` IN (
      SELECT l.`id` FROM `leads` l
      INNER JOIN `departments` d ON d.`id` = l.`department_id`
      WHERE l.`deleted_at` IS NULL
        AND d.`name` IN ('Sales', 'Field Payment', 'Final Customer Sales', 'B2B Order')
        AND l.`department_stage` IN ('Sales Customer', 'Failed Payment', 'Call Received', 'Pending Call')
  );
