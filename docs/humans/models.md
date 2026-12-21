# Models

> `PostTypeModel` and `TaxonomyModel`: static helpers for one post type or one taxonomy

## Overview

A model is a small class that names a post type (`Fern\Core\Models\PostTypeModel`) or a taxonomy (`Fern\Core\Models\TaxonomyModel`) and inherits static methods to find, create, update and delete its posts or terms. The finders run one `WP_Query` each, return at most `DEFAULT_LIMIT` (100) posts unless you ask for more, and skip the row count that only pagination needs. `prime` loads the featured images, terms and authors of a whole list at once, and `query()` returns the full `WP_Query` for a paginated list. Underneath it is plain WordPress: models return `WP_Post`, `WP_Term`, `WP_Query` and `WP_Term_Query` objects, and WordPress's query filters (`pre_get_posts`, `posts_where`...) apply to their queries.

## Quick start

```php
<?php
// src/App/Models/Article.php
declare(strict_types=1);

namespace App\Models;

use Fern\Core\Models\PostTypeModel;

class Article extends PostTypeModel {
    public static function getPostType(): string {
        return 'article';
    }
}
```

```php
<?php
// src/App/Models/Topic.php
declare(strict_types=1);

namespace App\Models;

use Fern\Core\Models\TaxonomyModel;

class Topic extends TaxonomyModel {
    public static function getTaxonomy(): string {
        return 'topic';
    }
}
```

```php
use App\Models\Article;
use App\Models\Topic;

$articles = Article::latest(12, ['prime' => ['thumbnails', 'terms']]); // 12 newest, images and terms loaded
$article = Article::getById(42);                                      // WP_Post or null
$topicsByPost = Topic::getForPosts(Article::ids(['posts_per_page' => 12]));
```

---

## Declaring a model

- Extend `PostTypeModel` and implement `public static function getPostType(): string`, or extend `TaxonomyModel` and implement `public static function getTaxonomy(): string`.
- The model does not register the post type or the taxonomy. Register it yourself on `init` (`register_post_type()`, `register_taxonomy()`), for example in an `App/_postTypes.php` file.
- Fern loads controllers and the `App/_*.php` files, not other classes. Your Composer autoloader loads the model, as it loads `App\App`.
- Every method is static and reads `static::getPostType()` or `static::getTaxonomy()`. You never create an instance.
- Add your own finders as static methods that call the inherited ones:

```php
<?php
// src/App/Models/Article.php
declare(strict_types=1);

namespace App\Models;

use Fern\Core\Models\PostTypeModel;
use WP_Post;

class Article extends PostTypeModel {
    // At most 500 posts per finder for this model, instead of 100.
    public const DEFAULT_LIMIT = 500;

    public static function getPostType(): string {
        return 'article';
    }

    /**
     * @return array<int|WP_Post>
     */
    public static function featured(int $limit = 3): array {
        return static::latest($limit, [
            'meta_key' => 'featured',
            'meta_value' => '1',
            'prime' => ['thumbnails'],
        ]);
    }
}
```

Fern 3 added `ids()` to `PostTypeModel` and `getForPosts()` to `TaxonomyModel`. A Fern 2 model that declares a static method with one of these names and another signature must rename it.

---

## PostTypeModel

### Constants

| Constant | Value | Use |
|---|---|---|
| `DEFAULT_LIMIT` | `100` | Most posts a finder returns when neither the finder nor its caller sets `posts_per_page`. 100 is also the cap of `per_page` in the WordPress REST API. Redeclare it in a model to change it. |

### How the finders query

`latest()`, `findByIds()`, `findByAuthor()`, `findByDateRange()`, `search()`, `findByStatus()` and `ids()` all build one `WP_Query` from three layers, each overriding the one before:

1. Fern's defaults: `posts_per_page` = `DEFAULT_LIMIT`, `no_found_rows` = `true`, `ignore_sticky_posts` = `true`, `update_post_term_cache` = `false`.
2. The finder's own arguments (`orderby`, `author`, `date_query`...).
3. The `$args` you pass as the last argument: any `WP_Query` argument (`orderby`, `posts_per_page`, `post_status`, `meta_query`...), plus `prime`.

`post_type` is always the model's, even if `$args` sets another. What this means for a list:

- It is bounded: pass `['posts_per_page' => -1]` to one call to get every post.
- It does not count the matching rows (no `SQL_CALC_FOUND_ROWS`, no `FOUND_ROWS()`). A finder returns posts, never a page count: use [`query()`](#paginated-lists-query) for a paginated list.
- Sticky posts stay in their place. `['ignore_sticky_posts' => false]` puts them first again.
- It loads the meta of its posts in one query (WordPress's default), but not their terms: ask for them with [`prime`](#preloading-prime).
- WordPress's defaults apply to everything else, such as the post status (published posts) and the order (`date`, newest first).

### Preloading: `prime`

`prime` loads, for all the posts of a list at once, what a template reads post by post. Without it, each `get_the_post_thumbnail_url()` costs two queries per post (the image and its meta), and each `get_the_terms()` one or two. Every finder and `query()` accept it in `$args`.

| `prime` | Loads | With |
|---|---|---|
| `thumbnails` | the featured images and their meta | `update_post_thumbnail_cache()` |
| `terms` | the terms of every taxonomy of the posts | `update_post_term_cache` |
| `authors` | the authors and their meta | `update_post_author_caches()` |

```php
use App\Models\Article;

$articles = Article::latest(12, ['prime' => ['thumbnails', 'terms', 'authors']]);

foreach ($articles as $article) {
    $image = get_the_post_thumbnail_url($article, 'medium');                    // no query
    $topics = get_the_terms($article, 'topic');                                 // no query
    $author = get_the_author_meta('display_name', (int) $article->post_author); // no query
}
```

Measured on a real site (12 blog posts, no persistent object cache): 33 queries without `prime`, 11 with it, and 11 for 3 posts as for 12.

- `prime` takes a list or a single name (`'prime' => 'thumbnails'`).
- An unknown name throws an `InvalidArgumentException` (`Unknown prime "thumbnail": use thumbnails, terms or authors.`).
- It does nothing on a list of IDs (`ids()`, or `'fields' => 'ids'`).

### Paginated lists: `query()`

#### `query(array $args = []): WP_Query`

The `WP_Query` of the model's post type, with WordPress's defaults: `posts_per_page` from *Settings › Reading*, and the count of matching rows that `found_posts` and `max_num_pages` need. It takes `prime` too. It is the method to use for a list with pages; the finders skip the count.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$args` | `array<string, mixed>` | `[]` | `WP_Query` arguments, plus `prime` |

**Returns:** `WP_Query` - the query, already run: read `->posts`, `->found_posts`, `->max_num_pages`

**Throws:** `InvalidArgumentException` when `prime` names something else than `thumbnails`, `terms` or `authors`

**Example:**
```php
use App\Models\Article;
use Fern\Core\Services\Pagination\Pagination;

$query = Article::query([
    'paged' => Pagination::getCurrentPage(),
    'posts_per_page' => 12,
    'prime' => ['thumbnails'],
]);

$articles = $query->posts;
$pages = $query->max_num_pages;
```

See [Pagination](./pagination.md) to turn `max_num_pages` into links.

### Finders

#### `latest(int $limit = 10, array $args = []): array`

The newest posts first (`orderby` `date`, `order` `DESC`).

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$limit` | `int` | `10` | Number of posts; `-1` for all |
| `$args` | `array<string, mixed>` | `[]` | `WP_Query` arguments that override the finder's, plus `prime` |

**Returns:** `array<int|WP_Post>` - the posts (IDs when `$args` sets `'fields' => 'ids'`)

**Example:**
```php
use App\Models\Article;

$news = Article::latest(5, ['prime' => ['thumbnails']]);
$drafts = Article::latest(20, ['post_status' => 'draft']);
```

---

#### `findByIds(array $ids, array $args = []): array`

The posts with these IDs, in the order of `$ids` (`orderby` `post__in`), at most one per ID. An empty `$ids` returns `[]` without a query.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$ids` | `array<int>` | | Post IDs |
| `$args` | `array<string, mixed>` | `[]` | `WP_Query` arguments that override the finder's, plus `prime` |

**Returns:** `array<int, WP_Post>` - the posts found. An ID of another post type, or of a post the query does not show (a draft, by default), is left out.

**Example:**
```php
use App\Models\Article;

// IDs picked in an ACF relationship field, kept in the editor's order.
$related = Article::findByIds([12, 7, 31], ['prime' => ['thumbnails']]);
```

---

#### `findByAuthor(int $authorId, ?int $limit = null, array $args = []): array`

The posts of one author.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$authorId` | `int` | | User ID |
| `$limit` | `int\|null` | `null` | Number of posts; `null` for `DEFAULT_LIMIT`, `-1` for all |
| `$args` | `array<string, mixed>` | `[]` | `WP_Query` arguments that override the finder's, plus `prime` |

**Returns:** `array<int|WP_Post>`

**Example:**
```php
use App\Models\Article;

$mine = Article::findByAuthor(get_current_user_id(), 20);
```

In Fern 2 the second argument was `int $limit = -1` (every post). It is now `null` by default: `DEFAULT_LIMIT` posts.

---

#### `findByDateRange(string $after, string $before, array $args = []): array`

The posts published between two dates, both days included (`date_query` with `inclusive`).

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$after` | `string` | | First day, `Y-m-d` |
| `$before` | `string` | | Last day, `Y-m-d` |
| `$args` | `array<string, mixed>` | `[]` | `WP_Query` arguments that override the finder's, plus `prime` |

**Returns:** `array<int|WP_Post>` - at most `DEFAULT_LIMIT` posts

**Example:**
```php
use App\Models\Article;

$december = Article::findByDateRange('2026-12-01', '2026-12-31', ['posts_per_page' => -1]);
```

---

#### `search(string $search, array $extraArgs = []): array`

The posts matching a WordPress search (`s`: title, excerpt and content).

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$search` | `string` | | Search terms |
| `$extraArgs` | `array<string, mixed>` | `[]` | `WP_Query` arguments that override the finder's, plus `prime` |

**Returns:** `array<int|WP_Post>` - at most `DEFAULT_LIMIT` posts

**Example:**
```php
use App\Models\Article;

$results = Article::search('stainless steel', ['posts_per_page' => 10]);
```

---

#### `findByStatus(string $status, array $args = []): array`

The posts with one status (`publish`, `draft`, `pending`, `private`, `future`, `trash`, or `any`).

**Returns:** `array<int|WP_Post>` - at most `DEFAULT_LIMIT` posts

**Example:**
```php
use App\Models\Article;

$pending = Article::findByStatus('pending', ['orderby' => 'modified']);
```

---

#### `ids(array $args = []): array`

The IDs of the posts matching the arguments, without loading the posts (`'fields' => 'ids'`).

**Returns:** `array<int, int>` - at most `DEFAULT_LIMIT` IDs unless `$args` sets `posts_per_page`

**Example:**
```php
use App\Models\Article;

$ids = Article::ids(['meta_key' => 'featured', 'meta_value' => '1']);
$all = Article::ids(['posts_per_page' => -1]);
```

### Single posts

#### `getById(int $id, string $output = OBJECT, string $filter = 'raw'): WP_Post|array|null`

`get_post($id, $output, $filter)`.

**Returns:** `WP_Post` (or an array with `ARRAY_A` / `ARRAY_N`), `null` when no post has this ID

**Example:**
```php
use App\Models\Article;

$article = Article::getById(42);

if ($article instanceof WP_Post) {
    $title = get_the_title($article);
}
```

It does not check the post type: `Article::getById()` returns a page as well. Test `$post->post_type` when the ID comes from the visitor.

---

#### `exists(int $id): bool`

Whether a post has this ID (`getById()` returns a `WP_Post`). Like `getById()`, it does not check the post type.

```php
use App\Models\Article;

$id = (int) $request->getUrlParam('id');
$reply = Article::exists($id) ? new Reply(200, ['id' => $id]) : new Reply(404, ['message' => 'Not found']);
```

---

#### `create(array $data): int|WP_Error`

`wp_insert_post()` with the model's `post_type` and `$data` (`post_title`, `post_content`, `post_status`, `post_author`, `post_excerpt`, `post_date`, `post_parent`, `menu_order`, `post_name`, `meta_input`...).

**Returns:** `int|WP_Error` - the new post's ID, or a `WP_Error` when WordPress refuses it

**Example:**
```php
use App\Models\Article;

$id = Article::create([
    'post_title' => 'Spring catalogue',
    'post_status' => 'draft',
    'meta_input' => ['featured' => '1'],
]);

if ($id instanceof WP_Error) {
    Logger::error('Article not created', ['error' => $id->get_error_message()]);
}
```

---

#### `update(int $id, array $data): int|WP_Error`

`wp_update_post()` on post `$id` with `$data`, the model's `post_type`, a `WP_Error` on failure, and the hooks that run after a save (`wp_after_insert_post`).

**Returns:** `int|WP_Error` - the post ID, or a `WP_Error`

**Example:**
```php
use App\Models\Article;

Article::update(42, ['post_status' => 'publish']);
```

`update()` writes the model's post type on the post: `Article::update()` on the ID of a page turns that page into an article. Check the type first when the ID comes from outside.

---

#### `delete(int $id, bool $force = false): WP_Post|false|null`

`wp_delete_post($id, $force)`. It does not check the post type.

WordPress moves only posts and pages to the trash. A post of a custom post type is deleted for good, with its meta and comments, whatever `$force` says. For a post or a page, `$force = true` skips the trash.

**Returns:** `WP_Post|false|null` - the deleted post, `false` or `null` on failure

```php
use App\Models\Article;

Article::delete(42);            // 'article' is a custom post type: deleted for good
wp_trash_post(42);              // to the trash, for any post type
```

---

#### `getStatusCounts(string $status = 'any'): array|int`

The number of posts of the model's type per status, from `wp_count_posts()`.

**Returns:** with `'any'`, `array<string, int>` keyed by status (`['publish' => 120, 'draft' => 3, 'trash' => 0, ...]`); with a status, its count as an `int`

```php
use App\Models\Article;

$published = Article::getStatusCounts('publish');
$byStatus = Article::getStatusCounts();
```

---

## TaxonomyModel

### Constants

| Constant | Value | Use |
|---|---|---|
| `DEFAULT_LIMIT` | `100` | Most terms `query()` returns when the arguments do not set `number`. Redeclare it in a model to change it. |

### Methods

#### `query(array $args = []): WP_Term_Query`

A `WP_Term_Query` on the model's taxonomy, with `number` = `DEFAULT_LIMIT` unless `$args` sets it (`0` for every term).

**Returns:** `WP_Term_Query` - already run: read `->terms`. Calling `->get_terms()` on it runs the query again.

**Example:**
```php
use App\Models\Topic;

$topics = Topic::query(['orderby' => 'name'])->terms;   // at most 100 terms with posts
$all = Topic::query(['number' => 0, 'hide_empty' => false])->terms;
```

`WP_Term_Query`'s own defaults apply: `hide_empty` is `true`, so a term without posts is left out unless you pass `'hide_empty' => false`.

---

#### `getById(int $id, string $output = OBJECT, string $filter = 'raw'): mixed`

`get_term($id, <taxonomy>, $output, $filter)`.

**Returns:** `WP_Term` (or an array), `null` when no term of this taxonomy has this ID, `WP_Error` when the taxonomy is not registered

```php
use App\Models\Topic;

$topic = Topic::getById($termId);
```

---

#### `findBySlug(string $slug, string $output = OBJECT, string $filter = 'raw'): mixed`

`get_term_by('slug', $slug, <taxonomy>, $output, $filter)`.

**Returns:** `WP_Term` (or an array), `false` when no term has this slug

```php
use App\Models\Topic;

$topic = Topic::findBySlug('maintenance');
```

---

#### `getForPost(int $postId): mixed`

The terms of one post in this taxonomy: what `get_the_terms()` returns.

**Returns:** `WP_Term[]`, `false` when the post has none, `WP_Error` when the taxonomy is not registered

```php
use App\Models\Topic;

$terms = Topic::getForPost($postId);
$names = is_array($terms) ? wp_list_pluck($terms, 'name') : [];
```

---

#### `getForPosts(array $postIds): array`

The terms of several posts, loaded at once. It first loads the posts not in the cache yet, then the terms of all of them, in a fixed number of queries whatever the number of posts (12 posts: 55 queries with `getForPost()` in a loop, 5 with `getForPosts()`).

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$postIds` | `array<int>` | | Post IDs; duplicates are ignored |

**Returns:** `array<int, array<int, WP_Term>>` - each post's terms by post ID, `[]` for a post without terms. An empty `$postIds` returns `[]`.

**Example:**
```php
use App\Models\Article;
use App\Models\Topic;

$ids = Article::ids(['posts_per_page' => 12]);
$topicsByPost = Topic::getForPosts($ids);   // [12 => [WP_Term, ...], 15 => [], ...]

foreach ($ids as $id) {
    $names = wp_list_pluck($topicsByPost[$id], 'name');
}
```

---

#### `getAncestors(int $termId): array`

The ancestors of a term, from its parent to the root. It reads the parent, then loads the rest of the chain in one query from WordPress's map of the taxonomy's parents, so the number of queries does not grow with the depth. It stops at a missing parent or a loop.

**Returns:** `array<int, WP_Term>` - parent first, root last; `[]` for a top-level term

**Throws:** `InvalidArgumentException` (`Term not found`) when no term of this taxonomy has this ID

**Example:**
```php
use App\Models\Topic;

$trail = array_reverse(Topic::getAncestors($termId)); // root first, for a breadcrumb

foreach ($trail as $ancestor) {
    $links[] = ['label' => $ancestor->name, 'url' => get_term_link($ancestor)];
}
```

---

#### `create(string $name, array $args = []): mixed`

`wp_insert_term($name, <taxonomy>, $args)`; `$args` takes `slug`, `description`, `parent`, `alias_of`.

**Returns:** `array{term_id: int, term_taxonomy_id: int}` or `WP_Error` (a term with this name already exists, for example)

```php
use App\Models\Topic;

$result = Topic::create('Maintenance', ['slug' => 'maintenance']);
```

---

#### `update(int $id, array $args): mixed`

`wp_update_term($id, <taxonomy>, $args)` (`name`, `slug`, `description`, `parent`...).

**Returns:** `array{term_id: int, term_taxonomy_id: int}` or `WP_Error`

```php
use App\Models\Topic;

Topic::update($termId, ['description' => 'Care and repair']);
```

---

#### `delete(int $id): mixed`

`wp_delete_term($id, <taxonomy>)`.

**Returns:** `true` on success, `false` when the term does not exist, `0` for the default category, `WP_Error` when the taxonomy does not exist

```php
use App\Models\Topic;

Topic::delete($termId);
```

---

#### `attachToPost(int $postId, array $termIds, bool $append = false): mixed`

`wp_set_object_terms()`: sets the post's terms in this taxonomy. Without `$append`, it replaces the terms the post had; with it, it adds to them. Pass term IDs as integers: WordPress reads a string as a slug or a name, and creates the term when none matches.

**Returns:** the term taxonomy IDs (`array`), or `WP_Error`

```php
use App\Models\Topic;

Topic::attachToPost($postId, [4, 9]);
Topic::attachToPost($postId, [12], true);
```

---

#### `detachFromPost(int $postId): mixed`

Removes every term of this taxonomy from the post (`wp_set_object_terms()` with `[]`).

```php
use App\Models\Topic;

Topic::detachFromPost($postId);
```

---

#### `exists(string $termName): bool`

Whether a term with this name or slug exists in the taxonomy (`term_exists()`).

```php
use App\Models\Topic;

if (!Topic::exists('Maintenance')) {
    Topic::create('Maintenance');
}
```

---

#### `getCounts(): array`

**Returns:** `array{total: int, with_posts: int}` - the number of terms, and of terms with at least one post (`0` when WordPress returns an error)

```php
use App\Models\Topic;

$counts = Topic::getCounts(); // ['total' => 14, 'with_posts' => 9]
```

---

## Hooks and configuration

Models apply no `fern:*` hook and read no config key. Their queries are `WP_Query` and `WP_Term_Query`, so WordPress's query hooks run on them. A `pre_get_posts` callback that tests `$query->is_main_query()` does not touch them.

---

## Pitfalls

- **A finder is not a paginated list.** It returns posts without counting the rows, so you cannot get a page count from it. Use `query()`.
- **The cap is silent.** A finder that matches 250 posts returns 100. Pass `['posts_per_page' => -1]` when you need them all, or redeclare `DEFAULT_LIMIT`.
- **Terms are not preloaded by the finders.** A template that calls `get_the_terms()` on each post of a finder runs one or two queries per post. Add `'prime' => ['terms']`, or use `TaxonomyModel::getForPosts()`.
- **`getById()`, `exists()` and `delete()` accept any post ID**, whatever its type, and `update()` writes the model's type on the post. Check `post_type` when the ID comes from a request.
- **`delete()` skips the trash for a custom post type.** WordPress trashes only posts and pages; call `wp_trash_post()` to trash anything else.
- **`TaxonomyModel::query()` hides empty terms** (`hide_empty` is `true` by default in WordPress) and stops at 100 terms.
- **Read `->terms`, not `->get_terms()`**, on the `WP_Term_Query` that `query()` returns: `get_terms()` runs the query again.

---

## See also

- [Pagination](./pagination.md) - page numbers and links for `query()`
- [WordPress Integration](./wordpress.md) - Events, Filters, registering post types and taxonomies
- [Controllers](./controllers.md) - where models are usually called
