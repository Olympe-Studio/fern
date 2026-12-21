<?php

declare(strict_types=1);

namespace Fern\Core\Services\Views\Engines;

use Fern\Core\Services\Views\RenderingEngine;
use InvalidArgumentException;
use Throwable;

class Vanilla implements RenderingEngine {
  /**
   */
  private string $path;

  /**
   */
  private string $blocksPath;

  /**
   * @param array{path: string, blocks_path: string} $config
   */
  public function __construct(array $config) {
    $this->path = trailingslashit($config['path']);
    $this->blocksPath = trailingslashit($config['blocks_path']);
  }

  /**
   * Boot the rendering engine
   *
   * @throws InvalidArgumentException
   */
  public function boot(): void {
    if (!is_dir($this->path)) {
      throw new InvalidArgumentException('Invalid path. Must be a valid directory. Check that you have set the correct path in your config.');
    }
  }

  /**
   * Render a block
   *
   * @param string               $block The block name
   * @param array<string, mixed> $data  The data to pass to the block
   *
   * @throws InvalidArgumentException
   */
  public function renderBlock(string $block, array $data = []): string {
    return $this->renderTemplate($this->templateFile($this->blocksPath, $block), $data);
  }

  /**
   * Render a template
   *
   * @param string               $template The template name
   * @param array<string, mixed> $data     The data to pass to the template
   *
   * @throws InvalidArgumentException
   */
  public function render(string $template, array $data = []): string {
    return $this->renderTemplate($this->templateFile($this->path, $template), $data);
  }

  /**
   * The file of a template inside a folder, which the name can never leave
   *
   * @param string $folder The folder, with a trailing slash
   * @param string $name   The template name, with or without its .php extension
   *
   * @throws InvalidArgumentException When the name is absolute or goes up, the file is missing, or it resolves outside the folder
   */
  private function templateFile(string $folder, string $name): string {
    $name = str_replace('.php', '', $name);

    if (str_starts_with($name, '/') || str_starts_with($name, '\\') || str_contains($name, '..')) {
      throw new InvalidArgumentException('Invalid template name. It must be a path inside the templates folder.');
    }

    $path = $folder . $name . '.php';

    if (!file_exists($path)) {
      throw new InvalidArgumentException('Template not found. Check that you have set the correct path in your config.');
    }

    $realFolder = realpath($folder);
    $realPath = realpath($path);

    if ($realFolder === false || $realPath === false || !str_starts_with($realPath, rtrim($realFolder, '/') . '/')) {
      throw new InvalidArgumentException('Invalid template name. It must be a path inside the templates folder.');
    }

    return $path;
  }

  /**
   * Render a template
   *
   * @param string               $path The path to the template
   * @param array<string, mixed> $data The data to pass to the template
   */
  private function renderTemplate(string $path, array $data = []): string {
    ob_start();

    try {
      $this->includeTemplate($path, $data);
    } catch (Throwable $e) {
      ob_end_clean();

      throw $e;
    }

    $output = ob_get_clean();

    return $output === false ? '' : $output;
  }

  /**
   * Include a template with the data as its variables, apart from the engine's own locals
   *
   * @param array<string, mixed> $__vars
   */
  private function includeTemplate(string $__file, array $__vars): void {
    extract($__vars, EXTR_SKIP);
    include $__file;
  }
}
