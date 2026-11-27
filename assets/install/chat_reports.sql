CREATE TABLE `chat_reports` (
  `chat_reports_id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `message_id` BIGINT UNSIGNED NOT NULL,
  `reported_by` INT NOT NULL,
  `reason` VARCHAR(500) NOT NULL DEFAULT '',
  `status` ENUM('open','removed','dismissed') NOT NULL DEFAULT 'open',
  `snapshot` MEDIUMTEXT NULL COMMENT 'the reported messages opened body at report time, sealed with the server secrets.key (estuaries\\Secrets); see config.php sealed. A disclosure the reporter consents to, so a chat admin who cannot read the conversation can still see what was reported.',
  `handled_by` INT NULL,
  `handled_at` DATETIME NULL,
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`chat_reports_id`),
  KEY `chat_reports_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='A message flagged for moderation';
