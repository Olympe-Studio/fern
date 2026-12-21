# Example: Action with Nonce Validation

This example demonstrates a secure form submission with nonce validation using the `#[Nonce]` attribute.

## Use Case

You have a contact form that needs to be protected against CSRF attacks using WordPress nonces.

## File Structure

```
src/App/Controllers/ContactPageController.php
resources/src/pages/ContactPage.astro
resources/src/components/ContactForm.tsx
```

## Controller Implementation

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Types;

class ContactPageController extends Singleton implements Controller {
    public static string $handle = '12';

    /**
     * Handle the contact page request
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $pageId = $request->getId();

        return new Reply(200, Views::render('ContactPage', [
            'title' => get_the_title($pageId),
            'content' => apply_filters('the_content', get_post_field('post_content', $pageId)),
            'nonces' => [
                'contact_form' => wp_create_nonce('contact_form'),
            ],
        ]));
    }

    /**
     * Handle contact form submission
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with submission result
     */
    #[Action]
    #[Nonce('contact_form')]
    public function submitContact(Request $request): Reply {
        $action = $request->getAction();

        $name = sanitize_text_field(Types::getSafeString($action->get('name')));
        $email = sanitize_email(Types::getSafeString($action->get('email')));
        $message = sanitize_textarea_field(Types::getSafeString($action->get('message')));

        if (!$this->validateContactForm($name, $email, $message)) {
            return new Reply(400, [
                'message' => 'Please fill in all required fields.',
            ]);
        }

        $sent = $this->sendContactEmail($name, $email, $message);

        if (!$sent) {
            return new Reply(500, [
                'message' => 'Failed to send message. Please try again.',
            ]);
        }

        return new Reply(200, [
            'message' => 'Thank you! Your message has been sent.',
        ]);
    }

    /**
     * Validate contact form data
     *
     * @param string $name    The contact name
     * @param string $email   The contact email
     * @param string $message The contact message
     *
     * @return bool True if valid, false otherwise
     */
    private function validateContactForm(string $name, string $email, string $message): bool {
        if ($name === '' || $email === '' || $message === '') {
            return false;
        }

        if (!is_email($email)) {
            return false;
        }

        return strlen($message) >= 10;
    }

    /**
     * Send contact email to site admin
     *
     * @param string $name    The contact name
     * @param string $email   The contact email
     * @param string $message The contact message
     *
     * @return bool True if sent successfully
     */
    private function sendContactEmail(string $name, string $email, string $message): bool {
        $to = Types::getSafeString(get_option('admin_email'));
        $subject = sprintf('[%s] New Contact Form Submission', get_bloginfo('name'));
        $body = "Name: {$name}\nEmail: {$email}\n\nMessage:\n{$message}";
        $headers = ["Reply-To: {$email}"];

        return wp_mail($to, $subject, $body, $headers);
    }
}
```

## Frontend Component (SolidJS/TypeScript)

`callAction()` sends its third argument as the nonce: the action receives it as `args._nonce`, which `#[Nonce]` checks. A reply with a status outside 2xx comes back as `status: 'error'`, with the `message` of its JSON body in `error.message`.

```tsx
// resources/src/components/ContactForm.tsx
import { createSignal } from 'solid-js';
import { callAction } from '@ferndev/core';

interface ContactFormProps {
  nonce: string;
}

export default function ContactForm(props: ContactFormProps) {
  const [name, setName] = createSignal('');
  const [email, setEmail] = createSignal('');
  const [message, setMessage] = createSignal('');
  const [loading, setLoading] = createSignal(false);
  const [result, setResult] = createSignal<string | null>(null);
  const [error, setError] = createSignal<string | null>(null);

  const handleSubmit = async (e: Event) => {
    e.preventDefault();
    setLoading(true);
    setResult(null);
    setError(null);

    const reply = await callAction<{ message: string }>(
      'submitContact',
      {
        name: name(),
        email: email(),
        message: message(),
      },
      props.nonce
    );

    setLoading(false);

    if (reply.status === 'error') {
      // 403: the nonce is missing, invalid or expired (the page is older than the nonce).
      setError(
        reply.error.status === 403
          ? 'This form has expired. Reload the page and try again.'
          : reply.error.message
      );
      return;
    }

    setResult(reply.data.message);
    setName('');
    setEmail('');
    setMessage('');
  };

  return (
    <form onSubmit={handleSubmit} class="contact-form">
      {result() && (
        <div class="alert alert-success">{result()}</div>
      )}

      {error() && (
        <div class="alert alert-error">{error()}</div>
      )}

      <div class="form-group">
        <label for="name">Name *</label>
        <input
          id="name"
          type="text"
          value={name()}
          onInput={(e) => setName(e.currentTarget.value)}
          required
          disabled={loading()}
        />
      </div>

      <div class="form-group">
        <label for="email">Email *</label>
        <input
          id="email"
          type="email"
          value={email()}
          onInput={(e) => setEmail(e.currentTarget.value)}
          required
          disabled={loading()}
        />
      </div>

      <div class="form-group">
        <label for="message">Message *</label>
        <textarea
          id="message"
          rows={5}
          value={message()}
          onInput={(e) => setMessage(e.currentTarget.value)}
          required
          disabled={loading()}
        />
      </div>

      <button type="submit" disabled={loading()}>
        {loading() ? 'Sending...' : 'Send Message'}
      </button>
    </form>
  );
}
```

## Frontend Template (Astro)

```astro
---
// resources/src/pages/ContactPage.astro
import ContactForm from '../components/ContactForm';

interface Props {
  title: string;
  content: string;
  nonces: {
    contact_form: string;
  };
}

const { title, content, nonces } = Astro.props;
---

<Layout title={title}>
  <main>
    <h1>{title}</h1>
    <div set:html={content} />

    <ContactForm client:load nonce={nonces.contact_form} />
  </main>
</Layout>
```

## How It Works

1. **Controller Renders Page**: The `handle()` method generates a nonce and passes it to the view
2. **Nonce Sent to Frontend**: The nonce is available as `nonces.contact_form` in the template
3. **Form Submission**: `callAction()` POSTs to the URL of the page, with the `X-Fern-Action` header and the JSON body `{action, args: {...args, _nonce}, _nonce}`; the router gives it to the controller of that page, which owns `submitContact`
4. **Nonce Validation**: The `#[Nonce('contact_form')]` attribute checks `args._nonce` with `wp_verify_nonce()` before `submitContact()` runs
5. **Automatic Rejection**: If the nonce is missing, invalid or expired, the action does not run and the reply is 403
6. **Action Executes**: If validation passes, the action processes the form and sends the email

## Security Features

1. **CSRF Protection**: Nonce prevents cross-site request forgery
2. **Input Sanitization**: All user input is sanitized using WordPress functions
3. **Email Validation**: Uses `is_email()` for proper email validation
4. **Length Validation**: Ensures message has minimum length
5. **Error Messages**: Generic error messages don't leak system information

## Key Points

- The `#[Nonce]` attribute parameter must match the nonce name used in `wp_create_nonce()`
- `#[Action]` is required: without it the method is not callable from the browser (404)
- Nonces are validated before the action method runs
- A refused nonce answers 403: `Forbidden` in production; in development, JSON with `code: 'invalid_nonce'` and a message that names the expected nonce
- A WordPress nonce lives 12 to 24 hours: a page kept longer in a full-page cache sends an expired nonce, and the action answers 403
- Always sanitize user input even after nonce validation
- Return appropriate HTTP status codes (400 for validation, 500 for server errors)

## Testing

1. Visit the contact page
2. Fill in the form and submit
3. Check that the email is sent to the admin email
4. Try submitting with an expired or invalid nonce (should fail with 403)
5. Try submitting with missing fields (should show validation error)
