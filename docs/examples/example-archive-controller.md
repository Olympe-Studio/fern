# Example: Archive Controller

This example demonstrates handling a custom post type archive with pagination, filtering, and search.

## Use Case

You have a "Product" custom post type and need a searchable, filterable archive page.

## File Structure

```
src/App/Controllers/ProductArchiveController.php
src/App/Models/Product.php
resources/src/pages/ProductArchive.astro
resources/src/components/ProductCard.astro
resources/src/components/Pagination.astro
```

## Model Implementation

`Product` is the Fern model of the `product` post type, registered by the theme with `'has_archive' => true` (not the WooCommerce one, see [WooCommerce](#woocommerce)). `query()` runs the paginated query; `toArray()` maps its posts to the arrays the view reads.

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Fern\Core\Models\PostTypeModel;
use WP_Post;
use WP_Term;

class Product extends PostTypeModel {
    public static function getPostType(): string {
        return 'product';
    }

    /**
     * Transform posts to product arrays
     *
     * @param array<int|WP_Post> $posts The posts of a query or a finder
     *
     * @return array<int, array<string, mixed>> Product data
     */
    public static function toArray(array $posts): array {
        $products = [];

        foreach ($posts as $post) {
            if ($post instanceof WP_Post) {
                $products[] = self::transform($post);
            }
        }

        return $products;
    }

    /**
     * Transform a single post to product data
     *
     * @param WP_Post $post The product post
     *
     * @return array<string, mixed> Product data
     */
    private static function transform(WP_Post $post): array {
        $price = get_post_meta($post->ID, 'price', true);

        return [
            'id' => $post->ID,
            'title' => get_the_title($post),
            'url' => (string) get_permalink($post),
            'excerpt' => wp_trim_words(get_the_excerpt($post), 30),
            'image' => (string) get_the_post_thumbnail_url($post, 'medium'),
            'price' => is_numeric($price) ? (float) $price : null,
            'category' => self::getCategory($post),
        ];
    }

    /**
     * Get product category name
     *
     * @param WP_Post $post The product post
     *
     * @return string|null Category name
     */
    private static function getCategory(WP_Post $post): ?string {
        $terms = get_the_terms($post, 'product_category');
        $first = is_array($terms) ? reset($terms) : false;

        return $first instanceof WP_Term ? $first->name : null;
    }
}
```

## Controller Implementation

The archive reads its own URL parameters, `q`, `category` and `pg`, rather than WordPress's `s` and `paged`. With `s`, WordPress treats the request as a search, which Fern answers 404 unless `core.routes.enable` lists `search`. `paged` also pages the main query of the archive, which WordPress answers 404 past its own last page, and its page size is the one of *Settings › Reading*, not this controller's.

```php
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\Product;
use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Types;
use WP_Query;
use WP_Term;

class ProductArchiveController extends Singleton implements Controller {
    public static string $handle = 'archive_product';

    private const POSTS_PER_PAGE = 12;

    /**
     * Handle the product archive page request
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $page = max(1, Types::getSafeInt($request->getUrlParam('pg') ?? 1));
        $search = sanitize_text_field(Types::getSafeString($request->getUrlParam('q') ?? ''));
        $category = sanitize_title(Types::getSafeString($request->getUrlParam('category') ?? ''));

        $query = Product::query($this->buildQueryArgs($page, $search, $category));

        return new Reply(200, Views::render('ProductArchive', [
            'title' => 'Products',
            'products' => Product::toArray($query->posts),
            'pagination' => $this->getPagination($query, $page),
            'categories' => $this->getCategories(),
            'currentCategory' => $category,
            'search' => $search,
        ]));
    }

    /**
     * Build the query arguments
     *
     * @param int    $page     Current page number
     * @param string $search   Search query
     * @param string $category Category slug
     *
     * @return array<string, mixed> Query arguments
     */
    private function buildQueryArgs(int $page, string $search, string $category): array {
        $args = [
            'posts_per_page' => self::POSTS_PER_PAGE,
            'paged' => $page,
            'orderby' => 'date',
            'order' => 'DESC',
            'prime' => ['thumbnails', 'terms'], // what Product::toArray() reads, loaded for the whole page at once
        ];

        if ($search !== '') {
            $args['s'] = $search;
        }

        if ($category !== '') {
            $args['tax_query'] = [
                [
                    'taxonomy' => 'product_category',
                    'field' => 'slug',
                    'terms' => $category,
                ],
            ];
        }

        return $args;
    }

    /**
     * Get pagination data
     *
     * @param WP_Query $query The products query
     * @param int      $page  Current page
     *
     * @return array<string, mixed> Pagination data
     */
    private function getPagination(WP_Query $query, int $page): array {
        $pages = max(1, (int) $query->max_num_pages);

        return [
            'pages' => $pages,
            'current' => $page,
            'total' => (int) $query->found_posts,
            // add_query_arg() keeps the other parameters of the current URL (q, category).
            'prevUrl' => $page > 1 ? add_query_arg('pg', $page - 1) : null,
            'nextUrl' => $page < $pages ? add_query_arg('pg', $page + 1) : null,
        ];
    }

    /**
     * Get all product categories
     *
     * @return array<int, array<string, int|string>> Category data
     */
    private function getCategories(): array {
        $terms = get_terms([
            'taxonomy' => 'product_category',
            'hide_empty' => true,
        ]);

        if (!is_array($terms)) {
            return [];
        }

        return array_map(fn (WP_Term $term): array => [
            'name' => $term->name,
            'slug' => $term->slug,
            'count' => $term->count,
        ], $terms);
    }
}
```

## Frontend Template (Astro)

```astro
---
// resources/src/pages/ProductArchive.astro
import ProductCard from '../components/ProductCard';
import Pagination from '../components/Pagination';

interface Props {
  title: string;
  products: Array<{
    id: number;
    title: string;
    url: string;
    excerpt: string;
    image: string;
    price: number | null;
    category: string | null;
  }>;
  pagination: {
    pages: number;
    current: number;
    total: number;
    prevUrl: string | null;
    nextUrl: string | null;
  };
  categories: Array<{
    name: string;
    slug: string;
    count: number;
  }>;
  currentCategory: string;
  search: string;
}

const { title, products, pagination, categories, currentCategory, search } = Astro.props;
---

<Layout title={title}>
  <main class="archive-page">
    <header class="archive-header">
      <h1>{title}</h1>
      <p>{pagination.total} products found</p>
    </header>

    <div class="archive-sidebar">
      <div class="search-form">
        <form method="get" action="">
          <input
            type="search"
            name="q"
            value={search}
            placeholder="Search products..."
          />
          <button type="submit">Search</button>
        </form>
      </div>

      <div class="categories-filter">
        <h3>Categories</h3>
        <ul>
          <li>
            <a
              href="?"
              class:list={{ active: currentCategory === '' }}
            >
              All Products ({pagination.total})
            </a>
          </li>
          {categories.map(cat => (
            <li>
              <a
                href={`?category=${cat.slug}`}
                class:list={{ active: currentCategory === cat.slug }}
              >
                {cat.name} ({cat.count})
              </a>
            </li>
          ))}
        </ul>
      </div>
    </div>

    <div class="archive-content">
      {products.length === 0 ? (
        <p class="no-results">No products found. Try a different search.</p>
      ) : (
        <>
          <div class="products-grid">
            {products.map(product => (
              <ProductCard {...product} />
            ))}
          </div>

          <Pagination {...pagination} />
        </>
      )}
    </div>
  </main>
</Layout>

<style>
  .archive-page {
    display: grid;
    grid-template-columns: 250px 1fr;
    gap: 2rem;
    max-width: 1200px;
    margin: 0 auto;
    padding: 2rem;
  }

  .archive-header {
    grid-column: 1 / -1;
  }

  .products-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 2rem;
  }

  .categories-filter ul {
    list-style: none;
    padding: 0;
  }

  .categories-filter a {
    display: block;
    padding: 0.5rem;
    text-decoration: none;
  }

  .categories-filter a.active {
    font-weight: bold;
    background: #f0f0f0;
  }
</style>
```

## Product Card Component

```astro
---
// resources/src/components/ProductCard.astro
interface Props {
  id: number;
  title: string;
  url: string;
  excerpt: string;
  image: string;
  price: number | null;
  category: string | null;
}

const { title, url, excerpt, image, price, category } = Astro.props;
---

<article class="product-card">
  <a href={url}>
    <div class="product-image">
      <img src={image} alt={title} />
    </div>
    <div class="product-info">
      {category && <span class="product-category">{category}</span>}
      <h3 class="product-title">{title}</h3>
      <p class="product-excerpt">{excerpt}</p>
      {price && <span class="product-price">${price}</span>}
    </div>
  </a>
</article>
```

## Pagination Component

The links come from the controller: the frontmatter of an Astro component runs on the render server, where `window` does not exist.

```astro
---
// resources/src/components/Pagination.astro
interface Props {
  pages: number;
  current: number;
  prevUrl: string | null;
  nextUrl: string | null;
}

const { pages, current, prevUrl, nextUrl } = Astro.props;
---

{pages > 1 && (
  <nav class="pagination">
    {prevUrl && (
      <a href={prevUrl} class="prev">
        &larr; Previous
      </a>
    )}

    <span class="page-numbers">
      Page {current} of {pages}
    </span>

    {nextUrl && (
      <a href={nextUrl} class="next">
        Next &rarr;
      </a>
    )}
  </nav>
)}
```

## Archive Handles

On an archive, the router looks for a page that stands for it first, then for `archive_<post type>`:

1. **A page ID**: the posts page of *Settings › Reading* for the blog, the shop page with WooCommerce, or the page the `fern:core:router:get_archive_page_id` filter returns. The controller with that page ID as `$handle` answers the archive.
2. **`archive_<post type>`**: `archive_product` here.
3. **The post type**: without both, the controller of `product`, the one of the single products, gets the archive too.

To manage the archive from a page of the admin (its title, its content, its ACF fields), return that page's ID from the filter, in an underscore file of `App/` that Fern includes (for example `src/App/_routing.php`), and give the controller that ID:

```php
use Fern\Core\Wordpress\Filters;

Filters::on('fern:core:router:get_archive_page_id', function (int $id, ?string $type): int {
    return $type === 'product' ? 99 : $id; // 99: the ID of the "Products" page
}, 10, 2);
```

```php
public static string $handle = '99';
```

### WooCommerce

With WooCommerce, `product` is the WooCommerce post type and its archive is the shop page: Fern resolves it by the shop page's ID (`wc_get_page_id('shop')`), so the shop controller's `$handle` is that ID, not `archive_product`. Its categories are the `product_cat` taxonomy.

## Key Points

1. **Archive Handle**: `$handle = 'archive_product'` answers the archive of the `product` post type
2. **Model**: `Product::query()` runs a paginated `WP_Query` on the post type (with the row count `found_posts` and `max_num_pages` need), and `Product::toArray()` maps its `WP_Post` objects to plain arrays
3. **Preloading**: `prime` loads the featured images and the terms of the page's products in a few queries, instead of a few per product
4. **Query Building**: Separate method for building the query arguments
5. **Pagination**: `max_num_pages` and `found_posts` of the products query; the links are built in PHP
6. **Filtering**: Tax query for category filtering
7. **Search**: the `s` argument of the products query, read from the `q` URL parameter
8. **URL Parameters**: `getUrlParam()` returns `null` for a missing parameter, hence the `?? 1` and `?? ''`
9. **Type Safety**: All methods are strictly typed
