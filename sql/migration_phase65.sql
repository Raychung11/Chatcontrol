-- AiServe Shared WhatsApp Inbox - Phase 65 migration
--
-- Saved replies: short answers agents insert into the chat composer by
-- typing "/" (or the Saved replies button). Managed in
-- Messaging -> Saved replies. Free text, so they only send inside the
-- 24-hour reply window; outside it a Meta-approved template is still
-- needed. "{name}" in the body is replaced with the customer's name.
--
-- Idempotent - safe to run more than once.

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `saved_replies` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id` INT UNSIGNED NOT NULL,
  `shortcut` VARCHAR(40) NOT NULL,
  `title` VARCHAR(120) NOT NULL,
  `body_text` TEXT NOT NULL,
  `created_by` INT UNSIGNED DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_saved_replies_company_shortcut` (`company_id`, `shortcut`),
  CONSTRAINT `fk_saved_replies_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
