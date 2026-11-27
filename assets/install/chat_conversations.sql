CREATE TABLE `chat_conversations` (
  `chat_conversations_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` ENUM('room','dm','group') NOT NULL,
  `name` VARCHAR(120) NOT NULL DEFAULT '',
  `slug` VARCHAR(120) NULL,
  `topic` VARCHAR(255) NOT NULL DEFAULT '',
  `read_roles` VARCHAR(255) NOT NULL DEFAULT '',
  `post_roles` VARCHAR(255) NOT NULL DEFAULT '',
  `created_by` INT NOT NULL,
  `created_at` DATETIME NOT NULL,
  `last_message_id` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `archived_at` DATETIME NULL,
  `deleted` TINYINT NOT NULL DEFAULT 0,
  PRIMARY KEY (`chat_conversations_id`),
  UNIQUE KEY `chat_conversations_slug` (`slug`),
  KEY `chat_conversations_kind_deleted` (`kind`,`deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Chat rooms, DMs and groups';
