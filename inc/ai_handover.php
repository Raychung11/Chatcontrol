<?php
/**
 * AI handover: when the AI must stop, and how the team hears about it.
 *
 * A chat is paused for the AI in two cases, kept in
 * conversations.ai_paused_reason (sql/migration_phase69.sql):
 *
 *   customer_asked  The customer asked for a person: one of the workspace's
 *                   handover words, or the AI itself noticed (for example
 *                   the customer said yes to its offer of a person). The
 *                   team is alerted once, and the customer gets one short
 *                   automatic line so they aren't left with silence. Ends
 *                   when someone replies.
 *   staff_replied   Someone on the team replied, from the inbox or from the
 *                   phone the number is on.
 *
 * The AI stays quiet until someone presses "Turn AI back on" or the chat is
 * closed (the customer's next message then opens a new chat).
 *
 * Only the AI's own replies stop. Keyword replies and flows are scripts the
 * owner wrote, so they keep working as they did.
 *
 * Before the migration has run, nothing here can be saved: the AI then only
 * skips the message that asks for a person, as it did before.
 */

require_once __DIR__ . '/helpers.php';

const AI_PAUSE_ASKED  = 'customer_asked';
const AI_PAUSE_STAFF  = 'staff_replied';

/** What the AI puts in front of its reply when the customer wants a person. */
const AI_HANDOVER_MARKER = '[[HANDOVER]]';

/**
 * Handover words used when a workspace hasn't saved its own list
 * (AI assistant > When should the AI reply by itself?).
 * English, then Malay, then Chinese. See ai_handover_match() for matching.
 */
const AI_DEFAULT_ESCALATION_PHRASES =
    'human,agent,manager,representative,real person,live person,'
  . 'talk to someone,speak to someone,talk to a person,speak to a person,'
  . 'refund,complaint,cancel,broken,scam,'
  . 'angry,disappointed,lawsuit,legal,sue you,emergency,urgent,asap,'
  . 'manusia,orang sebenar,orang betul,cakap dengan orang,cakap dgn orang,cakap dgn org,'
  . 'cakap dengan staf,cakap dgn staf,ejen,wakil,pengurus,aduan,komplen,'
  . 'bayaran balik,pulangkan duit,batal,rosak,tipu,penipu,marah,kecewa,peguam,saman,kecemasan,'
  . '真人,转人工,轉人工,找人工,人工客服,人工服务,人工服務,找客服,经理,經理,投诉,投訴,'
  . '退款,退钱,退錢,取消,坏了,壞了,骗子,騙子,诈骗,詐騙,生气,生氣,失望,律师,律師,紧急,緊急';

/**
 * What the customer gets when one of those words pauses the AI, in the
 * language they wrote. A workspace can save its own text instead, or switch
 * this off (companies.ai_handover_reply, ai_handover_reply_on).
 */
const AI_HANDOVER_REPLIES = [
    'en' => 'Thanks for your message. Our team will reply to you here.',
    'ms' => 'Terima kasih atas mesej anda. Pasukan kami akan membalas anda di sini.',
    'zh' => '感谢您的留言，我们的团队会在这里回复您。',
];

/** Kept on the message row, so the closed message isn't mistaken for sent. */
const AI_HANDOVER_REPLY_TAG = 'handover_reply';

// ---------------------------------------------------------------------
// Matching the customer's words
// ---------------------------------------------------------------------

/** The workspace's own list, or the default one, as lowercase phrases. */
function ai_handover_phrases(array $company): array
{
    $raw = trim((string)($company['ai_escalation_phrases'] ?? '')) ?: AI_DEFAULT_ESCALATION_PHRASES;
    // Chinese keyboards type "，" and "、", so accept those between words too.
    $parts = preg_split('/[,，、;；\r\n]+/u', $raw) ?: [];
    return array_values(array_unique(array_filter(
        array_map(fn($p) => mb_strtolower(trim($p)), $parts),
        fn($p) => $p !== ''
    )));
}

/**
 * The first handover phrase found in the message, or null.
 *
 * A match pauses the whole chat, so a phrase has to start where a word
 * starts: "sue" is not in "issue". It may run on, so "refund" also finds
 * "refunded" and "refunds", except for words of 3 letters or fewer, which
 * must match whole. Chinese, Japanese and Thai don't put spaces between
 * words, so there a phrase matches anywhere.
 */
function ai_handover_match(array $company, string $text): ?string
{
    $text = mb_strtolower(trim($text));
    if ($text === '') return null;

    foreach (ai_handover_phrases($company) as $phrase) {
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}]/u', $phrase)) {
            if (str_contains($text, $phrase)) return $phrase;
            continue;
        }
        $words   = implode('\s+', array_map(fn($w) => preg_quote($w, '/'), preg_split('/\s+/u', $phrase)));
        $pattern = '/(?<![\p{L}\p{N}])' . $words . (mb_strlen($phrase) <= 3 ? '(?![\p{L}\p{N}])' : '') . '/u';
        if (@preg_match($pattern, $text) === 1) return $phrase;
    }
    return null;
}

// ---------------------------------------------------------------------
// The pause itself
// ---------------------------------------------------------------------

/** Has sql/migration_phase69.sql been run? Checked once per request. */
function ai_handover_ready(): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $ready = (bool)aiserve_db()->query(
                "SHOW COLUMNS FROM conversations LIKE 'ai\\_paused\\_reason'"
            )->fetch();
        } catch (Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Is the AI set to answer customers by itself in this workspace? */
function ai_auto_reply_on(array $company): bool
{
    return !empty($company['ai_enabled'])
        && (!empty($company['ai_always_on']) || !empty($company['ai_first_touch']));
}

/**
 * Pause the AI in one chat. Returns true when this call changed the reason,
 * so two messages arriving together raise one alert, not two.
 */
function ai_handover_pause(int $companyId, int $conversationId, string $reason, ?int $userId = null, string $detail = ''): bool
{
    if (!ai_handover_ready()) return false;
    try {
        $upd = aiserve_db()->prepare(
            'UPDATE conversations
             SET ai_paused_at = NOW(), ai_paused_reason = ?
             WHERE id = ? AND company_id = ?
               AND (ai_paused_reason IS NULL OR ai_paused_reason <> ?)'
        );
        $upd->execute([$reason, $conversationId, $companyId, $reason]);
        if ($upd->rowCount() === 0) return false;
        log_activity($companyId, $userId, 'ai_paused', 'conversation', $conversationId,
            'reason=' . $reason . ($detail !== '' ? ' ' . mb_substr($detail, 0, 150) : ''));

        // Phase 1B hook: if this workspace is managed (ai_managed or
        // full_managed_ops), open a service_case so the handover shows
        // up in the Operations Centre queues. No-op for classic SaaS
        // tenants — they never get cases. Best-effort: never let a
        // case-create failure block the existing pause behaviour.
        try {
            $co = aiserve_db()->prepare('SELECT service_mode FROM companies WHERE id = ? LIMIT 1');
            $co->execute([$companyId]);
            $mode = (string)$co->fetchColumn();
            if (in_array($mode, ['ai_managed', 'full_managed_ops'], true)
                && file_exists(__DIR__ . '/ops_center.php')) {
                require_once __DIR__ . '/ops_center.php';
                case_open($companyId, $conversationId, [
                    'escalation_reason' => $reason,
                    'ai_summary'        => $detail !== '' ? mb_substr($detail, 0, 1000) : null,
                    'priority'          => $reason === 'customer_asked' ? 'high' : 'normal',
                    'category'          => 'ai_handover',
                    'title'             => 'Handover: ' . $reason,
                    'created_by_user_id'=> $userId ?: null,
                ]);
            }
        } catch (Throwable $e) {
            error_log('[AiServe ai_handover_pause case_open] ' . $e->getMessage());
        }

        return true;
    } catch (Throwable $e) {
        error_log('[ai_handover_pause] ' . $e->getMessage());
        return false;
    }
}

/** Let the AI answer this chat again, from the customer's next message. */
function ai_handover_resume(int $companyId, int $conversationId, ?int $userId, string $why): void
{
    if (!ai_handover_ready()) return;
    $upd = aiserve_db()->prepare(
        'UPDATE conversations SET ai_paused_at = NULL, ai_paused_reason = NULL
         WHERE id = ? AND company_id = ? AND ai_paused_reason IS NOT NULL'
    );
    $upd->execute([$conversationId, $companyId]);
    if ($upd->rowCount() > 0) {
        log_activity($companyId, $userId, 'ai_resumed', 'conversation', $conversationId, $why);
    }
}

/**
 * Why the AI must not send in this chat right now, or null when it may.
 * Writing a reply takes the AI a few seconds, so this is asked again just
 * before sending: a teammate may have replied or taken the chat meanwhile.
 */
function ai_handover_blocked(int $conversationId): ?string
{
    $stmt = aiserve_db()->prepare('SELECT * FROM conversations WHERE id = ? LIMIT 1');
    $stmt->execute([$conversationId]);
    $c = $stmt->fetch();
    if (!$c) return 'chat_gone';
    if (!empty($c['assigned_user_id'])) return 'assigned';
    if (!empty($c['ai_paused_reason'])) return 'paused_' . $c['ai_paused_reason'];
    return null;
}

// ---------------------------------------------------------------------
// What starts a pause
// ---------------------------------------------------------------------

/**
 * Called by the webhooks for each customer message, right after it is
 * stored. Returns true when the message asked for a person and the team
 * will get the handover alert, so the caller can leave out the ordinary
 * "new message" one.
 */
function ai_handover_on_inbound(array $company, int $conversationId, string $text, int $messageId): bool
{
    if (!ai_auto_reply_on($company)) return false;
    $phrase = ai_handover_match($company, $text);
    if ($phrase === null) return false;
    // Someone already has this chat: they are answering, so no automatic line.
    $teamHasIt = ai_handover_blocked($conversationId) !== null;
    if (!ai_handover_pause((int)$company['id'], $conversationId, AI_PAUSE_ASKED, null, 'word=' . $phrase)) return false;
    ai_handover_alert_later($conversationId);
    if (!$teamHasIt) ai_handover_reply_later($conversationId, $messageId);
    return true;
}

/**
 * Someone on the team replied. $userId is null for a reply typed on the
 * phone, where the inbox can't tell who it was.
 */
function ai_handover_on_staff_reply(int $companyId, int $conversationId, ?int $userId, string $how = 'inbox'): void
{
    if (!ai_handover_ready()) return;
    try {
        $db = aiserve_db();
        $s  = $db->prepare('SELECT ai_enabled, ai_always_on, ai_first_touch FROM companies WHERE id = ? LIMIT 1');
        $s->execute([$companyId]);
        if (!ai_auto_reply_on($s->fetch() ?: [])) {
            // No AI to pause, but a reply still answers a customer who asked for a person.
            $c = $db->prepare('SELECT ai_paused_reason FROM conversations WHERE id = ? AND company_id = ? LIMIT 1');
            $c->execute([$conversationId, $companyId]);
            if (!$c->fetchColumn()) return;
        }
        ai_handover_pause($companyId, $conversationId, AI_PAUSE_STAFF, $userId, 'from=' . $how);
    } catch (Throwable $e) {
        // The reply has gone out already; never fail it over this.
        error_log('[ai_handover_on_staff_reply] ' . $e->getMessage());
    }
}

/**
 * Was this outgoing WhatsApp message typed by a person on a phone or in the
 * desktop app?
 *
 * The webhook sees every message the number sends, including ones sent by a
 * bot (the older chatbot gateway's AI, or our own). WhatsApp message ids
 * have a different shape per device, and Evolution passes the device on as
 * `source`. WhatsApp Web ids look the same as a bot's, so those are NOT
 * counted: taking a bot's own reply for a person would silence the AI after
 * its first answer.
 */
function ai_handover_typed_by_person(array $msg): bool
{
    $source = strtolower((string)($msg['source'] ?? ''));
    if (in_array($source, ['ios', 'android', 'desktop'], true)) return true;
    if ($source !== '' && $source !== 'unknown') return false;

    $id = (string)($msg['key']['id'] ?? '');
    return preg_match('/^3A.{18}$/', $id) === 1              // iPhone
        || preg_match('/^(?!3E|BAE5).{32}$/', $id) === 1;    // Android
}

// ---------------------------------------------------------------------
// The AI noticing it by itself
// ---------------------------------------------------------------------

/** Extra instruction for the AI's own replies (not for drafts your team edits). */
function ai_handover_instruction(): string
{
    return "Handing over to a person: if the customer asks to deal with a person instead of you, in any "
         . "language or wording, or says yes to an offer to connect them with a person, start your reply with "
         . AI_HANDOVER_MARKER . " and then write one short sentence, in the customer's language, saying the team "
         . "has been told and will reply here. Don't promise a time. Don't use " . AI_HANDOVER_MARKER
         . " when you are only offering a person, and never mention or explain it.";
}

/**
 * Take the marker out of an AI reply.
 * @return array{0:bool,1:string} [customer wants a person, text to send]
 */
function ai_handover_split_reply(string $reply): array
{
    $clean = preg_replace('/\[{1,2}\s*handover\s*\]{1,2}/iu', '', $reply, -1, $n);
    if ($clean === null || $n === 0) return [false, trim($reply)];
    return [true, trim($clean)];
}

// ---------------------------------------------------------------------
// Alerts
// ---------------------------------------------------------------------

/**
 * Alerts wait until the webhook has answered WhatsApp, because an email or
 * push can take seconds. Pass null to get and empty the waiting list.
 */
function ai_handover_alert_later(?int $conversationId): array
{
    static $waiting = [];
    if ($conversationId !== null) {
        $waiting[$conversationId] = $conversationId;
        return [];
    }
    $out = array_values($waiting);
    $waiting = [];
    return $out;
}

function ai_handover_send_alerts(): void
{
    foreach (ai_handover_alert_later(null) as $cid) {
        require_once __DIR__ . '/notify.php';
        notify_handover($cid);
    }
}

// ---------------------------------------------------------------------
// The customer's one automatic line
// ---------------------------------------------------------------------

/**
 * 'en', 'ms' or 'zh', from what the customer wrote, newest message first.
 * One word like "urgent" says nothing about the language, so then the
 * messages before it decide.
 */
function ai_handover_language(array $texts): string
{
    $malay = 'saya|awak|kami|nak|tak|tidak|boleh|dengan|dgn|bila|macam|kenapa|mana|tolong|belum|sudah|duit|barang'
           . '|orang|yang|untuk|jangan|mahu|cakap|manusia|ejen|wakil|pengurus|aduan|komplen|bayaran|pulangkan'
           . '|batal|batalkan|rosak|tipu|penipu|marah|kecewa|peguam|saman|kecemasan|terima|kasih|berapa|harga';
    foreach ($texts as $t) {
        $t = mb_strtolower((string)$t);
        if (preg_match('/\p{Han}/u', $t)) return 'zh';
        if (preg_match('/(?<!\p{L})(?:' . $malay . ')(?!\p{L})/u', $t)) return 'ms';
        if (preg_match_all('/[a-z]{2,}/', $t) >= 4) return 'en';
    }
    return 'en';
}

/** The text to send, or '' when the workspace switched it off. */
function ai_handover_reply_text(array $company, array $customerTexts): string
{
    if ((int)($company['ai_handover_reply_on'] ?? 1) !== 1) return '';
    $own = trim((string)($company['ai_handover_reply'] ?? ''));
    return $own !== '' ? $own : AI_HANDOVER_REPLIES[ai_handover_language($customerTexts)];
}

/**
 * Like the alerts, the line waits until the webhook has answered WhatsApp.
 * Pass null to get and empty the waiting list: [conversation id => id of
 * the message that asked].
 */
function ai_handover_reply_later(?int $conversationId, int $messageId = 0): array
{
    static $waiting = [];
    if ($conversationId !== null) {
        $waiting[$conversationId] = $messageId;
        return [];
    }
    $out = $waiting;
    $waiting = [];
    return $out;
}

/** Flows answer before the customer's message is stored, so they report it here. */
function ai_handover_flow_answered(int $conversationId, bool $mark = false): bool
{
    static $answered = [];
    if ($mark) $answered[$conversationId] = true;
    return isset($answered[$conversationId]);
}

/**
 * Send the waiting lines. Called by the webhooks last, so that a customer
 * who already got something for this message (a keyword reply, a flow, the
 * closed message, or a teammate's own reply) doesn't get this as well.
 *
 * The chat stays "Awaiting reply" for the team: an automatic line is not
 * an answer, so the conversation's last-message fields are left alone.
 */
function ai_handover_send_replies(array $company): void
{
    foreach (ai_handover_reply_later(null) as $conversationId => $messageId) {
        try {
            require_once __DIR__ . '/provider.php';
            require_once __DIR__ . '/channels.php';
            $companyId = (int)$company['id'];
            $db = aiserve_db();

            if (ai_handover_flow_answered($conversationId)) continue;
            $o = $db->prepare(
                'SELECT 1 FROM messages
                 WHERE conversation_id = ? AND id > ? AND direction = "outgoing" AND status <> "failed" LIMIT 1'
            );
            $o->execute([$conversationId, $messageId]);
            if ($o->fetchColumn()) continue;

            $s = $db->prepare(
                'SELECT c.*, ct.wa_id FROM conversations c
                 INNER JOIN contacts ct ON ct.id = c.contact_id
                 WHERE c.id = ? AND c.company_id = ? LIMIT 1'
            );
            $s->execute([$conversationId, $companyId]);
            $conv = $s->fetch();
            if (!$conv || ($conv['ai_paused_reason'] ?? '') !== AI_PAUSE_ASKED || !empty($conv['assigned_user_id'])) continue;

            $t = $db->prepare(
                'SELECT message_text FROM messages
                 WHERE conversation_id = ? AND direction = "incoming" AND message_type = "text" AND id <= ?
                 ORDER BY id DESC LIMIT 5'
            );
            $t->execute([$conversationId, $messageId]);
            $text    = ai_handover_reply_text($company, $t->fetchAll(PDO::FETCH_COLUMN));
            $channel = channel_for_conversation($conv);
            if ($text === '' || !$channel) continue;

            $send = provider_send_text($channel, (string)$conv['wa_id'], $text);
            $db->prepare(
                'INSERT INTO messages
                    (company_id, channel_id, conversation_id, contact_id, sender_type,
                     wa_message_id, direction, message_type, template_name, message_text,
                     status, error_message, sent_at, created_at)
                 VALUES (?, ?, ?, ?, "system", ?, "outgoing", "text", ?, ?, ?, ?, ?, NOW())'
            )->execute([
                $companyId, (int)$channel['id'], $conversationId, (int)$conv['contact_id'],
                $send['wa_message_id'] ?? null, AI_HANDOVER_REPLY_TAG, $text,
                $send['ok'] ? 'sent' : 'failed',
                $send['ok'] ? null : mb_substr((string)($send['error'] ?? ''), 0, 500),
                $send['ok'] ? date('Y-m-d H:i:s') : null,
            ]);
            log_activity($companyId, null, $send['ok'] ? 'handover_reply_sent' : 'handover_reply_failed',
                'conversation', $conversationId);
        } catch (Throwable $e) {
            error_log('[ai_handover_send_replies] ' . $e->getMessage());
        }
    }
}

// ---------------------------------------------------------------------
// What the team sees in the chat
// ---------------------------------------------------------------------

/**
 * The strip above the messages: who is answering this chat, the AI or the
 * team, and the button that changes it. '' when there is nothing to say.
 * Used by /inbox/chat.php and /api/poll.php, so it updates while the chat
 * is open.
 */
function ai_handover_banner_html(array $conv, array $company, array $user): string
{
    if (($conv['status'] ?? '') === 'closed') return '';

    $reason   = (string)($conv['ai_paused_reason'] ?? '');
    $everyMsg = !empty($company['ai_enabled']) && !empty($company['ai_always_on']);
    $assigned = !empty($conv['assigned_user_id']);
    $convId   = (int)$conv['id'];

    if ($reason === AI_PAUSE_ASKED || ($reason === AI_PAUSE_STAFF && $everyMsg)) {
        $asked = $reason === AI_PAUSE_ASKED;
        $title = $asked ? 'This customer asked for a person.' : 'The AI is paused in this chat.';
        $text  = $asked ? 'Reply here to take it from the AI.' : 'It stepped back when your team replied.';
        $form  = '';
        if ($everyMsg) {
            if ($asked) $text = 'The AI is paused in this chat. Reply here to help them.';
            if (!$assigned || user_can_assign($user)) {
                $form = '<form method="post" action="/api/conversation_action.php" class="conv-action-form m-0" data-action="ai_resume">'
                      . csrf_field()
                      . '<input type="hidden" name="action" value="ai_resume">'
                      . '<input type="hidden" name="conversation_id" value="' . $convId . '">'
                      . ($assigned ? '<input type="hidden" name="unassign" value="1">' : '')
                      . '<button class="btn btn-sm" type="submit" title="The AI answers from the customer\'s next message.">'
                      . ui_icon('sparkles', 15) . ' ' . ($assigned ? 'Unassign and turn AI back on' : 'Turn AI back on')
                      . '</button></form>';
            } else {
                $text .= ' A manager can unassign the chat to turn it back on.';
            }
        }
        return '<div class="ai-takeover-banner ' . ($asked ? 'is-asked' : 'is-paused') . '">'
             . '<div class="ai-takeover-icon">' . ui_icon($asked ? 'hand' : 'user', 22) . '</div>'
             . '<div class="ai-takeover-text"><strong>' . e($title) . '</strong>'
             . '<span class="muted small">' . e($text) . '</span></div>'
             . $form . '</div>';
    }

    // The AI is answering: only once it really has sent something here, so
    // a new chat it hasn't touched doesn't claim otherwise.
    if ($reason !== '' || $assigned || !ai_auto_reply_on($company)) return '';
    $db = aiserve_db();
    $s  = $db->prepare('SELECT 1 FROM messages WHERE conversation_id = ? AND sender_type = "ai" LIMIT 1');
    $s->execute([$convId]);
    if (!$s->fetchColumn()) return '';

    // A platform admin viewing the workspace isn't one of its users, so the
    // chat can't be assigned to them.
    $u = $db->prepare('SELECT 1 FROM users WHERE id = ? AND company_id = ? AND status = "active" LIMIT 1');
    $u->execute([(int)$user['id'], (int)$conv['company_id']]);
    if ($u->fetchColumn()) {
        $text = 'Reply, or press Take over, and the AI steps back from this chat.';
        $form = '<form method="post" action="/api/conversation_action.php" class="conv-action-form m-0" data-action="assign">'
              . csrf_field()
              . '<input type="hidden" name="action" value="assign">'
              . '<input type="hidden" name="conversation_id" value="' . $convId . '">'
              . '<input type="hidden" name="assigned_user_id" value="' . (int)$user['id'] . '">'
              . '<button class="btn btn-primary btn-sm" type="submit">' . ui_icon('hand', 15) . ' Take over</button></form>';
    } else {
        $text = "You're viewing as platform admin. Use the Assigned dropdown in the sidebar to hand this off to a workspace agent.";
        $form = '';
    }
    return '<div class="ai-takeover-banner">'
         . '<div class="ai-takeover-icon">' . ui_icon('sparkles', 22) . '</div>'
         . '<div class="ai-takeover-text"><strong>AI is handling this conversation.</strong>'
         . '<span class="muted small">' . e($text) . '</span></div>'
         . $form . '</div>';
}
