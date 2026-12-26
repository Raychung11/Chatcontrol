-- AiServe Shared WhatsApp Inbox - Phase 64 migration
--
-- message_templates.status gains 'pending' (submitted to Meta, awaiting
-- review). admin/templates.php and admin/template_edit.php offer it as a
-- status; before this migration choosing it failed with a DB error
-- (the page now catches that and shows a message instead of a 500).
--
-- broadcast_recipients.status already has 'skipped', which cancelling a
-- broadcast now uses for recipients still queued — no change needed there.
--
-- Idempotent — re-running MODIFY COLUMN with the same definition is a no-op.

SET NAMES utf8mb4;

ALTER TABLE `message_templates`
  MODIFY COLUMN `status` ENUM('draft','pending','approved','rejected','paused')
    NOT NULL DEFAULT 'draft';
