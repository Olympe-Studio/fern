# Pagination

> `Fern\Core\Services\Pagination\Pagination`: page numbers, links and ranges for a list

## Overview

`Pagination` reads WordPress's main query (the global `$wp_query`) and the current page number, and returns what a template needs to print a pager: the current and total pages, the URL of each page, a range of page numbers with ellipses, and whether there is a previous and a next page. Two static methods cover most uses, `Pagination::getCurrentPage()` and `Pagination::getCurrentPagination()`. The other methods are on the instance that `Pagination::get()` returns. For a list that is not the main query, such as a page that lists posts with `PostTypeModel::query()`, pass the total number of pages yourself.

## Quick start

```php
<?php
// src/App/Controllers/ArticleArchiveController.php
declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Pagination\Pagination;
use Fern\Core\Services\Views\Views;

class ArticleArchiveController extends Singleton implements Controller {
    public static string $handle = 'archive_article';

    public function handle(Request $request): Reply {
        global $wp_query;

        // The main query is the archive: Pagination reads it directly.
        return new Reply(200, Views::render('ArticleArchive', [
            'articles' => $wp_query->posts,
            'pagination' => Pagination::getCurrentPagination(),
        ]));
    }
}
```

---

## Static methods

#### `Pagination::getCurrentPage(): int`

The current page number, 1 or more. It reads, in order: the `paged` query var when it is above 0, the global `$paged`, the global `$page`, then falls back to 1.

```php
$page = Pagination::getCurrentPage(); // 3 on /blog/page/3/
```

---

#### `Pagination::getCurrentPagination(int $range = 2, ?int $postsPerPage = null, ?int $totalPages = null): array`

The pagination of the main query, for a template. It calls `Pagination::get()->getPaginationData()` with the same arguments.

**Parameters:**
| Name | Type | Default | Description |
|---|---|---|---|
| `$range` | `int` | `2` (`DEFAULT_PAGE_RANGE`) | Page numbers shown on each side of the current one |
| `$postsPerPage` | `int\|null` | `null` | Posts per page. `null`: the main query's `posts_per_page`, or the *Settings › Reading* option when the query has none. |
| `$totalPages` | `int\|null` | `null` | Number of pages, for a list that is not the main query. Overrides the computation. |

**Returns:** `array` with this shape:

```php
// Shape of the returned array: page 6 of 10, 115 posts, 12 per page, $range = 2
$pagination = [
    'current' => 6,                  // int, between 1 and 'total'
    'total' => 10,                   // int, 1 or more
    'found' => 115,                  // int, found_posts of the main query
    'links' => [
        'current' => 'https://example.com/blog/page/6/',
        'previous' => 'https://example.com/blog/page/5/', // null on page 1
        'next' => 'https://example.com/blog/page/7/',     // null on the last page
        'first' => 'https://example.com/blog/',
        'last' => 'https://example.com/blog/page/10/',
        'pages' => [
            ['number' => 1, 'url' => 'https://example.com/blog/', 'current' => false],
            ['type' => 'ellipsis'],
            ['number' => 4, 'url' => 'https://example.com/blog/page/4/', 'current' => false],
            // ... 5, then 6 with 'current' => true, 7, 8
            ['type' => 'ellipsis'],
            ['number' => 10, 'url' => 'https://example.com/blog/page/10/', 'current' => false],
        ],
    ],
    'range' => [1, '...', 4, 5, 6, 7, 8, '...', 10], // the numbers of 'links.pages', with '...' for each ellipsis
    'has_previous' => true,          // current > 1
    'has_next' => true,              // current < total
];
```

How `total` is computed:

1. `$totalPages` when given (at least 1).
2. 1 when posts per page is 0 or less (`posts_per_page` `-1` shows every post on one page).
3. Otherwise `found_posts` of the main query divided by the posts per page, rounded up, at least 1.

`current` is the current page, set back to 1 when the query found no post, and to `total` when it is beyond the last page.

**Example:**
```php
$pagination = Pagination::getCurrentPagination(1); // one number on each side: [1, '...', 5, 6, 7, '...', 10]

if ($pagination['total'] > 1) {
    foreach ($pagination['links']['pages'] as $item) {
        echo isset($item['type'])
            ? '<span>…</span>'
            : sprintf('<a href="%s"%s>%d</a>', esc_url((string) ($item['url'] ?? '')), !empty($item['current']) ? ' aria-current="page"' : '', (int) ($item['number'] ?? 0));
    }
}
```

---

## A list that is not the main query

On a page (a controller with a page ID as `$handle`) that lists posts with its own query, the main query is the page itself: one post, one page. Read the page number with `getCurrentPage()`, run your query, and pass its `max_num_pages` as `$totalPages`:

```php
<?php
// src/App/Controllers/NewsController.php
declare(strict_types=1);

namespace App\Controllers;

use App\Models\Article;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Pagination\Pagination;
use Fern\Core\Services\Views\Views;

class NewsController extends Singleton implements Controller {
    public static string $handle = '42';

    public function handle(Request $request): Reply {
        $query = Article::query([
            'paged' => Pagination::getCurrentPage(),
            'posts_per_page' => 12,
            'prime' => ['thumbnails'],
        ]);

        return new Reply(200, Views::render('News', [
            'articles' => $query->posts,
            'pagination' => Pagination::getCurrentPagination(2, 12, (int) $query->max_num_pages),
            'found' => $query->found_posts,
        ]));
    }
}
```

`found` in the returned array still comes from the main query: take the count from your own query (`$query->found_posts`). The links point to `/news/page/2/`, which WordPress routes to the same page with `paged` = 2.

---

## Instance methods

`Pagination::get()` returns the `Pagination` singleton (`Pagination::getInstance()`). It keeps the main query it found at its first use.

- `Pagination::get(): Pagination`
- `$p->getPaginationData(int $range = 2, ?int $postsPerPage = null, ?int $totalPages = null): array`
- `$p->getPageRange(int $current, int $total, int $range = 2): array`
- `$p->getPaginationLinks(int $current, int $total, int $range = 2): array`
- `$p->getPageUrl(int $page, string $base = ''): string`
- `$p->hasPagination(?int $totalPages = null): bool`
- `$p->hasPreviousPage(?int $current = null): bool`
- `$p->hasNextPage(?int $current = null, ?int $totalPages = null): bool`
- `$p->getOffset(int $perPage, ?int $current = null): int`
- `$p->getSummary(?int $postsPerPage = null): string`

#### `getPaginationData(int $range = 2, ?int $postsPerPage = null, ?int $totalPages = null): array`

What `getCurrentPagination()` returns.

#### `getPageRange(int $current, int $total, int $range = 2): array`

**Returns:** `array<int|string>` - the page numbers from `$current - $range` to `$current + $range` (within 1 and `$total`), with the first and the last page added, and `'...'` where numbers are skipped

```php
Pagination::get()->getPageRange(6, 10);    // [1, '...', 4, 5, 6, 7, 8, '...', 10]
Pagination::get()->getPageRange(2, 5);     // [1, 2, 3, 4, 5]
Pagination::get()->getPageRange(1, 20, 1); // [1, 2, '...', 20]
```

#### `getPaginationLinks(int $current, int $total, int $range = 2): array`

**Returns:** the `links` part of the array above: `current`, `previous`, `next`, `first`, `last` (URLs, `previous` and `next` `null` at the ends) and `pages`

#### `getPageUrl(int $page, string $base = ''): string`

The URL of a page. `$base` defaults to the URL of page 1 of the current list (`get_pagenum_link(1, false)`).

- Page 1 (or less) is `$base` itself.
- With pretty permalinks: `<base>/page/<n>/`, the query string kept after it (`/shop/page/2/?color=red`).
- Without: `$base` with `?paged=<n>`.

**Throws:** `RuntimeException` (`WordPress rewrite component not initialized`) when `$wp_rewrite` is not set up yet

```php
$url = Pagination::get()->getPageUrl(3);                                  // https://example.com/blog/page/3/
$url = Pagination::get()->getPageUrl(2, 'https://example.com/shop/?color=red'); // https://example.com/shop/page/2/?color=red
```

#### `hasPagination(?int $totalPages = null): bool`

Whether there is more than one page: `$totalPages`, or the main query's `max_num_pages`.

#### `hasPreviousPage(?int $current = null): bool` and `hasNextPage(?int $current = null, ?int $totalPages = null): bool`

`$current > 1`, and `$current < $totalPages`. `$current` defaults to `getCurrentPage()`, `$totalPages` to the main query's `max_num_pages`.

#### `getOffset(int $perPage, ?int $current = null): int`

`($current - 1) * $perPage`, for a query that takes an `offset` instead of `paged`.

```php
$offset = Pagination::get()->getOffset(20); // 40 on page 3
```

#### `getSummary(?int $postsPerPage = null): string`

`Showing 13-24 of 115 results`, from the main query's `found_posts`. `Showing 0-0 of 0 results` when nothing is found. The sentence is in English and not translatable: build your own from `getCurrentPagination()` on a site in another language.

---

## Constants

| Constant | Value | Use |
|---|---|---|
| `DEFAULT_PAGE_RANGE` | `2` | Default `$range`: page numbers on each side of the current one |
| `PAGE_QUERY_VAR` | `'paged'` | The query var read for the page number and written in URLs without pretty permalinks |

---

## Hooks and configuration

`Pagination` applies no `fern:*` hook and reads no config key. It reads the *Settings › Reading* option `posts_per_page` when the main query has no `posts_per_page`.

One filter of the router changes what it sees: **`fern:core:action:light_main_query`**. On an action request (a POST with `X-Fern-Action`), the main query skips its row count: `found_posts` and `max_num_pages` are 0, so `getCurrentPagination()` sees one page and `current` is 1. An action that reads the pagination of the main query (a "load more" button, for example) returns `false` from this filter for its own name:

```php
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:action:light_main_query', function (bool $light, WP_Query $query): bool {
    return Request::getCurrent()->getAction()->getName() === 'loadMorePosts' ? false : $light;
}, 10, 2);
```

An action can also run its own `WP_Query` (or `PostTypeModel::query()`) and pass its `max_num_pages` as `$totalPages`.

---

## Pitfalls

- **It always reads the main query.** `found`, `getSummary()`, `hasPagination()` and `hasNextPage()` without arguments describe the main query, not the one you ran. Pass `$totalPages` for your own query.
- **Actions see one page** unless `fern:core:action:light_main_query` returns `false` for them.
- **`getSummary()` is English only.**
- **Static front page.** On a static front page WordPress moves the page number from `paged` to `page`. `getCurrentPage()` reads both, so it still returns the right page.

---

## See also

- [Models](./models.md) - `PostTypeModel::query()` for paginated lists
- [Controllers](./controllers.md) - actions and the light main query
- [WordPress Integration](./wordpress.md#ferncoreactionlight_main_query) - the `fern:core:action:light_main_query` filter
