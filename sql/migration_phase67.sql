-- AiServe Shared WhatsApp Inbox - Phase 67 migration
-- Payment reminders add-on.
--
-- A workspace loads its OWN unpaid customer invoices, and the inbox sends
-- each customer friendly WhatsApp reminders on a schedule (days before /
-- after the due date) until the invoice is paid. Replies land in the
-- normal shared inbox. This is for a business reminding its own customers
-- about its own invoices; it is not a debt-collection service for others.
--
-- Adds:
--   1. companies.reminders_plan      none | active   (platform admin toggle)
--   2. reminder_settings             one row per workspace
--   3. reminder_steps                the reminder schedule (offset days + wording)
--   4. customer_invoices             the workspace's own invoices
--                                    (named so it doesn't clash with `invoices`,
--                                    which is AiServe's own plan billing)
--   5. reminder_sends                one row per invoice per step; the UNIQUE key
--                                    is the anti-double-send claim
--   6. reminder_optouts              customers who replied STOP
--   7. message_templates.meta_template_id / meta_last_error / meta_checked_at
--                                    so reminder templates can be submitted to
--                                    Meta and their approval status read back
--
-- Only adds tables and columns. Changes no existing rows.
-- Idempotent - safe to run more than once.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase67;
DELIMITER //
CREATE PROCEDURE aiserve_phase67()
BEGIN
  -- ---- 1. companies.reminders_plan ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'reminders_plan'
  ) THEN
    ALTER TABLE `companies`
      ADD COLUMN `reminders_plan` ENUM('none','active') NOT NULL DEFAULT 'none';
  END IF;

  -- ---- 7. message_templates: Meta submission tracking ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'message_templates' AND COLUMN_NAME = 'meta_template_id'
  ) THEN
    ALTER TABLE `message_templates`
      ADD COLUMN `meta_template_id` VARCHAR(64)  DEFAULT NULL,
      ADD COLUMN `meta_last_error`  VARCHAR(500) DEFAULT NULL,
      ADD COLUMN `meta_checked_at`  DATETIME     DEFAULT NULL;
  END IF;
END //
DELIMITER ;
CALL aiserve_phase67();
DROP PROCEDURE IF EXISTS aiserve_phase67;

-- ---- 2. reminder_settings ----
CREATE TABLE IF NOT EXISTS `reminder_settings` (
  `company_id`             INT UNSIGNED NOT NULL,
  `enabled`                TINYINT(1)   NOT NULL DEFAULT 0,   -- owner switches sending on
  `channel_id`             INT UNSIGNED DEFAULT NULL,         -- the WhatsApp number reminders go out from
  `send_start_hour`        TINYINT UNSIGNED NOT NULL DEFAULT 9,
  `send_end_hour`          TINYINT UNSIGNED NOT NULL DEFAULT 18,
  `skip_sundays`           TINYINT(1)   NOT NULL DEFAULT 1,
  `bridge_daily_cap`       INT UNSIGNED NOT NULL DEFAULT 30,  -- max reminders a day from a Bridge (unofficial) number
  `bridge_require_chat`    TINYINT(1)   NOT NULL DEFAULT 1,   -- Bridge: only customers who have written to the number before
  `default_pay_link`       VARCHAR(500) DEFAULT NULL,
  `stop_reply_text`        VARCHAR(500) DEFAULT NULL,
  `last_run_at`            DATETIME     DEFAULT NULL,         -- cron claim stamp
  `updated_by_user_id`     INT UNSIGNED DEFAULT NULL,
  `created_at`             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`             DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`company_id`),
  CONSTRAINT `fk_remset_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- 3. reminder_steps ----
CREATE TABLE IF NOT EXISTS `reminder_steps` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`    INT UNSIGNED NOT NULL,
  `offset_days`   SMALLINT     NOT NULL,                  -- -3 = 3 days before due, 0 = due date, 7 = 7 days after
  `message_text`  TEXT         NOT NULL,                  -- with {name} {invoice_no} {amount} {due_date} {pay_link} {business}
  `template_id`   INT UNSIGNED DEFAULT NULL,              -- message_templates row used on Cloud API numbers
  `active`        TINYINT(1)   NOT NULL DEFAULT 1,
  `created_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_remstep_offset` (`company_id`, `offset_days`),
  CONSTRAINT `fk_remstep_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- 4. customer_invoices ----
CREATE TABLE IF NOT EXISTS `customer_invoices` (
  `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`         INT UNSIGNED NOT NULL,
  `contact_id`         INT UNSIGNED DEFAULT NULL,
  `invoice_number`     VARCHAR(64)  NOT NULL,
  `customer_name`      VARCHAR(190) DEFAULT NULL,
  `wa_id`              VARCHAR(64)  NOT NULL,              -- digits, international form (60...)
  `amount`             DECIMAL(12,2) NOT NULL DEFAULT 0,
  `currency`           VARCHAR(10)  NOT NULL DEFAULT 'RM',
  `due_date`           DATE         NOT NULL,
  `pay_link`           VARCHAR(500) DEFAULT NULL,
  `status`             ENUM('open','paid','paused','disputed','void') NOT NULL DEFAULT 'open',
  `status_note`        VARCHAR(255) DEFAULT NULL,         -- why it was paused / disputed / voided
  `paid_at`            DATETIME     DEFAULT NULL,
  `import_batch`       VARCHAR(32)  DEFAULT NULL,
  `created_by_user_id` INT UNSIGNED DEFAULT NULL,
  `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_custinv_number` (`company_id`, `invoice_number`),
  KEY `idx_custinv_due`     (`company_id`, `status`, `due_date`),
  KEY `idx_custinv_wa`      (`company_id`, `wa_id`),
  KEY `idx_custinv_contact` (`contact_id`),
  CONSTRAINT `fk_custinv_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- 5. reminder_sends ----
CREATE TABLE IF NOT EXISTS `reminder_sends` (
  `id`              INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`      INT UNSIGNED NOT NULL,
  `invoice_id`      INT UNSIGNED NOT NULL,
  `offset_days`     SMALLINT     NOT NULL,
  `channel_id`      INT UNSIGNED DEFAULT NULL,
  `wa_id`           VARCHAR(64)  NOT NULL,
  `mode`            ENUM('template','text','none') NOT NULL DEFAULT 'none',
  `status`          ENUM('sending','sent','failed','skipped') NOT NULL DEFAULT 'sending',
  `message_id`      INT UNSIGNED DEFAULT NULL,
  `wa_message_id`   VARCHAR(128) DEFAULT NULL,
  `error_message`   VARCHAR(500) DEFAULT NULL,
  `attempts`        TINYINT UNSIGNED NOT NULL DEFAULT 1,   -- a failed send is retried up to 3 times, an hour apart
  `last_attempt_at` DATETIME     DEFAULT NULL,
  `created_at`      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sent_at`         DATETIME     DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_remsend_step` (`invoice_id`, `offset_days`),
  KEY `idx_remsend_day`     (`company_id`, `wa_id`, `sent_at`),
  KEY `idx_remsend_channel` (`channel_id`, `sent_at`),
  CONSTRAINT `fk_remsend_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_remsend_invoice` FOREIGN KEY (`invoice_id`) REFERENCES `customer_invoices` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---- 6. reminder_optouts ----
CREATE TABLE IF NOT EXISTS `reminder_optouts` (
  `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `company_id`  INT UNSIGNED NOT NULL,
  `wa_id`       VARCHAR(64)  NOT NULL,
  `reason`      ENUM('stop','manual') NOT NULL DEFAULT 'stop',
  `note`        VARCHAR(255) DEFAULT NULL,
  `created_at`  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_remopt_wa` (`company_id`, `wa_id`),
  CONSTRAINT `fk_remopt_company` FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
