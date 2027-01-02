<?php
/**
 * inc/managed_service.php — Phase 1A foundation helper.
 *
 * The feature-flag primitive for the Inbox 2.0 managed-service layer.
 * Every managed-service page and code path gates on these helpers so
 * existing SaaS tenants (service_mode='saas_self_managed') keep the
 * classic Inbox experience unchanged — the spec §3 non-negotiable.
 *
 * Service modes (companies.service_mode, migration phase70):
 *   saas_self_managed  default for every existing tenant; classic SaaS
 *   ai_managed         AiServe manages AI / knowledge / QA / reporting
 *   full_managed_ops   AiServe also provides human operational coverage
 *
 * A contract (phase71) does not change service_mode automatically.
 * Mode changes are deliberate platform-admin actions, not a side
 * effect of signing a contract — per spec §6 "Changing a managed
 * service contract must not unexpectedly change existing software
 * entitlements."
 *
 * Reads are cheap: service_mode lives on companies which is already
 * loaded on every authenticated request via inc/auth.php. No extra
 * query per page.
 */

require_once __DIR__ . '/helpers.php';

// -----------------------------------------------------------------
// Modes
// -----------------------------------------------------------------

const MS_MODE_SAAS  = 'saas_self_managed';
const MS_MODE_AI    = 'ai_managed';
const MS_MODE_FULL  = 'full_managed_ops';

const MS_MODES_ALL  = [MS_MODE_SAAS, MS_MODE_AI, MS_MODE_FULL];

/**
 * Current service mode for a workspace. Defaults to the safe SAAS
 * mode if the column is missing (migration not yet applied) or the
 * row lacks the field.
 */
function ms_mode(array $company): string
{
    $v = (string)($company['service_mode'] ?? MS_MODE_SAAS);
    return in_array($v, MS_MODES_ALL, true) ? $v : MS_MODE_SAAS;
}

/**
 * Convenience: does this workspace get the managed-service UI at all?
 * True for ai_managed + full_managed_ops; false for classic SaaS.
 *
 * Every /admin/ managed-service page (/service_catalogue.php,
 * /service_contracts.php, /coc_dashboard.php, etc.) gates on this
 * at the top, so a classic SaaS super_admin who types the URL still
 * gets a clean 404 rather than a confusing empty page.
 */
function ms_has_managed_mode(array $company): bool
{
    return ms_mode($company) !== MS_MODE_SAAS;
}

function ms_has_full_ops(array $company): bool
{
    return ms_mode($company) === MS_MODE_FULL;
}

/**
 * Display label for the mode, used on dashboards + admin listings.
 */
function ms_mode_label(string $mode): string
{
    return match ($mode) {
        MS_MODE_AI   => 'AI Managed Service',
        MS_MODE_FULL => 'Full Managed Operations',
        default      => 'Self-Managed SaaS',
    };
}

// -----------------------------------------------------------------
// Catalogue accessors (migration phase70)
// -----------------------------------------------------------------

/**
 * Load an active catalogue package by slug. Returns null when missing
 * or retired. Callers that need draft rows should query directly.
 */
function ms_catalogue_by_slug(string $slug): ?array
{
    if ($slug === '') return null;
    $stmt = aiserve_db()->prepare(
        "SELECT * FROM service_catalogue
         WHERE slug = ? AND status IN ('draft','active') LIMIT 1"
    );
    $stmt->execute([$slug]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * All active packages, newest first. Used by the contract-create
 * page's package dropdown.
 */
function ms_catalogue_active(): array
{
    $stmt = aiserve_db()->query(
        "SELECT * FROM service_catalogue
         WHERE status = 'active'
         ORDER BY tier, name"
    );
    return $stmt->fetchAll() ?: [];
}

/**
 * Currently published version row for a package, or null if no
 * published version exists (package is new / all versions retired).
 */
function ms_package_current_version(int $packageId): ?array
{
    if ($packageId <= 0) return null;
    $stmt = aiserve_db()->prepare(
        "SELECT * FROM service_package_versions
         WHERE package_id = ? AND status = 'published'
           AND (effective_from IS NULL OR effective_from <= CURDATE())
           AND (effective_to   IS NULL OR effective_to   >= CURDATE())
         ORDER BY version DESC LIMIT 1"
    );
    $stmt->execute([$packageId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

// -----------------------------------------------------------------
// Display helpers
// -----------------------------------------------------------------

function ms_fmt_money(?string $currency, $amount): string
{
    if ($amount === null || $amount === '') return '—';
    $currency = $currency ?: 'MYR';
    return $currency . ' ' . number_format((float)$amount, 2);
}

function ms_tier_label(string $tier): string
{
    return match ($tier) {
        'inbox_essential'        => 'Inbox Essential',
        'managed_service'        => 'Managed Customer Service',
        'managed_sales'          => 'Managed Sales & Service',
        'operations_outsourcing' => 'Customer Operations Outsourcing',
        'custom'                 => 'Custom / Bespoke',
        default                  => ucwords(str_replace('_', ' ', $tier)),
    };
}

// -----------------------------------------------------------------
// Contract accessors + lifecycle (migration phase71)
// -----------------------------------------------------------------

const MS_CONTRACT_STATES = [
    'draft', 'pending_approval', 'active',
    'suspended', 'completed', 'cancelled',
];

const MS_CONTRACT_STATE_TRANSITIONS = [
    'draft'            => ['pending_approval', 'cancelled'],
    'pending_approval' => ['active', 'draft', 'cancelled'],
    'active'           => ['suspended', 'completed', 'cancelled'],
    'suspended'        => ['active', 'completed', 'cancelled'],
    'completed'        => [],
    'cancelled'        => [],
];

function ms_contract_by_id(int $id): ?array
{
    if ($id <= 0) return null;
    $stmt = aiserve_db()->prepare('SELECT * FROM service_contracts WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function ms_contract_by_number(string $number): ?array
{
    $stmt = aiserve_db()->prepare('SELECT * FROM service_contracts WHERE contract_number = ? LIMIT 1');
    $stmt->execute([$number]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Newest non-terminal contract for a workspace. Used by reporting
 * code that needs "the active agreement right now".
 */
function ms_active_contract_for_company(int $companyId): ?array
{
    if ($companyId <= 0) return null;
    $stmt = aiserve_db()->prepare(
        "SELECT * FROM service_contracts
         WHERE company_id = ? AND state IN ('active','suspended')
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([$companyId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/**
 * Is this state transition allowed by the lifecycle spec §8?
 */
function ms_contract_transition_allowed(string $from, string $to): bool
{
    if (!in_array($from, MS_CONTRACT_STATES, true)) return false;
    if (!in_array($to,   MS_CONTRACT_STATES, true)) return false;
    return in_array($to, MS_CONTRACT_STATE_TRANSITIONS[$from] ?? [], true);
}

/**
 * Build the immutable terms_snapshot JSON that's written into the
 * contract on activation. Pulls the published package version and
 * its entitlements into one JSON doc so reporting / dispute-handling
 * can read a single source of truth years later.
 */
function ms_build_terms_snapshot(int $contractId): array
{
    $c = ms_contract_by_id($contractId);
    if (!$c) return [];

    $db = aiserve_db();
    $snapshot = [
        'contract_id'            => (int)$c['id'],
        'contract_number'        => (string)$c['contract_number'],
        'company_id'             => (int)$c['company_id'],
        'package_id'             => (int)$c['package_id'],
        'effective_service_mode' => (string)$c['effective_service_mode'],
        'start_date'             => $c['start_date'],
        'end_date'               => $c['end_date'],
        'agreed_service_hours'   => $c['agreed_service_hours'],
        'renewal_date'           => $c['renewal_date'],
        'snapshot_taken_at'      => date('Y-m-d H:i:s'),
    ];

    // Package + version row.
    $pkg = $db->prepare('SELECT * FROM service_catalogue WHERE id = ? LIMIT 1');
    $pkg->execute([(int)$c['package_id']]);
    $snapshot['package'] = $pkg->fetch() ?: null;

    if (!empty($c['package_version_id'])) {
        $pv = $db->prepare('SELECT * FROM service_package_versions WHERE id = ? LIMIT 1');
        $pv->execute([(int)$c['package_version_id']]);
        $snapshot['package_version'] = $pv->fetch() ?: null;
    }

    // Current entitlements.
    $ent = $db->prepare(
        'SELECT entitlement_key, value_json, effective_from, effective_to
         FROM service_entitlements
         WHERE contract_id = ?'
    );
    $ent->execute([(int)$c['id']]);
    $snapshot['entitlements'] = $ent->fetchAll() ?: [];

    return $snapshot;
}

/**
 * Record one row in service_contract_versions — the audit trail.
 * Never silent-fails; caller decides what to do on exception.
 */
function ms_contract_log_version(int $contractId, string $state, ?array $snapshot, ?int $userId, string $note = ''): void
{
    $db = aiserve_db();
    $v  = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM service_contract_versions WHERE contract_id = ?');
    $v->execute([$contractId]);
    $nextVersion = (int)$v->fetchColumn();
    $db->prepare(
        'INSERT INTO service_contract_versions
            (contract_id, version, state, terms_snapshot, change_note, changed_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?)'
    )->execute([
        $contractId, $nextVersion, $state,
        $snapshot !== null ? json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        $note !== '' ? $note : null,
        $userId,
    ]);
}

/**
 * Transition a contract. On activation, pins the package version and
 * writes the terms_snapshot. Returns ['ok' => bool, 'error' => string].
 *
 * Deliberately does NOT change companies.service_mode — that's a
 * separate platform-admin decision per spec §6.
 */
function ms_contract_transition(int $contractId, string $toState, int $actorUserId, string $note = ''): array
{
    $c = ms_contract_by_id($contractId);
    if (!$c) return ['ok' => false, 'error' => 'Contract not found.'];

    $from = (string)$c['state'];
    if ($from === $toState) return ['ok' => true, 'error' => '']; // noop

    if (!ms_contract_transition_allowed($from, $toState)) {
        return ['ok' => false, 'error' => "Cannot transition from {$from} to {$toState}."];
    }

    $db = aiserve_db();
    try {
        $db->beginTransaction();

        $updates = ['state = ?'];
        $params  = [$toState];

        if ($toState === 'active') {
            // Pin the package version that's current right now.
            $cv = ms_package_current_version((int)$c['package_id']);
            if (!$cv) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'Cannot activate — no published package version exists.'];
            }
            $updates[] = 'package_version_id = ?';
            $params[]  = (int)$cv['id'];
            $updates[] = 'approved_by_user_id = ?';
            $params[]  = $actorUserId;
            $updates[] = 'approved_at = NOW()';

            // Default start_date if still NULL.
            if (empty($c['start_date'])) {
                $updates[] = 'start_date = CURDATE()';
            }
        }

        $params[] = $contractId;
        $db->prepare(
            'UPDATE service_contracts SET ' . implode(', ', $updates) . ' WHERE id = ?'
        )->execute($params);

        // Snapshot AFTER the update so the snapshot includes the just-pinned version.
        $snapshot = null;
        if ($toState === 'active') {
            $snapshot = ms_build_terms_snapshot($contractId);
            $db->prepare('UPDATE service_contracts SET terms_snapshot = ? WHERE id = ?')
               ->execute([json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $contractId]);
        }
        ms_contract_log_version($contractId, $toState, $snapshot, $actorUserId, $note);

        $db->commit();
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('[AiServe ms_contract_transition] ' . $e->getMessage());
        return ['ok' => false, 'error' => 'Database error during transition.'];
    }
}

/**
 * Assign a contract number suitable for invoices + audit trails.
 * Deterministic so a replayed create attempt doesn't burn numbers
 * (format: MS-<YYYY>-<companyId>-<seq>). Safe against concurrent
 * creates via the unique constraint on contract_number.
 */
function ms_next_contract_number(int $companyId): string
{
    $year = (int)date('Y');
    $db = aiserve_db();
    $max = $db->prepare(
        'SELECT MAX(id) FROM service_contracts WHERE company_id = ?'
    );
    $max->execute([$companyId]);
    $seq = ((int)$max->fetchColumn()) + 1;
    return sprintf('MS-%d-%d-%04d', $year, $companyId, $seq);
}

