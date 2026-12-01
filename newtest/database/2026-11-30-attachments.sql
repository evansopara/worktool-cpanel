CREATE TABLE IF NOT EXISTS `uploads` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(36) NOT NULL,
  `user_id` bigint(20) unsigned NOT NULL,
  `name` varchar(255) NOT NULL,
  `mime` varchar(150) DEFAULT NULL,
  `size` bigint(20) unsigned NOT NULL,
  `path` varchar(255) NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uploads_uuid_unique` (`uuid`),
  KEY `uploads_user_id_index` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE `direct_messages` ADD COLUMN IF NOT EXISTS `attachments` json NULL DEFAULT NULL;
ALTER TABLE `general_channel_messages` ADD COLUMN IF NOT EXISTS `attachments` json NULL DEFAULT NULL;
ALTER TABLE `project_messages` ADD COLUMN IF NOT EXISTS `attachments` json NULL DEFAULT NULL;
ALTER TABLE `sops` ADD COLUMN IF NOT EXISTS `attachments` json NULL DEFAULT NULL;

INSERT INTO `migrations` (`migration`, `batch`) SELECT '2026_11_30_000002_add_uploads_and_attachments', COALESCE(MAX(`batch`), 0) + 1 FROM `migrations` WHERE NOT EXISTS (SELECT 1 FROM `migrations` WHERE `migration` = '2026_11_30_000002_add_uploads_and_attachments');
