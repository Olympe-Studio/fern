<?php

declare(strict_types=1);

namespace Fern\Core\Services\Views\Engines;

use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Views\RenderingEngine;
use Fern\Core\Services\Views\Views;
use Fern\Core\Utils\Cache;
use Fern\Core\Utils\JSON;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;
use InvalidArgumentException;
use JsonException;
use Throwable;
use WP_Error;
use WP_HTTP_Requests_Response;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/**
 * The Remote rendering engine
 *
 * @phpstan-type RemoteConfig array{
 *   protocol?: string,
 *   host?: string,
 *   port?: int,
 *   sslverify?: bool
 * }
 * @phpstan-type RenderArgs array{body: string, timeout: float, headers: array<mixed>, sslverify: bool}
 */
class Remote implements RenderingEngine {
  /** How long a block render stays in the persistent cache by default on a site with a persistent object cache, in seconds */
  public const BLOCK_CACHE_TTL = 3600;

  /** How the data of a render request is encoded */
  private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

  /**
   */
  private string $url;

  /**
   */
  private bool $sslverify;

  /** The start of the placeholders of this engine, which tells them from any text of the content */
  private string $placeholder;

  /**
   * The blocks waiting for the next parallel round, by placeholder
   *
   * @var array<string, array{template: string, url: string, args: RenderArgs, key: string, ttl: int, then: callable(string): string}>
   */
  private array $waiting = [];

  /**
   * The HTML of the blocks rendered in parallel, by placeholder
   *
   * @var array<string, string>
   */
  private array $rendered = [];

  /** When the parallel rounds of this content must be over (as microtime()): the timeout, from the first round */
  private ?float $deadline = null;

  /** How many placeholders were given out */
  private int $placeholders = 0;

  /**
   * @param RemoteConfig $config
   */
  public function __construct(array $config) {
    $this->validateConfig($config);

    /** @phpstan-ignore-next-line */
    $this->url = $config['protocol'] . '://' . $config['host'] . ':' . $config['port'];
    $this->sslverify = $config['sslverify'] ?? true;
    $this->placeholder = '<!--fern:remote:' . bin2hex(random_bytes(4)) . ':';

    if (strtolower($config['protocol'] ?? '') === 'http' && !self::isLocalHost($config['host'] ?? '')) {
      $this->warnClearHttp();
    }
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
    [$key, $ttl] = $this->cacheEntry($template, $data, $url, $args);
    $cached = $ttl > 0 ? Cache::getPersistentOnly($key) : null;

    if (is_string($cached)) {
      return $cached;
    }

    $html = $this->body($template, wp_remote_post($url, $args));
    $this->remember($key, $ttl, $html);

    return $html;
  }

  /**
   * Render a block in the next parallel round, while the `fern:core:views:engines:remote_parallel` filter allows it:
   * returns a placeholder that resolve() replaces with the HTML. Renders it right away otherwise.
   *
   * @param string                   $template The name of the template to render
   * @param array<string, mixed>     $data     The data to pass to the template
   * @param callable(string): string $then     What to do with the HTML once rendered
   *
   * @throws InvalidArgumentException
   */
  public function renderBlockLater(string $template, array $data, callable $then): string {
    if (!Types::getSafeBool(Filters::apply('fern:core:views:engines:remote_parallel', false))) {
      return $then($this->renderBlock($template, $data));
    }

    [$url, $args] = $this->request($template, $data);

    // Its data holds the placeholder of a waiting block (an inner content rendered on the way): send that HTML instead.
    if (str_contains($args['body'], $this->placeholder)) {
      $this->resolve('');
      $args['body'] = strtr($args['body'], array_map(self::jsonString(...), $this->rendered));
    }

    [$key, $ttl] = $this->cacheEntry($template, $data, $url, $args);
    $cached = $ttl > 0 ? Cache::getPersistentOnly($key) : null;

    if (is_string($cached)) {
      return $then($cached);
    }

    $placeholder = $this->placeholder . $this->placeholders++ . '-->';
    $this->waiting[$placeholder] = ['template' => $template, 'url' => $url, 'args' => $args, 'key' => $key, 'ttl' => $ttl, 'then' => $then];

    return $placeholder;
  }

  /**
   * Render the waiting blocks in one parallel round, and put the HTML of every block rendered in parallel in place of
   * its placeholder
   *
   * @param string $html HTML that may hold placeholders
   * @param bool   $end  Whether the outermost content ends: the next content gets the whole timeout again
   */
  public function resolve(string $html, bool $end = false): string {
    $this->renderWaiting();
    $html = $this->rendered === [] ? $html : strtr($html, $this->rendered);

    // A long process (WP-CLI) renders many contents: each one gets its own deadline, and their HTML does not pile up.
    if ($end) {
      $this->deadline = null;
      $this->rendered = [];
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
   * @return array{0: string, 1: RenderArgs}
   *
   * @throws InvalidArgumentException
   */
  private function request(string $template, array $data): array {
    // The name becomes the path of the render URL: only a simple name may choose the route.
    if (!Views::isSimpleName($template)) {
      throw new InvalidArgumentException('Invalid template name. Use letters, digits, "-" and "_", in segments joined by "/".');
    }

    try {
      $body = JSON::encode($data, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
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
   * Render the waiting blocks, if any, in one round of parallel requests
   */
  private function renderWaiting(): void {
    $waiting = $this->waiting;
    $first = reset($waiting);

    if ($first === false) {
      return;
    }

    $this->waiting = [];
    $this->deadline ??= microtime(true) + $first['args']['timeout'];
    $responses = $this->sendAll($waiting, $this->deadline - microtime(true));

    foreach ($waiting as $placeholder => $block) {
      // A block that fails leaves its place empty, and the page goes on with the others.
      try {
        $html = $this->body($block['template'], $responses[$placeholder]);
        $this->remember($block['key'], $block['ttl'], $html);
        $this->rendered[$placeholder] = ($block['then'])($html);
      } catch (Throwable $e) {
        Logger::error('Remote render of a block failed', ['view' => $block['template'], 'error' => $e->getMessage()]);
        $this->rendered[$placeholder] = '';
      }
    }
  }

  /**
   * The cache key and lifetime of a block render: the view, all the data sent, the server and the headers. A
   * lifetime under 1 second means no cache. On by default only with a persistent object cache: without one, each
   * entry is a row of wp_options, and a context that changes on every request would write rows nobody reads.
   *
   * @param string               $template The name of the template to render
   * @param array<string, mixed> $data     The data to pass to the template
   * @param string               $url      The render URL
   * @param RenderArgs           $args     The request arguments
   *
   * @return array{0: string, 1: int}
   */
  private function cacheEntry(string $template, array $data, string $url, array $args): array {
    $default = wp_using_ext_object_cache() ? self::BLOCK_CACHE_TTL : 0;
    $ttl = Fern::isDev() ? 0 : Types::getSafeInt(Filters::apply('fern:core:views:engines:remote_cache_ttl', $default, $template, $data));

    return ['fern:remote:' . hash('sha256', $url . "\n" . serialize($args['headers']) . "\n" . $args['body']), $ttl];
  }

  /**
   * Keep a block render in the persistent cache
   */
  private function remember(string $key, int $ttl, string $html): void {
    // An empty answer is often a hiccup of the server: the next render asks again.
    if ($ttl > 0 && trim($html) !== '') {
      // Not in memory: a long process (WP-CLI) renders many contents, and their HTML would pile up there.
      Cache::setPersistentOnly($key, $html, $ttl);
    }
  }

  /**
   * Send render requests in parallel
   *
   * @param array<string, array{url: string, args: RenderArgs}> $blocks  The requests, by placeholder
   * @param float                                               $timeout How long the whole round may take, in seconds
   *
   * @return array<string, array<mixed>|WP_Error> The responses, by placeholder
   */
  private function sendAll(array $blocks, float $timeout): array {
    $requests = [];
    $responses = [];
    $args = [];

    foreach ($blocks as $placeholder => $block) {
      $args[$placeholder] = ['method' => 'POST', ...$block['args'], 'timeout' => $timeout];
      // Like wp_remote_post(), a plugin may answer in place of the server.
      $pre = Filters::apply('pre_http_request', false, $args[$placeholder], $block['url']);

      if (is_array($pre) || $pre instanceof WP_Error) {
        $responses[$placeholder] = $pre;
      } elseif ($timeout <= 0) {
        $responses[$placeholder] = new WP_Error('http_request_failed', 'The remote renders of this page ran out of time.');
      } else {
        $requests[$placeholder] = ['url' => $block['url'], 'headers' => $block['args']['headers'], 'data' => $block['args']['body'], 'type' => Requests::POST];
      }
    }

    if ($requests === []) {
      return $responses;
    }

    // WordPress points Requests at its own certificate bundle.
    $options = ['timeout' => $timeout, 'connect_timeout' => $timeout, 'verify' => $this->sslverify];

    $answers = Requests::request_multiple($requests, $options);

    foreach ($requests as $placeholder => $request) {
      $answer = $answers[$placeholder] ?? null;
      $response = $answer instanceof Response
        ? (new WP_HTTP_Requests_Response($answer))->to_array()
        : new WP_Error('http_request_failed', $answer instanceof Throwable ? $answer->getMessage() : 'No answer.');
      Events::trigger('http_api_debug', $response, 'response', Requests::class, $args[$placeholder], $request['url']);
      $response = $response instanceof WP_Error ? $response : Filters::apply('http_response', $response, $args[$placeholder], $request['url']);
      $responses[$placeholder] = is_array($response) || $response instanceof WP_Error ? $response : new WP_Error('http_request_failed', 'No answer.');
    }

    return $responses;
  }

  /**
   * A string as it reads inside the JSON of a render request, without its quotes
   */
  private static function jsonString(string $value): string {
    return substr((string) JSON::encode($value, self::JSON_FLAGS), 1, -1);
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
   * Whether a host is on this machine or its private network: a name without a dot (a Docker service), localhost, a
   * .localhost or .internal name, or a loopback, private or reserved IP
   */
  private static function isLocalHost(string $host): bool {
    $host = strtolower(trim($host, '[]'));

    if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
      return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false;
    }

    return !str_contains($host, '.') || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal');
  }

  /**
   * Log, once a day, that the renders travel in clear over a network
   */
  private function warnClearHttp(): void {
    $warned = 'fern:core:views:engines:remote_clear_http:' . md5($this->url);

    if (Cache::get($warned) === null) {
      Cache::set($warned, true, true, 86400);
      Logger::warning("The Remote rendering engine sends its renders in clear HTTP to {$this->url}, which is not a local host: use https.");
    }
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
