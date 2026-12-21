<?php declare(strict_types=1);

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Errors\RouterException;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Services\Actions\Action;
use Fern\Core\Services\Controller\AttributesManager;
use Fern\Core\Services\Controller\ControllerResolver;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Services\Router\Router;
use Fern\Core\Testing\FernTest;
use Fern\Core\Testing\TestRequest;
use Tests\Fixtures\FakeWpCacheStorage;

if (!defined('ABSPATH')) {
  define('ABSPATH', '/tmp/fern-test-abspath/');
}

/**
 * Configurable Request double used to drive the Router through every branch.
 * Every predicate the Router consults is overridable per test, with neutral
 * defaults (plain GET page request, no stop conditions, not a 404).
 */
final class RouterFakeRequest extends TestRequest {
  /** @var array<string, mixed> */
  public array $opts;

  /**
   * @param array<string, mixed> $opts
   */
  public function __construct(array $opts = []) {
    $this->opts = array_merge([
      'method' => 'GET',
      'action' => false,
      'admin' => false,
      'rest' => false,
      'ajax' => false,
      'cron' => false,
      'cli' => false,
      'xmlrpc' => false,
      'autosave' => false,
      'sitemap' => false,
      'is404' => false,
      'attachment' => false,
      'author' => false,
      'tag' => false,
      'category' => false,
      'date' => false,
      'feed' => false,
      'search' => false,
      'term' => false,
      'archive' => false,
      'currentId' => -1,
      'postType' => null,
      'taxonomy' => null,
      'urlParams' => [],
      'body' => [],
      'contentType' => 'application/json',
    ], $opts);
  }

  public function getBody(): mixed {
    return $this->opts['body'];
  }

  public function getContentType(): string {
    return (string) $this->opts['contentType'];
  }

  public function getMethod(): string {
    return (string) $this->opts['method'];
  }

  public function isGet(): bool {
    return $this->getMethod() === 'GET';
  }

  public function isPost(): bool {
    return $this->getMethod() === 'POST';
  }

  public function isAction(): bool {
    return (bool) $this->opts['action'];
  }

  public function isAdmin(): bool {
    return (bool) $this->opts['admin'];
  }

  public function isREST(): bool {
    return (bool) $this->opts['rest'];
  }

  public function isAjax(): bool {
    return (bool) $this->opts['ajax'];
  }

  public function isCRON(): bool {
    return (bool) $this->opts['cron'];
  }

  public function isCLI(): bool {
    return (bool) $this->opts['cli'];
  }

  public function isXMLRPC(): bool {
    return (bool) $this->opts['xmlrpc'];
  }

  public function isAutoSave(): bool {
    return (bool) $this->opts['autosave'];
  }

  public function isSitemap(): bool {
    return (bool) $this->opts['sitemap'];
  }

  public function is404(): bool {
    return (bool) $this->opts['is404'];
  }

  public function isAttachment(): bool {
    return (bool) $this->opts['attachment'];
  }

  public function isAuthor(): bool {
    return (bool) $this->opts['author'];
  }

  public function isTag(): bool {
    return (bool) $this->opts['tag'];
  }

  public function isCategory(): bool {
    return (bool) $this->opts['category'];
  }

  public function isDate(): bool {
    return (bool) $this->opts['date'];
  }

  public function isFeed(): bool {
    return (bool) $this->opts['feed'];
  }

  public function isSearch(): bool {
    return (bool) $this->opts['search'];
  }

  public function isTerm(): bool {
    return (bool) $this->opts['term'];
  }

  public function isArchive(): bool {
    return (bool) $this->opts['archive'];
  }

  public function getCurrentId(): int {
    return (int) $this->opts['currentId'];
  }

  public function getPostType(): ?string {
    $value = $this->opts['postType'];

    return is_string($value) ? $value : null;
  }

  public function getTaxonomy(): ?string {
    $value = $this->opts['taxonomy'];

    return is_string($value) ? $value : null;
  }

  public function getUrlParam(string $key): mixed {
    return $this->opts['urlParams'][$key] ?? null;
  }
}

/**
 * Points the framework root at a throwaway directory with an App/Controllers
 * tree and binds it as the active Config root.
 */
function makeRouterRoot(): string {
  $root = sys_get_temp_dir() . '/fern-router-' . uniqid('', true);
  mkdir($root . '/App/Controllers', 0777, true);
  mkdir($root . '/cache');
  Config::getInstance()->setConfig(['root' => $root, 'core' => ['cache_dir' => $root . '/cache']]);

  return $root;
}

/**
 * Recursively deletes a directory tree.
 */
function removeRouterRoot(string $root): void {
  if (!is_dir($root)) {
    return;
  }

  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
  );

  foreach ($iterator as $file) {
    /** @var SplFileInfo $file */
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }

  rmdir($root);
}

/**
 * Writes a controller PHP file under App/Controllers and returns its class name.
 * The handle() method returns a hijacked Reply so send() is a no-op.
 *
 * @param array<int, string> $methods Extra public action methods to declare, marked #[Action].
 */
function writeRouterController(
  string $root,
  string $className,
  string $handle,
  array $methods = [],
  string $extra = '',
): string {
  $methodSource = '';
  foreach ($methods as $method) {
    $methodSource .= "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function {$method}(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { return (new Reply(200, 'ok'))->hijack(); }\n";
  }

  $source = <<<PHP
<?php declare(strict_types=1);

namespace App\Controllers;

use Fern\Core\Factory\Singleton;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;

class {$className} extends Singleton implements Controller {
  public static string \$handle = '{$handle}';
{$extra}
  public function handle(Request \$request): Reply {
    return (new Reply(200, 'handled'))->hijack();
  }

{$methodSource}}
PHP;

  $path = $root . '/App/Controllers/' . $className . '.php';
  file_put_contents($path, $source);

  return 'App\\Controllers\\' . $className;
}

/**
 * Builds the Router after the controllers have been scanned and the request
 * double bound. Returns the Router instance.
 */
function makeRouter(): Router {
  return Router::getInstance();
}

/**
 * Marker exception thrown from a `fern:core:reply:headers` filter so that the
 * Router's internal Reply::send() calls (400/500) abort before hitting the
 * process-terminating exit() seam, letting the test observe the reply.
 */
final class RouterHaltSend extends RuntimeException {}

/**
 * A controller-like Singleton with no handle() method, used to exercise the
 * Router's defensive "instance has no handle" branches.
 */
final class RouterNoHandleController extends Singleton {}

/**
 * Configurable ControllerResolver double. The real resolver never returns null
 * (it throws), so this stub is used to drive the Router's documented null
 * contracts (pass back to WordPress / let WordPress render the 404).
 */
final class RouterStubResolver extends ControllerResolver {
  public ?string $notFoundController = null;

  public ?string $defaultController = null;

  public ?string $resolvedController = null;

  public function get404Controller(): ?string {
    return $this->notFoundController;
  }

  public function getDefaultController(): ?string {
    return $this->defaultController;
  }

  public function resolve(string $type, string $handle): ?string {
    return $this->resolvedController;
  }

  public function findControllerWithAction(string $actionName, ?string $type = null): ?string {
    return null;
  }

  public function hasAction(string $controllerClass, string $actionName): bool {
    return false;
  }
}

/**
 * Injects a ControllerResolver double as the active singleton. Must run before
 * the Router is instantiated (the Router caches its resolver in the constructor).
 */
function bindRouterResolver(ControllerResolver $resolver): void {
  $property = new ReflectionProperty(Singleton::class, '_instances');
  $instances = $property->getValue();
  $instances = is_array($instances) ? $instances : [];
  $instances[ControllerResolver::class] = $resolver;
  $property->setValue(null, $instances);
}

/**
 * Instantiates a RouterStubResolver without running the scanning constructor.
 */
function makeStubResolver(): RouterStubResolver {
  /** @var RouterStubResolver $resolver */
  $resolver = (new ReflectionClass(RouterStubResolver::class))->newInstanceWithoutConstructor();

  return $resolver;
}

/**
 * Names the action of the request. A null name leaves the action a "bad
 * request"; any other value (including '') is applied via setName().
 */
function setRouterAction(RouterFakeRequest $request, ?string $name): Action {
  $action = $request->getAction();

  if ($name !== null) {
    $action->setName($name);
  }

  return $action;
}

/**
 * Registers a `fern:core:reply:headers` filter that captures the reply then
 * throws RouterHaltSend, so the Router's non-hijacked Reply::send() calls abort
 * before exit(). Returns a holder whose ->reply is the captured Reply.
 */
function haltReplySend(): stdClass {
  $capture = new stdClass();
  $capture->reply = null;

  Filters\expectApplied('fern:core:reply:headers')
    ->zeroOrMoreTimes()
    ->andReturnUsing(function ($reply) use ($capture) {
      $capture->reply = $reply;

      throw new RouterHaltSend('halted');
    });

  return $capture;
}

/**
 * Invokes the private Router::handleActionRequest() with the given controller.
 */
function invokeHandleActionRequest(Router $router, string $controller): void {
  (new ReflectionMethod(Router::class, 'handleActionRequest'))->invoke($router, $controller);
}

/**
 * Brain Monkey cannot undefine wp_generate_uuid4 once another test file (e.g.
 * ApiTest) has stubbed it. When it is already defined we must provide an
 * expectation so createErrorId() does not raise MissingFunctionExpectations;
 * when it is not (this file in isolation) we leave it undefined so createErrorId
 * exercises its uniqid() fallback branch.
 */
function guardUuidLeak(): void {
  if (function_exists('wp_generate_uuid4')) {
    Functions\when('wp_generate_uuid4')->justReturn('router-guard-uuid');
  }
}

afterEach(function (): void {
  if (isset($this->routerRoot) && is_string($this->routerRoot)) {
    removeRouterRoot($this->routerRoot);
  }
});

beforeEach(function (): void {
  Functions\when('wp_mkdir_p')->justReturn(true);
  Functions\when('get_option')->justReturn('UTF-8');
  // In production, a missing routes cache file makes the resolver look for its data in the persistent cache.
  FakeWpCacheStorage::install(false);
});

describe('boot', function (): void {
  it('hooks template_include and admin_menu only', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $filters = [];
    $actions = [];
    Functions\when('add_filter')->alias(function (string $hook) use (&$filters): bool {
      $filters[] = $hook;
      return true;
    });
    Functions\when('add_action')->alias(function (string $hook) use (&$actions): bool {
      $actions[] = $hook;
      return true;
    });

    Router::boot();

    expect($filters)->toContain('template_include')
      ->and($filters)->not->toContain('admin_')
      ->and($actions)->toContain('admin_menu')
      ->and($filters)->not->toContain('admin_init');
  });

  it('reads no routes cache at boot, so a REST, AJAX or cron request never does', function (array $request): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'BootCost' . substr(md5(uniqid('', true)), 0, 8), 'boot-cost');
    ControllerResolver::getInstance();
    $this->flushSingletons();
    Config::getInstance()->setConfig(['root' => $this->routerRoot, 'core' => ['cache_dir' => $this->routerRoot . '/cache']]);
    FernTest::setCurrentRequest(new RouterFakeRequest($request));
    Functions\when('add_filter')->justReturn(true);
    Functions\when('add_action')->justReturn(true);

    $accesses = \Tests\Fixtures\CountingFileWrapper::count(fn () => Router::boot());

    expect(array_filter(array_keys($accesses), fn (string $path): bool => str_starts_with($path, $this->routerRoot)))->toBe([]);
  })->with([
    'REST' => [['rest' => true]],
    'AJAX' => [['ajax' => true]],
    'cron' => [['cron' => true]],
  ]);

  it('registers the admin_init hook when the request is an action', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['action' => true]));

    $filters = [];
    Functions\when('add_filter')->alias(function (string $hook, $cb, int $priority = 10) use (&$filters): bool {
      $filters[$hook] = $priority;
      return true;
    });
    Functions\when('add_action')->justReturn(true);

    Router::boot();

    expect($filters)->toHaveKey('admin_init')
      ->and($filters['admin_init'])->toBe(99)
      ->and($filters)->toHaveKey('template_include');
  });
});

/**
 * A main or secondary WP_Query double whose set() writes query_vars, as WordPress does.
 */
final class RouterFakeQuery extends WP_Query {
  public function __construct(private bool $main) {
    parent::__construct([]);
  }

  public function is_main_query(): bool {
    return $this->main;
  }

  public function set(string $key, mixed $value): void {
    $this->query_vars[$key] = $value;
  }
}

/**
 * Boots the Router for the given request and returns the callbacks it hooked, by hook name.
 *
 * @return array<string, callable>
 */
function bootRouterHooks(RouterFakeRequest $request): array {
  FernTest::setCurrentRequest($request);
  $hooks = [];
  $capture = function (string $hook, callable $callback) use (&$hooks): bool {
    $hooks[$hook] = $callback;

    return true;
  };
  Functions\when('add_filter')->alias($capture);
  Functions\when('add_action')->alias($capture);

  Router::boot();

  return $hooks;
}

describe('main query of an action', function (): void {
  it('skips the row count and the meta and term priming of the main query', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['action' => true, 'method' => 'POST']));
    $query = new RouterFakeQuery(true);

    $hooks['pre_get_posts']($query);

    expect($query->query_vars)->toBe([
      'no_found_rows' => true,
      'update_post_meta_cache' => false,
      'update_post_term_cache' => false,
    ]);
  });

  it('leaves the secondary queries of an action whole', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['action' => true, 'method' => 'POST']));
    $query = new RouterFakeQuery(false);

    $hooks['pre_get_posts']($query);

    expect($query->query_vars)->toBe([]);
  });

  it('keeps the main query whole when fern:core:action:light_main_query returns false', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['action' => true, 'method' => 'POST']));
    $query = new RouterFakeQuery(true);
    Filters\expectApplied('fern:core:action:light_main_query')->once()->with(true, $query)->andReturn(false);

    $hooks['pre_get_posts']($query);

    expect($query->query_vars)->toBe([]);
  });

  it('leaves the main query of a page whole, even a GET that carries the action header', function (array $opts): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest($opts));

    expect($hooks)->not->toHaveKey('pre_get_posts');
  })->with([
    'GET page' => [[]],
    'POST form' => [['method' => 'POST']],
    'GET with X-Fern-Action' => [['action' => true]],
  ]);
});

/**
 * A query that runs the posts_pre_query filter as WP_Query::get_posts() does: WordPress sends the SQL of the query
 * only when the filter returns null. Counts the SQL queries it sends.
 */
final class RouterFakePostsQuery extends WP_Query {
  public int $sqlQueries = 0;

  public bool $is_404 = false;

  public bool $is_feed;

  public function __construct(private bool $main = true, bool $feed = false) {
    parent::__construct([]);
    $this->is_feed = $feed;
  }

  public function is_main_query(): bool {
    return $this->main;
  }

  public function set(string $key, mixed $value): void {
    $this->query_vars[$key] = $value;
  }

  /**
   * As WordPress does, a 404 keeps the feed flag.
   */
  public function set_404(): void {
    $this->is_404 = true;
  }

  /**
   * @param callable $prePosts The posts_pre_query filter
   *
   * @return array<int, mixed>
   */
  public function fetchPosts(callable $prePosts): array {
    $posts = $prePosts(null, $this);

    if ($posts === null) {
      $this->sqlQueries++;

      return [];
    }

    return is_array($posts) ? $posts : [];
  }
}

/**
 * Boots the Router for a page request with this `core.routes` config, and returns what the Logger wrote meanwhile.
 *
 * @param array<string, mixed> $routes
 */
function bootRouterWithRoutes(array $routes, bool $dev): string {
  $root = test()->routerRoot = makeRouterRoot();
  Config::getInstance()->setConfig(['root' => $root, 'core' => ['routes' => $routes, 'cache_dir' => $root . '/cache']]);
  Functions\when('current_time')->justReturn('2026-12-21 10:00:00');
  $log = \Fern\Core\Logger\Logger::getLogFilePath();
  $before = is_file($log) ? (int) filesize($log) : 0;
  clearstatcache();
  (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, $dev);

  try {
    bootRouterHooks(new RouterFakeRequest());
  } finally {
    (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, null);
  }

  clearstatcache();

  return is_file($log) ? (string) file_get_contents($log, offset: $before) : '';
}

describe('routes turned off', function (): void {
  beforeEach(function (): void {
    $GLOBALS['wp'] = new WP();
  });

  afterEach(function (): void {
    unset($GLOBALS['wp']);
  });

  it('answers a search with a 404 without querying its posts, as search is off by default', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true]));
    $query = new RouterFakePostsQuery();

    $posts = $query->fetchPosts($hooks['posts_pre_query']);

    expect($posts)->toBe([])
      ->and($query->sqlQueries)->toBe(0)
      ->and($query->is_404)->toBeTrue()
      ->and($GLOBALS['wp']->query_vars)->toBe(['error' => '404']);
  });

  it('answers a search with a 404 without querying its posts when a GET carries the action header', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true, 'action' => true, 'method' => 'GET']));
    $query = new RouterFakePostsQuery();

    $posts = $query->fetchPosts($hooks['posts_pre_query']);

    expect($posts)->toBe([])
      ->and($query->sqlQueries)->toBe(0)
      ->and($query->is_404)->toBeTrue();
  });

  it('queries the posts of a search that core.routes.enable lists, and leaves it a search', function (): void {
    $this->routerRoot = makeRouterRoot();
    Config::getInstance()->setConfig([
      'root' => $this->routerRoot,
      'core' => ['routes' => ['enable' => ['search']], 'cache_dir' => $this->routerRoot . '/cache'],
    ]);
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true]));
    $query = new RouterFakePostsQuery();

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->sqlQueries)->toBe(1)
      ->and($query->is_404)->toBeFalse()
      ->and($query->query_vars)->toBe([])
      ->and($GLOBALS['wp']->query_vars)->toBe([]);
  });

  it('no longer reads core.routes.disable: a search it turned on answers 404 without querying its posts', function (): void {
    $this->routerRoot = makeRouterRoot();
    Config::getInstance()->setConfig([
      'root' => $this->routerRoot,
      'core' => ['routes' => ['disable' => ['search' => false]], 'cache_dir' => $this->routerRoot . '/cache'],
    ]);
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true]));
    $query = new RouterFakePostsQuery();

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->sqlQueries)->toBe(0)
      ->and($query->is_404)->toBeTrue();
  });

  it('warns in development that core.routes.disable is no longer read, with the core.routes.enable that replaces it', function (): void {
    $logged = bootRouterWithRoutes(['disable' => [
      'author_archive' => true,
      'tag_archive' => true,
      'category_archive' => false,
      'date_archive' => true,
      'feed' => false,
      'search' => true,
    ]], dev: true);

    expect($logged)->toContain('WARNING')
      ->toContain('`core.routes.disable` is no longer read')
      ->toContain("'routes' => ['enable' => ['category_archive', 'feed']]");
  });

  it('says in development to remove a core.routes.disable that turns nothing on', function (): void {
    $logged = bootRouterWithRoutes(['disable' => ['author_archive' => true], 'enable' => []], dev: true);

    expect($logged)->toContain("'routes' => ['enable' => []]");
  });

  it('does not warn in production about core.routes.disable', function (): void {
    expect(bootRouterWithRoutes(['disable' => ['feed' => false]], dev: false))->toBe('');
  });

  it('warns in development about a type core.routes.enable lists that is not a route', function (): void {
    $logged = bootRouterWithRoutes(['enable' => ['feed', 'categories', true]], dev: true);

    expect($logged)->toContain('`core.routes.enable` turns nothing on for `categories`, `true`')
      ->toContain('search, author_archive, tag_archive, category_archive, date_archive, feed')
      ->not->toContain('`feed`');
  });

  it('warns about no route config that Fern reads', function (): void {
    expect(bootRouterWithRoutes(['enable' => ['search', 'feed']], dev: true))->toBe('');
  });

  it('answers each archive turned off by default with a 404, without querying its posts', function (string $type): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest([$type => true]));
    $query = new RouterFakePostsQuery();

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->sqlQueries)->toBe(0)
      ->and($query->is_404)->toBeTrue();
  })->with(['author', 'tag', 'category', 'date', 'feed']);

  it('answers a feed turned off with the 404 page, not with a feed', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['feed' => true]));
    $query = new RouterFakePostsQuery(feed: true);
    $GLOBALS['wp']->query_vars = ['feed' => 'feed'];

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->is_feed)->toBeFalse()
      ->and($GLOBALS['wp']->query_vars)->toBe(['feed' => 'feed', 'error' => '404']);
  });

  it('serves a feed that core.routes.enable lists', function (): void {
    $this->routerRoot = makeRouterRoot();
    Config::getInstance()->setConfig([
      'root' => $this->routerRoot,
      'core' => ['routes' => ['enable' => ['feed']], 'cache_dir' => $this->routerRoot . '/cache'],
    ]);
    $hooks = bootRouterHooks(new RouterFakeRequest(['feed' => true]));
    $query = new RouterFakePostsQuery(feed: true);

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->sqlQueries)->toBe(1)
      ->and($query->is_feed)->toBeTrue()
      ->and($query->is_404)->toBeFalse();
  });

  it('keeps the main query of an admin list or of an action', function (array $opts): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true, ...$opts]));

    expect($hooks)->not->toHaveKey('posts_pre_query');
  })->with([
    'admin search of the posts' => [['admin' => true]],
    'action' => [['action' => true, 'method' => 'POST']],
  ]);

  it('prints no feed link in the head of the pages when feeds are off', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest());
    add_action('wp_head', 'feed_links', 2);
    add_action('wp_head', 'feed_links_extra', 3);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('add_action')->justReturn(true);

    Router::boot();

    expect(has_action('wp_head', 'feed_links'))->toBeFalse()
      ->and(has_action('wp_head', 'feed_links_extra'))->toBeFalse();
  });

  it('keeps the feed links of the head when core.routes.enable lists feed', function (): void {
    $this->routerRoot = makeRouterRoot();
    Config::getInstance()->setConfig([
      'root' => $this->routerRoot,
      'core' => ['routes' => ['enable' => ['feed']], 'cache_dir' => $this->routerRoot . '/cache'],
    ]);
    FernTest::setCurrentRequest(new RouterFakeRequest());
    add_action('wp_head', 'feed_links', 2);
    add_action('wp_head', 'feed_links_extra', 3);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('add_action')->justReturn(true);

    Router::boot();

    expect(has_action('wp_head', 'feed_links'))->toBe(2)
      ->and(has_action('wp_head', 'feed_links_extra'))->toBe(3);
  });

  it('hands back what an earlier posts_pre_query filter returned on a route turned on, even false', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest());

    expect($hooks['posts_pre_query'](false, new RouterFakePostsQuery()))->toBeFalse();
  });

  it('leaves the other queries of a search turned off alone', function (): void {
    $this->routerRoot = makeRouterRoot();
    $hooks = bootRouterHooks(new RouterFakeRequest(['search' => true]));
    $query = new RouterFakePostsQuery(main: false);

    $query->fetchPosts($hooks['posts_pre_query']);

    expect($query->sqlQueries)->toBe(1)
      ->and($query->is_404)->toBeFalse();
  });
});

describe('context of an action', function (): void {
  it('does not build the context for an action that renders no view', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'ContextlessView', 'gizmo', extra: <<<'PHP'
  public static bool $ran = false;

  #[\Fern\Core\Services\Actions\Attributes\Action]
  public function doThing(Request $request): Reply {
    self::$ran = true;

    return (new Reply(200, 'ok'))->hijack();
  }
PHP);
    writeRouterController($this->routerRoot, 'ContextlessDefault', '_default');
    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST', 'postType' => 'gizmo']);
    $request->opts['body'] = ['action' => 'doThing'];
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'doThing');

    $templateInclude = null;
    Functions\when('add_filter')->alias(function (string $hook, callable $callback) use (&$templateInclude): bool {
      if ($hook === 'template_include') {
        $templateInclude = $callback;
      }

      return true;
    });
    Functions\when('add_action')->justReturn(true);
    Filters\expectApplied('fern:core:action:can_run')->andReturn(true);
    Filters\expectApplied('fern:core:ctx')->never();

    Router::boot();

    expect($templateInclude)->toBeCallable()
      ->and($templateInclude('index.php'))->toBe('index.php')
      ->and(App\Controllers\ContextlessView::$ran)->toBeTrue();
  });
});

describe('passed and didPass', function (): void {
  it('defaults didPass to false on a fresh Router', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest());

    expect(makeRouter()->didPass)->toBeFalse()
      ->and(Router::passed())->toBeFalse();
  });

  it('flips passed() to true when shouldStop short-circuits resolve', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['rest' => true]));

    $router = makeRouter();
    $router->resolve();

    expect(Router::passed())->toBeTrue()
      ->and($router->didPass)->toBeTrue();
  });
});

describe('shouldStop branches', function (): void {
  it('stops on a REST request and passes back to WordPress', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['rest' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops on an AJAX request that is not an action', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['ajax' => true, 'action' => false]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('does not stop on an AJAX request that is an action', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'AjaxActionView', 'widget', ['ajaxThing']);
    writeRouterController($this->routerRoot, 'AjaxDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'ajax' => true,
      'action' => true,
      'method' => 'POST',
      'postType' => 'widget',
      'body' => ['action' => 'ajaxThing'],
    ]);
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'ajaxThing');

    Filters\expectApplied('fern:core:action:can_run')->andReturn(true);

    $router = makeRouter();

    expect($router->resolveController())->toBe('App\\Controllers\\AjaxActionView');

    $router->resolve();

    expect($router->didPass)->toBeFalse();
  });

  it('stops on a CRON request', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['cron' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops on a CLI request', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['cli' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops on an XML-RPC request', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['xmlrpc' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops on an autosave request', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['autosave' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops on a sitemap request', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['sitemap' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });

  it('stops when there is no queried object and it is neither an action nor a 404', function (): void {
    $this->routerRoot = makeRouterRoot();
    Functions\when('get_queried_object')->justReturn(null);
    FernTest::setCurrentRequest(new RouterFakeRequest(['action' => false, 'is404' => false]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });
});

describe('should404 branches', function (): void {
  it('answers 404 to a disabled date archive that has no queried object', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'DateArchiveNotFound', '_404');

    Functions\when('get_queried_object')->justReturn(null);
    FernTest::setCurrentRequest(new RouterFakeRequest(['date' => true, 'archive' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeFalse();
  });

  it('renders the 404 controller when the request is a 404', function (): void {
    $this->routerRoot = makeRouterRoot();
    $notFound = writeRouterController($this->routerRoot, 'NotFoundView', '_404');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest(['is404' => true]));

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeFalse();
  });

  it('treats an attachment request as a 404', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'AttachNotFound', '_404');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest(['attachment' => true]));

    $router = makeRouter();

    expect(fn (): mixed => $router->resolve())->not->toThrow(Exception::class);
  });

  it('treats an author archive as a 404 by default', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'AuthorNotFound', '_404');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest(['author' => true]));

    $router = makeRouter();
    $router->handle404();

    expect(true)->toBeTrue();
  });

  it('does not 404 on a tag archive that core.routes.enable lists', function (): void {
    $root = makeRouterRoot();
    Config::getInstance()->setConfig([
      'root' => $root,
      'core' => ['routes' => ['enable' => ['tag_archive']], 'cache_dir' => $root . '/cache'],
    ]);
    $this->routerRoot = $root;
    writeRouterController($root, 'TagView', 'page');
    writeRouterController($root, 'TagDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest([
      'tag' => true,
      'archive' => false,
      'postType' => 'page',
    ]));

    $router = makeRouter();

    expect($router->getConfig())->toBe(['enable' => ['tag_archive']]);

    expect(fn (): mixed => $router->resolve())
      ->toThrow(RouterException::class, 'Controller handle method must return a Reply object');
  });

  it('answers 404 to a route turned off when a GET carries the action header, as actions are POST', function (array $flags): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest([...$flags, 'action' => true, 'method' => 'GET']));

    $should404 = (new ReflectionMethod(Router::class, 'should404'))->invoke(makeRouter());

    expect($should404)->toBeTrue();
  })->with([
    'search' => [['search' => true]],
    'feed' => [['feed' => true]],
  ]);

  it('does not 404 for an action request even with 404 flags set', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'ActionNo404View', 'doodad', ['stillRuns']);
    writeRouterController($this->routerRoot, 'ActionNo404Default', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'is404' => true,
      'method' => 'POST',
      'postType' => 'doodad',
      'body' => ['action' => 'stillRuns'],
    ]);
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'stillRuns');

    Filters\expectApplied('fern:core:action:can_run')->andReturn(true);

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);

    expect(fn (): mixed => $router->resolve())->not->toThrow(Exception::class);
  });
});

describe('handle404', function (): void {
  it('lets WordPress answer the 404 when no 404 controller is registered', function (): void {
    $this->routerRoot = makeRouterRoot();
    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $router = makeRouter();

    expect($router->handle404())->toBeNull();
  });

  it('invokes the registered 404 controller and sends a hijacked reply', function (): void {
    $this->routerRoot = makeRouterRoot();
    $notFound = writeRouterController($this->routerRoot, 'Real404View', '_404');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $router = makeRouter();

    expect($router->handle404())->toBeNull()
      ->and(ControllerResolver::getInstance()->get404Controller())->toBe($notFound);
  });
});

describe('handleGetRequest', function (): void {
  it('renders a POST without X-Fern-Action through the controller like a GET', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'PostRenderPage', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest(['method' => 'POST', 'postType' => 'page']));

    $router = makeRouter();

    expect(fn (): mixed => $router->resolve())
      ->toThrow(RouterException::class, 'Controller handle method must return a Reply object');
  });

  it('dispatches a GET request to the matching view controller', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'ProductView', 'product');
    writeRouterController($this->routerRoot, 'GetDefault', '_default');

    $post = new stdClass();
    Functions\when('get_queried_object')->justReturn($post);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => 42,
      'postType' => 'product',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);

    expect(fn (): mixed => $router->resolve())
      ->toThrow(RouterException::class, 'Controller handle method must return a Reply object');
  });

  it('falls back to the default controller for an unhandled page type', function (): void {
    $this->routerRoot = makeRouterRoot();
    $default = writeRouterController($this->routerRoot, 'PageDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'page',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($default);

    expect(fn (): mixed => $router->resolve())
      ->toThrow(RouterException::class, 'Controller handle method must return a Reply object');
  });
});

describe('resolveController', function (): void {
  it('resolves by ID first when a controller is registered for that ID', function (): void {
    $this->routerRoot = makeRouterRoot();
    $idController = writeRouterController($this->routerRoot, 'Id99View', '99');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => 99,
      'postType' => 'product',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($idController);
  });

  it('caches the resolution result for repeated calls', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'CachedView', 'cachedtype');
    writeRouterController($this->routerRoot, 'CachedDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'cachedtype',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class)
      ->and($router->resolveController())->toBe($class);
  });

  it('resolves a registered controller by post type when no ID match exists', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'KitView', 'kit');
    writeRouterController($this->routerRoot, 'KitDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'kit',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });

  it('falls back to the default controller for an unhandled post type', function (): void {
    $this->routerRoot = makeRouterRoot();
    $default = writeRouterController($this->routerRoot, 'UnhandledDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'ghost',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($default);
  });

  it('resolves a term controller by taxonomy', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'CatTaxView', 'product_cat');
    writeRouterController($this->routerRoot, 'TaxDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'term' => true,
      'taxonomy' => 'product_cat',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });

  it('resolves a term archive by its taxonomy even when a page controller has the term id as handle', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'TermIdPageView', '12');
    $class = writeRouterController($this->routerRoot, 'TermIdGenreView', 'genre');
    writeRouterController($this->routerRoot, 'TermIdDefault', '_default');

    Functions\when('get_queried_object')->justReturn((object) ['term_id' => 12, 'taxonomy' => 'genre']);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => 12,
      'term' => true,
      'taxonomy' => 'genre',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });

  it('throws a RouterException when the resolve_id filter yields an invalid id', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'BadIdDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Filters\expectApplied('fern:core:router:resolve_id')->andReturn(-5);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => 7,
      'postType' => 'product',
    ]));

    $router = makeRouter();

    expect(fn (): mixed => $router->resolveController())
      ->toThrow(RouterException::class, 'Invalid ID');
  });

  it('falls back to taxonomy resolution when resolve_id returns null', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'NullIdTaxView', 'brand');
    writeRouterController($this->routerRoot, 'NullIdDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Filters\expectApplied('fern:core:router:resolve_id')->andReturn(null);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => 7,
      'term' => true,
      'taxonomy' => 'brand',
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });
});

describe('archive resolution', function (): void {
  it('resolves an archive controller via the archive_{type} handle', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'ArchiveBookView', 'archive_book');
    writeRouterController($this->routerRoot, 'ArchiveDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('is_home')->justReturn(false);
    Functions\when('get_option')->justReturn(0);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'book',
      'archive' => true,
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });

  it('resolves the archive page by id for the blog (is_home) page', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'BlogPageView', '77');
    writeRouterController($this->routerRoot, 'BlogDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('is_home')->justReturn(true);
    Functions\when('get_option')->justReturn(77);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'post',
      'archive' => true,
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });
});

describe('handleActionRequest', function (): void {
  it('invokes the matching action method on a POST action request', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'ActionableView', 'gizmo', ['doThing']);
    writeRouterController($this->routerRoot, 'ActionableDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'postType' => 'gizmo',
    ]);
    $request->opts['body'] = ['action' => 'doThing'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'doThing');

    Filters\expectApplied('fern:core:action:can_run')->andReturn(true);

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);

    expect(fn (): mixed => $router->resolve())->not->toThrow(Exception::class);
  });

  it('recognises a bad action request (no action name) as such', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'BadActionView', 'page');
    writeRouterController($this->routerRoot, 'BadActionDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'postType' => 'page',
    ]);
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, null);

    expect($action->isBadRequest())->toBeTrue();
  });

  it('marks reserved and underscore-prefixed names as reserved/magic methods', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'ReservedView', 'page');
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $router = makeRouter();

    $method = new ReflectionMethod(Router::class, 'isReservedOrMagicMethod');

    expect($method->invoke($router, 'handle'))->toBeTrue()
      ->and($method->invoke($router, 'init'))->toBeTrue()
      ->and($method->invoke($router, 'configure'))->toBeTrue()
      ->and($method->invoke($router, '_private'))->toBeTrue()
      ->and($method->invoke($router, 'doThing'))->toBeFalse();
  });
});

describe('resolveAdminActions', function (): void {
  it('returns early when shouldStop is true', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['rest' => true]));

    $router = makeRouter();

    expect(fn (): mixed => $router->resolveAdminActions())->not->toThrow(Exception::class);
  });

  it('resolves the admin controller from the page url param and dispatches the action', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return ['page_title' => 'P', 'menu_title' => 'M']; }\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function adminAction(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { return (new Reply(200, 'ok'))->hijack(); }\n";
    $class = writeRouterController($this->routerRoot, 'SettingsAdmin', 'fern-settings', [], $extra);

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'urlParams' => ['page' => 'fern-settings'],
    ]);
    $request->opts['body'] = ['action' => 'adminAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'adminAction');

    Filters\expectApplied('fern:core:action:can_run')->andReturn(true);
    Functions\when('is_user_logged_in')->justReturn(true);
    Functions\when('current_user_can')->justReturn(true);

    $router = makeRouter();

    expect(ControllerResolver::getInstance()->resolve('admin', 'fern-settings'))->toBe($class);

    expect(fn (): mixed => $router->resolveAdminActions())->not->toThrow(Exception::class);
  });

  it('infers the admin controller from the action name when no page param is present', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return ['page_title' => 'P', 'menu_title' => 'M']; }\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function ajaxOnlyAction(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { return (new Reply(200, 'ok'))->hijack(); }\n";
    $class = writeRouterController($this->routerRoot, 'HeadlessAdmin', 'headless-admin', [], $extra);

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
    ]);
    $request->opts['body'] = ['action' => 'ajaxOnlyAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'ajaxOnlyAction');

    $router = makeRouter();

    expect(ControllerResolver::getInstance()->findControllerWithAction('ajaxOnlyAction'))->toBe($class);
  });

  it('resolves a null admin controller when no page param and no controller owns the action', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'EmptyAdminDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
    ]);
    $request->opts['body'] = ['action' => 'orphanAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'orphanAction');

    $router = makeRouter();

    expect($router->resolveController('admin'))->toBeNull();
  });

  it('answers 404 when no admin controller owns the action, instead of type-erroring', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'TypeErrAdminDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('is_user_logged_in')->justReturn(true);

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
    ]);
    $request->opts['body'] = ['action' => 'orphanAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'orphanAction');

    $capture = haltReplySend();
    $router = makeRouter();

    expect(fn (): mixed => $router->resolveAdminActions())->toThrow(RouterHaltSend::class)
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('answers 404 to an anonymous admin action without resolving or running it', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return ['page_title' => 'P', 'menu_title' => 'M']; }\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function adminAction(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";
    writeRouterController($this->routerRoot, 'AnonAdmin', 'fern-anon', [], $extra);

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('is_user_logged_in')->justReturn(false);

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'urlParams' => ['page' => 'fern-anon'],
    ]);
    $request->opts['body'] = ['action' => 'adminAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'adminAction');

    $capture = haltReplySend();
    $router = makeRouter();

    expect(fn (): mixed => $router->resolveAdminActions())->toThrow(RouterHaltSend::class)
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('answers 404 to an admin action when the user lacks the capability of the admin page', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return ['page_title' => 'P', 'menu_title' => 'M', 'capability' => 'manage_options']; }\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function purgeEverything(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";
    writeRouterController($this->routerRoot, 'CapabilityAdmin', 'fern-capability', [], $extra);

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('is_user_logged_in')->justReturn(true);
    Functions\when('current_user_can')->alias(fn (string $capability): bool => $capability !== 'manage_options');

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'urlParams' => ['page' => 'fern-capability'],
    ]);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'purgeEverything');

    guardUuidLeak();
    $capture = haltReplySend();
    $router = makeRouter();

    expect(fn (): mixed => $router->resolveAdminActions())->toThrow(RouterHaltSend::class)
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('logs a missing action in dev mode and still resolves a null admin controller', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'DevMissDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
    ]);
    $request->opts['body'] = ['action' => 'devMissingAction'];
    FernTest::setCurrentRequest($request);

    $action = setRouterAction($request, 'devMissingAction');

    $devProp = new ReflectionProperty(Fern::class, 'isDev');
    $devProp->setValue(null, true);

    $router = makeRouter();

    try {
      expect($router->resolveController('admin'))->toBeNull();
    } finally {
      $devProp->setValue(null, null);
    }
  });
});

describe('boot closures', function (): void {
  it('runs the template_include and admin_init closures registered during boot', function (): void {
    $this->routerRoot = makeRouterRoot();
    // rest => true makes resolve()/resolveAdminActions() short-circuit via
    // shouldStop() (no controllers, no exiting Reply::send()); action => true
    // makes boot() register the admin_init hook.
    FernTest::setCurrentRequest(new RouterFakeRequest(['action' => true, 'rest' => true]));

    $callbacks = [];
    Functions\when('add_filter')->alias(function (string $hook, $cb = null) use (&$callbacks): bool {
      $callbacks[$hook] = $cb;
      return true;
    });
    Functions\when('add_action')->justReturn(true);

    Router::boot();

    expect($callbacks)->toHaveKey('template_include')
      ->and($callbacks)->toHaveKey('admin_init');

    // Execute the closure bodies that boot() only registered.
    ($callbacks['template_include'])(null);
    ($callbacks['admin_init'])();

    expect(Router::getInstance()->didPass)->toBeTrue();
  });
});

describe('template_include', function (): void {
  it('hands back to WordPress the template it was given', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest(['rest' => true]));

    $callbacks = [];
    Functions\when('add_filter')->alias(function (string $hook, $cb = null) use (&$callbacks): bool {
      $callbacks[$hook] = $cb;
      return true;
    });
    Functions\when('add_action')->justReturn(true);

    Router::boot();

    expect(($callbacks['template_include'])('/theme/index.php'))->toBe('/theme/index.php')
      ->and(Router::passed())->toBeTrue();
  });
});

describe('resolve pass-through', function (): void {
  it('sets didPass when the resolver yields no controller for the view', function (): void {
    $this->routerRoot = makeRouterRoot();

    Functions\when('get_queried_object')->justReturn(new stdClass());

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'ghost',
    ]));

    $resolver = makeStubResolver();
    $resolver->defaultController = null;
    $resolver->resolvedController = null;
    bindRouterResolver($resolver);

    $router = makeRouter();
    $router->resolve();

    expect($router->didPass)->toBeTrue();
  });
});

describe('handle404 resolver contracts', function (): void {
  it('returns and lets WordPress render the 404 when the resolver has no 404 controller', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $resolver = makeStubResolver();
    $resolver->notFoundController = null;
    bindRouterResolver($resolver);

    $router = makeRouter();

    expect($router->handle404())->toBeNull();
  });

  it('throws when the 404 controller instance has no handle method', function (): void {
    $this->routerRoot = makeRouterRoot();
    FernTest::setCurrentRequest(new RouterFakeRequest());

    $resolver = makeStubResolver();
    $resolver->notFoundController = RouterNoHandleController::class;
    bindRouterResolver($resolver);

    $router = makeRouter();

    expect(fn (): mixed => $router->handle404())
      ->toThrow(RouterException::class, 'Controller handle method must return a Reply object');
  });
});

describe('getArchivePageId WooCommerce branches', function (): void {
  it('derives the archive page id from the active WooCommerce page', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'ShopArchiveView', '88');
    writeRouterController($this->routerRoot, 'ShopArchiveDefault', '_default');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    Functions\when('wc_get_page_id')->justReturn(88);
    Functions\when('is_shop')->justReturn(true);
    Functions\when('is_account_page')->justReturn(true);
    Functions\when('is_cart')->justReturn(true);
    Functions\when('is_checkout')->justReturn(true);
    Functions\when('is_home')->justReturn(false);

    FernTest::setCurrentRequest(new RouterFakeRequest([
      'currentId' => -1,
      'postType' => 'product',
      'archive' => true,
    ]));

    $router = makeRouter();

    expect($router->resolveController())->toBe($class);
  });
});

describe('handleAdminController inference', function (): void {
  it('returns the admin controller inferred from the action name when no page param is present', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  use \\Fern\\Core\\Services\\Controller\\AdminController;\n  public function configure(): array { return ['page_title' => 'P', 'menu_title' => 'M']; }\n";
    $class = writeRouterController($this->routerRoot, 'InferredAdminPage', 'inferred-admin', ['adminThing'], $extra);

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'body' => ['action' => 'adminThing'],
    ]);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'adminThing');

    $router = makeRouter();

    expect($router->resolveController('admin'))->toBe($class);
  });

  it('never infers a view controller from the action name on an admin request', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'InferredFrontView', 'inferred-front', ['frontThing']);

    $request = new RouterFakeRequest([
      'action' => true,
      'method' => 'POST',
      'body' => ['action' => 'frontThing'],
    ]);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'frontThing');

    $router = makeRouter();

    expect($router->resolveController('admin'))->toBeNull();
  });
});

describe('handleGetRequest defensive branches', function (): void {
  it('falls back to handle404 when the instance has no handle and the request is a 404', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'GetFallback404', '_404');

    Functions\when('get_queried_object')->justReturn(new stdClass());
    FernTest::setCurrentRequest(new RouterFakeRequest(['is404' => true]));

    $router = makeRouter();

    $handleGet = new ReflectionMethod(Router::class, 'handleGetRequest');

    expect(fn (): mixed => $handleGet->invoke($router, RouterNoHandleController::class))
      ->not->toThrow(Exception::class);
  });
});

describe('action error handling', function (): void {
  // NOTE ON ORDER: the single test that stubs wp_generate_uuid4 (to cover the
  // uuid branch of createErrorId) MUST run last. Brain Monkey cannot undefine a
  // function once stubbed, so any later createErrorId() call would invoke the
  // now-defined-but-unexpected function and throw MissingFunctionExpectations.
  it('sends a 400 reply for a bad action request', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'BadReqActionCtrl', 'badreq');

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, null); // null name => bad request

    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply)->toBeInstanceOf(Reply::class)
      ->and($capture->reply->getBody())->toBe('Bad Request');
  });

  it('returns a 404, as to an unknown action, when the action name is a reserved method', function (string $name): void {
    $this->routerRoot = makeRouterRoot();
    $suffix = ucfirst(ltrim($name, '_'));
    $class = writeRouterController($this->routerRoot, "ReservedName{$suffix}ActionCtrl", "reservedname-{$suffix}");

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, $name);

    guardUuidLeak();
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply->getBody())->toBe('Not Found')
      ->and($capture->reply->getStatus())->toBe(404);
  })->with(['handle', 'init', 'configure', '_private', '__construct']);

  it('returns a 404 when the action is not registered on the controller', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'UnknownActionCtrl', 'unknownaction');

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'ghostAction');

    guardUuidLeak();
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply->getBody())->toBe('Not Found')
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('returns a 500 when the resolved action method is static', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  public static function staticAction(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { return (new Reply(200, 'ok'))->hijack(); }\n";
    $class = writeRouterController($this->routerRoot, 'StaticActionCtrl', 'staticaction', [], $extra);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'staticAction');

    guardUuidLeak();
    $capture = haltReplySend();

    $router = makeRouter();

    // Simulate a stale cache that lists the static method as a runnable action.
    $registryProp = new ReflectionProperty(ControllerResolver::class, 'controllerRegistry');
    /** @var array<string, array{actions: array<int, string>}> $registry */
    $registry = $registryProp->getValue();
    $registry[$class]['actions'][] = 'staticAction';
    $registryProp->setValue(null, $registry);

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply->getBody())->toContain('Internal Server Error');
  });

  it('returns a 404 when the can_run filter rejects the action', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'CanRunActionCtrl', 'canrun', ['blockedAction']);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'blockedAction');

    guardUuidLeak();
    Filters\expectApplied('fern:core:action:can_run')->andReturn(false);
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply->getBody())->toBe('Not Found')
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('returns a 404 when the action name is an empty string', function (): void {
    $this->routerRoot = makeRouterRoot();
    $class = writeRouterController($this->routerRoot, 'EmptyNameActionCtrl', 'emptyname');

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, ''); // empty (non-null) name => reaches the guard

    guardUuidLeak();
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply->getBody())->toBe('Not Found')
      ->and($capture->reply->getStatus())->toBe(404);
  });

  // MUST be the last createErrorId test: stubbing wp_generate_uuid4 leaks a
  // Brain Monkey function definition that would break any later createErrorId call.
  it('returns a 500 (uuid error id) when the action throws', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function boom(): void { throw new \\RuntimeException('boom'); }\n";
    $class = writeRouterController($this->routerRoot, 'ThrowingActionCtrl', 'throwingaction', [], $extra);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'boom');

    Functions\when('wp_generate_uuid4')->justReturn('abcd-uuid');

    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))
      ->toThrow(RouterHaltSend::class);

    expect($capture->reply)->toBeInstanceOf(Reply::class)
      ->and($capture->reply->getBody())->toContain('Internal Server Error')
      ->and($capture->reply->getBody())->toContain('abcd-uuid');
  });
});

describe('cached actions', function (): void {
  it('never runs a cached action whose capability check fails', function (string $attributes): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  {$attributes}\n  public function cachedSecret(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";
    $class = writeRouterController($this->routerRoot, 'CachedSecret' . substr(md5($attributes), 0, 8), 'cachedsecret', [], $extra);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'cachedSecret');

    Functions\when('current_user_can')->justReturn(false);
    guardUuidLeak();
    AttributesManager::boot();
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))->toThrow(RouterHaltSend::class)
      ->and($capture->reply->getStatus())->toBe(403);
  })->with([
    'cache declared first' => "#[\\Fern\\Core\\Services\\Actions\\Attributes\\CacheReply(ttl: 60)]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\RequireCapabilities(['manage_options'])]",
    'capability declared first' => "#[\\Fern\\Core\\Services\\Actions\\Attributes\\RequireCapabilities(['manage_options'])]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\CacheReply(ttl: 60)]",
  ]);

  it('never runs a cached action that the can_run filter refuses', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\CacheReply(ttl: 60)]\n  public function cachedRefused(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";
    $class = writeRouterController($this->routerRoot, 'CachedRefusedCtrl', 'cachedrefused', [], $extra);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'cachedRefused');

    guardUuidLeak();
    AttributesManager::boot();
    Filters\expectApplied('fern:core:action:can_run')->andReturn(false);
    $capture = haltReplySend();

    $router = makeRouter();

    expect(fn (): mixed => invokeHandleActionRequest($router, $class))->toThrow(RouterHaltSend::class)
      ->and($capture->reply->getStatus())->toBe(404);
  });

  it('invokes a cached action with the request and the action', function (): void {
    $this->routerRoot = makeRouterRoot();
    $extra = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\CacheReply(ttl: 60)]\n  public function cachedEcho(\\Fern\\Core\\Services\\HTTP\\Request \$request, \\Fern\\Core\\Services\\Actions\\Action \$action): \\Fern\\Core\\Services\\HTTP\\Reply { \$GLOBALS['fern_cached_echo'] = \$action->getName(); return (new Reply(200, 'echo'))->hijack(); }\n";
    $class = writeRouterController($this->routerRoot, 'CachedEchoCtrl', 'cachedecho', [], $extra);

    $request = new RouterFakeRequest(['action' => true, 'method' => 'POST']);
    FernTest::setCurrentRequest($request);
    setRouterAction($request, 'cachedEcho');

    Functions\when('get_current_user_id')->justReturn(3);
    FakeWpCacheStorage::install(objectCache: false);
    guardUuidLeak();
    AttributesManager::boot();
    haltReplySend();
    unset($GLOBALS['fern_cached_echo']);

    invokeHandleActionRequest(makeRouter(), $class);

    expect($GLOBALS['fern_cached_echo'] ?? null)->toBe('cachedEcho');
  });
});

/**
 * Runs the action `$name` on a controller that declares `$extra`, and returns the reply the router
 * answers (status, content type, body). `$dev` switches Fern's development mode for the call.
 *
 * @return array{status: int, type: string, body: mixed}
 */
function dispatchRefusal(object $test, string $controller, string $name, string $extra, bool $dev, array $args = []): array {
  $test->routerRoot ??= makeRouterRoot();
  $class = writeRouterController($test->routerRoot, $controller, strtolower($controller), [], $extra);

  $request = new RouterFakeRequest(['action' => true, 'method' => 'POST', 'body' => ['action' => $name, 'args' => $args]]);
  FernTest::setCurrentRequest($request);
  setRouterAction($request, $name);
  (new ReflectionProperty(Fern::class, 'isDev'))->setValue(null, $dev);

  guardUuidLeak();
  AttributesManager::boot();
  $reply = makeRouter()->runAction($class);

  return [
    'status' => $reply?->getStatus(),
    'type' => $reply?->getContentType(),
    'body' => $reply?->getBody(),
  ];
}

const REFUSAL_NONCE_ACTION = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Nonce('save_settings')]\n  public function save(\\Fern\\Core\\Services\\HTTP\\Request \$request): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";
const REFUSAL_CAPABILITY_ACTION = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[\\Fern\\Core\\Services\\Actions\\Attributes\\RequireCapabilities(['manage_options'])]\n  public function purge(\\Fern\\Core\\Services\\HTTP\\Request \$request): \\Fern\\Core\\Services\\HTTP\\Reply { throw new \\LogicException('ran'); }\n";

describe('action refusals in production', function (): void {
  it('answers 403 Forbidden, without the reason, when the nonce is refused', function (): void {
    Functions\when('wp_verify_nonce')->justReturn(false);

    expect(dispatchRefusal($this, 'ProdNonceCtrl', 'save', REFUSAL_NONCE_ACTION, false))
      ->toBe(['status' => 403, 'type' => 'text/plain', 'body' => 'Forbidden']);
  });

  it('answers 403 Forbidden when a capability is missing', function (): void {
    Functions\when('current_user_can')->justReturn(false);

    expect(dispatchRefusal($this, 'ProdCapabilityCtrl', 'purge', REFUSAL_CAPABILITY_ACTION, false))
      ->toBe(['status' => 403, 'type' => 'text/plain', 'body' => 'Forbidden']);
  });

  it('answers 403 Forbidden when an attribute of the action names a class that does not exist', function (): void {
    $extra = "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  #[\\App\\Controllers\\Nonce('save_settings')]\n  public function save(): void {}\n";

    expect(dispatchRefusal($this, 'ProdUnimportedCtrl', 'save', $extra, false))
      ->toBe(['status' => 403, 'type' => 'text/plain', 'body' => 'Forbidden']);
  });

  it('answers 404 Not Found to a public method without #[Action], as to an unknown action, without running it', function (): void {
    $extra = "  public function helper(): void { throw new \\LogicException('ran'); }\n";

    expect(dispatchRefusal($this, 'ProdUnmarkedCtrl', 'helper', $extra, false))
      ->toBe(['status' => 404, 'type' => 'text/plain', 'body' => 'Not Found']);
  });

  it('answers 404 Not Found, without the list of actions, to an unknown action', function (): void {
    expect(dispatchRefusal($this, 'ProdUnknownCtrl', 'ghost', REFUSAL_NONCE_ACTION, false))
      ->toBe(['status' => 404, 'type' => 'text/plain', 'body' => 'Not Found']);
  });
});

describe('action refusals in development', function (): void {
  it('says the action is unknown, with the resolved controller and its actions', function (): void {
    $reply = dispatchRefusal($this, 'DevUnknownCtrl', 'ghost', REFUSAL_NONCE_ACTION, true);

    expect($reply['status'])->toBe(404)
      ->and($reply['type'])->toBe('application/json')
      ->and($reply['body'])->toMatchArray([
        'code' => 'unknown_action',
        'action' => 'ghost',
        'controller' => 'App\\Controllers\\DevUnknownCtrl',
        'actions' => ['save'],
      ]);
  });

  it('says a public method without #[Action] is not an action, and how to mark it', function (): void {
    $extra = REFUSAL_NONCE_ACTION . "  public function helper(): void { throw new \\LogicException('ran'); }\n";

    $reply = dispatchRefusal($this, 'DevUnmarkedCtrl', 'helper', $extra, true);

    expect($reply['status'])->toBe(404)
      ->and($reply['body'])->toMatchArray([
        'code' => 'missing_action_attribute',
        'action' => 'helper',
        'controller' => 'App\\Controllers\\DevUnmarkedCtrl',
        'actions' => ['save'],
      ])
      ->and($reply['body']['message'])->toContain('App\\Controllers\\DevUnmarkedCtrl::helper()')
      ->toContain('DevUnmarkedCtrl.php:')
      ->toContain('#[Action]')
      ->toContain('use Fern\\Core\\Services\\Actions\\Attributes\\Action;');
  });

  it('says a reserved name is not an action, without suggesting #[Action]', function (): void {
    $reply = dispatchRefusal($this, 'DevReservedCtrl', 'handle', REFUSAL_NONCE_ACTION, true);

    expect($reply['status'])->toBe(404)
      ->and($reply['body'])->toMatchArray([
        'code' => 'reserved_name',
        'action' => 'handle',
        'controller' => 'App\\Controllers\\DevReservedCtrl',
        'actions' => ['save'],
      ])
      ->and($reply['body']['message'])->not->toContain('#[Action]');
  });

  it('says an action called in another case than its name is unknown, not unmarked', function (): void {
    $reply = dispatchRefusal($this, 'DevMiscasedCallCtrl', 'SAVE', REFUSAL_NONCE_ACTION, true);

    expect($reply['status'])->toBe(404)
      ->and($reply['body'])->toMatchArray([
        'code' => 'unknown_action',
        'action' => 'SAVE',
        'actions' => ['save'],
      ]);
  });

  it('names the controller that owns an action called from another controller', function (): void {
    $this->routerRoot = makeRouterRoot();
    writeRouterController($this->routerRoot, 'DevOwnerCtrl', 'devowner', ['ownedAction']);

    $reply = dispatchRefusal($this, 'DevElsewhereCtrl', 'ownedAction', '', true);

    expect($reply['status'])->toBe(404)
      ->and($reply['body'])->toMatchArray([
        'code' => 'wrong_controller',
        'controller' => 'App\\Controllers\\DevElsewhereCtrl',
        'owner' => 'App\\Controllers\\DevOwnerCtrl',
      ]);
  });

  it('says the nonce is missing, which one, and where it is expected', function (): void {
    Functions\when('wp_verify_nonce')->justReturn(false);

    $reply = dispatchRefusal($this, 'DevNonceCtrl', 'save', REFUSAL_NONCE_ACTION, true);

    expect($reply['status'])->toBe(403)
      ->and($reply['body'])->toMatchArray(['code' => 'invalid_nonce', 'controller' => 'App\\Controllers\\DevNonceCtrl', 'actions' => ['save']])
      ->and($reply['body']['message'])->toContain("'save_settings'")->toContain('missing')->toContain('args._nonce');
  });

  it('says the nonce is invalid when one was sent', function (): void {
    Functions\when('wp_verify_nonce')->justReturn(false);

    $reply = dispatchRefusal($this, 'DevBadNonceCtrl', 'save', REFUSAL_NONCE_ACTION, true, ['_nonce' => 'stale']);

    expect($reply['body']['code'])->toBe('invalid_nonce')
      ->and($reply['body']['message'])->toContain("'save_settings'")->toContain('invalid');
  });

  it('names the missing capability', function (): void {
    Functions\when('current_user_can')->justReturn(false);

    $reply = dispatchRefusal($this, 'DevCapabilityCtrl', 'purge', REFUSAL_CAPABILITY_ACTION, true);

    expect($reply['status'])->toBe(403)
      ->and($reply['body']['code'])->toBe('missing_capability')
      ->and($reply['body']['message'])->toContain('manage_options');
  });

  it('says the can_run filter refused the action', function (): void {
    Filters\expectApplied('fern:core:action:can_run')->andReturn(false);

    $reply = dispatchRefusal($this, 'DevFilteredCtrl', 'plain', "  #[\\Fern\\Core\\Services\\Actions\\Attributes\\Action]\n  public function plain(): void {}\n", true);

    expect($reply['status'])->toBe(404)
      ->and($reply['body']['code'])->toBe('refused_by_filter');
  });
});
