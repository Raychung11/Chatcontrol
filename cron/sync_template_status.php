<?php
/**
 * Cron: read WhatsApp template review status back from Meta (phase 67).
 *
 * Run hourly:
 *   7 * * * * /usr/bin/php /var/www/aiserve/cron/sync_template_status.php >> /var/log/aiserve-reminders.log 2>&1
 *
 * Only looks at templates that were submitted (meta_template_id set) and
 * are still pending, plus approved ones once a day so a template Meta
 * paused or moved to Marketing is noticed. Read-only towards Meta: it
 * never submits or changes a template there.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be invoked from the command line (cron).\n");
}

require_once __DIR__ . '/../inc/reminders.php';

$db = aiserve_db();
echo '[' . date('Y-m-d H:i:s') . "] template status sync\n";

$rows = $db->query(
    'SELECT t.*, s.channel_id
       FROM message_templates t
       JOIN reminder_settings s ON s.company_id = t.company_id
      WHERE t.meta_template_id IS NOT NULL AND t.meta_template_id <> ""
        AND (t.status = "pending"
             OR (t.status = "approved" AND (t.meta_checked_at IS NULL OR t.meta_checked_at < NOW() - INTERVAL 1 DAY)))
      LIMIT 200'
)->fetchAll();

foreach ($rows as $t) {
    $channel = channel_by_id((int)$t['channel_id']);
    if (!$channel || (int)$channel['company_id'] !== (int)$t['company_id']) continue;
    $r = reminders_meta_sync_template($channel, $t);
    echo '  company=' . (int)$t['company_id'] . ' ' . $t['template_name'] . ': '
       . ($r['ok'] ? $r['status'] . ' (' . $r['category'] . ')' : 'ERROR ' . $r['error']) . "\n";
}
echo "[done]\n";
