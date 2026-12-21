# Images

> Image sizes, image editing, `srcset` and JPEG quality, set from the config

## Overview

The `core.images` config changes how WordPress processes uploaded images: which sizes it generates, whether it can edit images, whether it prints `srcset`, and the JPEG quality of the generated files. Each setting is a switch on a WordPress filter. With no setting, WordPress behaves as usual. Fern checks the config when it boots and throws an `InvalidArgumentException` on a wrong value. The `Images` service applies no `fern:*` hook.

## Quick start

```php
<?php
// fern-config.php
use Fern\Core\Fern;

Fern::defineConfig([
    'root' => __DIR__,
    'core' => [
        'images' => [
            'settings' => [
                // No 1536x1536 and 2048x2048 copies.
                'disable_other_image_sizes' => true,
                'jpeg_quality' => 85,
                'custom_sizes' => [
                    'card' => ['width' => 640, 'height' => 400, 'crop' => true, 'label' => 'Card'],
                    'hero' => ['width' => 1920, 'height' => 0],
                ],
            ],
        ],
    ],
]);
```

The new settings apply to the images uploaded afterwards. Files already generated do not change.

---

## The `core.images` config

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `disabled` | `bool` | `false` | `true` turns on every `disable_*` and `prevent_*` setting below and ignores the whole `settings` array, `jpeg_quality` and `custom_sizes` included |
| `settings` | `array` | `[]` | The settings below |

### `core.images.settings`

| Key | Type | Default | Effect |
|-----|------|---------|--------|
| `disable_image_sizes` | `bool` | `false` | Generates no intermediate size at upload (`intermediate_image_sizes_advanced` returns `[]`), your custom sizes included, and no `-scaled` copy of large images (`big_image_size_threshold` returns `false`) |
| `disable_other_image_sizes` | `bool` | `false` | Removes the `1536x1536` and `2048x2048` sizes, on `init` |
| `disable_image_editing` | `bool` | `false` | Leaves WordPress with no image editor (`wp_image_editors` returns `[]`): no crop, rotate or resize in the media library, and no generated size at all |
| `remove_default_image_sizes` | `bool` | `false` | Does not generate `thumbnail`, `medium`, `medium_large` and `large` at upload (`intermediate_image_sizes_advanced`) |
| `disable_responsive_images` | `bool` | `false` | No `srcset` on images (`max_srcset_image_width` returns 1) |
| `prevent_image_resizes_on_upload` | `bool` | `false` | Empties the `sizes` of the attachment metadata (`wp_generate_attachment_metadata`) |
| `jpeg_quality` | `int` (0 to 100) | unset | Quality of the JPEG files WordPress generates, on `jpeg_quality`. Unset, WordPress decides: 82, or what its `wp_editor_set_quality` and `jpeg_quality` filters return |
| `custom_sizes` | `array<string, array>` | `[]` | Extra sizes, by name (below) |

### `custom_sizes`

Each entry is a size name and its settings. Fern registers it with `add_image_size()` on `after_setup_theme`, and adds it to the size list of the editor (`image_size_names_choose`).

| Key | Type | Required | Description |
|-----|------|----------|-------------|
| `width` | `int` | Yes | Width in pixels (`0`: no limit) |
| `height` | `int` | Yes | Height in pixels (`0`: no limit) |
| `crop` | `bool` | No | `true` crops to the exact size; `false` (default) scales it down to fit |
| `label` | `string` | No | Name in the editor's size list; by default the size name with `_` as spaces and a first capital (`hero_wide` → `Hero wide`) |

```php
'custom_sizes' => [
    'card' => ['width' => 640, 'height' => 400, 'crop' => true],
    'hero_wide' => ['width' => 2400, 'height' => 0, 'label' => 'Hero (wide)'],
],
```

Read a custom size like any WordPress size, with `wp_get_attachment_image_url($id, 'card')` or `get_the_post_thumbnail_url($post, 'card')`.

### Validation

Fern checks the config in `Fern::defineConfig()`, on every request except WP-CLI, and throws an `InvalidArgumentException`:

| Message | Cause |
|---------|-------|
| `The 'disabled' option must be a boolean.` | `disabled` is set and is not `true` or `false` (`1`, `'yes'`) |
| `The '<setting>' option must be a boolean.` | One of the six `disable_*` / `remove_*` / `prevent_*` settings is not a boolean |
| `JPEG quality must be an integer between 0 and 100.` | `jpeg_quality` is a string, a float, or out of range |
| `Invalid custom size configuration for '<name>', both width and height must be set.` | A size without `width` or `height`, or that is not an array |
| `The 'crop' option for '<name>' must be a boolean.` | `crop` is set and is not a boolean |

With `disabled` set to `true`, Fern neither reads nor checks the `settings` array.

---

## Fern 3 change to the JPEG quality

Fern 2 forced the JPEG quality to 100. Fern 3 leaves it to WordPress (82 by default, or the value of its `wp_editor_set_quality` and `jpeg_quality` filters) unless `jpeg_quality` is set. Sizes generated from now on are lighter, and files already generated do not change. To keep the quality of Fern 2:

```php
'core' => ['images' => ['settings' => ['jpeg_quality' => 100]]],
```

---

## Methods and hooks

The `Images` service boots on its own when Fern does. Its public methods (`disableImageSizes()`, `disableOtherImageSizes()`, `disableImageEditing()`, `removeDefaultImageSizes()`, `setJpegQuality()`, `disableResponsiveImages()`, `preventImageResizesOnUpload()`, `addCustomImageSizes()`, `addCustomImageSizesToEditor()`) are WordPress hook callbacks, and your theme does not call them.

Fern applies no `fern:*` hook here. It hooks these WordPress filters and actions, at priority 10: `jpeg_quality` (always), `intermediate_image_sizes_advanced`, `big_image_size_threshold`, `init`, `wp_image_editors`, `max_srcset_image_width`, `wp_generate_attachment_metadata`, `after_setup_theme` and `image_size_names_choose` (each one only when its setting asks for it). A callback of yours on the same filter with a higher priority runs after Fern's:

```php
// WebP files: WordPress applies wp_editor_set_quality, not jpeg_quality.
Filters::on('wp_editor_set_quality', fn (int $quality, string $mimeType): int => $mimeType === 'image/webp' ? 80 : $quality);
```

---

## Pitfalls

- **WP-CLI does not boot the service.** In a `wp` command, `core.images` does not apply. `wp media regenerate` generates WordPress's default sizes, not your custom ones, with WordPress's JPEG quality. Regenerate from the admin (a plugin such as Regenerate Thumbnails), where Fern boots, or register the sizes yourself for the CLI.
- **`prevent_image_resizes_on_upload` does not stop the resizing.** WordPress writes the size files first, then Fern empties `sizes` in the metadata. The files stay on disk, unknown to WordPress, so they get no `srcset` and stay behind when the attachment is deleted. To generate no size, use `disable_image_sizes`.
- **`disable_image_sizes` also skips your custom sizes.** They stay registered and listed in the editor, but WordPress generates no file for them, and asking for one returns the full image.
- **`remove_default_image_sizes` keeps the names.** `thumbnail`, `medium` and `large` stay in the editor's size list and fall back to the full image.
- **`disable_image_editing` stops every generated size,** since WordPress needs an editor (GD or Imagick) to resize.
- **`disabled: true` drops your settings,** `jpeg_quality` and `custom_sizes` included.
- **`crop` takes a boolean only.** A crop position such as `['center', 'top']` fails the validation.
- **A config error stops the site.** The exception comes from `Fern::defineConfig()`, so every page and the admin fail until you fix the config.
- **`jpeg_quality` is for JPEG.** WebP and AVIF files follow `wp_editor_set_quality`. A `jpeg_quality` filter of yours with a priority above 10 overrides the setting.

---

## See also

- [Core Classes](./core.md) - `Fern::defineConfig()` and the other `core` keys
- [WordPress Integration](./wordpress.md) - Events and Filters
