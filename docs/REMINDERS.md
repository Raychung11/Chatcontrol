# Payment reminders add-on

A workspace loads its **own** unpaid customer invoices, and the inbox sends each
customer friendly WhatsApp reminders before and after the due date until the
invoice is paid. Replies land in the normal shared inbox.

This is for a business reminding its own customers about its own invoices.
It is not a debt-collection service for other companies: WhatsApp's Business
Messaging Policy bans debt collection businesses, and Malaysia's Consumer
Credit Act 2025 requires debt collectors to register. Keep the terms of use
and the sales wording to "payment reminders for your own invoices".

## Setup

1. Run `sql/migration_phase67.sql` (adds tables and columns only; safe to re-run).
2. Platform admin: **Platform → Workspaces → 💸** turns the add-on on for a workspace.
   This only shows the pages; nothing is sent yet.
3. Workspace: **Payment reminders → Invoices** → import a CSV or Excel file
   (Invoice No, Customer, Phone, Amount, Due Date, optional Pay Link, Currency).
4. Owner: **Payment reminders → Reminder settings** → choose the WhatsApp number,
   check the schedule wording, press **Preview** to see what would go out,
   then tick **Send reminders** and save.
5. Cron (see `docs/CRON.md`):

   ```
   0,15,30,45 * * * * /usr/bin/php /var/www/aiserve/cron/process_reminders.php >> /var/log/aiserve-reminders.log 2>&1
   7 * * * * /usr/bin/php /var/www/aiserve/cron/sync_template_status.php >> /var/log/aiserve-reminders.log 2>&1
   ```

   Dry run any time, sends nothing: `php cron/process_reminders.php --dry-run`
   (add `--company=ID --ignore-enabled` to preview a workspace that isn't switched on yet).

## How sending works

- Default schedule: 3 days before, on the due date, 3, 7 and 14 days after. Editable per workspace.
- Only inside sending hours (default 9 AM to 6 PM Malaysia time), never on Sundays by default.
- At most one reminder per customer per day, across all their invoices.
- Only the latest due step is sent. An invoice imported late gets one reminder, not a burst;
  older steps are recorded as skipped.
- The invoice status is re-read right before every send.
- A failed send is retried up to 3 times, an hour apart.
- **Cloud API numbers:** outside the 24-hour window Meta only allows approved templates.
  "Prepare WhatsApp templates" turns each step into a UTILITY template draft; "Submit to Meta"
  sends it for review; the hourly sync reads the status back and flags a template Meta moved
  to Marketing. A step waits (is not skipped) until its template is approved.
- **WhatsApp Bridge numbers:** plain text, a daily cap (default 30), and by default only to
  customers who have written to that number before. The Bridge is an unofficial client, so
  bulk reminders from it can get the number banned. Prefer a Cloud API number.

## Replies

- **STOP / berhenti / unsubscribe / 停止** (the whole message): the customer goes on the stop list,
  their open invoices are paused, one confirmation is sent, and no bot replies.
- **Already paid / wrong amount / can't pay** (and Malay / Chinese equivalents), after a reminder
  in the last 30 days: the invoices are marked "Needs a person", the chat is set to high priority
  with an internal note, and no bot replies. The team marks it paid or resumes it on the Invoices page.
- Everything else goes through the usual auto-replies and AI.

## Not built yet (later steps of the plan)

Payment gateway webhooks (Billplz / HitPay) that mark invoices paid, the Invoices card in the
chat side panel, AI-written wording, a results page, and accounting sync.
