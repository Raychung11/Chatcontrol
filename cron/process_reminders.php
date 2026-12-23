<?php
/**
 * Cron: send due payment reminders (phase 67 add-on).
 *
 * Run every 15 minutes:
 *   0,15,30,45 * * * * /usr/bin/php /var/www/aiserve/cron/process_reminders.php >> /var/log/aiserve-reminders.log 2>&1
 *
 * Options:
 *   --dry-run          print what would be sent; send nothing, change nothing
 *   --company=ID       only this workspace
 *   --ignore-enabled   with --dry-run: preview a workspace whose sending is still off
 *
 * Each workspace is claimed for 4 minutes (reminder_settings.last_run_at),
 * and each (invoice, step) is claimed through a UNIQUE key before sending,
 * so overlapping runs never double-send. See inc/reminders.php for the
 * guard rails (sending hours, one reminder a day per customer, STOP list,
 * Bridge daily cap, re-check of the invoice right before each send).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script may only be invoked from the command line (cron).\n");
}

require_once __DIR__ . '/../inc/reminders.php';

$args = array_slice($argv, 1);
$dry  = in_array('--dry-run', $args, true);
$ignoreEnabled = in_array('--ignore-enabled', $args, true);
$only = 0;
foreach ($args as $a) {
    if (str_starts_with($a, '--company=')) $only = (int)substr($a, 10);
}
if ($ignoreEnabled && !$dry) {
    exit("--ignore-enabled only works together with --dry-run.\n");
}

$db = aiserve_db();
$now = date('Y-m-d H:i:s');

if ($only > 0) {
    $ids = [$only];
} else {
    $ids = array_map(fn($r) => (int)$r['company_id'], reminders_companies_to_run($db));
}
echo "[$now] payment reminders" . ($dry ? ' (DRY RUN, nothing is sent)' : '') . ': ' . count($ids) . " workspace(s)\n";

foreach ($ids as $cid) {
    try {
        $r = reminders_process_company($db, $cid, ['dry_run' => $dry, 'ignore_enabled' => $ignoreEnabled]);
    } catch (Throwable $e) {
        echo "  company=$cid  ERROR " . $e->getMessage() . "\n";
        error_log('[AiServe reminders] company=' . $cid . ' ' . $e->getMessage());
        continue;
    }
    echo "  company=$cid  " . ($dry ? 'would send' : 'sent') . "={$r['sent']} failed={$r['failed']} skipped={$r['skipped']}\n";
    foreach ($r['log'] as $l) echo "    $l\n";
}
echo "[done]\n";
