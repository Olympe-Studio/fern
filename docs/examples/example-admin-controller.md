# Example: Admin Controller

This example demonstrates creating a WordPress admin settings page with the `AdminController` trait.

## Use Case

You need a custom settings page in the WordPress admin to manage plugin/theme options.

## File Structure

```
src/App/Controllers/Admin/SettingsController.php
resources/src/components/SettingsForm.tsx
resources/src/pages/AdminSettings.astro
```

## Controller Implementation

```php
<?php

declare(strict_types=1);

namespace App\Controllers\Admin;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\AdminController;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class SettingsController extends Singleton implements Controller {
    use AdminController;

    // The menu slug: the page opens at wp-admin/admin.php?page=my-plugin-settings
    public static string $handle = 'my-plugin-settings';

    /**
     * Configure the admin menu page
     *
     * @return array<string, mixed> Admin menu configuration
     */
    public function configure(): array {
        return [
            'page_title' => 'My Plugin Settings',
            'menu_title' => 'Plugin Settings',
            'capability' => 'manage_options',
            'icon' => 'dashicons-admin-settings',
            'position' => 99,
        ];
    }

    /**
     * Handle the admin settings page request
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $settings = $this->getSettings();

        return new Reply(200, Views::render('AdminSettings', [
            'title' => 'Plugin Settings',
            'settings' => $settings,
            'nonces' => [
                'save_settings' => wp_create_nonce('save_settings'),
            ],
        ]));
    }

    /**
     * Save settings action
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with save result
     */
    #[Action]
    #[Nonce('save_settings')]
    #[RequireCapabilities(['manage_options'])]
    public function saveSettings(Request $request): Reply {
        $action = $request->getAction();
        $settings = $action->get('settings', []);

        if (!is_array($settings)) {
            return new Reply(400, [
                'message' => 'Invalid settings format',
            ]);
        }

        $sanitized = $this->sanitizeSettings($settings);
        update_option('my_plugin_settings', $sanitized);

        return new Reply(200, [
            'message' => 'Settings saved successfully',
            'settings' => $sanitized,
        ]);
    }

    /**
     * Get current settings from database
     *
     * @return array<string, mixed> Current settings
     */
    private function getSettings(): array {
        $defaults = [
            'api_key' => '',
            'enable_feature' => false,
            'items_per_page' => 10,
            'color_scheme' => 'light',
        ];

        $saved = get_option('my_plugin_settings', []);

        return array_merge($defaults, is_array($saved) ? $saved : []);
    }

    /**
     * Sanitize settings array
     *
     * @param array<mixed> $settings Raw settings from request
     *
     * @return array<string, mixed> Sanitized settings
     */
    private function sanitizeSettings(array $settings): array {
        $scheme = $settings['color_scheme'] ?? '';

        return [
            'api_key' => sanitize_text_field(is_string($settings['api_key'] ?? null) ? $settings['api_key'] : ''),
            'enable_feature' => (bool) ($settings['enable_feature'] ?? false),
            'items_per_page' => absint($settings['items_per_page'] ?? 10),
            'color_scheme' => in_array($scheme, ['light', 'dark'], true) ? $scheme : 'light',
        ];
    }
}
```

## Frontend Component (SolidJS)

```tsx
// resources/src/components/SettingsForm.tsx
import { createSignal } from 'solid-js';
import { callAction } from '@ferndev/core';

interface Settings {
  api_key: string;
  enable_feature: boolean;
  items_per_page: number;
  color_scheme: 'light' | 'dark';
}

interface SettingsFormProps {
  initialSettings: Settings;
  nonce: string;
}

export default function SettingsForm(props: SettingsFormProps) {
  const [settings, setSettings] = createSignal<Settings>(props.initialSettings);
  const [saving, setSaving] = createSignal(false);
  const [message, setMessage] = createSignal<string | null>(null);
  const [error, setError] = createSignal<string | null>(null);

  const updateSetting = <K extends keyof Settings>(key: K, value: Settings[K]) => {
    setSettings({ ...settings(), [key]: value });
  };

  const handleSave = async () => {
    setSaving(true);
    setMessage(null);
    setError(null);

    const reply = await callAction<{ message: string; settings: Settings }>(
      'saveSettings',
      { settings: settings() },
      props.nonce
    );

    setSaving(false);

    if (reply.status === 'error') {
      setError(reply.error.message);
      return;
    }

    setMessage(reply.data.message);
    setSettings(reply.data.settings);
  };

  return (
    <div class="settings-form">
      {message() && (
        <div class="notice notice-success">
          <p>{message()}</p>
        </div>
      )}

      {error() && (
        <div class="notice notice-error">
          <p>{error()}</p>
        </div>
      )}

      <table class="form-table">
        <tbody>
          <tr>
            <th scope="row">
              <label for="api_key">API Key</label>
            </th>
            <td>
              <input
                id="api_key"
                type="text"
                class="regular-text"
                value={settings().api_key}
                onInput={(e) => updateSetting('api_key', e.currentTarget.value)}
              />
              <p class="description">Enter your API key for external services</p>
            </td>
          </tr>

          <tr>
            <th scope="row">Enable Feature</th>
            <td>
              <label>
                <input
                  type="checkbox"
                  checked={settings().enable_feature}
                  onChange={(e) => updateSetting('enable_feature', e.currentTarget.checked)}
                />
                Enable advanced features
              </label>
            </td>
          </tr>

          <tr>
            <th scope="row">
              <label for="items_per_page">Items Per Page</label>
            </th>
            <td>
              <input
                id="items_per_page"
                type="number"
                class="small-text"
                min="1"
                max="100"
                value={settings().items_per_page}
                onInput={(e) => updateSetting('items_per_page', parseInt(e.currentTarget.value))}
              />
            </td>
          </tr>

          <tr>
            <th scope="row">
              <label for="color_scheme">Color Scheme</label>
            </th>
            <td>
              <select
                id="color_scheme"
                value={settings().color_scheme}
                onChange={(e) => updateSetting('color_scheme', e.currentTarget.value as Settings['color_scheme'])}
              >
                <option value="light">Light</option>
                <option value="dark">Dark</option>
              </select>
            </td>
          </tr>
        </tbody>
      </table>

      <p class="submit">
        <button
          type="button"
          class="button button-primary"
          onClick={handleSave}
          disabled={saving()}
        >
          {saving() ? 'Saving...' : 'Save Settings'}
        </button>
      </p>
    </div>
  );
}
```

## Frontend Template (Astro)

```astro
---
// resources/src/pages/AdminSettings.astro
import SettingsForm from '../components/SettingsForm';

interface Props {
  title: string;
  settings: {
    api_key: string;
    enable_feature: boolean;
    items_per_page: number;
    color_scheme: 'light' | 'dark';
  };
  nonces: {
    save_settings: string;
  };
}

const { title, settings, nonces } = Astro.props;
---

<div class="wrap">
  <h1>{title}</h1>

  <SettingsForm
    client:load
    initialSettings={settings}
    nonce={nonces.save_settings}
  />
</div>

<style>
  .wrap {
    margin: 20px 20px 0 0;
  }
</style>
```

## How It Works

1. **Admin Controller**: The `AdminController` trait makes the class an admin controller; it lives in `src/App/Controllers/` like the others (here in the `Admin/` subfolder)
2. **Menu Registration**: On `admin_menu`, Fern calls `configure()` and registers the page with `add_menu_page()` (or `add_submenu_page()` when `parent_slug` is set), with `$handle` as the menu slug and `handle()` as the page callback
3. **Page Rendering**: When the admin page is opened, `handle()` runs and its reply is sent inside the admin page
4. **Settings Display**: Current settings are loaded and passed to the view
5. **Save Action**: The form calls the `saveSettings` action; `callAction()` POSTs to the URL of the admin page, and Fern finds the controller from its `page` parameter
6. **Page Capability**: An action of an admin controller answers only to a logged-in user who holds the page's `capability`; anyone else gets 404 before the action's attributes run
7. **Capability Check**: `#[RequireCapabilities(['manage_options'])]` refuses the action with 403 to a user without the capability
8. **Nonce Protection**: `#[Nonce('save_settings')]` refuses the action with 403 when the nonce is missing, invalid or expired

## Admin Menu Configuration Options

The keys `configure()` returns, as Fern reads them. The menu slug is always `$handle`: there is no slug key.

```php
public function configure(): array {
    return [
        // Required: without them, Fern throws a ControllerRegistration error on admin_menu
        'page_title' => 'Page Title',       // The <title> of the page
        'menu_title' => 'Menu Title',       // Menu item label

        // Optional
        'capability' => 'manage_options',   // Who sees the page and may call its actions (default: manage_options)
        'icon' => 'dashicons-admin-generic', // Dashicon class, image URL or base64 SVG (top-level menu only)
        'position' => 99,                   // int or float: position in the menu (top-level menu only)
        'parent_slug' => '',                // Set it to make the page a submenu (see below)
        'submenu' => [],                    // Extra submenu items under this top-level page (see below)
    ];
}
```

## Submenu Page

To put the page under an existing menu instead, set `parent_slug`. `icon`, `position` and `submenu` are then ignored:

```php
public function configure(): array {
    return [
        'parent_slug' => 'options-general.php', // Parent menu slug
        'page_title' => 'My Settings',
        'menu_title' => 'My Settings',
        'capability' => 'manage_options',
    ];
}
```

Common parent slugs from WordPress core:
- `options-general.php` - Settings
- `tools.php` - Tools
- `edit.php?post_type=page` - Pages
- `themes.php` - Appearance
- `plugins.php` - Plugins

The `parent_slug` can also be the `$handle` of another admin controller, to put a second page under your own top-level menu. Each page is then its own controller, with its own `handle()` and actions.

The `submenu` key of a top-level page lists extra items: `page_title` and `menu_title` (required), `capability` (defaults to the page's), `menu_slug`, and `callback` (defaults to the page's `handle()`). An action called from one of these items finds its controller by the `page` parameter, so it only works when an admin controller has that `menu_slug` as its `$handle`: a separate controller with `parent_slug` is simpler.

## Security Best Practices

1. **Capability Checks**: Set the page's `capability`, and put `#[RequireCapabilities]` on actions that need more
2. **Nonce Validation**: Use `#[Nonce]` for all save actions
3. **Input Sanitization**: Sanitize all user input
4. **Validation**: Validate data types and allowed values
5. **Escape Output**: Escape what your view prints; WordPress does not escape the page for you

## Key Points

- The `AdminController` trait is required for admin pages; the class still `extends Singleton implements Controller`
- `configure()` returns the menu configuration; `page_title` and `menu_title` are required
- `$handle` is the menu slug
- `configure` (like `handle` and `init`) is never an action
- Actions work as in the other controllers, and also require the page's `capability`
- Settings are typically stored in the WordPress options table
- Use WordPress admin CSS classes for consistent styling
