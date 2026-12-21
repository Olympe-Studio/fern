# Mail

> `Fern\Core\Services\Mail\Mail` sends an email whose body is a view; `Fern\Core\Services\Mailer\Mailer` points `wp_mail()` at your SMTP server

## Overview

Two classes share the job. `Mail::send()` renders a view with your rendering engine, as a page would be rendered, and hands the HTML to WordPress's `wp_mail()`. `Mailer` reads the `mailer` key of `Fern::defineConfig()` at boot and, when it is set, configures PHPMailer (the library behind `wp_mail()`) to send through your SMTP server with your sender name and address. They are independent: `Mailer` also applies to the emails WordPress and plugins send, and `Mail::send()` works without a `mailer` config, through whatever `wp_mail()` uses.

## Quick start

```php
<?php
// fern-config.php
use Fern\Core\Fern;

Fern::defineConfig([
    'root' => __DIR__,
    'mailer' => [
        'from_name' => 'My Shop',
        'from_address' => 'noreply@example.com',
        'host' => 'smtp.example.com',
        'port' => 587,
        'username' => 'noreply@example.com',
        'password' => getenv('SMTP_PASSWORD') ?: '',
        'encryption' => 'tls',
    ],
]);
```

```php
use Fern\Core\Services\Mail\Mail;

$sent = Mail::send(
    'client@example.com',
    'Your order #1042',
    'emails/order-confirmation',   // a view of your rendering engine
    ['orderNumber' => 1042, 'total' => '89.00 €'],
);
```

---

## Mail

### `Mail::send($to, string $subject, string $view, array $data = [], array $headers = [], array $attachments = []): bool`

Renders `$view` with `$data` and sends it as an HTML email with `wp_mail()`.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$to` | `string\|array<int, string>` | | Recipient, or a list of recipients (`wp_mail()` also accepts a comma-separated string) |
| `$subject` | `string` | | Subject |
| `$view` | `string` | | Name of the view, as for `Views::render()` |
| `$data` | `array<string, mixed>` | `[]` | Data of the view; the global context is added in `$data['ctx']` |
| `$headers` | `array<int, string>` | `[]` | Extra headers, one `Name: value` per item (`'Reply-To: sales@example.com'`, `'Cc: …'`, `'Bcc: …'`) |
| `$attachments` | `array<int, string>` | `[]` | Absolute paths of the files to attach |

**Returns:** `bool` - what `wp_mail()` returns: `true` when PHPMailer accepted the message, `false` otherwise. WordPress fires `wp_mail_failed` with a `WP_Error` on failure.

**Throws:** `InvalidArgumentException` from the rendering engine (unknown or invalid view name, unreachable render server). Nothing is sent then.

What it does, in order:

1. Renders the body: `Views::render($view, $data)`, with the same filters as a page render (`fern:core:views:ctx`, `fern:core:views:data`, `fern:core:views:result`). Then applies `fern:core:mail:body`.
2. Adds `Content-Type: text/html; charset=UTF-8` to the headers, unless one of them already starts with `Content-Type:` (in any case). Then applies `fern:core:mail:headers`.
3. Builds the payload (`to`, `subject`, `message`, `headers`, `attachments`) and applies `fern:core:mail:payload`.
4. Calls `wp_mail()` with the payload.

**Example:**
```php
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Mail\Mail;

$sent = Mail::send(
    ['orders@example.com', 'boss@example.com'],
    'New quote request',
    'emails/quote-request',
    ['name' => $name, 'company' => $company, 'message' => $message],
    ['Reply-To: ' . $email],
    [WP_CONTENT_DIR . '/uploads/quotes/' . $fileName],
);

if (!$sent) {
    Logger::error('Quote request email not sent', ['email' => $email]);
}
```

For a plain text email, pass the header yourself: `['Content-Type: text/plain; charset=UTF-8']`.

---

## Mailer and the `mailer` config

`Mailer::boot()` runs inside `Fern::defineConfig()`, on every request except WP-CLI. Without a `mailer` key (or with an empty array) it does nothing, and `wp_mail()` keeps WordPress's default transport or the one of an SMTP plugin.

### Keys

| Key | Required | Description |
|---|---|---|
| `from_name` | Yes | Sender name, through the `wp_mail_from_name` filter |
| `from_address` | Yes, a valid email | Sender address, through the `wp_mail_from` filter |
| `host` | Yes | SMTP host |
| `port` | Yes, numeric | SMTP port: 587 for `tls`, 465 for `ssl`, 1025 for Mailpit |
| `username` | Yes, unless `encryption` is `none` | SMTP user. PHPMailer authenticates only when `username` and `password` are both set. |
| `password` | Yes, unless `encryption` is `none` | SMTP password |
| `encryption` | No | `tls`, `ssl`, `none`, or absent: see below |

A required key that is missing, `null`, `''` or `0` is an error, as is an invalid `from_address` or a non-numeric `port`.

### `encryption`

| Value | PHPMailer | Use |
|---|---|---|
| absent | `SMTPSecure` empty, `SMTPAutoTLS` on: TLS (STARTTLS) when the server offers it, clear text otherwise | Default since Fern 3 |
| `'tls'` | `SMTPSecure = 'tls'`: STARTTLS, required | Port 587 |
| `'ssl'` | `SMTPSecure = 'ssl'`: TLS from the first byte | Port 465 |
| `'none'` | `SMTPSecure` empty, `SMTPAutoTLS` off: clear text; `username` and `password` optional | A local SMTP: Mailpit, MailHog |

```php
// Mailpit in Docker, development only
'mailer' => [
    'from_name' => 'My Shop',
    'from_address' => 'noreply@example.com',
    'host' => 'mailpit',
    'port' => 1025,
    'encryption' => 'none',
],
```

Since Fern 3, a missing `encryption` no longer means clear text: PHPMailer switches to TLS when the server offers STARTTLS. A server that offers STARTTLS with a self-signed or invalid certificate now makes sending fail: fix the certificate or set `'none'`. An explicit `'encryption' => ''` behaves like a missing key; write `'none'` for clear text. Fern does not check other values: write one of the four above.

### What `Mailer` sets on `phpmailer_init`

- `isSMTP()`, `Host`, `Port`, `Username`, `Password`, `SMTPSecure` and `SMTPAutoTLS` from the config;
- `SMTPAuth` on when `username` and `password` are both non-empty;
- in development (`Fern::isDev()`), `SMTPDebug = SMTP::DEBUG_SERVER` with the output sent to PHP's `error_log`: the whole SMTP dialogue of each email lands in the PHP error log. Off in production.

It also adds `wp_mail_from` and `wp_mail_from_name` filters (priority 10) that return `from_address` and `from_name`, for every email of the site.

### Methods

- `Mailer::boot(): void` - called by Fern at boot
- `Mailer::getInstance()->getConfig(): array` - the `mailer` config
- `Mailer::getInstance()->validateConfig(): bool`

#### `validateConfig(): bool`

Checks the `mailer` config as described in [Keys](#keys). Returns `true`, or throws a `FernMailerException`.

```php
use Fern\Core\Errors\FernMailerException;
use Fern\Core\Services\Mailer\Mailer;

try {
    Mailer::getInstance()->validateConfig();
} catch (FernMailerException $e) {
    echo $e->getMessage(); // Mailer configuration is invalid: missing or empty 'password'
}
```

---

## Errors

`Fern\Core\Errors\FernMailerException` (extends `Exception`), thrown by `validateConfig()`, so by `Mailer::boot()` inside `Fern::defineConfig()`:

| Message | Cause |
|---|---|
| `Mailer configuration is invalid: missing or empty '<key>'` | A required key is missing, `null`, `''` or `0` |
| `Mailer configuration is invalid: 'from_address' is not a valid email` | `from_address` fails `FILTER_VALIDATE_EMAIL` |
| `Mailer configuration is invalid: 'port' is not numeric` | `port` is not a number or a numeric string |

Nothing catches it: an invalid `mailer` config stops every request (except WP-CLI) with this exception, in development and in production. Check the config, and the environment variables it reads, before a deploy.

---

## Hooks

Filters that `Mail::send()` applies:

#### `fern:core:mail:body`

`(string $body, string $view, array $data): string` - the rendered HTML, before it is sent. The result is cast to a string.

```php
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:mail:body', function (string $body, string $view, array $data): string {
    // Inline the CSS for email clients, with your own helper.
    return \App\Services\EmailCss::inline($body);
}, 10, 3);
```

#### `fern:core:mail:headers`

`(array $headers): array` - the headers, `Content-Type` included. A result that is not an array is ignored.

```php
Filters::on('fern:core:mail:headers', function (array $headers): array {
    $headers[] = 'Bcc: archive@example.com';

    return $headers;
});
```

#### `fern:core:mail:payload`

`(array $payload): array` - `['to' => …, 'subject' => …, 'message' => …, 'headers' => …, 'attachments' => …]`, right before `wp_mail()`. A key missing from the result keeps its value from before the filter.

```php
// Staging: every email goes to the team.
Filters::on('fern:core:mail:payload', function (array $payload): array {
    if (wp_get_environment_type() === 'staging') {
        $payload['subject'] = '[to: ' . implode(', ', (array) $payload['to']) . '] ' . $payload['subject'];
        $payload['to'] = 'dev@example.com';
    }

    return $payload;
});
```

WordPress hooks that `Mailer` uses: `phpmailer_init`, `wp_mail_from`, `wp_mail_from_name`.

## Configuration keys

`mailer` (`from_name`, `from_address`, `host`, `port`, `username`, `password`, `encryption`). `Mail::send()` reads none; it uses `rendering_engine` through `Views`.

---

## Pitfalls

- **A `From:` header has no effect** when the `mailer` config is set: Fern's `wp_mail_from` and `wp_mail_from_name` filters return the config values whatever the header says. Use `Reply-To:`, or a filter of a later priority.
- **WP-CLI does not boot `Mailer`.** An email sent from a WP-CLI command, including `wp cron event run`, goes through WordPress's default transport, not your SMTP server.
- **An invalid `mailer` config takes the site down** (see [Errors](#errors)).
- **The SMTP dialogue fills the PHP error log in development.** It holds the recipients and the message.
- **`Mail::send()` renders a view.** The first render of a request builds the global context (`fern:core:ctx`), so an action that sends a mail and renders nothing else pays for it. With the Remote engine, the render server must answer: if it is down, `send()` throws and nothing is sent.
- **The view name follows the engine's rules.** The Remote engine accepts letters, digits, `-`, `_` and `/` only (`emails/order-confirmation`).

---

## See also

- [Views](./views.md) - rendering engines and view names
- [Core Classes](./core.md#ferndefineconfigarray-config-void) - `Fern::defineConfig()` and the `mailer` key
- [Logger](./logger.md) - log failed sends
