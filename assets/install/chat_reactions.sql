CREATE TABLE `chat_reactions` (
  `message_id` BIGINT UNSIGNED NOT NULL,
  `user_id` INT NOT NULL,
  `emoji` VARCHAR(32) NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`message_id`,`user_id`,`emoji`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One reaction per person, per emoji, per message';
