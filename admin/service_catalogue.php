<?php
/**
 * /admin/service_catalogue.php — Inbox 2.0 Phase 1A
 *
 * Platform-admin page for curating the managed-service catalogue.
 * Workspace admins never see this page: the catalogue is our
 * commercial offering, not per-tenant settings.
 *
 * Shows one row per package with its currently-published version.
 * Create + edit happens in the inline forms at the top of the page.
 * Price changes are published as a NEW version row, leaving
 * existing contracts that pinned an older version untouched — per
 * spec §8.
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

    if ($action === 'create_package') {
        $slug = trim((string)($_POST['slug'] ?? ''));
        $slug = strtolower(preg_replace('/[^a-z0-9-]+/i', '-', $slug));
        $slug = trim($slug, '-');
        $name = trim((string)($_POST['name'] ?? ''));
        $tier = (string)($_POST['tier'] ?? 'managed_service');
        $mode = (string)($_POST['target_service_mode'] ?? 'ai_managed');
        $desc = trim((string)($_POST['description'] ?? ''));

        if ($slug === '' || $name === '') {
            $err = 'Slug and name are required.';
        } elseif (!in_array($tier, ['inbox_essential','managed_service','managed_sales','operations_outsourcing','custom'], true)) {
            $err = 'Unknown tier.';
        } elseif (!in_array($mode, MS_MODES_ALL, true)) {
            $err = 'Unknown service mode.';
        } else {
            try {
                $db->prepare(
                    'INSERT INTO service_catalogue
                        (slug, name, tier, description, target_service_mode, status, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, "draft", ?)'
                )->execute([$slug, $name, $tier, $desc ?: null, $mode, (int)$current_user['id']]);
                $msg = 'Package created (draft). Publish a version before it becomes usable.';
                log_activity(0, (int)$current_user['id'], 'ms_package_created',
                    'service_catalogue', (int)$db->lastInsertId(), $slug);
            } catch (PDOException $e) {
                $err = (int)$e->errorInfo[1] === 1062
                    ? 'A package with that slug already exists.'
                    : 'Create failed: ' . $e->getMessage();
            }
        }
    } elseif ($action === 'update_package') {
        $id   = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $tier = (string)($_POST['tier'] ?? 'managed_service');
        $mode = (string)($_POST['target_service_mode'] ?? 'ai_managed');
        $desc = trim((string)($_POST['description'] ?? ''));
        $stat = (string)($_POST['status'] ?? 'draft');

        if ($id > 0 && $name !== ''
            && in_array($tier, ['inbox_essential','managed_service','managed_sales','operations_outsourcing','custom'], true)
            && in_array($mode, MS_MODES_ALL, true)
            && in_array($stat, ['draft','active','retired'], true)) {
            $db->prepare(
                'UPDATE service_catalogue
                 SET name = ?, tier = ?, description = ?, target_service_mode = ?, status = ?
                 WHERE id = ?'
            )->execute([$name, $tier, $desc ?: null, $mode, $stat, $id]);
            $msg = 'Package updated.';
        } else {
            $err = 'Invalid update.';
        }
    } elseif ($action === 'publish_version') {
        // Create + publish a new package version. Older published
        // versions for this package are demoted to 'retired' so only
        // one version is current at a time — existing contracts that
        // already pinned the retired version are unaffected.
        $packageId = (int)($_POST['package_id'] ?? 0);
        $monthly   = (float)($_POST['monthly_price'] ?? 0);
        $annual    = trim((string)($_POST['annual_price'] ?? ''));
        $setup     = trim((string)($_POST['setup_fee']    ?? ''));
        $currency  = trim((string)($_POST['currency']     ?? 'MYR'));
        $incConv   = trim((string)($_POST['included_conversations'] ?? ''));
        $incMin    = trim((string)($_POST['included_human_minutes'] ?? ''));
        $incChan   = trim((string)($_POST['included_channels']      ?? ''));
        $ovConv    = trim((string)($_POST['overage_per_conversation'] ?? ''));
        $ovMin     = trim((string)($_POST['overage_per_minute']       ?? ''));
        $cover     = trim((string)($_POST['coverage_hours_label']     ?? ''));
        $effFrom   = trim((string)($_POST['effective_from'] ?? '')) ?: date('Y-m-d');

        if ($packageId <= 0 || $monthly < 0) {
            $err = 'Package id + non-negative monthly price required.';
        } else {
            try {
                $db->beginTransaction();
                // Retire any currently-published version for this package.
                $db->prepare(
                    "UPDATE service_package_versions
                     SET status = 'retired'
                     WHERE package_id = ? AND status = 'published'"
                )->execute([$packageId]);
                // Next version number.
                $vn = $db->prepare('SELECT COALESCE(MAX(version), 0) + 1 FROM service_package_versions WHERE package_id = ?');
                $vn->execute([$packageId]);
                $nextVersion = (int)$vn->fetchColumn();
                $db->prepare(
                    'INSERT INTO service_package_versions
                        (package_id, version, currency,
                         monthly_price, annual_price, setup_fee,
                         included_conversations, included_human_minutes, included_channels,
                         overage_per_conversation, overage_per_minute,
                         coverage_hours_label, effective_from, status, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "published", ?)'
                )->execute([
                    $packageId, $nextVersion, $currency ?: 'MYR',
                    $monthly,
                    $annual !== '' ? (float)$annual : null,
                    $setup  !== '' ? (float)$setup  : null,
                    $incConv !== '' ? (int)$incConv : null,
                    $incMin  !== '' ? (int)$incMin  : null,
                    $incChan !== '' ? (int)$incChan : null,
                    $ovConv !== '' ? (float)$ovConv : null,
                    $ovMin  !== '' ? (float)$ovMin  : null,
                    $cover ?: null,
                    $effFrom,
                    (int)$current_user['id'],
                ]);
                // Auto-activate the package if it was draft.
                $db->prepare(
                    "UPDATE service_catalogue SET status = 'active'
                     WHERE id = ? AND status = 'draft'"
                )->execute([$packageId]);
                $db->commit();
                $msg = 'Version ' . $nextVersion . ' published.';
                log_activity(0, (int)$current_user['id'], 'ms_version_published',
                    'service_package_versions', (int)$db->lastInsertId(),
                    'package=' . $packageId . ' v' . $nextVersion);
            } catch (Throwable $e) {
                if ($db->inTransaction()) $db->rollBack();
                $err = 'Publish failed: ' . $e->getMessage();
            }
        }
    }
}

// Load packages + their current versions.
$packages = $db->query(
    'SELECT c.*,
            (SELECT v.version       FROM service_package_versions v
               WHERE v.package_id = c.id AND v.status = "published"
               ORDER BY v.version DESC LIMIT 1) AS current_version,
            (SELECT v.monthly_price FROM service_package_versions v
               WHERE v.package_id = c.id AND v.status = "published"
               ORDER BY v.version DESC LIMIT 1) AS current_monthly,
            (SELECT v.currency      FROM service_package_versions v
               WHERE v.package_id = c.id AND v.status = "published"
               ORDER BY v.version DESC LIMIT 1) AS current_currency
     FROM service_catalogue c
     ORDER BY c.status, c.tier, c.name'
)->fetchAll() ?: [];

layout_start($current_user, 'Service catalogue', 'service_catalogue');
?>

<style>
  .sc-page { max-width: 1100px; }
  .sc-hero { background:#f8fafc; border:1px solid #e5e7eb; border-radius:12px;
             padding:16px 18px; margin-bottom:18px; }
  .sc-hero h3 { margin: 0 0 6px 0; }
  .sc-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px 14px; }
  .sc-grid label.full { grid-column: 1 / -1; }
  @media (max-width: 640px) { .sc-grid { grid-template-columns: 1fr; } }
  .sc-table { width: 100%; border-collapse: collapse; margin-top: 18px; }
  .sc-table th, .sc-table td { padding: 10px 8px; border-bottom: 1px solid #f1f5f9;
                                font-size: 13.5px; vertical-align: top; }
  .sc-table th { background: #f8fafc; text-align: left; font-weight: 600;
                 font-size: 12px; text-transform: uppercase; letter-spacing: .3px; }
  .chip { display:inline-block; padding:1px 8px; border-radius:10px; font-size:11.5px; }
  .chip.draft { background:#fef3c7; color:#78350f; }
  .chip.active { background:#dcfce7; color:#14532d; }
  .chip.retired { background:#e2e8f0; color:#475569; }
  .sc-edit { display:none; background:#f8fafc; border-radius:8px; padding:10px 12px; margin-top:8px; }
  .sc-edit.open { display:block; }
</style>

<div class="sc-page">
  <?php if ($err): ?><div class="alert alert-danger"><?= e($err) ?></div><?php endif; ?>
  <?php if ($msg): ?><div class="alert alert-ok"><?= e($msg) ?></div><?php endif; ?>

  <div class="sc-hero">
    <h3>🎯 Service catalogue</h3>
    <p>
      The managed-service packages we sell. Workspace admins never see this.
      Price changes are shipped as <strong>new versions</strong> — existing
      contracts that pinned an older version keep their agreed terms.
    </p>
    <p class="muted small">
      A package is only <strong>usable on a contract</strong> once it has at
      least one <code>published</code> version AND its own status is
      <code>active</code> (or draft + you're creating a draft contract).
    </p>
  </div>

  <details>
    <summary><strong>➕ New package</strong></summary>
    <form method="post" style="margin-top:12px; padding:12px 14px; background:#fff; border:1px solid #e5e7eb; border-radius:10px;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create_package">
      <div class="sc-grid">
        <label>Slug <small class="muted">lowercase-hyphen, stable identifier</small>
          <input type="text" name="slug" required maxlength="64" placeholder="managed-service-standard">
        </label>
        <label>Display name
          <input type="text" name="name" required maxlength="160" placeholder="Managed Customer Service">
        </label>
        <label>Tier
          <select name="tier">
            <option value="inbox_essential">Inbox Essential</option>
            <option value="managed_service" selected>Managed Customer Service</option>
            <option value="managed_sales">Managed Sales &amp; Service</option>
            <option value="operations_outsourcing">Customer Operations Outsourcing</option>
            <option value="custom">Custom / Bespoke</option>
          </select>
        </label>
        <label>Target service mode
          <select name="target_service_mode">
            <option value="saas_self_managed">Self-managed SaaS</option>
            <option value="ai_managed" selected>AI Managed Service</option>
            <option value="full_managed_ops">Full Managed Operations</option>
          </select>
        </label>
        <label class="full">Description <small class="muted">customer-facing explainer</small>
          <textarea name="description" rows="3"></textarea>
        </label>
      </div>
      <div style="margin-top:10px;">
        <button type="submit" class="btn btn-primary">Create draft package</button>
      </div>
    </form>
  </details>

  <?php if (!$packages): ?>
    <div class="alert alert-info" style="margin-top:18px;">
      No packages yet. Create the first one above.
    </div>
  <?php else: ?>
    <table class="sc-table">
      <thead>
        <tr>
          <th>Slug / name</th>
          <th>Tier</th>
          <th>Target mode</th>
          <th>Status</th>
          <th>Current version</th>
          <th>Monthly price</th>
          <th></th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($packages as $p): ?>
        <tr>
          <td>
            <strong><?= e((string)$p['name']) ?></strong>
            <div class="muted small"><code><?= e((string)$p['slug']) ?></code></div>
          </td>
          <td><?= e(ms_tier_label((string)$p['tier'])) ?></td>
          <td><?= e(ms_mode_label((string)$p['target_service_mode'])) ?></td>
          <td><span class="chip <?= e((string)$p['status']) ?>"><?= e((string)$p['status']) ?></span></td>
          <td>
            <?php if ($p['current_version']): ?>
              v<?= (int)$p['current_version'] ?>
            <?php else: ?>
              <span class="muted small">— no published version —</span>
            <?php endif; ?>
          </td>
          <td>
            <?= $p['current_monthly'] !== null
                  ? e(ms_fmt_money((string)$p['current_currency'], $p['current_monthly']))
                  : '<span class="muted small">—</span>' ?>
          </td>
          <td>
            <button type="button" class="btn btn-secondary" data-edit="<?= (int)$p['id'] ?>">Edit / publish</button>
          </td>
        </tr>
        <tr>
          <td colspan="7" style="padding:0;">
            <div class="sc-edit" id="sc-edit-<?= (int)$p['id'] ?>">
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="update_package">
                <input type="hidden" name="id" value="<?= (int)$p['id'] ?>">
                <div class="sc-grid">
                  <label>Name<input type="text" name="name" value="<?= e((string)$p['name']) ?>" required maxlength="160"></label>
                  <label>Tier
                    <select name="tier">
                      <?php foreach (['inbox_essential','managed_service','managed_sales','operations_outsourcing','custom'] as $t): ?>
                        <option value="<?= $t ?>" <?= $t === $p['tier'] ? 'selected' : '' ?>><?= e(ms_tier_label($t)) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label>Target mode
                    <select name="target_service_mode">
                      <?php foreach (MS_MODES_ALL as $m): ?>
                        <option value="<?= $m ?>" <?= $m === $p['target_service_mode'] ? 'selected' : '' ?>><?= e(ms_mode_label($m)) ?></option>
                      <?php endforeach; ?>
                    </select>
                  </label>
                  <label>Status
                    <select name="status">
                      <option value="draft" <?= $p['status'] === 'draft'   ? 'selected' : '' ?>>draft</option>
                      <option value="active" <?= $p['status'] === 'active'  ? 'selected' : '' ?>>active</option>
                      <option value="retired" <?= $p['status'] === 'retired' ? 'selected' : '' ?>>retired</option>
                    </select>
                  </label>
                  <label class="full">Description<textarea name="description" rows="3"><?= e((string)($p['description'] ?? '')) ?></textarea></label>
                </div>
                <div style="margin-top:10px;">
                  <button type="submit" class="btn btn-primary">Save metadata</button>
                </div>
              </form>

              <hr style="margin:14px 0; border:none; border-top:1px solid #e5e7eb;">
              <h4 style="margin:0 0 6px 0;">Publish a new price version</h4>
              <p class="muted small" style="margin:0 0 10px 0;">
                Contracts that pinned a previous version remain on their agreed terms.
                Only new contracts will use this version.
              </p>
              <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="publish_version">
                <input type="hidden" name="package_id" value="<?= (int)$p['id'] ?>">
                <div class="sc-grid">
                  <label>Monthly price <small class="muted">required</small>
                    <input type="number" step="0.01" min="0" name="monthly_price" required>
                  </label>
                  <label>Currency
                    <input type="text" name="currency" maxlength="8" value="MYR">
                  </label>
                  <label>Annual price <small class="muted">optional — overrides 12× monthly</small>
                    <input type="number" step="0.01" min="0" name="annual_price">
                  </label>
                  <label>Setup fee <small class="muted">optional</small>
                    <input type="number" step="0.01" min="0" name="setup_fee">
                  </label>
                  <label>Included conversations / month
                    <input type="number" min="0" name="included_conversations">
                  </label>
                  <label>Included human minutes / month
                    <input type="number" min="0" name="included_human_minutes">
                  </label>
                  <label>Included channels
                    <input type="number" min="0" name="included_channels">
                  </label>
                  <label>Coverage hours label
                    <input type="text" name="coverage_hours_label" maxlength="160" placeholder="Mon-Fri 9-18 Asia/Kuala_Lumpur">
                  </label>
                  <label>Overage / conversation
                    <input type="number" step="0.0001" min="0" name="overage_per_conversation">
                  </label>
                  <label>Overage / minute
                    <input type="number" step="0.0001" min="0" name="overage_per_minute">
                  </label>
                  <label>Effective from
                    <input type="date" name="effective_from" value="<?= date('Y-m-d') ?>">
                  </label>
                </div>
                <div style="margin-top:10px;">
                  <button type="submit" class="btn btn-primary">Publish version</button>
                </div>
              </form>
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
      const panel = document.getElementById('sc-edit-' + id);
      if (panel) panel.classList.toggle('open');
    });
  });
</script>

<?php layout_end(); ?>
