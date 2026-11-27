CREATE TABLE `chat_attachments` (
  `chat_attachments_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0 = uploaded, not yet sent',
  `conversation_id` INT NOT NULL,
  `user_id` INT NOT NULL,
  `stored_name` CHAR(32) NOT NULL COMMENT 'random, never the original name (CoreUploads::safe_folder())',
  `original_name` TEXT NOT NULL COMMENT 'sealed with the server secrets.key (estuaries\\Secrets); see config.php sealed',
  `mime` VARCHAR(100) NOT NULL,
  `size` INT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`chat_attachments_id`),
  UNIQUE KEY `chat_attachments_stored_name` (`stored_name`),
  KEY `chat_attachments_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Uploaded files, sealed store';
