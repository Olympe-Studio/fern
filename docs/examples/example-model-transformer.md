# Example: Model Transformer

This example demonstrates splitting the work on posts in two classes, following the single responsibility principle: a Fern model that queries them, and a transformer that turns each `WP_Post` into the plain array a view reads.

## Use Case

You need to transform WordPress posts into a consistent, typed data structure for frontend consumption. The arrays hold only strings, numbers, booleans and nested arrays: the Remote engine can send them to the render server as JSON, and the cache can store them.

## File Structure

```
src/App/Models/Post.php
src/App/Transformers/PostTransformer.php
src/App/Transformers/AuthorTransformer.php
src/App/Transformers/CachedPostTransformer.php  (optional, see "Cached Transformations")
src/App/_cache.php                              (optional, see "Cached Transformations")
src/App/Controllers/BlogController.php
src/App/Controllers/SinglePostController.php
```

## Post Model

The model queries posts: Fern's finders (`latest()`, `findByIds()`, `search()`...) and the custom ones of the site. Each finder returns `WP_Post` objects and is bounded: it never loads every post unless the call asks for it (`'posts_per_page' => -1`); without a limit of its own, it stops at `DEFAULT_LIMIT` (100).

```php
<?php

declare(strict_types=1);

namespace App\Models;

use App\Transformers\PostTransformer;
use Fern\Core\Models\PostTypeModel;
use WP_Post;

class Post extends PostTypeModel {
    public static function getPostType(): string {
        return 'post';
    }

    /**
     * Get the latest posts that share a category with a post
     *
     * @param WP_Post $post  The current post
     * @param int     $limit Number of posts to return
     *
     * @return array<int|WP_Post> Related posts
     */
    public static function related(WP_Post $post, int $limit = 3): array {
        $categoryIds = wp_get_post_categories($post->ID);

        if (!is_array($categoryIds) || $categoryIds === []) {
            return [];
        }

        return self::latest($limit, [
            'category__in' => $categoryIds,
            'post__not_in' => [$post->ID],
            'prime' => PostTransformer::PRIMES,
        ]);
    }
}
```

## Post Transformer

The transformer reads posts and never queries them. `PRIMES` names what it reads for each post: pass it as `prime` to the query that loads them, and the images, terms and authors of the whole list load in a few queries instead of a few per post.

```php
<?php

declare(strict_types=1);

namespace App\Transformers;

use WP_Post;
use WP_Term;

class PostTransformer {
    /** What transform() and summary() read: the `prime` of the queries that load the posts */
    public const PRIMES = ['thumbnails', 'terms', 'authors'];

    /**
     * Transform posts to list items
     *
     * @param array<int|WP_Post> $posts What a finder or a query returns
     *
     * @return array<int, array<string, mixed>> Transformed posts
     */
    public static function toArray(array $posts): array {
        $items = [];

        foreach ($posts as $post) {
            if ($post instanceof WP_Post) {
                $items[] = self::summary($post);
            }
        }

        return $items;
    }

    /**
     * Transform a post to a list item: no content, no author
     *
     * @param WP_Post $post The post
     *
     * @return array<string, mixed> Transformed post data
     */
    public static function summary(WP_Post $post): array {
        return [
            'id' => $post->ID,
            'title' => get_the_title($post),
            'excerpt' => wp_trim_words(get_the_excerpt($post), 40),
            'url' => (string) get_permalink($post),
            'date' => self::formatDate($post),
            'thumbnail' => self::getThumbnail($post),
            'categories' => self::getTerms($post, 'category'),
        ];
    }

    /**
     * Transform a post to everything its page shows
     *
     * @param WP_Post $post The post
     *
     * @return array<string, mixed> Transformed post data
     */
    public static function transform(WP_Post $post): array {
        return self::summary($post) + [
            'content' => (string) apply_filters('the_content', $post->post_content),
            'author' => AuthorTransformer::transform((int) $post->post_author),
            'tags' => self::getTerms($post, 'post_tag'),
            'readingTime' => self::calculateReadingTime($post),
        ];
    }

    /**
     * Get formatted post date
     *
     * @param WP_Post $post The post
     *
     * @return array<string, int|string> Date information
     */
    private static function formatDate(WP_Post $post): array {
        return [
            'published' => (string) get_the_date('F j, Y', $post),
            'iso' => (string) get_the_date('c', $post),
            'timestamp' => (int) get_post_timestamp($post),
        ];
    }

    /**
     * Get post thumbnail data
     *
     * @param WP_Post $post The post
     *
     * @return array<string, int|string>|null Thumbnail data
     */
    private static function getThumbnail(WP_Post $post): ?array {
        $imageId = get_post_thumbnail_id($post);

        if (!$imageId) {
            return null;
        }

        $image = wp_get_attachment_image_src($imageId, 'large');

        if ($image === false) {
            return null;
        }

        return [
            'url' => $image[0],
            'alt' => (string) get_post_meta($imageId, '_wp_attachment_image_alt', true),
            'width' => $image[1],
            'height' => $image[2],
        ];
    }

    /**
     * Get the terms of a post in a taxonomy
     *
     * @param WP_Post $post     The post
     * @param string  $taxonomy The taxonomy
     *
     * @return array<int, array<string, int|string>> Terms
     */
    private static function getTerms(WP_Post $post, string $taxonomy): array {
        $terms = get_the_terms($post, $taxonomy);

        if (!is_array($terms)) {
            return [];
        }

        return array_map(fn (WP_Term $term): array => [
            'id' => $term->term_id,
            'name' => $term->name,
            'slug' => $term->slug,
            'url' => self::termLink($term),
        ], $terms);
    }

    /**
     * Get the URL of a term
     *
     * @param WP_Term $term The term
     *
     * @return string The URL, empty when WordPress gives an error
     */
    private static function termLink(WP_Term $term): string {
        $link = get_term_link($term);

        return is_string($link) ? $link : '';
    }

    /**
     * Calculate estimated reading time
     *
     * @param WP_Post $post The post
     *
     * @return int Reading time in minutes
     */
    private static function calculateReadingTime(WP_Post $post): int {
        $wordCount = str_word_count(wp_strip_all_tags($post->post_content));
        $wordsPerMinute = 200;

        return max(1, (int) ceil($wordCount / $wordsPerMinute));
    }
}
```

The term links lead to category and tag archives: Fern answers them 404 unless `core.routes.enable` lists `category_archive` and `tag_archive`. Leave the `url` out, or turn those routes on.

## Author Transformer

```php
<?php

declare(strict_types=1);

namespace App\Transformers;

use WP_User;

class AuthorTransformer {
    /**
     * Transform a user to author data
     *
     * @param int $userId The user ID (`post_author` of a post)
     *
     * @return array<string, mixed>|null Author data, null when the user does not exist
     */
    public static function transform(int $userId): ?array {
        $user = get_userdata($userId);

        if (!$user instanceof WP_User) {
            return null;
        }

        return [
            'id' => $user->ID,
            'name' => $user->display_name,
            'avatar' => self::getAvatar($user),
            'bio' => (string) get_user_meta($user->ID, 'description', true),
            'socialLinks' => self::getSocialLinks($user),
        ];
    }

    /**
     * Get author avatar data
     *
     * @param WP_User $user The user
     *
     * @return array<string, int|string> Avatar data
     */
    private static function getAvatar(WP_User $user): array {
        return [
            'url' => (string) get_avatar_url($user->ID, ['size' => 96]),
            'size' => 96,
        ];
    }

    /**
     * Get author social links
     *
     * @param WP_User $user The user
     *
     * @return array<string, string> Social media links
     */
    private static function getSocialLinks(WP_User $user): array {
        return [
            'twitter' => (string) get_user_meta($user->ID, 'twitter', true),
            'linkedin' => (string) get_user_meta($user->ID, 'linkedin', true),
            'github' => (string) get_user_meta($user->ID, 'github', true),
        ];
    }
}
```

The author has no `url`: author archives answer 404 unless `core.routes.enable` lists `author_archive`.

## Usage in Controller

The blog is the posts page of *Settings › Reading*: Fern resolves it by that page's ID, here 7.

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Post;
use App\Transformers\PostTransformer;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;

class BlogController extends Singleton implements Controller {
    public static string $handle = '7'; // the ID of the posts page

    /**
     * Handle the blog page request
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $posts = Post::latest(10, ['prime' => PostTransformer::PRIMES]);

        return new Reply(200, Views::render('BlogArchive', [
            'title' => 'Blog',
            'posts' => PostTransformer::toArray($posts),
        ]));
    }
}
```

## Single Post Controller

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Post;
use App\Transformers\PostTransformer;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use WP_Post;

class SinglePostController extends Singleton implements Controller {
    public static string $handle = 'post';

    /**
     * Handle single post view
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $post = get_post($request->getId());

        if (!$post instanceof WP_Post) {
            return new Reply(404, 'Post not found', 'text/plain');
        }

        return new Reply(200, Views::render('SinglePost', [
            'post' => PostTransformer::transform($post),
            'relatedPosts' => PostTransformer::toArray(Post::related($post)),
        ]));
    }
}
```

## Frontend Template

```astro
---
// resources/src/pages/SinglePost.astro
interface Props {
  post: {
    id: number;
    title: string;
    content: string;
    excerpt: string;
    url: string;
    date: {
      published: string;
      iso: string;
      timestamp: number;
    };
    author: {
      id: number;
      name: string;
      avatar: { url: string; size: number };
      bio: string;
      socialLinks: { twitter: string; linkedin: string; github: string };
    } | null;
    thumbnail: {
      url: string;
      alt: string;
      width: number;
      height: number;
    } | null;
    categories: Array<{ id: number; name: string; slug: string; url: string }>;
    tags: Array<{ id: number; name: string; slug: string; url: string }>;
    readingTime: number;
  };
  relatedPosts: Array<{ id: number; title: string; excerpt: string; url: string }>;
}

const { post, relatedPosts } = Astro.props;
---

<Layout title={post.title}>
  <article class="single-post">
    <header class="post-header">
      {post.thumbnail && (
        <img
          src={post.thumbnail.url}
          alt={post.thumbnail.alt}
          class="post-thumbnail"
        />
      )}

      <h1>{post.title}</h1>

      <div class="post-meta">
        {post.author && (
          <div class="author-info">
            <img src={post.author.avatar.url} alt={post.author.name} />
            <span>{post.author.name}</span>
          </div>
        )}

        <time datetime={post.date.iso}>{post.date.published}</time>
        <span>{post.readingTime} min read</span>
      </div>

      {post.categories.length > 0 && (
        <div class="categories">
          {post.categories.map(cat => (
            <a href={cat.url} class="category-badge">
              {cat.name}
            </a>
          ))}
        </div>
      )}
    </header>

    <div class="post-content" set:html={post.content} />

    {post.tags.length > 0 && (
      <footer class="post-footer">
        <div class="tags">
          {post.tags.map(tag => (
            <a href={tag.url} class="tag">#{tag.name}</a>
          ))}
        </div>
      </footer>
    )}
  </article>

  {relatedPosts.length > 0 && (
    <section class="related-posts">
      <h2>Related Posts</h2>
      <div class="posts-grid">
        {relatedPosts.map(relatedPost => (
          <article class="post-card">
            <a href={relatedPost.url}>
              <h3>{relatedPost.title}</h3>
              <p>{relatedPost.excerpt}</p>
            </a>
          </article>
        ))}
      </div>
    </section>
  )}
</Layout>
```

## Advanced: Cached Transformations

`transform()` runs the `the_content` filters (blocks, shortcodes, embeds) on every request. To keep its result across requests, cache it in Fern's persistent cache, keyed by the post, and delete the entry when the post is saved:

```php
<?php

declare(strict_types=1);

namespace App\Transformers;

use Fern\Core\Utils\Cache;
use WP_Post;

class CachedPostTransformer {
    /**
     * The transformed post, kept for an hour across requests
     *
     * @param WP_Post $post The post
     *
     * @return array<string, mixed> Transformed post data
     */
    public static function transform(WP_Post $post): array {
        $key = self::key($post->ID);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $data = PostTransformer::transform($post);
        Cache::set($key, $data, true, HOUR_IN_SECONDS);

        return $data;
    }

    /**
     * The cache key of a post
     *
     * @param int $postId The post ID
     */
    public static function key(int $postId): string {
        return "post_transform_{$postId}";
    }
}
```

```php
// src/App/_cache.php: underscore files of App/ are included on every request
use App\Transformers\CachedPostTransformer;
use Fern\Core\Utils\Cache;
use Fern\Core\Wordpress\Events;

Events::on('save_post', function (int $postId): void {
    Cache::delete(CachedPostTransformer::key($postId));
}, 10, 1);
```

`SinglePostController` then calls `CachedPostTransformer::transform($post)` instead of `PostTransformer::transform($post)`.

`Cache::get()` takes only the key and returns `null` on a miss; `Cache::set($key, $value, true, $seconds)` writes the entry to the persistent cache (the object cache when the site has a persistent one, otherwise a transient). `Cache::useMemo()` does the same in one call, keyed by where its callback is written and by its dependencies; it returns a function to call:

```php
use App\Transformers\PostTransformer;
use Fern\Core\Utils\Cache;

$data = Cache::useMemo(
    fn (): array => PostTransformer::transform($post),
    [$post->ID, $post->post_modified_gmt], // a new entry when the post changes
    HOUR_IN_SECONDS,
    true,
)();
```

The cached array also holds the author and the terms: a change to them shows when the entry expires, or when the post is saved again.

## Best Practices

1. **Queries in the Model**: Finders and custom queries live in the `PostTypeModel` subclass; the transformer only reads the posts it is given
2. **Prime What You Read**: Pass the transformer's `PRIMES` as `prime` to the query that loads the posts
3. **Type Hints**: Always specify input/output types
4. **Null Safety**: Handle missing images, terms and authors
5. **Single Responsibility**: Each method does one thing
6. **Reusable**: Models and transformers can be used across multiple controllers
7. **Consistent Structure**: All transformed data has the same shape
8. **Frontend-Friendly**: Plain arrays, shaped for what the view shows
9. **Performance**: Consider caching for expensive operations

## Key Points

- The model (`Post extends PostTypeModel`) queries; the transformer maps a `WP_Post` to an array
- Static methods for pure transformations
- Nested transformations (author within post)
- Defensive programming (check for null, empty arrays, `WP_Error`)
- Clear separation: Controller fetches through the model, transformer shapes, View renders
- No WordPress object reaches the view: the data can be JSON-encoded and cached
- Follows KISS and single responsibility principles
