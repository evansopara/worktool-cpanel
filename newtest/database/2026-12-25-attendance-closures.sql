-- Attendance closures: stop the daily check for public holidays, the
-- year-end closure, or until someone resumes it. Set by the Operations
-- Manager and Team Leads on the Performance page.
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS `attendance_closures` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `start_date` DATE NOT NULL,
  `end_date` DATE NULL DEFAULT NULL,
  `reason` VARCHAR(150) NOT NULL,
  `created_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `resumed_by` BIGINT UNSIGNED NULL DEFAULT NULL,
  `resumed_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at` TIMESTAMP NULL DEFAULT NULL,
  `updated_at` TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  INDEX `attendance_closures_start_date_end_date_index` (`start_date`, `end_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
