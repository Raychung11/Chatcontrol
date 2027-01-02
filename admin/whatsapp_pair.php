<?php
/**
 * /admin/whatsapp_pair.php — retired. It paired one number per workspace
 * the old way (company-level fields). Connect WhatsApp replaces it: it
 * links any number of channels by QR scan. Old links land there.
 */
require_once __DIR__ . '/../inc/layout.php';
require_login();
header('Location: /admin/connect_whatsapp.php', true, 301);
exit;
