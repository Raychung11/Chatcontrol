<?php
/**
 * Payment reminders: the workspace's own unpaid invoices (phase 67).
 *
 *   - Import invoices from CSV / Excel (Invoice No, Customer, Phone,
 *     Amount, Due Date, optional Pay Link and Currency).
 *   - Add one invoice by hand.
 *   - Mark paid, pause, resume or void; see each invoice's reminders.
 *
 * Reminders themselves are sent by cron/process_reminders.php once the
 * owner switches sending on in Reminder settings.
 */

require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/reminders.php';

$current_user = require_role(['super_admin', 'manager']);
$companyId    = (int)$current_user['company_id'];
$userId       = (int)$current_user['id'];

if (!reminders_module_active($companyId)) {
    http_response_code(403);
    exit('The Payment reminders add-on is not enabled for this workspace.');
}

$db  = aiserve_db();
$msg = '';
$err = '';
$importResult = null;

if (is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'import') {
        $importResult = reminders_import_file($_FILES['file'] ?? [], $companyId, $userId);
        if (!$importResult['ok']) $err = (string)$importResult['error'];
    }

    if ($action === 'add') {
        $invNo = mb_substr(trim((string)($_POST['invoice_number'] ?? '')), 0, 64);
        $wa    = reminders_normalize_phone((string)($_POST['phone'] ?? ''));
        $amt   = reminders_parse_amount((string)($_POST['amount'] ?? ''));
        $due   = reminders_parse_date((string)($_POST['due_date'] ?? ''));
        $name  = mb_substr(trim((string)($_POST['customer_name'] ?? '')), 0, 190);
        $link  = reminders_clean_link((string)($_POST['pay_link'] ?? ''));
        if ($invNo === '' || $wa === '' || $amt === null || $due === null) {
            $err = 'Please fill in the invoice number, a valid phone number, an amount and a due date.';
        } else {
            $c = $db->prepare('SELECT id FROM contacts WHERE company_id = ? AND wa_id = ? LIMIT 1');
            $c->execute([$companyId, $wa]);
            $contactId = (int)($c->fetchColumn() ?: 0) ?: null;
            try {
                $db->prepare(
                    'INSERT INTO customer_invoices
                        (company_id, contact_id, invoice_number, customer_name, wa_id, amount, due_date, pay_link, status, created_by_user_id)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, "open", ?)'
                )->execute([$companyId, $contactId, $invNo, $name ?: null, $wa, $amt, $due, $link ?: null, $userId]);
                log_activity($companyId, $userId, 'reminder_invoice_added', 'customer_invoice', (int)$db->lastInsertId(), $invNo);
                $msg = "Invoice $invNo added.";
            } catch (PDOException $e) {
                $err = "Invoice $invNo is already on the list.";
            }
        }
    }

    $rowActions = ['mark_paid' => ['paid', 'Marked paid'], 'pause' => ['paused', 'Paused by the team'],
                   'resume' => ['open', null], 'void' => ['void', 'Voided by the team']];
    if (isset($rowActions[$action])) {
        $id = (int)($_POST['id'] ?? 0);
        [$to, $note] = $rowActions[$action];
        $allowedFrom = match ($action) {
            'mark_paid' => ['open', 'paused', 'disputed'],
            'pause'     => ['open'],
            'resume'    => ['paused', 'disputed'],
            'void'      => ['open', 'paused', 'disputed'],
        };
        $in = implode(',', array_map(fn($s) => $db->quote($s), $allowedFrom));
        $u = $db->prepare(
            "UPDATE customer_invoices
                SET status = ?, status_note = ?, paid_at = IF(? = 'paid', NOW(), paid_at)
              WHERE id = ? AND company_id = ? AND status IN ($in)"
        );
        $u->execute([$to, $note, $to, $id, $companyId]);
        if ($u->rowCount() > 0) {
            log_activity($companyId, $userId, 'reminder_invoice_' . $action, 'customer_invoice', $id);
            $msg = match ($action) {
                'mark_paid' => 'Marked paid. No more reminders for this invoice.',
                'pause'     => 'Paused. No reminders until you resume it.',
                'resume'    => 'Resumed. Reminders continue from the next due step.',
                'void'      => 'Voided. No more reminders for this invoice.',
            };
        }
    }
    if ($msg !== '' && $err === '') {
        redirect('/admin/reminders_invoices.php?msg=' . rawurlencode($msg) . (isset($_GET['status']) ? '&status=' . rawurlencode((string)$_GET['status']) : ''));
    }
}
if ($msg === '' && isset($_GET['msg'])) $msg = mb_substr((string)$_GET['msg'], 0, 200);

// -------------------- Filters --------------------
$fStatus = (string)($_GET['status'] ?? 'active');
$fQ      = trim((string)($_GET['q'] ?? ''));
$where   = ['i.company_id = ?'];
$params  = [$companyId];
$statusSets = [
    'active'   => ['open', 'paused', 'disputed'],
    'overdue'  => ['open'],
    'disputed' => ['disputed'],
    'paid'     => ['paid'],
    'void'     => ['void'],
    'all'      => ['open', 'paused', 'disputed', 'paid', 'void'],
];
if (!isset($statusSets[$fStatus])) $fStatus = 'active';
$where[] = 'i.status IN (' . implode(',', array_fill(0, count($statusSets[$fStatus]), '?')) . ')';
array_push($params, ...$statusSets[$fStatus]);
if ($fStatus === 'overdue') { $where[] = 'i.due_date < CURDATE()'; }
if ($fQ !== '') {
    $where[] = '(i.invoice_number LIKE ? OR i.customer_name LIKE ? OR i.wa_id LIKE ?)';
    $like = '%' . $fQ . '%';
    array_push($params, $like, $like, $like);
}

$list = $db->prepare(
    'SELECT i.*,
            (SELECT COUNT(*) FROM reminder_sends s WHERE s.invoice_id = i.id AND s.status = "sent") AS sent_count,
            (SELECT MAX(s.sent_at) FROM reminder_sends s WHERE s.invoice_id = i.id AND s.status = "sent") AS last_sent_at,
            (SELECT 1 FROM reminder_optouts o WHERE o.company_id = i.company_id AND o.wa_id = i.wa_id LIMIT 1) AS opted_out,
            (SELECT cv.id FROM conversations cv WHERE cv.company_id = i.company_id AND cv.contact_id = i.contact_id
              ORDER BY cv.last_message_at DESC, cv.id DESC LIMIT 1) AS conv_id
       FROM customer_invoices i
      WHERE ' . implode(' AND ', $where) . '
      ORDER BY FIELD(i.status, "disputed", "open", "paused", "paid", "void"), i.due_date ASC, i.id ASC
      LIMIT 500'
);
$list->execute($params);
$rows = $list->fetchAll();

$sendsByInvoice = [];
if ($rows) {
    $ids = implode(',', array_map(fn($r) => (int)$r['id'], $rows));
    foreach ($db->query("SELECT * FROM reminder_sends WHERE invoice_id IN ($ids) ORDER BY offset_days ASC") as $s) {
        $sendsByInvoice[(int)$s['invoice_id']][] = $s;
    }
}

$k = $db->prepare(
    "SELECT SUM(status = 'open') AS open_n,
            COALESCE(SUM(CASE WHEN status = 'open' THEN amount END), 0) AS open_amt,
            COALESCE(SUM(CASE WHEN status = 'open' AND due_date < CURDATE() THEN amount END), 0) AS overdue_amt,
            SUM(status = 'disputed') AS disputed_n,
            COALESCE(SUM(CASE WHEN status = 'paid' AND paid_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') THEN amount END), 0) AS paid_month
       FROM customer_invoices WHERE company_id = ?"
);
$k->execute([$companyId]);
$kpi = $k->fetch() ?: [];
$settings = reminders_settings($companyId);

layout_start($current_user, 'Payment reminders · Invoices', 'reminders_invoices');
?>
<style>
.ri-kpis { display:grid; gap:10px; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); margin-bottom:14px; }
.ri-kpi { border:1px solid var(--border, #e3e8ee); border-radius:10px; padding:12px 14px; }
.ri-kpi .lbl { font-size:11px; text-transform:uppercase; letter-spacing:.04em; opacity:.7; }
.ri-kpi .val { font-size:20px; font-weight:700; }
.ri-tabs { display:flex; gap:6px; flex-wrap:wrap; margin:0 0 10px; }
.ri-tabs a { padding:5px 10px; border-radius:999px; border:1px solid var(--border, #e3e8ee); text-decoration:none; font-size:13px; }
.ri-tabs a.on { background:#25D366; color:#fff; border-color:#25D366; }
.ri-forms { display:grid; gap:14px; grid-template-columns:repeat(auto-fit,minmax(320px,1fr)); }
.ri-forms label { display:block; font-size:12px; margin-top:8px; }
.ri-forms input[type=text], .ri-forms input[type=date] { width:100%; padding:6px 8px; margin-top:3px; }
.ri-chip { display:inline-block; font-size:11px; padding:1px 7px; border-radius:999px; background:#eef2f6; color:#334155; }
.ri-chip.open { background:#e6f7ee; color:#0f7a3d; } .ri-chip.paid { background:#e8eefc; color:#1e40af; }
.ri-chip.paused { background:#f1f5f9; color:#475569; } .ri-chip.disputed { background:#fff1e6; color:#b45309; }
.ri-chip.void { background:#f1f5f9; color:#94a3b8; } .ri-chip.stop { background:#fdecec; color:#b91c1c; }
.ri-actions form { display:inline; }
.ri-sends { font-size:12px; margin:6px 0 0; padding-left:16px; }
.ri-overdue { color:#b45309; font-weight:600; }
</style>

<?php if (empty($settings['enabled'])): ?>
  <div class="alert alert-info">Reminders are not being sent yet. An owner can switch sending on in
    <a href="/admin/reminders_settings.php">Reminder settings</a> once the invoices below look right.</div>
<?php endif; ?>
<?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
<?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>
<?php if ($importResult && $importResult['ok']): ?>
  <div class="alert alert-success">
    Import done: <?= (int)$importResult['created'] ?> new, <?= (int)$importResult['updated'] ?> updated,
    <?= (int)$importResult['unchanged'] ?> unchanged, <?= (int)$importResult['skipped'] ?> skipped.
    <?php if ($importResult['errors']): ?>
      <ul class="small"><?php foreach ($importResult['errors'] as $line): ?><li><?= e($line) ?></li><?php endforeach; ?></ul>
    <?php endif; ?>
  </div>
<?php endif; ?>

<div class="ri-kpis">
  <div class="ri-kpi"><div class="lbl">Open invoices</div><div class="val"><?= (int)($kpi['open_n'] ?? 0) ?></div></div>
  <div class="ri-kpi"><div class="lbl">Open amount</div><div class="val"><?= e(reminders_fmt_amount((float)($kpi['open_amt'] ?? 0), 'RM')) ?></div></div>
  <div class="ri-kpi"><div class="lbl">Overdue</div><div class="val"><?= e(reminders_fmt_amount((float)($kpi['overdue_amt'] ?? 0), 'RM')) ?></div></div>
  <div class="ri-kpi"><div class="lbl">Need a person</div><div class="val"><?= (int)($kpi['disputed_n'] ?? 0) ?></div></div>
  <div class="ri-kpi"><div class="lbl">Paid this month</div><div class="val"><?= e(reminders_fmt_amount((float)($kpi['paid_month'] ?? 0), 'RM')) ?></div></div>
</div>

<div class="card">
  <div class="card-head"><h2>Invoices</h2></div>
  <div class="ri-tabs">
    <?php foreach (['active' => 'Active', 'overdue' => 'Overdue', 'disputed' => 'Need a person', 'paid' => 'Paid', 'void' => 'Voided', 'all' => 'All'] as $key => $label): ?>
      <a class="<?= $fStatus === $key ? 'on' : '' ?>" href="?status=<?= e($key) ?><?= $fQ !== '' ? '&q=' . rawurlencode($fQ) : '' ?>"><?= e($label) ?></a>
    <?php endforeach; ?>
    <form method="get" style="margin-left:auto; display:flex; gap:6px;">
      <input type="hidden" name="status" value="<?= e($fStatus) ?>">
      <input type="search" name="q" value="<?= e($fQ) ?>" placeholder="Invoice, name or phone">
      <button class="btn btn-sm" type="submit">Search</button>
    </form>
  </div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Invoice</th><th>Customer</th><th style="text-align:right;">Amount</th><th>Due</th><th>Status</th><th>Reminders</th><th></th></tr></thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="7" class="muted" style="text-align:center; padding:20px;">No invoices here yet. Import a file below to start.</td></tr>
      <?php endif; ?>
      <?php foreach ($rows as $r):
          $rid = (int)$r['id'];
          $overdue = $r['status'] === 'open' && $r['due_date'] < date('Y-m-d');
          $sends = $sendsByInvoice[$rid] ?? []; ?>
        <tr>
          <td><strong><?= e((string)$r['invoice_number']) ?></strong></td>
          <td><?= e((string)($r['customer_name'] ?: '—')) ?><div class="muted small">+<?= e((string)$r['wa_id']) ?></div></td>
          <td style="text-align:right;"><?= e(reminders_fmt_amount((float)$r['amount'], (string)$r['currency'])) ?></td>
          <td class="<?= $overdue ? 'ri-overdue' : '' ?>"><?= e(reminders_fmt_date((string)$r['due_date'])) ?></td>
          <td>
            <span class="ri-chip <?= e((string)$r['status']) ?>"><?= e($r['status'] === 'disputed' ? 'Needs a person' : ucfirst((string)$r['status'])) ?></span>
            <?php if (!empty($r['opted_out'])): ?><span class="ri-chip stop" title="Customer replied STOP">Opted out</span><?php endif; ?>
            <?php if (!empty($r['status_note'])): ?><div class="muted small"><?= e((string)$r['status_note']) ?></div><?php endif; ?>
          </td>
          <td>
            <?= (int)$r['sent_count'] ?> sent<?= $r['last_sent_at'] ? ', last ' . e(fmt_dt((string)$r['last_sent_at'], 'j M H:i')) : '' ?>
            <?php if ($sends): ?>
              <details><summary class="small">Details</summary>
                <ul class="ri-sends">
                  <?php foreach ($sends as $s): ?>
                    <li><?= e(reminders_offset_label((int)$s['offset_days'])) ?>: <?= e((string)$s['status']) ?>
                      <?= $s['sent_at'] ? '(' . e(fmt_dt((string)$s['sent_at'], 'j M H:i')) . ')' : '' ?>
                      <?php if (!empty($s['error_message'])): ?><span class="muted">— <?= e((string)$s['error_message']) ?></span><?php endif; ?></li>
                  <?php endforeach; ?>
                </ul>
              </details>
            <?php endif; ?>
          </td>
          <td class="ri-actions" style="white-space:nowrap;">
            <?php if (!empty($r['conv_id'])): ?><a class="btn btn-sm" href="/inbox/chat.php?id=<?= (int)$r['conv_id'] ?>">Chat</a><?php endif; ?>
            <?php foreach (['mark_paid' => ['Mark paid', ['open', 'paused', 'disputed']], 'pause' => ['Pause', ['open']],
                            'resume' => ['Resume', ['paused', 'disputed']], 'void' => ['Void', ['open', 'paused', 'disputed']]] as $act => [$lbl, $from]):
                if (!in_array($r['status'], $from, true)) continue; ?>
              <form method="post" <?= $act === 'void' ? 'onsubmit="return confirm(\'Void this invoice? No more reminders will be sent.\');"' : '' ?>>
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="<?= e($act) ?>">
                <input type="hidden" name="id" value="<?= $rid ?>">
                <button class="btn btn-sm<?= $act === 'mark_paid' ? ' btn-primary' : '' ?>" type="submit"><?= e($lbl) ?></button>
              </form>
            <?php endforeach; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<div class="ri-forms">
  <div class="card">
    <div class="card-head"><h2>Import invoices</h2></div>
    <p class="muted small">CSV or Excel with these columns: <strong>Invoice No, Customer, Phone, Amount, Due Date</strong>,
      and optionally <strong>Pay Link</strong> and <strong>Currency</strong>. Phone numbers like 012-345 6789 are fixed to 60123456789.
      Dates can be 2027-01-15 or 15/01/2027. Re-importing the same invoice number updates it; paid and voided invoices are left as they are.</p>
    <p class="muted small">Only import customers who gave you their WhatsApp number and agreed to hear from you there.</p>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="import">
      <input type="file" name="file" accept=".csv,.xlsx,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
      <div style="margin-top:10px;"><button class="btn btn-primary" type="submit">Import</button></div>
    </form>
  </div>
  <div class="card">
    <div class="card-head"><h2>Add one invoice</h2></div>
    <form method="post">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add">
      <label>Invoice number <input type="text" name="invoice_number" required maxlength="64"></label>
      <label>Customer name <input type="text" name="customer_name" maxlength="190"></label>
      <label>WhatsApp number <input type="text" name="phone" required placeholder="012-345 6789"></label>
      <label>Amount (RM) <input type="text" name="amount" required inputmode="decimal"></label>
      <label>Due date <input type="date" name="due_date" required></label>
      <label>Pay link (optional) <input type="text" name="pay_link" placeholder="https://"></label>
      <div style="margin-top:10px;"><button class="btn btn-primary" type="submit">Add invoice</button></div>
    </form>
  </div>
</div>
<?php layout_end();
