<?php
/**
 * WhatsApp Cloud API Webhook
 *
 * GET  /webhook/whatsapp.php  - Meta verification challenge.
 * POST /webhook/whatsapp.php  - Inbound messages, statuses, etc.
 *
 * Configure in Meta App Dashboard:
 *   Callback URL = https://your-domain/webhook/whatsapp.php
 *   Verify Token = same value as companies.webhook_verify_token
 */

require_once __DIR__ . '/../inc/helpers.php';
require_once __DIR__ . '/../inc/whatsapp_api.php';

header('Cache-Control: no-store');

// Multi-channel: ?ch=<token> picks one channel. Falls back to a workspace's
// default channel via the legacy ?company=<slug>+token routing.
require_once __DIR__ . '/../inc/channels.php';
$channel = resolve_channel_for_webhook();
if (!$channel) {
    http_response_code(404);
    error_log('[AiServe webhook] Unknown channel/tenant: ch=' . ($_GET['ch'] ?? '(none)')
              . ' company=' . ($_GET['company'] ?? '(none)'));
    exit('Unknown channel.');
}
$stmt = aiserve_db()->prepare('SELECT * FROM companies WHERE id = ? LIMIT 1');
$stmt->execute([(int)$channel['company_id']]);
$company = $stmt->fetch();
if (!$company) {
    http_response_code(404);
    exit('Unknown company.');
}

// -------------------- GET verification --------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $mode      = $_GET['hub_mode']         ?? '';
    $token     = $_GET['hub_verify_token'] ?? '';
    $challenge = $_GET['hub_challenge']    ?? '';
    $expected  = (string)($company['webhook_verify_token'] ?? '');

    if ($mode === 'subscribe' && $expected !== '' && hash_equals($expected, (string)$token)) {
        header('Content-Type: text/plain');
        echo $challenge;
        exit;
    }
    http_response_code(403);
    exit('Verification failed.');
}

// -------------------- POST inbound --------------------
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    exit('Method Not Allowed');
}

$rawBody = file_get_contents('php://input') ?: '';

// -------------------- X-Hub-Signature-256 verification --------------------
// Meta signs every Cloud API webhook POST with your App Secret. Without
// this check, someone who learns a channel's webhook_token could inject
// inbound messages. The Meta webhook at webhook/meta.php has done this
// since day one; the Cloud API webhook was the gap.
//
// Gradual rollout: if META_APP_SECRET is configured, signature is
// REQUIRED for cloud_api-provider channels and any request lacking a
// valid signature is rejected. If META_APP_SECRET is not set (legacy
// workspaces that never configured a Meta App), we log a one-time
// warning and pass through — so existing production traffic does not
// start 403'ing the moment this code ships. Operators configure
// META_APP_SECRET in config/meta_config.php (or the META_APP_SECRET
// env var) and the enforcement turns on automatically.
require_once __DIR__ . '/../config/meta_config.php';
$chProvider = (string)($channel['provider'] ?? 'cloud_api');
if ($chProvider === 'cloud_api' && defined('META_APP_SECRET') && META_APP_SECRET !== '') {
    $provided = (string)($_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '');
    if ($provided === '') {
        http_response_code(403);
        error_log('[AiServe whatsapp-webhook] Missing X-Hub-Signature-256'
                 . ' (channel=' . (int)$channel['id'] . ')');
        exit('Signature required.');
    }
    $expected = 'sha256=' . hash_hmac('sha256', $rawBody, META_APP_SECRET);
    if (!hash_equals($expected, $provided)) {
        http_response_code(403);
        error_log('[AiServe whatsapp-webhook] HMAC signature mismatch'
                 . ' (channel=' . (int)$channel['id'] . ')');
        exit('Bad signature.');
    }
} elseif ($chProvider === 'cloud_api') {
    // META_APP_SECRET not configured — log and pass through so legacy
    // workspaces keep working. The managed-service platform admin
    // should configure this during Phase 1A security hardening.
    error_log('[AiServe whatsapp-webhook] META_APP_SECRET not set — HMAC'
             . ' verification skipped (channel=' . (int)$channel['id'] . ')');
}
// Non-cloud_api channels (aiserve_chatbot legacy, evolution, etc.) do
// not use X-Hub-Signature-256 and continue to authenticate solely via
// the ?ch=<webhook_token> URL parameter checked in resolve_channel_for_webhook().

$payload = json_decode($rawBody, true);

$messageCount = 0;
$statusCount  = 0;
$errorText    = null;
$httpStatus   = 200;

if (!is_array($payload)) {
    $httpStatus = 400;
    $errorText  = 'Invalid JSON payload';
    error_log('[AiServe webhook] ' . $errorText);
} else {
    // Pre-count for diagnostics (even if processing throws, we want this in the log)
    foreach (($payload['entry'] ?? []) as $entry) {
        foreach (($entry['changes'] ?? []) as $change) {
            $value = $change['value'] ?? [];
            $messageCount += isset($value['messages']) && is_array($value['messages']) ? count($value['messages']) : 0;
            $statusCount  += isset($value['statuses']) && is_array($value['statuses']) ? count($value['statuses']) : 0;
        }
    }

    try {
        process_webhook_payload($company, $channel, $payload, $rawBody);
    } catch (Throwable $e) {
        $errorText = mb_substr('Exception: ' . $e->getMessage(), 0, 500);
        error_log('[AiServe webhook] ' . $errorText);
    }
}

// Log every POST attempt for diagnostics (best-effort - never block the webhook).
try {
    $logBody = mb_substr($rawBody, 0, 65000);
    $logStmt = aiserve_db()->prepare(
        'INSERT INTO webhook_events
            (company_id, method, http_status, message_count, status_count, error_text, raw_body, ip_address)
         VALUES (?, "POST", ?, ?, ?, ?, ?, ?)'
    );
    $logStmt->execute([
        (int)$company['id'], $httpStatus, $messageCount, $statusCount, $errorText, $logBody, client_ip(),
    ]);
} catch (Throwable $e) {
    error_log('[AiServe webhook] webhook_events insert failed: ' . $e->getMessage());
}

http_response_code($httpStatus);
echo $httpStatus === 200 ? 'EVENT_RECEIVED' : 'BAD_REQUEST';

// Release the gateway connection BEFORE we spend several seconds calling
// Anthropic for the auto-reply. The gateway only needs the 200 above.
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}

// First-touch auto-reply: every conversation that just received a new
// customer message gets a chance. Guards inside ai_first_touch_handle()
// short-circuit when the workspace has it disabled.
require_once __DIR__ . '/../inc/ai_api.php';
require_once __DIR__ . '/../inc/reminders.php';
// A customer asked for a person: tell the team first, before anything slow.
ai_handover_send_alerts();
foreach (webhook_touched_conversation_ids() as $cid) {
    // Payment reminders add-on: STOP / dispute replies go to a person.
    if (reminders_handle_inbound($company, $cid)) continue;
    inbound_automation_handle($company, $cid);
}
// Then one short line to a customer who asked, unless something above answered.
ai_handover_send_replies($company);

// =============================================================
// Functions
// =============================================================

/**
 * Conversations that received a new customer message during this request.
 * Filled by handle_incoming_message(), drained at the bottom of the file.
 */
function webhook_touched_conversation_ids(?int $append = null): array
{
    static $ids = [];
    if ($append !== null) { $ids[] = $append; return []; }
    return $ids;
}

function process_webhook_payload(array $company, array $channel, array $payload, string $raw): void
{
    if (($payload['object'] ?? '') !== 'whatsapp_business_account') {
        error_log('[AiServe webhook] Unexpected object: ' . ($payload['object'] ?? ''));
        return;
    }

    foreach (($payload['entry'] ?? []) as $entry) {
        foreach (($entry['changes'] ?? []) as $change) {
            $value = $change['value'] ?? [];
            if (!empty($value['messages'])) {
                foreach ($value['messages'] as $msg) {
                    handle_incoming_message($company, $channel, $value, $msg, $raw);
                }
            }
            if (!empty($value['statuses'])) {
                foreach ($value['statuses'] as $st) {
                    handle_status_update($company, $st);
                }
            }
        }
    }
}

function handle_incoming_message(array $company, array $channel, array $value, array $msg, string $raw): void
{
    $waMessageId = (string)($msg['id'] ?? '');
    if ($waMessageId === '') {
        return;
    }

    $db = aiserve_db();

    // De-dupe: skip if we've already stored this wa_message_id.
    $check = $db->prepare('SELECT id FROM messages WHERE wa_message_id = ? LIMIT 1');
    $check->execute([$waMessageId]);
    if ($check->fetchColumn()) {
        return;
    }

    $waId      = (string)($msg['from'] ?? '');
    $msgType   = (string)($msg['type'] ?? 'text');
    $timestamp = isset($msg['timestamp']) ? (int)$msg['timestamp'] : time();

    // Try to extract a profile name from contacts array
    $profileName = null;
    foreach (($value['contacts'] ?? []) as $c) {
        if (($c['wa_id'] ?? '') === $waId) {
            $profileName = $c['profile']['name'] ?? null;
            break;
        }
    }

    // Decode body / media metadata by message type
    $body          = null;
    $mediaUrl      = null;
    $mediaMime     = null;
    $mediaFilename = null;
    $mediaId       = null;

    switch ($msgType) {
        case 'text':
            $body = $msg['text']['body'] ?? '';
            break;
        case 'image':
        case 'video':
        case 'audio':
        case 'document':
        case 'sticker':
            $mediaMime     = $msg[$msgType]['mime_type'] ?? null;
            $mediaFilename = $msg[$msgType]['filename'] ?? null;
            $mediaId       = $msg[$msgType]['id']        ?? null;
            $body          = $msg[$msgType]['caption']
                          ?? $mediaFilename
                          ?? '[' . $msgType . ']';
            break;
        case 'location':
            $lat = $msg['location']['latitude']  ?? null;
            $lng = $msg['location']['longitude'] ?? null;
            $body = '[location] ' . $lat . ', ' . $lng;
            break;
        case 'contacts':
            $body = '[contacts shared]';
            break;
        case 'interactive':
            $iType = $msg['interactive']['type'] ?? '';
            if ($iType === 'button_reply') {
                $body = $msg['interactive']['button_reply']['title'] ?? '[button reply]';
            } elseif ($iType === 'list_reply') {
                $body = $msg['interactive']['list_reply']['title']  ?? '[list reply]';
            } else {
                $body = '[interactive]';
            }
            break;
        case 'button':
            $body = $msg['button']['text'] ?? '[button]';
            break;
        default:
            $body = '[' . $msgType . ']';
            break;
    }

    $companyId = (int)$company['id'];

    // Find or create contact
    $stmt = $db->prepare('SELECT * FROM contacts WHERE company_id = ? AND wa_id = ? LIMIT 1');
    $stmt->execute([$companyId, $waId]);
    $contact = $stmt->fetch();
    if (!$contact) {
        $ins = $db->prepare(
            'INSERT INTO contacts (company_id, wa_id, phone, profile_name, display_name, last_message_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $ins->execute([
            $companyId, $waId, $waId,
            $profileName, $profileName ?: $waId,
        ]);
        $contactId = (int)$db->lastInsertId();
    } else {
        $contactId = (int)$contact['id'];
        $upd = $db->prepare(
            'UPDATE contacts
             SET profile_name = COALESCE(?, profile_name),
                 display_name = COALESCE(NULLIF(display_name,""), ?, wa_id),
                 last_message_at = NOW()
             WHERE id = ?'
        );
        $upd->execute([$profileName, $profileName, $contactId]);
    }

    // Find or create active conversation (open or pending) FOR THIS CHANNEL.
    // Filtering by channel_id is critical for workspaces with more than one
    // WhatsApp number: otherwise the same customer messaging channel B is
    // appended to their existing channel-A conversation, that conversation
    // keeps channel_id = A, and every agent reply goes out via A even
    // though the customer is now on B. See fix commit for details.
    $stmt = $db->prepare(
        'SELECT * FROM conversations
         WHERE company_id = ? AND contact_id = ? AND channel_id = ?
           AND status IN ("open","pending","escalated")
         ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute([$companyId, $contactId, (int)$channel['id']]);
    $conv = $stmt->fetch();

    $previewText  = mb_substr((string)$body, 0, 500);
    $messageDate  = date('Y-m-d H:i:s', $timestamp);
    $expiryDate   = date('Y-m-d H:i:s', $timestamp + 24 * 3600);

    if (!$conv) {
        // Auto-routing: pick department + (optionally) assigned agent
        $route = apply_routing_rules($companyId, $body);
        $ins = $db->prepare(
            'INSERT INTO conversations
                (company_id, channel_id, contact_id, department_id, assigned_user_id, status,
                 last_message_text, last_message_at,
                 last_customer_message_at, service_window_expires_at, unread_count)
             VALUES (?, ?, ?, ?, ?, "open", ?, ?, ?, ?, 1)'
        );
        $ins->execute([
            $companyId, (int)$channel['id'], $contactId,
            $route['department_id'], $route['assigned_user_id'],
            $previewText, $messageDate, $messageDate, $expiryDate,
        ]);
        $conversationId = (int)$db->lastInsertId();
        if ($route['department_id'] || $route['assigned_user_id']) {
            log_activity($companyId, null, 'conversation_auto_routed',
                'conversation', $conversationId,
                'dept=' . ($route['department_id'] ?? 'null')
                . ' agent=' . ($route['assigned_user_id'] ?? 'null'));
        }
        // Phase 28: if routing didn't assign anyone AND the contact belongs
        // to a branch, round-robin among the branch's rotation pool.
        // No-op when the contact has no branch or the branch's pool is empty.
        require_once __DIR__ . '/../inc/branch_rotation.php';
        branch_rotation_apply($db, $conversationId);

        // Phase 29: dispatch flows (start any 'new_conversation' matches,
        // advance any waiting instance). Fires AFTER routing + rotation
        // so if a flow reassigns via assign_dept it wins.
        require_once __DIR__ . '/../inc/flow_engine.php';
        flow_engine_dispatch($db, $companyId, $conversationId, (string)$body);
    } else {
        $conversationId = (int)$conv['id'];
        $newStatus = ($conv['status'] === 'closed') ? 'open' : $conv['status'];
        // Also refresh channel_id: heals conversations that were merged
        // pre-fix. A fresh incoming message on channel X means the customer
        // is currently reachable via X, so subsequent agent replies should
        // route there.
        $upd = $db->prepare(
            'UPDATE conversations
             SET status = ?,
                 channel_id = ?,
                 last_message_text = ?,
                 last_message_at = ?,
                 last_customer_message_at = ?,
                 service_window_expires_at = ?,
                 unread_count = unread_count + 1
             WHERE id = ?'
        );
        $upd->execute([$newStatus, (int)$channel['id'], $previewText, $messageDate, $messageDate, $expiryDate, $conversationId]);

        // Phase 29: advance any waiting flow instance for this
        // conversation. Also picks up keyword-triggered flows that fire
        // on subsequent messages, not just the first one.
        require_once __DIR__ . '/../inc/flow_engine.php';
        flow_engine_dispatch($db, $companyId, $conversationId, (string)$body);
    }

    // Insert message (de-duped on wa_message_id unique key)
    try {
        $ins = $db->prepare(
            'INSERT INTO messages
                (company_id, channel_id, conversation_id, contact_id, sender_type, wa_message_id, direction,
                 message_type, message_text, media_mime_type, media_filename, media_id, raw_payload, status, created_at)
             VALUES (?, ?, ?, ?, "customer", ?, "incoming", ?, ?, ?, ?, ?, ?, "received", ?)'
        );
        $ins->execute([
            $companyId, (int)$channel['id'], $conversationId, $contactId,
            $waMessageId, $msgType, $body,
            $mediaMime, $mediaFilename, $mediaId, $raw,
            $messageDate,
        ]);
        $msgRowId = (int)$db->lastInsertId();
    } catch (Throwable $e) {
        error_log('[AiServe webhook] insert message failed: ' . $e->getMessage());
        return;
    }

    // PWA push to the assigned agent (fire-and-forget — never blocks
    // the ingest). Text/media/sticker all handled uniformly by the
    // helper which builds an appropriate preview.
    // A customer asking for a person gets the louder handover alert instead.
    require_once __DIR__ . '/../inc/ai_handover.php';
    if (!ai_handover_on_inbound($company, $conversationId, (string)$body, $msgRowId)) {
        require_once __DIR__ . '/../inc/notify.php';
        notify_new_inbound($conversationId, $msgRowId);
    }

    // Best-effort inbound media download (synchronous; small files, short timeout).
    // Skip stickers by default so a busy customer's endless emoji spam does
    // not fill the disk. Governed by companies.skip_stickers (see phase 18).
    $skipStickers = (int)($company['skip_stickers'] ?? 1) === 1;
    if ($mediaId && $msgType === 'sticker' && $skipStickers) {
        // Row already inserted with body='[sticker]' - skip the download.
    } elseif ($mediaId && in_array($msgType, ['image', 'video', 'audio', 'document', 'sticker'], true)) {
        try {
            $destDir = __DIR__ . '/../uploads/' . $companyId . '/inbound';
            $dl = whatsapp_download_media($company, (string)$mediaId, $destDir);
            if ($dl['ok']) {
                // Enforce media_max_kb on the downloaded file. Meta's own
                // limits are looser than what a Hostinger plan can afford.
                $maxKb = max(64, (int)($company['media_max_kb'] ?? 10240));
                if (file_exists($dl['local_path']) && filesize($dl['local_path']) > $maxKb * 1024) {
                    error_log('[AiServe webhook] dropping oversized media ('
                        . filesize($dl['local_path']) . ' bytes > ' . ($maxKb * 1024) . ') for msg ' . $msgRowId);
                    @unlink($dl['local_path']);
                } else {
                    // Normalize the path we store in the DB so the cleanup
                    // cron's orphan sweep (comparing realpath'd
                    // DirectoryIterator paths) matches this row and does
                    // not delete a live file. Matches the fix in
                    // webhook/evolution.php.
                    $storedPath = realpath($dl['local_path']) ?: $dl['local_path'];
                    $u = $db->prepare(
                        'UPDATE messages SET media_local_path = ?, media_mime_type = COALESCE(?, media_mime_type) WHERE id = ?'
                    );
                    $u->execute([$storedPath, $dl['mime_type'] ?? null, $msgRowId]);
                }
            } else {
                error_log('[AiServe webhook] media download failed: ' . ($dl['error'] ?? 'unknown'));
            }
        } catch (Throwable $e) {
            error_log('[AiServe webhook] media download exception: ' . $e->getMessage());
        }
    }

    log_activity($companyId, null, 'message_received', 'conversation', $conversationId,
        'Inbound ' . $msgType . ' from ' . $waId);
    webhook_touched_conversation_ids($conversationId);
}

function handle_status_update(array $company, array $status): void
{
    $waId       = (string)($status['id']     ?? '');
    $statusName = (string)($status['status'] ?? '');
    if ($waId === '' || $statusName === '') {
        return;
    }
    // Map Meta statuses to our enum
    $map = [
        'sent'      => 'sent',
        'delivered' => 'delivered',
        'read'      => 'read',
        'failed'    => 'failed',
    ];
    if (!isset($map[$statusName])) {
        return;
    }
    $col = match ($statusName) {
        'sent'      => 'sent_at',
        'delivered' => 'delivered_at',
        'read'      => 'read_at',
        default     => null,
    };

    // Belt-and-braces workspace scope on all status UPDATEs. The
    // uk_messages_wa_id UNIQUE key means only one row can match a given
    // wa_message_id, but if a partner ever misrouted a status update to
    // another tenant's webhook URL, the extra AND company_id = ? stops
    // it landing on the wrong row.
    $db  = aiserve_db();
    $cid = (int)$company['id'];
    if ($statusName === 'failed') {
        $err = $status['errors'][0]['title']
            ?? $status['errors'][0]['message']
            ?? 'Failed';
        $stmt = $db->prepare(
            'UPDATE messages SET status = "failed", error_message = ?
             WHERE wa_message_id = ? AND company_id = ?'
        );
        $stmt->execute([$err, $waId, $cid]);
        return;
    }

    if ($col) {
        $sql = 'UPDATE messages SET status = ?, ' . $col . ' = NOW()
                WHERE wa_message_id = ? AND company_id = ?';
    } else {
        $sql = 'UPDATE messages SET status = ?
                WHERE wa_message_id = ? AND company_id = ?';
    }
    $stmt = $db->prepare($sql);
    $stmt->execute([$map[$statusName], $waId, $cid]);
}
