<?php
/**
 * GET /api/saved_replies.php
 * The workspace's saved replies for the chat composer's "/" picker.
 * -> { ok, items: [{id, shortcut, title, body}] }
 *
 * Read-only; any signed-in team member may use saved replies. They are
 * managed (created / edited) on /admin/saved_replies.php by managers.
 */

require_once __DIR__ . '/../inc/auth.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$user = require_login();

try {
    $stmt = aiserve_db()->prepare(
        'SELECT id, shortcut, title, body_text FROM saved_replies
         WHERE company_id = ? ORDER BY shortcut LIMIT 300'
    );
    $stmt->execute([(int)$user['company_id']]);
    $items = array_map(fn($r) => [
        'id'       => (int)$r['id'],
        'shortcut' => (string)$r['shortcut'],
        'title'    => (string)$r['title'],
        'body'     => (string)$r['body_text'],
    ], $stmt->fetchAll());
} catch (Throwable $e) {
    // Table missing until sql/migration_phase65.sql is run: behave as
    // "no saved replies yet" rather than breaking the composer.
    $items = [];
}

json_response([
    'ok'         => true,
    'items'      => $items,
    'can_manage' => in_array($user['role'] ?? 'agent', ['super_admin', 'manager'], true),
]);
