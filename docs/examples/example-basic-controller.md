# Example: Basic Controller

This example demonstrates a simple page controller that fetches a WordPress page and renders it with custom data.

## Use Case

You have a "Products" page (ID: 42) and want to display it with a list of featured products from ACF fields.

## File Structure

```
src/App/Models/Product.php
src/App/Controllers/ProductsPageController.php
resources/src/pages/ProductsPage.astro
```

## Model

The `product` post type gets a Fern model: its finders query only products, and `prime` preloads what the controller reads for each one.

```php
<?php

declare(strict_types=1);

namespace App\Models;

use Fern\Core\Models\PostTypeModel;

class Product extends PostTypeModel {
    public static function getPostType(): string {
        return 'product';
    }
}
```

## Controller Implementation

The site uses ACF: the page has a `featured_products` relationship field.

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
use WP_Post;

class ProductsPageController extends Singleton implements Controller {
    public static string $handle = '42'; // the ID of the page, whatever its slug

    /**
     * Handle the products page request
     *
     * @param Request $request The HTTP request
     *
     * @return Reply The HTTP reply with rendered view
     */
    public function handle(Request $request): Reply {
        $pageId = $request->getId();

        return new Reply(200, Views::render('ProductsPage', [
            'title' => get_the_title($pageId),
            'content' => apply_filters('the_content', get_post_field('post_content', $pageId)),
            'products' => $this->getFeaturedProducts($pageId),
        ]));
    }

    /**
     * Get the products picked in the page's `featured_products` ACF field
     *
     * @param int $pageId The ID of the page
     *
     * @return array<int, array<string, string>> Featured products data
     */
    private function getFeaturedProducts(int $pageId): array {
        // Unformatted value of a relationship field: the IDs of the picked posts.
        $ids = get_field('featured_products', $pageId, false);

        if (!is_array($ids) || $ids === []) {
            return [];
        }

        // Published products only, in the order of the field, featured images loaded in one query.
        $products = Product::findByIds(array_map('intval', $ids), ['prime' => ['thumbnails']]);

        return array_map(fn (WP_Post $product): array => [
            'title' => get_the_title($product),
            'url' => (string) get_permalink($product),
            'image' => (string) get_the_post_thumbnail_url($product, 'medium'),
            'excerpt' => wp_trim_words(get_the_excerpt($product), 20),
        ], $products);
    }
}
```

## Frontend Template (Astro)

```astro
---
// resources/src/pages/ProductsPage.astro
interface Props {
  title: string;
  content: string;
  products: Array<{
    title: string;
    url: string;
    image: string;
    excerpt: string;
  }>;
}

const { title, content, products } = Astro.props;
---

<Layout title={title}>
  <main>
    <h1>{title}</h1>
    <div set:html={content} />

    <section class="featured-products">
      <h2>Featured Products</h2>
      <div class="products-grid">
        {products.map(product => (
          <article class="product-card">
            <img src={product.image} alt={product.title} />
            <h3>{product.title}</h3>
            <p>{product.excerpt}</p>
            <a href={product.url}>Learn More</a>
          </article>
        ))}
      </div>
    </section>
  </main>
</Layout>
```

## Registration

There is nothing to register. Fern scans `src/App/Controllers/` (subfolders included): a class that extends `Singleton`, implements `Controller` and is named like its file is a controller, and its `$handle` says which requests it answers. The router gives page `42` to this controller. `wp fern:routes` lists every handle with its controller.

## Key Points

1. **Controller shape**: `extends Singleton implements Controller`, a `public static string $handle`, and `handle(Request $request): Reply`
2. **WordPress functions**: the page is read with `get_the_title()` and `get_post_field()`; Fern does not wrap posts in objects of its own
3. **Model**: `Product::findByIds()` keeps the order of the IDs, returns only published products, and `prime` loads the featured images of all of them at once
4. **ACF Fields**: `get_field()` reads the relationship field (the site uses ACF; Fern does not require it)
5. **View Rendering**: `Views::render()` sends plain arrays and strings to the view
6. **Single Responsibility**: `getFeaturedProducts()` is a separate, focused method
7. **Error Handling**: an empty field or a deleted product gives fewer products, not an error

## Testing

Visit the page with ID 42 (at its permalink, for example `/products/`) to see the rendered page.

## Variations

### Handle by Post Type

Instead of a specific page ID, handle every single post of a type:

```php
public static string $handle = 'product'; // Post type slug
```

The archive of the post type has its own handle, `archive_product` (see the [archive controller example](./example-archive-controller.md)).

### Share the Logic Between Controllers

Move `getFeaturedProducts()` into a trait, and write `use FeaturedProducts;` in the body of each controller that needs it:

```php
<?php

declare(strict_types=1);

namespace App\Concerns;

trait FeaturedProducts {
    /**
     * @return array<int, array<string, string>>
     */
    private function getFeaturedProducts(int $pageId): array {
        // The body of getFeaturedProducts() above, with its `use App\Models\Product;` and `use WP_Post;`
        return [];
    }
}
```
