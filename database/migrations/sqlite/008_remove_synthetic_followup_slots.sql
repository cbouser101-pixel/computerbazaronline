UPDATE `interviews`
SET `scheduled_date` = NULL, `scheduled_time` = NULL, `updated_at` = CURRENT_TIMESTAMP
WHERE `stage` = 'Next Followup' AND `scheduled_time` = '11:00:00'
  AND `interview_notes` = '2-Day Re-engagement Follow-up queued for ' || `scheduled_date` || '.';
