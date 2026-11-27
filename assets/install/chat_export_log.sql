CREATE TABLE `chat_export_log` (
  `chat_export_log_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `actor` INT NOT NULL,
  `kind` ENUM('room','personal','records') NOT NULL,
  `conversation_id` INT NOT NULL DEFAULT 0,
  `date_from` DATE NULL,
  `date_to` DATE NULL,
  `format` ENUM('csv','pdf') NOT NULL,
  `reason` VARCHAR(500) NOT NULL DEFAULT '',
  `notified` TINYINT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`chat_export_log_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Every room, personal or records export, for audit';
