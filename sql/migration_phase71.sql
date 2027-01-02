-- AiServe Shared WhatsApp Inbox - Phase 71 migration
-- Managed-service contracts — Phase 1A continues from phase70.
--
-- Three additions, all additive and safe to re-run:
--
--   1. service_contracts
--      The per-workspace service agreement. A row here is the
--      commercial relationship between AiServe and a customer
--      workspace. Its lifecycle mirrors spec §8 exactly:
--        draft → pending_approval → active
--             → suspended | completed | cancelled
--      When state transitions to 'active' the current catalogue +
--      package-version IDs are snapshotted into terms_snapshot so
--      a later change in the catalogue never retroactively alters
--      what was agreed. Required by spec §8.
--
--   2. service_contract_versions
--      Immutable audit trail of every state transition and term
--      change on a contract. Spec §8 explicitly mentions "approval
--      history" and the spec §20 list calls for
--      service_contract_versions — this is it. Never updated,
--      never deleted.
--
--   3. service_entitlements
--      The per-contract usage envelope, loaded separately from the
--      package version so mid-contract top-ups don't require
--      publishing a new catalogue version. Keyed by arbitrary
--      entitlement_key so future features (QA hours, broadcast
--      bundles, knowledge-maintenance hours, etc.) can be added
--      without schema churn.
--
-- Contract activation does NOT change companies.service_mode.
-- That is a deliberate platform-admin action per spec §6.
--
-- Idempotent — guarded via information_schema.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase71;
DELIMITER //
CREATE PROCEDURE aiserve_phase71()
BEGIN
  -- ---- service_contracts ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_contracts'
  ) THEN
    CREATE TABLE `service_contracts` (
      `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `contract_number`         VARCHAR(40)  NOT NULL,
      `company_id`              INT UNSIGNED NOT NULL,
      `package_id`              INT UNSIGNED NOT NULL,
      -- Pinned on activation. NULL until then.
      `package_version_id`      INT UNSIGNED DEFAULT NULL,
      `state`                   ENUM(
        'draft',
        'pending_approval',
        'active',
        'suspended',
        'completed',
        'cancelled'
      ) NOT NULL DEFAULT 'draft',
      -- Effective operational mode while the contract is active.
      -- Mirrors companies.service_mode but scoped to the contract so
      -- a workspace that buys a managed package does not have its
      -- global service_mode silently changed.
      `effective_service_mode`  ENUM('saas_self_managed','ai_managed','full_managed_ops')
                                 NOT NULL DEFAULT 'ai_managed',
      `start_date`              DATE DEFAULT NULL,
      `end_date`                DATE DEFAULT NULL,
      -- Coverage hours description, e.g. 'Mon-Fri 9am-6pm KL, PH off'.
      -- The SLA engine (phase 1C) parses a structured form later.
      `agreed_service_hours`    VARCHAR(255) DEFAULT NULL,
      -- FK to the SLA policy (added in phase 1C migration). Nullable
      -- so contracts can be drafted before SLA policies exist.
      `sla_policy_id`           INT UNSIGNED DEFAULT NULL,
      -- Account manager from this workspace's staff. Nullable because
      -- draft contracts may precede assignment.
      `account_manager_user_id` INT UNSIGNED DEFAULT NULL,
      `renewal_date`            DATE DEFAULT NULL,
      -- Approval audit chain. terms_snapshot is written on activation
      -- and NEVER updated afterwards; it is the immutable commercial
      -- record per spec §8.
      `approved_by_user_id`     INT UNSIGNED DEFAULT NULL,
      `approved_at`             DATETIME DEFAULT NULL,
      `terms_snapshot`          JSON DEFAULT NULL,
      `notes`                   TEXT DEFAULT NULL,
      `created_by_user_id`      INT UNSIGNED DEFAULT NULL,
      `created_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at`              DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                                 ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uk_contract_number` (`contract_number`),
      KEY `idx_contract_company_state` (`company_id`, `state`),
      KEY `idx_contract_package`       (`package_id`),
      KEY `idx_contract_renewal`       (`renewal_date`),
      CONSTRAINT `fk_contract_company`
        FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
        ON DELETE CASCADE,
      CONSTRAINT `fk_contract_package`
        FOREIGN KEY (`package_id`) REFERENCES `service_catalogue` (`id`)
        ON DELETE RESTRICT,
      CONSTRAINT `fk_contract_package_version`
        FOREIGN KEY (`package_version_id`) REFERENCES `service_package_versions` (`id`)
        ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;

  -- ---- service_contract_versions (audit trail) ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_contract_versions'
  ) THEN
    CREATE TABLE `service_contract_versions` (
      `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `contract_id`       INT UNSIGNED NOT NULL,
      `version`           INT UNSIGNED NOT NULL DEFAULT 1,
      `state`             VARCHAR(40)  NOT NULL,
      `terms_snapshot`    JSON DEFAULT NULL,
      `change_note`       TEXT DEFAULT NULL,
      `changed_by_user_id` INT UNSIGNED DEFAULT NULL,
      `changed_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uk_contract_version` (`contract_id`, `version`),
      KEY `idx_contract_version_contract` (`contract_id`),
      CONSTRAINT `fk_contract_version_contract`
        FOREIGN KEY (`contract_id`) REFERENCES `service_contracts` (`id`)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;

  -- ---- service_entitlements ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_entitlements'
  ) THEN
    CREATE TABLE `service_entitlements` (
      `id`                INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `contract_id`       INT UNSIGNED NOT NULL,
      -- Arbitrary key. Examples:
      --   'conversations_monthly'
      --   'human_minutes_monthly'
      --   'channels_max'
      --   'qa_reviews_monthly'
      --   'knowledge_maintenance_hours_monthly'
      --   'broadcast_recipients_monthly'
      `entitlement_key`   VARCHAR(80)  NOT NULL,
      -- JSON so we can carry thresholds, ladders, multi-currency
      -- overage, etc., without schema churn.
      `value_json`        JSON NOT NULL,
      `effective_from`    DATE NOT NULL,
      `effective_to`      DATE DEFAULT NULL,
      `notes`             VARCHAR(255) DEFAULT NULL,
      `created_by_user_id` INT UNSIGNED DEFAULT NULL,
      `created_at`        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_entitlement_contract_key` (`contract_id`, `entitlement_key`),
      KEY `idx_entitlement_effective`    (`effective_from`, `effective_to`),
      CONSTRAINT `fk_entitlement_contract`
        FOREIGN KEY (`contract_id`) REFERENCES `service_contracts` (`id`)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;
END//
DELIMITER ;
CALL aiserve_phase71();
DROP PROCEDURE aiserve_phase71;
