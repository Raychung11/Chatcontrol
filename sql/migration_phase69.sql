-- AiServe Shared WhatsApp Inbox - Phase 69 migration
-- AI handover: the AI stays quiet in a chat once a person is needed.
--
--   1. conversations.ai_paused_at / ai_paused_reason
--        NULL            the AI may answer (as before)
--        customer_asked  the customer asked for a person and nobody has replied yet
--        staff_replied   someone on the team has replied
--      See inc/ai_handover.php.
--   2. companies.ai_handover_reply_on / ai_handover_reply
--        The short line a customer gets when a handover word pauses the AI.
--        On for every workspace; NULL text = the standard line in the
--        customer's language (English, Malay or Chinese).
--   3. companies.ai_escalation_phrases gets room for a longer word list
--      (Malay and Chinese words as well as English).
--
-- Only adds columns and widens one. No existing data is changed, so
-- every chat starts with the AI not paused.
-- Idempotent - safe to run more than once.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase69;
DELIMITER //
CREATE PROCEDURE aiserve_phase69()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversations' AND COLUMN_NAME = 'ai_paused_reason'
  ) THEN
    ALTER TABLE `conversations`
      ADD COLUMN `ai_paused_at`     DATETIME    DEFAULT NULL,
      ADD COLUMN `ai_paused_reason` VARCHAR(20) DEFAULT NULL;
  END IF;

  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'ai_handover_reply'
  ) THEN
    ALTER TABLE `companies`
      ADD COLUMN `ai_handover_reply_on` TINYINT(1)   NOT NULL DEFAULT 1,
      ADD COLUMN `ai_handover_reply`    VARCHAR(500) DEFAULT NULL;
  END IF;

  IF EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'companies' AND COLUMN_NAME = 'ai_escalation_phrases'
      AND CHARACTER_MAXIMUM_LENGTH < 2000
  ) THEN
    ALTER TABLE `companies` MODIFY COLUMN `ai_escalation_phrases` VARCHAR(2000) DEFAULT NULL;
  END IF;
END //
DELIMITER ;
CALL aiserve_phase69();
DROP PROCEDURE IF EXISTS aiserve_phase69;
