-- AiServe Shared WhatsApp Inbox - Phase 70 migration
-- Managed-service foundation — Phase 1A of the Inbox 2.0 upgrade.
--
-- Three additions, all additive and safe to re-run:
--
--   1. companies.service_mode
--      Three-state feature flag that gates the managed-service layer:
--        'saas_self_managed'  — existing SaaS tenants. No change in
--                               UX or capabilities. DEFAULT so every
--                               existing workspace stays unaffected.
--        'ai_managed'         — AiServe manages AI, knowledge, QA,
--                               reporting. Customer handles humans.
--        'full_managed_ops'   — AiServe provides human operational
--                               coverage. Requires an active
--                               service_contracts row.
--      Helpers in inc/managed_service.php read this column to decide
--      whether to render managed-service UI, enforce SLAs, accept
--      operator assignments, etc.
--
--   2. service_catalogue
--      The packages AiServe sells as managed-service offerings.
--      Editable by platform admins only, rows cannot be hard-deleted
--      once a contract references them (status='retired' instead).
--      slug is the stable API identifier; name is display copy.
--
--   3. service_package_versions
--      Immutable pricing + entitlement snapshot per version. When a
--      contract activates against a package, it pins to the current
--      published version so later price changes do not retroactively
--      alter the contract. Extends the same "version your commercial
--      terms" pattern the AI models + plans already use.
--
-- Idempotent — guarded via information_schema.
--
-- Matching PHP code: inc/managed_service.php,
--                    /admin/service_catalogue.php (platform admin).

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase70;
DELIMITER //
CREATE PROCEDURE aiserve_phase70()
BEGIN
  -- ---- companies.service_mode ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME   = 'companies'
      AND COLUMN_NAME  = 'service_mode'
  ) THEN
    ALTER TABLE `companies`
      ADD COLUMN `service_mode`
        ENUM('saas_self_managed','ai_managed','full_managed_ops')
        NOT NULL DEFAULT 'saas_self_managed'
        AFTER `status`,
      ADD KEY `idx_companies_service_mode` (`service_mode`);
  END IF;

  -- ---- service_catalogue ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_catalogue'
  ) THEN
    CREATE TABLE `service_catalogue` (
      `id`                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `slug`               VARCHAR(64)  NOT NULL,
      `name`               VARCHAR(160) NOT NULL,
      `tier`               ENUM(
        'inbox_essential',
        'managed_service',
        'managed_sales',
        'operations_outsourcing',
        'custom'
      ) NOT NULL DEFAULT 'managed_service',
      `description`        TEXT         DEFAULT NULL,
      `target_service_mode` ENUM('saas_self_managed','ai_managed','full_managed_ops')
                            NOT NULL DEFAULT 'ai_managed',
      `status`             ENUM('draft','active','retired')
                            NOT NULL DEFAULT 'draft',
      `created_by_user_id` INT UNSIGNED DEFAULT NULL,
      `created_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at`         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uk_service_catalogue_slug` (`slug`),
      KEY `idx_service_catalogue_status` (`status`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;

  -- ---- service_package_versions ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_package_versions'
  ) THEN
    CREATE TABLE `service_package_versions` (
      `id`                        INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `package_id`                INT UNSIGNED NOT NULL,
      `version`                   INT UNSIGNED NOT NULL DEFAULT 1,
      `currency`                  VARCHAR(8)   NOT NULL DEFAULT 'MYR',
      -- DECIMAL money — never float. Spec §17 explicit.
      `monthly_price`             DECIMAL(12,2) NOT NULL DEFAULT 0.00,
      `annual_price`              DECIMAL(12,2) DEFAULT NULL,
      `setup_fee`                 DECIMAL(12,2) DEFAULT NULL,
      -- Usage envelope. NULL = unlimited at this tier. Zero = explicitly
      -- no allowance (all usage is billable overage).
      `included_conversations`    INT UNSIGNED DEFAULT NULL,
      `included_human_minutes`    INT UNSIGNED DEFAULT NULL,
      `included_channels`         INT UNSIGNED DEFAULT NULL,
      `included_workflows`        INT UNSIGNED DEFAULT NULL,
      `ai_usage_allowance_tokens` BIGINT UNSIGNED DEFAULT NULL,
      -- Overage pricing. NULL = not billable / included. Non-null =
      -- billed per unit in this currency.
      `overage_per_conversation`  DECIMAL(12,4) DEFAULT NULL,
      `overage_per_minute`        DECIMAL(12,4) DEFAULT NULL,
      -- Free-text coverage-hours description (e.g. 'Mon-Fri 9-18 Asia/Kuala_Lumpur').
      -- The SLA engine (phase 1C) reads agreed_service_hours on the
      -- contract row, not here.
      `coverage_hours_label`      VARCHAR(160) DEFAULT NULL,
      -- Flex add-on / discount structure. JSON so the catalogue can
      -- carry "knowledge maintenance hours per month: 4" or
      -- "WhatsApp broadcast bundle: 5000 recipients" without schema
      -- churn. Reporting layer reads specific keys.
      `addons_json`               JSON DEFAULT NULL,
      `effective_from`            DATE DEFAULT NULL,
      `effective_to`              DATE DEFAULT NULL,
      `status`                    ENUM('draft','published','retired')
                                   NOT NULL DEFAULT 'draft',
      `created_by_user_id`        INT UNSIGNED DEFAULT NULL,
      `created_at`                DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      UNIQUE KEY `uk_package_version` (`package_id`, `version`),
      KEY `idx_package_version_status` (`package_id`, `status`),
      CONSTRAINT `fk_package_version_package`
        FOREIGN KEY (`package_id`)
        REFERENCES `service_catalogue` (`id`)
        ON DELETE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;
END//
DELIMITER ;
CALL aiserve_phase70();
DROP PROCEDURE aiserve_phase70;
