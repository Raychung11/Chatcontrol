<?php
/**
 * /admin/connection_debug.php — retired. It tested the AiServe Chatbot
 * gateway and could send a real WhatsApp message. Channel checks now live
 * in Channels health (and Channel health inside each workspace); old links
 * land there.
 */
require_once __DIR__ . '/../inc/layout.php';
require_login();
$to = (function_exists('is_impersonating') && is_impersonating())
    ? '/admin/channels_health.php'
    : '/admin/channels_debug.php';
header('Location: ' . $to, true, 301);
exit;
