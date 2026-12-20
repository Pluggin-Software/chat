CREATE TABLE `chat_typing` (
  `conversation_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `thread_id` INT NOT NULL DEFAULT 0,
  `typed_at` DATETIME NOT NULL,
  PRIMARY KEY (`conversation_id`,`user_id`),
  KEY `chat_typing_typed_at` (`typed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Who is typing where: one row per person per conversation, refreshed by the poll';
