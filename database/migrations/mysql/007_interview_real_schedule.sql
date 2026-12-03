UPDATE `interviews`
SET `stage` = 'Pending Scheduling', `scheduled_date` = NULL, `scheduled_time` = NULL
WHERE `stage` = 'Today Total' AND `scheduled_time` = '11:00:00' AND `updated_at` = `created_at`
AND `interview_notes` IN (
    'Candidate expressed interview interest and was routed to HR Interview.',
    'Sent to HR Interview from HR Calling.',
    'Marked Interview Interested from HR Calling.',
    'Created from HR Interview department workflow.',
    'Moved to HR Interview from HR Calling'
);
