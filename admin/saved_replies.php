<?php
/**
 * Saved replies — short answers agents drop into a chat by typing "/"
 * in the reply box. Managers create and edit them here.
 */
require_once __DIR__ . '/../inc/layout.php';

$current_user = require_role(['super_admin', 'manager']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();

$err = '';
$msg = '';

// Table arrives with sql/migration_phase65.sql. Until then show a clear
// note instead of a database error.
$tableReady = true;
try {
    $db->query('SELECT 1 FROM saved_replies LIMIT 1');
} catch (Throwable $e) {
    $tableReady = false;
}

/** Shortcut: lowercase letters, numbers and dashes, 1–40 characters. */
function saved_reply_shortcut(string $raw): string
{
    $s = strtolower(trim(ltrim(trim($raw), '/')));
    $s = preg_replace('/[^a-z0-9-]+/', '-', $s);
    return trim(substr((string)$s, 0, 40), '-');
}

if ($tableReady && is_post()) {
    csrf_check();
    $action   = (string)($_POST['action'] ?? '');
    $id       = (int)($_POST['id'] ?? 0);
    $shortcut = saved_reply_shortcut((string)($_POST['shortcut'] ?? ''));
    $title    = mb_substr(trim((string)($_POST['title'] ?? '')), 0, 120);
    $body     = trim((string)($_POST['body_text'] ?? ''));

    $exists = false;
    if ($id > 0) {
        $chk = $db->prepare('SELECT 1 FROM saved_replies WHERE id = ? AND company_id = ?');
        $chk->execute([$id, $companyId]);
        $exists = (bool)$chk->fetchColumn();
    }

    if (($action === 'update' || $action === 'delete') && !$exists) {
        $err = 'That saved reply no longer exists. It may have been deleted.';
    } elseif ($action === 'create' || $action === 'update') {
        if ($shortcut === '' || $title === '' || $body === '') {
            $err = 'Add a shortcut, a title and the reply text.';
        } elseif (mb_strlen($body) > 4000) {
            $err = 'The reply text can be at most 4,000 characters.';
        } else {
            try {
                if ($action === 'create') {
                    $db->prepare('INSERT INTO saved_replies (company_id, shortcut, title, body_text, created_by)
                                  VALUES (?, ?, ?, ?, ?)')
                       ->execute([$companyId, $shortcut, $title, $body, (int)$current_user['id']]);
                    log_activity($companyId, (int)$current_user['id'], 'saved_reply_created', 'saved_reply',
                        (int)$db->lastInsertId(), '/' . $shortcut);
                    $msg = 'Saved reply added. Agents can now type /' . $shortcut . ' in a chat.';
                } else {
                    $db->prepare('UPDATE saved_replies SET shortcut = ?, title = ?, body_text = ?
                                  WHERE id = ? AND company_id = ?')
                       ->execute([$shortcut, $title, $body, $id, $companyId]);
                    log_activity($companyId, (int)$current_user['id'], 'saved_reply_updated', 'saved_reply',
                        $id, '/' . $shortcut);
                    $msg = 'Saved reply updated.';
                }
            } catch (PDOException $e) {
                $err = ((int)($e->errorInfo[1] ?? 0) === 1062)
                    ? 'Another saved reply already uses /' . $shortcut . '.'
                    : 'Could not save the reply.';
            }
        }
    } elseif ($action === 'delete' && $id > 0) {
        $db->prepare('DELETE FROM saved_replies WHERE id = ? AND company_id = ?')->execute([$id, $companyId]);
        log_activity($companyId, (int)$current_user['id'], 'saved_reply_deleted', 'saved_reply', $id);
        $msg = 'Saved reply deleted.';
    }
}

$replies = [];
if ($tableReady) {
    $stmt = $db->prepare('SELECT * FROM saved_replies WHERE company_id = ? ORDER BY shortcut');
    $stmt->execute([$companyId]);
    $replies = $stmt->fetchAll();
}

layout_start($current_user, 'Saved replies', 'saved_replies');
?>
<?php if (!$tableReady): ?>
  <div class="alert alert-info">
    Saved replies need one database update. Run <code>sql/migration_phase65.sql</code> on the server, then reload this page.
  </div>
<?php else: ?>
<div class="card">
  <div class="card-head">
    <h2>Add a saved reply</h2>
  </div>
  <p class="muted small">
    Agents type <strong>/</strong> in the reply box, then the shortcut, to drop the text in.
    Use <code>{name}</code> to fill in the customer's name. Saved replies are free text, so they can only be sent
    within the 24-hour reply window.
  </p>
  <?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= e($err) ?></div><?php endif; ?>

  <form method="post" class="saved-reply-form">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="create">
    <label>Shortcut
      <span class="input-prefix"><span>/</span><input type="text" name="shortcut" placeholder="hours" maxlength="40" required></span>
    </label>
    <label>Title
      <input type="text" name="title" placeholder="Opening hours" maxlength="120" required>
    </label>
    <label class="saved-reply-body">Reply text
      <textarea name="body_text" rows="3" maxlength="4000" required
                placeholder="Hi {name}, we're open Monday to Saturday, 9am to 6pm."></textarea>
    </label>
    <div><button class="btn btn-primary" type="submit">Add saved reply</button></div>
  </form>
</div>

<div class="card">
  <div class="card-head"><h2>Your saved replies</h2></div>
  <?php if (!$replies): ?>
    <div class="empty-state">
      <strong>No saved replies yet.</strong>
      <p>Add the answers your team types most often, like opening hours, prices or directions.</p>
    </div>
  <?php else: ?>
    <div class="saved-reply-list">
      <?php foreach ($replies as $r): ?>
        <details class="saved-reply-item">
          <summary>
            <code>/<?= e($r['shortcut']) ?></code>
            <strong><?= e($r['title']) ?></strong>
            <span class="muted small saved-reply-preview"><?= e(mb_strimwidth((string)$r['body_text'], 0, 90, '…')) ?></span>
          </summary>
          <form method="post" class="saved-reply-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <label>Shortcut
              <span class="input-prefix"><span>/</span><input type="text" name="shortcut" value="<?= e($r['shortcut']) ?>" maxlength="40" required></span>
            </label>
            <label>Title
              <input type="text" name="title" value="<?= e($r['title']) ?>" maxlength="120" required>
            </label>
            <label class="saved-reply-body">Reply text
              <textarea name="body_text" rows="3" maxlength="4000" required><?= e($r['body_text']) ?></textarea>
            </label>
            <div class="saved-reply-actions">
              <button class="btn btn-primary btn-sm" type="submit">Save changes</button>
            </div>
          </form>
          <form method="post" class="saved-reply-delete" onsubmit="return confirm('Delete /<?= e($r['shortcut']) ?>?');">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="delete">
            <input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <button class="btn btn-sm btn-danger" type="submit">Delete</button>
          </form>
        </details>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>
<?php endif; ?>
<?php layout_end(); ?>
