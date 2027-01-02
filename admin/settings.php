<?php
require_once __DIR__ . '/../inc/layout.php';

$current_user = require_role(['super_admin']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();

$msg = '';
$err = '';

if (is_post()) {
    csrf_check();

    $action = (string)($_POST['action'] ?? '');
    if ($action === 'regenerate_token') {
        $newToken = bin2hex(random_bytes(24));
        $db->prepare('UPDATE companies SET webhook_verify_token = ? WHERE id = ?')
           ->execute([$newToken, $companyId]);
        log_activity($companyId, (int)$current_user['id'], 'webhook_token_regenerated', 'company', $companyId);
        $msg = 'New security key created.';
    } else {
    // Settings is now workspace-level ONLY: company identity, brand,
    // timezone, default department, operational alerts. All WhatsApp
    // connection config (provider choice, tokens, URLs, webhook verify
    // token) lives on /admin/channels.php per channel - the AiServe
    // real-world setup uses one Bearer token PER number, so a single
    // "primary" config here would be misleading.
    $name           = trim((string)($_POST['name']           ?? ''));
    $brandColor     = trim((string)($_POST['brand_color']    ?? '#25D366'));
    $timezone       = trim((string)($_POST['timezone']       ?? APP_TIMEZONE));
    $defaultDeptId  = $_POST['default_department_id'] ?? '';
    $defaultDeptId  = ($defaultDeptId === '' || $defaultDeptId === '0') ? null : (int)$defaultDeptId;

    $alertEnabled   = !empty($_POST['alert_failed_sends_enabled']) ? 1 : 0;
    $alertThreshold = max(1, (int)($_POST['alert_failed_sends_threshold'] ?? 5));
    $alertEmail     = trim((string)($_POST['alert_email'] ?? ''));
    // WhatsApp DM escalation number — accept with or without a leading
    // '+' or spaces. Stored as raw digits; the helper (inc/alerts.php)
    // normalizes on send. Empty = disabled.
    $adminAlertRaw   = trim((string)($_POST['admin_alert_phone'] ?? ''));
    $adminAlertPhone = preg_replace('/\D+/', '', $adminAlertRaw);
    if ($adminAlertPhone !== '' && strlen($adminAlertPhone) < 6) {
        $adminAlertPhone = ''; // silently drop obvious garbage
    }

    // Storage / retention. Skipping stickers is the biggest single win.
    $skipStickers   = !empty($_POST['skip_stickers']) ? 1 : 0;
    $mediaRetention = max(7, min(3650, (int)($_POST['media_retention_days'] ?? 90)));
    $mediaMaxKb     = max(64, min(102400, (int)($_POST['media_max_kb'] ?? 10240)));

    if ($name === '') {
        $err = 'Company name is required.';
    } else {
        if ($defaultDeptId !== null) {
            $check = $db->prepare('SELECT id FROM departments WHERE id = ? AND company_id = ? LIMIT 1');
            $check->execute([$defaultDeptId, $companyId]);
            if (!$check->fetchColumn()) $defaultDeptId = null;
        }
        $db->prepare(
            'UPDATE companies SET
                name = ?, brand_color = ?, timezone = ?, default_department_id = ?,
                alert_failed_sends_enabled = ?, alert_failed_sends_threshold = ?, alert_email = ?,
                admin_alert_phone = ?,
                skip_stickers = ?, media_retention_days = ?, media_max_kb = ?
             WHERE id = ?'
        )->execute([
            $name,
            $brandColor ?: '#25D366',
            $timezone   ?: APP_TIMEZONE,
            $defaultDeptId,
            $alertEnabled, $alertThreshold, $alertEmail ?: null,
            $adminAlertPhone ?: null,
            $skipStickers, $mediaRetention, $mediaMaxKb,
            $companyId,
        ]);

        // ---- Company logo upload (optional). ----
        // Saved to uploads/companies/<company_id>/logo.png, normalized
        // to a 512x512 PNG via GD so every workspace's logo renders at
        // the same size in the sidebar / anywhere else it appears.
        // Non-square sources are center-cropped. Empty = leave alone.
        if (!empty($_FILES['logo']) && (int)($_FILES['logo']['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK) {
            $lErr = settings_save_company_logo($companyId, $_FILES['logo']);
            if ($lErr !== null) {
                $err = $lErr;
            } else {
                $db->prepare('UPDATE companies SET logo = "logo.png" WHERE id = ?')
                   ->execute([$companyId]);
            }
        } elseif (!empty($_POST['logo_delete'])) {
            $logoPath = __DIR__ . '/../uploads/companies/' . $companyId . '/logo.png';
            if (is_file($logoPath)) @unlink($logoPath);
            $db->prepare('UPDATE companies SET logo = NULL WHERE id = ?')->execute([$companyId]);
        }

        log_activity($companyId, (int)$current_user['id'], 'settings_updated', 'company', $companyId, 'Workspace settings updated');
        if ($err === '') $msg = 'Settings saved.';
    }
    }
}

/**
 * Validate + normalize an uploaded logo. Returns null on success or an
 * error message on failure. On success writes to
 * uploads/companies/<company_id>/logo.png as a 512x512 PNG.
 */
function settings_save_company_logo(int $companyId, array $file): ?string
{
    $maxBytes = 4 * 1024 * 1024;
    if ((int)$file['size'] > $maxBytes) return 'Logo too big (max 4 MB).';

    $mime = function_exists('mime_content_type') ? (string)mime_content_type($file['tmp_name']) : '';
    $decoders = [
        'image/png'  => 'imagecreatefrompng',
        'image/jpeg' => 'imagecreatefromjpeg',
        'image/webp' => 'imagecreatefromwebp',
    ];
    if (!isset($decoders[$mime]) || !function_exists($decoders[$mime])) {
        return 'Unsupported logo type (' . ($mime ?: 'unknown') . '). Use PNG, JPG, or WebP.';
    }
    $src = @($decoders[$mime])($file['tmp_name']);
    if (!$src) return 'Could not decode the uploaded image.';

    $srcW = imagesx($src); $srcH = imagesy($src);
    if ($srcW < 64 || $srcH < 64) {
        imagedestroy($src);
        return 'Logo is too small. Upload at least 128x128 pixels for a crisp render.';
    }

    $target = 512;
    $dst = imagecreatetruecolor($target, $target);
    imagesavealpha($dst, true);
    imagealphablending($dst, false);
    $tp = imagecolorallocatealpha($dst, 0, 0, 0, 127);
    imagefill($dst, 0, 0, $tp);
    imagealphablending($dst, true);

    $side = min($srcW, $srcH);
    $srcX = (int)(($srcW - $side) / 2);
    $srcY = (int)(($srcH - $side) / 2);
    imagecopyresampled($dst, $src, 0, 0, $srcX, $srcY, $target, $target, $side, $side);

    $dir = __DIR__ . '/../uploads/companies/' . $companyId;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
        imagedestroy($src); imagedestroy($dst);
        return 'Could not create uploads/companies/ — check server permissions.';
    }
    $ok = imagepng($dst, $dir . '/logo.png', 6);
    imagedestroy($src); imagedestroy($dst);
    if (!$ok) return 'Could not save the logo file to disk.';
    @chmod($dir . '/logo.png', 0644);
    return null;
}

$stmt = $db->prepare('SELECT * FROM companies WHERE id = ?');
$stmt->execute([$companyId]);
$company = $stmt->fetch() ?: [];

$dstmt = $db->prepare('SELECT id, name FROM departments WHERE company_id = ? AND status = "active" ORDER BY name');
$dstmt->execute([$companyId]);
$departments = $dstmt->fetchAll();

// Server cron status and setup are for the platform's own admins, not
// workspace owners.
$showJobs = is_platform_admin();
layout_start($current_user, 'Workspace settings', 'settings', $company['brand_color'] ?? '#25D366');
?>
<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>
<nav class="settings-tabs" id="settings-tabs" aria-label="Settings sections" hidden>
  <a href="#general" data-tab="general">General</a>
  <a href="#alerts" data-tab="alerts">Alerts</a>
  <a href="#storage" data-tab="storage">Storage</a>
  <a href="#security" data-tab="security">Security</a>
  <?php if ($showJobs): ?><a href="#jobs" data-tab="jobs">Scheduled tasks</a><?php endif; ?>
</nav>
<div class="card" id="settings-form-card">

  <form method="post" class="form-grid" enctype="multipart/form-data">
    <?= csrf_field() ?>

    <div class="settings-panel" data-settings-tab="general">
    <h2>Company</h2>
    <div class="alert alert-info mb-8">
      Your workspace ID: <code><?= e($company['slug'] ?? '') ?></code> · Plan: <strong><?= e(ucfirst((string)($company['plan'] ?? 'starter'))) ?></strong>
      (<?= (int)company_user_count($companyId) ?> / <?= (int)plan_seat_limit((string)($company['plan'] ?? 'starter')) ?> seats used).
      The workspace ID is part of your WhatsApp connection links, so it can't be changed.
    </div>
    <label>Company name
      <input type="text" name="name" value="<?= e($company['name'] ?? '') ?>" required>
    </label>
    <label>Brand color
      <input type="color" name="brand_color" value="<?= e($company['brand_color'] ?? '#25D366') ?>">
    </label>

    <?php
      $hasLogo   = !empty($company['logo']);
      $logoPath  = __DIR__ . '/../uploads/companies/' . $companyId . '/logo.png';
      $logoMtime = $hasLogo && is_file($logoPath) ? filemtime($logoPath) : 0;
    ?>
    <label>Company logo <small class="muted">(optional — shown in the sidebar and anywhere your workspace is branded)</small>
      <?php if ($hasLogo && $logoMtime > 0): ?>
        <div style="display:flex; align-items:center; gap:12px; margin: 4px 0 8px;">
          <img src="/assets/img/company_logo.php?company_id=<?= (int)$companyId ?>&v=<?= (int)$logoMtime ?>"
               alt="Current logo"
               style="width:64px; height:64px; border-radius:8px; border:1px solid var(--c-border); background:#f4f6f8; object-fit:contain;">
          <label style="display:inline-flex; align-items:center; gap:6px; font-weight:normal;">
            <input type="checkbox" name="logo_delete" value="1">
            <span class="muted small">Remove current logo</span>
          </label>
        </div>
      <?php endif; ?>
      <input type="file" name="logo" accept="image/png,image/jpeg,image/webp">
      <small class="muted">
        PNG, JPG or WebP. Square works best (128&times;128+). We center-crop
        non-square uploads and normalize to a 512&times;512 PNG.
      </small>
    </label>
    <label>Default timezone
      <input type="text" name="timezone" value="<?= e($company['timezone'] ?? APP_TIMEZONE) ?>" placeholder="Asia/Kuala_Lumpur">
    </label>
    <label>Default department for new conversations
      <select name="default_department_id">
        <option value="0">— None (leave unrouted) —</option>
        <?php foreach ($departments as $d): ?>
          <option value="<?= (int)$d['id'] ?>" <?= ((int)($company['default_department_id'] ?? 0) === (int)$d['id']) ? 'selected' : '' ?>>
            <?= e($d['name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <small class="muted">New customer messages land here when no <a href="/admin/routing.php">routing rule</a> matches.</small>
    </label>

    <div class="alert alert-info">
      <strong>WhatsApp numbers:</strong>
      each number is connected on its own, so you'll find them on the
      <a href="/admin/channels.php"><strong>Channels</strong></a> page,
      along with a test send for each one.
    </div>
    </div>

    <div class="settings-panel" data-settings-tab="alerts">

    <h2>Alerts</h2>
    <p class="muted small">
      Get an email when many replies fail to send. That usually means a
      WhatsApp number has disconnected or its access has expired.
    </p>
    <label class="check-row">
      <input type="checkbox" name="alert_failed_sends_enabled" value="1"
             <?= !empty($company['alert_failed_sends_enabled']) ? 'checked' : '' ?>>
      <span><strong>Email me when many replies fail to send</strong></span>
    </label>
    <label>Alert after this many failed sends in 10 minutes
      <input type="number" name="alert_failed_sends_threshold" min="1" max="999"
             value="<?= (int)($company['alert_failed_sends_threshold'] ?? 5) ?>">
    </label>
    <label>Send alerts to <small class="muted">(leave blank to email every workspace admin)</small>
      <input type="email" name="alert_email"
             value="<?= e((string)($company['alert_email'] ?? '')) ?>"
             placeholder="ops@yourcompany.com">
    </label>
    <label>Also alert this WhatsApp number
      <small class="muted">
        Optional. If a number stops working, we message this phone from one
        of your other working numbers. Digits only, with or without a leading +.
      </small>
      <input type="tel" name="admin_alert_phone"
             value="<?= e((string)($company['admin_alert_phone'] ?? '')) ?>"
             placeholder="60123456789"
             pattern="[+\d\s]*">
    </label>
    <div class="alert alert-info">
      We check every 5 minutes and send at most one alert every 30 minutes,
      so a long outage doesn't flood your inbox.<?php if ($showJobs): ?> This needs the scheduled
      tasks on the <a href="#jobs" data-tab-link="jobs">Scheduled tasks</a> tab.<?php endif; ?>
    </div>
    </div>

    <div class="settings-panel" data-settings-tab="storage">

    <h2>Storage</h2>
    <p class="muted small">
      Photos, videos, PDFs and stickers customers send are downloaded to your
      server so agents can view them without hitting WhatsApp every time. This
      controls how long we keep them.
    </p>

    <?php
      // Live-computed usage - reports just this workspace's inbound folder.
      $inboundDir = __DIR__ . '/../uploads/' . $companyId . '/inbound';
      $usedBytes  = 0;
      $usedFiles  = 0;
      if (is_dir($inboundDir)) {
          try {
              $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($inboundDir, FilesystemIterator::SKIP_DOTS));
              foreach ($it as $f) {
                  if ($f->isFile()) { $usedBytes += $f->getSize(); $usedFiles++; }
              }
          } catch (Throwable $e) { /* ignore */ }
      }
      $usedMb = $usedBytes / 1024 / 1024;
    ?>

    <div class="alert alert-info">
      <strong>Current storage:</strong>
      <?= number_format($usedFiles) ?> file<?= $usedFiles === 1 ? '' : 's' ?>
      · <?= $usedMb < 1 ? number_format($usedBytes / 1024, 1) . ' KB' : number_format($usedMb, 2) . ' MB' ?>
      of inbound customer media on disk right now.
      <?php if ($usedFiles > 0): ?>
        <br>Next cron sweep will delete anything older than the retention window below.
      <?php endif; ?>
    </div>

    <label class="check-row">
      <input type="checkbox" name="skip_stickers" value="1"
             <?= (int)($company['skip_stickers'] ?? 1) === 1 ? 'checked' : '' ?>>
      <span><strong>Don't save WhatsApp stickers</strong>
        <small class="muted">— stickers are visible in the chat as "[sticker]" but the .webp file is dropped, not stored. Biggest single space saver.</small>
      </span>
    </label>

    <label>Media retention (days)
      <input type="number" name="media_retention_days" id="f-media-retention"
             min="7" max="3650"
             data-current="<?= (int)($company['media_retention_days'] ?? 90) ?>"
             value="<?= (int)($company['media_retention_days'] ?? 90) ?>">
      <small class="muted">Files older than this are deleted each night. Minimum 7 days. The chat view shows "media expired" once a file is cleaned. <strong>Decreasing this value permanently deletes older files on the next nightly sweep.</strong></small>
    </label>
    <script>
      // Warn the operator if they decrease the retention window - the
      // orphan sweep will PERMANENTLY delete anything older than the new
      // value on the next cron run. Nothing else in the form is
      // destructive so we only guard this input.
      (function () {
        const inp = document.getElementById('f-media-retention');
        if (!inp) return;
        const form = inp.closest('form');
        if (!form) return;
        form.addEventListener('submit', (e) => {
          const now  = parseInt(inp.getAttribute('data-current'), 10) || 0;
          const next = parseInt(inp.value, 10) || 0;
          if (next < now) {
            const ok = confirm(
              'Media retention decreased from ' + now + ' to ' + next + ' days.\n\n' +
              'Any inbound media older than ' + next + ' days will be PERMANENTLY deleted on the next nightly cleanup run.\n\n' +
              'Continue?'
            );
            if (!ok) { e.preventDefault(); return; }
          }
        });
      })();
    </script>

    <label>Largest file to keep (KB)
      <input type="number" name="media_max_kb" min="64" max="102400"
             value="<?= (int)($company['media_max_kb'] ?? 10240) ?>">
      <small class="muted">Any single incoming file larger than this is dropped without being saved (10240 = 10 MB, 51200 = 50 MB).</small>
    </label>
    </div>

    <button class="btn btn-primary" type="submit">Save settings</button>
  </form>
</div>
<div class="card settings-panel mt-20" id="security-tokens" data-settings-tab="security">
  <h2 class="mt-0"><?= ui_icon('lock') ?> Security key</h2>
  <p class="muted small mt-0">
    This secret key proves that incoming WhatsApp messages really come from your provider, and protects the photo and file links we send out.
  </p>

  <?php
    $tokStmt = $db->prepare('SELECT LENGTH(webhook_verify_token) AS tok_len, webhook_verify_token AS tok_val FROM companies WHERE id = ?');
    $tokStmt->execute([$companyId]);
    $tokRow = $tokStmt->fetch() ?: [];
    $tokLen = (int)($tokRow['tok_len'] ?? 0);
    $tokVal = (string)($tokRow['tok_val'] ?? '');
  ?>

  <?php if ($tokLen > 0): ?>
    <div class="token-row">
      <span class="status-pill status-pill-ok">
        <?= ui_icon('check', 14) ?> Key set
      </span>
      <code class="token-preview"><?= e(substr($tokVal, 0, 8)) ?>&hellip;<?= e(substr($tokVal, -4)) ?></code>
      <form method="post" action="#security" class="inline-form" onsubmit="return confirm('Replace the security key? Photo and file links already sent out will stop working.');">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="regenerate_token">
        <button class="btn" type="submit">Replace key</button>
      </form>
    </div>
  <?php else: ?>
    <div class="token-row">
      <span class="status-pill status-pill-bad">
        <?= ui_icon('alert', 14) ?> Not set: broadcasts with photos or files need it
      </span>
      <form method="post" action="#security" class="inline-form">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="regenerate_token">
        <button class="btn btn-primary" type="submit">Create key</button>
      </form>
    </div>
  <?php endif; ?>

  <p class="muted small m-0">
    Replacing the key stops links already sent out from working. Only replace it if you think someone else has seen it.
  </p>
</div>

<?php if ($showJobs): ?>
<div class="card settings-panel mt-20" id="background-jobs" data-settings-tab="jobs">
  <h2 class="mt-0"><?= ui_icon('clock') ?> Scheduled tasks</h2>
  <p class="muted small mt-0">
    These run on the server by themselves. If one shows Overdue or Never, ask whoever runs your server to check its schedule (crontab).
  </p>

  <?php
    $jobs = [
      ['label' => 'Broadcast worker',         'action_type' => 'broadcast_batch_processed', 'cadence_s' => 60,      'cadence_label' => 'Every 1 min',  'purpose' => 'Sends the next batch of queued recipients'],
      ['label' => 'Google Sheets Q&A sync',   'action_type' => 'qa_sheets_synced',          'cadence_s' => 3600,    'cadence_label' => 'Every 1 hour', 'purpose' => 'Pulls Q&A from published sheets'],
      ['label' => 'KB coverage-gap detector', 'action_type' => 'kb_coverage_detected',      'cadence_s' => 86400,   'cadence_label' => 'Daily',        'purpose' => 'Finds "I don\'t know" AI replies'],
      ['label' => 'Auto-invoice mailer',      'action_type' => 'invoice_sent',              'cadence_s' => 86400,   'cadence_label' => 'Daily',        'purpose' => 'Emails PDF on paid upgrades'],
      ['label' => 'Learning distillation',    'action_type' => 'learning_distilled',        'cadence_s' => 604800,  'cadence_label' => 'Weekly',       'purpose' => 'Team-style rules from agent edits'],
    ];

    $now = time();
    foreach ($jobs as &$job) {
      $lastRun = null;
      try {
        $s = $db->prepare('SELECT MAX(created_at) FROM activity_logs WHERE company_id = ? AND action_type = ?');
        $s->execute([$companyId, $job['action_type']]);
        $lastRun = $s->fetchColumn();
        if ($lastRun === false) $lastRun = null;
      } catch (Throwable $e) {
        $lastRun = null;
      }

      if (!$lastRun) {
        // No row ever - this is still valid data ("we've never seen this job run").
        $job['status_label']   = '-';
        $job['status_color']   = '#8a94a6';
        $job['last_run_label'] = 'Never';
        $job['last_run_color'] = '#b8860b';
      } else {
        $ts  = (int)strtotime((string)$lastRun);
        $age = $now - $ts;
        if ($age > 2 * (int)$job['cadence_s']) {
          $job['status_label'] = 'Overdue';
          $job['status_color'] = '#b3261e';
        } else {
          $job['status_label'] = 'Running';
          $job['status_color'] = '#1a7f37';
        }
        $job['last_run_label'] = fmt_dt((string)$lastRun);
        $job['last_run_color'] = 'inherit';
      }
    }
    unset($job);
  ?>

  <div class="table-scroll">
    <table class="jobs-table">
      <thead>
        <tr>
          <th>Task</th>
          <th>What it does</th>
          <th>How often</th>
          <th>Last run</th>
          <th>Status</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($jobs as $j): ?>
          <tr>
            <td><strong><?= e($j['label']) ?></strong></td>
            <td><?= e($j['purpose']) ?></td>
            <td><?= e($j['cadence_label']) ?></td>
            <td style="color:<?= e($j['last_run_color']) ?>;"><?= e($j['last_run_label']) ?></td>
            <td class="fw-600" style="color:<?= e($j['status_color']) ?>;"><?= e($j['status_label']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <h3 class="jobs-install-title">Setup for your server admin</h3>
  <p class="muted small jobs-install-note">Copy the block below into the web server user's crontab.</p>
  <div class="code-copy">
    <pre id="cron-install-block" class="code-block"># Add to www-data's crontab (sudo -u www-data crontab -e):
* * * * *  php /var/www/aiserve/cron/process_broadcasts.php &gt;/dev/null 2&gt;&amp;1
17 * * * *  php /var/www/aiserve/cron/sync_qa_sheets.php &gt;/dev/null 2&gt;&amp;1
45 3 * * *  php /var/www/aiserve/cron/detect_coverage_gaps.php &gt;/dev/null 2&gt;&amp;1
# (add others as needed)</pre>
    <button type="button" id="copy-cron-btn" class="code-copy-btn">
      Copy
    </button>
  </div>
  <script>
    (function () {
      var btn = document.getElementById('copy-cron-btn');
      var pre = document.getElementById('cron-install-block');
      if (!btn || !pre) return;
      btn.addEventListener('click', function () {
        var text = pre.innerText;
        var done = function () {
          var orig = 'Copy';
          btn.textContent = 'Copied!';
          setTimeout(function () { btn.textContent = orig; }, 1500);
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
          navigator.clipboard.writeText(text).then(done, function () {
            fallbackCopy();
          });
        } else {
          fallbackCopy();
        }
        function fallbackCopy() {
          var range = document.createRange();
          range.selectNodeContents(pre);
          var sel = window.getSelection();
          sel.removeAllRanges();
          sel.addRange(range);
          try { document.execCommand('copy'); done(); } catch (e) {}
          sel.removeAllRanges();
        }
      });
    })();
  </script>
</div>
<?php endif; /* $showJobs */ ?>

<script>
  // Settings tabs: show one section at a time. Without JS every section
  // stays visible, as before.
  (function () {
    var nav = document.getElementById('settings-tabs');
    var panels = document.querySelectorAll('.settings-panel[data-settings-tab]');
    if (!nav || !panels.length) return;
    var formCard = document.getElementById('settings-form-card');
    var links = nav.querySelectorAll('a[data-tab]');
    var formTabs = ['general', 'alerts', 'storage'];
    nav.hidden = false;
    document.body.classList.add('settings-tabbed');
    function show(tab) {
      var known = false;
      links.forEach(function (a) { if (a.dataset.tab === tab) known = true; });
      if (!known) tab = 'general';
      panels.forEach(function (p) { p.classList.toggle('is-active', p.dataset.settingsTab === tab); });
      links.forEach(function (a) {
        var on = a.dataset.tab === tab;
        a.classList.toggle('is-active', on);
        if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
      });
      if (formCard) formCard.hidden = formTabs.indexOf(tab) === -1;
    }
    function fromHash() { show((location.hash || '#general').slice(1)); }
    links.forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        history.replaceState(null, '', '#' + a.dataset.tab);
        show(a.dataset.tab);
      });
    });
    document.querySelectorAll('[data-tab-link]').forEach(function (a) {
      a.addEventListener('click', function (e) {
        e.preventDefault();
        history.replaceState(null, '', '#' + a.dataset.tabLink);
        show(a.dataset.tabLink);
      });
    });
    // If the browser blocks a save because a field on another tab is
    // invalid, jump to that tab so the person can see the problem.
    if (formCard) {
      formCard.addEventListener('invalid', function (e) {
        var panel = e.target.closest('.settings-panel');
        if (panel && !panel.classList.contains('is-active')) show(panel.dataset.settingsTab);
      }, true);
    }
    window.addEventListener('hashchange', fromHash);
    fromHash();
  })();
</script>

<?php layout_end(); ?>
