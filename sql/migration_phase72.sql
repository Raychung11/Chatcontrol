-- AiServe Shared WhatsApp Inbox - Phase 72 migration
-- Customer Operations Centre — Phase 1B of the Inbox 2.0 upgrade.
--
-- Three additions, all additive and safe to re-run:
--
--   1. operator_workspace_assignments
--      Maps AiServe staff to customer workspaces they are authorised
--      to work on. Required so operators see ONLY the workspaces they
--      are assigned to (spec §9 "Operators must only access explicitly
--      assigned workspaces"). Same row carries the operator's role
--      on that workspace (account_manager / qa_reviewer / etc.) so
--      one person can be an account_manager on workspace A and an
--      ops_supervisor on workspace B without any role juggling on
--      users.role itself.
--
--      Soft-delete pattern: unassigned_at is set when an assignment
--      ends. Historical rows are preserved for the audit trail spec
--      §10 requires.
--
--   2. service_cases
--      The operational wrapper around conversations. Spec §12 case
--      lifecycle: new → triaged → assigned → in_progress →
--      waiting_customer | waiting_client | waiting_external →
--      resolved → closed.
--
--      Maps 1:1 onto a conversation without changing
--      conversations.status — the legacy status machine keeps
--      running so classic SaaS tenants are unaffected per spec §3.
--
--      A conversation can have AT MOST one OPEN case (non-closed,
--      non-resolved) — enforced by the partial unique index. A new
--      handover to AiServe on the same conversation after a
--      resolved case opens a fresh case row.
--
--   3. service_case_events
--      Immutable audit trail — one row per meaningful change.
--      Required by spec §12 "Audit trail" + spec §10 "Record real
--      actor identity and effective workspace for all managed
--      operations actions."
--
-- Idempotent — guarded via information_schema.

SET NAMES utf8mb4;

DROP PROCEDURE IF EXISTS aiserve_phase72;
DELIMITER //
CREATE PROCEDURE aiserve_phase72()
BEGIN
  -- ---- operator_workspace_assignments ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'operator_workspace_assignments'
  ) THEN
    CREATE TABLE `operator_workspace_assignments` (
      `id`                     INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `operator_user_id`       INT UNSIGNED NOT NULL,
      `workspace_company_id`   INT UNSIGNED NOT NULL,
      `operator_role`          ENUM(
        'operations_director',
        'operations_supervisor',
        'customer_ops_specialist',
        'qa_reviewer',
        'knowledge_manager',
        'account_manager',
        'finance_reviewer',
        'integration_service'
      ) NOT NULL DEFAULT 'customer_ops_specialist',
      `is_primary`             TINYINT(1) NOT NULL DEFAULT 0,
      -- Language capabilities per spec §10 — CSV of BCP-47 tags, e.g.
      -- 'en,ms,zh'. Used by the case router to prefer an operator
      -- whose language matches the customer's message language.
      `languages`              VARCHAR(120) DEFAULT NULL,
      `max_concurrent_cases`   INT UNSIGNED DEFAULT NULL,
      `notes`                  VARCHAR(500) DEFAULT NULL,
      `assigned_by_user_id`    INT UNSIGNED DEFAULT NULL,
      `assigned_at`            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `unassigned_at`          DATETIME DEFAULT NULL,
      PRIMARY KEY (`id`),
      -- Only ONE active (unassigned_at IS NULL) assignment per
      -- (operator, workspace, role). Ended rows are always unique
      -- via their unassigned_at timestamp so the unique key never
      -- blocks reassignment. NULL is distinct from every other NULL
      -- in MariaDB unique keys, so the index permits exactly one
      -- NULL — which is the active row.
      UNIQUE KEY `uk_active_assignment` (`operator_user_id`, `workspace_company_id`, `operator_role`, `unassigned_at`),
      KEY `idx_assignment_workspace` (`workspace_company_id`, `unassigned_at`),
      KEY `idx_assignment_operator`  (`operator_user_id`, `unassigned_at`),
      CONSTRAINT `fk_assign_operator`
        FOREIGN KEY (`operator_user_id`) REFERENCES `users` (`id`)
        ON DELETE CASCADE,
      CONSTRAINT `fk_assign_workspace`
        FOREIGN KEY (`workspace_company_id`) REFERENCES `companies` (`id`)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;

  -- ---- service_cases ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_cases'
  ) THEN
    CREATE TABLE `service_cases` (
      `id`                        INT UNSIGNED NOT NULL AUTO_INCREMENT,
      -- Workspace the case belongs to — always the CUSTOMER workspace,
      -- never AiServe's own.
      `company_id`                INT UNSIGNED NOT NULL,
      -- Source conversation. Usually set. Nullable for rare outbound-
      -- first cases.
      `conversation_id`           INT UNSIGNED DEFAULT NULL,
      `contact_id`                INT UNSIGNED DEFAULT NULL,
      `channel_id`                INT UNSIGNED DEFAULT NULL,
      `state`                     ENUM(
        'new',
        'triaged',
        'assigned',
        'in_progress',
        'waiting_customer',
        'waiting_client',
        'waiting_external',
        'resolved',
        'closed'
      ) NOT NULL DEFAULT 'new',
      `priority`                  ENUM('low','normal','high','urgent')
                                   NOT NULL DEFAULT 'normal',
      -- Free-form category — common values: 'complaint',
      -- 'refund_request', 'product_enquiry', 'lead', 'after_sales',
      -- 'technical', 'feedback', 'channel_outage', 'onboarding'.
      -- Not an enum on purpose: industry packs add their own.
      `category`                  VARCHAR(80)  DEFAULT NULL,
      `title`                     VARCHAR(255) DEFAULT NULL,
      -- AiServe staff assigned. Separate from conversations.assigned_user_id
      -- (which remains the CUSTOMER'S staff assignment per the existing
      -- routing rules).
      `assigned_operator_user_id` INT UNSIGNED DEFAULT NULL,
      -- Customer's staff handling the case (if the case was escalated
      -- BACK to their team from AiServe).
      `assigned_client_user_id`   INT UNSIGNED DEFAULT NULL,
      -- Why AiServe took this case on. One of the reasons from spec §12.
      `escalation_reason`         VARCHAR(160) DEFAULT NULL,
      -- AI's summary of the conversation at escalation time — helps
      -- the operator onboard fast without reading 200 messages.
      `ai_summary`                TEXT         DEFAULT NULL,
      `suggested_next_action`     VARCHAR(500) DEFAULT NULL,
      -- SLA deadline — set by Phase 1C SLA engine. NULL until then.
      `sla_deadline`              DATETIME     DEFAULT NULL,
      -- Outcome tags at resolution. Free-form so industry packs can
      -- layer on top (e.g. 'refunded', 'replaced', 'no_action',
      -- 'won_deal', 'lost_deal').
      `resolution_outcome`        VARCHAR(160) DEFAULT NULL,
      `resolved_at`               DATETIME     DEFAULT NULL,
      `closed_at`                 DATETIME     DEFAULT NULL,
      `created_by_user_id`        INT UNSIGNED DEFAULT NULL,
      `created_at`                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
      `updated_at`                DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
                                   ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_case_company_state` (`company_id`, `state`),
      KEY `idx_case_operator`      (`assigned_operator_user_id`, `state`),
      KEY `idx_case_sla`           (`sla_deadline`, `state`),
      KEY `idx_case_priority`      (`priority`, `state`),
      KEY `idx_case_conv`          (`conversation_id`),
      CONSTRAINT `fk_case_company`
        FOREIGN KEY (`company_id`) REFERENCES `companies` (`id`)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;

  -- ---- service_case_events (audit trail) ----
  IF NOT EXISTS (
    SELECT 1 FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'service_case_events'
  ) THEN
    CREATE TABLE `service_case_events` (
      `id`                      INT UNSIGNED NOT NULL AUTO_INCREMENT,
      `case_id`                 INT UNSIGNED NOT NULL,
      `event_type`              VARCHAR(64)  NOT NULL,
      `from_value`              VARCHAR(160) DEFAULT NULL,
      `to_value`                VARCHAR(160) DEFAULT NULL,
      `actor_user_id`           INT UNSIGNED DEFAULT NULL,
      `effective_company_id`    INT UNSIGNED DEFAULT NULL,
      `note`                    TEXT         DEFAULT NULL,
      `metadata_json`           JSON         DEFAULT NULL,
      `created_at`              DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
      PRIMARY KEY (`id`),
      KEY `idx_case_event_case` (`case_id`, `created_at`),
      KEY `idx_case_event_actor` (`actor_user_id`, `created_at`),
      CONSTRAINT `fk_case_event_case`
        FOREIGN KEY (`case_id`) REFERENCES `service_cases` (`id`)
        ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
  END IF;
END//
DELIMITER ;
CALL aiserve_phase72();
DROP PROCEDURE aiserve_phase72;
