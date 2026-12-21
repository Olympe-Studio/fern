<?php

declare(strict_types=1);

namespace Fern\Core\Services\HTTP;

use Fern\Core\Errors\ReplyParsingError;
use Fern\Core\Utils\JSON;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;
use RuntimeException;

class Reply {
  /**  */
  private string $contentType;

  /**  */
  private mixed $body;

  /** @var array<string, mixed> */
  private array $headers;

  /** @var array<string, mixed> */
  private array $trailers;

  /**  */
  private int $status;

  /**  */
  private bool $hijacked;

  /**
   * @param int                  $status      The HTTP status code (default 200)
   * @param mixed                $body        The body content
   * @param string|null          $contentType The content type (default `text/html`)
   * @param array<string, mixed> $headers     The headers
   */
  public function __construct(int $status = 200, mixed $body = '', ?string $contentType = null, array $headers = []) {
    $this->contentType = $contentType ?? 'text/html';

    if (is_array($body) && $contentType === null) {
      $this->contentType = 'application/json';
    } elseif ($contentType === null && is_string($body)) {
      $this->contentType = 'text/html';
    }

    $this->headers = $headers;
    $this->trailers = [];
    $this->body = $body;
    $this->status = $status;
    $this->hijacked = false;
  }

  /**
   * Converts the Reply to a storable array format
   *
   * @return array<string, mixed>
   */
  public function toArray(): array {
    return [
      'content_type' => $this->contentType,
      'body' => $this->serializeBody($this->body),
      'headers' => $this->headers,
      'trailers' => $this->trailers,
      'status' => $this->status,
      'hijacked' => $this->hijacked,
      '__class' => static::class,
      '__timestamp' => time(),
    ];
  }

  /**
   * Creates a Reply instance from stored data
   *
   * @param array<string, mixed> $data The stored data
   *
   * @return Reply The Reply instance
   */
  public static function fromArray(array $data): Reply {
    $status = Types::getSafeInt($data['status'] ?? 200);
    $body = self::unserializeBody($data['body'] ?? '');
    $contentType = Types::getSafeString($data['content_type'] ?? 'text/html');

    $headers = $data['headers'] ?? [];
    $headers = is_array($headers) ? $headers : [];
    /** @var array<string, mixed> $headers */
    $reply = new self($status, $body, $contentType, $headers);

    if (isset($data['trailers']) && is_array($data['trailers'])) {
      foreach ($data['trailers'] as $name => $value) {
        $reply->addTrailer((string) $name, $value);
      }
    }

    if (Types::getSafeBool($data['hijacked'] ?? false)) {
      $reply->hijack();
    }

    return $reply;
  }

  /**
   * Implement JsonSerializable
   *
   * @return array<string, mixed>
   */
  public function jsonSerialize(): array {
    return $this->toArray();
  }

  /**
   * Redirect the request, with the reply status when it is a 3xx and a 302 otherwise.
   *
   * @param string $to The new location (URL) to redirect the request to.
   *
   * @return never|void
   */
  public function redirect(string $to) {
    if ($this->hijacked) {
      return;
    }

    $this->applyHeaders();
    wp_safe_redirect($to, $this->status >= 300 && $this->status < 400 ? $this->status : 302);
    // The shutdown hooks run before the client follows the redirection: they set cookies and save the session.
    $this->terminate();
  }

  /**
   * Gets the reply body.
   *
   * @return mixed The body content.
   */
  public function getBody(): mixed {
    return $this->body;
  }

  /**
   * Sets the reply body.
   *
   * @param mixed $body The body content.
   *
   * @return Reply The current Reply instance.
   */
  public function setBody($body): Reply {
    $this->body = $body;

    return $this;
  }

  /**
   * Gets the reply status code.
   */
  public function getStatus(): int {
    return $this->status;
  }

  /**
   * Sets the reply status code.
   *
   * @param int $code The status code to set.
   *
   * @return Reply The current Reply instance.
   */
  public function code(int $code): Reply {
    $this->status = $code;

    return $this;
  }

  /**
   * Alias of Reply::code()?.
   *
   * @param int $code The status code to set.
   *
   * @return Reply The current Reply instance.
   */
  public function statusCode(int $code): Reply {
    return $this->code($code);
  }

  /**
   * Sets the Reply Content Type
   *
   * @param string $type The HTTP content type. (Default `text/html`).
   *
   * @return Reply The current Reply instance.
   */
  public function contentType(string $type): Reply {
    $this->contentType = $type;

    return $this;
  }

  /**
   * Gets the Reply Content Type
   *
   * @return string The current Reply content type setting.
   */
  public function getContentType(): string {
    return $this->contentType;
  }

  /**
   * Halt the execution of the normal request lifecycle and prevent the Reply to be sent.
   *
   * @return Reply The current Reply instance.
   */
  public function hijack(): Reply {
    $this->hijacked = true;

    return $this;
  }

  /**
   * Reset the Hijacking.
   *
   * @return Reply The current Reply instance.
   */
  public function resetHijack(): Reply {
    $this->hijacked = false;

    return $this;
  }

  /**
   * Sets the Reply Content Type
   *
   * @param string $type The HTTP content type. (Default `text/html`).
   *
   * @return Reply The current Reply instance.
   */
  public function type($type): Reply {
    $this->contentType($type);

    return $this;
  }

  /**
   * Sets the Reply status code.
   *
   * @param int $code The HTTP status code. (Default 200).
   *
   * @return Reply The current Reply instance.
   */
  public function status(int $code): Reply {
    return $this->code($code);
  }

  /**
   * Gets the list of headers.
   *
   * @return array<string, mixed> An array of headers.
   */
  public function getHeaders(): array {
    return $this->headers;
  }

  /**
   * Gets a specific header value.
   *
   * @param string $key The header name.
   *
   * @return mixed|null The header value or null.
   */
  public function getHeader(string $key): mixed {
    return $this->headers[$key] ?? null;
  }

  /**
   * Sets a header.
   *
   * @param string $key   The header name.
   * @param mixed  $value The header value.
   *
   * @return Reply The current Reply instance.
   */
  public function setHeader(string $key, mixed $value): Reply {
    $this->headers[$key] = $value;

    return $this;
  }

  /**
   * Remove a header if it exists.
   *
   * @param string $key The header name.
   *
   * @return Reply The current Reply instance.
   */
  public function removeHeader(string $key): Reply {
    if ($this->hasHeader($key)) {
      unset($this->headers[$key]);
    }

    return $this;
  }

  /**
   * Remove every headers.
   *
   * @return Reply The current Reply instance.
   */
  public function resetHeader(): Reply {
    $this->headers = [];

    return $this;
  }

  /**
   * Check if a specific header exists.
   *
   * @param string $key The header name.
   *
   * @return bool True if it exists, false otherwise.
   */
  public function hasHeader(string $key): bool {
    return isset($this->headers[$key]);
  }

  /**
   * Add a Trailer in the Reply.
   *
   * (If there is trailers, the `Transfer-Encoding: chunked` header will be added.)
   *
   * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Trailer
   *
   * @param string $headerName The name of the header for the Trailer to point to.
   *
   * @return Reply The current Reply.
   */
  public function addTrailer(string $headerName, mixed $value): Reply {
    $this->trailers[$headerName] = $value;

    return $this;
  }

  /**
   * Remove a Trailer from the Reply
   *
   * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Headers/Trailer
   *
   * @param string $headerName The name of the header for the Trailer to point to.
   *
   * @return Reply The current Reply.
   */
  public function removeTrailer(string $headerName): Reply {
    unset($this->trailers[$headerName]);

    return $this;
  }

  /**
   * Gets every registered Trailers for the current reply.
   *
   * @return array<string, mixed> An array of Trailers value.
   */
  public function getTrailers(): array {
    return $this->trailers;
  }

  /**
   * Checks if the provided header is declared as being a trailer.
   *
   * @param string $name The header name.
   *
   * @return bool True if it is a trailer, false otherwise.
   */
  public function hasTrailer(string $name): bool {
    return isset($this->trailers[$name]);
  }

  /**
   * Remove every trailers
   *
   * @return Reply The current Reply.
   */
  public function resetTrailers(): Reply {
    $this->trailers = [];

    return $this;
  }

  /**
   * Sends the reply.
   *
   * @param mixed $data Optional data to send
   *
   * @return never|void
   */
  public function send(mixed $data = null): void {
    if ($this->hijacked) {
      return;
    }

    if ($data !== null) {
      $this->body = $data;
    }

    if ($this->body === '' && $this->isJson()) {
      $this->body = [];
    }

    $req = Request::getCurrent();

    if ($req->isAction()) {
      $this->setHeader('X-FERN-ACTION-REPLY', true);
    }

    Filters::apply('fern:core:reply:headers', $this);
    $this->applyHeaders();

    if (!headers_sent()) {
      $charset = str_contains($this->contentType, 'charset=') ? '' : '; charset=' . Types::getSafeString(get_option('blog_charset'));
      header('Content-Type: ' . $this->contentType . $charset);
      status_header($this->status);
    }

    $body = $this->getBody();

    // Handle JSON content
    if ($this->isJson()) {
      if (!is_array($body)) {
        throw new ReplyParsingError('You cannot send a reply marked as `application/json` with a non-array formatted body. Your body is of type: `' . gettype($body) . '`.');
      }

      /**
       * Filters the body of the reply before it is sent.
       *
       * @param mixed $body  The body content.
       * @param Reply $reply The current Reply instance.
       *
       * @return mixed The filtered body content.
       */
      $body = Filters::apply('fern:core:reply:will_be_send', $body, $this);
      $content = JSON::encode($body);
    } else {
      /**
       * Filters the body of the reply before it is sent.
       *
       * @param mixed $body  The body content.
       * @param Reply $reply The current Reply instance.
       *
       * @return mixed The filtered body content.
       */
      $content = Filters::apply('fern:core:reply:will_be_send', $body, $this);
    }

    $content = Types::getSafeString($content);

    // An action reply carries only its own body: drop whatever earlier code buffered (notices,
    // stray echoes, Query Monitor), before echoing, so the body itself is never discarded.
    if ($req->isAction()) {
      $this->discardBufferedOutput();
    }

    $isChunked = $this->hasHeader('Transfer-Encoding') && $this->getHeader('Transfer-Encoding') === 'chunked';

    if ($isChunked) {
      // Send content in chunks
      $chunkSize = 4096;

      for ($i = 0; $i < strlen($content); $i += $chunkSize) {
        $chunk = substr($content, $i, $chunkSize);
        echo dechex(strlen($chunk)) . "\r\n" . $chunk . "\r\n";
        flush();
      }
    } else {
      echo $content;
    }

    // Apply trailers if using chunked transfer
    if ($isChunked) {
      $this->applyTrailers();
    }

    /**
     * Fires when the reply has been sent, just before exiting.
     *
     * @param Reply $reply The current Reply instance.
     */
    Events::trigger('fern:core:reply:has_been_sent', $this);

    $this->end($req);
  }

  /**
   * Ends the request: exits, which runs the shutdown hooks, after handing a page to the client when the site opts in.
   *
   * @param Request $req The current request
   */
  private function end(Request $req): never {
    /**
     * Whether a page goes to the client before the shutdown hooks run. Off by default: a shutdown hook can still
     * set a cookie or a header (WooCommerce sets its cart cookies on `shutdown`), print into the page (the Query
     * Monitor panel) or save a session the next request reads (WooCommerce saves its session on `shutdown`).
     * Return true on a site whose shutdown hooks do none of that for pages. An action reply and a redirection
     * always wait for the shutdown hooks.
     *
     * @param bool  $finish Default false.
     * @param Reply $reply  The reply being sent.
     */
    if (!$req->isAction() && Types::getSafeBool(Filters::apply('fern:core:reply:finish_request', false, $this))) {
      $this->finishRequest();
    }

    $this->terminate();
  }

  /**
   * Hands the page to the client and closes the connection (PHP-FPM or LiteSpeed), so the client does not wait
   * for the shutdown hooks (object cache writes, logs). They still run, after it: what they print is dropped, a
   * cookie or a header they set is lost, and ignore_user_abort() keeps a large print from aborting the hooks after it.
   *
   * Isolated behind a method so tests can observe it without closing the test runner's output.
   *
   * @codeCoverageIgnore
   */
  protected function finishRequest(): void {
    if (function_exists('fastcgi_finish_request')) {
      ignore_user_abort(true);
      fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
      ignore_user_abort(true);
      litespeed_finish_request();
    }
  }

  /**
   * Drops the output buffered before an action reply, down to the floor level.
   */
  private function discardBufferedOutput(): void {
    while (ob_get_level() > $this->outputBufferFloor() && ob_end_clean()) {
      continue;
    }
  }

  /**
   * The output buffer level an action reply keeps: 0 in a real request, so every earlier buffer
   * is dropped. Isolated behind a method so tests can keep the buffers the test runner owns.
   *
   * @codeCoverageIgnore
   */
  protected function outputBufferFloor(): int {
    return 0;
  }

  /**
   * Terminates the current request lifecycle.
   *
   * Isolated behind a method so tests can intercept it instead of exiting the
   * whole process.
   *
   * @codeCoverageIgnore
   */
  protected function terminate(): never {
    exit;
  }

  /**
   * Handles body serialization based on content type
   *
   * @param mixed $body The body content
   *
   * @return string|array<string, mixed>
   */
  protected function serializeBody(mixed $body): string|array {
    if ($this->isJson()) {
      if (is_array($body)) {
        /** @var array<string, mixed> $body */
        return $body;
      }

      return [];
    }

    if (is_object($body) && method_exists($body, '__toString')) {
      return (string) $body;
    }

    if (is_resource($body)) {
      $contents = stream_get_contents($body);

      return $contents === false ? '' : $contents;
    }

    return Types::getSafeString($body);
  }

  /**
   * Checks if the content type is JSON: application/json or a +json type, with or without parameters.
   */
  private function isJson(): bool {
    return preg_match('~^application/([\w.-]+\+)?json\s*(;|$)~i', $this->contentType) === 1;
  }

  /**
   * Handles body unserialization based on content type
   *
   * @param mixed $body The body content
   */
  protected static function unserializeBody(mixed $body): mixed {
    if (is_array($body)) {
      return $body;
    }

    return Types::getSafeString($body);
  }

  /**
   * Apply the headers of the current Reply.
   */
  private function applyHeaders(): void {
    // Trailers require chunked transfer encoding; keep it on the instance so the
    // send() chunked check and applyTrailers() both see a consistent state.
    if ($this->trailers !== []) {
      $this->setHeader('Transfer-Encoding', 'chunked');
    }

    foreach ($this->headers as $name => $value) {
      header("{$name}: " . Types::getSafeString($value));
    }

    if ($this->trailers !== []) {
      foreach ($this->trailers as $name => $value) {
        header("Trailer: {$name}");
      }
    }
  }

  /**
   * Apply the Trailers of the current Reply.
   */
  private function applyTrailers(): void {
    if ($this->trailers !== []) {
      // Ensure we're using chunked transfer encoding
      if (!$this->hasHeader('Transfer-Encoding') || $this->getHeader('Transfer-Encoding') !== 'chunked') {
        throw new RuntimeException('Trailers can only be sent with chunked Transfer-Encoding');
      }

      // Send the last chunk to indicate the end of the body
      echo "0\r\n";

      // Send trailers
      foreach ($this->trailers as $name => $value) {
        echo "{$name}: " . Types::getSafeString($value) . "\r\n";
      }

      // End of trailers
      echo "\r\n";
      flush();
    }
  }
}
