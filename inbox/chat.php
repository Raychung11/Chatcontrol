<?php
require_once __DIR__ . '/../inc/layout.php';
require_once __DIR__ . '/../inc/provider.php';
require_once __DIR__ . '/../inc/chat_render.php';
require_once __DIR__ . '/../inc/inbox_query.php';

$current_user = require_login();
$companyId    = (int)$current_user['company_id'];
$conversationId = (int)($_GET['id'] ?? 0);

if ($conversationId <= 0) {
    redirect('/inbox/index.php');
}

$db = aiserve_db();

$stmt = $db->prepare(
    'SELECT c.*, ct.wa_id, ct.display_name, ct.profile_name, ct.phone AS contact_phone,
            ct.wa_lid AS contact_wa_lid,
            ct.branch_id AS contact_branch_id,
            u.name AS agent_name, d.name AS department_name,
            b.name AS contact_branch_name,
            ch.name AS channel_name, ch.display_phone AS channel_phone, ch.provider AS channel_provider
     FROM conversations c
     INNER JOIN contacts ct ON ct.id = c.contact_id
     LEFT  JOIN users u ON u.id = c.assigned_user_id
     LEFT  JOIN departments d ON d.id = c.department_id
     LEFT  JOIN branches b ON b.id = ct.branch_id
     LEFT  JOIN channels ch ON ch.id = c.channel_id
     WHERE c.id = ? AND c.company_id = ? LIMIT 1'
);
$stmt->execute([$conversationId, $companyId]);
$conv = $stmt->fetch();
if (!$conv) {
    http_response_code(404);
    exit('Conversation not found.');
}
if (!user_can_view_conversation($current_user, $conv)) {
    http_response_code(403);
    exit('Forbidden: you do not have access to this conversation.');
}

// Mark as read for the viewer (best-effort)
if ((int)$conv['unread_count'] > 0) {
    $db->prepare('UPDATE conversations SET unread_count = 0 WHERE id = ?')->execute([$conversationId]);
    $conv['unread_count'] = 0;
}

// Messages — soft-deleted rows (phase 52) are excluded from the visible
// stream. The `deleted_at IS NULL OR NOT EXISTS(deleted_at)` shape lets
// this query run against pre-phase-52 databases too via a runtime column
// check; simpler to just always include the filter now that phase 52 is
// the baseline.
$mstmt = $db->prepare(
    'SELECT m.*, u.name AS sender_name
     FROM messages m
     LEFT JOIN users u ON u.id = m.sender_user_id
     WHERE m.conversation_id = ?
       AND (m.deleted_at IS NULL)
     ORDER BY m.created_at DESC, m.id DESC
     LIMIT 500'
);
$mstmt->execute([$conversationId]);
// Newest 500, flipped back to chronological order so the stream (and
// data-last-msg-id used by the poller) still ends on the latest message.
$messages = array_reverse($mstmt->fetchAll());

// Internal notes — LEFT JOIN so system-generated notes (user_id NULL)
// still render. F&B order-created notes and flow-emitted 'save_note'
// entries both use user_id NULL by design.
$nstmt = $db->prepare(
    'SELECT n.*, COALESCE(u.name, "System") AS user_name
     FROM internal_notes n
     LEFT  JOIN users u ON u.id = n.user_id
     WHERE n.conversation_id = ?
     ORDER BY n.created_at ASC LIMIT 200'
);
$nstmt->execute([$conversationId]);
$notes = $nstmt->fetchAll();

// F&B orders from THIS contact (only if the module is active on this
// workspace). Shown in a side-panel card so operators can jump from
// the chat straight to the order detail / kanban.
$fnbOrders = [];
$contactIdForOrders = (int)($conv['contact_id'] ?? 0);
if ($contactIdForOrders > 0 && fnb_module_active($companyId)) {
    try {
        $os = $db->prepare(
            'SELECT id, order_number, status, order_type,
                    subtotal, delivery_fee, total, created_at
             FROM fnb_orders
             WHERE company_id = ? AND contact_id = ?
             ORDER BY id DESC LIMIT 10'
        );
        $os->execute([$companyId, $contactIdForOrders]);
        $fnbOrders = $os->fetchAll();
    } catch (Throwable $e) { /* fnb_orders table may not exist on non-F&B workspaces */ }
}

// Agents list for assignment dropdown (only managers/admin can change)
$agents = [];
if (user_can_assign($current_user)) {
    $astmt = $db->prepare(
        'SELECT id, name, role FROM users
         WHERE company_id = ? AND status = "active" AND role IN ("agent","manager","super_admin")
         ORDER BY name'
    );
    $astmt->execute([$companyId]);
    $agents = $astmt->fetchAll();
}

// Departments
$dstmt = $db->prepare('SELECT id, name FROM departments WHERE company_id = ? AND status = "active" ORDER BY name');
$dstmt->execute([$companyId]);
$departments = $dstmt->fetchAll();

// Templates (for showing when window expired)
$tstmt = $db->prepare(
    'SELECT id, template_name, language, body_text, variables_json, status FROM message_templates
     WHERE company_id = ? AND status = "approved" ORDER BY template_name'
);
$tstmt->execute([$companyId]);
$templates = $tstmt->fetchAll();

// Attached tags
$tagsAttached = $db->prepare(
    'SELECT t.id, t.name, t.color FROM conversation_tag_map m
     INNER JOIN conversation_tags t ON t.id = m.tag_id
     WHERE m.conversation_id = ? AND t.company_id = ?
     ORDER BY t.name'
);
$tagsAttached->execute([$conversationId, $companyId]);
$tagsAttached = $tagsAttached->fetchAll();
$attachedIds  = array_map(fn($t) => (int)$t['id'], $tagsAttached);

// All tags (for picker)
$tagsAll = $db->prepare('SELECT id, name, color FROM conversation_tags WHERE company_id = ? ORDER BY name');
$tagsAll->execute([$companyId]);
$tagsAll = $tagsAll->fetchAll();

$company = load_company_settings($companyId) ?: [];
// Provider is per-CHANNEL since the multi-channel refactor. Reading
// companies.provider used to show the register.php default ("cloud_api")
// even on aiserve_chatbot channels, incorrectly triggering the
// "24-hour reply window expired" warning on chats that have no such
// restriction. Resolve the actual channel this conversation runs on.
require_once __DIR__ . '/../inc/channels.php';
$chatChannel = channel_for_conversation($conv);
$providerCtx = $chatChannel ?: $company;
$enforceWindow = provider_enforces_24h_window($providerCtx);
$supportsTemplates = provider_supports_templates($providerCtx);
$windowOpen = !$enforceWindow || is_within_service_window($conv['service_window_expires_at']);

// The inbox view this chat was opened from (filter, search, dropdowns).
// Back returns to it, and on wide screens the list pane shows it.
$ctx   = inbox_context_from($_GET);
$ctxQs = inbox_context_qs($ctx);
$listData = inbox_fetch($db, $current_user, $ctx['filter'], $ctx['q'],
                        $ctx['department_id'], $ctx['tag_id'], $ctx['assignee_id']);

// Header facts and one-click actions.
$isMine    = !empty($conv['assigned_user_id']) && (int)$conv['assigned_user_id'] === (int)$current_user['id'];
$canTake   = !$isMine && $conv['status'] !== 'closed'
          && (user_can_assign($current_user) || empty($conv['assigned_user_id']));
$priority  = (string)($conv['priority'] ?? 'normal');
$windowEnd = ($enforceWindow && !empty($conv['service_window_expires_at']))
           ? (int)strtotime((string)$conv['service_window_expires_at']) : 0;

/** "5h 12m" style time left until $end (epoch seconds). */
function chat_time_left(int $end): string
{
    $s = max(0, $end - time());
    $h = intdiv($s, 3600);
    $m = intdiv($s % 3600, 60);
    return $h > 0 ? $h . 'h ' . $m . 'm' : max(1, $m) . 'm';
}

layout_start($current_user, 'Chat · ' . ($conv['display_name'] ?: $conv['wa_id']), 'inbox');
?>
<div class="chat-shell has-list-pane" data-conversation-id="<?= (int)$conv['id'] ?>" data-user-role="<?= e((string)($current_user['role'] ?? 'agent')) ?>">

  <!-- Desktop list pane: the inbox view this chat came from, so the next
       chat is one click away. Hidden below 1100px, where Back is used. -->
  <aside class="chat-list-pane" aria-label="Conversations"
         data-poll-scope="inbox" data-poll-quiet="1"
         data-filter="<?= e($ctx['filter']) ?>"
         data-q="<?= e($ctx['q']) ?>"
         data-department-id="<?= (int)$ctx['department_id'] ?>"
         data-tag-id="<?= (int)$ctx['tag_id'] ?>"
         data-assignee-id="<?= (int)$ctx['assignee_id'] ?>"
         data-active-conv="<?= (int)$conv['id'] ?>">
    <div class="chat-list-head">
      <strong><?= e(inbox_filter_label($ctx['filter'])) ?></strong>
      <?php if ($ctx['q'] !== ''): ?><span class="muted small">“<?= e($ctx['q']) ?>”</span><?php endif; ?>
      <a class="chat-list-change" href="/inbox/index.php<?= $ctxQs !== '' ? '?' . e($ctxQs) : '' ?>">Change view</a>
    </div>
    <div class="chat-list-rows" id="inbox-list">
      <?php if (!$listData['conversations']): ?>
        <?= inbox_empty_state_html($ctx) ?>
      <?php endif; ?>
      <?php foreach ($listData['conversations'] as $lc): ?>
        <?= inbox_row_html($lc, $listData['tags_by_conv'][(int)$lc['id']] ?? [], $ctxQs) ?>
      <?php endforeach; ?>
    </div>
  </aside>

  <section class="chat-main">
    <header class="chat-header">
      <a class="chat-back" href="/inbox/index.php<?= $ctxQs !== '' ? '?' . e($ctxQs) : '' ?>" aria-label="Back to inbox">
        <?= ui_icon('arrow-left') ?><span class="chat-back-label">Inbox</span>
      </a>
      <div class="chat-title">
        <div class="chat-title-row">
          <strong id="chat-header-name"><?= e($conv['display_name'] ?: $conv['profile_name'] ?: $conv['wa_id']) ?></strong>
          <span class="muted chat-phone">+<?= e($conv['wa_id']) ?></span>
          <?php if (!empty($conv['channel_name'])): ?>
            <span class="chat-channel-badge"
                  title="This conversation is on <?= e((string)$conv['channel_name']) ?><?= !empty($conv['channel_phone']) ? ' (' . e((string)$conv['channel_phone']) . ')' : '' ?>">
              via <?= e((string)$conv['channel_name']) ?>
            </span>
          <?php endif; ?>
        </div>
        <div class="chat-meta-row">
          <?= status_badge($conv['status']) ?>
          <span class="chat-chip<?= empty($conv['assigned_user_id']) ? ' chat-chip-warn' : '' ?>">
            <?= ui_icon('user', 13) ?>
            <?= empty($conv['assigned_user_id']) ? 'Unassigned' : ($isMine ? 'Assigned to you' : 'Assigned to ' . e((string)$conv['agent_name'])) ?>
          </span>
          <?php if ($priority === 'high' || $priority === 'urgent'): ?>
            <span class="chat-chip chat-chip-priority-<?= e($priority) ?>"><?= $priority === 'urgent' ? 'Urgent' : 'High priority' ?></span>
          <?php endif; ?>
          <?php if ($enforceWindow && $conv['status'] !== 'closed'): ?>
            <?php if ($windowOpen && $windowEnd > 0): ?>
              <span class="window-pill<?= ($windowEnd - time()) < 3600 ? ' window-pill-soon' : '' ?>" id="window-pill"
                    data-expires="<?= $windowEnd ?>" data-now="<?= time() ?>"
                    title="WhatsApp lets you send free-text replies for 24 hours after the customer's last message.">
                <?= ui_icon('clock', 13) ?> <span class="window-pill-text">Reply window: <?= e(chat_time_left($windowEnd)) ?> left</span>
              </span>
            <?php else: ?>
              <span class="window-pill window-pill-closed" title="The 24-hour reply window has closed. Only an approved template can be sent.">
                <?= ui_icon('clock', 13) ?> Reply window closed: template only
              </span>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
      <div class="chat-quick">
        <?php if ($canTake): ?>
          <form class="conv-action-form" data-action="assign">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="assign">
            <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
            <input type="hidden" name="assigned_user_id" value="<?= (int)$current_user['id'] ?>">
            <button class="btn btn-sm btn-primary" type="submit"><?= ui_icon('hand', 15) ?> Assign to me</button>
          </form>
        <?php endif; ?>
        <?php if ($conv['status'] === 'open' || $conv['status'] === 'escalated'): ?>
          <form class="conv-action-form chat-quick-secondary" data-action="change_status">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="change_status">
            <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
            <input type="hidden" name="status" value="pending">
            <button class="btn btn-sm" type="submit" title="Waiting on the customer or a teammate">Mark pending</button>
          </form>
        <?php endif; ?>
        <form class="conv-action-form" data-action="change_status">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="change_status">
          <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
          <?php if ($conv['status'] === 'closed'): ?>
            <input type="hidden" name="status" value="open">
            <button class="btn btn-sm" type="submit">Reopen</button>
          <?php else: ?>
            <input type="hidden" name="status" value="closed">
            <button class="btn btn-sm" type="submit"><?= ui_icon('check', 15) ?> Close chat</button>
          <?php endif; ?>
        </form>
        <button type="button" class="chat-side-toggle" id="chat-side-toggle" aria-label="Conversation details" title="Conversation details"><?= ui_icon('info', 20) ?></button>
      </div>
    </header>

    <?php
      // "🤖 AI is handling this — Take over" banner.
      // Shows only when AI is actually active for THIS conversation:
      //   - workspace has AI enabled
      //   - a mode that can auto-reply is on (always_on OR first_touch)
      //   - conversation is open (not closed)
      //   - no agent is assigned yet
      //   - at least one AI-sent message already exists (so we don't
      //     surface the banner on a brand-new chat where the AI hasn't
      //     actually stepped in — avoids false alarms on manual chats
      //     inside an AI-enabled workspace)
      $aiActive = !empty($company['ai_enabled'])
               && (!empty($company['ai_always_on']) || !empty($company['ai_first_touch']))
               && empty($conv['assigned_user_id'])
               && $conv['status'] !== 'closed';
      $aiHasReplied = false;
      if ($aiActive) {
          foreach ($messages as $m) {
              if (($m['sender_type'] ?? '') === 'ai') { $aiHasReplied = true; break; }
          }
      }

      // Impersonating platform admins aren't a real user in this
      // workspace — the assign endpoint would reject their id with
      // "Target user invalid". Verify the current user actually exists
      // in this workspace's users table before offering "Take over"; if
      // not, show a "Pause AI" variant that just unassigns / prompts to
      // assign a real agent from the sidebar dropdown.
      $currentUserInWorkspace = false;
      if ($aiActive && $aiHasReplied) {
          $chk = $db->prepare('SELECT 1 FROM users WHERE id = ? AND company_id = ? AND status = "active" LIMIT 1');
          $chk->execute([(int)$current_user['id'], (int)$conv['company_id']]);
          $currentUserInWorkspace = (bool)$chk->fetchColumn();
      }
    ?>
    <?php if ($aiActive && $aiHasReplied && $currentUserInWorkspace): ?>
      <div class="ai-takeover-banner" id="ai-takeover-banner">
        <div class="ai-takeover-icon"><?= ui_icon('sparkles', 22) ?></div>
        <div class="ai-takeover-text">
          <strong>AI is handling this conversation.</strong>
          <span class="muted small">
            Click <em>Take over</em> to stop the AI and reply yourself — it won't touch this thread again until you unassign it.
          </span>
        </div>
        <form method="post" action="/api/conversation_action.php" class="conv-action-form m-0" data-action="assign">
          <?= csrf_field() ?>
          <input type="hidden" name="action"           value="assign">
          <input type="hidden" name="conversation_id"  value="<?= (int)$conv['id'] ?>">
          <input type="hidden" name="assigned_user_id" value="<?= (int)$current_user['id'] ?>">
          <button class="btn btn-primary btn-sm" type="submit"><?= ui_icon('hand', 15) ?> Take over</button>
        </form>
      </div>
    <?php elseif ($aiActive && $aiHasReplied): ?>
      <div class="ai-takeover-banner" id="ai-takeover-banner">
        <div class="ai-takeover-icon"><?= ui_icon('sparkles', 22) ?></div>
        <div class="ai-takeover-text">
          <strong>AI is handling this conversation.</strong>
          <span class="muted small">
            You're viewing as platform admin — use the <em>Assigned</em> dropdown in the sidebar to hand this off to a workspace agent.
          </span>
        </div>
      </div>
    <?php endif; ?>

    <?php $lastMsgId = $messages ? (int)end($messages)['id'] : 0; ?>
    <div class="chat-stream" id="chat-stream" data-last-msg-id="<?= $lastMsgId ?>">
      <?php foreach ($messages as $m): ?>
        <?= message_bubble_html($m) ?>
      <?php endforeach; ?>
    </div>

    <footer class="chat-composer">
      <?php
        // Build a JSON-safe templates payload for the front end.
        $tplPayload = array_map(function ($t) {
            preg_match_all('/\{\{(\d+)\}\}/', (string)$t['body_text'], $m);
            $count = $m[1] ? max(array_map('intval', $m[1])) : 0;
            return [
                'id'       => (int)$t['id'],
                'name'     => $t['template_name'],
                'language' => $t['language'],
                'body'     => $t['body_text'],
                'vars'     => $count,
            ];
        }, $templates);
      ?>

      <?php if ($conv['status'] === 'closed'): ?>
        <div class="composer-locked">Conversation is closed. Reopen to send messages.</div>
      <?php elseif (!$windowOpen): ?>
        <div class="composer-locked">
          <strong>24-hour reply window expired.</strong>
          Free-text replies are blocked by Meta. Send an approved template message instead.
          <?php if (!$templates): ?>
            <p class="muted small">No approved templates yet. Add some in Admin → Templates.</p>
          <?php endif; ?>
        </div>
        <?php if ($templates): ?>
          <form id="template-form" class="composer-form" data-templates='<?= e(json_encode($tplPayload, JSON_UNESCAPED_UNICODE)) ?>'>
            <?= csrf_field() ?>
            <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
            <select name="template_id" id="template-picker" required>
              <option value="">Choose template…</option>
              <?php foreach ($templates as $t): ?>
                <option value="<?= (int)$t['id'] ?>"><?= e($t['template_name']) ?> (<?= e($t['language']) ?>)</option>
              <?php endforeach; ?>
            </select>
            <div id="template-vars" class="template-vars"></div>
            <div id="template-preview" class="template-preview muted small"></div>
            <div class="composer-actions">
              <span class="muted small" id="template-status"></span>
              <button class="btn btn-primary" type="submit">Send template</button>
            </div>
          </form>
        <?php endif; ?>
      <?php else: ?>
        <?php $aiEnabled = !empty($company['ai_enabled']); $aiAuto = !empty($company['ai_auto_suggest']); ?>
        <form id="composer-form" class="composer-form"
              data-ai-enabled="<?= $aiEnabled ? '1' : '0' ?>"
              data-ai-auto="<?= $aiAuto ? '1' : '0' ?>">
          <?= csrf_field() ?>
          <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
          <?php if ($aiEnabled): ?>
            <div id="ai-draft" class="ai-draft hidden">
              <div class="ai-draft-head">
                <strong><?= ui_icon('sparkles', 15) ?> AI suggested reply</strong>
                <span class="muted small" id="ai-draft-meta"></span>
              </div>
              <div class="ai-draft-body" id="ai-draft-body"></div>
              <div class="ai-draft-actions">
                <button type="button" class="btn btn-sm btn-primary" id="ai-draft-use">Use this</button>
                <button type="button" class="btn btn-sm" id="ai-draft-regen">Regenerate</button>
                <button type="button" class="btn btn-sm" id="ai-draft-dismiss">Dismiss</button>
              </div>
            </div>
          <?php endif; ?>
          <div class="composer-input-wrap">
            <!-- Saved replies picker: opens when the reply starts with "/"
                 or from the Saved replies button. Filled by app.js. -->
            <div class="saved-reply-pop hidden" id="saved-reply-pop" role="listbox" aria-label="Saved replies"></div>
            <textarea name="message_text" id="composer-text" rows="1" maxlength="4000"
                      data-contact-name="<?= e((string)($conv['display_name'] ?: $conv['profile_name'] ?: '')) ?>"
                      aria-label="Reply to the customer"
                      placeholder="Type a reply, or / for saved replies"></textarea>
          </div>
          <div class="composer-actions">
            <div class="composer-extras">
              <?php if ($aiEnabled): ?>
                <button type="button" class="btn btn-sm btn-icon" id="ai-suggest-btn" title="AI draft for the customer's last message" aria-label="AI draft"><?= ui_icon('sparkles', 17) ?> <span class="btn-label">AI draft</span></button>
              <?php endif; ?>
              <button type="button" class="btn btn-sm btn-icon" id="saved-reply-btn" title="Saved replies (or type / in the box)" aria-label="Saved replies"><?= ui_icon('bolt', 17) ?> <span class="btn-label">Saved replies</span></button>
              <?php if ($templates && $supportsTemplates): ?>
                <button type="button" class="btn btn-sm btn-icon" id="open-template-picker" title="Send a template message" aria-label="Send template"><?= ui_icon('template', 17) ?> <span class="btn-label">Template</span></button>
              <?php endif; ?>
              <label class="btn btn-sm btn-icon" for="media-input" title="Attach a photo, video or file" aria-label="Attach a file"><?= ui_icon('paperclip', 17) ?> <span class="btn-label">Attach</span></label>
              <input type="file" id="media-input" name="media" hidden
                     accept="image/*,video/*,audio/*,application/pdf,.doc,.docx,.xls,.xlsx,.txt,.zip">
              <button type="button" class="btn btn-sm btn-icon" id="voice-record-btn"
                      title="Record a voice message" aria-label="Record a voice message"><?= ui_icon('mic', 17) ?> <span class="btn-label">Record</span></button>
              <span class="muted small" id="media-status"></span>
            </div>
            <div class="composer-send">
              <span class="muted small composer-hint" id="composer-hint">Enter to send · Shift+Enter for a new line</span>
              <span class="muted small" id="composer-status"></span>
              <button class="btn btn-primary" type="submit"><?= ui_icon('send', 15) ?> Send</button>
            </div>
          </div>
        </form>

        <?php if ($templates && $supportsTemplates): ?>
          <form id="template-form" class="composer-form hidden" data-templates='<?= e(json_encode($tplPayload, JSON_UNESCAPED_UNICODE)) ?>'>
            <?= csrf_field() ?>
            <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
            <div class="template-head">
              <strong>Send approved template</strong>
              <button type="button" class="btn btn-sm" id="close-template-picker">Cancel</button>
            </div>
            <select name="template_id" id="template-picker" required>
              <option value="">Choose template…</option>
              <?php foreach ($templates as $t): ?>
                <option value="<?= (int)$t['id'] ?>"><?= e($t['template_name']) ?> (<?= e($t['language']) ?>)</option>
              <?php endforeach; ?>
            </select>
            <div id="template-vars" class="template-vars"></div>
            <div id="template-preview" class="template-preview muted small"></div>
            <div class="composer-actions">
              <span class="muted small" id="template-status"></span>
              <button class="btn btn-primary" type="submit">Send template</button>
            </div>
          </form>
        <?php endif; ?>
      <?php endif; ?>
    </footer>
  </section>

  <aside class="chat-side" id="chat-side">
    <button type="button" class="chat-side-close" id="chat-side-close" aria-label="Close"><?= ui_icon('x', 22) ?></button>
    <div class="side-section">
      <h3>Customer</h3>
      <form class="contact-rename-form" id="contact-rename-form">
        <?= csrf_field() ?>
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <label for="contact-rename-input" class="kv-label">Name</label>
        <div class="contact-rename-row">
          <input type="text" id="contact-rename-input" name="display_name"
                 value="<?= e((string)($conv['display_name'] ?? '')) ?>"
                 maxlength="190"
                 placeholder="<?= e((string)($conv['profile_name'] ?: $conv['wa_id'])) ?>"
                 autocomplete="off">
          <button type="submit" class="btn btn-sm" id="contact-rename-save">Save</button>
        </div>
        <div class="muted small" id="contact-rename-hint">
          <?php if (!empty($conv['profile_name']) && (string)$conv['profile_name'] !== (string)$conv['display_name']): ?>
            WhatsApp shows this contact as <em><?= e($conv['profile_name']) ?></em>.
          <?php else: ?>
            Overrides what WhatsApp shows. Leave blank to fall back to the profile name.
          <?php endif; ?>
        </div>
      </form>
      <?php $isLidContact = !empty($conv['contact_wa_lid']); ?>
      <div class="kv">
        <span>WhatsApp ID</span>
        <strong>
          <?php if ($isLidContact): ?>
            <span class="lid-badge" title="This customer uses WhatsApp's privacy ID. Meta hides their real phone number, so you can't broadcast or SMS them. Ask for their number in the chat if you need it.">
              <?= ui_icon('lock', 12) ?> Number hidden by WhatsApp
            </span><br>
          <?php endif; ?>
          <span class="<?= $isLidContact ? 'lid-id' : '' ?>">
            <?= $isLidContact ? '' : '+' ?><?= e($conv['wa_id']) ?>
          </span>
        </strong>
      </div>
      <?php if ($isLidContact): ?>
        <div class="side-note side-note-warn">
          Replies work normally, but this customer <strong>can't be broadcast to</strong>. If you know their real number, use <strong>Merge</strong> below to combine the two records.
        </div>
      <?php endif; ?>
      <?php if (!empty($conv['channel_name'])): ?>
        <div class="kv">
          <span>Channel</span>
          <strong>
            <?= e((string)$conv['channel_name']) ?>
            <?php if (!empty($conv['channel_phone'])): ?>
              <br><span class="muted small">+<?= e(ltrim((string)$conv['channel_phone'], '+')) ?></span>
            <?php endif; ?>
          </strong>
        </div>
      <?php endif; ?>

      <?php if (in_array($current_user['role'] ?? 'agent', ['super_admin', 'manager'], true)): ?>
        <!-- Merge-contacts button — opens a modal to pick a target contact.
             Especially useful for LID phantom + real-phone duplicate cases,
             but also handles any manual dedup. -->
        <div class="side-row">
          <button type="button" class="btn btn-sm" id="merge-contact-btn"
                  data-source-id="<?= (int)$conv['contact_id'] ?>"
                  data-source-name="<?= e((string)($conv['display_name'] ?: $conv['profile_name'] ?: $conv['wa_id'])) ?>"
                  title="Merge this contact into another one (moves all messages + conversations)">
            <?= ui_icon('merge', 15) ?> Merge into another contact…
          </button>
        </div>
      <?php endif; ?>

      <?php
        $branchList = $db->prepare(
            'SELECT id, name FROM branches WHERE company_id = ? AND status = "active" ORDER BY name'
        );
        $branchList->execute([$companyId]);
        $branchList = $branchList->fetchAll();
      ?>
      <?php if ($branchList): ?>
        <form class="contact-branch-form side-row" id="contact-branch-form">
          <?= csrf_field() ?>
          <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
          <label for="contact-branch-select" class="kv-label">Branch</label>
          <div class="contact-rename-row">
            <select id="contact-branch-select" name="branch_id" class="flex-1">
              <option value="0"><?= empty($conv['contact_branch_id']) ? '— None —' : '— Remove branch —' ?></option>
              <?php foreach ($branchList as $b): ?>
                <option value="<?= (int)$b['id'] ?>" <?= (int)$b['id'] === (int)($conv['contact_branch_id'] ?? 0) ? 'selected' : '' ?>>
                  <?= e($b['name']) ?>
                </option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-sm" id="contact-branch-save">Save</button>
          </div>
          <div class="muted small" id="contact-branch-hint">
            Which office / business unit owns this customer.
          </div>
        </form>
      <?php endif; ?>
      <div class="kv"><span>Last customer msg</span><strong><?= e(fmt_dt($conv['last_customer_message_at'])) ?></strong></div>
      <div class="kv"><span>Window expires</span>
        <strong><?= e(fmt_dt($conv['service_window_expires_at'])) ?></strong>
      </div>
    </div>

    <div class="side-section">
      <h3>Assignment</h3>
      <form class="conv-action-form" data-action="assign" data-autosave="1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="assign">
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <?php if (user_can_assign($current_user)): ?>
          <label class="kv-label" for="side-assignee">Assigned to</label>
          <select name="assigned_user_id" id="side-assignee">
            <option value="0">— Unassigned —</option>
            <?php foreach ($agents as $a): ?>
              <option value="<?= (int)$a['id'] ?>" <?= ((int)$conv['assigned_user_id'] === (int)$a['id']) ? 'selected' : '' ?>>
                <?= e($a['name']) ?> (<?= e(role_label($a['role'])) ?>)
              </option>
            <?php endforeach; ?>
          </select>
          <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
        <?php else: ?>
          <div class="muted small">Assigned to: <?= e($conv['agent_name'] ?: 'Unassigned') ?></div>
          <?php if (empty($conv['assigned_user_id']) || (int)$conv['assigned_user_id'] === (int)$current_user['id']): ?>
            <input type="hidden" name="assigned_user_id" value="<?= (int)$current_user['id'] ?>">
            <button class="btn btn-sm" type="submit">Assign to me</button>
          <?php endif; ?>
        <?php endif; ?>
      </form>

      <?php if (user_can_assign($current_user)): ?>
      <form class="conv-action-form" data-action="change_department" data-autosave="1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="change_department">
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <label class="kv-label" for="side-department">Department</label>
        <select name="department_id" id="side-department">
          <option value="0">— None —</option>
          <?php foreach ($departments as $d): ?>
            <option value="<?= (int)$d['id'] ?>" <?= ((int)$conv['department_id'] === (int)$d['id']) ? 'selected' : '' ?>>
              <?= e($d['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
      </form>
      <?php endif; ?>
    </div>

    <div class="side-section">
      <h3>Status and priority</h3>
      <form class="conv-action-form" data-action="change_status" data-autosave="1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="change_status">
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <label class="kv-label" for="side-status">Status</label>
        <select name="status" id="side-status">
          <?php foreach (['open','pending','escalated','closed'] as $st): ?>
            <option value="<?= $st ?>" <?= $conv['status'] === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
          <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-sm" type="submit">Update</button></noscript>
      </form>
      <form class="conv-action-form" data-action="set_priority" data-autosave="1">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="set_priority">
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <label class="kv-label" for="side-priority">Priority</label>
        <select name="priority" id="side-priority">
          <?php foreach (['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'] as $pv => $pl): ?>
            <option value="<?= $pv ?>" <?= $priority === $pv ? 'selected' : '' ?>><?= $pl ?></option>
          <?php endforeach; ?>
        </select>
        <noscript><button class="btn btn-sm" type="submit">Update</button></noscript>
      </form>
    </div>

    <div class="side-section">
      <h3>Tags</h3>
      <div class="tag-list" id="tag-list" data-conversation-id="<?= (int)$conv['id'] ?>">
        <?php foreach ($tagsAttached as $t): ?>
          <span class="tag-chip" data-tag-id="<?= (int)$t['id'] ?>" style="background: <?= e($t['color']) ?>">
            <?= e($t['name']) ?>
            <button type="button" class="tag-chip-x" aria-label="Remove tag" title="Remove">&times;</button>
          </span>
        <?php endforeach; ?>
        <?php if (!$tagsAttached): ?>
          <span class="muted small" data-empty>No tags yet.</span>
        <?php endif; ?>
      </div>
      <?php if ($tagsAll): ?>
        <form class="tag-add-form" id="tag-add-form" data-conversation-id="<?= (int)$conv['id'] ?>">
          <?= csrf_field() ?>
          <select name="tag_id">
            <option value="">+ Add tag…</option>
            <?php foreach ($tagsAll as $t): if (in_array((int)$t['id'], $attachedIds, true)) continue; ?>
              <option value="<?= (int)$t['id'] ?>" data-color="<?= e($t['color']) ?>" data-name="<?= e($t['name']) ?>">
                <?= e($t['name']) ?>
              </option>
            <?php endforeach; ?>
          </select>
          <button class="btn btn-sm" type="submit">Add</button>
        </form>
      <?php else: ?>
        <p class="muted small">No tags configured. Create them in Admin → Tags.</p>
      <?php endif; ?>
    </div>

    <?php if (!empty($company['ai_enabled'])): ?>
    <div class="side-section">
      <h3>Handover summary</h3>
      <p class="muted small">AI-generated summary so a teammate can pick up cleanly.</p>
      <button type="button" class="btn btn-sm" id="summarize-btn" data-conversation-id="<?= (int)$conv['id'] ?>">
        <?= ui_icon('sparkles', 15) ?> Generate summary
      </button>
      <div id="summary-box" class="summary-box hidden">
        <div class="summary-text" id="summary-text"></div>
        <div class="summary-meta muted small" id="summary-meta"></div>
        <div class="summary-actions">
          <button type="button" class="btn btn-sm btn-primary" id="summary-save">Save as note</button>
          <button type="button" class="btn btn-sm" id="summary-copy">Copy</button>
          <button type="button" class="btn btn-sm" id="summary-regen">Regenerate</button>
          <button type="button" class="btn btn-sm" id="summary-dismiss">Dismiss</button>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($fnbOrders): ?>
      <?php
        // F&B order pages require manager / super admin; agents see the
        // list but without links they can't open.
        $canOpenFnb = in_array($current_user['role'] ?? 'agent', ['super_admin', 'manager'], true);
        $orderCurrency = platform_setting('pricing_currency', 'RM');
        $statusColor = [
          'new'        => ['bg' => '#fef3c7', 'fg' => '#78350f', 'label' => 'New'],
          'confirmed'  => ['bg' => '#dbeafe', 'fg' => '#1e3a8a', 'label' => 'Confirmed'],
          'processing' => ['bg' => '#e0e7ff', 'fg' => '#3730a3', 'label' => 'Processing'],
          'completed'  => ['bg' => '#dcfce7', 'fg' => '#14532d', 'label' => 'Completed'],
          'cancelled'  => ['bg' => '#fee2e2', 'fg' => '#991b1b', 'label' => 'Cancelled'],
        ];
      ?>
      <div class="side-section">
        <h3>F&amp;B orders from this customer <small class="muted">(<?= count($fnbOrders) ?>)</small></h3>
        <div class="fnb-order-list">
          <?php foreach ($fnbOrders as $o):
            $s = $statusColor[$o['status']] ?? ['bg' => '#f1f5f9', 'fg' => '#334155', 'label' => ucfirst((string)$o['status'])];
          ?>
            <?php if ($canOpenFnb): ?>
            <a class="fnb-order-card" href="/admin/fnb_order_view.php?id=<?= (int)$o['id'] ?>"
               title="Open the order">
            <?php else: ?>
            <div class="fnb-order-card">
            <?php endif; ?>
              <div class="fnb-order-top">
                <strong>#<?= e((string)$o['order_number']) ?></strong>
                <span class="fnb-order-status" style="--bg: <?= e($s['bg']) ?>; --fg: <?= e($s['fg']) ?>;">
                  <?= e($s['label']) ?>
                </span>
              </div>
              <div class="muted small fnb-order-meta">
                <?= e($orderCurrency) ?> <?= number_format((float)$o['total'], 2) ?>
                · <?= e((string)$o['order_type']) ?>
                · <?= e(fmt_dt($o['created_at'], 'M j, H:i')) ?>
              </div>
            <?= $canOpenFnb ? '</a>' : '</div>' ?>
          <?php endforeach; ?>
        </div>
        <?php if ($canOpenFnb): ?>
        <div class="side-row">
          <a class="btn btn-sm btn-block" href="/admin/fnb_orders.php">Open all F&amp;B orders</a>
        </div>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="side-section">
      <h3>Internal notes</h3>
      <ul class="note-list">
        <?php if (!$notes): ?>
          <li class="muted small">No notes yet.</li>
        <?php endif; ?>
        <?php foreach ($notes as $n): ?>
          <li>
            <div class="note-meta">
              <strong><?= e($n['user_name']) ?></strong>
              <span class="muted small"><?= e(fmt_dt($n['created_at'])) ?></span>
            </div>
            <div class="note-body"><?php
              // Escape first, then linkify /admin/... paths and http(s):// URLs
              // so system-generated notes (e.g. F&B order creation) have a
              // clickable "View →" link right in the note body.
              $safe = nl2br(e($n['note_text']));
              $safe = preg_replace_callback(
                  '#((?:https?://|/admin/|/inbox/)[^\s<]+)#',
                  fn($m) => '<a class="note-link" href="' . $m[1] . '">' . $m[1] . '</a>',
                  $safe
              );
              echo $safe;
            ?></div>
          </li>
        <?php endforeach; ?>
      </ul>
      <form class="conv-action-form" data-action="add_note">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add_note">
        <input type="hidden" name="conversation_id" value="<?= (int)$conv['id'] ?>">
        <textarea name="note_text" rows="2" placeholder="Add an internal note (not visible to customer)"></textarea>
        <button class="btn btn-sm" type="submit">Add note</button>
      </form>
    </div>
  </aside>

</div>
<?php layout_end(); ?>
