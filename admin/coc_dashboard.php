<?php
/**
 * /admin/coc_dashboard.php — Customer Operations Centre (Phase 1B).
 *
 * The central view platform admins + assigned operators use to
 * supervise every managed-service workspace at once. All counts are
 * scoped to ops_visible_company_ids($user) so an operator only sees
 * their assigned workspaces, never more.
 *
 * Shows the 14 metrics from spec §9 as stat tiles, then the top 10
 * queues as a summary table linking to the full queue view.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/ops_center.php';

$current_user = require_role(['super_admin', 'manager', 'agent']);

// Must be platform admin OR an operator_staff user. Regular workspace
// users never land here (the sidebar link isn't shown to them either).
if (!is_platform_admin() && empty($current_user['is_operator_staff'])) {
    http_response_code(403);
    exit('Forbidden — Customer Operations Centre is staff-only.');
}

$visible = ops_visible_company_ids($current_user);
$metrics = ops_dashboard_snapshot($visible);

layout_start($current_user, 'Operations Centre', 'coc_dashboard');
?>

<style>
  .coc { max-width: 1200px; }
  .coc-header { margin-bottom: 14px; }
  .coc-header p { margin: 2px 0; color: #475569; }
  .coc-empty {
    background:#fef3c7; border:1px solid #fde68a; border-radius:10px;
    padding:16px 18px; color:#78350f;
  }
  .stat-grid {
    display: grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
    gap: 10px; margin-bottom: 18px;
  }
  .stat-tile {
    background:#fff; border:1px solid #e5e7eb; border-radius:10px;
    padding:12px 14px;
  }
  .stat-tile .n {
    font-size: 26px; font-weight: 700; color:#0f172a; line-height: 1.1;
  }
  .stat-tile .lbl { color:#64748b; font-size: 12px; margin-top: 4px; text-transform: uppercase; letter-spacing: .3px; }
  .stat-tile.warn .n { color:#b45309; }
  .stat-tile.bad  .n { color:#b91c1c; }
  .stat-tile.good .n { color:#15803d; }

  .q-table { width:100%; border-collapse: collapse; margin-top: 8px; }
  .q-table th, .q-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9;
                              font-size: 13.5px; }
  .q-table th { text-align:left; background:#f8fafc; font-weight:600; font-size:12px;
                text-transform: uppercase; letter-spacing: .3px; }
  .q-count { font-weight: 700; color:#0f172a; }
  .q-count.bad { color:#b91c1c; }
  .q-count.warn { color:#b45309; }
  .q-link { color:#2563eb; text-decoration:none; }
  .q-link:hover { text-decoration: underline; }
</style>

<div class="coc">
  <div class="coc-header">
    <p>
      <?= (int)count($visible) ?>
      managed workspace<?= count($visible) === 1 ? '' : 's' ?> in scope.
      <?php if (is_platform_admin()): ?>
        Platform admin view — every managed workspace.
      <?php else: ?>
        Operator view — only workspaces you're assigned to.
      <?php endif; ?>
    </p>
  </div>

  <?php if (!$visible): ?>
    <div class="coc-empty">
      <strong>No managed workspaces in scope yet.</strong><br>
      <?php if (is_platform_admin()): ?>
        Flip a workspace's service mode from <code>saas_self_managed</code> to
        <code>ai_managed</code> or <code>full_managed_ops</code> on
        <a href="/admin/workspaces.php">Workspaces</a>, or create a service
        contract on <a href="/admin/service_contracts.php">Service contracts</a>.
      <?php else: ?>
        Ask the platform admin to assign you to a workspace on
        <a href="/admin/ops_assignments.php">Operator assignments</a>.
      <?php endif; ?>
    </div>
  <?php else: ?>
    <div class="stat-grid">
      <?php
        // Stat tiles. Each as [class, big number, label]. The 14 spec §9 metrics.
        $tiles = [
          ['',     (int)$metrics['active_managed_customers'], 'Active managed customers'],
          ['',     (int)$metrics['active_contracts'],         'Active contracts'],
          ['good', (int)$metrics['new_conversations_today'],  'New conversations today'],
          ['warn', (int)$metrics['unresolved_cases'],         'Unresolved cases'],
          ['warn', (int)$metrics['unassigned_escalations'],   'Unassigned escalations'],
          ['',     (int)$metrics['pending_client'],           'Pending client response'],
          ['bad',  (int)$metrics['sla_breaches'],             'SLA breaches'],
          ['warn', (int)$metrics['sla_at_risk'],              'SLA at risk'],
          ['',     $metrics['ai_containment_rate_pct'] !== null
                      ? $metrics['ai_containment_rate_pct'].'%' : '—',
                   'AI containment rate (7d)'],
          ['',     $metrics['human_intervention_rate_pct'] !== null
                      ? $metrics['human_intervention_rate_pct'].'%' : '—',
                   'Human intervention rate (7d)'],
          ['bad',  (int)$metrics['channel_health_issues'],    'Channel health issues'],
          ['',     (int)$metrics['knowledge_gaps'],           'Knowledge gaps (drafts)'],
          ['good', 'MYR ' . number_format($metrics['mrr_total_myr'], 2), 'Monthly recurring revenue'],
          ['',     $metrics['operator_workload_avg'],         'Avg open cases / operator'],
        ];
        foreach ($tiles as [$cls, $n, $lbl]):
          // Auto-upgrade the class when the number is non-zero and the class is warn/bad.
          $tileCls = 'stat-tile ' . $cls;
          if (($cls === 'warn' || $cls === 'bad') && !is_string($n) && (int)$n === 0) $tileCls = 'stat-tile';
      ?>
        <div class="<?= $tileCls ?>">
          <div class="n"><?= e((string)$n) ?></div>
          <div class="lbl"><?= e($lbl) ?></div>
        </div>
      <?php endforeach; ?>
    </div>

    <h3 style="margin: 18px 0 4px 0;">Operational queues</h3>
    <table class="q-table">
      <thead>
        <tr>
          <th>Queue</th>
          <th style="text-align:right;">Open cases</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach (OPS_QUEUES as $slug => $def):
        $count = ops_queue_count($slug, $visible);
        $klass = '';
        if (in_array($slug, ['sla_breached'], true))     $klass = 'bad';
        if (in_array($slug, ['urgent_escalation','sla_at_risk','unassigned'], true)) $klass = $count > 0 ? 'warn' : '';
      ?>
        <tr>
          <td><?= e($def['label']) ?></td>
          <td style="text-align:right;" class="q-count <?= $klass ?>"><?= (int)$count ?></td>
          <td><a class="q-link" href="/admin/ops_queues.php?queue=<?= e($slug) ?>">Open →</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>

<?php layout_end(); ?>
