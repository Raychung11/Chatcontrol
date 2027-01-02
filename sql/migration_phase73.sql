-- AiServe Shared WhatsApp Inbox - Phase 73 migration
-- Users.is_operator_staff flag — Phase 1B of Inbox 2.0.
--
-- Chose this over extending users.role ENUM so the six+ existing
-- auth checks in inc/auth.php that compare role === 'super_admin'
-- or in_array(role, ['super_admin','manager']) keep working
-- unchanged. users.role stays a CUSTOMER-side concept (super_admin /
-- manager / agent inside one workspace). is_operator_staff = 1 marks
-- AiServe's own staff, whose per-workspace capability is expressed
-- on the operator_workspace_assignments row's operator_role column.
--
-- Why not users.role ENUM expansion?
--   - 6 places in inc/auth.php use in_array(role, ['super_admin',
--     'manager']) — adding 8 enum values would silently exclude those
--     new operator roles from every check that meant 'admin'.
--   - An operator may be 'account_manager' on workspace A and
--     'qa_reviewer' on workspace B. users.role can't express two
--     things at once; assignment-row role can.
--
-- Cross-check safety: is_operator_staff = 1 does NOT grant
-- cross-tenant access on its own. Access is still determined by
-- operator_workspace_assignments rows that name the specific
-- (operator, workspace, role). Helpers in inc/ops_center.php enforce
-- this.
--
-- Idempotent.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase73;
DELIMITER //
CREATE PROCEDURE aiserve_phase73()
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'users'
      AND COLUMN_NAME  = 'is_operator_staff'
  ) THEN
    ALTER TABLE `users`
      ADD COLUMN `is_operator_staff` TINYINT(1) NOT NULL DEFAULT 0
        AFTER `is_platform_admin`,
      ADD KEY `idx_users_operator_staff` (`is_operator_staff`, `status`);
  END IF;
END//
DELIMITER ;
CALL aiserve_phase73();
DROP PROCEDURE aiserve_phase73;
