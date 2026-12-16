<?php
/**
 * /admin/evolution_connect.php — self-serve WhatsApp pairing.
 *
 * Workspace super_admin (or manager) picks one of their existing
 * Evolution channel rows, scans a QR from the paired phone, and the
 * portal wires up the webhook back to itself. No platform-admin
 * involvement needed.
 *
 * Backends:
 *   POST action=test       — probes /instance/connectionState to
 *                            verify base URL + API key are correct
 *   POST action=create     — POST /instance/create to spin up a new
 *                            Baileys session inside Evolution, then
 *                            POST /webhook/set to register OUR
 *                            /webhook/evolution.php as the target
 *   POST action=qr         — fetch the pair-code + QR PNG from
 *                            /instance/connect/<name>
 *   POST action=state      — poll /instance/connectionState; caches
 *                            the result on the channel row so the
 *                            channels_health page reflects it too
 *   POST action=logout     — DELETE /instance/logout/<name> to end
 *                            the current WhatsApp session (e.g. before
 *                            re-pairing a different phone)
 *   POST action=webhook    — re-register the webhook (idempotent)
 *
 * Every action is scoped to a channel_id that the current workspace
 * owns — no cross-workspace peek possible.
 */
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/channels.php';
require_once __DIR__ . '/../inc/evolution_api.php';

$current_user = require_role(['super_admin', 'manager']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();

/** Load a channel row, scoped to this workspace, or return null. */
function evo_channel(PDO $db, int $channelId, int $companyId): ?array
{
    if ($channelId <= 0) return null;
    $s = $db->prepare(
        "SELECT * FROM channels
         WHERE id = ? AND company_id = ? AND provider = 'evolution' LIMIT 1"
    );
    $s->execute([$channelId, $companyId]);
    $row = $s->fetch();
    if (!$row) return null;

    // Merge in platform-level defaults for any blank Evolution fields
    // so a workspace admin can pair a channel by only picking an
    // instance name — no need to know the base URL or the shared API
    // key. Persisted-on-first-use so the DB row reflects the values
    // actually being used; if the platform default rotates later,
    // the next channel_edit save will pick up the new value.
    if (empty($row['evolution_base_url']) || empty($row['evolution_api_key'])) {
        $d = evolution_platform_defaults();
        $newBase = !empty($row['evolution_base_url']) ? $row['evolution_base_url'] : $d['base_url'];
        $newKey  = !empty($row['evolution_api_key'])  ? $row['evolution_api_key']  : $d['api_key'];
        if ($newBase !== '' && $newKey !== '') {
            try {
                $db->prepare(
                    'UPDATE channels
                     SET evolution_base_url = COALESCE(NULLIF(evolution_base_url,""), ?),
                         evolution_api_key  = COALESCE(NULLIF(evolution_api_key, ""), ?)
                     WHERE id = ?'
                )->execute([$newBase, $newKey, $channelId]);
            } catch (Throwable $e) { /* fall through */ }
            $row['evolution_base_url'] = $newBase;
            $row['evolution_api_key']  = $newKey;
        }
    }
    return $row;
}

/** Compute the public webhook URL this portal advertises to Evolution. */
function evo_webhook_url(array $channel): string
{
    $base = defined('APP_BASE_URL') && APP_BASE_URL !== ''
        ? rtrim((string)APP_BASE_URL, '/')
        : ((!empty($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . ($_SERVER['HTTP_HOST'] ?? ''));
    return $base . '/webhook/evolution.php?ch=' . rawurlencode((string)($channel['webhook_token'] ?? ''));
}

// ==============================================================
// JSON action handler — driven by the wizard JS below
// ==============================================================
if (is_post() && !empty($_POST['action'])) {
    csrf_check();
    header('Content-Type: application/json; charset=utf-8');

    $action = (string)$_POST['action'];
    // Managers may view status and pair; ending / wiping the WhatsApp
    // session is workspace-owner only.
    if (in_array($action, ['logout', 'reset', 'delete'], true) && $current_user['role'] !== 'super_admin') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only the workspace owner (super admin) can log out, reset or delete the WhatsApp session.']);
        exit;
    }
    $chId   = (int)($_POST['channel_id'] ?? 0);
    $ch     = evo_channel($db, $chId, $companyId);
    if (!$ch) {
        echo json_encode(['ok' => false, 'error' => 'Channel not found or not owned by this workspace.']);
        exit;
    }

    switch ($action) {

        case 'test':
            // Reachability + auth check. 404 from connectionState still
            // proves the server + key work — it just means the instance
            // doesn't exist yet, which we'll create next.
            $r = evolution_connection_state($ch);
            echo json_encode([
                'ok'    => $r['ok'] || ($r['error'] ?? '') === 'HTTP 404',
                'state' => $r['state'] ?? 'unknown',
                'error' => $r['error'] ?? null,
            ]);
            exit;

        case 'create':
            // Create the Baileys session inside Evolution, then wire our
            // webhook so future MESSAGES_UPSERT events reach us.
            $r  = evolution_create_instance($ch);
            $wh = evolution_set_webhook($ch, evo_webhook_url($ch));
            log_activity($companyId, (int)$current_user['id'], 'evolution_instance_created',
                         'channel', $chId, evolution_instance_name($ch));
            echo json_encode([
                'ok'          => $r['ok'],
                'error'       => $r['error'] ?? null,
                'webhook_ok'  => $wh['ok'] ?? false,
                'webhook_url' => evo_webhook_url($ch),
            ]);
            exit;

        case 'qr':
            // Returns { ok, qrcode_base64, pairing_code, ... } — the JS
            // renders qrcode_base64 as an <img>.
            echo json_encode(evolution_get_qr($ch));
            exit;

        case 'webhook':
            $wh = evolution_set_webhook($ch, evo_webhook_url($ch));
            echo json_encode([
                'ok'          => $wh['ok'] ?? false,
                'webhook_url' => evo_webhook_url($ch),
                'error'       => $wh['error'] ?? null,
            ]);
            exit;

        case 'state':
            // Poll every ~3s while pairing. Also cache the result on
            // the channel row so /admin/channels_health.php reflects
            // the live probe state between health-ping-cron ticks.
            $r = evolution_connection_state($ch);
            if ($r['ok']) {
                $mapToProbe = [
                    'connected'    => 'connected',
                    'connecting'   => 'connecting',
                    'disconnected' => 'disconnected',
                ];
                $probe = $mapToProbe[$r['state']] ?? 'unknown';
                $prev  = (string)($ch['probe_state'] ?? 'unknown');
                if ($prev !== $probe) {
                    $db->prepare(
                        'UPDATE channels
                         SET probe_state = ?, probe_state_since = NOW(), probe_last_at = NOW()
                         WHERE id = ? LIMIT 1'
                    )->execute([$probe, $chId]);
                } else {
                    $db->prepare('UPDATE channels SET probe_last_at = NOW() WHERE id = ? LIMIT 1')
                       ->execute([$chId]);
                }
            }
            echo json_encode($r);
            exit;

        case 'logout':
            // Try both credential paths — a channel whose session went
            // sideways may still accept logout via the per-instance
            // token when the master key 401s.
            $r = evolution_hard_logout($ch);
            log_activity($companyId, (int)$current_user['id'], 'evolution_instance_logout',
                         'channel', $chId, $r['ok'] ? ('via ' . (string)$r['via']) : 'failed');
            echo json_encode([
                'ok'  => $r['ok'],
                'via' => $r['via'],
                'error' => $r['ok'] ? null : ('HTTP codes: ' . implode(',', $r['http_codes'])),
            ]);
            exit;

        case 'reset':
            // Hard reset for a stuck instance. Sequence matters:
            //   1. Hard-logout — tries the master key first, then the
            //      per-instance token from fetchInstances as a fallback
            //      (some Evolution builds only accept the instance
            //      token on mutating endpoints). Best-effort — a stuck
            //      session usually can't be logged out server-side.
            //   2. Delete the instance from Evolution (nukes stored keys
            //      + Baileys session data + creds). Idempotent — 404
            //      is fine.
            //   3. Create it fresh (regenerates session storage under
            //      the same instance name)
            //   4. Re-register OUR webhook so incoming events reach us
            //      once the customer re-pairs
            // The JS follows this up with a state poll + a fresh QR
            // fetch, so the operator sees a working QR seconds after
            // clicking without walking through the wizard again.
            //
            // Clear probe cache so the state row shows 'unknown' until
            // the next probe re-establishes it — visually signals the
            // reset actually happened.
            $steps = [];
            try {
                $hl = evolution_hard_logout($ch);
                $steps['logout'] = $hl['ok']
                    ? 'ok (via ' . (string)$hl['via'] . ')'
                    : 'skipped (no live session — codes: ' . implode(',', $hl['http_codes']) . ')';
            } catch (Throwable $e) { $steps['logout'] = 'error: ' . $e->getMessage(); }

            $del = evolution_delete_instance($ch);
            $steps['delete'] = $del['ok']
                ? 'ok'
                : ('failed HTTP ' . ($del['http_code'] ?? '?'));

            $cre = evolution_create_instance($ch);
            $steps['create'] = $cre['ok'] ? 'ok' : ('failed: ' . ($cre['error'] ?? ''));

            $wh = evolution_set_webhook($ch, evo_webhook_url($ch));
            $steps['webhook'] = ($wh['ok'] ?? false) ? 'ok' : 'failed';

            try {
                $db->prepare(
                    'UPDATE channels
                     SET probe_state = "unknown", probe_state_since = NOW(),
                         probe_last_at = NOW()
                     WHERE id = ?'
                )->execute([$chId]);
            } catch (Throwable $e) { /* noop */ }

            log_activity($companyId, (int)$current_user['id'], 'evolution_instance_reset',
                         'channel', $chId, evolution_instance_name($ch));
            echo json_encode([
                'ok'          => $cre['ok'] && ($wh['ok'] ?? false),
                'steps'       => $steps,
                'webhook_url' => evo_webhook_url($ch),
                'error'       => $cre['ok'] ? null : ($cre['error'] ?? 'create failed'),
            ]);
            exit;

        case 'restart':
            // Per-instance restart. Reboots ONLY this Baileys process
            // inside Evolution — other paired instances stay up. Useful
            // when a session is stuck in 'connecting' but Delete is
            // returning 400 (Evolution guards Delete on a mid-handshake
            // instance). A restart doesn't drop the paired session, it
            // just re-initializes the Baileys socket.
            $path = '/instance/restart/' . rawurlencode(evolution_instance_name($ch));
            $r = evolution_request($ch, 'POST', $path);
            log_activity($companyId, (int)$current_user['id'], 'evolution_instance_restart',
                         'channel', $chId, evolution_instance_name($ch));
            echo json_encode([
                'ok'        => $r['ok'],
                'http_code' => $r['http_code'],
                'error'     => $r['ok'] ? null : ('HTTP ' . $r['http_code']),
            ]);
            exit;

        case 'delete':
            // Fully remove the instance from Evolution. Idempotent —
            // 404 counts as success (nothing to delete). Also clears
            // the local probe cache so the state row visibly reflects
            // that the instance is gone until the next Create.
            $r = evolution_delete_instance($ch);
            try {
                $db->prepare(
                    'UPDATE channels
                     SET probe_state = "unknown", probe_state_since = NOW(), probe_last_at = NOW()
                     WHERE id = ?'
                )->execute([$chId]);
            } catch (Throwable $e) { /* noop */ }
            log_activity($companyId, (int)$current_user['id'], 'evolution_instance_deleted',
                         'channel', $chId, evolution_instance_name($ch));
            echo json_encode([
                'ok'        => $r['ok'],
                'http_code' => $r['http_code'],
                'error'     => $r['ok'] ? null : ('HTTP ' . $r['http_code']),
            ]);
            exit;

        case 'refresh_state':
            // Same as 'state' but forces a fresh probe + writes the
            // result back to channels.probe_state so the health page
            // reflects reality without waiting for the 5-minute cron.
            $r = evolution_connection_state($ch);
            $probe = $r['ok'] ? ($r['state'] ?? 'unknown') : 'disconnected';
            $prev  = (string)($ch['probe_state'] ?? 'unknown');
            try {
                if ($prev !== $probe) {
                    $db->prepare(
                        'UPDATE channels
                         SET probe_state = ?, probe_state_since = NOW(), probe_last_at = NOW()
                         WHERE id = ?'
                    )->execute([$probe, $chId]);
                } else {
                    $db->prepare('UPDATE channels SET probe_last_at = NOW() WHERE id = ?')
                       ->execute([$chId]);
                }
            } catch (Throwable $e) { /* noop */ }
            echo json_encode([
                'ok'    => $r['ok'],
                'state' => $probe,
                'prev'  => $prev,
                'error' => $r['ok'] ? null : ($r['error'] ?? 'probe failed'),
            ]);
            exit;
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
    exit;
}

// ==============================================================
// HTML wizard
// ==============================================================
$channels = $db->prepare(
    "SELECT id, name, evolution_base_url, evolution_api_key, evolution_instance,
            probe_state, probe_state_since, probe_last_at, display_phone
     FROM channels
     WHERE company_id = ? AND provider = 'evolution'
     ORDER BY id ASC"
);
$channels->execute([$companyId]);
$channels = $channels->fetchAll();

$selectedId = (int)($_GET['channel_id'] ?? ($channels[0]['id'] ?? 0));
$selected   = null;
foreach ($channels as $c) if ((int)$c['id'] === $selectedId) $selected = $c;

layout_start($current_user, '📱 Pair WhatsApp', 'evolution_connect');
?>
<style>
.ec-shell { max-width: 900px; }
.ec-picker { display:flex; gap:10px; align-items:center; margin-bottom:14px; flex-wrap:wrap; }
.ec-picker select { padding:8px 10px; font-size:14px; border:1px solid #d0d7de; border-radius:6px; min-width:280px; }
.ec-state-row {
  display:flex; gap:12px; align-items:center; padding:12px 14px;
  background:#fff; border:1px solid #e3e8ee; border-radius:10px;
  margin-bottom:12px; flex-wrap:wrap;
}
.ec-dot { width:12px; height:12px; border-radius:50%; display:inline-block; }
.ec-dot.connected  { background:#16A34A; box-shadow:0 0 0 3px rgba(22,163,74,.18); }
.ec-dot.connecting { background:#F59E0B; }
.ec-dot.disconnected { background:#DC2626; box-shadow:0 0 0 3px rgba(220,38,38,.15); }
.ec-dot.unknown    { background:#94a3b8; }
.ec-actions { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:14px; }
.ec-actions button { padding:8px 14px; border-radius:8px; border:1px solid #d0d7de; background:#fff; cursor:pointer; font-size:13.5px; }
.ec-actions button.primary { background:#25D366; color:#fff; border-color:#25D366; }
.ec-actions button.danger  { color:#DC2626; border-color:#fca5a5; background:#fff; }
.ec-actions button:disabled { opacity:.5; cursor:not-allowed; }
.ec-qr {
  background:#fff; border:1px solid #e3e8ee; border-radius:12px;
  padding:20px; text-align:center; margin-bottom:12px;
}
.ec-qr img { width:280px; height:280px; display:block; margin:0 auto; }
.ec-qr .code { margin-top:10px; font-family:ui-monospace,Menlo,Consolas,monospace; font-size:18px; letter-spacing:.15em; color:#0f172a; }
.ec-hint { color:#475569; font-size:13px; line-height:1.5; }
.ec-log {
  background:#0f172a; color:#e2e8f0; border-radius:8px; padding:10px 14px;
  font-family:ui-monospace,Menlo,Consolas,monospace; font-size:12px;
  margin-top:12px; max-height:180px; overflow-y:auto; white-space:pre-wrap;
}
</style>

<div class="ec-shell">
  <h1>📱 Pair WhatsApp <span class="muted small">(<?= e(bridge_brand()) ?>)</span></h1>
  <?php $__evoDefaults = evolution_platform_defaults(); ?>
  <p class="ec-hint">
    Pair a WhatsApp number to one of your <?= e(bridge_brand()) ?> channels.
    <?php if ($__evoDefaults['base_url'] !== '' && $__evoDefaults['api_key'] !== ''): ?>
      This platform runs a shared <?= e(bridge_brand()) ?> server, so you only need to give the channel an
      <strong>instance name</strong> on <a href="/admin/channels.php">Channels</a> — the base URL and API
      key auto-fill from the platform default.
    <?php else: ?>
      Requires the channel to already have its Base URL, API key, and instance name filled in
      on <a href="/admin/channels.php">Channels</a>.
    <?php endif; ?>
  </p>

  <?php if (!$channels): ?>
    <div class="alert alert-info">
      No <?= e(bridge_brand()) ?> channels yet. Go to <a href="/admin/channels.php">Channels → + New channel</a>,
      pick <strong><?= e(bridge_brand()) ?></strong> as the provider, then come back here.
    </div>
  <?php else: ?>
    <form method="get" class="ec-picker">
      <label>Channel:</label>
      <select name="channel_id" onchange="this.form.submit()">
        <?php foreach ($channels as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= (int)$c['id'] === $selectedId ? 'selected' : '' ?>>
            #<?= (int)$c['id'] ?> · <?= e((string)$c['name']) ?>
            <?php if (!empty($c['display_phone'])): ?>· <?= e((string)$c['display_phone']) ?><?php endif; ?>
          </option>
        <?php endforeach; ?>
      </select>
    </form>

    <?php if ($selected): ?>
      <div class="ec-state-row">
        <span class="ec-dot <?= e((string)($selected['probe_state'] ?? 'unknown')) ?>" id="ec-dot"></span>
        <strong id="ec-state-label">
          <?= e(ucfirst((string)($selected['probe_state'] ?? 'unknown'))) ?>
        </strong>
        <span class="muted small">·</span>
        <span class="muted small">Instance: <code><?= e((string)$selected['evolution_instance']) ?></code></span>
        <span class="muted small">·</span>
        <span class="muted small">Base: <code><?= e((string)$selected['evolution_base_url']) ?></code></span>
      </div>

      <?php
        // Ghost detection: an Evolution instance whose Baileys process
        // has been stuck in a non-terminal state for long enough that
        // a fresh QR scan won't help until a phone-side linked-device
        // entry is manually removed. The banner explains this directly
        // so an operator doesn't burn hours re-running the wizard.
        $ghost = evolution_ghost_detect($selected, 60);
        if ($ghost): ?>
        <div id="ec-ghost-banner"
             style="background:#fff7ed; border:1px solid #fdba74; border-left:4px solid #ea580c;
                    border-radius:10px; padding:14px 16px; margin-bottom:14px;">
          <div style="font-weight:600; color:#9a3412; margin-bottom:6px;">
            👻 Looks like a ghost session — new QR scans won't succeed until it's cleared
          </div>
          <div style="color:#7c2d12; font-size:13.5px; line-height:1.55;">
            This instance has been stuck in
            <strong><?= e((string)$ghost['stuck_state']) ?></strong> for
            <strong><?= (int)$ghost['stuck_minutes'] ?> minutes</strong>
            (since <?= e((string)$ghost['stuck_since']) ?>).
            The bridge almost certainly lost its credentials, but WhatsApp still
            has an old <em>linked-device</em> entry on the phone — and a fresh
            QR pair can't complete while that ghost entry survives.
            <br><br>
            <strong>What to do on the phone that owns this WhatsApp number:</strong>
            <ol style="margin: 8px 0 0 22px; padding: 0;">
              <li>Open <strong>WhatsApp → ⋮ menu → Linked devices</strong></li>
              <li>Look for an unfamiliar entry (often named
                  <em>Firefox / Chrome / a person's name</em>)
                  added around <?= e(date('M j', strtotime((string)$ghost['stuck_since']))) ?>.</li>
              <li>Tap it → <strong>Log out</strong> → confirm.</li>
              <li>Come back here and click <strong>🔄 Reset &amp; re-pair</strong>.</li>
              <li>Scan the new QR within 15 seconds.</li>
            </ol>
            <br>
            We can't remove the ghost entry server-side — WhatsApp requires
            the primary phone to consent to unlinking a device. Server-side
            resets alone will keep the state pinned to
            <em><?= e((string)$ghost['stuck_state']) ?></em> until the phone
            side is cleaned up.
          </div>
        </div>
      <?php endif; ?>

      <div class="ec-actions">
        <button type="button" id="ec-test">1. Test connection</button>
        <button type="button" id="ec-create" class="primary">2. Create instance + webhook</button>
        <button type="button" id="ec-qr" class="primary">3. Show QR to pair</button>
        <button type="button" id="ec-webhook">Re-register webhook</button>
        <button type="button" id="ec-reset"  class="danger"<?= $current_user['role'] !== 'super_admin' ? ' style="display:none"' : '' ?>>🔄 Reset &amp; re-pair</button>
        <button type="button" id="ec-logout" class="danger"<?= $current_user['role'] !== 'super_admin' ? ' style="display:none"' : '' ?>>Log out (end session)</button>
      </div>

      <!-- Advanced ops — collapsed by default so a normal pair doesn't
           overwhelm the operator with 10 buttons. Expand for stuck
           sessions, delete-from-Evolution, per-instance restart, and
           forced state refresh. -->
      <details style="margin-top:-8px; margin-bottom:14px;">
        <summary style="cursor:pointer; font-size:13px; color:#475569; user-select:none;">
          Advanced ops
        </summary>
        <div class="ec-actions" style="margin-top:10px;">
          <button type="button" id="ec-refresh-state">📡 Refresh state now</button>
          <button type="button" id="ec-restart">🔁 Restart instance</button>
          <button type="button" id="ec-delete" class="danger"<?= $current_user['role'] !== 'super_admin' ? ' style="display:none"' : '' ?>>🗑 Delete from the bridge</button>
        </div>
        <p class="ec-hint" style="margin-top:6px;">
          <strong>Refresh state</strong> re-probes the bridge and updates the dot without
          waiting for the 5-min health-ping cron. <strong>Restart instance</strong> reboots
          only THIS channel's bridge process (other paired channels stay up) — often the
          fastest fix when a session is stuck in Connecting but Delete keeps
          returning 400. <strong>Delete</strong> is a one-way nuke; you'll need to
          Create + Show QR again after.
        </p>
      </details>
      <p class="ec-hint" style="margin-top:-8px;">
        Stuck on <strong>Connecting</strong> for more than a minute? Click
        <strong>🔄 Reset &amp; re-pair</strong> — it nukes the stale instance
        on the bridge, rebuilds it, re-registers the webhook, and shows
        you a fresh QR so you can pair from scratch without walking
        through the wizard again.
      </p>

      <div id="ec-qr-panel" class="ec-qr" style="display:none;">
        <img id="ec-qr-img" src="" alt="Pair WhatsApp QR">
        <div class="code" id="ec-qr-code"></div>
        <div class="ec-hint" style="margin-top:8px;">
          On the phone: <strong>WhatsApp → Menu → Linked devices → Link a device</strong> → scan this QR.
          <br>QR refreshes every 30 seconds. Once paired, the dot turns 🟢 green above.
        </div>
      </div>

      <div class="ec-log" id="ec-log">Ready. Click <strong>1. Test connection</strong> to start.</div>

      <script>
      (function () {
        const chId = <?= (int)$selected['id'] ?>;
        const csrf = <?= json_encode(csrf_token()) ?>;

        const $ = id => document.getElementById(id);
        const dot   = $('ec-dot'), label = $('ec-state-label'), logEl = $('ec-log');
        const qrPanel = $('ec-qr-panel'), qrImg = $('ec-qr-img'), qrCode = $('ec-qr-code');

        function log(line, kind) {
          const ts = new Date().toLocaleTimeString();
          const color = kind === 'err' ? '#f87171' : kind === 'ok' ? '#4ade80' : '#93c5fd';
          logEl.innerHTML += `\n<span style="color:${color};">[${ts}] ${line}</span>`;
          logEl.scrollTop = logEl.scrollHeight;
        }
        async function call(action, extra = {}) {
          const fd = new FormData();
          fd.append('_csrf', csrf);
          fd.append('action', action);
          fd.append('channel_id', chId);
          for (const [k, v] of Object.entries(extra)) fd.append(k, v);
          const res  = await fetch(window.location.pathname, { method: 'POST', body: fd });
          const text = await res.text();
          try { return JSON.parse(text); } catch (e) { return { ok: false, error: 'Bad JSON: ' + text.slice(0, 200) }; }
        }
        function setState(state) {
          dot.className = 'ec-dot ' + (state || 'unknown');
          label.textContent = state ? state[0].toUpperCase() + state.slice(1) : 'Unknown';
          if (state === 'connected') {
            qrPanel.style.display = 'none';
            log('🎉 Paired! You can close this page.', 'ok');
          }
        }

        $('ec-test').onclick = async () => {
          log('Testing base URL + API key…');
          const r = await call('test');
          if (r.ok) log('✓ Reachable. Current state: ' + (r.state || 'unknown'), 'ok');
          else      log('✗ ' + (r.error || 'Unreachable'), 'err');
        };

        $('ec-create').onclick = async () => {
          log('Creating instance + registering webhook…');
          const r = await call('create');
          // Two independent signals need to succeed here: the create call
          // AND the webhook set. Previously `r.error === null` bailed us
          // to a false-success log when the endpoint 401'd with no body,
          // masking a stale API key. Report each leg on its own.
          if (r.ok) {
            log('✓ Instance created (or already exists)', 'ok');
          } else {
            log('✗ Create failed: ' + (r.error || 'unknown error — check API key on this channel'), 'err');
          }
          if (r.webhook_ok) {
            log('✓ Webhook registered → ' + (r.webhook_url || '?'), 'ok');
          } else {
            log('✗ Webhook registration failed — the bridge rejected the request', 'err');
          }
        };

        $('ec-qr').onclick = async () => {
          log('Fetching QR…');
          const r = await call('qr');
          // Different Evolution versions name the base64 field differently.
          // v2.3.7 returns 'qr', older builds return 'qrcode_base64' or
          // 'base64'. Accept any of them, then add the data:image/png
          // prefix if the value doesn't already have it.
          const b64 = r.qrcode_base64 || r.qr || r.base64 || null;
          const code = r.pairing_code || r.pairingCode || r.code || null;
          if (b64) {
            qrImg.src = b64.startsWith('data:') ? b64 : ('data:image/png;base64,' + b64);
            qrCode.textContent = code || '';
            qrPanel.style.display = 'block';
            log('✓ QR ready — scan from WhatsApp → Linked devices', 'ok');
            startPolling();
          } else if (r.count && r.count > 0) {
            log('Instance is already paired (state should show connected).', 'ok');
          } else {
            log('✗ Could not fetch QR: ' + (r.error || JSON.stringify(r)).slice(0, 200), 'err');
          }
        };

        $('ec-webhook').onclick = async () => {
          log('Re-registering webhook…');
          const r = await call('webhook');
          if (r.ok) log('✓ Webhook set → ' + r.webhook_url, 'ok');
          else      log('✗ ' + (r.error || 'failed'), 'err');
        };

        $('ec-logout').onclick = async () => {
          if (!confirm('Log this WhatsApp number out of the bridge? You\'ll need to re-scan a QR to pair again.')) return;
          log('Logging out…');
          const r = await call('logout');
          if (r.ok) { log('✓ Logged out', 'ok'); setState('disconnected'); }
          else      log('✗ ' + (r.error || 'failed'), 'err');
        };

        // 📡 Refresh state — force a fresh probe against Evolution and
        // update the local dot without waiting for the health-ping cron.
        $('ec-refresh-state').onclick = async () => {
          log('Refreshing state from the bridge…');
          const r = await call('refresh_state');
          if (r.ok) {
            setState(r.state);
            const changed = r.prev !== r.state;
            log('✓ State: ' + r.state + (changed ? ' (was ' + r.prev + ')' : ''), 'ok');
          } else {
            log('✗ ' + (r.error || 'probe failed'), 'err');
          }
        };

        // 🔁 Restart instance — reboot only this Baileys process.
        // Often the fastest fix for a stuck Connecting when Delete
        // returns 400.
        $('ec-restart').onclick = async () => {
          if (!confirm('Restart this instance?\n\n'
                     + 'This reboots only this channel\'s bridge process. '
                     + 'Other paired channels are unaffected. Any in-progress '
                     + 'pairing on the phone will need to restart.')) return;
          log('Restarting instance…');
          const r = await call('restart');
          if (r.ok) {
            log('✓ Restart requested. Give the bridge ~5 seconds to re-open.', 'ok');
            setTimeout(async () => {
              const st = await call('state');
              if (st.ok) setState(st.state);
            }, 5000);
          } else {
            log('✗ Restart failed: ' + (r.error || 'unknown'), 'err');
          }
        };

        // 🗑 Delete from Evolution — one-way nuke.
        $('ec-delete').onclick = async () => {
          if (!confirm('Delete this instance from the bridge?\n\n'
                     + 'This removes ALL session data. You\'ll need to Create '
                     + '+ Show QR again to pair. This is one-way.')) return;
          log('Deleting instance…');
          const r = await call('delete');
          if (r.ok) {
            log('✓ Instance deleted from the bridge.', 'ok');
            setState('unknown');
          } else {
            log('✗ Delete failed: ' + (r.error || 'unknown'), 'err');
          }
        };

        // 🔄 Reset & re-pair — hard reset for a stuck 'connecting' session.
        // Runs logout → delete → create → webhook in one shot, then
        // immediately fetches a fresh QR so the operator doesn't have to
        // rewalk the wizard. Each step is logged so a partial failure
        // (e.g. logout failed because there was nothing to log out of)
        // is transparent instead of hidden.
        $('ec-reset').onclick = async () => {
          if (!confirm('Reset this WhatsApp number on the bridge?\n\n'
                     + 'This nukes the stuck session, rebuilds the instance, '
                     + 'and shows a fresh QR. Any in-progress pairing on the '
                     + 'phone will need to be restarted.')) return;
          log('Resetting…');
          const r = await call('reset');
          const steps = r.steps || {};
          for (const k of ['logout','delete','create','webhook']) {
            const s = steps[k];
            if (!s) continue;
            const label = k.charAt(0).toUpperCase() + k.slice(1);
            (s === 'ok' ? log : log)(
              (s === 'ok' ? '✓ ' : '· ') + label + ': ' + s,
              s === 'ok' ? 'ok' : (s.startsWith('failed') ? 'err' : '')
            );
          }
          if (!r.ok) {
            log('✗ Reset did not complete: ' + (r.error || 'see steps above'), 'err');
            return;
          }
          log('✓ Reset complete. Fetching fresh QR…', 'ok');
          // Small delay so Baileys has a beat to open its socket before
          // /instance/connect asks for the QR.
          await new Promise((r) => setTimeout(r, 1000));
          $('ec-qr').click();
          // And bump the state row so the dot reflects the fresh
          // instance immediately.
          const st = await call('state');
          if (st.ok) setState(st.state);
        };

        // Live poll — cheap, only runs while the tab is visible.
        let pollTimer = null;
        function startPolling() {
          if (pollTimer) return;
          pollTimer = setInterval(async () => {
            if (document.hidden) return;
            const r = await call('state');
            if (r.ok) setState(r.state);
          }, 3000);
        }
        // Kick off one immediate probe on load so the dot reflects reality.
        (async () => {
          const r = await call('state');
          if (r.ok) setState(r.state);
          if (r.state !== 'connected') startPolling();
        })();
      })();
      </script>
    <?php endif; ?>
  <?php endif; ?>
</div>

<?php layout_end(); ?>
