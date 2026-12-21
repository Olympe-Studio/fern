<?php

declare(strict_types=1);

namespace Fern\Core\Services\Views\Engines;

use Fern\Core\Fern;
use Fern\Core\Services\Views\RenderingEngine;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Cache;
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
  /** How long a block render stays in the persistent cache by default, in seconds */
  public const BLOCK_CACHE_TTL = 3600;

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
   * Render a block, from the persistent cache when the same view was rendered with the same data, context included,
   * by the same server with the same headers. Development renders every block.
   *
   * @param string               $template The name of the template to render
   * @param array<string, mixed> $data     The data to pass to the template
   *
   * @throws InvalidArgumentException
   */
  public function renderBlock(string $template, array $data = []): string {
    [$url, $args] = $this->request($template, $data);
    $ttl = Fern::isDev() ? 0 : Types::getSafeInt(Filters::apply('fern:core:views:engines:remote_cache_ttl', self::BLOCK_CACHE_TTL, $template, $data));
    $key = 'fern:remote:' . hash('sha256', $url . "\n" . serialize($args['headers']) . "\n" . $args['body']);
    $cached = $ttl > 0 ? Cache::get($key) : null;

    if (is_string($cached)) {
      return $cached;
    }

    $html = $this->body($template, wp_remote_post($url, $args));

    // An empty answer is often a hiccup of the server: the next render asks again.
    if ($ttl > 0 && trim($html) !== '') {
      Cache::set($key, $html, true, $ttl);
    }

    return $html;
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
    [$url, $args] = $this->request($template, $data);

    return $this->body($template, wp_remote_post($url, $args));
  }

  /**
   * The URL and the arguments of the render request of a template
   *
   * @param string               $template The name of the template to render
   * @param array<string, mixed> $data     The data to pass to the template
   *
   * @return array{0: string, 1: array{body: string, timeout: float, headers: array<mixed>, sslverify: bool}}
   *
   * @throws InvalidArgumentException
   */
  private function request(string $template, array $data): array {
    // The name becomes the path of the render URL: only a simple name may choose the route.
    if (!Views::isSimpleName($template)) {
      throw new InvalidArgumentException('Invalid template name. Use letters, digits, "-" and "_", in segments joined by "/".');
    }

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

    return [$this->url . '/' . $template, [
      'body' => $body,
      'timeout' => $timeout,
      'headers' => $headers,
      'sslverify' => $this->sslverify,
    ]];
  }

  /**
   * The HTML of a render response
   *
   * @param string                $template The name of the rendered template
   * @param array<mixed>|WP_Error $response The response
   *
   * @throws InvalidArgumentException When the request failed or the server answered outside 2xx
   */
  private function body(string $template, array|WP_Error $response): string {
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
