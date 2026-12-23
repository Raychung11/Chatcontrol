<?php
/**
 * Shared HTML layout.
 *
 * Usage:
 *   $page_title = 'Dashboard';
 *   $active_nav = 'dashboard';
 *   require __DIR__ . '/../inc/layout.php';   // calls layout_start()
 *     ... page body ...
 *   layout_end();
 */

require_once __DIR__ . '/auth.php';

function layout_start(array $current_user, string $page_title = '', string $active_nav = '', string $brand_color = '#25D366'): void
{
    ?><!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <title><?= e($page_title ? $page_title . ' · ' : '') . e(APP_NAME) ?></title>
  <link rel="stylesheet" href="<?= e(asset_url('/assets/css/app.css')) ?>">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <?= pwa_head_tags() ?>
</head>
<body class="<?= is_impersonating() ? 'impersonating ' : '' ?>page-<?= e($active_nav ?: 'other') ?>">
<?php if (is_impersonating()): ?>
  <div class="impersonate-banner">
    <span>
      <?= ui_icon('alert', 16) ?> You are signed in as super admin of
      <strong><?= e((string)($current_user['_impersonated_company']['name'] ?? 'workspace')) ?></strong>
      (slug: <code><?= e((string)($current_user['_impersonated_company']['slug'] ?? '')) ?></code>)
      — logged in as <?= e((string)($current_user['_real_name'] ?? '')) ?>
    </span>
    <form method="post" action="/api/impersonate.php" class="m-0">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="stop">
      <button type="submit" class="btn-impersonate-stop">Return to your account</button>
    </form>
  </div>
<?php endif; ?>
<div class="app-shell">
<?php
    require __DIR__ . '/sidebar.php';
?>
  <div class="sidebar-overlay" id="sidebar-overlay" hidden></div>
  <main class="app-main">
    <header class="app-header">
      <button type="button" class="nav-toggle" id="nav-toggle" aria-label="Open menu"><?= ui_icon('menu', 22) ?></button>
      <h1 class="app-title"><?= e($page_title) ?></h1>
      <div class="app-header-actions" id="app-header-actions">
        <!-- Alerts bell — driven by assets/js/app.js polling
             /api/alerts_ping.php every POLL_MS. Count badge appears
             when open alerts > 0, dropdown lists titles + click-to-
             fix links. Panel is created lazily on first click so the
             DOM stays cheap for agents who never open it. -->
        <div class="alerts-bell" id="alerts-bell" hidden>
          <button type="button" class="alerts-bell-btn" id="alerts-bell-btn"
                  aria-label="Channel alerts" aria-expanded="false">
            <?= ui_icon('bell', 20) ?>
            <span class="alerts-bell-count" id="alerts-bell-count">0</span>
          </button>
        </div>
      </div>
    </header>
    <!-- Toast slot: JS injects red slide-in toasts here when a new
         alert lands and the tab is visible (silent otherwise; the
         browser desktop notification handles background delivery). -->
    <div class="alerts-toast-slot" id="alerts-toast-slot" aria-live="polite"></div>
    <div class="app-content">
<?php
    // Pages that share a job (e.g. AI assistant) show its other pages as tabs.
    require_once __DIR__ . '/nav_sections.php';
    echo nav_section_tabs_html($active_nav, (string)($current_user['role'] ?? 'agent'));
}

function layout_end(): void
{
    ?>
    </div>
  </main>
</div>
<script src="<?= e(asset_url('/assets/js/app.js')) ?>" defer></script>
<script src="<?= e(asset_url('/assets/js/pwa.js')) ?>" defer></script>
<script src="<?= e(asset_url('/assets/js/password_toggle.js')) ?>" defer></script>
<script src="<?= e(asset_url('/assets/js/help_widget.js')) ?>" defer></script>
</body>
</html>
<?php
}
