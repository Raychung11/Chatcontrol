<?php
/**
 * /admin/connect_whatsapp.php — self-serve "Add WhatsApp number" for
 * workspace owners.
 *
 * The owner gives the number a name; we create a WhatsApp app (QR,
 * linked-phone) channel with an automatic instance name and the
 * platform's bridge defaults, then show the QR on the same screen and
 * wait until it reads Connected. Instance names, the bridge address and
 * the debug log stay hidden — /admin/evolution_connect.php keeps those
 * for platform admins.
 *
 * The QR / state calls go to /admin/evolution_connect.php's JSON
 * handlers, which already scope every channel to this workspace.
 */
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/channels.php';
require_once __DIR__ . '/../inc/evolution_api.php';

$current_user = require_role(['super_admin']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();

$defaults   = evolution_platform_defaults();
$qrReady    = $defaults['base_url'] !== '' && $defaults['api_key'] !== '';
$err        = '';

$company = $db->prepare('SELECT id, name, slug FROM companies WHERE id = ? LIMIT 1');
$company->execute([$companyId]);
$company = $company->fetch() ?: ['id' => $companyId, 'name' => '', 'slug' => ''];

/** QR channels of this workspace, newest last. */
function cw_channels(PDO $db, int $companyId): array
{
    $s = $db->prepare(
        "SELECT id, name, display_phone, status, is_default, probe_state, evolution_instance
         FROM channels
         WHERE company_id = ? AND provider = 'evolution'
         ORDER BY id ASC"
    );
    $s->execute([$companyId]);
    return $s->fetchAll();
}

/**
 * The workspace's default channel is still the empty placeholder that
 * register.php creates (Cloud API with no credentials and no messages)?
 */
function cw_default_is_placeholder(PDO $db, int $companyId): bool
{
    $s = $db->prepare(
        "SELECT c.id, c.provider, c.phone_number_id, c.access_token,
                (SELECT COUNT(*) FROM messages m WHERE m.channel_id = c.id) AS n
         FROM channels c
         WHERE c.company_id = ? AND c.is_default = 1
         LIMIT 1"
    );
    $s->execute([$companyId]);
    $d = $s->fetch();
    if (!$d) return true;
    return $d['provider'] === 'cloud_api'
        && trim((string)$d['phone_number_id']) === ''
        && trim((string)$d['access_token']) === ''
        && (int)$d['n'] === 0;
}

if (is_post() && ($_POST['action'] ?? '') === 'add') {
    csrf_check();
    $name = trim((string)($_POST['name'] ?? ''));
    if ($name === '') $name = trim((string)$company['name']) . ' WhatsApp';
    $name = mb_substr($name, 0, 100);

    if (!$qrReady) {
        $err = 'Connecting by QR code isn\'t switched on yet. Please contact support.';
    } else {
        // One unlinked number at a time: carry on with it instead of
        // piling up empty channels.
        foreach (cw_channels($db, $companyId) as $c) {
            if ($c['status'] === 'active' && $c['probe_state'] !== 'connected') {
                redirect('/admin/connect_whatsapp.php?channel_id=' . (int)$c['id']);
            }
        }

        $base     = slugify((string)($company['slug'] ?: $company['name'])) ?: 'workspace';
        $instance = substr($base, 0, 40) . '-' . bin2hex(random_bytes(3));
        $makeDefault = cw_default_is_placeholder($db, $companyId);

        try {
            $db->beginTransaction();
            if ($makeDefault) {
                $db->prepare('UPDATE channels SET is_default = 0 WHERE company_id = ?')->execute([$companyId]);
            }
            $db->prepare(
                "INSERT INTO channels
                   (company_id, name, provider, webhook_token, is_default, status,
                    evolution_base_url, evolution_api_key, evolution_instance)
                 VALUES (?, ?, 'evolution', ?, ?, 'active', ?, ?, ?)"
            )->execute([
                $companyId, $name, channel_generate_webhook_token(), $makeDefault ? 1 : 0,
                $defaults['base_url'], $defaults['api_key'], $instance,
            ]);
            $newId = (int)$db->lastInsertId();
            $db->commit();
            log_activity($companyId, (int)$current_user['id'], 'channel_created_selfserve', 'channel', $newId, $name);
            redirect('/admin/connect_whatsapp.php?channel_id=' . $newId);
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('[connect_whatsapp] ' . $e->getMessage());
            $err = 'Could not add the number. Please try again.';
        }
    }
}

$channels   = cw_channels($db, $companyId);
$selectedId = (int)($_GET['channel_id'] ?? 0);
$selected   = null;
foreach ($channels as $c) if ((int)$c['id'] === $selectedId) $selected = $c;

layout_start($current_user, 'Connect WhatsApp', 'connect_whatsapp');
?>
<div class="cw-shell">

<?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>

<?php if ($selected): ?>
  <?php $isConnected = $selected['probe_state'] === 'connected'; ?>
  <div class="card cw-pair" id="cw-pair" data-channel-id="<?= (int)$selected['id'] ?>"
       data-connected="<?= $isConnected ? '1' : '0' ?>">
    <div class="card-head">
      <h2><?= e($selected['name']) ?></h2>
      <span class="cw-state <?= $isConnected ? 'is-on' : '' ?>" id="cw-state">
        <?= $isConnected ? 'Connected' : 'Not linked yet' ?>
      </span>
    </div>

    <div class="cw-done<?= $isConnected ? '' : ' hidden' ?>" id="cw-done">
      <p><strong><?= ui_icon('check', 18) ?> This number is connected.</strong>
         New WhatsApp messages to it now arrive in your inbox.</p>
      <div class="btn-row">
        <a class="btn btn-primary" href="/inbox/index.php">Go to inbox</a>
        <a class="btn" href="/dashboard.php">Back to Get started</a>
      </div>
    </div>

    <div class="cw-steps<?= $isConnected ? ' hidden' : '' ?>" id="cw-steps">
      <ol class="cw-howto">
        <li>Open <strong>WhatsApp</strong> on the phone that has this number.</li>
        <li>Tap <strong>Menu</strong> or <strong>Settings</strong>, then <strong>Linked devices</strong>.</li>
        <li>Tap <strong>Link a device</strong> and scan the code below.</li>
      </ol>
      <div class="cw-qr" id="cw-qr">
        <div class="cw-qr-wait" id="cw-qr-wait">Getting your code…</div>
        <img id="cw-qr-img" alt="QR code to link WhatsApp" hidden>
      </div>
      <p class="muted small" id="cw-msg">The code changes every 30 seconds or so. This page updates by itself once the phone is linked.</p>
      <button type="button" class="btn btn-sm" id="cw-retry" hidden>Get a new code</button>
    </div>
  </div>

  <script>
  (function () {
    var box = document.getElementById('cw-pair');
    if (!box) return;
    var chId = box.dataset.channelId;
    var csrf = <?= json_encode(csrf_token()) ?>;
    var img = document.getElementById('cw-qr-img'), wait = document.getElementById('cw-qr-wait');
    var msg = document.getElementById('cw-msg'), retry = document.getElementById('cw-retry');
    var stateEl = document.getElementById('cw-state');
    var qrTimer = null, stateTimer = null, tries = 0;

    function call(action) {
      var fd = new FormData();
      fd.append('_csrf', csrf);
      fd.append('action', action);
      fd.append('channel_id', chId);
      return fetch('/admin/evolution_connect.php', { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .catch(function () { return { ok: false }; });
    }
    function done() {
      clearInterval(qrTimer); clearInterval(stateTimer);
      document.getElementById('cw-steps').classList.add('hidden');
      document.getElementById('cw-done').classList.remove('hidden');
      stateEl.textContent = 'Connected';
      stateEl.classList.add('is-on');
    }
    function showQr() {
      return call('qr').then(function (r) {
        var b64 = r.qrcode_base64 || r.qr || r.base64 || null;
        if (b64) {
          img.src = b64.indexOf('data:') === 0 ? b64 : 'data:image/png;base64,' + b64;
          img.hidden = false; wait.hidden = true; retry.hidden = true;
          return;
        }
        if (r.count && r.count > 0) return; // already linked; the state poll will notice
        tries++;
        if (tries >= 3) {
          wait.textContent = 'We couldn\'t get a code right now.';
          retry.hidden = false;
        }
      });
    }
    function pollState() {
      call('state').then(function (r) { if (r && r.state === 'connected') done(); });
    }
    function start() {
      tries = 0; wait.hidden = false; wait.textContent = 'Getting your code…'; img.hidden = true;
      // Create is safe to repeat: the bridge answers "already exists"
      // and the webhook is set again.
      call('create').then(showQr).then(function () {
        clearInterval(qrTimer); clearInterval(stateTimer);
        qrTimer = setInterval(showQr, 25000);
        stateTimer = setInterval(pollState, 3000);
        pollState();
      });
    }
    retry.addEventListener('click', start);
    if (box.dataset.connected !== '1') start();
  })();
  </script>

<?php else: ?>
  <div class="card">
    <div class="card-head"><h2>Add a WhatsApp number</h2></div>
    <?php if (!$qrReady): ?>
      <p>Connecting by QR code isn't switched on yet. Please contact support to connect your number.</p>
    <?php else: ?>
      <p class="muted">Link the WhatsApp app on your business phone, the same way you link WhatsApp Web.
        It takes about a minute. You'll need the phone with you.</p>
      <form method="post" class="cw-add">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <label>Name for this number <small class="muted">(only your team sees it)</small>
          <input type="text" name="name" maxlength="100"
                 placeholder="<?= e(trim((string)$company['name']) . ' WhatsApp') ?>">
        </label>
        <button class="btn btn-primary" type="submit"><?= ui_icon('plus', 16) ?> Add number and show QR code</button>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php if ($channels): ?>
  <div class="card">
    <div class="card-head"><h2>Your WhatsApp numbers</h2></div>
    <ul class="cw-list">
      <?php foreach ($channels as $c):
        $on = $c['probe_state'] === 'connected';
        $inactive = $c['status'] !== 'active'; ?>
        <li>
          <span class="cw-dot <?= $on ? 'is-on' : '' ?>" aria-hidden="true"></span>
          <span class="cw-name"><?= e($c['name']) ?><?php if ($c['display_phone']): ?>
            <span class="muted small"><?= e($c['display_phone']) ?></span><?php endif; ?></span>
          <span class="muted small"><?= $inactive ? 'Turned off' : ($on ? 'Connected' : 'Not linked') ?></span>
          <?php if (!$inactive && (int)$c['id'] !== $selectedId): ?>
            <a class="btn btn-sm" href="/admin/connect_whatsapp.php?channel_id=<?= (int)$c['id'] ?>"><?= $on ? 'Check' : 'Show QR code' ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ul>
    <?php if ($selected): ?>
      <p class="small"><a href="/admin/connect_whatsapp.php">Add another number</a></p>
    <?php endif; ?>
  </div>
<?php endif; ?>

</div>
<?php layout_end(); ?>
