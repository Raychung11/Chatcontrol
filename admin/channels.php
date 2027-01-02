<?php
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/channels.php';

$current_user = require_role(['super_admin']);
$companyId    = (int)$current_user['company_id'];
$db           = aiserve_db();
$isPlatform   = is_platform_admin();

$msg = '';

// All mutating actions (toggle, delete, make_default) and the edit/create
// pages are platform-admin only - workspace owners get a read-only list.
if ($isPlatform && is_post()) {
    csrf_check();
    $action = (string)($_POST['action'] ?? '');
    $id     = (int)($_POST['id'] ?? 0);

    if ($action === 'toggle' && $id > 0) {
        $db->prepare(
            'UPDATE channels
             SET status = IF(status = "active","inactive","active")
             WHERE id = ? AND company_id = ?'
        )->execute([$id, $companyId]);
        log_activity($companyId, (int)$current_user['id'], 'channel_toggled', 'channel', $id);
        redirect('/admin/channels.php');
    }

    if ($action === 'delete' && $id > 0) {
        // Cannot delete a default channel without picking a new default first.
        $c = $db->prepare('SELECT is_default FROM channels WHERE id = ? AND company_id = ?');
        $c->execute([$id, $companyId]);
        $row = $c->fetch();
        if ($row && !$row['is_default']) {
            $db->prepare('DELETE FROM channels WHERE id = ? AND company_id = ?')->execute([$id, $companyId]);
            log_activity($companyId, (int)$current_user['id'], 'channel_deleted', 'channel', $id);
            $msg = 'Channel deleted.';
        }
        redirect('/admin/channels.php');
    }

    if ($action === 'make_default' && $id > 0) {
        $check = $db->prepare('SELECT id FROM channels WHERE id = ? AND company_id = ? AND status = "active"');
        $check->execute([$id, $companyId]);
        if ($check->fetchColumn()) {
            $db->prepare('UPDATE channels SET is_default = 0 WHERE company_id = ?')->execute([$companyId]);
            $db->prepare('UPDATE channels SET is_default = 1 WHERE id = ?')->execute([$id]);
            log_activity($companyId, (int)$current_user['id'], 'channel_default_changed', 'channel', $id);
        }
        redirect('/admin/channels.php');
    }
}

$rows = $db->prepare(
    'SELECT c.*,
            (SELECT COUNT(*) FROM conversations WHERE channel_id = c.id) AS conversation_count,
            (SELECT COUNT(*) FROM messages       WHERE channel_id = c.id) AS message_count
     FROM channels c
     WHERE c.company_id = ?
     ORDER BY c.is_default DESC, c.id ASC'
);
$rows->execute([$companyId]);
$channels = $rows->fetchAll();

layout_start($current_user, 'Channels', 'channels');
?>
<div class="card">
  <div class="card-head">
    <h2>Channels</h2>
    <?php if (!$isPlatform): ?>
      <div class="btn-row">
        <a class="btn btn-primary" href="/admin/connect_whatsapp.php"><?= ui_icon('plus', 16) ?> Add WhatsApp number</a>
      </div>
    <?php endif; ?>
    <?php if ($isPlatform): ?>
      <div class="btn-row">
        <a class="btn" href="/admin/connect_whatsapp.php"><?= ui_icon('plus', 16) ?> Add WhatsApp number (QR)</a>
        <a class="btn btn-primary" href="/admin/channel_edit.php"><?= ui_icon('plus', 16) ?> New WhatsApp channel</a>
        <a class="btn" href="/admin/channel_connect_meta.php?platform=facebook"
           style="background:#1877F2;color:#fff;border-color:#1877F2;">
          Connect Facebook
        </a>
        <a class="btn" href="/admin/channel_connect_meta.php?platform=instagram"
           style="background:linear-gradient(45deg,#833AB4,#FD1D1D,#FCB045);color:#fff;border-color:transparent;">
          Connect Instagram
        </a>
      </div>
    <?php endif; ?>
  </div>
  <p class="muted small">
    Each channel is one place customers reach you — a WhatsApp number, a
    Facebook Page, or an Instagram Business account.
    <?php if ($isPlatform): ?>
      The <strong>default channel</strong> takes any message we can't match to a
      channel, and sends replies for chats that don't have one yet.
    <?php else: ?>
      Use <strong>Add WhatsApp number</strong> to link a phone by scanning a QR code.
      For a WhatsApp Business API number, Facebook or Instagram, contact support.
    <?php endif; ?>
  </p>

  <?php if ($msg): ?><div class="alert alert-success"><?= e($msg) ?></div><?php endif; ?>
  <?php
    $connectedPlatform = (string)($_GET['connected'] ?? '');
    if ($connectedPlatform !== ''):
  ?>
    <div class="alert alert-success">
      <?= e(ucfirst($connectedPlatform)) ?> connected. New comments on your Pages will start
      appearing in the inbox within seconds.
    </div>
  <?php endif; ?>
  <?php
    $connectErr = (string)($_GET['error'] ?? '');
    if ($connectErr !== ''):
  ?>
    <div class="alert alert-error">Meta connection failed: <?= e($connectErr) ?></div>
  <?php endif; ?>

  <table class="data-table">
    <thead>
      <tr>
        <th>Name</th>
        <th>Phone</th>
        <?php if ($isPlatform): ?><th>Connected through</th><?php endif; ?>
        <th>Conversations</th>
        <th>Messages</th>
        <th>Default</th>
        <th>Status</th>
        <?php if ($isPlatform): ?><th></th><?php endif; ?>
      </tr>
    </thead>
    <tbody>
      <?php $colSpan = $isPlatform ? 8 : 6; ?>
      <?php if (!$channels): ?>
        <tr><td colspan="<?= $colSpan ?>" class="muted">
          <?= $isPlatform ? 'No channels yet. Click "New WhatsApp channel" to add one.' : 'No channels yet. Click "Add WhatsApp number" to connect one.' ?>
        </td></tr>
      <?php endif; ?>
      <?php foreach ($channels as $c): ?>
        <tr>
          <td>
            <?php if ($isPlatform): ?>
              <a href="/admin/channel_edit.php?id=<?= (int)$c['id'] ?>"><strong><?= e($c['name']) ?></strong></a>
            <?php elseif ($c['provider'] === 'evolution' && $c['status'] === 'active'): ?>
              <a href="/admin/connect_whatsapp.php?channel_id=<?= (int)$c['id'] ?>" title="Show the QR code or check the connection"><strong><?= e($c['name']) ?></strong></a>
            <?php else: ?>
              <strong><?= e($c['name']) ?></strong>
            <?php endif; ?>
          </td>
          <td><?= e($c['display_phone'] ?? '—') ?></td>
          <?php if ($isPlatform): ?><td><?= e(channel_provider_label((string)$c['provider'])) ?></td><?php endif; ?>
          <td><?= (int)$c['conversation_count'] ?></td>
          <td><?= (int)$c['message_count'] ?></td>
          <td><?= !empty($c['is_default']) ? '<span class="badge badge-open">Default</span>' : '' ?></td>
          <td><?= status_badge($c['status']) ?></td>
          <?php if ($isPlatform): ?>
          <td class="actions">
            <a class="btn btn-sm" href="/admin/channel_edit.php?id=<?= (int)$c['id'] ?>">Edit</a>
            <?php if (empty($c['is_default']) && $c['status'] === 'active'): ?>
              <form method="post" class="inline-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="make_default">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn btn-sm">Make default</button>
              </form>
            <?php endif; ?>
            <form method="post" class="inline-form">
              <?= csrf_field() ?>
              <input type="hidden" name="action" value="toggle">
              <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
              <button type="submit" class="btn btn-sm">
                <?= $c['status'] === 'active' ? 'Disable' : 'Enable' ?>
              </button>
            </form>
            <?php if (empty($c['is_default'])): ?>
              <form method="post" class="inline-form" onsubmit="return confirm('Delete this channel? Its conversations stay but become unassigned to a channel.');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int)$c['id'] ?>">
                <button type="submit" class="btn btn-sm btn-danger">Delete</button>
              </form>
            <?php endif; ?>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>
<?php layout_end(); ?>
