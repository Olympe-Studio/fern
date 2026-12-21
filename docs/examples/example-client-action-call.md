# Example: Client Action Call

This example demonstrates calling backend actions from the frontend with `callAction` from `@ferndev/core`.

## Use Case

You have a "Like" button that updates a post's like count without page reload.

## File Structure

```
src/App/Controllers/PostController.php
src/App/Services/LikeService.php
resources/src/pages/Post.astro
resources/src/components/LikeButton.tsx
```

## Service Implementation

```php
<?php

declare(strict_types=1);

namespace App\Services;

use Fern\Core\Factory\Singleton;

class LikeService extends Singleton {
    /**
     * Get like count for post
     *
     * @param int $postId Post ID
     *
     * @return int Like count
     */
    public function getLikeCount(int $postId): int {
        return (int) get_post_meta($postId, '_like_count', true);
    }

    /**
     * Check if user has liked post
     *
     * @param int      $postId Post ID
     * @param int|null $userId User ID (null = current user)
     *
     * @return bool True if user has liked
     */
    public function hasUserLiked(int $postId, ?int $userId = null): bool {
        $userId = $userId ?? get_current_user_id();

        if ($userId === 0) {
            return false;
        }

        return in_array($userId, $this->getLikes($postId), true);
    }

    /**
     * Toggle like for user
     *
     * @param int $postId Post ID
     * @param int $userId User ID
     *
     * @return array<string, mixed> Result with liked status and count
     */
    public function toggleLike(int $postId, int $userId): array {
        if ($this->hasUserLiked($postId, $userId)) {
            $this->removeLike($postId, $userId);
            $liked = false;
        } else {
            $this->addLike($postId, $userId);
            $liked = true;
        }

        return [
            'liked' => $liked,
            'count' => $this->getLikeCount($postId),
        ];
    }

    /**
     * Add like from user
     *
     * @param int $postId Post ID
     * @param int $userId User ID
     */
    private function addLike(int $postId, int $userId): void {
        $likes = $this->getLikes($postId);
        $likes[] = $userId;

        $this->saveLikes($postId, array_values(array_unique($likes)));
    }

    /**
     * Remove like from user
     *
     * @param int $postId Post ID
     * @param int $userId User ID
     */
    private function removeLike(int $postId, int $userId): void {
        $likes = array_filter($this->getLikes($postId), fn (int $id): bool => $id !== $userId);

        $this->saveLikes($postId, array_values($likes));
    }

    /**
     * The IDs of the users who liked a post
     *
     * @param int $postId Post ID
     *
     * @return array<int, int> User IDs
     */
    private function getLikes(int $postId): array {
        $likes = get_post_meta($postId, '_user_likes', true);

        return is_array($likes) ? array_map('intval', $likes) : [];
    }

    /**
     * Store the likes of a post and their count
     *
     * @param int             $postId Post ID
     * @param array<int, int> $likes  User IDs
     */
    private function saveLikes(int $postId, array $likes): void {
        update_post_meta($postId, '_user_likes', $likes);
        update_post_meta($postId, '_like_count', count($likes));
    }

    /**
     * Check that a post exists and is published
     *
     * @param int $postId Post ID
     *
     * @return bool True if valid
     */
    public function isValidPost(int $postId): bool {
        return get_post_status($postId) === 'publish';
    }
}
```

## Controller with Action

The action lives in the controller of the page the button is on: `callAction()` POSTs to the URL of the current page, and the router gives the action to that page's controller.

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\LikeService;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class PostController extends Singleton implements Controller {
    public static string $handle = 'post';

    /**
     * Handle single post page
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $postId = $request->getId();
        $likes = LikeService::getInstance();

        return new Reply(200, Views::render('Post', [
            'title' => get_the_title($postId),
            'content' => apply_filters('the_content', get_post_field('post_content', $postId)),
            'postId' => $postId,
            'likes' => $likes->getLikeCount($postId),
            'userHasLiked' => $likes->hasUserLiked($postId),
            'canLike' => is_user_logged_in(),
            'nonces' => [
                'like_post' => wp_create_nonce('like_post'),
            ],
        ]));
    }

    /**
     * Handle like post action
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with like result
     */
    #[Action]
    #[Nonce('like_post')]
    #[RequireCapabilities(['read'])] // logged-in users only: a guest gets 403
    public function likePost(Request $request): Reply {
        $action = $request->getAction();
        $postId = absint($action->get('postId', 0));
        $likes = LikeService::getInstance();

        if ($postId === 0) {
            return new Reply(400, [
                'message' => 'Invalid post ID',
                'code' => 'invalid_post',
            ]);
        }

        if (!$likes->isValidPost($postId)) {
            return new Reply(404, [
                'message' => 'Post not found',
                'code' => 'post_not_found',
            ]);
        }

        $result = $likes->toggleLike($postId, get_current_user_id());

        return new Reply(200, [
            'liked' => $result['liked'],
            'count' => $result['count'],
        ]);
    }
}
```

## SolidJS Component

```tsx
// resources/src/components/LikeButton.tsx
import { createSignal } from 'solid-js';
import { callAction } from '@ferndev/core';

interface LikeReply {
  liked: boolean;
  count: number;
}

interface LikeButtonProps {
  postId: number;
  initialLikes: number;
  initialLiked: boolean;
  nonce: string;
}

export default function LikeButton(props: LikeButtonProps) {
  const [likes, setLikes] = createSignal(props.initialLikes);
  const [liked, setLiked] = createSignal(props.initialLiked);
  const [loading, setLoading] = createSignal(false);
  const [error, setError] = createSignal<string | null>(null);

  const handleLike = async () => {
    setLoading(true);
    setError(null);

    const reply = await callAction<LikeReply>(
      'likePost',
      { postId: props.postId },
      props.nonce
    );

    setLoading(false);

    if (reply.status === 'error') {
      setError('Failed to update like. Please try again.');
      console.error(reply.error);
      return;
    }

    setLiked(reply.data.liked);
    setLikes(reply.data.count);
  };

  return (
    <div class="like-button-container">
      <button
        class={`like-button ${liked() ? 'liked' : ''}`}
        onClick={handleLike}
        disabled={loading()}
        aria-label={liked() ? 'Unlike post' : 'Like post'}
      >
        <svg
          class="heart-icon"
          fill={liked() ? 'currentColor' : 'none'}
          stroke="currentColor"
          viewBox="0 0 24 24"
        >
          <path
            stroke-linecap="round"
            stroke-linejoin="round"
            stroke-width="2"
            d="M4.318 6.318a4.5 4.5 0 000 6.364L12 20.364l7.682-7.682a4.5 4.5 0 00-6.364-6.364L12 7.636l-1.318-1.318a4.5 4.5 0 00-6.364 0z"
          />
        </svg>
        <span class="like-count">{likes()}</span>
      </button>

      {error() && (
        <p class="error-message">{error()}</p>
      )}
    </div>
  );
}
```

## Astro Template

```astro
---
// resources/src/pages/Post.astro
import LikeButton from '../components/LikeButton';

interface Props {
  title: string;
  content: string;
  postId: number;
  likes: number;
  userHasLiked: boolean;
  canLike: boolean;
  nonces: {
    like_post: string;
  };
}

const { title, content, postId, likes, userHasLiked, canLike, nonces } = Astro.props;
---

<Layout title={title}>
  <article>
    <h1>{title}</h1>
    <div set:html={content} />

    <div class="post-actions">
      {canLike ? (
        <LikeButton
          client:load
          postId={postId}
          initialLikes={likes}
          initialLiked={userHasLiked}
          nonce={nonces.like_post}
        />
      ) : (
        <span class="like-count">{likes} likes</span>
      )}
    </div>
  </article>
</Layout>
```

## Advanced: Form Data Upload

For file uploads, pass a `FormData`. `callAction()` appends `action`, `_nonce` and `args[_nonce]` to it; its other fields become action arguments, and its files are read with `$request->getFiles()`:

```tsx
// Component with file upload
import { callAction } from '@ferndev/core';

async function uploadAvatar(file: File, nonce: string) {
  const formData = new FormData();
  formData.append('avatar', file);

  const reply = await callAction<{ url: string }>('uploadAvatar', formData, nonce);

  if (reply.status === 'error') {
    console.error('Upload failed:', reply.error.message);
    return;
  }

  console.log('Avatar uploaded:', reply.data.url);
}
```

## Controller for File Upload

```php
#[Action]
#[Nonce('upload_avatar')]
#[RequireCapabilities(['upload_files'])]
public function uploadAvatar(Request $request): Reply {
    $files = $request->getFiles() ?? [];

    if (!isset($files['avatar']['tmp_name'])) {
        return new Reply(400, [
            'message' => 'No file provided',
        ]);
    }

    $file = $files['avatar'];

    // wp_handle_upload() is an admin function: load it on the front end.
    require_once ABSPATH . 'wp-admin/includes/file.php';

    $uploadedFile = wp_handle_upload($file, ['test_form' => false]);

    if (isset($uploadedFile['error'])) {
        return new Reply(500, [
            'message' => $uploadedFile['error'],
        ]);
    }

    return new Reply(200, [
        'url' => $uploadedFile['url'],
    ]);
}
```

## Error Handling

`callAction()` never throws: it resolves to `{ status: 'ok', data }` or `{ status: 'error', error: { message, status?, code? } }`. A reply outside 2xx is an error: its `message` and `code` come from the JSON body the action returned (`message` falls back to `HTTP error <status>`). A network failure has `status` 500, a timeout `status` 408 (after 30 seconds, `{ timeout }` in the fourth argument changes it).

```typescript
const reply = await callAction<LikeReply>('likePost', { postId }, nonce);

if (reply.status === 'error') {
  switch (reply.error.status) {
    case 403:
      // An attribute refused the call: expired nonce (reload the page) or missing capability
      break;
    case 404:
      // Unknown action, a method without #[Action], or the action's own 404 ('post_not_found')
      console.error(reply.error.code, reply.error.message);
      break;
    default:
      console.error('Error:', reply.error.message);
  }
} else {
  // reply.data is a LikeReply
  console.log('Liked:', reply.data.liked);
}
```

In development, a refused call (403 or 404 from Fern) has a JSON body that says why, so `error.code` says why (`invalid_nonce`, `missing_capability`, `unknown_action`, `missing_action_attribute`, `wrong_controller`, `refused_by_filter`, `reserved_name`). In production its body is the bare text `Forbidden` or `Not Found`, and `error.code` is undefined.

## TypeScript Types

```typescript
import { callAction, defineAction, isOk } from '@ferndev/core';

// Define action response type
interface LikeReply {
  liked: boolean;
  count: number;
}

// Use with callAction: data is typed once the status is narrowed
const reply = await callAction<LikeReply>('likePost', { postId: 123 }, nonce);

if (isOk(reply)) {
  setLiked(reply.data.liked);
}

// Or bind the action name to its argument and reply types once
const likePost = defineAction<{ postId: number }, LikeReply>('likePost');
const result = await likePost({ postId: 123 }, nonce);
```

## Best Practices

1. **Always Use Nonces**: Protect all state-changing actions
2. **Loading States**: Show loading indicator during request
3. **Error Handling**: Display user-friendly error messages
4. **Optimistic Updates**: Update UI immediately, rollback on error
5. **Type Safety**: Use TypeScript interfaces for responses
6. **Validation**: Validate on both client and server
7. **HTTP Status Codes**: Return appropriate codes (400, 404, 500), with a `message` (and a `code` when the client must tell errors apart)
8. **User Feedback**: Show success/error messages

## Key Points

- **Separation of Concerns**: Controller delegates business logic to `LikeService`
- **Thin Controllers**: Controller only handles HTTP concerns (request/response)
- **Service Layer**: Business logic lives in dedicated service classes
- **Reusability**: Service methods can be used by multiple controllers
- `callAction(action, args?, nonce?, options?)` POSTs to `window.location.href`, the URL of the current page, with the `X-Fern-Action` header and the JSON body `{action, args: {...args, _nonce}, _nonce}`
- The action must belong to the controller of that page (or to its parent class or a trait it uses), and carry `#[Action]`
- `#[Nonce]` reads the nonce from `args._nonce`
- An array body is sent as JSON; actions can return any JSON-serializable array
- FormData is supported for file uploads
- Errors are returned in the `error` property of a `status: 'error'` result, never thrown
- Works from any client-side component (React, Solid, Vue, etc.)

## Architecture Benefits

**Controller Responsibilities:**
- Validate HTTP request parameters
- Check authentication/authorization
- Call service methods
- Format HTTP responses

**Service Responsibilities:**
- Business logic (toggle like, add/remove)
- Data validation (post exists)
- Data persistence (update meta)
- Data retrieval (get likes count)
