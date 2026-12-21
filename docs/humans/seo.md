# SEO head tags

> The head tags of the active SEO plugin, for views that print their own `<head>`

## Overview

A view rendered by the Remote engine (an Astro page, for example) writes the whole HTML document. WordPress's `wp_head()` never runs in it, so the page lacks the meta tags of your SEO plugin. `Helmet::getCurrent()` detects the SEO plugin and returns its head tags (title, meta description, canonical, Open Graph, JSON-LD) as a string. `Wordpress::getHeadAsString()` and `Wordpress::getFooterAsString()` capture the whole output of `wp_head()` and `wp_footer()`. Put these strings in the context of your page views and print them in the layout.

## Quick start

```php
<?php

declare(strict_types=1);

use Fern\Core\Services\SEO\Helmet;
use Fern\Core\Services\Wordpress\Wordpress;
use Fern\Core\Wordpress\Filters;

// App/_head.php: runs for each page view, once the main query is known.
Filters::on('fern:core:views:ctx', function (array $ctx): array {
    if (is_admin()) {
        return $ctx;
    }

    // Helmet first, so Yoast SEO and Rank Math leave wp_head() without their tags.
    $ctx['seo'] = Helmet::getCurrent() ?? '';
    $ctx['wp_head'] = Wordpress::getHeadAsString();
    $ctx['wp_footer'] = Wordpress::getFooterAsString();

    return $ctx;
});
```

```astro
---
// resources/src/layouts/Base.astro
const { ctx } = Astro.props;
---
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <Fragment set:html={ctx.seo} />
    <Fragment set:html={ctx.wp_head} />
  </head>
  <body>
    <slot />
    <Fragment set:html={ctx.wp_footer} />
  </body>
</html>
```

`wp_head` and `wp_footer` are optional. They bring every style and script that WordPress and the plugins enqueue. Many themes print them in development only, or not at all, and keep `seo`.

---

## Helmet

`Fern\Core\Services\SEO\Helmet`

### `Helmet::getCurrent(): ?string`

Detects the SEO plugin and returns its head tags.

**Returns:**

| Situation | Value |
|-----------|-------|
| No supported plugin detected | `null` |
| Yoast SEO, Rank Math, All in One SEO, The SEO Framework | The plugin's head tags, or `''` when its PHP entry point (below) is missing |
| SEOPress, Squirrly SEO, Jetpack SEO tools | An HTML comment, such as `<!-- SEOPress is not supported because it doesn't provide a PHP API -->` |

**Example:**
```php
use Fern\Core\Services\SEO\Helmet;

$seo = Helmet::getCurrent();

if ($seo === null) {
    // No SEO plugin: print your own <title> and description.
}
```

### Detection

Fern tests the plugins in this order and uses the first one found:

| Plugin | Detected by | Head tags |
|--------|-------------|-----------|
| Yoast SEO | constant `WPSEO_VERSION` | The output of the `wpseo_head` action, when a function `wpseo_head()` exists. Fern then removes every callback of that action |
| Rank Math | constant `RANK_MATH_VERSION` | The output of the `rank_math/head` action, when a function `rank_math_head()` exists. Fern then removes every callback of that action |
| All in One SEO | constant `AIOSEO_VERSION` | The output of `(new Head())->output()`, when the class `AIOSEO\Plugin\Common\Main\Head` exists |
| The SEO Framework | constant `THE_SEO_FRAMEWORK_VERSION` | A `<title>` from `Title::set_document_title()`, then the output of `tsf()->print_seo_meta_tags()`, when `tsf()` and `The_SEO_Framework\Front\Title` exist |
| SEOPress | constant `SEOPRESS_VERSION` | An HTML comment (not supported) |
| Squirrly SEO | constant `SQUIRRLY_SEO_VERSION` | An HTML comment (not supported) |
| Jetpack | class `Jetpack` with the `seo-tools` module active | An HTML comment (not supported) |

---

## Wordpress

`Fern\Core\Services\Wordpress\Wordpress`

### `Wordpress::getHeadAsString(): string`

Runs `wp_head()` and returns what it printed: styles and scripts enqueued for the header, the `<title>` when the theme supports `title-tag`, the SEO plugin's tags, and everything plugins print on `wp_head`.

### `Wordpress::getFooterAsString(): string`

Runs `wp_footer()` and returns what it printed: scripts enqueued for the footer, the admin bar, and everything plugins print on `wp_footer`.

```php
use Fern\Core\Services\Wordpress\Wordpress;

$head = Wordpress::getHeadAsString();
$footer = Wordpress::getFooterAsString();
```

Enqueue your scripts and styles on `wp_enqueue_scripts`, which `wp_head()` fires. A script enqueued after the call is not in the string.

---

## Hooks

Helmet and these two methods apply no `fern:*` hook. They run WordPress actions: `wp_head`, `wp_footer`, and the head action of the SEO plugin (`wpseo_head`, `rank_math/head`).

To put the strings in the context, use `fern:core:views:ctx` (every page view, after the main query) as above, or pass them in the data of `Views::render()` from your controller. See [Views](./views.md#context-merging).

---

## Pitfalls

- **Yoast SEO and Rank Math may return `''`.** Fern reads their tags only when a function `wpseo_head()` or `rank_math_head()` exists. Yoast SEO 28.7 and Rank Math 1.0.280, checked for this page, define neither, so with them `getCurrent()` returns an empty string. Check the value on your site.
- **`null` and `''` differ.** `null` means no supported plugin. `''` means the plugin is there but Fern got nothing from it. Write `Helmet::getCurrent() ?? ''` where you need a string.
- **Call it once per request.** Yoast SEO and Rank Math lose their head callbacks after the first call, so a second call returns `''`. Keep the value.
- **Tags printed twice.** With Yoast SEO or Rank Math, call `Helmet::getCurrent()` before `getHeadAsString()`, or `wp_head()` prints their tags too. With The SEO Framework and All in One SEO, `wp_head()` still prints the plugin's tags (Fern's `remove_action()` for All in One SEO targets a new `Head` instance, not the plugin's own). Print the helmet or the full head, not both. The same goes for `<title>` when the theme supports `title-tag`.
- **Call it at render time.** The SEO plugin reads the queried object, so call these methods while rendering the page. In `App::boot()` or on `init`, the main query has not run yet.
- **Unsupported plugins return a comment, not tags.** With SEOPress, Squirrly SEO or Jetpack SEO tools, print `getHeadAsString()` instead, or write your own tags.

---

## See also

- [Views](./views.md) - Context merging, `fern:core:views:ctx`
- [Core Classes](./core.md#context) - Context
- [WordPress Integration](./wordpress.md) - Events and Filters
