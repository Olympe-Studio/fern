<?php

declare(strict_types=1);

namespace Fern\Core\CLI;

use Fern\Core\Errors\ControllerRegistration;
use Fern\Core\Services\Controller\ControllerResolver;
use WP_CLI;

/**
 * `wp fern:routes`: the handles, the controllers that answer them and their actions.
 */
final class FernRoutesCommand {
  /**
   * Lists each handle with its type, its controller and the actions the controller exposes, then warns about the
   * wiring mistakes of the controllers folder.
   *
   * Scans the controllers folder, so the list shows the code as it is, whatever the routes cache holds. The warnings:
   * a class that does not implement Controller, a file whose class is not named after it, a handle two controllers
   * declare, no `_default` controller.
   *
   * ## EXAMPLES
   *
   *     wp fern:routes
   *
   * @when after_wp_load
   */
  public function list(): void {
    try {
      $resolver = ControllerResolver::getInstance();
      $warnings = $resolver->diagnose();
    } catch (ControllerRegistration $e) {
      WP_CLI::error($e->getMessage());

      return;
    }

    try {
      $resolver->getDefaultController();
    } catch (ControllerRegistration $e) {
      $warnings[] = $e->getMessage();
    }

    $rows = [];

    foreach ($resolver->getControllerRegistry() as $className => $info) {
      $rows[] = [$info['handle'], $info['type'], $className, $info['actions'] === [] ? '-' : implode(', ', $info['actions'])];
    }

    usort($rows, static fn (array $a, array $b): int => [$a[1], $a[0]] <=> [$b[1], $b[0]]);

    WP_CLI::line(sprintf('%d controllers in %s:', count($rows), ControllerResolver::controllersDir()));

    foreach ($this->alignColumns([['Handle', 'Type', 'Controller', 'Actions'], ...$rows]) as $line) {
      WP_CLI::line($line);
    }

    foreach ($warnings as $warning) {
      WP_CLI::warning($warning);
    }
  }

  /**
   * Pads each column to its widest cell.
   *
   * @param array<int, array<int, string>> $rows
   *
   * @return array<int, string>
   */
  private function alignColumns(array $rows): array {
    $widths = [];

    foreach ($rows as $row) {
      foreach ($row as $column => $cell) {
        $widths[$column] = max($widths[$column] ?? 0, strlen($cell));
      }
    }

    return array_map(static function (array $row) use ($widths): string {
      $line = '';

      foreach ($row as $column => $cell) {
        $line .= str_pad($cell, $widths[$column] + 2);
      }

      return rtrim($line);
    }, $rows);
  }
}
