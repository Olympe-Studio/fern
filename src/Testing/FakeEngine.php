<?php

declare(strict_types=1);

namespace Fern\Core\Testing;

use Fern\Core\Services\Views\RenderingEngine;

/**
 * A rendering engine that renders nothing: it records each render, template and data (the context in `ctx` and the
 * `fern:core:views:*` filters applied), and returns the same HTML for each. FernTest::fakeViews() installs it.
 */
final class FakeEngine implements RenderingEngine {
  /**
   * The renders, in order.
   *
   * @var list<array{template: string, data: array<string, mixed>, block: bool}>
   */
  public array $renders = [];

  /**
   * @param string $html What each render returns
   */
  public function __construct(private string $html = '') {}

  /**
   * Records the render of a template.
   *
   * @param array<string, mixed> $data
   */
  public function render(string $template, array $data = []): string {
    $this->renders[] = ['template' => $template, 'data' => $data, 'block' => false];

    return $this->html;
  }

  /**
   * Records the render of a block.
   *
   * @param array<string, mixed> $data
   */
  public function renderBlock(string $block, array $data = []): string {
    $this->renders[] = ['template' => $block, 'data' => $data, 'block' => true];

    return $this->html;
  }

  /**
   * Nothing to boot.
   */
  public function boot(): void {}
}
