<?php
/**
 * inc/ops_center.php — Customer Operations Centre helpers (Phase 1B).
 *
 * The runtime layer for:
 *   - operator access control (which workspaces an operator can see)
 *   - case lifecycle (spec §12)
 *   - COC dashboard metrics (spec §9)
 *   - operational queues (spec §9)
 *
 * All workspace-scoped queries that support operator reads use
 * ops_visible_company_ids($userId) so cross-tenant leakage is
 * impossible unless the operator's assignments list the workspace.
 * Spec §21 "Cross-tenant IDOR" is structurally prevented — not
 * patched case by case.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/managed_service.php';

// -----------------------------------------------------------------
// Operator roles
// -----------------------------------------------------------------

const OPS_ROLES = [
    'operations_director',
    'operations_supervisor',
    'customer_ops_specialist',
    'qa_reviewer',
    'knowledge_manager',
    'account_manager',
    'finance_reviewer',
    'integration_service',
];

function ops_role_label(string $role): string
{
    return match ($role) {
        'operations_director'     => 'Operations Director',
        'operations_supervisor'   => 'Operations Supervisor',
        'customer_ops_specialist' => 'Customer Ops Specialist',
        'qa_reviewer'             => 'Quality Assurance Reviewer',
        'knowledge_manager'       => 'Knowledge Manager',
        'account_manager'         => 'Account Manager',
        'finance_reviewer'        => 'Finance Reviewer',
        'integration_service'     => 'Integration Service Account',
        default                   => ucwords(str_replace('_', ' ', $role)),
    };
}

// -----------------------------------------------------------------
// Access control — the structural primitive
// -----------------------------------------------------------------

/**
 * Company ids this user is authorised to see in the managed-service
 * layer. For:
 *   - Platform admins: every company where service_mode != saas.
 *   - Operator staff: only companies where an active
 *     operator_workspace_assignments row names them.
 *   - Regular users: empty array — they don't get managed-service
 *     views at all (gated at the page level).
 *
 * This helper is the SINGLE gate for every COC query that crosses
 * workspaces. If it returns an empty array, the page shows nothing.
 */
function ops_visible_company_ids(array $user): array
{
    // Early exit for users with neither flag — avoids opening a DB
    // connection at all. Critical for unit tests and for the many
    // request paths that call this helper just to discover an empty
    // list.
    if (empty($user['is_platform_admin']) && empty($user['is_operator_staff'])) {
        return [];
    }
    $db = aiserve_db();

    if (!empty($user['is_platform_admin'])) {
        try {
            $r = $db->query(
                "SELECT id FROM companies
                 WHERE service_mode IN ('ai_managed','full_managed_ops')
                 ORDER BY id"
            )->fetchAll(PDO::FETCH_COLUMN);
            return array_map('intval', $r);
        } catch (Throwable $e) {
            return [];
        }
    }

    if (!empty($user['is_operator_staff'])) {
        $stmt = $db->prepare(
            'SELECT DISTINCT workspace_company_id
             FROM operator_workspace_assignments
             WHERE operator_user_id = ? AND unassigned_at IS NULL'
        );
        $stmt->execute([(int)$user['id']]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    return [];
}

/**
 * Guard: 403 if the user cannot access this workspace. Call from
 * every page that takes a ?company_id= parameter.
 */
function ops_require_visible(array $user, int $companyId): void
{
    $ids = ops_visible_company_ids($user);
    if (!in_array($companyId, $ids, true)) {
        http_response_code(403);
        exit('Forbidden — not assigned to this workspace.');
    }
}

/**
 * "company_id IN (1,2,3)" fragment safe to interpolate. Returns
 * '1=0' (never matches) when empty.
 */
function ops_in_clause(array $ids, string $column = 'company_id'): string
{
    if (!$ids) return '1=0';
    $ids = array_map('intval', $ids);
    return $column . ' IN (' . implode(',', $ids) . ')';
}

// -----------------------------------------------------------------
// Case lifecycle (spec §12)
// -----------------------------------------------------------------

const CASE_STATES = [
    'new','triaged','assigned','in_progress',
    'waiting_customer','waiting_client','waiting_external',
    'resolved','closed',
];

const CASE_STATE_TRANSITIONS = [
    'new'              => ['triaged','assigned','resolved','closed'],
    'triaged'          => ['assigned','in_progress','resolved','closed'],
    'assigned'         => ['in_progress','waiting_customer','waiting_client','waiting_external','resolved','closed'],
    'in_progress'      => ['waiting_customer','waiting_client','waiting_external','resolved','closed'],
    'waiting_customer' => ['in_progress','resolved','closed'],
    'waiting_client'   => ['in_progress','resolved','closed'],
    'waiting_external' => ['in_progress','resolved','closed'],
    'resolved'         => ['closed','in_progress'],  // reopen allowed per spec §11
    'closed'           => [],
];

const CASE_PRIORITIES = ['low','normal','high','urgent'];

function case_transition_allowed(string $from, string $to): bool
{
    if (!in_array($from, CASE_STATES, true)) return false;
    if (!in_array($to,   CASE_STATES, true)) return false;
    return in_array($to, CASE_STATE_TRANSITIONS[$from] ?? [], true);
}

/**
 * Open a case for a conversation. Idempotent: returns the existing
 * open case's id if one already exists (unless $opts['force']).
 */
function case_open(int $companyId, int $conversationId, array $opts = []): ?int
{
    if ($companyId <= 0) return null;
    $db = aiserve_db();

    if ($conversationId > 0 && empty($opts['force'])) {
        $chk = $db->prepare(
            "SELECT id FROM service_cases
             WHERE conversation_id = ? AND state NOT IN ('resolved','closed')
             LIMIT 1"
        );
        $chk->execute([$conversationId]);
        $existing = (int)$chk->fetchColumn();
        if ($existing > 0) return $existing;
    }

    $priority = (string)($opts['priority'] ?? 'normal');
    if (!in_array($priority, CASE_PRIORITIES, true)) $priority = 'normal';

    $db->prepare(
        'INSERT INTO service_cases
            (company_id, conversation_id, contact_id, channel_id,
             state, priority, category, title,
             escalation_reason, ai_summary, suggested_next_action,
             created_by_user_id)
         VALUES (?, ?, ?, ?, "new", ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $companyId,
        $conversationId > 0 ? $conversationId : null,
        (int)($opts['contact_id'] ?? 0) ?: null,
        (int)($opts['channel_id'] ?? 0) ?: null,
        $priority,
        (string)($opts['category'] ?? '') ?: null,
        (string)($opts['title'] ?? '') ?: null,
        (string)($opts['escalation_reason'] ?? '') ?: null,
        (string)($opts['ai_summary'] ?? '') ?: null,
        (string)($opts['suggested_next_action'] ?? '') ?: null,
        (int)($opts['created_by_user_id'] ?? 0) ?: null,
    ]);
    $caseId = (int)$db->lastInsertId();
    case_log_event($caseId, 'created', null, 'new',
        (int)($opts['created_by_user_id'] ?? 0),
        $companyId,
        (string)($opts['escalation_reason'] ?? ''));
    return $caseId;
}

function case_transition(int $caseId, string $toState, int $actorUserId, string $note = ''): array
{
    $db = aiserve_db();
    $stmt = $db->prepare('SELECT * FROM service_cases WHERE id = ? LIMIT 1');
    $stmt->execute([$caseId]);
    $c = $stmt->fetch();
    if (!$c) return ['ok' => false, 'error' => 'Case not found.'];

    $from = (string)$c['state'];
    if ($from === $toState) return ['ok' => true, 'error' => ''];
    if (!case_transition_allowed($from, $toState)) {
        return ['ok' => false, 'error' => "Cannot transition from {$from} to {$toState}."];
    }

    $updates = ['state = ?'];
    $params  = [$toState];
    if ($toState === 'resolved' && empty($c['resolved_at'])) $updates[] = 'resolved_at = NOW()';
    if ($toState === 'closed'   && empty($c['closed_at']))   $updates[] = 'closed_at = NOW()';
    $params[] = $caseId;
    $db->prepare(
        'UPDATE service_cases SET ' . implode(', ', $updates) . ' WHERE id = ?'
    )->execute($params);

    case_log_event($caseId, 'state_changed', $from, $toState, $actorUserId, (int)$c['company_id'], $note);
    return ['ok' => true, 'error' => ''];
}

function case_assign_operator(int $caseId, int $operatorUserId, int $actorUserId): array
{
    $db = aiserve_db();
    $cRow = $db->prepare('SELECT company_id, assigned_operator_user_id, state FROM service_cases WHERE id = ?');
    $cRow->execute([$caseId]);
    $c = $cRow->fetch();
    if (!$c) return ['ok' => false, 'error' => 'Case not found.'];

    // Verify the operator is actually assigned to the workspace.
    $opOK = $db->prepare(
        'SELECT 1 FROM operator_workspace_assignments
         WHERE operator_user_id = ? AND workspace_company_id = ? AND unassigned_at IS NULL LIMIT 1'
    );
    $opOK->execute([$operatorUserId, (int)$c['company_id']]);
    if (!$opOK->fetchColumn()) {
        return ['ok' => false, 'error' => 'That operator is not assigned to this workspace.'];
    }

    $prev = (int)($c['assigned_operator_user_id'] ?? 0);
    $db->prepare(
        'UPDATE service_cases
         SET assigned_operator_user_id = ?,
             state = IF(state IN ("new","triaged"), "assigned", state)
         WHERE id = ?'
    )->execute([$operatorUserId, $caseId]);
    case_log_event($caseId, 'operator_assigned',
        (string)$prev, (string)$operatorUserId,
        $actorUserId, (int)$c['company_id']);
    return ['ok' => true, 'error' => ''];
}

function case_set_priority(int $caseId, string $priority, int $actorUserId): array
{
    if (!in_array($priority, CASE_PRIORITIES, true)) {
        return ['ok' => false, 'error' => 'Invalid priority.'];
    }
    $db = aiserve_db();
    $cur = $db->prepare('SELECT company_id, priority FROM service_cases WHERE id = ?');
    $cur->execute([$caseId]);
    $c = $cur->fetch();
    if (!$c) return ['ok' => false, 'error' => 'Case not found.'];
    $db->prepare('UPDATE service_cases SET priority = ? WHERE id = ?')
       ->execute([$priority, $caseId]);
    case_log_event($caseId, 'priority_changed', (string)$c['priority'], $priority,
        $actorUserId, (int)$c['company_id']);
    return ['ok' => true, 'error' => ''];
}

function case_log_event(int $caseId, string $eventType, ?string $from, ?string $to, ?int $actorUserId, ?int $companyId, string $note = ''): void
{
    try {
        aiserve_db()->prepare(
            'INSERT INTO service_case_events
                (case_id, event_type, from_value, to_value, actor_user_id, effective_company_id, note)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $caseId, $eventType,
            $from, $to,
            $actorUserId ?: null,
            $companyId ?: null,
            $note !== '' ? $note : null,
        ]);
    } catch (Throwable $e) {
        error_log('[AiServe case_log_event] ' . $e->getMessage());
    }
}

// -----------------------------------------------------------------
// Queues (spec §9)
// -----------------------------------------------------------------

const OPS_QUEUES = [
    'urgent_escalation' => ['label' => 'Urgent human escalation',
                            'sql'   => "priority = 'urgent' AND state NOT IN ('resolved','closed')"],
    'sla_at_risk'       => ['label' => 'SLA at risk',
                            'sql'   => "sla_deadline IS NOT NULL AND sla_deadline <= NOW() + INTERVAL 30 MINUTE
                                         AND sla_deadline > NOW()
                                         AND state NOT IN ('resolved','closed')"],
    'sla_breached'      => ['label' => 'SLA breached',
                            'sql'   => "sla_deadline IS NOT NULL AND sla_deadline < NOW()
                                         AND state NOT IN ('resolved','closed')"],
    'waiting_customer'  => ['label' => 'Waiting for customer',
                            'sql'   => "state = 'waiting_customer'"],
    'waiting_client'    => ['label' => 'Waiting for client',
                            'sql'   => "state = 'waiting_client'"],
    'waiting_external'  => ['label' => 'Waiting for external system',
                            'sql'   => "state = 'waiting_external'"],
    'unassigned'        => ['label' => 'Unassigned',
                            'sql'   => "assigned_operator_user_id IS NULL AND state NOT IN ('resolved','closed')"],
    'in_progress'       => ['label' => 'In progress',
                            'sql'   => "state = 'in_progress'"],
    'new_leads'         => ['label' => 'New sales opportunities',
                            'sql'   => "category = 'lead' AND state NOT IN ('resolved','closed')"],
    'ai_quality_review' => ['label' => 'AI quality review',
                            'sql'   => "category = 'ai_quality' AND state NOT IN ('resolved','closed')"],
];

function ops_queue_count(string $queue, array $companyIds): int
{
    if (!isset(OPS_QUEUES[$queue]) || !$companyIds) return 0;
    $sqlFrag = OPS_QUEUES[$queue]['sql'];
    $in = ops_in_clause($companyIds);
    $sql = "SELECT COUNT(*) FROM service_cases WHERE {$in} AND ({$sqlFrag})";
    try {
        return (int)aiserve_db()->query($sql)->fetchColumn();
    } catch (Throwable $e) {
        error_log('[AiServe ops_queue_count] ' . $e->getMessage());
        return 0;
    }
}

function ops_queue_cases(string $queue, array $companyIds, int $limit = 100): array
{
    if (!isset(OPS_QUEUES[$queue]) || !$companyIds) return [];
    $sqlFrag = OPS_QUEUES[$queue]['sql'];
    $in = ops_in_clause($companyIds);
    $limit = max(1, min(500, $limit));
    $sql = "SELECT c.*, co.name AS company_name, co.slug AS company_slug
            FROM service_cases c
            INNER JOIN companies co ON co.id = c.company_id
            WHERE {$in} AND ({$sqlFrag})
            ORDER BY
              FIELD(c.priority,'urgent','high','normal','low'),
              c.sla_deadline IS NULL, c.sla_deadline ASC,
              c.id DESC
            LIMIT {$limit}";
    try {
        return aiserve_db()->query($sql)->fetchAll() ?: [];
    } catch (Throwable $e) {
        error_log('[AiServe ops_queue_cases] ' . $e->getMessage());
        return [];
    }
}

// -----------------------------------------------------------------
// COC dashboard metrics (spec §9)
// -----------------------------------------------------------------

function ops_dashboard_snapshot(array $companyIds): array
{
    $m = [
        'active_managed_customers' => 0,
        'active_contracts'         => 0,
        'new_conversations_today'  => 0,
        'unresolved_cases'         => 0,
        'unassigned_escalations'   => 0,
        'pending_client'           => 0,
        'sla_breaches'             => 0,
        'sla_at_risk'              => 0,
        'ai_containment_rate_pct'  => null,
        'human_intervention_rate_pct' => null,
        'channel_health_issues'    => 0,
        'knowledge_gaps'           => 0,
        'mrr_total_myr'            => 0.0,
        'operator_workload_avg'    => 0.0,
    ];
    if (!$companyIds) return $m;
    $in = ops_in_clause($companyIds);
    $db = aiserve_db();

    try {
        $m['active_managed_customers'] = (int)$db->query(
            "SELECT COUNT(*) FROM companies WHERE {$in}
             AND service_mode IN ('ai_managed','full_managed_ops')
             AND status = 'active'"
        )->fetchColumn();
    } catch (Throwable $e) {}

    try {
        $m['active_contracts'] = (int)$db->query(
            "SELECT COUNT(*) FROM service_contracts WHERE " .
            ops_in_clause($companyIds) .
            " AND state = 'active'"
        )->fetchColumn();
    } catch (Throwable $e) {}

    try {
        $m['new_conversations_today'] = (int)$db->query(
            "SELECT COUNT(*) FROM conversations
             WHERE {$in} AND DATE(created_at) = CURDATE()"
        )->fetchColumn();
    } catch (Throwable $e) {}

    $m['unresolved_cases']       = ops_queue_count('in_progress', $companyIds)
                                 + ops_queue_count('unassigned',  $companyIds)
                                 + ops_queue_count('waiting_customer', $companyIds)
                                 + ops_queue_count('waiting_client',   $companyIds)
                                 + ops_queue_count('waiting_external', $companyIds);
    $m['unassigned_escalations'] = ops_queue_count('unassigned',   $companyIds);
    $m['pending_client']         = ops_queue_count('waiting_client', $companyIds);
    $m['sla_breaches']           = ops_queue_count('sla_breached',   $companyIds);
    $m['sla_at_risk']            = ops_queue_count('sla_at_risk',    $companyIds);

    try {
        $r = $db->query(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN assigned_user_id IS NULL AND status = 'closed' THEN 1 ELSE 0 END) AS contained
             FROM conversations
             WHERE {$in} AND created_at >= NOW() - INTERVAL 7 DAY
               AND status = 'closed'"
        )->fetch();
        if ($r && (int)$r['total'] > 0) {
            $m['ai_containment_rate_pct']     = round(100.0 * (int)$r['contained'] / (int)$r['total'], 1);
            $m['human_intervention_rate_pct'] = round(100.0 - $m['ai_containment_rate_pct'], 1);
        }
    } catch (Throwable $e) {}

    try {
        $m['channel_health_issues'] = (int)$db->query(
            "SELECT COUNT(*) FROM channels c
             INNER JOIN companies co ON co.id = c.company_id
             WHERE " . ops_in_clause($companyIds, 'co.id') . "
               AND c.probe_state IN ('disconnected','error')"
        )->fetchColumn();
    } catch (Throwable $e) {}

    try {
        $m['knowledge_gaps'] = (int)$db->query(
            "SELECT COUNT(*) FROM knowledge_base
             WHERE " . ops_in_clause($companyIds) .
            " AND status = 'draft'"
        )->fetchColumn();
    } catch (Throwable $e) {}

    try {
        $r = $db->query(
            "SELECT COALESCE(SUM(pv.monthly_price), 0) AS mrr
             FROM service_contracts sc
             INNER JOIN service_package_versions pv ON pv.id = sc.package_version_id
             WHERE " . ops_in_clause($companyIds) .
            " AND sc.state = 'active'"
        )->fetchColumn();
        $m['mrr_total_myr'] = (float)$r;
    } catch (Throwable $e) {}

    try {
        $r = $db->query(
            "SELECT COUNT(DISTINCT operator_user_id) AS ops,
                    SUM((SELECT COUNT(*) FROM service_cases c
                         WHERE c.assigned_operator_user_id = owa.operator_user_id
                         AND c.state NOT IN ('resolved','closed'))) AS load
             FROM operator_workspace_assignments owa
             WHERE " . ops_in_clause($companyIds, 'owa.workspace_company_id') . "
               AND owa.unassigned_at IS NULL"
        )->fetch();
        $ops = (int)($r['ops'] ?? 0);
        $m['operator_workload_avg'] = $ops > 0 ? round((float)$r['load'] / $ops, 1) : 0.0;
    } catch (Throwable $e) {}

    return $m;
}

// -----------------------------------------------------------------
// Assignment helpers
// -----------------------------------------------------------------

function ops_list_assignments_for_workspace(int $companyId): array
{
    $stmt = aiserve_db()->prepare(
        'SELECT owa.*, u.name AS operator_name, u.email AS operator_email
         FROM operator_workspace_assignments owa
         INNER JOIN users u ON u.id = owa.operator_user_id
         WHERE owa.workspace_company_id = ? AND owa.unassigned_at IS NULL
         ORDER BY owa.is_primary DESC, owa.operator_role, u.name'
    );
    $stmt->execute([$companyId]);
    return $stmt->fetchAll() ?: [];
}

function ops_list_assignments_for_operator(int $operatorUserId): array
{
    $stmt = aiserve_db()->prepare(
        'SELECT owa.*, co.name AS workspace_name, co.slug AS workspace_slug
         FROM operator_workspace_assignments owa
         INNER JOIN companies co ON co.id = owa.workspace_company_id
         WHERE owa.operator_user_id = ? AND owa.unassigned_at IS NULL
         ORDER BY owa.is_primary DESC, co.name'
    );
    $stmt->execute([$operatorUserId]);
    return $stmt->fetchAll() ?: [];
}

function ops_assign(int $operatorUserId, int $companyId, string $role, int $actorUserId, array $opts = []): array
{
    if (!in_array($role, OPS_ROLES, true)) {
        return ['ok' => false, 'error' => 'Unknown operator role.'];
    }
    $db = aiserve_db();
    // Idempotent — update if an active assignment with same key exists.
    $chk = $db->prepare(
        'SELECT id FROM operator_workspace_assignments
         WHERE operator_user_id = ? AND workspace_company_id = ?
           AND operator_role = ? AND unassigned_at IS NULL LIMIT 1'
    );
    $chk->execute([$operatorUserId, $companyId, $role]);
    $existingId = (int)$chk->fetchColumn();
    if ($existingId > 0) {
        $db->prepare(
            'UPDATE operator_workspace_assignments
             SET is_primary = ?, languages = ?, max_concurrent_cases = ?, notes = ?
             WHERE id = ?'
        )->execute([
            (int)($opts['is_primary'] ?? 0),
            (string)($opts['languages'] ?? '') ?: null,
            (int)($opts['max_concurrent_cases'] ?? 0) ?: null,
            (string)($opts['notes'] ?? '') ?: null,
            $existingId,
        ]);
        return ['ok' => true, 'error' => '', 'id' => $existingId, 'updated' => true];
    }

    try {
        $db->prepare(
            'INSERT INTO operator_workspace_assignments
                (operator_user_id, workspace_company_id, operator_role,
                 is_primary, languages, max_concurrent_cases, notes,
                 assigned_by_user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $operatorUserId, $companyId, $role,
            (int)($opts['is_primary'] ?? 0),
            (string)($opts['languages'] ?? '') ?: null,
            (int)($opts['max_concurrent_cases'] ?? 0) ?: null,
            (string)($opts['notes'] ?? '') ?: null,
            $actorUserId ?: null,
        ]);
        // Flip is_operator_staff so auth helpers recognise them.
        $db->prepare('UPDATE users SET is_operator_staff = 1 WHERE id = ? AND is_operator_staff = 0')
           ->execute([$operatorUserId]);
        return ['ok' => true, 'error' => '', 'id' => (int)$db->lastInsertId(), 'updated' => false];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Assignment failed: ' . $e->getMessage()];
    }
}

function ops_unassign(int $assignmentId, int $actorUserId): array
{
    aiserve_db()->prepare(
        'UPDATE operator_workspace_assignments
         SET unassigned_at = NOW()
         WHERE id = ? AND unassigned_at IS NULL'
    )->execute([$assignmentId]);
    return ['ok' => true, 'error' => ''];
}
