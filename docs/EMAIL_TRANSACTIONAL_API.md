# Transactional Email API

Lets another system (website, CRM, ...) send one-to-one emails through Medcon's sending infrastructure
(Amazon SES). No unsubscribe footer is added: use it for service messages only (confirmations, reminders,
login codes, "you are registered" mails). Marketing goes through campaigns.

## Before you start
1. In Medcon → Email → **Domains**: add the domain and its DNS records until it shows **Verified**.
2. In Email → **API keys**: create a key attached to that domain. The full key (`mk_…`) is shown **once**.
3. Store it in the other system's **server-side** configuration (e.g. `.env`). Never in browser code, chat or email.

## Check the key
```
GET /api/v1/transactional/ping
Authorization: Bearer mk_…
```
Returns the key name, the domains and sender addresses it may use, and its limits.

## Send an email
```
POST /api/v1/transactional/send
Authorization: Bearer mk_…
Idempotency-Key: order-1042          (optional but recommended)
Content-Type: application/json

{
  "from": "events@gea-cme.com",        // any address on an allowed, verified domain
  "from_name": "GEA CME",              // optional
  "reply_to": "info@gea-cme.com",      // optional
  "to": "doctor@example.com",          // one recipient
  "subject": "Welcome {{name}}",
  "html": "<p>Dear {{name}}, your code is {{code}}</p>",
  "variables": { "name": "Ahmad", "code": "4821" },
  "reference": "order-1042"            // optional: your own id, for your records
}
```
Optional extras:
```
"cc":  ["boss@example.com"],                       // up to 10, same email (everyone sees the cc list)
"bcc": ["audit@example.com"],                      // up to 10, hidden
"attachments": [ { "filename": "invoice.pdf", "content": "<base64>", "content_type": "application/pdf" } ]  // up to 10 files, 10 MB in total
```
- cc/bcc addresses that bounced or complained before are skipped (listed in `data.dropped_recipients`); only the main `to` address blocks the email.
- Attachments are base64 in the JSON. Base64 adds ~33%: keep the request body under your server limits (`post_max_size`, nginx `client_max_body_size`).
  Executables (`.exe .bat .js .vbs ...`) are refused. Files are kept on the server only until the email is sent, then deleted.
- Errors: `INVALID_ATTACHMENT`, `ATTACHMENT_TYPE_NOT_ALLOWED`, `ATTACHMENTS_TOO_LARGE` (422).

Instead of `subject` + `html` you can send `"template_id": 12` (a template from Medcon → Templates).
Every `{{variable}}` used must be present in `variables`; values are HTML-escaped.

### Responses
| Status | Meaning |
|---|---|
| 202 | Accepted and queued. Body: `data.id`, `data.status` = `queued`. Delivery happens in the background. |
| 200 | Same `Idempotency-Key` already accepted: returns the first message, `data.duplicate` = true. Nothing is sent twice. |
| 401 | Missing, invalid, expired or revoked key (`INVALID_API_KEY`). |
| 403 | The key cannot send from that domain (`SENDER_DOMAIN_NOT_ALLOWED`). |
| 422 | Invalid input, `MISSING_VARIABLES`, `RECIPIENT_SUPPRESSED` (bounced/complained before), `CONTENT_INCOMPLETE`. |
| 429 | `RATE_LIMITED` (per-minute limit, see `Retry-After`), `DAILY_LIMIT_REACHED` (this key) or `DOMAIN_DAILY_LIMIT_REACHED` (all keys on that domain). |
| 423 | `DOMAIN_PAUSED`: the sender domain is paused (by an admin, or automatically after high bounce/complaint rates). |
| 503 | `TRANSACTIONAL_DISABLED`: sending through the API is switched off on this server. |

Always send an `Idempotency-Key` when a retry is possible (network timeouts): it prevents duplicate emails.

## Check a message's status
```
GET /api/v1/transactional/messages/{id}      (the `data.id` returned by send)
Authorization: Bearer mk_…
```
Returns `status`: `queued` → `sent` (handed to Amazon) → `delivered`, or `bounced` (permanent), `complained`, `failed`,
plus `sent_at` / `delivered_at` / `bounced_at` / `bounce_type` / `error`. Only messages sent with the same key are visible (404 otherwise).
`delivered` arrives from Amazon via SNS a few seconds to minutes after sending; do not poll faster than once every few seconds.

## Example (PHP)
```php
$response = Http::withToken(env('MEDCON_MAIL_KEY'))
    ->withHeaders(['Idempotency-Key' => "registration-{$registration->id}"])
    ->post('https://api-database.medcon.ae/api/v1/transactional/send', [
        'from' => 'events@gea-cme.com', 'to' => $user->email,
        'subject' => 'Your registration', 'html' => $html,
    ]);
```

## AWS permission needed to add domains (operators, once)
The IAM user whose keys are in the server `.env` must be allowed to manage identities, otherwise **Add domain** shows
"not authorized to perform: ses:CreateEmailIdentity". Attach an inline policy (IAM → Users → the user → Add permissions):
```json
{ "Version": "2012-10-17", "Statement": [{ "Sid": "ManageSendingDomains", "Effect": "Allow",
  "Action": ["ses:CreateEmailIdentity", "ses:GetEmailIdentity", "ses:DeleteEmailIdentity", "ses:ListEmailIdentities"],
  "Resource": "arn:aws:ses:*:*:identity/*" }] }
```
The same help (with a copy button) appears in the Add domain dialog when this error happens.

## Server setup (operators)
- `EMAIL_TRANSACTIONAL_ENABLED=true` in the server `.env` (default is **false**).
- The queue worker must also listen to the priority queue, **first**:
  `php artisan queue:work database --queue=email-priority,email,default`
- Attachments need disk space in `storage/app/transactional` while waiting in the queue (cleaned automatically; limit `EMAIL_TRANSACTIONAL_ATTACHMENT_MAX_MB`, default 10).
- Message log: Medcon → Email → **Message log** (permission `email.messages.view`; grant it to roles on production).
- The message body is erased from the database as soon as the email is sent.
- Domain health: `php artisan schedule:run` must run every minute (cron). It runs `email:check-domain-health` hourly, which pauses a domain when, over 7 days with at least 100 emails sent, bounces exceed 5% or complaints exceed 0.1% (`EMAIL_DOMAIN_*` in `.env`). Resume it in Email → Domains.
- A paused domain also blocks campaigns from that domain (scheduled ones wait until it is resumed). A campaign already sending is not interrupted.
