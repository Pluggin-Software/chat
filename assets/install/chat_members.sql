CREATE TABLE `chat_members` (
  `chat_members_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `role` ENUM('member','admin') NOT NULL DEFAULT 'member',
  `last_read_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `muted` TINYINT NOT NULL DEFAULT 0,
  `hidden` TINYINT NOT NULL DEFAULT 0 COMMENT '1 = left the room: kept off my list, my read position, mute and role kept',
  `removed_at` DATETIME NULL,
  `joined_at` DATETIME NOT NULL,
  PRIMARY KEY (`chat_members_id`),
  UNIQUE KEY `chat_members_conversation_user` (`conversation_id`,`user_id`),
  KEY `chat_members_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Who belongs to a conversation, and where they last read to';
