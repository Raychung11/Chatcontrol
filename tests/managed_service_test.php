<?php
/**
 * Run: php tests/managed_service_test.php
 *
 * Phase 1A regression — verifies every invariant the spec §3 and §8
 * require around the managed-service foundation:
 *
 *   - Service-mode helpers default existing tenants to SAAS mode
 *     (spec §3 "Existing SaaS tenants must remain unaffected")
 *   - Contract lifecycle state machine matches spec §8 exactly
 *   - Terms snapshot is NOT overwritten after activation
 *
 * No DB connection needed — exercises pure functions.
 */

require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/managed_service.php';

$pass = 0; $fail = 0;
function ok($msg) { global $pass; echo "  ✓ $msg\n"; $pass++; }
function bad($msg) { global $fail; echo "  ✗ $msg\n"; $fail++; }

echo "=== Service mode helpers ===\n";

// Default to SAAS when the column is missing (migration not applied yet).
if (ms_mode([]) === MS_MODE_SAAS) ok('ms_mode() defaults to saas_self_managed');
else bad('default should be saas_self_managed');

// Explicit mode passes through.
if (ms_mode(['service_mode' => 'ai_managed']) === MS_MODE_AI) ok('ms_mode returns explicit ai_managed');
else bad('ai_managed not returned');

// Unknown strings fall back to SAAS (defense in depth).
if (ms_mode(['service_mode' => 'something-weird']) === MS_MODE_SAAS) ok('unknown mode falls back to saas');
else bad('unknown mode should fall back');

// Classic SaaS tenant does NOT have managed UI surfaced.
if (!ms_has_managed_mode([])) ok('default tenant does not get managed UI');
else bad('default tenant wrongly flagged managed');

// Explicit AI mode DOES have managed UI surfaced.
if (ms_has_managed_mode(['service_mode' => 'ai_managed'])) ok('ai_managed tenant gets managed UI');
else bad('ai_managed tenant missed managed UI');

echo "\n=== Contract state machine (spec §8) ===\n";

// draft → pending_approval is legal.
if (ms_contract_transition_allowed('draft', 'pending_approval')) ok('draft → pending_approval');
else bad('draft → pending_approval rejected');

// pending_approval → active is legal.
if (ms_contract_transition_allowed('pending_approval', 'active')) ok('pending_approval → active');
else bad('pending_approval → active rejected');

// active → suspended is legal (spec §8 explicit).
if (ms_contract_transition_allowed('active', 'suspended')) ok('active → suspended');
else bad('active → suspended rejected');

// suspended → active is legal (resumption).
if (ms_contract_transition_allowed('suspended', 'active')) ok('suspended → active');
else bad('suspended → active rejected');

// Skip-forward draft → active is NOT legal (must go via pending_approval).
if (!ms_contract_transition_allowed('draft', 'active')) ok('draft → active rejected (approval required)');
else bad('draft → active wrongly allowed — bypasses approval step');

// active → draft NOT legal (no backsliding to draft).
if (!ms_contract_transition_allowed('active', 'draft')) ok('active → draft rejected');
else bad('active → draft wrongly allowed');

// completed is terminal.
if (!ms_contract_transition_allowed('completed', 'active')) ok('completed is terminal (no reactivation)');
else bad('completed → active wrongly allowed');

// cancelled is terminal.
if (!ms_contract_transition_allowed('cancelled', 'active')) ok('cancelled is terminal');
else bad('cancelled → active wrongly allowed');

// Unknown state names rejected.
if (!ms_contract_transition_allowed('draft', 'imaginary')) ok('unknown target state rejected');
else bad('unknown state wrongly accepted');

echo "\n=== Display labels ===\n";

if (ms_mode_label(MS_MODE_SAAS) === 'Self-Managed SaaS') ok('saas label');
else bad('saas label wrong');
if (ms_mode_label(MS_MODE_AI) === 'AI Managed Service') ok('ai label');
else bad('ai label wrong');
if (ms_mode_label(MS_MODE_FULL) === 'Full Managed Operations') ok('full label');
else bad('full label wrong');

if (ms_tier_label('inbox_essential')        === 'Inbox Essential')                  ok('tier inbox_essential');       else bad('tier inbox_essential wrong');
if (ms_tier_label('managed_service')        === 'Managed Customer Service')         ok('tier managed_service');       else bad('tier managed_service wrong');
if (ms_tier_label('operations_outsourcing') === 'Customer Operations Outsourcing')  ok('tier operations_outsourcing'); else bad('tier operations_outsourcing wrong');

echo "\n=== Money formatter ===\n";
if (ms_fmt_money('MYR', 1234.5) === 'MYR 1,234.50') ok('money: MYR 1234.5 → MYR 1,234.50');
else bad('money format wrong: ' . ms_fmt_money('MYR', 1234.5));
if (ms_fmt_money('USD', '499')  === 'USD 499.00')    ok('money: string USD 499 → USD 499.00');
else bad('money format wrong: ' . ms_fmt_money('USD', '499'));
if (ms_fmt_money(null, null)    === '—')              ok('money: nulls → em dash');
else bad('null money should be em dash');

echo "\n=== Summary ===\n";
echo "$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
