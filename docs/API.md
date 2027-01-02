# AiServe Inbox — API Reference

Everything an external system can call, receive, or embed. Written for integration engineers on the OTHER system.

Base URL for a hosted install: `https://inbox.aiserve.my`
(replace with your own domain if self-hosted)

---

## 1. What's already callable today

| Purpose | Direction | Auth | Section |
|---|---|---|---|
| Embed a web-chat widget on another site | Customer → AiServe | Channel token (in URL) | [§2 Web-chat widget](#2-web-chat-widget) |
| Programmatic web-chat sessions | Other system → AiServe | Channel token + session token | [§3 Widget API](#3-widget-api-programmatic) |
| Ingest WhatsApp / Messenger / IG messages from providers | Provider → AiServe | Per-channel webhook token | [§4 Inbound webhooks](#4-inbound-webhooks) |
| Media file access | Public + signed | Bearer/session token | [§5 Media](#5-media) |
| Tap-to-chat (NFC / QR) | Customer → AiServe | Card token (in URL) | [§6 NFC / QR tap](#6-nfc--qr-tap) |
| Push notifications to agents' PWA | AiServe → Agent's phone | VAPID + subscription | [§7 Push notifications](#7-push-notifications) |
| All staff-side operations (send, assign, close…) | Browser → AiServe | Session cookie + CSRF | [§8 Staff APIs (session-only today)](#8-staff-apis-session-only-today) |

---

## 2. Web-chat widget

**Fastest integration** — no code on your side beyond one line of HTML.

The widget is a self-contained mobile-friendly chat page hosted at:

```
https://inbox.aiserve.my/chat.php?c=<CHANNEL_TOKEN>&t=<optional context>
```

- `c` — the channel's `webhook_token` (find it in **Admin → Web chat widget → your channel**)
- `t` — optional context string that appears as an internal note on the conversation (e.g. `t=table5`)

Embed as an iframe on any page:

```html
<iframe src="https://inbox.aiserve.my/chat.php?c=YOUR_TOKEN"
        style="width:100%;height:600px;border:1px solid #e5e7eb;border-radius:10px"
        title="Chat with us"></iframe>
```

Or a floating widget (open in a popup):

```html
<a href="https://inbox.aiserve.my/chat.php?c=YOUR_TOKEN" target="_blank">
  Chat with us
</a>
```

The widget handles: anonymous session, message send/receive, photo upload, PWA install prompt, session resume for returning visitors (30-day localStorage). No user login required. Conversations land directly in the workspace inbox.

---

## 3. Widget API (programmatic)

If you want to build your own chat UI on top of AiServe's message plumbing, the widget uses these endpoints. All are POST unless noted, all return JSON.

### 3.1 Start / resume session

```
POST /api/widget_start.php
Content-Type: application/x-www-form-urlencoded

channel_token=<web_chat channel's webhook_token>   [required]
session_token=<from previous visit, if any>        [optional — resume flow]
context=<free-text label>                          [optional, ≤ 120 chars]
nfc_token=<16-hex NFC card token>                  [optional — if arrived via /tap.php]
```

**Response:**

```json
{
  "ok": true,
  "session_token": "48-hex-char string — store this in localStorage",
  "contact_id": 12345,
  "conversation_id": 0,               // 0 until first message
  "last_msg_id": 0,
  "history": []
}
```

On resume, `history` contains the last 50 messages of the existing conversation.

### 3.2 Send a text message

```
POST /api/widget_send.php

session_token=<from widget_start>
text=<message body, ≤ 4000 chars>
```

Returns `{ ok, message_id, conversation_id }`.

### 3.3 Send a photo

```
POST /api/widget_send_media.php
Content-Type: multipart/form-data

session_token=<from widget_start>
photo=<file: JPG/PNG/WebP, ≤ 5 MB>
caption=<optional text, ≤ 500 chars>
```

Returns `{ ok, message_id, conversation_id, media_url, caption }`.

### 3.4 Poll for new messages

```
GET /api/widget_poll.php?token=<session_token>&after_id=<last_msg_id>
```

Response:

```json
{
  "ok": true,
  "messages": [
    {
      "id": 12346,
      "direction": "outgoing",         // "outgoing" from AiServe = agent reply
      "text": "Hi! How can I help?",
      "created_at": "2026-09-20 14:03:12",
      "type": "text",
      "media_url": null,
      "media_mime": "",
      "media_name": ""
    }
  ],
  "last_msg_id": 12346
}
```

Poll every 3–5 seconds while the chat window is open.

### 3.5 Fetch a media file

```
GET /api/widget_media.php?token=<session_token>&id=<message_id>
```

Streams the file with HTTP Range support (audio player friendly). 404 if the media hasn't been downloaded to disk yet.

---

## 4. Inbound webhooks

These are what YOUR gateway (WhatsApp Cloud API, Evolution, custom) POSTs to. All three land inbound customer messages into an inbox conversation.

### 4.1 Meta Cloud API (official WhatsApp)

```
GET  /webhook/whatsapp.php?ch=<CHANNEL_TOKEN>&hub.mode=subscribe&hub.verify_token=<>&hub.challenge=<>
POST /webhook/whatsapp.php?ch=<CHANNEL_TOKEN>
```

Standard Meta webhook shape. Subscribe on **Meta App → WhatsApp → Configuration → Webhooks** with the URL shown in **Admin → Channels → [your channel] → Webhook URL**.

### 4.2 Evolution (self-hosted Baileys)

```
POST /webhook/evolution.php?ch=<CHANNEL_TOKEN>
```

Handles `messages.upsert`, `messages.update`, `connection.update`. Configured automatically by the pairing wizard at `/admin/evolution_connect.php`.

### 4.3 Custom provider

There's no dedicated `webhook/custom.php` today. If your provider's payload can be transformed to look like either of the above shapes on your side, you can POST it to `/webhook/evolution.php` (which is the more forgiving of the two). Otherwise, ask for a `custom` provider slug to be added — small build.

**Every channel gets its own webhook URL** — the URL contains a 48-hex-char `webhook_token` unique to that channel. Regenerate it from **Admin → Channels → [your channel] → Rotate webhook token** if a token leaks.

---

## 5. Media

### 5.1 Public signed URLs (partner-gateway fetch pattern)

```
GET /api/media_public.php?msg=<message_id>&sig=<hmac>&exp=<unix_ts>
```

The signature and expiry make this URL safely public — you hand it to your outbound gateway and it fetches the file. See `inc/media_public.php` for the signing helper.

### 5.2 Session-scoped widget media

See §3.5 above.

### 5.3 Authenticated agent media

```
GET /api/media.php?msg=<message_id>
Cookie: aiserve_session=...
```

Same file, but authenticated via session cookie. Used by the agent inbox.

---

## 6. NFC / QR tap

Every physical NFC sticker / printed QR carries this URL:

```
https://inbox.aiserve.my/tap.php?c=<CARD_TOKEN>
```

- 16-hex-char token per card
- Logs a `nfc_tap_events` row for analytics
- 302 redirects to the widget with the card's context attached

Create cards from **Admin → NFC / QR cards**.

---

## 7. Push notifications

VAPID-based Web Push notifications for agents. Two endpoints:

```
GET  /api/push_subscribe.php   → returns application_server_key
POST /api/push_subscribe.php   → register a browser subscription
DELETE /api/push_subscribe.php → unsubscribe
```

Uses standard Web Push (RFC 8291 aes128gcm). Payload:

```json
{
  "title": "Customer Name · Workspace",
  "body": "message preview",
  "url": "/inbox/chat.php?id=123",
  "tag": "conv-123",
  "icon": "/assets/img/icon-192.png"
}
```

Configured automatically for the agent when they grant browser notification permission (bell click in the top-right of the portal). See `inc/push.php` for the server-side dispatcher.

---

## 8. Staff APIs (session-only today)

Every endpoint in `/api/` requires a browser session cookie + CSRF token. Callable today only from an authenticated browser tab.

Selected high-value endpoints (for future API-key exposure):

| Endpoint | Purpose |
|---|---|
| `POST /api/send_message.php` | Agent sends a WhatsApp message |
| `POST /api/send_media.php` | Agent sends media |
| `POST /api/send_template.php` | Send a WhatsApp Cloud API template |
| `POST /api/conversation_action.php` | Assign / close / tag a conversation |
| `POST /api/conversation_new.php` | Start a new outbound conversation |
| `POST /api/message_forward.php` | Forward a message to another channel |
| `POST /api/contact_merge.php` | Merge two contacts |
| `GET  /api/contact_search.php` | Search contacts by name / phone |
| `POST /api/set_availability.php` | Agent toggles online/away |
| `GET  /api/poll.php?scope=inbox` | Live inbox refresh |
| `GET  /api/poll.php?scope=chat` | Live chat refresh (per conversation) |

**These aren't currently reachable from an external system** because the auth is browser-cookie-only. See §9 for what would need to change.

---

## 9. What doesn't exist yet (needs building)

### 9.1 API-key auth for staff APIs

Right now the endpoints in §8 require a browser session. To let another system call them, we'd add:

- A per-workspace `api_keys` table (name, key_hash, scopes, created_at, revoked_at)
- An `Authorization: Bearer <api_key>` fallback in `inc/auth.php` that resolves to a service user
- A **Admin → API keys** page for issuing / revoking keys
- Rate limiting per key

**Effort: ~1 day.** Ask me to build if you need this shape.

### 9.2 Outbound webhooks (AiServe → your system)

Right now events (new message, agent reply, conversation closed) only fan out inside AiServe — push notifications, email, WhatsApp DM. To push to a third-party URL, we'd add:

- A per-workspace `outbound_webhooks` table (URL, secret, event filter, retry policy)
- A queue + retry cron that POSTs events with an HMAC signature
- **Admin → Outbound webhooks** UI

Event catalog to consider: `message.received`, `message.sent`, `conversation.assigned`, `conversation.closed`, `contact.created`, `order.created` (F&B).

**Effort: ~1 day.** Ask me to build if you need this shape.

### 9.3 Custom provider slug

If your gateway can't fit the Meta or Evolution payload shapes, we add a `custom` provider that accepts a normalised payload:

```json
POST /webhook/custom.php?ch=<CHANNEL_TOKEN>
{
  "from":         { "wa_id": "60123456789", "display_name": "Jane" },
  "text":         "hello",
  "media":        null,
  "external_id":  "your-gateway's-message-id",
  "timestamp":    1735689600
}
```

**Effort: ~2 hours.** Ask me to build.

---

## 10. Auth summary

| Where | Mechanism |
|---|---|
| Widget endpoints (§3) | 48-hex `session_token` in POST body |
| Inbound webhooks (§4) | 48-hex `webhook_token` in URL query (`?ch=…`) |
| Media public URLs (§5.1) | HMAC signature + expiry timestamp |
| Media authenticated (§5.3) | Browser session cookie |
| Push (§7) | VAPID JWT (server) + endpoint URL (client) |
| Staff APIs (§8) | Browser session cookie + CSRF header |

All tokens are rotatable from the relevant admin page. No token gives cross-workspace access.

---

## 11. Rate limits

Not enforced today. Under moderate abuse we'd add per-token limits:

- Widget: ~30 messages/min per session
- Inbound webhooks: no cap (partner-controlled)
- Media public: signature expiry limits abuse window
- Staff APIs (future key-auth): 60 req/min per key soft, 600/min hard

---

## 12. Next steps for integration

1. Tell us WHICH direction (in §1) fits your use case.
2. If §9.1 or §9.2 needs building, that's a small commit — a day of work.
3. Otherwise, hand your integration engineer §2–§7 of this doc.

Questions or missing pieces: raise them on the workspace's channel or email `admin@aiserve.my`.

---

_Last updated: 2026-09-20. See git history of `docs/API.md` for changes._
