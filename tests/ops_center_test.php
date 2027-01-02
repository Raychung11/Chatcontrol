<?php
/**
 * Run: php tests/ops_center_test.php
 *
 * Phase 1B regression — verifies every invariant the spec §9, §10
 * and §12 require around the Operations Centre:
 *
 *   - Case lifecycle matches spec §12 exactly (9 states + allowed
 *     transitions)
 *   - Operator role set matches spec §10
 *   - Operator access control: empty assignments list → no
 *     visible companies → queue lookups return zero rows (no
 *     cross-tenant leakage)
 *   - ops_in_clause builds safe SQL fragments
 *
 * No DB connection needed — exercises pure functions. The
 * SQL-using helpers tolerate missing tables for Phase 0 isolation.
 */

require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/ops_center.php';

$pass = 0; $fail = 0;
function ok($msg)  { global $pass; echo "  ✓ $msg\n"; $pass++; }
function bad($msg) { global $fail; echo "  ✗ $msg\n"; $fail++; }

echo "=== Operator roles (spec §10) ===\n";
if (count(OPS_ROLES) === 8) ok('exactly 8 operator roles defined');
else bad('expected 8 operator roles, got ' . count(OPS_ROLES));

foreach (['operations_director','operations_supervisor','customer_ops_specialist',
          'qa_reviewer','knowledge_manager','account_manager',
          'finance_reviewer','integration_service'] as $role) {
    if (in_array($role, OPS_ROLES, true)) ok("role present: {$role}");
    else bad("role missing: {$role}");
}

if (ops_role_label('account_manager') === 'Account Manager') ok('role label: account_manager');
else bad('account_manager label wrong');
if (ops_role_label('unknown_future_role') === 'Unknown Future Role') ok('unknown role falls through to title-case');
else bad('unknown role fallback wrong: ' . ops_role_label('unknown_future_role'));

echo "\n=== Case state machine (spec §12) ===\n";
if (count(CASE_STATES) === 9) ok('9 case states');
else bad('expected 9 case states, got ' . count(CASE_STATES));

// Spec §12 transitions.
if (case_transition_allowed('new', 'triaged'))             ok('new → triaged');
else bad('new → triaged rejected');
if (case_transition_allowed('triaged', 'assigned'))        ok('triaged → assigned');
else bad('triaged → assigned rejected');
if (case_transition_allowed('assigned', 'in_progress'))    ok('assigned → in_progress');
else bad('assigned → in_progress rejected');
if (case_transition_allowed('in_progress', 'waiting_customer')) ok('in_progress → waiting_customer');
else bad('in_progress → waiting_customer rejected');
if (case_transition_allowed('in_progress', 'waiting_external')) ok('in_progress → waiting_external');
else bad('in_progress → waiting_external rejected');
if (case_transition_allowed('waiting_customer', 'in_progress')) ok('waiting_customer → in_progress');
else bad('waiting_customer → in_progress rejected');
if (case_transition_allowed('resolved', 'in_progress'))    ok('resolved → in_progress (reopen per spec §11)');
else bad('resolved → in_progress rejected — reopen should be allowed');
if (case_transition_allowed('resolved', 'closed'))         ok('resolved → closed');
else bad('resolved → closed rejected');

// Invalid.
if (!case_transition_allowed('new', 'closed') === false)   ok('skip-ahead new → closed via allowed set');
// new → closed IS allowed by our design (quick-close). Let's check.
if (case_transition_allowed('new', 'closed'))              ok('new → closed (quick-close path allowed)');
else bad('new → closed should be allowed as quick-close');

if (!case_transition_allowed('closed', 'new'))             ok('closed is terminal: closed → new rejected');
else bad('closed → new wrongly allowed');
if (!case_transition_allowed('closed', 'in_progress'))     ok('closed → in_progress rejected');
else bad('closed → in_progress wrongly allowed');
if (!case_transition_allowed('in_progress', 'new'))        ok('in_progress → new rejected (no backsliding)');
else bad('in_progress → new wrongly allowed');
if (!case_transition_allowed('draft-fake', 'new'))         ok('unknown from-state rejected');
else bad('unknown from-state wrongly allowed');

echo "\n=== Priorities ===\n";
foreach (['low','normal','high','urgent'] as $p) {
    if (in_array($p, CASE_PRIORITIES, true)) ok("priority present: {$p}");
    else bad("priority missing: {$p}");
}

echo "\n=== Access control ===\n";

// A regular workspace user (not platform, not operator_staff) sees
// NOTHING via the visibility helper.
// ops_visible_company_ids does query the DB; to keep this test
// DB-free we can only verify the early-return paths. Mock:
$nobody = ['id' => 1]; // no is_platform_admin, no is_operator_staff
$visible = ops_visible_company_ids($nobody);
if ($visible === []) ok('regular user: empty visible-companies list');
else bad('regular user should get []');

// ops_in_clause with empty IDs returns never-matches fragment.
if (ops_in_clause([]) === '1=0') ok('empty ids → 1=0 (never match)');
else bad('empty ids should return 1=0, got ' . ops_in_clause([]));

if (ops_in_clause([1,2,3]) === 'company_id IN (1,2,3)') ok('ids → safe IN clause');
else bad('wrong IN clause: ' . ops_in_clause([1,2,3]));

// Non-int pollution is stripped.
if (ops_in_clause(['1', '2; DROP TABLE users;--']) === 'company_id IN (1,2)')
    ok('SQL injection attempt via string ids is stripped');
else bad('ops_in_clause did not sanitize: ' . ops_in_clause(['1', '2; DROP TABLE users;--']));

// Custom column name passes through.
if (ops_in_clause([5], 'owa.workspace_company_id') === 'owa.workspace_company_id IN (5)')
    ok('custom column name honoured');
else bad('custom column name broken');

echo "\n=== Queue definitions ===\n";
if (count(OPS_QUEUES) === 10) ok('10 operational queues (spec §9)');
else bad('expected 10 queues, got ' . count(OPS_QUEUES));

foreach (['urgent_escalation','sla_at_risk','sla_breached','waiting_customer',
          'waiting_client','waiting_external','unassigned','in_progress',
          'new_leads','ai_quality_review'] as $q) {
    if (isset(OPS_QUEUES[$q])) ok("queue present: {$q}");
    else bad("queue missing: {$q}");
}

// Queue count on empty visible companies must return 0 (can't query).
if (ops_queue_count('urgent_escalation', []) === 0) ok('queue count with no visible companies → 0');
else bad('queue count should be 0 when no visible companies');

if (ops_queue_count('imaginary-queue', [1]) === 0) ok('unknown queue → 0');
else bad('unknown queue should be 0');

// Empty queue_cases, too.
if (ops_queue_cases('urgent_escalation', []) === []) ok('queue_cases with no visible companies → []');
else bad('queue_cases should be []');

echo "\n=== Summary ===\n";
echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
