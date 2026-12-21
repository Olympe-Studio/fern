<?php

declare(strict_types=1);

namespace Fern\Core\Services\Views;

use Fern\Core\Config;
use Fern\Core\Context;
use Fern\Core\Services\Views\Engines\Remote;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Filters;
use InvalidArgumentException;

class Views {
  /**
   */
  private static ?RenderingEngine $engine = null;

  /**
   * How many `the_content` filters are rendering their blocks right now (a block can render another content)
   */
  private static int $contentDepth = 0;

  /**
   * Hook the content of WordPress around `do_blocks()` when the Remote engine renders the views, so the blocks of a
   * content can be rendered in parallel (see renderBlockLater()). Fern boots before the theme's `_*.php` files, so the
   * HTML is in place before their `the_content` callbacks of priority 9.
   */
  public static function boot(): void {
    if (!Config::get('rendering_engine') instanceof Remote) {
      return;
    }

    Filters::on('the_content', [self::class, 'openContent'], 8, 1);
    Filters::on('the_content', [self::class, 'closeContent'], 9, 1);
  }

  /**
   * Render a template
   *
   * @param string               $template   The template to render
   * @param array<string, mixed> $data       The data to pass to the template
   * @param bool                 $doingBlock Whether the render is being done in a block context
   *
   * @throws InvalidArgumentException
   */
  public static function render(string $template, array $data = [], bool $doingBlock = false): string {
    $engine = self::getEngine();
    $data = self::data($data, $doingBlock);
    // The Remote engine renders blocks from the same routes as pages, and keeps their HTML in its block cache.
    $result = $doingBlock && $engine instanceof Remote ? $engine->renderBlock($template, $data) : $engine->render($template, $data);

    return self::result($result);
  }

  /**
   * Render a block, then hand its HTML to $then. While WordPress renders the blocks of a content (`the_content`,
   * between priorities 8 and 9) and the Remote engine renders blocks in parallel, the block waits for one round with
   * the other blocks of the content: this returns a placeholder, which the HTML replaces right after `do_blocks()`.
   *
   * @param string                   $template The template of the block
   * @param array<string, mixed>     $data     The data to pass to the template
   * @param callable(string): string $then     What to do with the HTML, after the `fern:core:views:result` filter
   *
   * @throws InvalidArgumentException
   */
  public static function renderBlockLater(string $template, array $data, callable $then): string {
    $engine = self::getEngine();

    if (self::$contentDepth === 0 || !$engine instanceof Remote) {
      return $then(self::render($template, $data, true));
    }

    return $engine->renderBlockLater($template, self::data($data, true), static fn (string $html): string => $then(self::result($html)));
  }

  /**
   * For `the_content` at priority 8, before `do_blocks()`: the blocks of this content may wait for a parallel round
   *
   * @param mixed $content The content
   */
  public static function openContent(mixed $content): mixed {
    self::$contentDepth++;

    return $content;
  }

  /**
   * For `the_content` at priority 9, after `do_blocks()`: render the waiting blocks and put their HTML in the content
   *
   * @param mixed $content The content, with the placeholders of its blocks
   */
  public static function closeContent(mixed $content): mixed {
    self::$contentDepth = max(0, self::$contentDepth - 1);

    return is_string($content) && self::$engine instanceof Remote ? self::$engine->resolve($content, self::$contentDepth === 0) : $content;
  }

  /**
   * The data of a render: the context merged in, then the `fern:core:views:ctx` (pages only) and `fern:core:views:data`
   * filters
   *
   * @param array<string, mixed> $data       The data to pass to the template
   * @param bool                 $doingBlock Whether the render is a block
   *
   * @return array<string, mixed>
   *
   * @throws InvalidArgumentException
   */
  private static function data(array $data, bool $doingBlock): array {
    $baseCtx = Context::get();
    $existingCtx = isset($data['ctx']) && is_array($data['ctx']) ? $data['ctx'] : [];

    /** @var array<string,mixed> $mergedCtx */
    $mergedCtx = [
      ...$baseCtx,
      ...$existingCtx,
    ];

    $data['ctx'] = $mergedCtx;

    if (!$doingBlock) {
      /**
       * Allow context injection for page views. Its result replaces the ctx, unless it is empty or null: return the
       * ctx you received with your additions.
       *
       * @param array $ctx
       *
       * @return array
       */
      $ctx = Filters::apply('fern:core:views:ctx', $data['ctx']);

      if ($ctx !== [] && !is_null($ctx)) {
        $data['ctx'] = $ctx;
      }
    }

    /**
     * Allow data injection for views like global data
     *
     * @param array $data
     *
     * @return array
     */
    $data = Filters::apply('fern:core:views:data', $data);

    if (!is_array($data)) {
      throw new InvalidArgumentException('Invalid data. Views data must be an array, received: ' . gettype($data) . '.');
    }

    /** @var array<string, mixed> $data */
    return $data;
  }

  /**
   * The HTML of a render, after the `fern:core:views:result` filter
   *
   * @param string $result What the engine rendered
   */
  private static function result(string $result): string {
    /**
     * Allow result modification for views
     *
     * @param string $result
     *
     * @return string
     */
    $result = Filters::apply('fern:core:views:result', $result);

    return Types::getSafeString($result);
  }

  /**
   * Whether a view name is simple: letters, digits, `-` and `_`, in segments joined by `/`
   */
  public static function isSimpleName(string $name): bool {
    return preg_match('#^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*$#D', $name) === 1;
  }

  /**
   * Get the rendering engine
   *
   * @throws InvalidArgumentException
   */
  private static function getEngine(): RenderingEngine {
    if (self::$engine !== null) {
      return self::$engine;
    }

    $engine = Config::get('rendering_engine');

    if (!($engine instanceof RenderingEngine)) {
      throw new InvalidArgumentException('Invalid rendering engine. Must implement RenderingEngine interface.');
    }

    $engine->boot();
    self::$engine = $engine;

    return $engine;
  }
}
