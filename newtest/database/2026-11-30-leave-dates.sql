ALTER TABLE `leave_applications`
  ADD COLUMN IF NOT EXISTS `dates` json NULL DEFAULT NULL AFTER `end_date`;

INSERT INTO `migrations` (`migration`, `batch`) SELECT '2026_11_30_000001_add_dates_to_leave_applications', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations` WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_30_000001_add_dates_to_leave_applications');
