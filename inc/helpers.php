<?php
/**
 * Shared helpers: escaping, CSRF, redirects, request inspection,
 * activity logging, datetime formatting, JSON responses.
 */

require_once __DIR__ . '/../config/db_config.php';
require_once __DIR__ . '/../config/meta_config.php';
require_once __DIR__ . '/icons.php';

// -------------------- Output escaping --------------------
function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

// -------------------- Session bootstrap --------------------
function aiserve_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name(APP_SESSION_NAME);
    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// -------------------- CSRF --------------------
function csrf_token(): string
{
    aiserve_start_session();
    if (empty($_SESSION['_csrf'])) {
        $_SESSION['_csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(csrf_token()) . '">';
}

function csrf_check(): void
{
    aiserve_start_session();
    $token = $_POST['_csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || $token === '' || !hash_equals($_SESSION['_csrf'] ?? '', $token)) {
        http_response_code(403);
        // API / fetch calls get a JSON body they can render inline. Full
        // browser form submits get a proper styled error page instead of
        // the ugly "Invalid CSRF token" plain-text line.
        if (wants_json_response()) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token. Please refresh the page and try again.']);
        } else {
            // Only honour the Referer if it points at THIS host - stops an
            // attacker from crafting a form on evil.com whose CSRF failure
            // renders a "Refresh and try again" link back to their page.
            $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
            $safeReferer = '/';
            if ($referer !== '') {
                $refHost = parse_url($referer, PHP_URL_HOST);
                $ownHost = (string)($_SERVER['HTTP_HOST'] ?? '');
                if ($refHost !== null && $ownHost !== '' && strcasecmp($refHost, $ownHost) === 0) {
                    $safeReferer = $referer;
                }
            }
            render_error_page(
                403,
                'Session expired',
                'Your login session timed out or the page was open too long. Sign in again or refresh the page — nothing was saved.',
                ['label' => 'Refresh and try again', 'href' => $safeReferer]
            );
        }
        exit;
    }
}

/**
 * True when the request is an API call (fetch/XHR) that expects JSON back.
 * Browser form submits are treated as HTML page loads.
 */
function wants_json_response(): bool
{
    if (!empty($_SERVER['HTTP_X_CSRF_TOKEN']))       return true;   // our fetch() convention
    if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']))   return true;   // classic XHR marker
    $accept = (string)($_SERVER['HTTP_ACCEPT'] ?? '');
    if (str_contains($accept, 'application/json'))   return true;
    // /api/*.php scripts always speak JSON.
    if (str_starts_with((string)($_SERVER['REQUEST_URI'] ?? ''), '/api/')) return true;
    return false;
}

/**
 * Render a full-page HTML error using the app's design tokens. Used by
 * csrf_check() and by anything else that wants a graceful failure page
 * instead of exit('...') plain text.
 *
 * @param array{label:string,href:string}|null $cta primary action
 */
function render_error_page(int $status, string $title, string $body, ?array $cta = null): void
{
    if (!headers_sent()) http_response_code($status);
    $cssHref = function_exists('asset_url') ? asset_url('/assets/css/app.css') : '/assets/css/app.css';
    $appName = defined('APP_NAME') ? APP_NAME : 'AiServe Inbox';
    $refresh = 'window.location.reload()';
    ?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> · <?= e($appName) ?></title>
  <link rel="stylesheet" href="<?= e($cssHref) ?>">
</head>
<body class="landing-body">
<main class="err-page" role="main">
  <div class="err-card">
    <div class="err-code" aria-hidden="true"><?= (int)$status ?></div>
    <h1 class="err-title"><?= e($title) ?></h1>
    <p class="err-body"><?= e($body) ?></p>
    <div class="err-actions">
      <?php if ($cta): ?>
        <a class="btn btn-primary" href="<?= e($cta['href']) ?>"><?= e($cta['label']) ?></a>
      <?php endif; ?>
      <button class="btn" type="button" onclick="<?= e($refresh) ?>">Refresh page</button>
      <a class="btn" href="/">Go home</a>
    </div>
  </div>
</main>
<style>
  .err-page {
    min-height: 100vh; display: flex; align-items: center; justify-content: center;
    padding: var(--space-5, 24px); background: var(--color-bg, #f6f8fa);
  }
  .err-card {
    max-width: 460px; width: 100%;
    background: var(--color-surface, #fff);
    border: 1px solid var(--color-border, #e4e9ee);
    border-radius: var(--radius-xl, 16px);
    box-shadow: var(--shadow-md, 0 6px 16px rgba(15,23,32,0.08));
    padding: var(--space-6, 32px);
    text-align: center;
  }
  .err-code {
    font-size: 12px; font-weight: 700; letter-spacing: 0.1em;
    color: var(--color-text-soft, #94a0ad);
    text-transform: uppercase; margin-bottom: 12px;
  }
  .err-title {
    margin: 0 0 8px;
    font-size: var(--fs-xl, 20px);
    font-weight: 600;
    color: var(--color-text, #0f1722);
    letter-spacing: -0.01em;
  }
  .err-body {
    margin: 0 0 24px;
    color: var(--color-text-muted, #5b6772);
    font-size: var(--fs-md, 14px);
    line-height: var(--lh-normal, 1.5);
  }
  .err-actions {
    display: flex; gap: 8px; justify-content: center; flex-wrap: wrap;
  }
</style>
</body>
</html><?php
}

// -------------------- Redirects --------------------
function redirect(string $path): void
{
    header('Location: ' . $path);
    exit;
}

// -------------------- Request --------------------
function client_ip(): string
{
    $h = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    if (str_contains($h, ',')) {
        $h = trim(explode(',', $h)[0]);
    }
    return substr($h, 0, 64);
}

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

// -------------------- JSON --------------------
function json_response($data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// -------------------- Activity log --------------------
function log_activity(int $companyId, ?int $userId, string $actionType, ?string $targetType = null, ?int $targetId = null, ?string $description = null): void
{
    try {
        $stmt = aiserve_db()->prepare(
            'INSERT INTO activity_logs (company_id, user_id, action_type, target_type, target_id, description)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$companyId, $userId, $actionType, $targetType, $targetId, $description]);
    } catch (Throwable $e) {
        error_log('[AiServe] log_activity failed: ' . $e->getMessage());
    }
}

// -------------------- Datetime --------------------

/**
 * Correction in seconds between what PHP's strtotime() thinks a DB
 * timestamp string means and what MySQL actually meant when it wrote
 * that value. Zero on a correctly-configured VPS (MySQL session
 * time_zone matches PHP's APP_TIMEZONE) — non-zero on a Hostinger-
 * style install where MySQL is stuck in UTC despite our SET time_zone,
 * so every 'X min ago' label was 7-8 hours off.
 *
 * Computed once per request by sampling MySQL's NOW() alongside its
 * UNIX_TIMESTAMP(NOW()) — the difference between PHP's parse and the
 * server's actual epoch is exactly the correction we need. Cached so
 * we hit the DB at most once even on a page that renders 1,000
 * conversation rows.
 */
function db_time_correction(): int
{
    static $offset = null;
    if ($offset !== null) return $offset;
    try {
        $row = aiserve_db()->query(
            'SELECT DATE_FORMAT(NOW(), "%Y-%m-%d %H:%i:%s") AS s,
                    UNIX_TIMESTAMP(NOW()) AS ts'
        )->fetch();
        if ($row) {
            $phpParse = strtotime((string)$row['s']);
            $mysqlTs  = (int)$row['ts'];
            if ($phpParse !== false && $mysqlTs > 0) {
                // How many seconds off PHP's interpretation is from
                // reality. Positive means PHP over-reads (i.e. treats
                // a UTC string as local — the common case). We
                // subtract this from every parse to correct.
                $offset = $phpParse - $mysqlTs;
                return $offset;
            }
        }
    } catch (Throwable $e) { /* leave uncorrected */ }
    $offset = 0;
    return $offset;
}

/**
 * Parse a DB datetime string into a UNIX timestamp, corrected for any
 * MySQL session timezone drift. Prefer this over raw strtotime() when
 * the input came out of the database.
 */
function db_datetime_to_ts(?string $datetime): ?int
{
    if (!$datetime) return null;
    $ts = strtotime($datetime);
    if ($ts === false) return null;
    return $ts - db_time_correction();
}

function fmt_dt(?string $datetime, string $fmt = 'Y-m-d H:i'): string
{
    if (!$datetime) return '';
    $ts = db_datetime_to_ts($datetime);
    if ($ts === null) return (string)$datetime;
    try {
        $d = (new DateTime('@' . $ts))->setTimezone(new DateTimeZone(APP_TIMEZONE));
        return $d->format($fmt);
    } catch (Throwable $e) {
        return (string)$datetime;
    }
}

function relative_time(?string $datetime): string
{
    if (!$datetime) return '';
    $ts = db_datetime_to_ts($datetime);
    if ($ts === null) return '';
    $diff = time() - $ts;
    if ($diff < 0)         return 'now';
    if ($diff < 60)        return $diff . 's';
    if ($diff < 3600)      return floor($diff / 60) . 'm';
    if ($diff < 86400)     return floor($diff / 3600) . 'h';
    if ($diff < 86400 * 7) return floor($diff / 86400) . 'd';
    return date('M j', $ts);
}

// -------------------- PWA head tags --------------------
/**
 * Emit the standard PWA / iOS web-app meta tags. Drop into every <head>
 * so every entry page (landing, login, register, app shell, legal pages)
 * advertises the same install metadata to browsers.
 */
function pwa_head_tags(): string
{
    // Version stamp for every icon URL. Reads the mtime of the uploaded
    // brand icon (or falls back to the default generator source). When
    // the operator uploads a new icon, mtime bumps, the ?v= query
    // parameter changes, every browser refetches the icon instead of
    // serving the stale cached one. Without this, icon.php always
    // returns Cache-Control: immutable so the browser never revalidates.
    $v = pwa_icon_version();

    $h  = '<link rel="manifest" href="/manifest.php?v=' . $v . '">' . "\n";
    $h .= '  <meta name="theme-color" content="#25D366">' . "\n";
    $h .= '  <meta name="apple-mobile-web-app-capable" content="yes">' . "\n";
    $h .= '  <meta name="apple-mobile-web-app-status-bar-style" content="default">' . "\n";
    $h .= '  <meta name="apple-mobile-web-app-title" content="AiServe">' . "\n";
    $h .= '  <link rel="apple-touch-icon" sizes="180x180" href="/assets/img/icon.php?size=180&v=' . $v . '">' . "\n";
    $h .= '  <link rel="icon" type="image/png" sizes="32x32" href="/assets/img/icon.php?size=32&v=' . $v . '">' . "\n";
    $h .= '  <link rel="shortcut icon" href="/assets/img/icon.php?size=32&v=' . $v . '">';
    return $h;
}

/**
 * Timestamp used as the cache-buster for every icon URL. Returns the
 * mtime of the uploaded brand icon if present; otherwise a stable
 * value so repeat requests still cache cleanly. Public so manifest.php
 * can reuse the exact same value.
 */
function pwa_icon_version(): int
{
    $brand = __DIR__ . '/../uploads/branding/pwa_icon.png';
    if (is_file($brand)) {
        return (int)@filemtime($brand);
    }
    // Fallback: use the icon generator's own mtime so a code update to
    // the default icon still busts caches on redeploy.
    $gen = __DIR__ . '/../assets/img/icon.php';
    return (int)@filemtime($gen) ?: 1;
}

// -------------------- Asset cache-busting --------------------
function asset_url(string $relPath): string
{
    try {
        $abs = __DIR__ . '/..' . $relPath;
        if (is_file($abs)) {
            $v = @filemtime($abs);
            if ($v) {
                return $relPath . '?v=' . $v;
            }
        }
    } catch (Throwable $e) {
        // Open_basedir restriction or weird host - fall through to bare URL.
    }
    return $relPath;
}

// -------------------- Service window --------------------
function is_within_service_window(?string $expiresAt): bool
{
    if (!$expiresAt) {
        return false;
    }
    return strtotime($expiresAt) > time();
}

// -------------------- Misc --------------------
function normalize_phone(string $raw): string
{
    return preg_replace('/[^0-9]/', '', $raw) ?: '';
}

function role_label(string $role): string
{
    return match ($role) {
        'super_admin' => 'Workspace Admin',
        'manager'     => 'Manager',
        'agent'       => 'Agent',
        default       => ucfirst($role),
    };
}

/**
 * WhatsApp-style ticks for an outgoing message.
 * pending  -> clock icon
 * sent     -> single tick
 * delivered-> double tick
 * read     -> double tick (blue, styled in CSS via class)
 * failed   -> exclamation
 */
function delivery_ticks(string $status): string
{
    $svg = match ($status) {
        'pending'   => '<svg class="tick-icon tick-pending" viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" d="M8 4v4l2.5 1.5"/><circle cx="8" cy="8" r="6.5" fill="none" stroke="currentColor" stroke-width="1.5"/></svg>',
        'sent'      => '<svg class="tick-icon tick-sent"      viewBox="0 0 18 14" width="16" height="12" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M2 8 L7 13 L17 2"/></svg>',
        'delivered' => '<svg class="tick-icon tick-delivered" viewBox="0 0 22 14" width="20" height="12" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M2 8 L6 12 L14 3 M9 12 L20 1"/></svg>',
        'read'      => '<svg class="tick-icon tick-read"      viewBox="0 0 22 14" width="20" height="12" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M2 8 L6 12 L14 3 M9 12 L20 1"/></svg>',
        'failed'    => '<svg class="tick-icon tick-failed"    viewBox="0 0 16 16" width="14" height="14" aria-hidden="true"><circle cx="8" cy="8" r="6.5" fill="none" stroke="currentColor" stroke-width="1.5"/><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" d="M8 4v5 M8 11.5v.5"/></svg>',
        default     => '',
    };
    return $svg;
}

/**
 * Human-readable tooltip for the delivery tick. The default `title="Sent"`
 * misled operators into assuming the customer had received the message -
 * for Evolution / AiServe Chatbot Gateway (no delivery-status webhooks),
 * "sent" only means "accepted by gateway" and can stay single-tick forever
 * even when the message actually landed. Text below spells this out so
 * "single ✓ vs double ✓✓" reads correctly on hover / long-press.
 */
function delivery_tick_label(string $status): string
{
    return match ($status) {
        'pending'   => 'Pending — queued locally, not yet sent to the gateway.',
        'sent'      => 'Sent — the gateway accepted this message and returned a WhatsApp id. '
                     . 'It has NOT been confirmed as delivered yet. '
                     . 'Meta Cloud API upgrades this to ✓✓ once WhatsApp confirms delivery. '
                     . 'Evolution / AiServe Chatbot Gateway do not send delivery-status callbacks, '
                     . 'so this stays a single ✓ even after the customer receives it.',
        'delivered' => 'Delivered — reached the recipient\'s phone (Meta Cloud API only).',
        'read'      => 'Read — the customer opened the message (Meta Cloud API only, if the '
                     . 'recipient has read receipts enabled).',
        'failed'    => 'Failed — the gateway rejected the send. See the error below.',
        default     => ucfirst($status),
    };
}

function status_badge(string $status): string
{
    $map = [
        'open'      => 'badge-open',
        'pending'   => 'badge-pending',
        'closed'    => 'badge-closed',
        'escalated' => 'badge-escalated',
        'active'    => 'badge-open',
        'inactive'  => 'badge-closed',
        'sent'      => 'badge-sent',
        'delivered' => 'badge-sent',
        'read'      => 'badge-sent',
        'received'  => 'badge-sent',
        'failed'    => 'badge-failed',
        // Broadcast statuses
        'draft'     => 'badge-default',
        'running'   => 'badge-open',
        'paused'    => 'badge-pending',
        'done'      => 'badge-closed',
        'cancelled' => 'badge-failed',
        'queued'    => 'badge-pending',
        'skipped'   => 'badge-default',
    ];
    $cls = $map[$status] ?? 'badge-default';
    return '<span class="badge ' . e($cls) . '">' . e(ucfirst($status)) . '</span>';
}

// -------------------- Multi-tenant helpers --------------------
/**
 * True when the given workspace has the F&B module enabled.
 * Used to gate sidebar links + admin routes. Falls back to false if the
 * fnb_plan column doesn't exist yet (partial migration).
 */
function fnb_module_active(int $companyId): bool
{
    static $cache = [];
    if (array_key_exists($companyId, $cache)) return $cache[$companyId];
    try {
        $s = aiserve_db()->prepare('SELECT fnb_plan FROM companies WHERE id = ? LIMIT 1');
        $s->execute([$companyId]);
        $plan = (string)($s->fetchColumn() ?: 'none');
        return $cache[$companyId] = in_array($plan, ['active', 'paid'], true);
    } catch (Throwable $e) {
        return $cache[$companyId] = false;
    }
}

/**
 * True when the platform admin has switched the Payment reminders add-on
 * on for this workspace (phase 67). False if the column doesn't exist yet.
 */
function reminders_module_active(int $companyId): bool
{
    static $cache = [];
    if (array_key_exists($companyId, $cache)) return $cache[$companyId];
    try {
        $s = aiserve_db()->prepare('SELECT reminders_plan FROM companies WHERE id = ? LIMIT 1');
        $s->execute([$companyId]);
        return $cache[$companyId] = ((string)($s->fetchColumn() ?: 'none')) === 'active';
    } catch (Throwable $e) {
        return $cache[$companyId] = false;   // column missing = migration not run yet
    }
}

function plan_seat_limit(string $plan): int
{
    $p = pricing_get();
    return match ($plan) {
        'starter'    => (int)$p['starter_seats'],
        'growth'     => (int)$p['bundle_seats'],
        'enterprise' => 9999,
        default      => (int)$p['starter_seats'],
    };
}

/**
 * Broadcast quota / usage for a workspace this calendar month.
 *
 * Returns:
 *   plan             : 'free' | 'paid' | 'payg'
 *   billing_cycle    : 'monthly' | 'yearly'  (only meaningful for paid)
 *   plan_limit       : int - the base plan allowance BEFORE bonus credits
 *   credits          : int - active manual credit balance (sum of live rows)
 *   limit            : int - effective monthly allowance = plan_limit + credits
 *                            (PAYG = PHP_INT_MAX)
 *   used             : int - recipients sent so far this month
 *   remaining        : int - max(limit - used, 0)  (PAYG = PHP_INT_MAX)
 *   price            : float - the paid plan's monthly price
 *   yearly_price     : float - paid plan's yearly price after discount
 *   yearly_discount  : int - discount % applied to yearly billing
 *   payg_rate        : float - per-recipient PAYG rate
 *   payg_accrued     : float - accrued PAYG cost this month for PAYG workspaces
 *   currency, free_limit, paid_limit, unlimited (bool)
 *
 * PAYG note: workspaces on the payg plan are treated as unlimited (no
 * quota block, no auto-suspend). `payg_accrued` = used × payg_rate, for
 * display. Actual invoicing happens out-of-band.
 *
 * Credits note: platform admin can grant top-up recipients through
 * /admin/broadcast_credits.php (a signed ledger in broadcast_credits,
 * see migration phase 54). Each row that is non-revoked and non-expired
 * adds its amount to the effective monthly limit. Credits stack cleanly
 * across plans — a free workspace with 500 bonus credits sees 1,500,
 * a paid workspace with 2,000 bonus credits sees 12,000.
 */
function broadcast_quota_for_workspace(int $companyId): array
{
    $freeLimit    = (int)platform_setting('broadcast_free_limit', '1000');
    $paidLimit    = (int)platform_setting('broadcast_paid_limit', '10000');
    $paidPrice    = (float)platform_setting('broadcast_paid_price', '480');
    $paygRate     = (float)platform_setting('broadcast_payg_per_recipient', '0.05');
    $yearlyDisc   = max(0, min(100, (int)platform_setting('broadcast_yearly_discount_pct', '20')));
    $currency     = platform_setting('pricing_currency', 'RM');

    $plan  = 'free';
    $cycle = 'monthly';
    try {
        $s = aiserve_db()->prepare('SELECT broadcast_plan, broadcast_billing_cycle FROM companies WHERE id = ? LIMIT 1');
        $s->execute([$companyId]);
        $row = $s->fetch();
        if ($row) {
            $plan  = (string)($row['broadcast_plan']          ?? 'free');
            $cycle = (string)($row['broadcast_billing_cycle'] ?? 'monthly');
        }
    } catch (Throwable $e) { /* column missing = fall through to 'free' */ }

    $unlimited = ($plan === 'payg');
    $planLimit = $plan === 'paid' ? $paidLimit : $freeLimit;

    // Sum of active manual credit rows (positive add, negative debit /
    // correction) that are not revoked and not expired. Silently zero
    // if the table doesn't exist yet (pre-phase54 install).
    $credits = 0;
    try {
        $s = aiserve_db()->prepare(
            'SELECT COALESCE(SUM(amount), 0) FROM broadcast_credits
             WHERE company_id = ?
               AND revoked_at IS NULL
               AND (expires_at IS NULL OR expires_at > NOW())'
        );
        $s->execute([$companyId]);
        $credits = (int)$s->fetchColumn();
    } catch (Throwable $e) { /* table missing pre-phase54 */ }

    $limit = $unlimited ? PHP_INT_MAX : max($planLimit + $credits, 0);

    $used = 0;
    try {
        $s = aiserve_db()->prepare(
            "SELECT COUNT(*) FROM broadcast_recipients r
             INNER JOIN broadcasts b ON b.id = r.broadcast_id
             WHERE b.company_id = ?
               AND r.sent_at IS NOT NULL
               AND r.sent_at >= DATE_FORMAT(NOW(), '%Y-%m-01')"
        );
        $s->execute([$companyId]);
        $used = (int)$s->fetchColumn();
    } catch (Throwable $e) { /* ok */ }

    $yearlyEffective = $paidPrice * 12 * (1 - ($yearlyDisc / 100));

    return [
        'plan'            => $plan,
        'billing_cycle'   => $cycle,
        'plan_limit'      => $planLimit,
        'credits'         => $credits,
        'limit'           => $limit,
        'used'            => $used,
        'remaining'       => $unlimited ? PHP_INT_MAX : max($limit - $used, 0),
        'unlimited'       => $unlimited,
        'price'           => $paidPrice,
        'yearly_price'    => $yearlyEffective,
        'yearly_discount' => $yearlyDisc,
        'payg_rate'       => $paygRate,
        'payg_accrued'    => $plan === 'payg' ? $used * $paygRate : 0.0,
        'currency'        => $currency,
        'free_limit'      => $freeLimit,
        'paid_limit'      => $paidLimit,
    ];
}

/**
 * Per-process cache of /admin/pricing.php settings. All public pricing pages
 * read through this so editing settings is reflected immediately on the next
 * request. Falls back to the original RM 12 / RM 60 / RM 12-extra defaults
 * if the platform_settings table is missing or rows are deleted.
 *
 * Computed fields:
 *  starter_price = per_seat × starter_seats
 *  growth_price  = bundle_price
 *  effective_per_seat_growth = bundle_price / bundle_seats
 *
 * @return array{currency:string, period_label:string, per_seat:float,
 *               starter_seats:int, starter_price:float,
 *               bundle_seats:int, bundle_price:float,
 *               extra_seat_price:float, payment_methods:string,
 *               footer_note:string, effective_per_seat_growth:float}
 */
function pricing_get(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    $defaults = [
        'pricing_currency'         => 'RM',
        'pricing_period_label'     => '/ month',
        'pricing_per_seat'         => '12',
        'pricing_starter_seats'    => '3',
        'pricing_bundle_seats'     => '10',
        'pricing_bundle_price'     => '60',
        'pricing_extra_seat_price' => '12',
        'pricing_payment_methods'  => 'Bank transfer (Malaysia), DuitNow, or e-wallet. Talk to us if you need annual billing for a discount.',
        'pricing_footer_note'      => 'You can change plans any time. We prorate the difference for the current month.',
    ];

    try {
        $rows = aiserve_db()->query('SELECT `key`, `value` FROM platform_settings')->fetchAll();
        foreach ($rows as $r) {
            if (array_key_exists($r['key'], $defaults)) {
                $defaults[$r['key']] = (string)$r['value'];
            }
        }
    } catch (Throwable $e) {
        // Table doesn't exist yet (migration not run) - silently use defaults.
        error_log('[AiServe] pricing_get fell back to defaults: ' . $e->getMessage());
    }

    $perSeat       = max(0.0, (float)$defaults['pricing_per_seat']);
    $starterSeats  = max(1,   (int)$defaults['pricing_starter_seats']);
    $bundleSeats   = max(1,   (int)$defaults['pricing_bundle_seats']);
    $bundlePrice   = max(0.0, (float)$defaults['pricing_bundle_price']);
    $extraSeat     = max(0.0, (float)$defaults['pricing_extra_seat_price']);

    $cache = [
        'currency'                 => (string)$defaults['pricing_currency'],
        'period_label'             => (string)$defaults['pricing_period_label'],
        'per_seat'                 => $perSeat,
        'starter_seats'            => $starterSeats,
        'starter_price'            => $perSeat * $starterSeats,
        'bundle_seats'             => $bundleSeats,
        'bundle_price'             => $bundlePrice,
        'extra_seat_price'         => $extraSeat,
        'payment_methods'          => (string)$defaults['pricing_payment_methods'],
        'footer_note'              => (string)$defaults['pricing_footer_note'],
        'effective_per_seat_growth'=> $bundleSeats > 0 ? $bundlePrice / $bundleSeats : 0.0,
    ];
    return $cache;
}

/**
 * Operator legal info (the entity behind this Service) for use in the legal
 * page footers, the Terms governing-law clause, and the Privacy contact
 * section. Editable via /admin/pricing.php.
 *
 * Returns empty strings when nothing is configured - callers should treat
 * missing values as "fall back to APP_NAME / generic copy".
 *
 * @return array{legal_name:string, registration_no:string, address:string,
 *               email:string, jurisdiction:string, courts:string}
 */
function operator_legal_info(): array
{
    static $cache = null;
    if ($cache !== null) return $cache;

    $defaults = [
        'operator_legal_name'      => '',
        'operator_registration_no' => '',
        'operator_address'         => '',
        'operator_email'           => '',
        'operator_jurisdiction'    => 'Malaysia',
        'operator_courts'          => 'the courts of Kuala Lumpur, Malaysia',
    ];
    try {
        $rows = aiserve_db()->query('SELECT `key`, `value` FROM platform_settings')->fetchAll();
        foreach ($rows as $r) {
            if (array_key_exists($r['key'], $defaults)) {
                $defaults[$r['key']] = (string)$r['value'];
            }
        }
    } catch (Throwable $e) {
        // Table missing - fine, use defaults.
    }
    $cache = [
        'legal_name'      => $defaults['operator_legal_name'],
        'registration_no' => $defaults['operator_registration_no'],
        'address'         => $defaults['operator_address'],
        'email'           => $defaults['operator_email'],
        'jurisdiction'    => $defaults['operator_jurisdiction'] ?: 'Malaysia',
        'courts'          => $defaults['operator_courts'] ?: 'the courts of Kuala Lumpur, Malaysia',
    ];
    return $cache;
}

/**
 * Single platform_settings string by key, with a default. Used by the legal
 * pages to look up dates and small editable copy fragments.
 */
function platform_setting(string $key, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $rows = aiserve_db()->query('SELECT `key`, `value` FROM platform_settings')->fetchAll();
            foreach ($rows as $r) $cache[$r['key']] = (string)$r['value'];
        } catch (Throwable $e) {
            // Table missing - leave the cache empty so every key falls back.
        }
    }
    return $cache[$key] ?? $default;
}

/**
 * Customer-facing brand name for the self-hosted WhatsApp gateway.
 *
 * Internally the codebase still uses 'evolution' as the provider slug
 * (DB values, PHP function names, log strings) because renaming those
 * is high-risk. But everywhere a workspace admin might read a UI
 * string — page titles, field labels, hints, error copy, log lines
 * in the wizard's black panel — this helper is the one source of
 * truth. Change the value in /admin/evolution_defaults.php and the
 * whole UI updates without touching code.
 */
function bridge_brand(): string
{
    return platform_setting('bridge_brand_name', 'AiServe WhatsApp Bridge');
}

/**
 * Format an amount + currency for display. "12" -> "RM 12", "59.5" -> "RM 59.50".
 */
function fmt_price(float $amount, ?string $currency = null): string
{
    $currency = $currency ?? pricing_get()['currency'];
    // Drop trailing .00 so whole numbers stay clean (RM 12, not RM 12.00).
    $rounded = round($amount, 2);
    if (abs($rounded - round($rounded)) < 0.005) {
        return $currency . ' ' . number_format($rounded, 0);
    }
    return $currency . ' ' . number_format($rounded, 2);
}

function company_user_count(int $companyId): int
{
    $stmt = aiserve_db()->prepare(
        'SELECT COUNT(*) FROM users WHERE company_id = ? AND status = "active"'
    );
    $stmt->execute([$companyId]);
    return (int)$stmt->fetchColumn();
}

/**
 * Resolve which company a webhook request is for.
 *  - Prefer the `?company=<slug>` query param (set per-tenant in the webhook URL).
 *  - Fall back to the legacy ACTIVE_COMPANY_ID for backward compatibility with
 *    pre-multi-tenant deployments (single-tenant installs).
 */
function resolve_company_for_webhook(): ?array
{
    $slug = trim((string)($_GET['company'] ?? ''));
    if ($slug !== '') {
        $stmt = aiserve_db()->prepare('SELECT * FROM companies WHERE slug = ? AND status = "active" LIMIT 1');
        $stmt->execute([$slug]);
        $row = $stmt->fetch();
        if ($row) return $row;
        // Slug provided but not found -> hard fail so we don't silently
        // write into the wrong tenant.
        return null;
    }
    $stmt = aiserve_db()->prepare('SELECT * FROM companies WHERE id = ? LIMIT 1');
    $stmt->execute([(int)ACTIVE_COMPANY_ID]);
    return $stmt->fetch() ?: null;
}

/**
 * Build a webhook URL that includes the tenant slug + verify token.
 */
function webhook_url_for(array $company, string $endpoint): string
{
    $host = APP_BASE_URL ?: ((!empty($_SERVER['HTTPS']) ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? ''));
    $qs = ['company' => (string)($company['slug'] ?? '')];
    if (!empty($company['webhook_verify_token'])) {
        $qs['token'] = (string)$company['webhook_verify_token'];
    }
    return $host . $endpoint . '?' . http_build_query($qs);
}

function slugify(string $raw): string
{
    $s = strtolower(trim($raw));
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    $s = trim((string)$s, '-');
    return substr($s ?: 'company', 0, 64);
}
