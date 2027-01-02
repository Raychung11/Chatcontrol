<?php
/**
 * /admin/ops_queues.php — Operational queue viewer (Phase 1B).
 *
 * One page, 10 queues via ?queue=<slug>. Saves us from 10 parallel
 * admin pages that would all do the same thing minus a WHERE clause.
 * Scoped to ops_visible_company_ids($user) so operators only see
 * cases from workspaces they're assigned to.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/ops_center.php';

$current_user = require_role(['super_admin', 'manager', 'agent']);
if (!is_platform_admin() && empty($current_user['is_operator_staff'])) {
    http_response_code(403);
    exit('Forbidden — staff only.');
}

$visible = ops_visible_company_ids($current_user);

$queue = (string)($_GET['queue'] ?? 'unassigned');
if (!isset(OPS_QUEUES[$queue])) $queue = 'unassigned';

$msg = '';
$err = '';

// Case transition POSTs.
if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $caseId = (int)($_POST['case_id'] ?? 0);

    // Defensive: verify the case belongs to a workspace we can see.
    $caseCo = aiserve_db()->prepare('SELECT company_id FROM service_cases WHERE id = ? LIMIT 1');
    $caseCo->execute([$caseId]);
    $caseCompanyId = (int)$caseCo->fetchColumn();
    if ($caseCompanyId > 0 && !in_array($caseCompanyId, $visible, true)) {
        http_response_code(403);
        exit('Forbidden — case not in your scope.');
    }

    if ($action === 'transition') {
        $to = (string)($_POST['to'] ?? '');
        $note = trim((string)($_POST['note'] ?? ''));
        $r = case_transition($caseId, $to, (int)$current_user['id'], $note);
        if ($r['ok']) $msg = 'Case moved to ' . $to . '.';
        else          $err = $r['error'];
    } elseif ($action === 'priority') {
        $p = (string)($_POST['priority'] ?? 'normal');
        $r = case_set_priority($caseId, $p, (int)$current_user['id']);
        if ($r['ok']) $msg = 'Priority updated.';
        else          $err = $r['error'];
    } elseif ($action === 'claim') {
        // Self-assign — the acting user becomes the operator. Only
        // valid if the current user is assigned to that workspace.
        $r = case_assign_operator($caseId, (int)$current_user['id'], (int)$current_user['id']);
        if ($r['ok']) $msg = 'Case claimed.';
        else          $err = $r['error'];
    }
}

$cases = ops_queue_cases($queue, $visible, 200);
$counts = [];
foreach (OPS_QUEUES as $slug => $def) {
    $counts[$slug] = ops_queue_count($slug, $visible);
}

layout_start($current_user, 'Operational queues', 'ops_queues');
?>

<style>
  .oq { max-width: 1200px; }
  .oq-tabs { display:flex; flex-wrap:wrap; gap:6px; margin-bottom: 14px; }
  .oq-tab {
    padding: 6px 10px; border: 1px solid #e5e7eb; border-radius: 999px;
    text-decoration: none; color: #334155; font-size: 12.5px; background: #fff;
  }
  .oq-tab.active { background: #1e293b; color: #fff; border-color: #1e293b; }
  .oq-tab .c {
    display:inline-block; margin-left:4px; padding:0 6px; border-radius: 10px;
    background: #e2e8f0; color:#334155; font-weight: 700; font-size: 11px;
  }
  .oq-tab.active .c { background: #fff; color:#1e293b; }
  .case-table { width: 100%; border-collapse: collapse; margin-top: 8px; }
  .case-table th, .case-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9;
                                    font-size: 13px; vertical-align: top; }
  .case-table th { text-align:left; background:#f8fafc; font-weight:600; font-size:12px;
                    text-transform: uppercase; letter-spacing: .3px; }
  .chip { display:inline-block; padding:1px 8px; border-radius:10px; font-size:11.5px; font-weight:600; }
  .p-urgent { background:#fee2e2; color:#b91c1c; }
  .p-high   { background:#ffedd5; color:#9a3412; }
  .p-normal { background:#e0e7ff; color:#3730a3; }
  .p-low    { background:#e2e8f0; color:#475569; }
  .state-new, .state-triaged          { background:#e0e7ff; color:#3730a3; }
  .state-assigned, .state-in_progress { background:#dbeafe; color:#1e40af; }
  .state-waiting_customer, .state-waiting_client, .state-waiting_external
                                      { background:#fef3c7; color:#78350f; }
  .state-resolved                     { background:#dcfce7; color:#14532d; }
  .state-closed                       { background:#e2e8f0; color:#334155; }
  .sla-ok   { color:#64748b; font-size:11.5px; }
  .sla-warn { color:#b45309; font-weight:600; font-size:11.5px; }
  .sla-bad  { color:#b91c1c; font-weight:700;  font-size:11.5px; }
  .case-edit { display:none; margin-top:6px; background:#f8fafc; border-radius:8px; padding:8px 10px; }
  .case-edit.open { display:block; }
</style>

<div class="oq">
  <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
  <?php if ($msg): ?><div class="alert alert-ok"><?= e($msg) ?></div><?php endif; ?>

  <div class="oq-tabs">
    <?php foreach (OPS_QUEUES as $slug => $def): ?>
      <a class="oq-tab <?= $slug === $queue ? 'active' : '' ?>"
         href="/admin/ops_queues.php?queue=<?= e($slug) ?>">
        <?= e($def['label']) ?>
        <span class="c"><?= (int)$counts[$slug] ?></span>
      </a>
    <?php endforeach; ?>
  </div>

  <h3 style="margin: 0 0 6px 0;"><?= e(OPS_QUEUES[$queue]['label']) ?></h3>

  <?php if (!$cases): ?>
    <div class="alert alert-info">Queue empty.</div>
  <?php else: ?>
    <table class="case-table">
      <thead>
        <tr>
          <th>Case</th>
          <th>Workspace</th>
          <th>State</th>
          <th>Priority</th>
          <th>SLA</th>
          <th>Created</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($cases as $c):
        $slaCls = 'sla-ok';
        $slaLbl = '—';
        if ($c['sla_deadline']) {
          $ts = strtotime((string)$c['sla_deadline']);
          $diff = $ts - time();
          if ($diff < 0)              { $slaCls = 'sla-bad';  $slaLbl = 'BREACHED ' . relative_time((string)$c['sla_deadline']) . ' ago'; }
          elseif ($diff < 30*60)      { $slaCls = 'sla-warn'; $slaLbl = 'due in ' . (int)floor($diff/60) . ' min'; }
          else                        { $slaLbl = 'due in ' . (int)floor($diff/60) . ' min'; }
        }
      ?>
        <tr>
          <td>
            <strong><?= e((string)($c['title'] ?? '(no title)')) ?></strong>
            <div class="muted small">#<?= (int)$c['id'] ?>
              <?php if (!empty($c['category'])): ?> · <?= e((string)$c['category']) ?><?php endif; ?>
            </div>
          </td>
          <td>
            <?= e((string)$c['company_name']) ?>
            <div class="muted small"><?= e((string)$c['company_slug']) ?></div>
          </td>
          <td><span class="chip state-<?= e((string)$c['state']) ?>"><?= e((string)$c['state']) ?></span></td>
          <td><span class="chip p-<?= e((string)$c['priority']) ?>"><?= e((string)$c['priority']) ?></span></td>
          <td class="<?= $slaCls ?>"><?= e($slaLbl) ?></td>
          <td class="muted small"><?= e(relative_time((string)$c['created_at'])) ?> ago</td>
          <td><button type="button" class="btn btn-secondary" data-edit="<?= (int)$c['id'] ?>">Manage</button></td>
        </tr>
        <tr>
          <td colspan="7" style="padding: 0;">
            <div class="case-edit" id="case-edit-<?= (int)$c['id'] ?>">
              <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <?php if (empty($c['assigned_operator_user_id'])): ?>
                  <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="claim">
                    <input type="hidden" name="case_id" value="<?= (int)$c['id'] ?>">
                    <button type="submit" class="btn btn-primary">Claim this case</button>
                  </form>
                <?php endif; ?>

                <?php $allowed = CASE_STATE_TRANSITIONS[$c['state']] ?? []; ?>
                <?php if ($allowed): ?>
                  <form method="post" style="display:flex; gap:6px; align-items:center;">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="transition">
                    <input type="hidden" name="case_id" value="<?= (int)$c['id'] ?>">
                    <label>Move to
                      <select name="to" required>
                        <option value="">—</option>
                        <?php foreach ($allowed as $to): ?>
                          <option value="<?= $to ?>"><?= $to ?></option>
                        <?php endforeach; ?>
                      </select>
                    </label>
                    <input type="text" name="note" placeholder="note (optional)" maxlength="255" style="width:200px;">
                    <button type="submit" class="btn btn-primary">Apply</button>
                  </form>
                <?php endif; ?>

                <form method="post" style="display:flex; gap:6px; align-items:center;">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="priority">
                  <input type="hidden" name="case_id" value="<?= (int)$c['id'] ?>">
                  <label>Priority
                    <select name="priority">
                      <?php foreach (CASE_PRIORITIES as $p): ?>
                        <option value="<?= $p ?>" <?= $p === $c['priority'] ? 'selected' : '' ?>><?= $p ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <button type="submit" class="btn">Save priority</button>
                </form>
              </div>

              <?php if (!empty($c['ai_summary'])): ?>
                <details style="margin-top:8px;">
                  <summary>AI summary</summary>
                  <pre style="background:#fff; padding:10px; border-radius:6px; border:1px solid #e5e7eb; white-space:pre-wrap; font-size:12.5px;"><?= e((string)$c['ai_summary']) ?></pre>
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
      const panel = document.getElementById('case-edit-' + id);
      if (panel) panel.classList.toggle('open');
    });
  });
</script>

<?php layout_end(); ?>
