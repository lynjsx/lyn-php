# Mail & Notifications

`Lyn\Mail\Mailer` sends transactional email with zero Composer dependencies — supporting pure-PHP **SMTP** (TLS/STARTTLS + AUTH PLAIN/LOGIN), **Resend**, **Postmark**, **Mailgun**, local log delivery, **`.lyn` component email templates**, durable background **`Queue`** dispatch, and **`Mailer::fake()`** for testing.

## Configure a Transport

```php
// app/boot.php
use Lyn\Mail\Mailer;

// Option A: SMTP (STARTTLS on 587, SSL on 465, or 'none' for Mailpit/localhost:1025)
Mailer::useSmtp(
    host: env('SMTP_HOST', '127.0.0.1'),
    port: (int) env('SMTP_PORT', '587'),
    username: env('SMTP_USER'),
    password: env('SMTP_PASS'),
    encryption: 'tls',
    defaultFromEmail: 'noreply@myapp.com',
    defaultFromName: 'My App',
);

// Option B: HTTP APIs (Resend, Postmark, Mailgun)
Mailer::useResend(env('RESEND_API_KEY'), 'noreply@myapp.com', 'My App');
// Mailer::usePostmark(env('POSTMARK_TOKEN'), 'noreply@myapp.com');
// Mailer::useMailgun(env('MAILGUN_KEY'), 'mg.myapp.com', 'noreply@myapp.com');
```

### SMTP encryption

- `'tls'` (the default) upgrades the connection with STARTTLS. If the server doesn't offer STARTTLS, or the
  handshake fails, `send()` throws and nothing is sent: falling back to plaintext would let anyone in the middle
  strip STARTTLS from the reply and read the password and the message.
- `'ssl'` connects with TLS from the start (usually port 465).
- `'none'` sends in plaintext, password included. Use it only for a local mail catcher such as Mailpit
  (`Mailer::useSmtp('127.0.0.1', 1025, encryption: 'none')`), which doesn't offer STARTTLS.

Any other value throws when the transport is created.

### When no mailer is configured

If `Mailer::send()` runs before any `Mailer::use*()` call, what happens depends on `APP_ENV`:

| `APP_ENV` | What happens |
|---|---|
| `local`, `dev`, `development`, `testing`, `test` | The whole message is written to PHP's error log, so you can copy links from it |
| Any other name, such as `production` or `staging` | `send()` throws: a production server must not put reset links in its log instead of sending them |
| not set | Only the recipients and subject are logged, not the body, and nothing is sent |

To keep mail in a file on purpose, call `Mailer::useLog(__DIR__ . '/storage/mail.log')`.

### What each HTTP API receives

Resend, Postmark and Mailgun all get the From, To, Cc, Bcc and Reply-To addresses, the text and HTML bodies,
attachments, and headers set with `->header()`. Mailgun gets Reply-To and custom headers as `h:` fields, and
attachments as a `multipart/form-data` request.

## Sending & Queueing Emails (with `.lyn` Components)

```php
use Lyn\Mail\Mailer;
use Lyn\Mail\Message;

$msg = Message::make()
    ->to('elena@shiftgrid.io', 'Elena Vance')
    ->subject('Your Weekly Shift Roster')
    ->component('App\\Ui\\Emails\\RosterPublished', ['week' => 'Dec 14 – Dec 20'])
    ->attachData($csvBytes, 'roster.csv', 'text/csv');

// Synchronous send:
Mailer::send($msg);

// Non-blocking durable Queue delivery (processed by `lyn queue:work --queue=mail`):
$jobId = Mailer::queue($msg, queue: 'mail');
```

Names passed to `to()`, `from()`, `replyTo()`, `cc()` and `bcc()` can come from users. Lyn writes a name with
commas, quotes, angle brackets or other special characters as a quoted string (`"Smith, Jo" <jo@x.com>`) and a
non-ASCII name as RFC 2047 encoded words, so a name like `Bob <attacker@evil.com>, Bob` stays one display name and
can't add a recipient. Addresses with a quoted local part (`"a,b"@x.com`) and header names containing `:` or spaces
are refused.

## Seeing Mail in Development

[Lyn Studio](studio.md) → **Activity → Sent Mail** shows the last 50 mails the app sent, or failed to send, from the web server and from `lyn queue:work`, however they went out. To look at mail without sending it, use `Mailer::useLog()` or no mailer at all in development: it is listed as `logged`. Nothing is kept in production ([what is kept](studio.md#what-is-kept-for-these-pages)).

## Testing Emails

```php
Mailer::fake();
// ... trigger action ...
Mailer::assertSent(fn (Message $m): bool => $m->subject === 'Your Weekly Shift Roster');
```
