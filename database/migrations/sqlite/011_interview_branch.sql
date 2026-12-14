-- Add branch column to interviews for branch-wise filtering (Azad Nagar, Sabzi Mandi)

ALTER TABLE `interviews` ADD COLUMN `branch` VARCHAR(100) NOT NULL DEFAULT '';
CREATE INDEX IF NOT EXISTS `idx_interviews_branch` ON `interviews` (`branch`);
