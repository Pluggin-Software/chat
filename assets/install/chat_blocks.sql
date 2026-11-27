CREATE TABLE `chat_blocks` (
  `user_id` INT NOT NULL,
  `blocked_user_id` INT NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`user_id`,`blocked_user_id`),
  KEY `chat_blocks_blocked` (`blocked_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One person refusing DMs from another';
