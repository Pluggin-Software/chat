CREATE TABLE `chat_tokens` (
  `message_id` BIGINT UNSIGNED NOT NULL,
  `conversation_id` INT NOT NULL,
  `token` BINARY(16) NOT NULL COMMENT 'one search token (a word, lower-cased, hashed) opened from the sealed body at write time',
  PRIMARY KEY (`token`,`conversation_id`,`message_id`),
  KEY `chat_tokens_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Whole-word search over sealed message bodies';
