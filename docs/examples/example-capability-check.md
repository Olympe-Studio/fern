# Example: Capability Check

This example demonstrates using the `#[RequireCapabilities]` attribute to protect actions with WordPress user capabilities.

## Use Case

You have admin-only actions for managing users, content moderation, and settings that should only be accessible to users with specific capabilities.

## File Structure

```
src/App/Controllers/Admin/AdminUsersController.php
resources/src/pages/AdminUsers.astro
resources/src/components/UserManager.tsx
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
use Fern\Core\Utils\Types;
use WP_User;

class AdminUsersController extends Singleton implements Controller {
    use AdminController;

    public static string $handle = 'manage-users';

    /** @var array<int, string> The roles this page may give */
    private const ALLOWED_ROLES = ['subscriber', 'contributor', 'author', 'editor'];

    /**
     * Configure admin menu
     *
     * @return array<string, mixed> Menu configuration
     */
    public function configure(): array {
        return [
            'page_title' => 'User Management',
            'menu_title' => 'Manage Users',
            'capability' => 'list_users', // to see the page, and to call any of its actions
            'icon' => 'dashicons-admin-users',
        ];
    }

    /**
     * Handle admin page
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('AdminUsers', [
            'title' => 'User Management',
            'users' => $this->getUsers(),
            'userCan' => [
                'create_users' => current_user_can('create_users'),
                'delete_users' => current_user_can('delete_users'),
                'promote_users' => current_user_can('promote_users'),
            ],
            'nonces' => [
                'create_user' => wp_create_nonce('create_user'),
                'update_user' => wp_create_nonce('update_user'),
                'delete_user' => wp_create_nonce('delete_user'),
                'promote_user' => wp_create_nonce('promote_user'),
            ],
        ]));
    }

    /**
     * Create new user (requires create_users capability)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with creation result
     */
    #[Action]
    #[Nonce('create_user')]
    #[RequireCapabilities(['create_users'])]
    public function createUser(Request $request): Reply {
        $action = $request->getAction();

        $username = sanitize_user(Types::getSafeString($action->get('username')));
        $email = sanitize_email(Types::getSafeString($action->get('email')));
        $role = sanitize_key(Types::getSafeString($action->get('role', 'subscriber')));

        if ($username === '' || $email === '') {
            return new Reply(400, [
                'message' => 'Username and email are required',
            ]);
        }

        if (!is_email($email)) {
            return new Reply(400, [
                'message' => 'Invalid email address',
            ]);
        }

        if (!in_array($role, self::ALLOWED_ROLES, true)) {
            return new Reply(400, [
                'message' => 'Invalid role',
            ]);
        }

        $userId = wp_create_user($username, wp_generate_password(), $email);

        if (is_wp_error($userId)) {
            return new Reply(500, [
                'message' => $userId->get_error_message(),
            ]);
        }

        (new WP_User($userId))->set_role($role);

        return new Reply(200, [
            'message' => 'User created successfully',
            'user_id' => $userId,
        ]);
    }

    /**
     * Update user (requires edit_users capability)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with update result
     */
    #[Action]
    #[Nonce('update_user')]
    #[RequireCapabilities(['edit_users'])]
    public function updateUser(Request $request): Reply {
        $action = $request->getAction();
        $userId = absint($action->get('user_id', 0));

        if ($userId === 0) {
            return new Reply(400, [
                'message' => 'User ID is required',
            ]);
        }

        // The attribute checks a capability; this one checks it for this user.
        if (!current_user_can('edit_user', $userId)) {
            return new Reply(403, [
                'message' => 'You cannot edit this user',
            ]);
        }

        $result = wp_update_user([
            'ID' => $userId,
            'user_email' => sanitize_email(Types::getSafeString($action->get('email'))),
            'display_name' => sanitize_text_field(Types::getSafeString($action->get('display_name'))),
        ]);

        if (is_wp_error($result)) {
            return new Reply(500, [
                'message' => $result->get_error_message(),
            ]);
        }

        return new Reply(200, [
            'message' => 'User updated successfully',
        ]);
    }

    /**
     * Delete user (requires delete_users capability)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with deletion result
     */
    #[Action]
    #[Nonce('delete_user')]
    #[RequireCapabilities(['delete_users'])]
    public function deleteUser(Request $request): Reply {
        $action = $request->getAction();
        $userId = absint($action->get('user_id', 0));

        if ($userId === 0) {
            return new Reply(400, [
                'message' => 'User ID is required',
            ]);
        }

        if ($userId === get_current_user_id()) {
            return new Reply(403, [
                'message' => 'You cannot delete yourself',
            ]);
        }

        if (!current_user_can('delete_user', $userId)) {
            return new Reply(403, [
                'message' => 'You cannot delete this user',
            ]);
        }

        // wp_delete_user() is loaded in the admin, where admin actions run (on admin_init).
        if (!wp_delete_user($userId)) {
            return new Reply(500, [
                'message' => 'Failed to delete user',
            ]);
        }

        return new Reply(200, [
            'message' => 'User deleted successfully',
        ]);
    }

    /**
     * Change a user's role (requires promote_users and edit_users)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with promotion result
     */
    #[Action]
    #[Nonce('promote_user')]
    #[RequireCapabilities(['promote_users', 'edit_users'])]
    public function promoteUser(Request $request): Reply {
        $action = $request->getAction();
        $userId = absint($action->get('user_id', 0));
        $newRole = sanitize_key(Types::getSafeString($action->get('role', 'editor')));

        if ($userId === 0) {
            return new Reply(400, [
                'message' => 'User ID is required',
            ]);
        }

        if (!in_array($newRole, self::ALLOWED_ROLES, true)) {
            return new Reply(400, [
                'message' => 'Invalid role',
            ]);
        }

        if ($userId === get_current_user_id() || !current_user_can('promote_user', $userId)) {
            return new Reply(403, [
                'message' => 'You cannot change the role of this user',
            ]);
        }

        (new WP_User($userId))->set_role($newRole);

        return new Reply(200, [
            'message' => "Role changed to {$newRole}",
        ]);
    }

    /**
     * Get the first 50 users
     *
     * @return array<int, array<string, mixed>> Users data
     */
    private function getUsers(): array {
        $users = get_users(['number' => 50]);

        return array_map(fn (WP_User $user): array => [
            'id' => $user->ID,
            'username' => $user->user_login,
            'email' => $user->user_email,
            'display_name' => $user->display_name,
            'role' => $user->roles[0] ?? 'subscriber',
        ], $users);
    }
}
```

`#[RequireCapabilities]` calls `current_user_can()` with each listed capability and no object: it answers "may this user delete users?", not "may this user delete user 12?". For a check on one object, call `current_user_can('delete_user', $userId)` in the action, as above.

## Frontend Component

```tsx
// resources/src/components/UserManager.tsx
import { createSignal, For } from 'solid-js';
import { callAction } from '@ferndev/core';

interface User {
  id: number;
  username: string;
  email: string;
  display_name: string;
  role: string;
}

interface UserManagerProps {
  initialUsers: User[];
  nonces: {
    create_user: string;
    update_user: string;
    delete_user: string;
    promote_user: string;
  };
}

export default function UserManager(props: UserManagerProps) {
  const [users, setUsers] = createSignal<User[]>(props.initialUsers);
  const [loading, setLoading] = createSignal(false);
  const [message, setMessage] = createSignal<string | null>(null);
  const [error, setError] = createSignal<string | null>(null);

  const deleteUser = async (userId: number) => {
    if (!confirm('Are you sure you want to delete this user?')) {
      return;
    }

    setLoading(true);
    setError(null);
    setMessage(null);

    const reply = await callAction<{ message: string }>(
      'deleteUser',
      { user_id: userId },
      props.nonces.delete_user
    );

    setLoading(false);

    if (reply.status === 'error') {
      setError(reply.error.status === 403
        ? 'You do not have permission to delete this user.'
        : reply.error.message);
      return;
    }

    setMessage(reply.data.message);
    setUsers(users().filter(u => u.id !== userId));
  };

  const promoteUser = async (userId: number, newRole: string) => {
    setLoading(true);
    setError(null);
    setMessage(null);

    const reply = await callAction<{ message: string }>(
      'promoteUser',
      { user_id: userId, role: newRole },
      props.nonces.promote_user
    );

    setLoading(false);

    if (reply.status === 'error') {
      setError(reply.error.status === 403
        ? 'You do not have permission to change this role.'
        : reply.error.message);
      return;
    }

    setMessage(reply.data.message);
    // Update user in list
    setUsers(users().map(u =>
      u.id === userId ? { ...u, role: newRole } : u
    ));
  };

  return (
    <div class="user-manager">
      {message() && (
        <div class="notice notice-success">{message()}</div>
      )}

      {error() && (
        <div class="notice notice-error">{error()}</div>
      )}

      <table class="wp-list-table widefat fixed striped">
        <thead>
          <tr>
            <th>Username</th>
            <th>Email</th>
            <th>Display Name</th>
            <th>Role</th>
            <th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <For each={users()}>
            {(user) => (
              <tr>
                <td>{user.username}</td>
                <td>{user.email}</td>
                <td>{user.display_name}</td>
                <td>{user.role}</td>
                <td>
                  <select
                    onChange={(e) => promoteUser(user.id, e.currentTarget.value)}
                    value={user.role}
                    disabled={loading()}
                  >
                    <option value="subscriber">Subscriber</option>
                    <option value="contributor">Contributor</option>
                    <option value="author">Author</option>
                    <option value="editor">Editor</option>
                  </select>

                  <button
                    onClick={() => deleteUser(user.id)}
                    class="button button-small button-link-delete"
                    disabled={loading()}
                  >
                    Delete
                  </button>
                </td>
              </tr>
            )}
          </For>
        </tbody>
      </table>
    </div>
  );
}
```

## WordPress Capabilities Reference

### Common Capabilities

| Area | Capabilities |
|------|--------------|
| Read content | `read` (every logged-in user) |
| Posts | `edit_posts`, `publish_posts`, `delete_posts` |
| Pages | `edit_pages`, `publish_pages`, `delete_pages` |
| Users | `list_users`, `create_users`, `edit_users`, `delete_users`, `promote_users` |
| Administration | `manage_options` (settings), `activate_plugins`, `edit_theme_options`, `manage_categories` |
| Uploads | `upload_files` |

### Role Capabilities

- Subscriber: `read`
- Contributor: `edit_posts`, `delete_posts`
- Author: `publish_posts`, `upload_files`
- Editor: `publish_pages`, `edit_others_posts`
- Administrator: all capabilities on a single site

## Multiple Capabilities (AND Logic)

```php
// User MUST have ALL listed capabilities
#[Action]
#[RequireCapabilities(['edit_posts', 'publish_posts', 'upload_files'])]
public function createPost(Request $request): Reply {
    // Only executes if user has all three capabilities
    return new Reply(200, ['message' => 'Created']);
}
```

`#[RequireCapabilities]` needs at least one capability: `#[RequireCapabilities([])]` refuses every call (and throws at the controller scan in development).

## Custom Capabilities

You can create custom capabilities for your plugin/theme. A role keeps its capabilities in the database, so add them once, for example when the theme is activated (in an underscore file of `App/`, such as `src/App/_capabilities.php`):

```php
use Fern\Core\Wordpress\Events;

Events::on('after_switch_theme', function (): void {
    get_role('editor')?->add_cap('manage_products');
    get_role('administrator')?->add_cap('manage_products');
});
```

Then require it like any other capability:

```php
#[Action]
#[RequireCapabilities(['manage_products'])]
public function updateProduct(Request $request): Reply {
    // ...
    return new Reply(200, ['message' => 'Product updated']);
}
```

## Error Responses

When a user lacks required capabilities, the `#[RequireCapabilities]` attribute answers 403 before the action runs. In production the body is the plain text `Forbidden`. In development it is JSON that names the missing capability:

```json
{
  "code": "missing_capability",
  "message": "Validation failed for method App\\Controllers\\Admin\\AdminUsersController::createUser - Missing required capability: create_users",
  "action": "createUser",
  "controller": "App\\Controllers\\Admin\\AdminUsersController",
  "actions": ["createUser", "deleteUser", "promoteUser", "updateUser"]
}
```

## Best Practices

1. **Principle of Least Privilege**: Only require necessary capabilities
2. **Check Multiple Capabilities**: Use array for AND logic
3. **Custom Capabilities**: Create specific capabilities for your features
4. **Clear Error Messages**: Frontend should handle 403 errors gracefully
5. **Role-Based UI**: Hide UI elements users can't access
6. **Server-Side Only**: Never rely on client-side capability checks alone

## Frontend Capability Checking

Pass the user's capabilities to the view to hide what they cannot use, as `handle()` does above:

```php
'userCan' => [
    'create_users' => current_user_can('create_users'),
    'delete_users' => current_user_can('delete_users'),
    'promote_users' => current_user_can('promote_users'),
],
```

```tsx
// Hide delete button if user can't delete
{props.userCan.delete_users && (
  <button onClick={() => deleteUser(user.id)}>
    Delete
  </button>
)}
```

## Key Points

- `#[RequireCapabilities]` validates WordPress user capabilities
- Requires an array of at least one capability string
- ALL capabilities must be satisfied (AND logic)
- Returns 403 Forbidden automatically if check fails
- On an admin controller, the page's `capability` (from `configure()`) is checked first: a user without it gets 404
- Works with built-in and custom capabilities
- Combine with `#[Nonce]` for complete security
- Check capabilities on server, hide UI on client
- Use WordPress's built-in role and capability system
