<?php

declare(strict_types=1);

namespace Fern\Core\Services\Views\Engines;

use Fern\Core\Services\Views\RenderingEngine;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\JSON;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Filters;
use InvalidArgumentException;
use JsonException;
use WP_Error;

/**
 * The Remote rendering engine
 *
 * @phpstan-type RemoteConfig array{
 *   protocol?: string,
 *   host?: string,
 *   port?: int,
 *   sslverify?: bool
 * }
 */
class Remote implements RenderingEngine {
  /**
   */
  private string $url;

  /**
   */
  private bool $sslverify;

  /**
   * @param RemoteConfig $config
   */
  public function __construct(array $config) {
    $this->validateConfig($config);

    /** @phpstan-ignore-next-line */
    $this->url = $config['protocol'] . '://' . $config['host'] . ':' . $config['port'];
    $this->sslverify = $config['sslverify'] ?? false;
  }

  /**
   * Boot the rendering engine
   */
  public function boot(): void {
  }

  /**
   * Render a block
   *
   * @param string               $template The name of the template to render
   * @param array<string, mixed> $data     The data to pass to the template
   */
  public function renderBlock(string $template, array $data = []): string {
    return $this->render($template, $data);
  }

  /**
   * Render a template
   *
   * @param string               $template The name of the template to render
   * @param array<string, mixed> $data     The data to pass to the template
   *
   * @throws InvalidArgumentException
   */
  public function render(string $template, array $data = []): string {
    // The name becomes the path of the render URL: only a simple name may choose the route.
    if (!Views::isSimpleName($template)) {
      throw new InvalidArgumentException('Invalid template name. Use letters, digits, "-" and "_", in segments joined by "/".');
    }

    $url = $this->url . '/' . $template;

    try {
      $body = JSON::encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
      throw new InvalidArgumentException('Failed to encode data to JSON: ' . $e->getMessage(), 0, $e);
    }

    if ($body === false || $body === '') {
      throw new InvalidArgumentException('Failed to encode data to JSON');
    }

    $timeout = Types::getSafeFloat(Filters::apply('fern:core:views:engines:remote_timeout', 2.5));
    $headers = Filters::apply('fern:core:views:engines:remote_headers', [
      'Content-Type' => 'application/json',
    ]);
    $headers = is_array($headers) ? $headers : [];

    $response = wp_remote_post($url, [
      'body' => $body,
      'timeout' => $timeout,
      'headers' => $headers,
      'sslverify' => $this->sslverify,
    ]);

    if ($response instanceof WP_Error) {
      throw new InvalidArgumentException('Failed to fetch template from remote server. Check that the URL is correct. WP Error: ' . $response->get_error_message());
    }

    $status = (int) wp_remote_retrieve_response_code($response);

    if ($status < 200 || $status >= 300) {
      throw new InvalidArgumentException(sprintf('Remote render of "%s" failed with HTTP %d', $template, $status));
    }

    return wp_remote_retrieve_body($response);
  }

  /**
   * Validate the configuration
   *
   * @param RemoteConfig $config
   *
   * @throws InvalidArgumentException
   */
  private function validateConfig(array $config): void {
    if (!isset($config['protocol']) || !isset($config['host']) || !isset($config['port'])) {
      throw new InvalidArgumentException('Invalid configuration for remote rendering engine');
    }
  }
}
