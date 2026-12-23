<?php
/**
 * Workspace dashboard.
 *
 * The old dashboard was five stat cards + a "recent activity" table.
 * As the product has grown (multi-channel, broadcasts, flows, branches,
 * rotation, comment inbox) that gave no sense of what was going on.
 * This version adds:
 *
 *   - KPI tiles (open, unassigned, avg first-response today, messages today)
 *   - A 14-day message-volume trend chart
 *   - Agent workload (horizontal bars) and channel breakdown (stacked)
 *   - Live alerts (unassigned pile-up, expiring windows, failed sends,
 *     failed flow instances, running broadcasts)
 *   - Quick-action tiles (new chat, broadcast, import, flow)
 *   - Recent activity table (kept, with channel column)
 *
 * All queries are one-shot per widget - the dashboard is meant to be
 * refreshed on load, not polled every 5s. Every card either shows a
 * number or an actionable link; nothing is decorative.
 *
 * Design: dataviz procedure - form first, color LAST. Single hue for
 * magnitude-over-time (area chart uses one brand green). Categorical
 * hues for the channel breakdown are distinct in both hue AND
 * lightness so red-green colorblind viewers can still tell them apart.
 * All queries wrap potentially-missing tables (flows, broadcasts) in
 * try/catch so a half-migrated workspace still renders.
 */

require_once __DIR__ . '/inc/layout.php';
require_once __DIR__ . '/inc/channels.php';   // channels_stale_banner_html()
require_once __DIR__ . '/inc/inbox_query.php'; // inbox_visibility_where()

$current_user = require_login();
$companyId    = (int)$current_user['company_id'];
$userId       = (int)$current_user['id'];
$db           = aiserve_db();
$role         = $current_user['role'] ?? 'agent';
// Link targets: broadcasts / import / flows require manager+; the
// webhook log is platform-admin only (admin/webhook_log.php).
$canManageTools = in_array($role, ['super_admin', 'manager'], true);
$canWebhookLog  = $role === 'super_admin' && is_platform_admin();

// Same role / channel / branch visibility as the inbox list, so
// restricted users only see numbers / rows for chats they can open.
// Aliases: conversations c, contacts ct.
[$visWhere, $visParams] = inbox_visibility_where($current_user);
$visSql = $visWhere ? ' AND ' . implode(' AND ', $visWhere) : '';
// Message-based counts only need the conversation join when restricted.
$msgVisJoin = $visSql !== ''
    ? ' INNER JOIN conversations c ON c.id = m.conversation_id INNER JOIN contacts ct ON ct.id = c.contact_id'
    : '';

// -------------------- KPI tiles --------------------
$stats = $db->prepare(
    'SELECT
       SUM(c.status <> "closed")                                        AS open_total,
       SUM(c.assigned_user_id IS NULL AND c.status <> "closed")         AS unassigned,
       SUM(c.assigned_user_id = ? AND c.status <> "closed")             AS mine,
       SUM(c.status = "escalated")                                      AS escalated,
       SUM(c.status = "closed" AND DATE(c.updated_at) = CURDATE())      AS closed_today
     FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     WHERE c.company_id = ?' . $visSql
);
$stats->execute(array_merge([$userId, $companyId], $visParams));
$stats = $stats->fetch() ?: [];

$msgsTodayStmt = $db->prepare(
    'SELECT COUNT(*) FROM messages m' . $msgVisJoin . '
     WHERE m.company_id = ? AND DATE(m.created_at) = CURDATE()' . $visSql
);
$msgsTodayStmt->execute(array_merge([$companyId], $visParams));
$msgsToday = (int)$msgsTodayStmt->fetchColumn();

$avgResp = $db->prepare(
    'SELECT AVG(TIMESTAMPDIFF(SECOND, c.last_customer_message_at, c.first_response_at))
     FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     WHERE c.company_id = ?
       AND DATE(c.first_response_at) = CURDATE()
       AND c.first_response_at IS NOT NULL
       AND c.last_customer_message_at IS NOT NULL
       AND c.first_response_at >= c.last_customer_message_at' . $visSql
);
$avgResp->execute(array_merge([$companyId], $visParams));
$avgRespSecs = (int)($avgResp->fetchColumn() ?: 0);

// -------------------- 14-day message volume --------------------
$vol = $db->prepare(
    'SELECT DATE(m.created_at) AS d, COUNT(*) AS n
     FROM messages m' . $msgVisJoin . '
     WHERE m.company_id = ?
       AND m.created_at >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)' . $visSql . '
     GROUP BY DATE(m.created_at)'
);
$vol->execute(array_merge([$companyId], $visParams));
$volByDate = [];
foreach ($vol->fetchAll() as $r) { $volByDate[(string)$r['d']] = (int)$r['n']; }

$volumeSeries = [];
for ($i = 13; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i day"));
    $volumeSeries[] = ['date' => $d, 'n' => (int)($volByDate[$d] ?? 0)];
}
$maxVol = 1;
foreach ($volumeSeries as $p) if ($p['n'] > $maxVol) $maxVol = $p['n'];

// -------------------- Agent workload (top 8) --------------------
$workload = $db->prepare(
    'SELECT u.name, COUNT(c.id) AS n
     FROM users u
     LEFT JOIN conversations c
       ON c.assigned_user_id = u.id AND c.status <> "closed"
     WHERE u.company_id = ? AND u.status = "active" AND u.role IN ("agent","manager")
     GROUP BY u.id, u.name
     ORDER BY n DESC, u.name
     LIMIT 8'
);
$workload->execute([$companyId]);
$workload = $workload->fetchAll();
$maxWorkload = 1;
foreach ($workload as $w) if ((int)$w['n'] > $maxWorkload) $maxWorkload = (int)$w['n'];

// -------------------- Channel breakdown --------------------
$byChannel = $db->prepare(
    'SELECT COALESCE(ch.name, "Unassigned") AS name,
            COALESCE(ch.provider, "none")   AS provider,
            COUNT(c.id) AS n
     FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     LEFT JOIN channels ch ON ch.id = c.channel_id
     WHERE c.company_id = ? AND c.status <> "closed"' . $visSql . '
     GROUP BY ch.id, ch.name, ch.provider
     ORDER BY n DESC'
);
$byChannel->execute(array_merge([$companyId], $visParams));
$byChannel = $byChannel->fetchAll();
$channelTotal = 0;
foreach ($byChannel as $c) $channelTotal += (int)$c['n'];

// -------------------- Automation status --------------------
$flowsRunning = 0;
$flowsWaiting = 0;
$flowsFailed  = 0;
try {
    $flowsRunning = (int)$db->query("SELECT COUNT(*) FROM flow_instances fi INNER JOIN flows f ON f.id = fi.flow_id WHERE f.company_id = $companyId AND fi.status = 'running'")->fetchColumn();
    $flowsWaiting = (int)$db->query("SELECT COUNT(*) FROM flow_instances fi INNER JOIN flows f ON f.id = fi.flow_id WHERE f.company_id = $companyId AND fi.status = 'waiting'")->fetchColumn();
    $flowsFailed  = (int)$db->query("SELECT COUNT(*) FROM flow_instances fi INNER JOIN flows f ON f.id = fi.flow_id WHERE f.company_id = $companyId AND fi.status = 'failed' AND fi.completed_at >= NOW() - INTERVAL 24 HOUR")->fetchColumn();
} catch (Throwable $e) { /* flow tables may not exist yet — silently skip */ }

$broadcastsRunning = 0;
try {
    $broadcastsRunning = (int)$db->query("SELECT COUNT(*) FROM broadcasts WHERE company_id = $companyId AND status = 'running'")->fetchColumn();
} catch (Throwable $e) { /* ok */ }

$failedStmt = $db->prepare(
    "SELECT COUNT(*) FROM messages m" . $msgVisJoin . "
     WHERE m.company_id = ? AND m.status = 'failed'
       AND m.created_at >= NOW() - INTERVAL 24 HOUR" . $visSql
);
$failedStmt->execute(array_merge([$companyId], $visParams));
$failedSends24h = (int)$failedStmt->fetchColumn();

$windowStmt = $db->prepare(
    "SELECT COUNT(*) FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     WHERE c.company_id = ? AND c.status <> 'closed'
       AND c.service_window_expires_at IS NOT NULL
       AND c.service_window_expires_at BETWEEN NOW() AND NOW() + INTERVAL 1 HOUR" . $visSql
);
$windowStmt->execute(array_merge([$companyId], $visParams));
$windowExpiringSoon = (int)$windowStmt->fetchColumn();

// -------------------- Alerts (only shown when actionable) --------------------
$alerts = [];
if ((int)($stats['unassigned'] ?? 0) >= 10) {
    $alerts[] = ['level' => 'warning', 'msg' => (int)$stats['unassigned'] . ' unassigned conversations — assign or reroute before customers wait longer.', 'href' => '/inbox/index.php?filter=unassigned'];
}
if ($windowExpiringSoon > 0) {
    $alerts[] = ['level' => 'warning', 'msg' => "$windowExpiringSoon conversation(s) with 24-hour reply window expiring within an hour.", 'href' => '/inbox/index.php?filter=all'];
}
if ($failedSends24h > 0) {
    // Only platform admins can open the webhook log; everyone else gets
    // the alert without a dead link.
    $alerts[] = ['level' => 'serious', 'msg' => "$failedSends24h failed message send(s) in the last 24 hours.", 'href' => $canWebhookLog ? '/admin/webhook_log.php' : ''];
}
if ($flowsFailed > 0 && $canManageTools) {
    $alerts[] = ['level' => 'warning', 'msg' => "$flowsFailed flow instance(s) failed in the last 24 hours.", 'href' => '/admin/flows.php'];
}
if ((int)($stats['escalated'] ?? 0) > 0) {
    $alerts[] = ['level' => 'serious', 'msg' => (int)$stats['escalated'] . ' escalated conversation(s) waiting.', 'href' => '/inbox/index.php?filter=escalated'];
}

// -------------------- Recent activity --------------------
$recent = $db->prepare(
    'SELECT c.id, c.status, c.last_message_text, c.last_message_at,
            ct.display_name, ct.wa_id, u.name AS agent_name,
            ch.name AS channel_name
     FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     LEFT  JOIN users     u  ON u.id = c.assigned_user_id
     LEFT  JOIN channels  ch ON ch.id = c.channel_id
     WHERE c.company_id = ?' . $visSql . '
     ORDER BY c.last_message_at DESC LIMIT 10'
);
$recent->execute(array_merge([$companyId], $visParams));
$recent = $recent->fetchAll();

// -------------------- Helpers --------------------
$fmtDur = function (int $s): string {
    if ($s <= 0)   return '—';
    if ($s < 60)   return $s . 's';
    if ($s < 3600) return round($s / 60) . 'm';
    return round($s / 3600, 1) . 'h';
};
$brandColor = '#25D366';
// Categorical palette — distinct hue AND lightness so red-green
// colorblind readers still tell adjacent series apart.
$palette = ['#16A34A', '#2563EB', '#9333EA', '#F59E0B', '#EA580C', '#0891B2', '#DB2777', '#65A30D'];

// ---- Get started checklist (owners and managers, new workspaces) ----
// Five or six setup steps that tick themselves off from real data. The card
// hides once all are done, or when the user hides it.
$setupSteps = [];
if ($canManageTools) {
    $q = function (string $sql, array $p = []) use ($db): int {
        try { $st = $db->prepare($sql); $st->execute($p); return (int)$st->fetchColumn(); }
        catch (Throwable $e) { return 0; }
    };
    $isOwner = $role === 'super_admin';
    // register.php creates an empty Cloud API channel, so "connected"
    // means a channel with real credentials, a linked phone, a web or
    // chatbot channel, or simply that a customer message has arrived.
    $channelReady = $q(
        "SELECT COUNT(*) FROM channels WHERE company_id = ? AND status = 'active' AND (
            (provider = 'cloud_api' AND COALESCE(phone_number_id, '') <> '' AND COALESCE(access_token, '') <> '')
         OR (provider = 'evolution' AND (evolution_status = 'connected' OR probe_state = 'connected'))
         OR provider NOT IN ('cloud_api', 'evolution'))",
        [$companyId]
    ) > 0 || $q("SELECT COUNT(*) FROM messages WHERE company_id = ? AND direction = 'incoming'", [$companyId]) > 0;
    // Message templates only matter for WhatsApp Business (Cloud API)
    // numbers that are actually set up; QR-linked numbers don't use them.
    $usesTemplates = $q(
        "SELECT COUNT(*) FROM channels WHERE company_id = ? AND status = 'active'
           AND provider = 'cloud_api' AND COALESCE(phone_number_id, '') <> '' AND COALESCE(access_token, '') <> ''",
        [$companyId]
    ) > 0;
    $aiRepliesOn = $q(
        'SELECT COUNT(*) FROM companies WHERE id = ? AND ai_enabled = 1 AND (ai_first_touch = 1 OR ai_always_on = 1)',
        [$companyId]
    ) > 0;
    $setupSteps = [
        ['done' => $channelReady,
         'label' => 'Connect your WhatsApp number',
         'href' => $isOwner ? '/admin/connect_whatsapp.php' : '', 'cta' => 'Connect',
         'note' => $isOwner ? '' : 'The workspace owner can do this.'],
        ['done' => $q("SELECT COUNT(*) FROM users WHERE company_id = ? AND status = 'active'", [$companyId]) > 1,
         'label' => 'Invite a teammate',
         'href' => $isOwner ? '/admin/users.php' : '', 'cta' => 'Invite',
         'note' => $isOwner ? '' : 'The workspace owner can do this.'],
        ['done' => $q('SELECT COUNT(*) FROM auto_replies WHERE company_id = ?', [$companyId]) > 0,
         'label' => 'Set a greeting or auto reply',
         'href' => '/admin/auto_replies.php', 'cta' => 'Set up', 'note' => ''],
        ['done' => $aiRepliesOn,
         'label' => 'Turn on AI replies',
         'href' => $isOwner ? '/admin/ai_settings.php' : '', 'cta' => 'Turn on',
         'note' => $isOwner ? '' : 'The workspace owner can do this.'],
        ['done' => $q("SELECT COUNT(*) FROM messages WHERE company_id = ? AND direction = 'outgoing'", [$companyId]) > 0,
         'label' => 'Send your first message',
         'href' => '/inbox/new_chat.php', 'cta' => 'Try it', 'note' => ''],
    ];
    if ($usesTemplates) {
        array_splice($setupSteps, 3, 0, [[
            'done' => $q('SELECT COUNT(*) FROM message_templates WHERE company_id = ?', [$companyId]) > 0,
            'label' => 'Add message templates',
            'href' => '/admin/templates.php', 'cta' => 'Add', 'note' => '',
        ]]);
    }
}
$setupDone  = count(array_filter($setupSteps, fn($st) => $st['done']));
$showSetup  = $setupSteps && $setupDone < count($setupSteps);
$noMessagesYet = array_sum(array_column($volumeSeries, 'n')) === 0;

layout_start($current_user, 'Dashboard', 'dashboard');
?>
<?php
// Ingestion-health banner — same helper the inbox uses. Surfaces the
// "channel silently stopped receiving messages" case at the top of
// the boss's dashboard so gateway outages get spotted BEFORE the
// operations team notices the drop in conversations.
echo channels_stale_banner_html($companyId, 24, in_array($current_user['role'] ?? '', ['super_admin', 'manager'], true));
?>

<style>
:root {
  --dash-surface:    #ffffff;
  --dash-surface-2:  #f6f9fb;
  --dash-ink:        #0f172a;
  --dash-ink-muted:  #64748b;
  --dash-border:     #e3e8ee;
  --dash-good:       #16A34A;
  --dash-warn:       #F59E0B;
  --dash-serious:    #DC2626;
  --dash-brand:      <?= e($brandColor) ?>;
}
@media (prefers-color-scheme: dark) {
  :root {
    --dash-surface:   #0f172a;
    --dash-surface-2: #1e293b;
    --dash-ink:       #f8fafc;
    --dash-ink-muted: #94a3b8;
    --dash-border:    #334155;
  }
}
.dash-wrap { display: grid; gap: 16px; }
.dash-kpi-row {
  display: grid; gap: 12px;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
}
.dash-kpi {
  background: var(--dash-surface); border: 1px solid var(--dash-border);
  border-radius: 12px; padding: 16px; text-decoration: none;
  color: inherit; display: block; transition: transform .1s, border-color .1s;
}
.dash-kpi:hover { transform: translateY(-1px); border-color: var(--dash-brand); }
.dash-kpi .label {
  color: var(--dash-ink-muted); font-size: 12.5px;
  text-transform: uppercase; letter-spacing: .04em; margin-bottom: 4px;
}
.dash-kpi .value {
  font-size: 28px; font-weight: 700; line-height: 1.1;
  color: var(--dash-ink);
}
.dash-kpi .sub {
  color: var(--dash-ink-muted); font-size: 12px; margin-top: 4px;
}
.dash-kpi .value.warn    { color: var(--dash-warn); }
.dash-kpi .value.serious { color: var(--dash-serious); }
.dash-kpi .value.good    { color: var(--dash-good); }

.dash-actions {
  display: grid; gap: 8px;
  grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
}
.dash-action {
  display: flex; align-items: center; gap: 10px;
  padding: 12px 14px; background: var(--dash-surface);
  border: 1px solid var(--dash-border); border-radius: 10px;
  color: var(--dash-ink); text-decoration: none; font-weight: 500;
}
.dash-action:hover { border-color: var(--dash-brand); background: var(--dash-surface-2); }
.dash-action .ico { font-size: 20px; }

.dash-grid {
  display: grid; gap: 16px;
  grid-template-columns: 2fr 1fr;
}
@media (max-width: 900px) { .dash-grid { grid-template-columns: 1fr; } }

.dash-card {
  background: var(--dash-surface); border: 1px solid var(--dash-border);
  border-radius: 12px; padding: 16px;
}
.dash-card h3 {
  margin: 0 0 12px; font-size: 12.5px; text-transform: uppercase;
  letter-spacing: .04em; color: var(--dash-ink-muted); font-weight: 600;
}
.dash-card .card-sub {
  font-size: 12px; color: var(--dash-ink-muted); margin-bottom: 8px;
}

/* Volume area chart */
.dash-vol svg { display: block; width: 100%; height: 200px; }
.dash-vol .grid { stroke: var(--dash-border); stroke-width: 1; opacity: .6; }
.dash-vol .axis { fill: var(--dash-ink-muted); font-size: 10px; }
.dash-vol .area { fill: var(--dash-brand); fill-opacity: .12; }
.dash-vol .line { stroke: var(--dash-brand); stroke-width: 2; fill: none; stroke-linejoin: round; }
.dash-vol .dot  { fill: var(--dash-brand); transition: r .1s; cursor: default; }
.dash-vol .dot:hover { r: 6; }

/* Horizontal bars — agent workload */
.dash-bars { display: grid; gap: 8px; }
.dash-bar-row {
  display: grid; grid-template-columns: 140px 1fr 40px;
  align-items: center; gap: 10px; font-size: 13px;
}
.dash-bar-row .name {
  color: var(--dash-ink); overflow: hidden;
  white-space: nowrap; text-overflow: ellipsis;
}
.dash-bar-row .bar-track {
  background: var(--dash-surface-2); height: 10px; border-radius: 6px;
  overflow: hidden; border: 1px solid var(--dash-border);
}
.dash-bar-row .bar-fill {
  height: 100%; background: var(--dash-brand); border-radius: 4px 0 0 4px;
}
.dash-bar-row .bar-fill.zero { background: var(--dash-ink-muted); opacity: .35; }
.dash-bar-row .n {
  text-align: right; color: var(--dash-ink); font-weight: 600;
}

/* Stacked channel bar */
.dash-stack-bar {
  height: 24px; border-radius: 6px; overflow: hidden;
  display: flex; border: 1px solid var(--dash-border);
  background: var(--dash-surface-2);
}
.dash-stack-bar > span {
  display: block; height: 100%;
  border-right: 2px solid var(--dash-surface);
}
.dash-stack-bar > span:last-child { border-right: none; }
.dash-stack-legend {
  display: grid; gap: 6px; margin-top: 10px;
  grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
  font-size: 12.5px; color: var(--dash-ink);
}
.dash-stack-legend .sw {
  display: inline-block; width: 10px; height: 10px;
  border-radius: 3px; margin-right: 6px; vertical-align: middle;
}
.dash-stack-legend .n { color: var(--dash-ink-muted); }

/* Automation row cards */
.dash-auto-row {
  display: flex; justify-content: space-between; align-items: center;
  padding: 10px 12px; background: var(--dash-surface-2);
  border-radius: 8px; text-decoration: none; color: var(--dash-ink);
}
.dash-auto-row:hover { background: var(--dash-border); }
.dash-auto-row .title { font-weight: 600; }
.dash-auto-row .sub   { font-size: 12px; color: var(--dash-ink-muted); }
.dash-auto-row .ico   { font-size: 22px; }

/* Alerts */
.dash-alerts { display: grid; gap: 8px; }
.dash-alert {
  display: flex; align-items: center; gap: 10px;
  padding: 10px 12px; border-radius: 8px;
  color: var(--dash-ink); text-decoration: none;
  border: 1px solid transparent; transition: transform .1s;
}
.dash-alert:hover { transform: translateX(2px); }
.dash-alert.warning {
  background: #FEF3C7; border-color: #FCD34D; color: #78350F;
}
.dash-alert.serious {
  background: #FEE2E2; border-color: #FCA5A5; color: #7F1D1D;
}
@media (prefers-color-scheme: dark) {
  .dash-alert.warning { background: rgba(245,158,11,.12); color: #FDE68A; border-color: rgba(245,158,11,.35); }
  .dash-alert.serious { background: rgba(220,38,38,.15); color: #FCA5A5; border-color: rgba(220,38,38,.4); }
}

/* Recent activity */
.dash-recent table { width: 100%; border-collapse: collapse; }
.dash-recent th, .dash-recent td {
  padding: 8px 6px; border-bottom: 1px solid var(--dash-border);
  text-align: left; font-size: 13px;
}
.dash-recent th {
  color: var(--dash-ink-muted); font-weight: 500;
  font-size: 11.5px; text-transform: uppercase; letter-spacing: .04em;
}
.dash-recent tr:hover td { background: var(--dash-surface-2); }
.dash-recent a { color: var(--dash-ink); text-decoration: none; }
.dash-recent a:hover { text-decoration: underline; }

.dash-empty {
  color: var(--dash-ink-muted); font-style: italic;
  padding: 20px 0; text-align: center;
}
</style>

<div class="dash-wrap">

  <?php if ($showSetup): ?>
  <!-- ============ Get started checklist ============ -->
  <section class="setup-card" id="setup-card" data-company="<?= (int)$companyId ?>" aria-labelledby="setup-title">
    <div class="setup-head">
      <div>
        <h2 id="setup-title">Get started</h2>
        <p class="muted small">A few steps to get your team answering WhatsApp chats here.</p>
      </div>
      <div class="setup-progress-text"><?= (int)$setupDone ?> of <?= count($setupSteps) ?> done</div>
    </div>
    <div class="setup-bar" role="progressbar" aria-valuemin="0" aria-valuemax="<?= count($setupSteps) ?>" aria-valuenow="<?= (int)$setupDone ?>">
      <span style="width: <?= (int)round($setupDone / count($setupSteps) * 100) ?>%"></span>
    </div>
    <ol class="setup-steps">
      <?php foreach ($setupSteps as $st): ?>
        <li class="<?= $st['done'] ? 'is-done' : '' ?>">
          <span class="setup-check" aria-hidden="true"><?= $st['done'] ? ui_icon('check', 14) : '' ?></span>
          <span class="setup-label"><?= e($st['label']) ?>
            <?php if (!$st['done'] && $st['note'] !== ''): ?><span class="muted small"> · <?= e($st['note']) ?></span><?php endif; ?>
          </span>
          <?php if ($st['done']): ?>
            <span class="setup-done-text">Done</span>
          <?php elseif ($st['href'] !== ''): ?>
            <a class="btn btn-sm" href="<?= e($st['href']) ?>"><?= e($st['cta']) ?></a>
          <?php endif; ?>
        </li>
      <?php endforeach; ?>
    </ol>
    <button type="button" class="setup-hide" id="setup-hide">Hide this checklist</button>
  </section>
  <script>
  (function () {
    var card = document.getElementById('setup-card');
    if (!card) return;
    var key = 'aiserve_setup_hidden_' + card.dataset.company;
    try { if (localStorage.getItem(key) === '1') { card.hidden = true; return; } } catch (e) {}
    document.getElementById('setup-hide').addEventListener('click', function () {
      try { localStorage.setItem(key, '1'); } catch (e) {}
      card.hidden = true;
    });
  })();
  </script>
  <?php endif; ?>

  <!-- ============ Alerts (only when actionable) ============ -->
  <?php if ($alerts): ?>
    <div class="dash-alerts">
      <?php foreach ($alerts as $a): ?>
        <?php if ($a['href'] !== ''): ?>
        <a class="dash-alert <?= e($a['level']) ?>" href="<?= e($a['href']) ?>">
        <?php else: ?>
        <div class="dash-alert <?= e($a['level']) ?>">
        <?php endif; ?>
          <span style="font-size:18px;" aria-hidden="true">
            <?= $a['level'] === 'serious' ? '⛔' : '⚠️' ?>
          </span>
          <span style="flex:1;"><?= e($a['msg']) ?></span>
          <?php if ($a['href'] !== ''): ?><span aria-hidden="true">→</span><?php endif; ?>
        <?= $a['href'] !== '' ? '</a>' : '</div>' ?>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <!-- ============ KPI tiles ============ -->
  <div class="dash-kpi-row">
    <a class="dash-kpi" href="/inbox/index.php?filter=all">
      <div class="label">Open conversations</div>
      <div class="value"><?= (int)($stats['open_total'] ?? 0) ?></div>
      <div class="sub"><?= (int)($stats['closed_today'] ?? 0) ?> closed today</div>
    </a>
    <a class="dash-kpi" href="/inbox/index.php?filter=unassigned">
      <div class="label">Unassigned</div>
      <div class="value <?= (int)($stats['unassigned'] ?? 0) >= 10 ? 'warn' : '' ?>">
        <?= (int)($stats['unassigned'] ?? 0) ?>
      </div>
      <div class="sub">Assign to route to an agent</div>
    </a>
    <a class="dash-kpi" href="/inbox/index.php?filter=mine">
      <div class="label">Assigned to me</div>
      <div class="value"><?= (int)($stats['mine'] ?? 0) ?></div>
      <div class="sub">Your open queue</div>
    </a>
    <div class="dash-kpi dash-kpi-static">
      <div class="label">Avg first response · today</div>
      <div class="value <?= $avgRespSecs > 3600 ? 'warn' : ($avgRespSecs > 0 ? 'good' : '') ?>">
        <?= e($fmtDur($avgRespSecs)) ?>
      </div>
      <div class="sub">Customer wait until first reply</div>
    </div>
    <div class="dash-kpi dash-kpi-static">
      <div class="label">Messages today</div>
      <div class="value"><?= (int)$msgsToday ?></div>
      <div class="sub">All inbound + outbound</div>
    </div>
  </div>

  <!-- ============ Quick actions ============ -->
  <div class="dash-actions">
    <a class="dash-action" href="/inbox/new_chat.php">
      <span class="ico" aria-hidden="true">💬</span><span>Start a new chat</span>
    </a>
    <?php if ($canManageTools): ?>
    <a class="dash-action" href="/admin/broadcasts.php">
      <span class="ico" aria-hidden="true">📣</span><span>New broadcast</span>
    </a>
    <a class="dash-action" href="/contact_import.php">
      <span class="ico" aria-hidden="true">📄</span><span>Import contacts</span>
    </a>
    <a class="dash-action" href="/admin/flows.php">
      <span class="ico" aria-hidden="true">🔀</span><span>Message flows</span>
    </a>
    <?php endif; ?>
  </div>

  <!-- ============ Volume chart + Agent workload ============ -->
  <div class="dash-grid">

    <div class="dash-card dash-vol">
      <h3>Message volume · last 14 days</h3>
      <?php if ($noMessagesYet): ?>
      <div class="dash-empty dash-empty-chart">
        <strong>No messages in the last 14 days.</strong>
        <span>Once customers message your WhatsApp number, daily totals show up here.</span>
      </div>
      <?php else: ?>
      <div class="card-sub">Peak day: <strong><?= (int)$maxVol ?></strong> messages</div>
      <?php
        $chartW = 600; $chartH = 180;
        $padL   = 30;  $padR   = 12; $padT = 12; $padB = 22;
        $plotW  = $chartW - $padL - $padR;
        $plotH  = $chartH - $padT - $padB;
        $count  = count($volumeSeries);
        $stepX  = $plotW / max($count - 1, 1);
        $pts    = [];
        foreach ($volumeSeries as $i => $p) {
            $x = $padL + $i * $stepX;
            $y = $padT + $plotH - ($p['n'] / max($maxVol, 1)) * $plotH;
            $pts[] = [$x, $y];
        }
        $line = implode(' ', array_map(fn($p) => $p[0] . ',' . $p[1], $pts));
        $area = $line . ' ' . end($pts)[0] . ',' . ($padT + $plotH)
              . ' ' . $padL . ',' . ($padT + $plotH);
      ?>
      <svg viewBox="0 0 <?= $chartW ?> <?= $chartH ?>" preserveAspectRatio="none"
           role="img" aria-label="Daily message volume, last 14 days">
        <?php for ($g = 0; $g <= 2; $g++):
          $gy = $padT + $plotH - ($g / 2) * $plotH; ?>
          <line class="grid" x1="<?= $padL ?>" x2="<?= $chartW - $padR ?>"
                y1="<?= $gy ?>" y2="<?= $gy ?>"/>
          <text class="axis" x="<?= $padL - 6 ?>" y="<?= $gy + 4 ?>" text-anchor="end">
            <?= (int)round(($g / 2) * $maxVol) ?>
          </text>
        <?php endfor; ?>
        <polygon class="area" points="<?= e($area) ?>"/>
        <polyline class="line" points="<?= e($line) ?>"/>
        <?php foreach ($volumeSeries as $i => $p):
          [$x, $y] = $pts[$i]; ?>
          <circle class="dot" cx="<?= $x ?>" cy="<?= $y ?>" r="3">
            <title><?= e(date('D M j', strtotime($p['date']))) ?>: <?= (int)$p['n'] ?> messages</title>
          </circle>
        <?php endforeach; ?>
        <?php foreach ($volumeSeries as $i => $p):
          if ($i % 2 !== 0 && $i !== $count - 1) continue;
          [$x] = $pts[$i]; ?>
          <text class="axis" x="<?= $x ?>" y="<?= $chartH - 6 ?>" text-anchor="middle">
            <?= e(date('j/n', strtotime($p['date']))) ?>
          </text>
        <?php endforeach; ?>
      </svg>
      <?php endif; ?>
    </div>

    <div class="dash-card">
      <h3>Agent workload · open</h3>
      <?php if (!$workload): ?>
        <div class="dash-empty">No active agents yet.</div>
      <?php else: ?>
        <div class="dash-bars">
          <?php foreach ($workload as $w):
            $n   = (int)$w['n'];
            $pct = $maxWorkload > 0 ? ($n / $maxWorkload) * 100 : 0; ?>
            <div class="dash-bar-row">
              <div class="name" title="<?= e($w['name']) ?>"><?= e($w['name']) ?></div>
              <div class="bar-track">
                <div class="bar-fill <?= $n === 0 ? 'zero' : '' ?>"
                     style="width: <?= $n === 0 ? 100 : max(2, (float)$pct) ?>%;"></div>
              </div>
              <div class="n"><?= $n ?></div>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ============ Channels + Automation ============ -->
  <div class="dash-grid">

    <div class="dash-card">
      <h3>Open conversations by channel</h3>
      <?php if ($channelTotal === 0): ?>
        <div class="dash-empty">No open conversations right now.</div>
      <?php else: ?>
        <div class="dash-stack-bar" role="img"
             aria-label="Channel breakdown of open conversations">
          <?php foreach ($byChannel as $i => $c):
            $n   = (int)$c['n'];
            $pct = ($n / max($channelTotal, 1)) * 100;
            $col = $palette[$i % count($palette)]; ?>
            <span style="width: <?= (float)$pct ?>%; background: <?= e($col) ?>;"
                  title="<?= e($c['name']) ?>: <?= $n ?> (<?= round($pct) ?>%)"></span>
          <?php endforeach; ?>
        </div>
        <div class="dash-stack-legend">
          <?php foreach ($byChannel as $i => $c):
            $col = $palette[$i % count($palette)]; ?>
            <div>
              <span class="sw" style="background: <?= e($col) ?>;"></span>
              <?= e($c['name']) ?>
              <span class="n"> · <?= (int)$c['n'] ?></span>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <div class="dash-card">
      <h3>Automation</h3>
      <div style="display:grid; gap: 10px;">
        <?php if ($canManageTools): ?>
        <a class="dash-auto-row" href="/admin/flows.php">
          <div>
            <div class="title">Message flows</div>
            <div class="sub">
              <?= $flowsRunning ?> running · <?= $flowsWaiting ?> waiting
              <?php if ($flowsFailed): ?>· <span style="color: var(--dash-serious);"><?= $flowsFailed ?> failed</span><?php endif; ?>
            </div>
          </div>
          <div class="ico" aria-hidden="true">🔀</div>
        </a>
        <a class="dash-auto-row" href="/admin/broadcasts.php">
          <div>
            <div class="title">Broadcasts</div>
            <div class="sub"><?= $broadcastsRunning ?> running</div>
          </div>
          <div class="ico" aria-hidden="true">📣</div>
        </a>
        <?php endif; ?>
        <?php if ($canWebhookLog): ?>
        <a class="dash-auto-row" href="/admin/webhook_log.php">
        <?php else: ?>
        <div class="dash-auto-row">
        <?php endif; ?>
          <div>
            <div class="title"><?= $canWebhookLog ? 'Webhook log' : 'Failed sends' ?></div>
            <div class="sub">
              <?= $failedSends24h ?> failed send(s) · last 24h
            </div>
          </div>
          <div class="ico" aria-hidden="true">📡</div>
        <?= $canWebhookLog ? '</a>' : '</div>' ?>
      </div>
    </div>
  </div>

  <!-- ============ Recent activity ============ -->
  <div class="dash-card dash-recent">
    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
      <h3 style="margin:0;">Latest activity</h3>
      <a class="btn btn-sm" href="/inbox/index.php">Open inbox →</a>
    </div>
    <?php if (!$recent): ?>
      <div class="dash-empty">No conversations yet. When customers message your WhatsApp number, they show up here.</div>
    <?php else: ?>
      <table>
        <thead>
          <tr>
            <th>Customer</th>
            <th>Channel</th>
            <th>Last message</th>
            <th>Status</th>
            <th>Assigned</th>
            <th>Time</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($recent as $r): ?>
            <tr>
              <td>
                <a href="/inbox/chat.php?id=<?= (int)$r['id'] ?>" style="font-weight:500;">
                  <?= e($r['display_name'] ?: $r['wa_id']) ?>
                </a>
              </td>
              <td style="color: var(--dash-ink-muted);"><?= e($r['channel_name'] ?: '—') ?></td>
              <td><?= e(mb_strimwidth((string)$r['last_message_text'], 0, 60, '…')) ?></td>
              <td><?= status_badge($r['status']) ?></td>
              <td style="color: var(--dash-ink-muted);"><?= e($r['agent_name'] ?: 'Unassigned') ?></td>
              <td style="color: var(--dash-ink-muted);"><?= e(relative_time($r['last_message_at'])) ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

</div>

<?php layout_end(); ?>
