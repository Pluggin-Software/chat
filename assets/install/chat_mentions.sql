CREATE TABLE `chat_mentions` (
  `message_id` BIGINT UNSIGNED NOT NULL,
  `user_id` INT NOT NULL,
  PRIMARY KEY (`message_id`,`user_id`),
  KEY `chat_mentions_user` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Who a message @mentions';
