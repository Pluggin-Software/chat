CREATE TABLE `chat_records_officers` (
  `chat_records_officers_id` INT UNSIGNED NOT NULL AUTO_INCREMENT COMMENT 'one row per stint: every grant inserts, a revoke closes the open row',
  `user_id` INT NOT NULL COMMENT 'not a core role on purpose (spec deviation): a person''s role form re-writes every role they hold, and every grant screen is open to Admins. Only Chat''s Super-User screen writes this table',
  `granted_by` INT NOT NULL,
  `granted_at` DATETIME NOT NULL,
  `revoked_at` DATETIME NULL COMMENT 'NULL while this stint is open; a revoke keeps the row',
  `revoked_by` INT NULL,
  PRIMARY KEY (`chat_records_officers_id`),
  KEY `chat_records_officers_user_open` (`user_id`,`revoked_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Who may run a Records export: granted only here, never implied by a role';
