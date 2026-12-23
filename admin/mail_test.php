<?php
/**
 * /admin/mail_test.php — retired. The "Send a test email" box now lives at
 * the bottom of Mail settings; old links and bookmarks land there.
 */
require_once __DIR__ . '/../inc/layout.php';
require_login();
header('Location: /admin/mail_settings.php#test', true, 301);
exit;
