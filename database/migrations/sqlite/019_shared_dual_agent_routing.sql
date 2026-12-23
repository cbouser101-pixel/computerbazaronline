-- Align HR Interview to share AI HR CALLING and Failed Payment to share Sales when using 1-number per group
UPDATE `departments`
SET `vozon_agent_id` = '6b1645246e45a13723a27a7a'
WHERE `name` = 'HR Interview'
  AND (`vozon_agent_id` IS NULL OR `vozon_agent_id` = '' OR `vozon_agent_id` = '6b1640bd6e45a13723a12203');

UPDATE `departments`
SET `vozon_agent_id` = '6aae378fec07f05a0f7b435c'
WHERE `name` = 'Field Payment'
  AND (`vozon_agent_id` IS NULL OR `vozon_agent_id` = '' OR `vozon_agent_id` = '6b2a43e5d0836edbb504fe92');
