CREATE TABLE `chat_messages` (
  `chat_messages_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `conversation_id` INT NOT NULL,
  `parent_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `user_id` INT NOT NULL,
  `body` MEDIUMTEXT NOT NULL COMMENT 'sealed with the server secrets.key (estuaries\\Secrets); see config.php sealed',
  `edited_at` DATETIME NULL,
  `deleted_at` DATETIME NULL,
  `reply_count` INT NOT NULL DEFAULT 0,
  `last_reply_at` DATETIME NULL,
  `reaction_counts` TEXT NULL,
  `created_at` DATETIME NOT NULL,
  `changed_at` DATETIME NOT NULL COMMENT 'set on insert, edit, delete, reaction change and reply-count change, so one poll query finds everything that changed',
  PRIMARY KEY (`chat_messages_id`),
  KEY `chat_messages_conversation_id` (`conversation_id`,`chat_messages_id`),
  KEY `chat_messages_conversation_changed` (`conversation_id`,`changed_at`),
  KEY `chat_messages_parent` (`parent_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='One row per message, in every conversation';
