<?php declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Fakes of the WordPress HTTP library
|--------------------------------------------------------------------------
|
| The Remote engine sends parallel renders with WpOrg\Requests\Requests::request_multiple(), wrapped in
| WP_HTTP_Requests_Response like wp_remote_post() does. These fakes record each round and answer through
| Requests::$answer, a callable (request, options) => Response|Exception.
|
*/

namespace WpOrg\Requests {
  if (!class_exists(Requests::class)) {
    class Requests {
      public const POST = 'POST';

      /** @var list<array{requests: array<string, array<string, mixed>>, options: array<string, mixed>}> */
      public static array $rounds = [];

      /** @var (callable(array<string, mixed>, array<string, mixed>): (Response|Exception))|null */
      public static $answer = null;

      /**
       * @param array<string, array<string, mixed>> $requests
       * @param array<string, mixed>                $options
       *
       * @return array<string, Response|Exception>
       */
      public static function request_multiple(array $requests, array $options = []): array {
        self::$rounds[] = ['requests' => $requests, 'options' => $options];
        $answers = [];

        foreach ($requests as $id => $request) {
          $answers[$id] = self::$answer === null ? new Response('') : (self::$answer)($request, $options);
        }

        return $answers;
      }
    }

    class Response {
      /**
       * @param array<string, string> $headers
       */
      public function __construct(
        public string $body = '',
        public int $status_code = 200,
        public array $headers = [],
      ) {}
    }

    class Exception extends \Exception {}
  }
}

namespace {
  if (!class_exists('WP_HTTP_Requests_Response')) {
    class WP_HTTP_Requests_Response {
      public function __construct(private \WpOrg\Requests\Response $response, string $filename = '') {}

      /**
       * @return array{headers: array<string, string>, body: string, response: array{code: int, message: string}, cookies: array<mixed>, filename: null}
       */
      public function to_array(): array {
        return [
          'headers' => $this->response->headers,
          'body' => $this->response->body,
          'response' => ['code' => $this->response->status_code, 'message' => ''],
          'cookies' => [],
          'filename' => null,
        ];
      }
    }
  }
}
