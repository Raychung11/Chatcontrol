<?php
/**
 * Checks for the platform admin fixes. Run: php tests/platform_admin_test.php
 * Uses an in-memory SQLite database, so it needs no MySQL.
 */
declare(strict_types=1);

if (!function_exists('log_activity')) {
    function log_activity(int $c, ?int $u, string $a, ?string $t = null, ?int $i = null, ?string $d = null): void {}
}
require_once __DIR__ . '/../inc/platform_settings_helper.php';

ini_set('log_errors', '0');
$fails = 0;
function check(string $name, bool $ok): void {
    global $fails;
    echo ($ok ? 'ok   ' : 'FAIL ') . $name . "\n";
    if (!$ok) $fails++;
}

function fresh_db(): PDO {
    $db = new PDO('sqlite::memory:');
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('CREATE TABLE platform_settings (`key` TEXT PRIMARY KEY, `value` TEXT)');
    return $db;
}

$fields = [
    'smtp_port' => ['label' => 'SMTP port', 'type' => 'number', 'hint' => '', 'optional' => true],
    'discount'  => ['label' => 'Yearly discount', 'type' => 'number', 'hint' => '', 'max_value' => 100],
];

// 1. An optional number may be left blank (it used to be refused).
$_POST = ['smtp_port' => '', 'discount' => '20'];
$r = platform_settings_save(fresh_db(), $fields, 't', 1, 1);
check('optional number can be blank', !str_contains($r['err'], 'non-negative number'));

// 2. A required number still can't be blank.
$_POST = ['smtp_port' => '587', 'discount' => ''];
$r = platform_settings_save(fresh_db(), $fields, 't', 1, 1);
check('required number still required', str_contains($r['err'], 'Yearly discount'));

// 3. max_value caps a number (discount over 100% is refused).
$_POST = ['smtp_port' => '587', 'discount' => '150'];
$r = platform_settings_save(fresh_db(), $fields, 't', 1, 1);
check('discount over 100 refused', str_contains($r['err'], 'at most 100'));

// 4. A valid discount passes validation.
$_POST = ['smtp_port' => '587', 'discount' => '100'];
$r = platform_settings_save(fresh_db(), $fields, 't', 1, 1);
check('discount of 100 accepted', !str_contains($r['err'], 'at most'));

// 5. The save error no longer names a migration file.
check('save error is plain words', !str_contains(file_get_contents(__DIR__ . '/../inc/platform_settings_helper.php'), 'check the migration is in'));

// 6. Channels debug: Facebook and Instagram go to the Meta webhook.
$src = file_get_contents(__DIR__ . '/../admin/channels_debug.php');
check('channels debug maps facebook/instagram to meta.php', str_contains($src, "'facebook_page', 'instagram_business' => '/webhook/meta.php'"));
check('channels debug no fixed verify token', !str_contains($src, 'hub_verify_token=aiserve-health'));

// 7. No audit log writes with workspace 0.
$bad = 0;
foreach (['admin/invoices.php', 'api/branding_upload.php'] as $f) {
    $bad += preg_match_all('/log_activity\(\s*0\s*,/', file_get_contents(__DIR__ . '/../' . $f));
}
check('no log_activity(0, ...) left', $bad === 0);

// 8. Help bot no longer sends people to the old pairing page.
check('help bot points to connect_whatsapp', !str_contains(file_get_contents(__DIR__ . '/../api/help_widget.php'), 'whatsapp_pair.php'));


// 9. Retired pages send people to their replacement.
$root = __DIR__ . '/../';
check('pairing page redirects to Connect WhatsApp', str_contains(file_get_contents($root . 'admin/whatsapp_pair.php'), "Location: /admin/connect_whatsapp.php"));
check('mail test redirects to Mail settings', str_contains(file_get_contents($root . 'admin/mail_test.php'), "Location: /admin/mail_settings.php#test"));
check('mail settings has the Send test box', str_contains(file_get_contents($root . 'admin/mail_settings.php'), "value=\"send_test\""));

// 10. Duplicates removed.
check('seat pricing has no broadcast fields', !str_contains(file_get_contents($root . 'admin/pricing.php'), "'broadcast_"));
check('legal page has no operator fields', !str_contains(file_get_contents($root . 'admin/legal.php'), "'operator_"));

// 11. Menu: no Mail test or old Webhook log item, Bridge tools under Support.
$sb = file_get_contents($root . 'inc/sidebar.php');
check('menu drops Mail test', !str_contains($sb, '/admin/mail_test.php'));
check('menu has Bridge tools under support', str_contains($sb, "'support'   => ['channels_debug', 'webhook_log', 'evolution_connect'"));
check('menu drops Connection check', !str_contains($sb, '/admin/connection_debug.php'));
check('connection check redirects', str_contains(file_get_contents($root . 'admin/connection_debug.php'), "Location: ' . $to"));

echo $fails === 0 ? "ALL OK\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
