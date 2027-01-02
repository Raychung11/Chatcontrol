<?php
/**
 * /admin/service_contracts.php — Inbox 2.0 Phase 1A
 *
 * Platform-admin page for the managed-service contract lifecycle.
 * Workspace admins never see this: the contract is our commercial
 * record with their workspace, not their own settings.
 *
 * Actions:
 *   - create draft contract against an active package
 *   - transition contract state (draft → pending_approval →
 *     active → suspended/completed/cancelled)
 *   - on transition to 'active', the package version is pinned and
 *     the terms_snapshot JSON is written — both immutable from then
 *
 * Non-destructive by design. Contracts are never deleted; the only
 * terminal states are 'completed' and 'cancelled'.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/managed_service.php';

$current_user = require_role(['super_admin']);
if (!is_platform_admin()) {
    http_response_code(403);
    exit('Forbidden — platform administrator only.');
}

$db  = aiserve_db();
$msg = '';
$err = '';

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'create_contract') {
        $companyId = (int)($_POST['company_id'] ?? 0);
        $packageId = (int)($_POST['package_id'] ?? 0);
        $mode      = (string)($_POST['effective_service_mode'] ?? 'ai_managed');
        $startRaw  = trim((string)($_POST['start_date']   ?? ''));
        $renewRaw  = trim((string)($_POST['renewal_date'] ?? ''));
        $hours     = trim((string)($_POST['agreed_service_hours'] ?? ''));
        $notes     = trim((string)($_POST['notes'] ?? ''));

        if ($companyId <= 0 || $packageId <= 0) {
            $err = 'Workspace and package are required.';
        } elseif (!in_array($mode, MS_MODES_ALL, true)) {
            $err = 'Unknown service mode.';
        } else {
            // Verify both exist + package is usable.
            $coChk = $db->prepare('SELECT id FROM companies WHERE id = ? LIMIT 1');
            $coChk->execute([$companyId]);
            $pkChk = $db->prepare("SELECT id, status FROM service_catalogue WHERE id = ? LIMIT 1");
            $pkChk->execute([$packageId]);
            if (!$coChk->fetchColumn()) {
                $err = 'Workspace not found.';
            } elseif (!($pk = $pkChk->fetch())) {
                $err = 'Package not found.';
            } elseif ($pk['status'] === 'retired') {
                $err = 'That package is retired — pick an active one.';
            } else {
                $number = ms_next_contract_number($companyId);
                try {
                    $db->prepare(
                        'INSERT INTO service_contracts
                            (contract_number, company_id, package_id, effective_service_mode,
                             start_date, renewal_date, agreed_service_hours,
                             notes, created_by_user_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    )->execute([
                        $number, $companyId, $packageId, $mode,
                        $startRaw ?: null, $renewRaw ?: null,
                        $hours ?: null,
                        $notes ?: null,
                        (int)$current_user['id'],
                    ]);
                    $newId = (int)$db->lastInsertId();
                    ms_contract_log_version($newId, 'draft', null,
                        (int)$current_user['id'], 'created');
                    $msg = 'Draft contract ' . $number . ' created.';
                    log_activity(0, (int)$current_user['id'], 'ms_contract_created',
                        'service_contracts', $newId, $number);
                } catch (PDOException $e) {
                    $err = 'Create failed: ' . $e->getMessage();
                }
            }
        }
    } elseif ($action === 'transition') {
        $id   = (int)($_POST['id']       ?? 0);
        $to   = (string)($_POST['to']    ?? '');
        $note = trim((string)($_POST['note'] ?? ''));
        $r = ms_contract_transition($id, $to, (int)$current_user['id'], $note);
        if ($r['ok']) {
            $msg = 'Contract moved to ' . $to . '.';
            log_activity(0, (int)$current_user['id'], 'ms_contract_transition',
                'service_contracts', $id, 'to=' . $to);
        } else {
            $err = $r['error'];
        }
    } elseif ($action === 'update_draft') {
        // Only allowed on draft/pending_approval — once active, terms are frozen.
        $id    = (int)($_POST['id'] ?? 0);
        $c     = ms_contract_by_id($id);
        if (!$c) {
            $err = 'Not found.';
        } elseif (!in_array($c['state'], ['draft','pending_approval'], true)) {
            $err = 'Cannot edit an active/terminal contract — suspend or cancel first.';
        } else {
            $hours = trim((string)($_POST['agreed_service_hours'] ?? ''));
            $renew = trim((string)($_POST['renewal_date'] ?? ''));
            $amId  = (int)($_POST['account_manager_user_id'] ?? 0);
            $notes = trim((string)($_POST['notes'] ?? ''));
            $db->prepare(
                'UPDATE service_contracts
                 SET agreed_service_hours = ?,
                     renewal_date = ?,
                     account_manager_user_id = ?,
                     notes = ?
                 WHERE id = ?'
            )->execute([
                $hours ?: null,
                $renew ?: null,
                $amId > 0 ? $amId : null,
                $notes ?: null,
                $id,
            ]);
            $msg = 'Draft updated.';
        }
    }
}

// Listings.
$stateFilter = (string)($_GET['state'] ?? '');
$where = []; $params = [];
if ($stateFilter !== '' && in_array($stateFilter, MS_CONTRACT_STATES, true)) {
    $where[] = 'c.state = ?';
    $params[] = $stateFilter;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$rowsStmt = $db->prepare(
    "SELECT c.*, co.name AS company_name, co.slug AS company_slug,
            sc.name AS package_name, sc.tier AS package_tier
     FROM service_contracts c
     INNER JOIN companies co ON co.id = c.company_id
     INNER JOIN service_catalogue sc ON sc.id = c.package_id
     $whereSql
     ORDER BY FIELD(c.state,'active','suspended','pending_approval','draft','completed','cancelled'),
              c.id DESC
     LIMIT 300"
);
$rowsStmt->execute($params);
$contracts = $rowsStmt->fetchAll() ?: [];

// Dropdown data.
$companies = $db->query('SELECT id, name, slug FROM companies ORDER BY name')->fetchAll() ?: [];
$packages  = $db->query("SELECT id, name, slug, status FROM service_catalogue WHERE status IN ('draft','active') ORDER BY name")->fetchAll() ?: [];

layout_start($current_user, 'Service contracts', 'service_contracts');
?>

<style>
  .con-page { max-width: 1200px; }
  .con-hero { background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px;
              padding:16px 18px; margin-bottom:18px; }
  .con-hero h3 { margin: 0 0 6px 0; }
  .con-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 14px; }
  .con-grid label.full { grid-column: 1 / -1; }
  @media (max-width: 640px) { .con-grid { grid-template-columns: 1fr; } }
  .con-table { width: 100%; border-collapse: collapse; margin-top: 14px; }
  .con-table th, .con-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9;
                                  font-size: 13.5px; vertical-align: top; }
  .con-table th { background: #f8fafc; text-align: left; font-weight: 600;
                  font-size: 12px; text-transform: uppercase; letter-spacing: .3px; }
  .state-chip { display:inline-block; padding:1px 8px; border-radius:10px; font-size:11.5px; font-weight:600; }
  .state-draft            { background:#e0e7ff; color:#3730a3; }
  .state-pending_approval { background:#fef3c7; color:#78350f; }
  .state-active           { background:#dcfce7; color:#14532d; }
  .state-suspended        { background:#fed7aa; color:#9a3412; }
  .state-completed        { background:#e2e8f0; color:#334155; }
  .state-cancelled        { background:#fee2e2; color:#b91c1c; }
  .con-edit { display:none; background:#f8fafc; border-radius:8px; padding:12px 14px; margin-top:8px; }
  .con-edit.open { display:block; }
  .con-filters { margin-top:12px; margin-bottom:6px; }
</style>

<div class="con-page">
  <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
  <?php if ($msg): ?><div class="alert alert-ok"><?= e($msg) ?></div><?php endif; ?>

  <div class="con-hero">
    <h3>📑 Service contracts</h3>
    <p>
      The commercial record for every managed-service workspace. One row per
      signed agreement. <strong>Contract activation pins the package version</strong>
      and writes an immutable <code>terms_snapshot</code> — later catalogue
      price changes do not alter the agreed commercial terms.
    </p>
    <p class="muted small" style="margin:6px 0 0 0;">
      Contracts are <strong>never deleted</strong>. Terminal states are <code>completed</code> or
      <code>cancelled</code>. Audit trail lives in <code>service_contract_versions</code>.
    </p>
  </div>

  <details>
    <summary><strong>➕ New contract (draft)</strong></summary>
    <form method="post" style="margin-top:12px; padding:12px 14px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_contract">
      <div class="con-grid">
        <label>Workspace
          <select name="company_id" required>
            <option value="">— pick —</option>
            <?php foreach ($companies as $co): ?>
              <option value="<?= (int)$co['id'] ?>"><?= e((string)$co['name']) ?> <small class="muted">(<?= e((string)$co['slug']) ?>)</small></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Package
          <select name="package_id" required>
            <option value="">— pick —</option>
            <?php foreach ($packages as $pk): ?>
              <option value="<?= (int)$pk['id'] ?>"><?= e((string)$pk['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Effective service mode
          <select name="effective_service_mode">
            <option value="ai_managed" selected>AI Managed Service</option>
            <option value="full_managed_ops">Full Managed Operations</option>
            <option value="saas_self_managed">Self-managed SaaS</option>
          </select>
        </label>
        <label>Start date
          <input type="date" name="start_date">
        </label>
        <label>Renewal date
          <input type="date" name="renewal_date">
        </label>
        <label>Agreed service hours <small class="muted">free text, SLA engine (Phase 1C) parses a structured form</small>
          <input type="text" name="agreed_service_hours" maxlength="255" placeholder="Mon-Fri 9-18 Asia/Kuala_Lumpur">
        </label>
        <label class="full">Notes
          <textarea name="notes" rows="2"></textarea>
        </label>
      </div>
      <div style="margin-top:10px;">
        <button type="submit" class="btn btn-primary">Create draft</button>
      </div>
    </form>
  </details>

  <form method="get" class="con-filters">
    <label>Filter state:
      <select name="state" onchange="this.form.submit()">
        <option value="">— all —</option>
        <?php foreach (MS_CONTRACT_STATES as $s): ?>
          <option value="<?= $s ?>" <?= $stateFilter === $s ? 'selected' : '' ?>><?= $s ?></option>
        <?php endforeach; ?>
      </select>
    </label>
  </form>

  <?php if (!$contracts): ?>
    <div class="alert alert-info">No contracts found for this filter.</div>
  <?php else: ?>
    <table class="con-table">
      <thead>
        <tr>
          <th>Contract</th>
          <th>Workspace</th>
          <th>Package</th>
          <th>Mode</th>
          <th>State</th>
          <th>Period</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($contracts as $c): ?>
        <tr>
          <td><code><?= e((string)$c['contract_number']) ?></code></td>
          <td>
            <strong><?= e((string)$c['company_name']) ?></strong>
            <div class="muted small"><?= e((string)$c['company_slug']) ?></div>
          </td>
          <td>
            <?= e((string)$c['package_name']) ?>
            <div class="muted small">
              <?= e(ms_tier_label((string)$c['package_tier'])) ?>
              <?php if ($c['package_version_id']): ?> · v pinned<?php endif; ?>
            </div>
          </td>
          <td><?= e(ms_mode_label((string)$c['effective_service_mode'])) ?></td>
          <td><span class="state-chip state-<?= e((string)$c['state']) ?>"><?= e((string)$c['state']) ?></span></td>
          <td class="muted small">
            <?= $c['start_date'] ? e((string)$c['start_date']) : '—' ?>
            <?php if ($c['renewal_date']): ?>
              <br>renew: <?= e((string)$c['renewal_date']) ?>
            <?php endif; ?>
          </td>
          <td><button type="button" class="btn btn-secondary" data-edit="<?= (int)$c['id'] ?>">Manage</button></td>
        </tr>
        <tr>
          <td colspan="7" style="padding:0;">
            <div class="con-edit" id="con-edit-<?= (int)$c['id'] ?>">
              <h4 style="margin:0 0 6px 0;">Transitions</h4>
              <?php
                $allowed = MS_CONTRACT_STATE_TRANSITIONS[$c['state']] ?? [];
                if (!$allowed): ?>
                <p class="muted small">Terminal state — no transitions.</p>
              <?php else: ?>
                <form method="post" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="transition">
                  <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                  <label>Move to
                    <select name="to" required>
                      <option value="">—</option>
                      <?php foreach ($allowed as $to): ?>
                        <option value="<?= $to ?>"><?= $to ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label>Note <input type="text" name="note" maxlength="255" placeholder="optional"></label>
                  <button type="submit" class="btn btn-primary">Apply</button>
                </form>
              <?php endif; ?>

              <?php if (in_array($c['state'], ['draft','pending_approval'], true)): ?>
                <hr style="margin:14px 0; border:none; border-top:1px solid #e5e7eb;">
                <h4 style="margin:0 0 6px 0;">Edit draft details</h4>
                <form method="post">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="update_draft">
                  <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                  <div class="con-grid">
                    <label>Renewal date<input type="date" name="renewal_date" value="<?= e((string)($c['renewal_date'] ?? '')) ?>"></label>
                    <label>Account manager user ID<input type="number" name="account_manager_user_id" value="<?= (int)($c['account_manager_user_id'] ?? 0) ?>" min="0"></label>
                    <label class="full">Agreed service hours<input type="text" name="agreed_service_hours" value="<?= e((string)($c['agreed_service_hours'] ?? '')) ?>" maxlength="255"></label>
                    <label class="full">Notes<textarea name="notes" rows="2"><?= e((string)($c['notes'] ?? '')) ?></textarea></label>
                  </div>
                  <div style="margin-top:10px;">
                    <button type="submit" class="btn btn-primary">Save draft</button>
                  </div>
                </form>
              <?php elseif ($c['state'] === 'active' && $c['terms_snapshot']): ?>
                <hr style="margin:14px 0; border:none; border-top:1px solid #e5e7eb;">
                <h4 style="margin:0 0 6px 0;">Pinned commercial terms <span class="muted small">(immutable)</span></h4>
                <details>
                  <summary>Show snapshot JSON</summary>
                  <pre style="background:#0f172a; color:#e2e8f0; padding:10px; border-radius:8px; max-height:300px; overflow:auto; font-size:11.5px;"><?= e((string)$c['terms_snapshot']) ?></pre>
                </details>
              <?php endif; ?>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<script>
  document.querySelectorAll('[data-edit]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const id = btn.getAttribute('data-edit');
      const panel = document.getElementById('con-edit-' + id);
      if (panel) panel.classList.toggle('open');
    });
  });
</script>

<?php layout_end(); ?>
