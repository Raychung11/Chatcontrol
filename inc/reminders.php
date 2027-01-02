<?php
/**
 * Payment reminders add-on (phase 67).
 *
 * A workspace loads its OWN unpaid customer invoices. The cron worker
 * (cron/process_reminders.php) sends each customer a friendly WhatsApp
 * reminder on a schedule of steps (days before / on / after the due date)
 * until the invoice is paid, paused or voided. Replies land in the normal
 * shared inbox because reminders reuse the customer's open conversation.
 *
 * Guard rails built in here, on purpose:
 *   - Sends only inside the workspace's sending hours (default 9 AM to
 *     6 PM Malaysia time), optionally never on Sundays.
 *   - At most one reminder per customer per day, across all invoices.
 *   - Customers who reply STOP (or berhenti) are never reminded again.
 *   - A reply that disputes the invoice or says it's paid pauses the
 *     schedule and leaves the chat for a person (AI auto-reply skipped).
 *   - The invoice status is re-read right before every send.
 *   - Cloud API numbers send approved utility templates (outside the 24h
 *     window Meta only allows templates). Bridge (unofficial) numbers
 *     send plain text, capped per day and, by default, only to customers
 *     who have written to that number before, to lower the ban risk.
 *   - Only the most recent due step is sent. When an invoice is imported
 *     late, older missed steps are recorded as skipped, so a customer
 *     never receives a burst of catch-up reminders.
 *
 * This is for a business reminding its own customers about its own
 * invoices. It is not a debt-collection service for third parties.
 */

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/channels.php';
require_once __DIR__ . '/provider.php';
require_once __DIR__ . '/broadcasts.php';

/** Placeholders a step's wording may use. Order = Meta template {{n}} order. */
const REMINDER_PLACEHOLDERS = ['name', 'invoice_no', 'amount', 'due_date', 'pay_link'];

/** Exact replies that stop reminders (after trimming punctuation, any case). */
const REMINDER_STOP_WORDS = ['stop', 'berhenti', 'unsubscribe', 'stop reminder', 'stop reminders', '停止', '停'];

// =============================================================
// Module gate + settings
// =============================================================

// reminders_module_active() lives in inc/helpers.php (the sidebar needs it on every page).

/** The workspace's reminder settings, with defaults when no row exists yet. */
function reminders_settings(int $companyId): array
{
    $defaults = [
        'company_id' => $companyId, 'enabled' => 0, 'channel_id' => null,
        'send_start_hour' => 9, 'send_end_hour' => 18, 'skip_sundays' => 1,
        'bridge_daily_cap' => 30, 'bridge_require_chat' => 1,
        'default_pay_link' => '', 'stop_reply_text' => '', 'last_run_at' => null,
    ];
    $s = aiserve_db()->prepare('SELECT * FROM reminder_settings WHERE company_id = ? LIMIT 1');
    $s->execute([$companyId]);
    $row = $s->fetch();
    return $row ? array_merge($defaults, $row) : $defaults;
}

/** The reply sent once when a customer asks to stop reminders. */
function reminders_stop_reply(array $settings): string
{
    $t = trim((string)($settings['stop_reply_text'] ?? ''));
    return $t !== '' ? $t
        : "OK, we've stopped payment reminders for you. If you need anything, just reply here and our team will help.";
}

/** Default schedule: offset days => wording. Used the first time a workspace opens the add-on. */
function reminders_default_steps(): array
{
    $tail = "\n\nIf you've already paid, please ignore this or reply with your receipt. Reply STOP to stop these reminders.";
    return [
        -3 => "Hi {name}, this is a friendly reminder from {business}. Invoice {invoice_no} for {amount} is due on {due_date}. You can pay here: {pay_link}" . $tail,
        0  => "Hi {name}, invoice {invoice_no} from {business} for {amount} is due today ({due_date}). You can pay here: {pay_link}" . $tail,
        3  => "Hi {name}, invoice {invoice_no} from {business} for {amount} was due on {due_date} and is still open. You can pay here: {pay_link}" . $tail,
        7  => "Hi {name}, a reminder from {business} that invoice {invoice_no} for {amount} is now 7 days past its due date of {due_date}. You can pay here: {pay_link}\n\nIf something about this invoice isn't right, just reply and our team will look into it." . $tail,
        14 => "Hi {name}, invoice {invoice_no} from {business} for {amount} is still unpaid, 14 days after its due date of {due_date}. Please pay here: {pay_link}, or reply to let us know when you plan to pay.\n\nIf something about this invoice isn't right, just reply and our team will look into it." . $tail,
    ];
}

/**
 * The workspace's steps, ordered by offset. Seeds the default schedule the
 * first time (only when the workspace has no steps at all).
 *
 * @return array<int,array> rows of reminder_steps
 */
function reminders_steps(int $companyId, bool $activeOnly = false): array
{
    $db = aiserve_db();
    $c = $db->prepare('SELECT COUNT(*) FROM reminder_steps WHERE company_id = ?');
    $c->execute([$companyId]);
    if ((int)$c->fetchColumn() === 0) {
        $ins = $db->prepare('INSERT IGNORE INTO reminder_steps (company_id, offset_days, message_text) VALUES (?, ?, ?)');
        foreach (reminders_default_steps() as $off => $text) $ins->execute([$companyId, $off, $text]);
    }
    $sql = 'SELECT * FROM reminder_steps WHERE company_id = ?' . ($activeOnly ? ' AND active = 1' : '') . ' ORDER BY offset_days ASC';
    $s = $db->prepare($sql);
    $s->execute([$companyId]);
    return $s->fetchAll();
}

/** "3 days before due", "On the due date", "7 days after due". */
function reminders_offset_label(int $offset): string
{
    if ($offset === 0) return 'On the due date';
    $n = abs($offset);
    return $n . ' day' . ($n === 1 ? '' : 's') . ($offset < 0 ? ' before due' : ' after due');
}

/** Meta-safe template name for a step: pay_reminder_before_3, pay_reminder_due, pay_reminder_after_7. */
function reminders_template_name(int $offset): string
{
    if ($offset === 0) return 'pay_reminder_due';
    return 'pay_reminder_' . ($offset < 0 ? 'before_' : 'after_') . abs($offset);
}

// =============================================================
// Parsing helpers (import)
// =============================================================

/** Digits only, international form. Malaysian 01x numbers get the 60 prefix. '' when invalid. */
function reminders_normalize_phone(string $raw): string
{
    $digits = preg_replace('/\D/', '', $raw) ?? '';
    if (strlen($digits) > 10 && strncmp($digits, '00', 2) === 0) $digits = substr($digits, 2);
    if (strlen($digits) >= 9 && strlen($digits) <= 11 && $digits[0] === '0') $digits = '60' . substr($digits, 1);
    $len = strlen($digits);
    return ($len < 8 || $len > 15) ? '' : $digits;
}

/**
 * Parse a due date from a spreadsheet cell. Accepts 2027-01-05, 05/01/2027
 * (day first, as Malaysia writes it), 5-1-2027, 5.1.2027, "5 Jan 2027" and
 * Excel serial numbers (xlsx cells hold dates as day counts).
 * Returns 'Y-m-d' or null.
 */
function reminders_parse_date(string $raw): ?string
{
    $raw = trim($raw);
    if ($raw === '') return null;
    if (preg_match('/^\d{4,5}(\.\d+)?$/', $raw)) {           // Excel serial (1900 system)
        $serial = (int)floor((float)$raw);
        if ($serial < 20000 || $serial > 80000) return null;   // ~1954 to ~2119
        return gmdate('Y-m-d', ($serial - 25569) * 86400);
    }
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $raw, $m)) {
        [$y, $mo, $d] = [(int)$m[1], (int)$m[2], (int)$m[3]];
    } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{2,4})$#', $raw, $m)) {
        [$d, $mo, $y] = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if ($y < 100) $y += 2000;
    } else {
        $ts = strtotime($raw);
        if ($ts === false) return null;
        [$y, $mo, $d] = [(int)date('Y', $ts), (int)date('n', $ts), (int)date('j', $ts)];
    }
    return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
}

/** "RM 1,234.50" / "1234.5" / "1.234,50" -> 1234.5. null when not a positive amount. */
function reminders_parse_amount(string $raw): ?float
{
    $s = preg_replace('/[^0-9.,\-]/', '', $raw) ?? '';
    if ($s === '' || str_contains($s, '-')) return null;
    if (preg_match('/,\d{2}$/', $s) && str_contains($s, '.')) {   // 1.234,50
        $s = str_replace(['.', ','], ['', '.'], $s);
    } else {
        $s = str_replace(',', '', $s);
    }
    if (!is_numeric($s)) return null;
    $v = round((float)$s, 2);
    return $v > 0 ? $v : null;
}

/** Only http(s) links are kept. */
function reminders_clean_link(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') return '';
    return preg_match('#^https?://[^\s<>"]+$#i', $raw) ? mb_substr($raw, 0, 500) : '';
}

// =============================================================
// Message wording
// =============================================================

/** RM1,234.50 */
function reminders_fmt_amount(float $amount, string $currency): string
{
    $cur = trim($currency) !== '' ? trim($currency) : 'RM';
    return $cur . number_format($amount, 2);
}

/** 5 Jan 2027 */
function reminders_fmt_date(string $ymd): string
{
    $ts = strtotime($ymd);
    return $ts ? date('j M Y', $ts) : $ymd;
}

/**
 * Placeholder values for one invoice, in REMINDER_PLACEHOLDERS order.
 * A missing pay link becomes a line asking the customer to reply, so a
 * Meta template ({{5}} must have a value) still reads naturally.
 */
function reminders_values(array $invoice, string $defaultPayLink = ''): array
{
    $link = trim((string)($invoice['pay_link'] ?? ''));
    if ($link === '') $link = trim($defaultPayLink);
    if ($link === '') $link = 'reply to this message and we will send the payment details';
    $name = trim((string)($invoice['customer_name'] ?? ''));
    return [
        'name'       => $name !== '' ? $name : 'there',
        'invoice_no' => (string)$invoice['invoice_number'],
        'amount'     => reminders_fmt_amount((float)$invoice['amount'], (string)($invoice['currency'] ?? 'RM')),
        'due_date'   => reminders_fmt_date((string)$invoice['due_date']),
        'pay_link'   => $link,
    ];
}

/** Fill {name} {invoice_no} {amount} {due_date} {pay_link} {business}. */
function reminders_render(string $text, array $values, string $business): string
{
    $map = ['{business}' => $business];
    foreach ($values as $k => $v) $map['{' . $k . '}'] = $v;
    return strtr($text, $map);
}

/**
 * Turn a step's wording into a Meta template body: {name} -> {{1}} ...
 * {pay_link} -> {{5}}; {business} is written out as the workspace name
 * (it never changes per customer). Placeholders that the wording leaves
 * out are dropped from the parameter list, and the rest renumbered, so
 * the body and the parameters always line up.
 *
 * @return array{body:string, keys:array<int,string>} keys = placeholder names in {{n}} order
 */
function reminders_meta_body(string $text, string $business): array
{
    $body = str_replace('{business}', $business, $text);
    $keys = [];
    $body = preg_replace_callback('/\{(' . implode('|', REMINDER_PLACEHOLDERS) . ')\}/', function ($m) use (&$keys) {
        $idx = array_search($m[1], $keys, true);
        if ($idx === false) { $keys[] = $m[1]; $idx = count($keys) - 1; }
        return '{{' . ($idx + 1) . '}}';
    }, $body) ?? $body;
    return ['body' => $body, 'keys' => $keys];
}

// =============================================================
// Invoice import
// =============================================================

/**
 * Map a header row to columns. Returns null if the row has no phone column
 * or no invoice-number column (so chrome rows above the header are skipped).
 */
function reminders_import_map_columns(array $headerCells): ?array
{
    $aliases = [
        'invoice_no' => ['invoiceno', 'invoicenumber', 'invoice', 'invno', 'inv', 'docno', 'documentno', 'billno', 'reference', 'ref', 'refno', 'no'],
        'name'       => ['name', 'customer', 'customername', 'client', 'clientname', 'company', 'companyname', 'debtor', 'debtorname', 'billto'],
        'phone'      => ['phone', 'mobile', 'mobileno', 'whatsapp', 'wa', 'hp', 'handphone', 'contact', 'contactno', 'phoneno', 'tel', 'telephone'],
        'amount'     => ['amount', 'total', 'balance', 'outstanding', 'amountdue', 'balancedue', 'due', 'totalamount', 'grandtotal'],
        'due_date'   => ['duedate', 'due', 'dateline', 'deadline', 'paymentdue', 'paybefore', 'expirydate'],
        'pay_link'   => ['paylink', 'paymentlink', 'link', 'url', 'paymenturl'],
        'currency'   => ['currency', 'cur', 'ccy'],
    ];
    $map = array_fill_keys(array_keys($aliases), -1);
    foreach ($headerCells as $i => $h) {
        $norm = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string)$h) ?? '');
        if ($norm === '') continue;
        foreach ($aliases as $field => $words) {
            if ($map[$field] === -1 && in_array($norm, $words, true)) {
                // "due" alone is ambiguous: amount due or due date. Prefer due_date when the
                // file has another amount column; resolved after the loop.
                $map[$field] = $i;
                break;
            }
        }
    }
    if ($map['due_date'] === -1 && $map['amount'] !== -1) {
        $norm = strtolower(preg_replace('/[^a-z0-9]+/i', '', (string)$headerCells[$map['amount']]) ?? '');
        if ($norm === 'due') { $map['due_date'] = $map['amount']; $map['amount'] = -1; }
    }
    return ($map['phone'] !== -1 && $map['invoice_no'] !== -1) ? $map : null;
}

/** Read CSV (comma / semicolon / tab) into rows. */
function reminders_read_csv(string $path): ?array
{
    $fh = @fopen($path, 'r');
    if (!$fh) return null;
    $first = fgets($fh);
    if ($first === false) { fclose($fh); return null; }
    if (strncmp($first, "\xEF\xBB\xBF", 3) === 0) $first = substr($first, 3);
    $counts = [',' => substr_count($first, ','), ';' => substr_count($first, ';'), "\t" => substr_count($first, "\t")];
    arsort($counts);
    $delim = (string)array_key_first($counts);
    $rows = [str_getcsv(rtrim($first, "\r\n"), $delim, '"', '\\')];
    while (($r = fgetcsv($fh, 0, $delim, '"', '\\')) !== false) $rows[] = $r;
    fclose($fh);
    return $rows;
}

/**
 * Import invoices from an uploaded CSV / XLSX ($_FILES entry).
 * Upserts on (company, invoice number). An invoice already marked paid
 * or void is left as it is; an open / paused one gets the new amount,
 * due date, phone and link.
 *
 * @return array{ok:bool, error?:string, created:int, updated:int, unchanged:int, skipped:int, errors:array<int,string>}
 */
function reminders_import_file(array $file, int $companyId, int $userId): array
{
    $blank = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []];
    if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
        return ['ok' => false, 'error' => 'No file uploaded (or the upload failed).'] + $blank;
    }
    if ((int)$file['size'] > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'File too big (max 5 MB).'] + $blank;
    }
    return reminders_import_path((string)$file['tmp_name'], (string)($file['name'] ?? ''), $companyId, $userId);
}

/** Same as reminders_import_file() but from a path on disk (used by tests and the upload path). */
function reminders_import_path(string $path, string $origName, int $companyId, int $userId): array
{
    $blank = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []];
    $fh = @fopen($path, 'rb');
    $sig = $fh ? (string)fread($fh, 4) : '';
    if ($fh) fclose($fh);
    $isXlsx = strtolower(pathinfo($origName, PATHINFO_EXTENSION)) === 'xlsx' || $sig === "PK\x03\x04";
    if ($isXlsx) {
        require_once __DIR__ . '/xlsx_reader.php';
        $x = xlsx_read_rows($path);
        if (!$x['ok']) return ['ok' => false, 'error' => 'Could not read the Excel file: ' . (string)$x['error']] + $blank;
        $rows = $x['rows'];
    } else {
        $rows = reminders_read_csv($path);
        if ($rows === null) return ['ok' => false, 'error' => 'The file is empty or unreadable.'] + $blank;
    }
    return reminders_import_rows($rows, $companyId, $userId);
}

/** @param array<int,array<int,string>> $rows */
function reminders_import_rows(array $rows, int $companyId, int $userId): array
{
    $res = ['ok' => true, 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0, 'errors' => []];
    $col = null; $start = 0;
    for ($i = 0; $i < min(20, count($rows)); $i++) {
        $cells = array_map(fn($v) => trim((string)$v), $rows[$i]);
        if (count(array_filter($cells, fn($v) => $v !== '')) < 2) continue;
        $m = reminders_import_map_columns($cells);
        if ($m !== null) { $col = $m; $start = $i + 1; break; }
    }
    if ($col === null) {
        return ['ok' => false, 'error' => 'Could not find a header row with an invoice number column and a phone column. '
            . 'Expected columns: Invoice No, Customer, Phone, Amount, Due Date (Pay Link optional).'] + $res;
    }
    if ($col['amount'] === -1 || $col['due_date'] === -1) {
        return ['ok' => false, 'error' => 'The file needs an Amount column and a Due Date column.'] + $res;
    }
    if (count($rows) - $start > 5000) {
        return ['ok' => false, 'error' => 'Up to 5,000 invoices per file. Please split the file.'] + $res;
    }

    $db = aiserve_db();
    $batch = date('YmdHis') . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
    $find = $db->prepare('SELECT * FROM customer_invoices WHERE company_id = ? AND invoice_number = ? LIMIT 1');
    $ins  = $db->prepare(
        'INSERT INTO customer_invoices
            (company_id, contact_id, invoice_number, customer_name, wa_id, amount, currency, due_date, pay_link,
             status, import_batch, created_by_user_id)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, "open", ?, ?)'
    );
    $upd  = $db->prepare(
        'UPDATE customer_invoices
            SET customer_name = ?, wa_id = ?, contact_id = ?, amount = ?, currency = ?, due_date = ?, pay_link = ?, import_batch = ?
          WHERE id = ?'
    );
    $contactStmt = $db->prepare('SELECT id FROM contacts WHERE company_id = ? AND wa_id = ? LIMIT 1');
    $cell = fn(array $r, int $idx) => $idx >= 0 ? trim((string)($r[$idx] ?? '')) : '';

    for ($i = $start, $n = count($rows); $i < $n; $i++) {
        $r = $rows[$i];
        $line = $i + 1;
        if (count(array_filter(array_map(fn($v) => trim((string)$v), $r), fn($v) => $v !== '')) === 0) continue;

        $invNo = mb_substr($cell($r, $col['invoice_no']), 0, 64);
        $wa    = reminders_normalize_phone($cell($r, $col['phone']));
        $amt   = reminders_parse_amount($cell($r, $col['amount']));
        $due   = reminders_parse_date($cell($r, $col['due_date']));
        $name  = mb_substr($cell($r, $col['name']), 0, 190);
        $link  = reminders_clean_link($cell($r, $col['pay_link']));
        $cur   = mb_substr(strtoupper($cell($r, $col['currency'])), 0, 10);
        if ($cur === '' || $cur === 'MYR') $cur = 'RM';

        $why = $invNo === '' ? 'no invoice number'
             : ($wa === '' ? 'phone number missing or not valid'
             : ($amt === null ? 'amount missing or not a positive number'
             : ($due === null ? 'due date missing or not readable' : '')));
        if ($why !== '') {
            $res['skipped']++;
            if (count($res['errors']) < 50) $res['errors'][] = "Row $line: $why";
            continue;
        }

        $contactStmt->execute([$companyId, $wa]);
        $contactId = (int)($contactStmt->fetchColumn() ?: 0) ?: null;

        $find->execute([$companyId, $invNo]);
        $existing = $find->fetch();
        if (!$existing) {
            $ins->execute([$companyId, $contactId, $invNo, $name ?: null, $wa, $amt, $cur, $due, $link ?: null, $batch, $userId ?: null]);
            $res['created']++;
            continue;
        }
        if (in_array($existing['status'], ['paid', 'void'], true)) {
            $res['unchanged']++;
            continue;
        }
        $same = (string)$existing['wa_id'] === $wa && (float)$existing['amount'] === $amt
             && (string)$existing['due_date'] === $due && (string)($existing['pay_link'] ?? '') === $link
             && (string)($existing['customer_name'] ?? '') === $name && (string)$existing['currency'] === $cur;
        if ($same) { $res['unchanged']++; continue; }
        $upd->execute([$name ?: null, $wa, $contactId, $amt, $cur, $due, $link ?: null, $batch, (int)$existing['id']]);
        $res['updated']++;
    }
    log_activity($companyId, $userId ?: null, 'reminder_invoices_imported', 'customer_invoices', null,
        "batch=$batch created={$res['created']} updated={$res['updated']} skipped={$res['skipped']}");
    return $res;
}

// =============================================================
// Schedule logic (pure, unit-testable)
// =============================================================

/**
 * Which step (if any) is due today for one invoice.
 *
 * Every active step whose date (due_date + offset) is on or before today
 * and that has no reminder_sends row yet is "pending". Only the latest
 * pending step is sent; the earlier ones are returned as `skip` so the
 * caller records them and they are never sent later.
 *
 * @param int[]    $offsets      active step offsets
 * @param int[]    $doneOffsets  offsets that already have a reminder_sends row
 * @return array{send:?int, skip:int[]}
 */
function reminders_pick_step(array $offsets, array $doneOffsets, string $dueDate, string $today): array
{
    sort($offsets);
    $dueTs = strtotime($dueDate . ' 00:00:00');
    $todayTs = strtotime($today . ' 00:00:00');
    $pending = [];
    foreach ($offsets as $off) {
        if (in_array($off, $doneOffsets, true)) continue;
        $stepTs = strtotime(($off >= 0 ? '+' : '') . $off . ' days', $dueTs);
        if ($stepTs <= $todayTs) $pending[] = $off;
    }
    if (!$pending) return ['send' => null, 'skip' => []];
    $send = array_pop($pending);
    return ['send' => $send, 'skip' => $pending];
}

/** Inside the workspace's sending hours today? */
function reminders_inside_window(array $settings, int $ts): bool
{
    if (!empty($settings['skip_sundays']) && (int)date('w', $ts) === 0) return false;
    $h = (int)date('G', $ts);
    $start = max(0, min(23, (int)$settings['send_start_hour']));
    $end   = max(1, min(24, (int)$settings['send_end_hour']));
    return $h >= $start && $h < $end;
}

// =============================================================
// The sender (called by cron/process_reminders.php)
// =============================================================

/** Workspaces that have the add-on on and sending enabled. */
function reminders_companies_to_run(PDO $db): array
{
    return $db->query(
        'SELECT c.id, c.name, s.*
           FROM companies c
           JOIN reminder_settings s ON s.company_id = c.id
          WHERE c.reminders_plan = "active" AND c.status = "active" AND s.enabled = 1'
    )->fetchAll();
}

/** Owner user id, for notes and outbound message rows. */
function reminders_owner_user_id(int $companyId): ?int
{
    $s = aiserve_db()->prepare(
        'SELECT id FROM users WHERE company_id = ? AND status = "active"
          ORDER BY role = "super_admin" DESC, id ASC LIMIT 1'
    );
    $s->execute([$companyId]);
    $id = (int)($s->fetchColumn() ?: 0);
    return $id > 0 ? $id : null;
}

/** Has this customer ever written to the workspace (needed before a Bridge number reminds them)? */
function reminders_customer_has_written(PDO $db, int $companyId, string $waId): bool
{
    $s = $db->prepare(
        'SELECT 1 FROM messages m JOIN contacts ct ON ct.id = m.contact_id
          WHERE ct.company_id = ? AND ct.wa_id = ? AND m.direction = "incoming" LIMIT 1'
    );
    $s->execute([$companyId, $waId]);
    return (bool)$s->fetchColumn();
}

function reminders_is_opted_out(PDO $db, int $companyId, string $waId): bool
{
    $s = $db->prepare('SELECT 1 FROM reminder_optouts WHERE company_id = ? AND wa_id = ? LIMIT 1');
    $s->execute([$companyId, $waId]);
    return (bool)$s->fetchColumn();
}

/** Record a step as skipped (never retried). */
function reminders_mark_skipped(PDO $db, array $inv, int $offset, ?int $channelId, string $why): void
{
    $db->prepare(
        'INSERT IGNORE INTO reminder_sends (company_id, invoice_id, offset_days, channel_id, wa_id, mode, status, error_message)
         VALUES (?, ?, ?, ?, ?, "none", "skipped", ?)'
    )->execute([(int)$inv['company_id'], (int)$inv['id'], $offset, $channelId, (string)$inv['wa_id'], mb_substr($why, 0, 500)]);
}

/**
 * Write the outbound reminder into the customer's chat so it shows in the
 * inbox thread, exactly like an agent reply.
 */
function reminders_record_message(PDO $db, int $companyId, int $channelId, int $conversationId, int $contactId,
                                  ?int $userId, string $text, ?string $templateName, array $result): int
{
    $db->prepare(
        'INSERT INTO messages
            (company_id, channel_id, conversation_id, contact_id, sender_type, sender_user_id,
             direction, message_type, template_name, message_text, wa_message_id, status, error_message, sent_at)
         VALUES (?, ?, ?, ?, "system", ?, "outgoing", ?, ?, ?, ?, ?, ?, ?)'
    )->execute([
        $companyId, $channelId, $conversationId, $contactId, $userId,
        $templateName ? 'template' : 'text', $templateName, $text,
        $result['wa_message_id'] ?? null,
        $result['ok'] ? 'sent' : 'failed',
        $result['ok'] ? null : mb_substr((string)($result['error'] ?? ''), 0, 500),
        $result['ok'] ? date('Y-m-d H:i:s') : null,
    ]);
    $id = (int)$db->lastInsertId();
    $db->prepare('UPDATE conversations SET last_message_text = ?, last_message_at = NOW() WHERE id = ?')
       ->execute([mb_substr($text, 0, 500), $conversationId]);
    return $id;
}

/**
 * Run one workspace's reminders for this tick.
 *
 * @param array $opts  dry_run (bool): log what would be sent, change nothing.
 *                     now (int): timestamp override for tests.
 *                     limit (int): max sends this tick (default 100 Cloud / 10 Bridge).
 *                     sleep (bool): pause 4-9 s between Bridge sends (default true).
 * @return array{sent:int, failed:int, skipped:int, log:string[]}
 */
function reminders_process_company(PDO $db, int $companyId, array $opts = []): array
{
    $dry   = !empty($opts['dry_run']);
    $now   = (int)($opts['now'] ?? time());
    $today = date('Y-m-d', $now);
    $out   = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'log' => []];
    $log   = function (string $l) use (&$out) { $out['log'][] = $l; };

    if (!reminders_module_active($companyId)) { $log('add-on not active'); return $out; }
    $settings = reminders_settings($companyId);
    if (empty($settings['enabled']) && empty($opts['ignore_enabled'])) { $log('sending is switched off'); return $out; }
    if (!reminders_inside_window($settings, $now)) {
        if (empty($opts['ignore_window'])) { $log('outside sending hours'); return $out; }
        $log('Note: it is outside your sending hours now, so this shows what the next run inside them would send.');
    }

    $channel = channel_by_id((int)$settings['channel_id']);
    if (!$channel || (int)$channel['company_id'] !== $companyId || $channel['status'] !== 'active') {
        $log('no active WhatsApp number chosen in reminder settings');
        return $out;
    }
    $provider  = provider_name($channel);
    $isCloud   = $provider === 'cloud_api';
    if (!in_array($provider, ['cloud_api', 'evolution', 'aiserve_chatbot'], true)) {
        $log("channel provider $provider can't send WhatsApp reminders");
        return $out;
    }
    $channelId = (int)$channel['id'];

    // Cron claim: one worker per workspace per 4 minutes (overlapping ticks are fenced out).
    if (!$dry && empty($opts['no_claim'])) {
        $claim = $db->prepare(
            'UPDATE reminder_settings SET last_run_at = NOW()
              WHERE company_id = ? AND (last_run_at IS NULL OR last_run_at <= NOW() - INTERVAL 4 MINUTE)'
        );
        $claim->execute([$companyId]);
        if ($claim->rowCount() === 0) { $log('another run holds this workspace, skipping'); return $out; }
    }

    $steps = reminders_steps($companyId, true);
    if (!$steps) { $log('no active reminder steps'); return $out; }
    $stepByOffset = [];
    foreach ($steps as $st) $stepByOffset[(int)$st['offset_days']] = $st;
    $offsets = array_keys($stepByOffset);

    // Templates (Cloud API): approved message_templates rows by id.
    $templates = [];
    $tq = $db->prepare('SELECT * FROM message_templates WHERE company_id = ?');
    $tq->execute([$companyId]);
    foreach ($tq->fetchAll() as $t) $templates[(int)$t['id']] = $t;

    $cs = $db->prepare('SELECT name FROM companies WHERE id = ?');
    $cs->execute([$companyId]);
    $business = (string)($cs->fetchColumn() ?: '');

    $limit = (int)($opts['limit'] ?? ($isCloud ? 100 : 10));
    if (!$isCloud) {
        $cap = max(0, (int)$settings['bridge_daily_cap']);
        $c = $db->prepare('SELECT COUNT(*) FROM reminder_sends WHERE channel_id = ? AND status = "sent" AND sent_at >= ?');
        $c->execute([$channelId, $today . ' 00:00:00']);
        $left = $cap - (int)$c->fetchColumn();
        if ($left <= 0) { $log("Bridge daily cap of $cap reached"); return $out; }
        $limit = min($limit, $left);
    }

    // Candidates: open invoices whose earliest step date has arrived.
    $minOff = min($offsets);
    $q = $db->prepare(
        'SELECT * FROM customer_invoices
          WHERE company_id = ? AND status = "open"
            AND due_date <= DATE_SUB(?, INTERVAL ? DAY)
          ORDER BY due_date ASC, id ASC LIMIT 2000'
    );
    $q->execute([$companyId, $today, $minOff]);
    $invoices = $q->fetchAll();

    // A step counts as done unless it failed and may be retried now
    // (fewer than 3 attempts, the last one more than an hour ago).
    $doneQ   = $db->prepare(
        'SELECT offset_days FROM reminder_sends
          WHERE invoice_id = ?
            AND NOT (status = "failed" AND attempts < 3 AND last_attempt_at <= NOW() - INTERVAL 1 HOUR)'
    );
    $todayQ  = $db->prepare('SELECT 1 FROM reminder_sends WHERE company_id = ? AND wa_id = ? AND status = "sent" AND sent_at >= ? LIMIT 1');
    $freshQ  = $db->prepare('SELECT status FROM customer_invoices WHERE id = ?');
    $claimQ  = $db->prepare(
        'INSERT IGNORE INTO reminder_sends (company_id, invoice_id, offset_days, channel_id, wa_id, mode, status, last_attempt_at)
         VALUES (?, ?, ?, ?, ?, ?, "sending", NOW())'
    );
    $retryQ  = $db->prepare(
        'UPDATE reminder_sends
            SET status = "sending", attempts = attempts + 1, last_attempt_at = NOW(), mode = ?, channel_id = ?, error_message = NULL
          WHERE invoice_id = ? AND offset_days = ? AND status = "failed" AND attempts < 3
            AND last_attempt_at <= NOW() - INTERVAL 1 HOUR'
    );
    $finishQ = $db->prepare(
        'UPDATE reminder_sends SET status = ?, message_id = ?, wa_message_id = ?, error_message = ?, sent_at = ?
          WHERE invoice_id = ? AND offset_days = ?'
    );
    $remindedToday = [];
    $userId = reminders_owner_user_id($companyId);
    $sentThisTick = 0;

    foreach ($invoices as $inv) {
        if ($sentThisTick >= $limit) { $log("limit of $limit for this run reached"); break; }
        $iid = (int)$inv['id'];
        $wa  = (string)$inv['wa_id'];
        $tag = "inv={$inv['invoice_number']} to=$wa";

        $doneQ->execute([$iid]);
        $done = array_map('intval', $doneQ->fetchAll(PDO::FETCH_COLUMN));
        $pick = reminders_pick_step($offsets, $done, (string)$inv['due_date'], $today);
        if ($pick['send'] === null) continue;

        foreach ($pick['skip'] as $old) {
            $log("$tag step " . reminders_offset_label($old) . ': skipped, a later step is already due');
            if (!$dry) reminders_mark_skipped($db, $inv, $old, $channelId, 'Missed: a later step was already due');
            $out['skipped']++;
        }
        $off  = (int)$pick['send'];
        $step = $stepByOffset[$off];
        $label = reminders_offset_label($off);

        if (reminders_is_opted_out($db, $companyId, $wa)) {
            $log("$tag $label: skipped, customer replied STOP");
            if (!$dry) reminders_mark_skipped($db, $inv, $off, $channelId, 'Customer opted out (STOP)');
            $out['skipped']++;
            continue;
        }
        // One reminder per customer per day (across invoices). Not recorded: tried again tomorrow.
        if (isset($remindedToday[$wa])) { $log("$tag $label: waits, customer already reminded today"); continue; }
        $todayQ->execute([$companyId, $wa, $today . ' 00:00:00']);
        if ($todayQ->fetchColumn()) { $remindedToday[$wa] = true; $log("$tag $label: waits, customer already reminded today"); continue; }

        if (!$isCloud && !empty($settings['bridge_require_chat']) && !reminders_customer_has_written($db, $companyId, $wa)) {
            $log("$tag $label: skipped, customer has never written to this number (Bridge safety)");
            if (!$dry) reminders_mark_skipped($db, $inv, $off, $channelId, 'Customer has never written to this number (Bridge safety setting)');
            $out['skipped']++;
            continue;
        }

        $values = reminders_values($inv, (string)$settings['default_pay_link']);
        $text   = reminders_render((string)$step['message_text'], $values, $business);

        // Decide how to send.
        $mode = 'text';
        $tpl  = null;
        if ($isCloud) {
            $tpl = $templates[(int)($step['template_id'] ?? 0)] ?? null;
            if ($tpl && $tpl['status'] === 'approved') {
                $mode = 'template';
            } else {
                // Outside the 24h window Meta only allows templates. Inside it, text is fine.
                $w = $db->prepare(
                    'SELECT MAX(cv.service_window_expires_at) FROM conversations cv JOIN contacts ct ON ct.id = cv.contact_id
                      WHERE ct.company_id = ? AND ct.wa_id = ?'
                );
                $w->execute([$companyId, $wa]);
                $exp = (string)($w->fetchColumn() ?: '');
                if ($exp === '' || strtotime($exp) <= $now) {
                    // Not recorded as skipped: it sends once the template is approved.
                    $log("$tag $label: waits, this step's WhatsApp template isn't approved yet");
                    continue;
                }
            }
        }

        if ($dry) {
            $log("$tag $label: WOULD SEND ($mode)" . ($mode === 'template' ? ' template ' . $tpl['template_name'] : '') . "\n      " . str_replace("\n", "\n      ", $text));
            $remindedToday[$wa] = true;
            $sentThisTick++;
            $out['sent']++;
            continue;
        }

        // Claim this (invoice, step). The UNIQUE key means a second worker can't send it too.
        $claimQ->execute([$companyId, $iid, $off, $channelId, $wa, $mode]);
        if ($claimQ->rowCount() === 0) {
            $retryQ->execute([$mode, $channelId, $iid, $off]);
            if ($retryQ->rowCount() === 0) continue;
        }

        // Re-check the invoice right before sending: it may have been paid a minute ago.
        $freshQ->execute([$iid]);
        if ((string)$freshQ->fetchColumn() !== 'open') {
            $finishQ->execute(['skipped', null, null, 'Invoice no longer open at send time', null, $iid, $off]);
            $out['skipped']++;
            continue;
        }

        try {
            $target = broadcast_resolve_target($db, $companyId, $channelId, $wa, $inv['customer_name'] ?: null);
            if (empty($inv['contact_id'])) {
                $db->prepare('UPDATE customer_invoices SET contact_id = ? WHERE id = ?')->execute([$target['contact_id'], $iid]);
            }
            if ($mode === 'template') {
                $meta = reminders_meta_body((string)$step['message_text'], $business);
                $params = array_map(fn($k) => $values[$k], $meta['keys']);
                $result = provider_send_template($channel, $wa, (string)$tpl['template_name'], (string)$tpl['language'], $params);
            } else {
                $result = provider_send_text($channel, $wa, $text);
            }
            $msgId = reminders_record_message($db, $companyId, $channelId, $target['conversation_id'], $target['contact_id'],
                $userId, $text, $mode === 'template' ? (string)$tpl['template_name'] : null, $result);
            $finishQ->execute([
                $result['ok'] ? 'sent' : 'failed', $msgId, $result['wa_message_id'] ?? null,
                $result['ok'] ? null : mb_substr((string)($result['error'] ?? ''), 0, 500),
                $result['ok'] ? date('Y-m-d H:i:s') : null, $iid, $off,
            ]);
            if ($result['ok']) {
                $out['sent']++; $sentThisTick++; $remindedToday[$wa] = true;
                $log("$tag $label: sent ($mode)");
            } else {
                $out['failed']++;
                $log("$tag $label: FAILED " . mb_substr((string)($result['error'] ?? ''), 0, 160));
            }
        } catch (Throwable $e) {
            $finishQ->execute(['failed', null, null, mb_substr($e->getMessage(), 0, 500), null, $iid, $off]);
            $out['failed']++;
            $log("$tag $label: ERROR " . $e->getMessage());
        }

        // Space out Bridge sends so they don't look like a burst.
        if (!$isCloud && ($opts['sleep'] ?? true)) sleep(random_int(4, 9));
    }

    if (!$dry && ($out['sent'] || $out['failed'])) {
        log_activity($companyId, null, 'reminders_run', 'reminder_settings', $companyId,
            "sent={$out['sent']} failed={$out['failed']} skipped={$out['skipped']}");
    }
    return $out;
}

// =============================================================
// Inbound replies: STOP and disputes (called from the webhooks)
// =============================================================

/** 'stop' | 'dispute' | null for one customer message. */
function reminders_classify_reply(string $text): ?string
{
    $t = mb_strtolower(trim($text));
    $plain = trim(preg_replace('/[\s\p{P}\p{S}]+/u', ' ', $t) ?? $t);
    if ($plain !== '' && in_array($plain, REMINDER_STOP_WORDS, true)) return 'stop';

    $dispute = [
        'already paid', 'already pay', 'i paid', 'i have paid', 'i\'ve paid', 'paid already', 'have paid', 'made payment', 'made the payment',
        'dah bayar', 'sudah bayar', 'telah bayar', 'dah transfer', 'sudah transfer', 'sudah buat bayaran',
        'wrong amount', 'wrong invoice', 'not my invoice', 'not mine', 'dispute', 'incorrect', 'not correct', 'overcharged', 'double charged',
        'salah', 'tak betul', 'tidak betul', 'bukan saya', 'bukan invois saya',
        'cannot pay', 'can\'t pay', 'cant pay', 'unable to pay', 'no money', 'hardship', 'lost my job',
        'tak mampu', 'tidak mampu', 'tak boleh bayar', 'tidak dapat bayar', 'susah', 'takde duit', 'tak ada duit',
        '已付', '已经付', '付了', '金额不对', '不对',
    ];
    foreach ($dispute as $w) if (str_contains($t, $w)) return 'dispute';
    return null;
}

/**
 * Look at the newest customer message in a conversation and act on STOP /
 * dispute replies about reminders. Returns true when it handled the
 * message, so the caller skips keyword and AI auto-replies (a person, not
 * a bot, should answer a dispute).
 *
 * Only acts for workspaces with the add-on on, and only for customers who
 * have invoices in it, so a STOP meant for something else is left alone.
 */
function reminders_handle_inbound(array $company, int $conversationId): bool
{
    try {
        $companyId = (int)($company['id'] ?? 0);
        if ($companyId <= 0 || !reminders_module_active($companyId)) return false;
        $db = aiserve_db();

        $c = $db->prepare(
            'SELECT cv.*, ct.wa_id AS contact_wa_id
               FROM conversations cv JOIN contacts ct ON ct.id = cv.contact_id
              WHERE cv.id = ? AND cv.company_id = ? LIMIT 1'
        );
        $c->execute([$conversationId, $companyId]);
        $conv = $c->fetch();
        if (!$conv) return false;

        $m = $db->prepare(
            'SELECT message_text FROM messages
              WHERE conversation_id = ? AND direction = "incoming"
              ORDER BY id DESC LIMIT 1'
        );
        $m->execute([$conversationId]);
        $text = (string)($m->fetchColumn() ?: '');
        $kind = reminders_classify_reply($text);
        if ($kind === null) return false;

        // Which phone(s) may this contact's invoices be stored under: wa_id, or phone for LID contacts.
        $waIds = array_values(array_unique(array_filter([
            (string)$conv['contact_wa_id'],
        ])));
        $p = $db->prepare('SELECT phone FROM contacts WHERE id = ?');
        $p->execute([(int)$conv['contact_id']]);
        $phone = reminders_normalize_phone((string)($p->fetchColumn() ?: ''));
        if ($phone !== '') $waIds[] = $phone;
        $waIds = array_values(array_unique($waIds));
        $in = implode(',', array_fill(0, count($waIds), '?'));

        $inv = $db->prepare(
            "SELECT id, invoice_number, status, wa_id FROM customer_invoices
              WHERE company_id = ? AND (contact_id = ? OR wa_id IN ($in))"
        );
        $inv->execute(array_merge([$companyId, (int)$conv['contact_id']], $waIds));
        $invoices = $inv->fetchAll();
        if (!$invoices) return false;

        $open = array_values(array_filter($invoices, fn($r) => $r['status'] === 'open'));
        $userId = reminders_owner_user_id($companyId);
        $note = function (string $t) use ($db, $companyId, $conversationId, $userId) {
            if ($userId === null) return;
            $db->prepare('INSERT INTO internal_notes (company_id, conversation_id, user_id, note_text) VALUES (?, ?, ?, ?)')
               ->execute([$companyId, $conversationId, $userId, $t]);
        };

        if ($kind === 'stop') {
            $primaryWa = (string)$invoices[0]['wa_id'];
            $already = reminders_is_opted_out($db, $companyId, $primaryWa);
            foreach (array_unique(array_merge($waIds, array_column($invoices, 'wa_id'))) as $w) {
                $db->prepare('INSERT IGNORE INTO reminder_optouts (company_id, wa_id, reason, note) VALUES (?, ?, "stop", ?)')
                   ->execute([$companyId, $w, mb_substr('Replied: ' . $text, 0, 255)]);
            }
            if ($open) {
                $ids = implode(',', array_map(fn($r) => (int)$r['id'], $open));
                $db->exec("UPDATE customer_invoices SET status = 'paused', status_note = 'Customer replied STOP' WHERE id IN ($ids)");
            }
            if (!$already) {
                $note('Payment reminders stopped: the customer replied "' . mb_substr($text, 0, 60) . '". '
                    . count($open) . ' open invoice(s) paused. Your team can still contact them in person if needed.');
                // One confirmation, sent once.
                $channel = channel_for_conversation($conv);
                if ($channel) {
                    $reply = reminders_stop_reply(reminders_settings($companyId));
                    $res = provider_send_text($channel, (string)$conv['contact_wa_id'], $reply);
                    reminders_record_message($db, $companyId, (int)$channel['id'], $conversationId, (int)$conv['contact_id'],
                        $userId, $reply, null, $res);
                }
                log_activity($companyId, null, 'reminder_optout', 'conversation', $conversationId, 'stop');
            }
            return true;
        }

        // Dispute / already paid / hardship: only matters if a reminder actually went out recently.
        if (!$open) return false;
        $ids = array_map(fn($r) => (int)$r['id'], $open);
        $idList = implode(',', $ids);
        $recent = (int)$db->query(
            "SELECT COUNT(*) FROM reminder_sends WHERE invoice_id IN ($idList) AND status = 'sent' AND sent_at >= NOW() - INTERVAL 30 DAY"
        )->fetchColumn();
        if ($recent === 0) return false;

        $db->exec("UPDATE customer_invoices SET status = 'disputed', status_note = 'Customer reply needs a person' WHERE id IN ($idList)");
        $db->prepare('UPDATE conversations SET priority = "high", status = IF(status = "closed", "open", status) WHERE id = ?')
           ->execute([$conversationId]);
        $note('Payment reminders paused for invoice(s) ' . implode(', ', array_column($open, 'invoice_number'))
            . ': the customer wrote "' . mb_substr($text, 0, 80) . '". Please reply in person, then mark the invoice paid or resume reminders on the Invoices page.');
        log_activity($companyId, null, 'reminder_disputed', 'conversation', $conversationId, 'invoices=' . $idList);
        return true;
    } catch (Throwable $e) {
        error_log('[reminders_handle_inbound] ' . $e->getMessage());
        return false;
    }
}

// =============================================================
// WhatsApp templates (Cloud API numbers)
// =============================================================

/**
 * Create (or refresh, while still a draft) one message_templates row per
 * step, category UTILITY, language en, and link it to the step. Approved
 * or pending templates are left alone: changing an approved body means a
 * new review at Meta.
 *
 * @return int number of templates created or refreshed
 */
function reminders_prepare_templates(int $companyId): int
{
    $db = aiserve_db();
    $cs = $db->prepare('SELECT name FROM companies WHERE id = ?');
    $cs->execute([$companyId]);
    $business = (string)($cs->fetchColumn() ?: '');
    $n = 0;
    foreach (reminders_steps($companyId) as $st) {
        $name = reminders_template_name((int)$st['offset_days']);
        $meta = reminders_meta_body((string)$st['message_text'], $business);
        $vars = json_encode($meta['keys']);
        $f = $db->prepare('SELECT * FROM message_templates WHERE company_id = ? AND template_name = ? AND language = "en" LIMIT 1');
        $f->execute([$companyId, $name]);
        $tpl = $f->fetch();
        if (!$tpl) {
            $db->prepare(
                'INSERT INTO message_templates (company_id, template_name, category, language, body_text, variables_json, status)
                 VALUES (?, ?, "UTILITY", "en", ?, ?, "draft")'
            )->execute([$companyId, $name, $meta['body'], $vars]);
            $tid = (int)$db->lastInsertId();
            $n++;
        } else {
            $tid = (int)$tpl['id'];
            if (in_array($tpl['status'], ['draft', 'rejected'], true) && $tpl['body_text'] !== $meta['body']) {
                $db->prepare('UPDATE message_templates SET body_text = ?, variables_json = ?, category = "UTILITY", status = "draft" WHERE id = ?')
                   ->execute([$meta['body'], $vars, $tid]);
                $n++;
            }
        }
        $db->prepare('UPDATE reminder_steps SET template_id = ? WHERE id = ?')->execute([$tid, (int)$st['id']]);
    }
    return $n;
}

/** JSON call to the Graph API with the channel's own token. */
function reminders_graph_json(array $channel, string $method, string $path, ?array $body = null): array
{
    $token = trim((string)($channel['access_token'] ?? ''));
    $ver   = trim((string)($channel['api_version'] ?? 'v21.0')) ?: 'v21.0';
    if ($token === '') return ['ok' => false, 'http_code' => 0, 'data' => null, 'error' => 'This number has no Meta access token.'];
    $ch = curl_init("https://graph.facebook.com/$ver$path");
    $opts = [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
    ];
    if ($body !== null) $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($resp === false) return ['ok' => false, 'http_code' => $code, 'data' => null, 'error' => 'Network error: ' . $err];
    $data = json_decode((string)$resp, true);
    $ok = $code >= 200 && $code < 300 && is_array($data) && empty($data['error']);
    return ['ok' => $ok, 'http_code' => $code, 'data' => $data,
            'error' => $ok ? null : (string)($data['error']['error_user_msg'] ?? $data['error']['message'] ?? "HTTP $code")];
}

/**
 * Submit one template to Meta for review as a UTILITY template.
 * Sends sample values, which Meta requires for every {{n}}.
 */
function reminders_meta_submit_template(array $channel, array $tpl): array
{
    $waba = trim((string)($channel['business_account_id'] ?? ''));
    if (provider_name($channel) !== 'cloud_api' || $waba === '') {
        return ['ok' => false, 'error' => 'Templates need a Cloud API number with its WhatsApp Business Account ID filled in.'];
    }
    $keys = json_decode((string)($tpl['variables_json'] ?? '[]'), true) ?: [];
    $samples = ['name' => 'Aisyah', 'invoice_no' => 'INV-1042', 'amount' => 'RM350.00', 'due_date' => '15 Jan 2027',
                'pay_link' => 'https://example.com/pay/INV-1042'];
    $component = ['type' => 'BODY', 'text' => (string)$tpl['body_text']];
    if ($keys) $component['example'] = ['body_text' => [array_map(fn($k) => $samples[$k] ?? 'sample', $keys)]];
    $r = reminders_graph_json($channel, 'POST', '/' . rawurlencode($waba) . '/message_templates', [
        'name' => (string)$tpl['template_name'], 'language' => (string)$tpl['language'],
        'category' => 'UTILITY', 'components' => [$component],
    ]);
    $db = aiserve_db();
    if ($r['ok']) {
        $status = strtolower((string)($r['data']['status'] ?? 'pending'));
        $status = in_array($status, ['approved', 'rejected'], true) ? $status : 'pending';
        $db->prepare('UPDATE message_templates SET status = ?, meta_template_id = ?, meta_last_error = NULL, meta_checked_at = NOW() WHERE id = ?')
           ->execute([$status, (string)($r['data']['id'] ?? ''), (int)$tpl['id']]);
        return ['ok' => true, 'status' => $status];
    }
    $db->prepare('UPDATE message_templates SET meta_last_error = ?, meta_checked_at = NOW() WHERE id = ?')
       ->execute([mb_substr((string)$r['error'], 0, 500), (int)$tpl['id']]);
    return ['ok' => false, 'error' => (string)$r['error']];
}

/**
 * Read one template's review status (and category) back from Meta.
 * Meta can move a utility template to marketing (about 6x the price in
 * Malaysia); that is flagged in meta_last_error so the owner sees it.
 */
function reminders_meta_sync_template(array $channel, array $tpl): array
{
    $waba = trim((string)($channel['business_account_id'] ?? ''));
    if ($waba === '') return ['ok' => false, 'error' => 'No WhatsApp Business Account ID on this number.'];
    $r = reminders_graph_json($channel, 'GET', '/' . rawurlencode($waba) . '/message_templates?fields=name,status,category,language,id&name='
        . rawurlencode((string)$tpl['template_name']));
    if (!$r['ok']) return ['ok' => false, 'error' => (string)$r['error']];
    $match = null;
    foreach ((array)($r['data']['data'] ?? []) as $row) {
        if (($row['name'] ?? '') === $tpl['template_name'] && ($row['language'] ?? '') === $tpl['language']) { $match = $row; break; }
    }
    if (!$match) return ['ok' => false, 'error' => 'Meta has no template with this name yet.'];
    $map = ['APPROVED' => 'approved', 'REJECTED' => 'rejected', 'PENDING' => 'pending', 'IN_APPEAL' => 'pending',
            'PAUSED' => 'paused', 'DISABLED' => 'paused', 'PENDING_DELETION' => 'paused'];
    $status = $map[strtoupper((string)($match['status'] ?? ''))] ?? 'pending';
    $cat = strtoupper((string)($match['category'] ?? ''));
    $warn = $cat !== '' && $cat !== 'UTILITY' ? "Meta lists this template as $cat, not UTILITY, so it costs more per message." : null;
    aiserve_db()->prepare(
        'UPDATE message_templates SET status = ?, category = ?, meta_template_id = ?, meta_last_error = ?, meta_checked_at = NOW() WHERE id = ?'
    )->execute([$status, $cat ?: $tpl['category'], (string)($match['id'] ?? $tpl['meta_template_id']), $warn, (int)$tpl['id']]);
    return ['ok' => true, 'status' => $status, 'category' => $cat];
}
