<?php
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/platform_settings_helper.php';

$current_user = require_role(['super_admin']);
if (!is_platform_admin()) {
    http_response_code(403);
    exit('Forbidden — platform administrator only.');
}

$db  = aiserve_db();
$msg = '';
$err = '';

$fields = [
    // ---- Editable legal-page dates ----
    'legal_terms_updated' => [
        'label' => 'Terms: Last updated date',
        'type'  => 'text',
        'hint'  => 'Free text date shown at the top of /terms.php. Bump when you edit the page so customers see the change.',
        'max'   => 32,
    ],
    'legal_privacy_updated' => [
        'label' => 'Privacy: Last updated date',
        'type'  => 'text',
        'hint'  => 'Free text date shown at the top of /privacy.php.',
        'max'   => 32,
    ],
    'legal_disclaimer_updated' => [
        'label' => 'Disclaimer: Last updated date',
        'type'  => 'text',
        'hint'  => 'Free text date shown at the top of /disclaimer.php.',
        'max'   => 32,
    ],
    'legal_refund_updated' => [
        'label' => 'Refund Policy: Last updated date',
        'type'  => 'text',
        'hint'  => 'Free text date shown at the top of /refund.php.',
        'max'   => 32,
    ],
    // ---- Refund policy ----
    'refund_window_days' => [
        'label' => 'Refund cooling-off window (days)',
        'type'  => 'number',
        'hint'  => 'Number of days a customer can get a full refund on their first paid invoice if they have not connected a live WhatsApp number.',
        'step'  => '1',
    ],
    'refund_policy_extra' => [
        'label' => 'Refund policy: extra terms',
        'type'  => 'textarea',
        'hint'  => 'Optional extra paragraph rendered after section 7 on /refund.php. Leave blank to hide.',
        'optional' => true,
    ],
];

if (is_post()) {
    csrf_check();
    $r = platform_settings_save(
        $db, $fields, 'platform_legal_updated',
        (int)$current_user['company_id'], (int)$current_user['id']
    );
    $msg = $r['msg'];
    $err = $r['err'];
}

$loaded  = platform_settings_load($db);
$current = $loaded['rows'];
if ($loaded['err'] && !$err) $err = $loaded['err'];

layout_start($current_user, 'Legal text', 'legal');
?>
<div class="card">
  <?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>

  <p class="muted small">
    The dates below show at the top of each legal page; change one when you edit that page.
    Your company name, registration number, address, email and governing law are on
    <a href="/admin/business_info.php">Business info</a>.
  </p>

  <form method="post" class="form-grid">
    <?= csrf_field() ?>

    <h2 style="grid-column:1/-1;">Last updated dates</h2>
    <?php
      $dateKeys = ['legal_terms_updated','legal_privacy_updated',
                   'legal_disclaimer_updated','legal_refund_updated'];
      foreach ($dateKeys as $k) {
          render_platform_setting_field($k, $fields[$k], $current[$k] ?? '');
      }
    ?>

    <h2 style="grid-column:1/-1;">Refund policy</h2>
    <?php
      $refKeys = ['refund_window_days','refund_policy_extra'];
      foreach ($refKeys as $k) {
          render_platform_setting_field($k, $fields[$k], $current[$k] ?? '');
      }
    ?>

    <button class="btn btn-primary" type="submit">Save legal text</button>
  </form>
</div>

<?php layout_end(); ?>
