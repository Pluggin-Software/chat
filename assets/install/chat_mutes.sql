CREATE TABLE `chat_mutes` (
  `chat_mutes_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` INT NOT NULL,
  `muted_by` INT NOT NULL,
  `until` DATETIME NULL,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL,
  `lifted_at` DATETIME NULL,
  PRIMARY KEY (`chat_mutes_id`),
  KEY `chat_mutes_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Moderation: a person muted from posting, site-wide';
