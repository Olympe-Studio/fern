<?php

declare(strict_types=1);

namespace Fern\Core\Testing;

use Fern\Core\Services\HTTP\Request;

/**
 * A request built by a test, from the values it is given: no superglobal, no `getallheaders()`, no WordPress
 * function. Everything else is the real Request: its getters, `isAction()`, `getAction()`. The predicates that ask
 * WordPress (`isPage()`, `is404()`, `getPostType()`…) still call it: stub them in the test when the code reads them.
 *
 * FernTest::callAction() and FernTest::render() make it the current request (`Request::getCurrent()`).
 *
 * @phpstan-import-type HttpMethod from Request
 */
class TestRequest extends Request {
  /** The ID of the queried post or term, -1 for none */
  private int $id;

  /**
   * @param HttpMethod                  $method      The HTTP method
   * @param string                      $url         The URL, absolute or from the root (`/shop/?page=2`): its query string gives the URL params
   * @param array<string, string>       $headers     The headers
   * @param array<string, mixed>|string $body        The body, as getBody() returns it (decoded)
   * @param string                      $contentType The content type: `multipart/form-data` makes the body fields action args, like a FormData
   * @param array<string, string>       $cookies     The cookies
   * @param int                         $id          The ID of the queried post or term, -1 for none
   */
  public function __construct( // @phpstan-ignore constructor.missingParentCall (the constructor of Request reads the superglobals and WordPress)
    string $method = 'GET',
    string $url = '/',
    array $headers = [],
    array|string $body = [],
    string $contentType = 'application/json',
    array $cookies = [],
    int $id = -1,
  ) {
    $path = parse_url($url, PHP_URL_PATH);
    $queryString = parse_url($url, PHP_URL_QUERY);
    parse_str(is_string($queryString) ? $queryString : '', $params);
    $query = [];

    foreach ($params as $name => $value) {
      $query[(string) $name] = $value;
    }

    $userAgent = array_change_key_case($headers, CASE_LOWER)['user-agent'] ?? '';

    $requestedUri = (is_string($path) ? $path : '') . (is_string($queryString) ? '?' . $queryString : '');

    // The fields of Request its constructor reads from the superglobals and WordPress: private, so set in its scope.
    $this->id = $id;

    \Closure::bind(function () use ($method, $url, $requestedUri, $query, $headers, $userAgent, $body, $contentType, $cookies): void {
      $this->method = $method;
      $this->url = $url;
      $this->requestedUri = $requestedUri;
      $this->query = $query;
      $this->headers = $headers;
      $this->userAgent = $userAgent;
      $this->body = $body;
      $this->bodyParsed = true;
      $this->files = null;
      $this->contentType = $contentType;
      $this->cookies = $cookies;
    }, $this, Request::class)();
  }

  /**
   * The request `callAction()` of `@ferndev/core` sends: a POST with the `X-Fern-Action` header and the JSON body
   * `{action, args}`, the nonce in `args._nonce`.
   *
   * @param string                $name    The action
   * @param array<string, mixed>  $args    Its args
   * @param string                $nonce   The nonce, `wp_create_nonce()` of the name a `#[Nonce]` checks
   * @param string                $url     The page the action is called from
   * @param array<string, string> $headers More headers
   */
  public static function action(string $name, array $args = [], string $nonce = '', string $url = '/', array $headers = []): self {
    if ($nonce !== '') {
      $args['_nonce'] = $nonce;
    }

    return new self('POST', $url, [...$headers, 'X-Fern-Action' => ''], ['action' => $name, 'args' => $args]);
  }

  /**
   * A GET of a page.
   *
   * @param string                $url     The URL, absolute or from the root
   * @param int                   $id      The ID of the queried post or term, -1 for none
   * @param array<string, string> $headers The headers
   */
  public static function page(string $url = '/', int $id = -1, array $headers = []): self {
    return new self('GET', $url, $headers, [], '', [], $id);
  }

  /**
   * The ID given to the constructor, instead of asking WordPress for the queried object.
   */
  public function getCurrentId(): int {
    return $this->id;
  }
}
