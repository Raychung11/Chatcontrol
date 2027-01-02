<?php
/**
 * Payment reminders: settings, schedule, WhatsApp templates, opt-outs (phase 67).
 *
 * Owners (super_admin) change settings; managers can look.
 * "Preview the next run" runs the sender in dry-run mode: it lists what
 * would be sent right now and sends nothing.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/reminders.php';

$current_user = require_role(['super_admin', 'manager']);
$companyId    = (int)$current_user['company_id'];
$userId       = (int)$current_user['id'];
$canEdit      = user_can_edit_settings($current_user);

if (!reminders_module_active($companyId)) {
    http_response_code(403);
    exit('The Payment reminders add-on is not enabled for this workspace.');
}

$db  = aiserve_db();
$msg = '';
$err = '';
$preview = null;

$chq = $db->prepare('SELECT * FROM channels WHERE company_id = ? AND status = "active" AND provider IN ("cloud_api","evolution","aiserve_chatbot") ORDER BY is_default DESC, id ASC');
$chq->execute([$companyId]);
$channels = $chq->fetchAll();
$channelById = [];
foreach ($channels as $c) $channelById[(int)$c['id']] = $c;

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    if ($action !== 'preview' && !$canEdit) { http_response_code(403); exit('Only the workspace owner can change reminder settings.'); }

    if ($action === 'save_settings') {
        $chId  = (int)($_POST['channel_id'] ?? 0);
        $start = max(0, min(23, (int)($_POST['send_start_hour'] ?? 9)));
        $end   = max(1, min(24, (int)($_POST['send_end_hour'] ?? 18)));
        $enabled = !empty($_POST['enabled']) ? 1 : 0;
        if (!isset($channelById[$chId])) $chId = 0;
        if ($end <= $start) {
            $err = 'The sending window must end after it starts.';
        } elseif ($enabled && $chId === 0) {
            $err = 'Choose the WhatsApp number reminders go out from before switching sending on.';
        } else {
            $db->prepare(
                'INSERT INTO reminder_settings
                    (company_id, enabled, channel_id, send_start_hour, send_end_hour, skip_sundays,
                     bridge_daily_cap, bridge_require_chat, default_pay_link, stop_reply_text, updated_by_user_id)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE enabled = VALUES(enabled), channel_id = VALUES(channel_id),
                    send_start_hour = VALUES(send_start_hour), send_end_hour = VALUES(send_end_hour),
                    skip_sundays = VALUES(skip_sundays), bridge_daily_cap = VALUES(bridge_daily_cap),
                    bridge_require_chat = VALUES(bridge_require_chat), default_pay_link = VALUES(default_pay_link),
                    stop_reply_text = VALUES(stop_reply_text), updated_by_user_id = VALUES(updated_by_user_id)'
            )->execute([
                $companyId, $enabled, $chId ?: null, $start, $end, !empty($_POST['skip_sundays']) ? 1 : 0,
                max(0, min(500, (int)($_POST['bridge_daily_cap'] ?? 30))), !empty($_POST['bridge_require_chat']) ? 1 : 0,
                reminders_clean_link((string)($_POST['default_pay_link'] ?? '')) ?: null,
                mb_substr(trim((string)($_POST['stop_reply_text'] ?? '')), 0, 500) ?: null, $userId,
            ]);
            log_activity($companyId, $userId, 'reminder_settings_saved', 'reminder_settings', $companyId, 'enabled=' . $enabled . ' channel=' . $chId);
            $msg = $enabled ? 'Saved. Reminders will go out during your sending hours.' : 'Saved. Sending is off.';
        }
    }

    if ($action === 'save_step') {
        $sid  = (int)($_POST['id'] ?? 0);
        $text = trim((string)($_POST['message_text'] ?? ''));
        $off  = max(-60, min(120, (int)($_POST['offset_days'] ?? 0)));
        if ($text === '') {
            $err = 'A reminder needs some wording.';
        } else {
            try {
                if ($sid > 0) {
                    $db->prepare('UPDATE reminder_steps SET offset_days = ?, message_text = ?, active = ? WHERE id = ? AND company_id = ?')
                       ->execute([$off, $text, !empty($_POST['active']) ? 1 : 0, $sid, $companyId]);
                } else {
                    $db->prepare('INSERT INTO reminder_steps (company_id, offset_days, message_text) VALUES (?, ?, ?)')
                       ->execute([$companyId, $off, $text]);
                }
                $msg = 'Reminder step saved.';
            } catch (PDOException $e) {
                $err = 'There is already a reminder ' . strtolower(reminders_offset_label($off)) . '.';
            }
        }
    }

    if ($action === 'delete_step') {
        $db->prepare('DELETE FROM reminder_steps WHERE id = ? AND company_id = ?')->execute([(int)($_POST['id'] ?? 0), $companyId]);
        $msg = 'Reminder step removed.';
    }

    if ($action === 'prepare_templates') {
        $n = reminders_prepare_templates($companyId);
        $msg = $n ? "Prepared $n WhatsApp template draft(s). Submit each one to Meta for approval below." : 'The templates are already up to date.';
    }

    if (in_array($action, ['submit_template', 'check_template'], true)) {
        $tq = $db->prepare('SELECT * FROM message_templates WHERE id = ? AND company_id = ? LIMIT 1');
        $tq->execute([(int)($_POST['template_id'] ?? 0), $companyId]);
        $tpl = $tq->fetch();
        $s = reminders_settings($companyId);
        $ch = $channelById[(int)$s['channel_id']] ?? null;
        if (!$tpl || !$ch) {
            $err = 'Choose a Cloud API number in the settings first.';
        } else {
            $r = $action === 'submit_template' ? reminders_meta_submit_template($ch, $tpl) : reminders_meta_sync_template($ch, $tpl);
            if ($r['ok']) {
                $msg = 'Template ' . $tpl['template_name'] . ': ' . $r['status'] . '.';
                log_activity($companyId, $userId, 'reminder_template_' . ($action === 'submit_template' ? 'submitted' : 'checked'), 'template', (int)$tpl['id'], $r['status']);
            } else {
                $err = 'Meta said: ' . $r['error'];
            }
        }
    }

    if ($action === 'remove_optout') {
        $db->prepare('DELETE FROM reminder_optouts WHERE id = ? AND company_id = ?')->execute([(int)($_POST['id'] ?? 0), $companyId]);
        log_activity($companyId, $userId, 'reminder_optout_removed', 'reminder_optout', (int)($_POST['id'] ?? 0));
        $msg = 'Removed from the stop list. Their paused invoices stay paused until you resume them.';
    }

    if ($action === 'preview') {
        $preview = reminders_process_company($db, $companyId, ['dry_run' => true, 'ignore_enabled' => true, 'ignore_window' => true]);
    }
}

$settings = reminders_settings($companyId);
$steps    = reminders_steps($companyId);
$chosen   = $channelById[(int)$settings['channel_id']] ?? null;
$isCloud  = $chosen && provider_name($chosen) === 'cloud_api';
$tplById  = [];
$tq = $db->prepare('SELECT * FROM message_templates WHERE company_id = ? AND template_name LIKE "pay\_reminder\_%"');
$tq->execute([$companyId]);
foreach ($tq->fetchAll() as $t) $tplById[(int)$t['id']] = $t;
$oq = $db->prepare('SELECT * FROM reminder_optouts WHERE company_id = ? ORDER BY created_at DESC LIMIT 200');
$oq->execute([$companyId]);
$optouts = $oq->fetchAll();
$cs = $db->prepare('SELECT name FROM companies WHERE id = ?');
$cs->execute([$companyId]);
$business = (string)($cs->fetchColumn() ?: '');
$sample = reminders_values(['customer_name' => 'Aisyah', 'invoice_number' => 'INV-1042', 'amount' => 350, 'currency' => 'RM',
                            'due_date' => date('Y-m-d', strtotime('+3 days')), 'pay_link' => ''], (string)$settings['default_pay_link']);

layout_start($current_user, 'Payment reminders · Settings', 'reminders_settings');
$dis = $canEdit ? '' : 'disabled';
?>
<style>
.rs-grid { display:grid; gap:14px; grid-template-columns:repeat(auto-fit,minmax(340px,1fr)); }
.rs-grid label, .rs-step label { display:block; font-size:12px; margin-top:8px; }
.rs-grid input[type=text], .rs-grid input[type=number], .rs-grid select, .rs-step textarea, .rs-step input[type=number] { width:100%; padding:6px 8px; margin-top:3px; }
.rs-step { border:1px solid var(--border, #e3e8ee); border-radius:10px; padding:12px; margin-top:10px; }
.rs-step textarea { min-height:110px; font-family:inherit; }
.rs-preview { white-space:pre-wrap; font-size:13px; background:rgba(37,211,102,.08); border-radius:8px; padding:8px 10px; margin-top:6px; }
.rs-log { white-space:pre-wrap; font-family:ui-monospace,monospace; font-size:12px; max-height:360px; overflow:auto; }
.rs-row { display:flex; gap:8px; align-items:center; flex-wrap:wrap; }
</style>

<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>
<?php if (!$canEdit): ?><div class="alert alert-info">Only the workspace owner can change these settings.</div><?php endif; ?>

<?php if ($chosen && !$isCloud): ?>
  <div class="alert alert-error">
    This number is linked through the WhatsApp Bridge, which WhatsApp does not officially support. Sending many reminders from it
    can get the number banned. Keep the daily cap low, or connect an official WhatsApp Cloud API number for reminders.
  </div>
<?php endif; ?>

<div class="rs-grid">
  <div class="card">
    <div class="card-head"><h2>Sending</h2></div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="save_settings">
      <label class="rs-row"><input type="checkbox" name="enabled" value="1" <?= !empty($settings['enabled']) ? 'checked' : '' ?> <?= $dis ?>> Send reminders</label>
      <label>Send from this WhatsApp number
        <select name="channel_id" <?= $dis ?>>
          <option value="0">Choose a number</option>
          <?php foreach ($channels as $c): ?>
            <option value="<?= (int)$c['id'] ?>" <?= (int)$settings['channel_id'] === (int)$c['id'] ? 'selected' : '' ?>>
              <?= e((string)$c['name']) ?> (<?= e(channel_provider_label((string)$c['provider'])) ?>)
            </option>
          <?php endforeach; ?>
        </select>
      </label>
      <div class="rs-row">
        <label style="flex:1;">From (hour) <input type="number" name="send_start_hour" min="0" max="23" value="<?= (int)$settings['send_start_hour'] ?>" <?= $dis ?>></label>
        <label style="flex:1;">Until (hour) <input type="number" name="send_end_hour" min="1" max="24" value="<?= (int)$settings['send_end_hour'] ?>" <?= $dis ?>></label>
      </div>
      <p class="muted small">Malaysia time. Each customer gets at most one reminder a day.</p>
      <label class="rs-row"><input type="checkbox" name="skip_sundays" value="1" <?= !empty($settings['skip_sundays']) ? 'checked' : '' ?> <?= $dis ?>> Never send on Sundays</label>
      <label>Pay link for invoices that don't have their own (optional)
        <input type="text" name="default_pay_link" value="<?= e((string)$settings['default_pay_link']) ?>" placeholder="https://" <?= $dis ?>></label>
      <label>Reply sent once when a customer asks to stop
        <input type="text" name="stop_reply_text" value="<?= e((string)$settings['stop_reply_text']) ?>" placeholder="<?= e(reminders_stop_reply([])) ?>" <?= $dis ?>></label>
      <fieldset style="margin-top:12px; border:1px solid var(--border, #e3e8ee); border-radius:8px; padding:8px 10px;">
        <legend class="small">WhatsApp Bridge numbers only</legend>
        <label>Most reminders per day <input type="number" name="bridge_daily_cap" min="0" max="500" value="<?= (int)$settings['bridge_daily_cap'] ?>" <?= $dis ?>></label>
        <label class="rs-row"><input type="checkbox" name="bridge_require_chat" value="1" <?= !empty($settings['bridge_require_chat']) ? 'checked' : '' ?> <?= $dis ?>> Only remind customers who have written to this number before</label>
      </fieldset>
      <?php if ($canEdit): ?><div style="margin-top:12px;"><button class="btn btn-primary" type="submit">Save</button></div><?php endif; ?>
    </form>
  </div>

  <div class="card">
    <div class="card-head"><h2>Preview the next run</h2></div>
    <p class="muted small">Shows what would be sent right now, with today's settings. Nothing is sent.</p>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="preview">
      <button class="btn" type="submit">Preview</button>
    </form>
    <?php if ($preview !== null): ?>
      <p><strong><?= (int)$preview['sent'] ?></strong> reminder(s) would go out now<?= $preview['skipped'] ? ', ' . (int)$preview['skipped'] . ' step(s) skipped' : '' ?>.</p>
      <div class="rs-log"><?= e(implode("\n", $preview['log']) ?: 'Nothing is due right now.') ?></div>
    <?php endif; ?>
  </div>
</div>

<div class="card">
  <div class="card-head"><h2>Reminder schedule</h2></div>
  <p class="muted small">You can use {name}, {invoice_no}, {amount}, {due_date}, {pay_link} and {business}. Keep the wording plain and about the invoice:
    offers or promotions make WhatsApp treat the message as marketing, which costs about six times more. If an invoice is added late,
    only the latest due step is sent, never a burst of old ones.</p>
  <?php foreach ($steps as $st):
      $tpl = $tplById[(int)($st['template_id'] ?? 0)] ?? null; ?>
    <div class="rs-step">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_step">
        <input type="hidden" name="id" value="<?= (int)$st['id'] ?>">
        <div class="rs-row">
          <strong><?= e(reminders_offset_label((int)$st['offset_days'])) ?></strong>
          <label style="margin:0;">Days from due date (minus = before)
            <input type="number" name="offset_days" value="<?= (int)$st['offset_days'] ?>" min="-60" max="120" style="width:90px;" <?= $dis ?>></label>
          <label class="rs-row" style="margin:0;"><input type="checkbox" name="active" value="1" <?= !empty($st['active']) ? 'checked' : '' ?> <?= $dis ?>> On</label>
        </div>
        <textarea name="message_text" <?= $dis ?>><?= e((string)$st['message_text']) ?></textarea>
        <div class="rs-preview"><?= e(reminders_render((string)$st['message_text'], $sample, $business)) ?></div>
        <?php if ($isCloud): ?>
          <p class="small">WhatsApp template: <?= $tpl ? '<code>' . e((string)$tpl['template_name']) . '</code> ' . e((string)$tpl['status'])
              . (!empty($tpl['meta_last_error']) ? ' — ' . e((string)$tpl['meta_last_error']) : '') : 'not prepared yet' ?></p>
        <?php endif; ?>
        <?php if ($canEdit): ?><button class="btn btn-sm" type="submit">Save step</button><?php endif; ?>
      </form>
      <?php if ($canEdit): ?>
        <div class="rs-row" style="margin-top:6px;">
          <form method="post" onsubmit="return confirm('Remove this reminder step?');">
            <?= csrf_field() ?><input type="hidden" name="action" value="delete_step"><input type="hidden" name="id" value="<?= (int)$st['id'] ?>">
            <button class="btn btn-sm btn-danger" type="submit">Remove step</button>
          </form>
          <?php if ($isCloud && $tpl && in_array($tpl['status'], ['draft', 'rejected'], true)): ?>
            <form method="post" onsubmit="return confirm('Send this template to Meta for review?');">
              <?= csrf_field() ?><input type="hidden" name="action" value="submit_template"><input type="hidden" name="template_id" value="<?= (int)$tpl['id'] ?>">
              <button class="btn btn-sm btn-primary" type="submit">Submit to Meta</button>
            </form>
          <?php endif; ?>
          <?php if ($isCloud && $tpl && !empty($tpl['meta_template_id'])): ?>
            <form method="post">
              <?= csrf_field() ?><input type="hidden" name="action" value="check_template"><input type="hidden" name="template_id" value="<?= (int)$tpl['id'] ?>">
              <button class="btn btn-sm" type="submit">Check status</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if ($canEdit): ?>
    <div class="rs-step">
      <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="save_step">
        <strong>Add a step</strong>
        <label>Days from due date (minus = before) <input type="number" name="offset_days" value="21" min="-60" max="120" style="width:90px;"></label>
        <textarea name="message_text" placeholder="Hi {name}, ..."></textarea>
        <button class="btn btn-sm" type="submit">Add step</button>
      </form>
    </div>
    <?php if ($isCloud): ?>
      <form method="post" style="margin-top:12px;">
        <?= csrf_field() ?><input type="hidden" name="action" value="prepare_templates">
        <button class="btn" type="submit">Prepare WhatsApp templates from these steps</button>
        <span class="muted small">Cloud API numbers can only send approved templates to customers who haven't written in the last 24 hours.
          Each step becomes a Utility template draft; edit a step and prepare again to refresh a draft.</span>
      </form>
    <?php endif; ?>
  <?php endif; ?>
</div>

<div class="card">
  <div class="card-head"><h2>Customers who asked to stop (<?= count($optouts) ?>)</h2></div>
  <p class="muted small">Anyone who replies STOP or berhenti is added here and never reminded again. Only remove someone if they ask to receive reminders again.</p>
  <?php if (!$optouts): ?><p class="muted">Nobody yet.</p><?php else: ?>
    <table class="data-table">
      <thead><tr><th>Number</th><th>When</th><th>Note</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($optouts as $o): ?>
        <tr><td>+<?= e((string)$o['wa_id']) ?></td><td><?= e(fmt_dt((string)$o['created_at'])) ?></td><td class="small"><?= e((string)($o['note'] ?? '')) ?></td>
          <td><?php if ($canEdit): ?>
            <form method="post" onsubmit="return confirm('Only do this if the customer asked to get reminders again. Remove from the stop list?');">
              <?= csrf_field() ?><input type="hidden" name="action" value="remove_optout"><input type="hidden" name="id" value="<?= (int)$o['id'] ?>">
              <button class="btn btn-sm" type="submit">Remove</button>
            </form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  <?php endif; ?>
</div>
<?php layout_end();
