<?php
/**
 * /admin/ops_assignments.php — Operator ↔ workspace assignments (Phase 1B).
 *
 * Platform-admin only. Chooses which AiServe staff are authorised to
 * work on which customer workspaces, in what operator role. Writing
 * a row here also flips users.is_operator_staff = 1 so the person
 * gets COC access on their next request.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/ops_center.php';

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
    if ($action === 'assign') {
        $opUserId   = (int)($_POST['operator_user_id']     ?? 0);
        $companyId  = (int)($_POST['workspace_company_id'] ?? 0);
        $role       = (string)($_POST['operator_role']     ?? '');
        $opts = [
            'is_primary'          => !empty($_POST['is_primary']) ? 1 : 0,
            'languages'           => trim((string)($_POST['languages']  ?? '')),
            'max_concurrent_cases'=> (int)($_POST['max_concurrent_cases'] ?? 0),
            'notes'               => trim((string)($_POST['notes'] ?? '')),
        ];
        if ($opUserId <= 0 || $companyId <= 0) {
            $err = 'Operator and workspace are required.';
        } else {
            $r = ops_assign($opUserId, $companyId, $role, (int)$current_user['id'], $opts);
            if ($r['ok']) {
                $msg = $r['updated']
                    ? 'Existing assignment updated.'
                    : 'Operator assigned to workspace.';
                log_activity(0, (int)$current_user['id'], 'ops_assigned',
                    'operator_workspace_assignments', (int)$r['id'],
                    sprintf('operator=%d workspace=%d role=%s', $opUserId, $companyId, $role));
            } else {
                $err = $r['error'];
            }
        }
    } elseif ($action === 'unassign') {
        $id = (int)($_POST['id'] ?? 0);
        ops_unassign($id, (int)$current_user['id']);
        $msg = 'Assignment ended.';
        log_activity(0, (int)$current_user['id'], 'ops_unassigned',
            'operator_workspace_assignments', $id);
    }
}

// All active assignments.
$rows = $db->query(
    'SELECT owa.*, u.name AS operator_name, u.email AS operator_email,
            co.name AS workspace_name, co.slug AS workspace_slug
     FROM operator_workspace_assignments owa
     INNER JOIN users u      ON u.id  = owa.operator_user_id
     INNER JOIN companies co ON co.id = owa.workspace_company_id
     WHERE owa.unassigned_at IS NULL
     ORDER BY co.name, owa.operator_role, u.name'
)->fetchAll() ?: [];

// Dropdown data. Operators are any active user — assigning them flips
// is_operator_staff; this lets us staff up from the existing user pool.
$operators = $db->query(
    "SELECT id, name, email, is_operator_staff
     FROM users WHERE status = 'active' ORDER BY is_operator_staff DESC, name LIMIT 500"
)->fetchAll() ?: [];
// Workspaces that are candidates — only those with a managed service_mode.
$workspaces = $db->query(
    "SELECT id, name, slug FROM companies
     WHERE service_mode IN ('ai_managed','full_managed_ops')
     ORDER BY name"
)->fetchAll() ?: [];

layout_start($current_user, 'Operator assignments', 'ops_assignments');
?>

<style>
  .oa { max-width: 1100px; }
  .oa-hero { background:#f8fafc; border:1px solid #e5e7eb; border-radius:10px;
              padding:14px 16px; margin-bottom: 14px; }
  .oa-grid { display:grid; grid-template-columns: 1fr 1fr; gap: 10px 14px; }
  .oa-grid label.full { grid-column: 1 / -1; }
  @media (max-width: 640px) { .oa-grid { grid-template-columns: 1fr; } }
  .oa-table { width: 100%; border-collapse: collapse; margin-top: 14px; }
  .oa-table th, .oa-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9;
                                font-size: 13.5px; vertical-align: top; }
  .oa-table th { text-align:left; background:#f8fafc; font-weight:600;
                  font-size:12px; text-transform: uppercase; letter-spacing:.3px; }
  .chip { display:inline-block; padding:1px 8px; border-radius:10px; font-size:11.5px; }
  .chip.primary { background:#dcfce7; color:#14532d; }
  .chip.role    { background:#eef2ff; color:#4338ca; }
</style>

<div class="oa">
  <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
  <?php if ($msg): ?><div class="alert alert-ok"><?= e($msg) ?></div><?php endif; ?>

  <div class="oa-hero">
    <h3 style="margin:0 0 6px 0;">Operator ↔ workspace assignments</h3>
    <p class="muted small" style="margin:0;">
      Assigning a user to a managed workspace flips
      <code>users.is_operator_staff = 1</code> so they immediately
      get Operations Centre access. A person can be an
      <em>account_manager</em> on one workspace and a <em>qa_reviewer</em>
      on another — one row per (operator, workspace, role).
    </p>
  </div>

  <details>
    <summary><strong>➕ New assignment</strong></summary>
    <form method="post" style="margin-top:12px; padding:12px 14px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="assign">
      <div class="oa-grid">
        <label>Operator
          <select name="operator_user_id" required>
            <option value="">— pick —</option>
            <?php foreach ($operators as $op): ?>
              <option value="<?= (int)$op['id'] ?>">
                <?= e((string)$op['name']) ?>
                <?php if ((int)$op['is_operator_staff'] === 1): ?> ✓<?php endif; ?>
                <?php if (!empty($op['email'])): ?> <small>&lt;<?= e((string)$op['email']) ?>&gt;</small><?php endif; ?>
              </option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Workspace
          <select name="workspace_company_id" required>
            <option value="">— pick —</option>
            <?php foreach ($workspaces as $wo): ?>
              <option value="<?= (int)$wo['id'] ?>"><?= e((string)$wo['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Operator role
          <select name="operator_role" required>
            <?php foreach (OPS_ROLES as $r): ?>
              <option value="<?= $r ?>"<?= $r === 'customer_ops_specialist' ? ' selected' : '' ?>><?= e(ops_role_label($r)) ?></option>
            <?php endforeach; ?>
          </select>
        </label>
        <label>Max concurrent cases
          <input type="number" name="max_concurrent_cases" min="0">
        </label>
        <label>Languages <small class="muted">CSV, BCP-47 — e.g. en,ms,zh</small>
          <input type="text" name="languages" maxlength="120" placeholder="en,ms">
        </label>
        <label>
          <input type="checkbox" name="is_primary" value="1"> Primary contact for this workspace
        </label>
        <label class="full">Notes<textarea name="notes" rows="2" maxlength="500"></textarea></label>
      </div>
      <div style="margin-top:10px;">
        <button type="submit" class="btn btn-primary">Assign</button>
      </div>
    </form>
  </details>

  <?php if (!$rows): ?>
    <div class="alert alert-info" style="margin-top:14px;">
      No active assignments yet. Add one above.
    </div>
  <?php else: ?>
    <table class="oa-table">
      <thead>
        <tr>
          <th>Workspace</th>
          <th>Operator</th>
          <th>Role</th>
          <th>Flags</th>
          <th>Since</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td>
            <strong><?= e((string)$r['workspace_name']) ?></strong>
            <div class="muted small"><?= e((string)$r['workspace_slug']) ?></div>
          </td>
          <td>
            <?= e((string)$r['operator_name']) ?>
            <div class="muted small"><?= e((string)$r['operator_email']) ?></div>
          </td>
          <td><span class="chip role"><?= e(ops_role_label((string)$r['operator_role'])) ?></span></td>
          <td>
            <?php if ((int)$r['is_primary'] === 1): ?><span class="chip primary">primary</span><?php endif; ?>
            <?php if (!empty($r['languages'])): ?> <span class="muted small"><?= e((string)$r['languages']) ?></span><?php endif; ?>
          </td>
          <td class="muted small"><?= e((string)$r['assigned_at']) ?></td>
          <td>
            <form method="post" onsubmit="return confirm('End this assignment? The operator loses access to this workspace immediately.');">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="unassign">
              <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
              <button type="submit" class="btn btn-danger">End</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php layout_end(); ?>
