CREATE TABLE `chat_reactions` (
  `message_id` BIGINT UNSIGNED NOT NULL,
  `user_id` INT NOT NULL,
  `emoji` VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL COMMENT 'binary on purpose: under utf8mb4_unicode_ci seven of the eight emoji compare equal, collapsing the key and the GROUP BY',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`message_id`,`user_id`,`emoji`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One reaction per person, per emoji, per message';
