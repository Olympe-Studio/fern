# Example: Cached Action

This example demonstrates using the `#[CacheReply]` attribute to cache expensive action responses.

## Use Case

You have an analytics dashboard that makes expensive database queries. Cache the results to improve performance.

## File Structure

```
src/App/Controllers/DashboardController.php
resources/src/pages/Dashboard.astro
resources/src/components/Analytics.tsx
resources/src/components/UserAnalytics.tsx
```

## Controller Implementation

The dashboard is a page of the site (ID 35) for its editors. `getStats` returns figures that are the same for everyone, so its cached reply is shared; `getUserStats` returns the figures of the user who calls it, so each user keeps their own.

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\CacheReply;
use Fern\Core\Services\Actions\Attributes\Nonce;
use Fern\Core\Services\Actions\Attributes\RequireCapabilities;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use WP_Post;

class DashboardController extends Singleton implements Controller {
    public static string $handle = '35'; // the ID of the "Dashboard" page

    /** @var array<string, int> The periods getStats accepts, in days */
    private const PERIODS = ['7d' => 7, '30d' => 30, '90d' => 90];

    /**
     * Handle dashboard page
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        return new Reply(200, Views::render('Dashboard', [
            'title' => 'Analytics Dashboard',
            'nonces' => [
                'get_stats' => wp_create_nonce('get_stats'),
                'get_user_stats' => wp_create_nonce('get_user_stats'),
            ],
        ]));
    }

    /**
     * Get the site's statistics for a period (cached for 1 hour, one reply per period)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with statistics
     */
    #[Action]
    #[Nonce('get_stats')]
    #[RequireCapabilities(['edit_posts'])]
    #[CacheReply(ttl: 3600, varyBy: ['period'])]
    public function getStats(Request $request): Reply {
        $period = $request->getAction()->get('period');

        if (!is_string($period) || !isset(self::PERIODS[$period])) {
            return new Reply(400, [
                'message' => 'Unknown period: use 7d, 30d or 90d',
            ]);
        }

        return new Reply(200, [
            'data' => $this->calculateStats(self::PERIODS[$period]),
            'cached_at' => time(),
        ]);
    }

    /**
     * Get the statistics of the current user (cached for 30 minutes, one reply per user)
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with user statistics
     */
    #[Action]
    #[Nonce('get_user_stats')]
    #[RequireCapabilities(['read'])]
    #[CacheReply(ttl: 1800)]
    public function getUserStats(Request $request): Reply {
        $userId = get_current_user_id();

        return new Reply(200, [
            'data' => $this->calculateUserStats($userId),
            'cached_at' => time(),
        ]);
    }

    /**
     * Calculate the site's statistics (expensive operation)
     *
     * @param int $days The length of the period
     *
     * @return array<string, mixed> Statistics data
     */
    private function calculateStats(int $days): array {
        global $wpdb;

        $totalPosts = wp_count_posts('post');
        $totalPages = wp_count_posts('page');
        $totalUsers = count_users();

        $recentPosts = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->posts}
             WHERE post_type = 'post' AND post_status = 'publish'
             AND post_date > DATE_SUB(NOW(), INTERVAL %d DAY)",
            $days
        ));

        return [
            'total_posts' => (int) $totalPosts->publish,
            'total_pages' => (int) $totalPages->publish,
            'total_users' => $totalUsers['total_users'],
            'recent_posts' => (int) $recentPosts,
            'popular_posts' => $this->getPopularPosts(),
        ];
    }

    /**
     * Get popular posts
     *
     * @return array<int, array<string, mixed>> Popular posts
     */
    private function getPopularPosts(): array {
        $posts = get_posts([
            'post_type' => 'post',
            'posts_per_page' => 5,
            'orderby' => 'comment_count',
            'order' => 'DESC',
        ]);

        return array_map(fn (WP_Post $post): array => [
            'id' => $post->ID,
            'title' => get_the_title($post),
            'url' => (string) get_permalink($post),
            'comments' => (int) $post->comment_count,
        ], $posts);
    }

    /**
     * Calculate user-specific statistics
     *
     * @param int $userId User ID
     *
     * @return array<string, mixed> User statistics
     */
    private function calculateUserStats(int $userId): array {
        global $wpdb;

        $userPosts = count_user_posts($userId);

        $userComments = $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->comments} WHERE user_id = %d",
            $userId
        ));

        return [
            'total_posts' => (int) $userPosts,
            'total_comments' => (int) $userComments,
            'recent_activity' => $this->getUserRecentActivity($userId),
        ];
    }

    /**
     * Get user recent activity
     *
     * @param int $userId User ID
     *
     * @return array<int, array<string, mixed>> Recent activity
     */
    private function getUserRecentActivity(int $userId): array {
        $posts = get_posts([
            'author' => $userId,
            'posts_per_page' => 5,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);

        return array_map(fn (WP_Post $post): array => [
            'title' => get_the_title($post),
            'date' => get_the_date('F j, Y', $post),
            'url' => (string) get_permalink($post),
        ], $posts);
    }
}
```

Fern checks `#[Nonce]` and `#[RequireCapabilities]` first, in the order they are written (403 at the first refusal); only then does `#[CacheReply]` replay the stored reply or run the action. A user without `edit_posts` never gets the shared reply of `getStats`.

## SolidJS Component

```tsx
// resources/src/components/Analytics.tsx
import { createSignal, onMount } from 'solid-js';
import { callAction } from '@ferndev/core';

interface AnalyticsProps {
  statsNonce: string;
  userStatsNonce: string;
}

interface Stats {
  total_posts: number;
  total_pages: number;
  total_users: number;
  recent_posts: number;
  popular_posts: Array<{
    id: number;
    title: string;
    url: string;
    comments: number;
  }>;
}

export default function Analytics(props: AnalyticsProps) {
  const [stats, setStats] = createSignal<Stats | null>(null);
  const [loading, setLoading] = createSignal(true);
  const [error, setError] = createSignal<string | null>(null);
  const [cachedAt, setCachedAt] = createSignal<number | null>(null);
  const [period, setPeriod] = createSignal<'7d' | '30d' | '90d'>('30d');

  const loadStats = async () => {
    setLoading(true);
    setError(null);

    const reply = await callAction<{ data: Stats; cached_at: number }>(
      'getStats',
      { period: period() },
      props.statsNonce
    );

    setLoading(false);

    if (reply.status === 'error') {
      setError('Failed to load statistics');
      return;
    }

    setStats(reply.data.data);
    setCachedAt(reply.data.cached_at);
  };

  const refreshStats = async () => {
    // Calls the action again: until the TTL expires, the reply comes from the cache,
    // with the same cached_at.
    await loadStats();
  };

  onMount(() => {
    loadStats();
  });

  return (
    <div class="analytics-dashboard">
      {loading() && <p>Loading statistics...</p>}

      {error() && (
        <div class="error-message">{error()}</div>
      )}

      {stats() && (
        <>
          <div class="stats-header">
            <h2>Analytics Overview</h2>
            <select
              value={period()}
              onChange={(e) => {
                setPeriod(e.currentTarget.value as '7d' | '30d' | '90d');
                loadStats();
              }}
            >
              <option value="7d">Last 7 days</option>
              <option value="30d">Last 30 days</option>
              <option value="90d">Last 90 days</option>
            </select>
            <button onClick={refreshStats} class="refresh-btn">
              Refresh
            </button>
            {cachedAt() && (
              <small class="cache-info">
                Cached at: {new Date(cachedAt()! * 1000).toLocaleTimeString()}
              </small>
            )}
          </div>

          <div class="stats-grid">
            <div class="stat-card">
              <h3>Total Posts</h3>
              <p class="stat-value">{stats()!.total_posts}</p>
            </div>

            <div class="stat-card">
              <h3>Total Pages</h3>
              <p class="stat-value">{stats()!.total_pages}</p>
            </div>

            <div class="stat-card">
              <h3>Total Users</h3>
              <p class="stat-value">{stats()!.total_users}</p>
            </div>

            <div class="stat-card">
              <h3>Posts (Period)</h3>
              <p class="stat-value">{stats()!.recent_posts}</p>
            </div>
          </div>

          <div class="popular-posts">
            <h3>Popular Posts</h3>
            <ul>
              {stats()!.popular_posts.map(post => (
                <li>
                  <a href={post.url}>{post.title}</a>
                  <span class="comment-count">
                    {post.comments} comments
                  </span>
                </li>
              ))}
            </ul>
          </div>
        </>
      )}
    </div>
  );
}
```

## User-Specific Analytics Component

```tsx
// resources/src/components/UserAnalytics.tsx
import { createSignal, onMount } from 'solid-js';
import { callAction } from '@ferndev/core';

interface UserAnalyticsProps {
  nonce: string;
}

interface UserStats {
  total_posts: number;
  total_comments: number;
}

export default function UserAnalytics(props: UserAnalyticsProps) {
  const [stats, setStats] = createSignal<UserStats | null>(null);
  const [loading, setLoading] = createSignal(false);

  onMount(async () => {
    // No argument: the server reads the current user, and caches one reply per user.
    setLoading(true);

    const reply = await callAction<{ data: UserStats }>('getUserStats', {}, props.nonce);

    setLoading(false);

    if (reply.status === 'ok') {
      setStats(reply.data.data);
    }
  });

  return (
    <div class="user-analytics">
      {loading() && <p>Loading user statistics...</p>}

      {stats() && (
        <div class="user-stats">
          <h3>Your Statistics</h3>
          <p>Total Posts: {stats()!.total_posts}</p>
          <p>Total Comments: {stats()!.total_comments}</p>
          {/* ... */}
        </div>
      )}
    </div>
  );
}
```

Never take the user from the arguments (`{ user_id: 42 }`) with `varyBy: ['user_id']`: a reply cached with `varyBy` is shared by every visitor who sends the same values, and anyone could read anyone's statistics.

## Cache Configuration

### One Reply per Logged-In User (no `varyBy`)

```php
#[Action]
#[CacheReply(ttl: 3600)] // Cache for 1 hour, one reply per logged-in user; a guest's call is not cached
public function myAction(Request $request): Reply {
    // ...
}
```

Without `varyBy`, each logged-in user has their own entry. A guest's call runs the action every time: Fern cannot tell guests apart, and a reply cached for one guest could carry what belongs to another (a cart, a currency, a language).

### Cache Shared by Guests

```php
// One reply for every guest (logged-in users keep one each).
// Only when the reply is the same for every guest: no session, cookie, cart, currency or language in it.
#[Action]
#[CacheReply(ttl: 3600, sharedByGuests: true)]
public function myPublicAction(Request $request): Reply {
    // ...
}
```

### Cache Varying by Parameters

```php
// One reply per combination of category and page, shared by every visitor, guests included
#[Action]
#[CacheReply(ttl: 900, varyBy: ['category', 'page'])]
public function getProducts(Request $request): Reply {
    $action = $request->getAction();
    $category = $action->get('category');
    $page = $action->get('page');

    // The reply must depend on these arguments only, not on who calls
}
```

With `varyBy`, the reply is keyed by the listed action arguments only, and served to anyone who sends the same values, logged in or not. Put nothing in it that depends on the visitor. `"7"` and `7` are two different entries; each new value is a new entry, so validate the arguments (a 400 reply is never cached).

### Cache with Custom Key

```php
#[Action]
#[CacheReply(ttl: 1800, key: 'my_custom_key')]
public function myAction(Request $request): Reply {
    // Stored under fern:action:cache:my_custom_key:user:<user ID>
}
```

`key` replaces the controller and action names in the cache key; the user ID or the `varyBy` hash still follows it.

## Manual Cache Invalidation

If you need to manually clear cached action responses:

```php
use Fern\Core\Utils\Cache;

// One reply without varyBy: the generated key (see below), here with key: 'my_custom_key' for user 7
Cache::delete('fern:action:cache:my_custom_key:user:7');

// The reply of getStats for the period "30d": the SHA-256 of the JSON of the varyBy arguments, in their order
Cache::delete('fern:action:cache:App\Controllers\DashboardController:getStats:'
    . hash('sha256', json_encode(['period' => '30d'], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)));

// Clear every Fern cache entry, cached replies included
Cache::flush();
```

## Cache Key Generation

Cache keys start with `fern:action:cache:`, followed by:
1. The controller class and the action name, `<class>:<action>` (or the `key` argument instead of both)
2. `:` and the SHA-256 of the JSON of the `varyBy` arguments when specified, so two different sets of values never share a key; otherwise `:user:` and the current user ID. Without `varyBy`, a guest's call is not cached, unless `sharedByGuests: true` gives all guests one shared entry (`...:user:0`)

Example generated keys: `fern:action:cache:App\Controllers\DashboardController:getStats:<sha256 of {"period":"30d"}>`, `fern:action:cache:App\Controllers\DashboardController:getUserStats:user:7`

## Performance Considerations

1. **Choose Appropriate TTL**: Balance freshness vs performance
2. **VaryBy Wisely**: Only vary by necessary parameters
3. **Monitor Cache Size**: Too many variations can bloat cache
4. **Clear on Update**: Invalidate cache when underlying data changes

## Best Practices

1. **Cache Expensive Operations**: Database queries, API calls, calculations
2. **Short TTL for Dynamic Data**: User-specific, frequently changing data
3. **Long TTL for Static Data**: Configuration, rarely changing content
4. **Document Cache Behavior**: Note TTL in comments
5. **Test Cache Invalidation**: Ensure caches clear when data updates
6. **Monitor Performance**: Measure impact of caching

## Key Points

- `#[CacheReply]` caches the entire Reply object, without its `Set-Cookie` header
- Only a 2xx reply is cached: the 400 of `getStats` for an unknown period is sent, never stored
- TTL is in seconds
- `varyBy` creates separate caches for parameter combinations, shared by every visitor
- Without `varyBy`: one entry per logged-in user, none for guests unless `sharedByGuests: true`
- Each reply is its own cache entry: in the object cache (group `fern-cache`) when the site has a persistent object cache, otherwise in a transient that WordPress does not autoload
- Combine with `#[Nonce]` and `#[RequireCapabilities]` for security
- Nonce, capability and `can_run` checks run before the cache is read, so a cached reply never skips them
- Cached responses bypass action execution entirely
- In development (`WP_ENV=development`), the cache is never read: every call runs the action
