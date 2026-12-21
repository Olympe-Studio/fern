<?php

declare(strict_types=1);

namespace Fern\Core\Services\Router;

use Fern\Core\Config;
use Fern\Core\Errors\ActionException;
use Fern\Core\Errors\ActionNotFoundException;
use Fern\Core\Errors\AttributeValidationException;
use Fern\Core\Errors\RouterException;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Actions\Attributes\Action;
use Fern\Core\Services\Actions\Attributes\CacheHandler;
use Fern\Core\Services\Controller\AttributesManager;
use Fern\Core\Services\Controller\Controller;
use Fern\Core\Services\Controller\ControllerResolver;
use Fern\Core\Services\HTTP\Reply;
use Fern\Core\Services\HTTP\Request;
use Fern\Core\Utils\Types;
use Fern\Core\Wordpress\Events;
use Fern\Core\Wordpress\Filters;
use ReflectionMethod;
use Throwable;
use WP_Query;

/**
 * @phpstan-type RouterConfig array{
 *     enable?: mixed,
 *     disable?: mixed
 * }
 */
class Router extends Singleton {
  /**
   * @var array<string>
   */
  private const RESERVED_ACTIONS = ['handle', 'init', 'configure'];

  /**
   * @var list<string> The types of route `core.routes.enable` turns on: all of them are off by default
   */
  private const ROUTE_TYPES = ['search', 'author_archive', 'tag_archive', 'category_archive', 'date_archive', 'feed'];

  /**
   */
  private Request $request;

  /**
   */
  private ControllerResolver $controllerResolver;

  /**
   */
  private AttributesManager $attributeManager;

  /**
   */
  public bool $didPass;

  /**
   * @phpstan-var RouterConfig
   */
  private array $config;

  /**
   * @var array<string, string|null> Controller resolution cache
   */
  private array $controllerCache = [];

  public function __construct() {
    parent::__construct();

    $this->request = Request::getInstance();
    $this->config = self::readConfig();
    $this->controllerResolver = ControllerResolver::getInstance();
    $this->attributeManager = AttributesManager::getInstance();
    $this->didPass = false;
  }

  /**
   * Get the config
   *
   * @return RouterConfig
   */
  public function getConfig(): array {
    return $this->config;
  }

  /**
   * The `core.routes` config.
   *
   * @return RouterConfig
   */
  private static function readConfig(): array {
    $config = Config::get('core.routes');

    /** @var RouterConfig */
    return is_array($config) ? $config : [];
  }

  /**
   * Whether the router left the current request to WordPress instead of answering it with a controller.
   */
  public static function passed(): bool {
    return Router::getInstance()->didPass;
  }

  /**
   * Boot the Router
   */
  public static function boot(): void {
    /**
     * Boot the controller resolver.
     */
    ControllerResolver::boot();
    $req = Request::getCurrent();

    Filters::on('template_include', static function (mixed $template): mixed {
      $router = Router::getInstance();
      $router->resolve();

      return $template;
    }, 10, 1);

    if ($req->isAction()) {
      AttributesManager::boot();

      Filters::on('admin_init', static function (): void {
        $router = Router::getInstance();
        $router->resolveAdminActions();
      }, 99, 1);
    }

    if ($req->isPost() && $req->isAction()) {
      Events::on('pre_get_posts', self::lightenMainQuery(...), 10, 1);
    }

    // Front pages only: the main query of an admin list is not a route, and an action keeps the query of its page.
    // An action is a POST: a GET that carries the action header is a page.
    if (!$req->isAdmin() && !($req->isPost() && $req->isAction())) {
      Filters::on('posts_pre_query', static function (mixed $posts, WP_Query $query): mixed {
        return $query->is_main_query() ? Router::getInstance()->skipTurnedOffRoute($posts, $query) : $posts;
      }, 10, 2);

      $config = self::readConfig();

      if (self::turnsOff($config, 'feed')) {
        remove_action('wp_head', 'feed_links', 2);
        remove_action('wp_head', 'feed_links_extra', 3);
      }

      if (Fern::isDev()) {
        self::warnAboutConfig($config);
      }
    }
  }

  /**
   * Warns, in development, about a `core.routes` config that does not do what it seems to: the `disable` key of
   * Fern 2, no longer read, with the `enable` list that replaces it, and the entries of `enable` that are not types
   * of route.
   *
   * @param RouterConfig $config
   */
  private static function warnAboutConfig(array $config): void {
    if (isset($config['disable'])) {
      $on = array_filter((array) $config['disable'], static fn (mixed $off): bool => $off === false);
      $enable = array_intersect(array_keys($on), self::ROUTE_TYPES);
      $list = implode(', ', array_map(static fn (int|string $type): string => "'{$type}'", $enable));
      Logger::warning("`core.routes.disable` is no longer read since Fern 3.0: every route `core.routes.enable` does not list answers 404. Replace it with 'routes' => ['enable' => [{$list}]] in the `core` config.");
    }

    $unknown = array_filter((array) ($config['enable'] ?? []), static fn (mixed $type): bool => !in_array($type, self::ROUTE_TYPES, true));

    if ($unknown !== []) {
      $names = implode(', ', array_map(static fn (mixed $type): string => '`' . (is_string($type) ? $type : json_encode($type)) . '`', $unknown));
      Logger::warning("`core.routes.enable` turns nothing on for {$names}: the types of route are " . implode(', ', self::ROUTE_TYPES) . '.');
    }
  }

  /**
   * Answers a route the config turns off (a search, an author, tag, category or date archive, a feed) before
   * WordPress queries its posts: the main query returns no post without SQL, and WordPress answers 404 as to an
   * unknown URL, with the 404 page instead of a feed.
   *
   * @param mixed    $posts The posts of the query, null to let WordPress query them
   * @param WP_Query $query The main query
   */
  private function skipTurnedOffRoute(mixed $posts, WP_Query $query): mixed {
    if (!$this->isTurnedOffRoute()) {
      return $posts;
    }

    // WordPress would cache the empty list under the key of the query it skips.
    $query->set('cache_results', false);
    $query->set_404();
    // A 404 keeps the feed flag, and WordPress renders a feed even then.
    $query->is_feed = false;
    $wp = $GLOBALS['wp'] ?? null;

    if ($wp instanceof \WP) {
      // A 404 status and an HTML page, instead of the headers of a feed and the query of its date.
      $wp->query_vars['error'] = '404';
    }

    return [];
  }

  /**
   * An action replies with its own data: its main query skips the row count (`found_posts` and
   * `max_num_pages` stay 0) and the priming of its posts' meta and terms, which load on first read.
   */
  private static function lightenMainQuery(WP_Query $query): void {
    if (!$query->is_main_query()) {
      return;
    }

    /**
     * Whether the main query of an action request skips its row count and its meta and term priming.
     * Return false when an action reads the pagination of the main query (`found_posts`, `max_num_pages`).
     *
     * @param bool     $light Default true.
     * @param WP_Query $query The main query.
     */
    if (!Types::getSafeBool(Filters::apply('fern:core:action:light_main_query', true, $query))) {
      return;
    }

    $query->set('no_found_rows', true);
    $query->set('update_post_meta_cache', false);
    $query->set('update_post_term_cache', false);
  }

  /**
   * Resolve the admin actions
   */
  public function resolveAdminActions(): void {
    if ($this->shouldStop()) {
      return;
    }

    // admin_init also fires for visitors on admin-ajax.php and admin-post.php: admin actions
    // are for logged-in users, and an action no admin controller owns is not found either.
    /** @var class-string<Controller>|null $controller */
    $controller = is_user_logged_in() ? $this->resolveController('admin') : null;

    if ($controller === null || !$this->canAccessAdminPage($controller)) {
      (new Reply(404, 'Not Found', 'text/plain'))->send();

      return;
    }

    $this->handleActionRequest($controller);
  }

  /**
   * Resolves the request and calls the appropriate controller.
   */
  public function resolve(): void {
    $req = $this->request;

    // Pass back to WP.
    if ($this->shouldStop()) {
      $this->didPass = true;
      return;
    }

    if ($this->should404()) {
      $this->handle404();

      return;
    }

    /** @var class-string<Controller>|null $controller */
    $controller = $this->resolveController();

    if ($controller !== null) {
      if ($req->isPost() && $req->isAction()) {
        $this->handleActionRequest($controller);
      } else {
        $this->handleGetRequest($controller);
      }
    } else {
      $this->didPass = true;
    }
  }

  /**
   * Handles a 404 error.
   */
  public function handle404(): void {
    $controller = $this->controllerResolver->get404Controller();

    if (is_null($controller)) {
      // Let WordPress handle the 404.
      return;
    }

    $instance = $controller::getInstance();
    $reply = is_object($instance) && method_exists($instance, 'handle')
      ? $instance->handle($this->request)
      : null;

    if ($reply instanceof Reply) {
      $reply->code(404);
      $reply->send();
    } else {
      throw new RouterException('Controller handle method must return a Reply object ready to be sent.');
    }
  }

  /**
   * Resolves the controller based on the request.
   *
   * @param string|null $viewType The view type to resolve.
   *
   * @return string|null The controller name or null if it doesn't exists.
   */
  public function resolveController(?string $viewType = null): ?string {
    $cacheKey = $viewType ?? 'view';

    // For admin requests, add the page to the cache key
    if ($viewType === 'admin') {
      $cacheKey .= '_' . Types::getSafeString($this->request->getUrlParam('page'));
    } else {
      $id = $this->request->getCurrentId();
      $type = $this->request->isTerm() ? $this->request->getTaxonomy() : $this->request->getPostType();
      $cacheKey .= '_' . $id . '_' . ($type ?? 'unknown');

      if ($this->request->isArchive()) {
        $cacheKey .= '_archive';
      }
    }

    if (isset($this->controllerCache[$cacheKey])) {
      return $this->controllerCache[$cacheKey];
    }

    $controller = $this->resolveControllerInternal($viewType);
    $this->controllerCache[$cacheKey] = $controller;

    return $controller;
  }

  /**
   * Checks the current user holds the capability the admin page of a controller requires.
   *
   * @param class-string<Controller> $controller
   */
  private function canAccessAdminPage(string $controller): bool {
    $instance = $controller::getInstance();
    $config = method_exists($instance, 'configure') ? $instance->configure() : [];
    $capability = is_array($config) ? ($config['capability'] ?? 'manage_options') : 'manage_options';

    return current_user_can(Types::getSafeString($capability));
  }

  /**
   * Internal implementation of resolveController without caching
   * 
   * @param string|null $viewType The view type to resolve.
   * 
   * @return string|null The controller name or null if it doesn't exists.
   */
  private function resolveControllerInternal(?string $viewType = null): ?string {
    if ($viewType === 'admin') {
      return $this->handleAdminController();
    }

    $id = $this->request->isTerm() ? -1 : $this->request->getCurrentId();

    if ($id !== -1) {
      /**
       * In the context of multilingual sites, the ID might be an alternate language and we don't want to hardcode everyone of them.
       * This filter allows to change the ID to the appropriate one for the current language before resolving the controller.
       *
       * @param int     $id  The ID to resolve.
       * @param Request $req The current Request
       *
       * @return int|null The resolved ID. When returning null, we will resolve the controller using its taxonomy or post_type instead.
       */
      $id = Filters::apply('fern:core:router:resolve_id', $id, $this->request);

      if (!is_numeric($id) || $id < 0) {
        if (!is_null($id)) {
          throw new RouterException('Invalid ID: ' . Types::getSafeString($id) . '. Must be an integer greater than or equal to 0 or null.');
        }
      }


      if (!is_null($id)) {
        $actualViewType = $viewType ?? 'view';
        /** @var class-string<Controller>|null $idController */
        $idController = $this->controllerResolver->resolve($actualViewType, (string) $id);

        if ($idController !== null) {
          return $idController;
        }
      }
    }

    $type = $this->request->isTerm() ? $this->request->getTaxonomy() : $this->request->getPostType();

    /**
     * If we are on an archive page, resolve the controller for the archive page using a page ID.
     */
    if ($this->request->isArchive()) {
      $controller = $this->resolveArchivePage($type, $viewType);

      if ($controller !== null) {
        return $controller;
      }
    }

    // If we are on a Page unhandled, it's going to fail.
    if ($type === null || $type === 'page' && $viewType !== 'admin') {
      /** @var class-string<Controller> $defaultController */
      $defaultController = $this->controllerResolver->getDefaultController();

      return $defaultController;
    }

    $actualViewType = $viewType ?? 'view';
    /** @var class-string<Controller>|null $typeController */
    $typeController = $this->controllerResolver->resolve($actualViewType, $type);

    if ($typeController !== null) {
      return $typeController;
    }

    // Unhandled post type, return the default controller.
    if ($viewType !== 'admin') {
      /** @var class-string<Controller> $defaultController */
      $defaultController = $this->controllerResolver->getDefaultController();

      return $defaultController;
    }

    // @codeCoverageIgnoreStart
    // Unreachable: the admin viewType returns from handleAdminController() above, and every non-admin viewType returns the default controller, so this trailing return is dead.
    return null;
    // @codeCoverageIgnoreEnd
  }

  /**
   * Resolve the controller for an archive page using a page ID.
   *
   * @param string|null $type     The type to resolve the archive page for
   * @param string|null $viewType The view type to resolve the archive page for
   *
   * @return string|null The controller name or null if it doesn't exists.
   */
  private function resolveArchivePage(?string $type, ?string $viewType): ?string {
    $pageId = $this->getArchivePageId($type);
    $actualViewType = $viewType ?? 'view';

    if ($pageId > 0) {
      /** @var class-string<Controller>|null $controller */
      $controller = $this->controllerResolver->resolve($actualViewType, (string) $pageId);
    } else {
      $handle = "archive_{$type}";
      /** @var class-string<Controller>|null $controller */
      $controller = $this->controllerResolver->resolve($actualViewType, $handle);
    }

    return $controller;
  }

  /**
   * Get the archive page ID
   *
   * @param string|null $type The type to get the archive page ID for
   *
   * @return int The archive page ID
   */
  private function getArchivePageId(?string $type): int {
    $id = -1;

    if (function_exists('wc_get_page_id')) {
      if (\is_shop()) {
        $id = \wc_get_page_id('shop');
      }

      if (\is_account_page()) {
        $id = \wc_get_page_id('myaccount');
      }

      if (\is_cart()) {
        $id = \wc_get_page_id('cart');
      }

      if (\is_checkout()) {
        $id = \wc_get_page_id('checkout');
      }
    }

    if (\is_home()) {
      $id = Types::getSafeInt(\get_option('page_for_posts'));
    }

    return Types::getSafeInt(Filters::apply('fern:core:router:get_archive_page_id', $id, $type));
  }

  /**
   * Handles the admin controller.
   *
   * @return string|null The controller name or null if it doesn't exists.
   */
  private function handleAdminController(): ?string {
    $page = $this->request->getUrlParam('page');

    // When the request comes from callAction (X-Fern-Action header) there is no
    // `page` query parameter.  In that case, try to infer the controller from
    // the action name by scanning every registered controller class for a
    // matching public method. If none is found, return null so that the router
    // can safely bail out instead of throwing a type error.
    if ($page === null || $page === '') {
      if ($this->request->isAction()) {
        $actionName = $this->request->getAction()->getName();

        if ($actionName !== null && $actionName !== '') {
          // Use the cached resolver to find controller with action
          $controllerClass = $this->controllerResolver->findControllerWithAction($actionName, 'admin');
          
          if ($controllerClass !== null) {
            return $controllerClass;
          }
          
          // In development, log missing action for debugging
          if (Fern::isDev()) {
            // Sanitize action name to prevent log injection
            $sanitizedAction = preg_replace('/[^a-zA-Z0-9_]/', '', $actionName);
            error_log("Fern: Action '{$sanitizedAction}' not found in controller registry. Consider regenerating the cache.");
          }
        }
      }

      // No controller could be determined.
      return null;
    }

    return $this->controllerResolver->resolve('admin', Types::getSafeString($page));
  }

  /**
   * Handles an action request: runs the action and sends its reply.
   *
   * @param class-string<Controller> $ctr The controller to handle the action
   */
  private function handleActionRequest(string $ctr): void {
    $this->dispatchAction($ctr, true)?->send();
  }

  /**
   * Runs an action of a controller for the current request and returns its reply, without sending it: the reply of
   * the action, or the refusal (400, 403, 404) or the error (500) the router answers instead. Null when the action
   * returns no Reply. `Fern\Core\Testing\FernTest::callAction()` calls it.
   *
   * @param class-string<Controller> $ctr The controller of the page the action is called from
   */
  public function runAction(string $ctr): ?Reply {
    return $this->dispatchAction($ctr, false);
  }

  /**
   * Runs an action of a controller, and returns the reply to send.
   *
   * @param class-string<Controller> $ctr  The controller to handle the action
   * @param bool                     $send Send the reply of the action here, so a reply that fails to send answers 500
   *
   * @return Reply|null The refusal or the error, the reply of the action when it is not sent here, or null
   */
  private function dispatchAction(string $ctr, bool $send): ?Reply {
    $action = $this->request->getAction();

    if ($action->isBadRequest()) {
      return new Reply(400, 'Bad Request', 'text/plain');
    }

    try {
      $name = $action->getName();

      if ($name === null || $name === '') {
        throw new ActionNotFoundException('Action name is required.');
      }

      $controller = $ctr::getInstance();

      if ($this->isReservedOrMagicMethod($name)) {
        throw new ActionNotFoundException("Action name '{$name}' is reserved (handle, init, configure, or a name starting with _): no action can have it.", reason: 'reserved_name');
      }

      // Check if action exists using the enhanced resolver first
      if (!$this->controllerResolver->hasAction($ctr, $name)) {
        throw new ActionNotFoundException("Action {$name} not found.");
      }

      $this->attributeManager->validateMethod($controller, $name, $this->request);

      $reflection = new ReflectionMethod($controller, $name);

      if (!$reflection->isPublic() || $reflection->isStatic()) {
        throw new ActionException("Action {$name} must be a public and non-static method.");
      }

      $canRun = Types::getSafeBool(Filters::apply('fern:core:action:can_run', true, $action, $controller));

      if (!$canRun) {
        throw new ActionNotFoundException("Action {$name} refused by the fern:core:action:can_run filter.", reason: 'refused_by_filter');
      }

      $reply = (new CacheHandler())->invoke($reflection, $controller, $this->request, $action);

      if ($reply instanceof Reply && $send) {
        $reply->send();

        return null;
      }

      return $reply instanceof Reply ? $reply : null;
    } catch (ActionNotFoundException $e) {
      // A client mistake, or a scanner probing action names: not a server error to log.
      return $this->refusal(404, $e->reason, $e->getMessage(), $ctr, $action->getName());
    } catch (AttributeValidationException $e) {
      Logger::warning('Action attribute validation failed', [
        'exception' => get_class($e),
        'message' => $e->getMessage(),
      ]);

      return $this->refusal(403, $e->reason, $e->getMessage(), $ctr, $action->getName());
    } catch (Throwable $e) {
      $errorId = $this->createErrorId('router_action');
      Logger::error('Router action execution failed', [
        'error_id' => $errorId,
        'controller' => $ctr,
        'action' => $action->getName(),
        'exception' => get_class($e),
        'message' => $e->getMessage(),
        'file' => $e->getFile(),
        'line' => $e->getLine(),
      ]);

      return new Reply(500, "Internal Server Error. Reference: {$errorId}", 'text/plain');
    }
  }

  /**
   * The answer to an action that does not run: 404 when it cannot run on this controller, 403 when an attribute
   * refuses it. In development the JSON body says why; in production the body is the bare status text.
   *
   * @param int         $status  404 or 403
   * @param string      $reason  The refusal code
   * @param string      $message What failed
   * @param string      $ctr     The resolved controller
   * @param string|null $name    The action name
   */
  private function refusal(int $status, string $reason, string $message, string $ctr, ?string $name): Reply {
    return Fern::isDev()
      ? new Reply($status, $this->refusalDetails($reason, $message, $ctr, $name))
      : new Reply($status, $status === 403 ? 'Forbidden' : 'Not Found', 'text/plain');
  }

  /**
   * Why an action does not run, for the development reply: the reason code, the message,
   * the resolved controller and its actions, and the controller that owns the action when it is another one,
   * or why a public method of the controller with that name is not an action.
   *
   * @return array<string, mixed>
   */
  private function refusalDetails(string $reason, string $message, string $ctr, ?string $name): array {
    $body = [
      'code' => $reason,
      'message' => $message,
      'action' => $name,
      'controller' => $ctr,
      'actions' => $this->controllerResolver->getControllerActions($ctr),
    ];
    $unmarked = $reason === 'unknown_action' && $name !== null && $name !== '' ? $this->missingActionAttribute($ctr, $name) : null;

    if ($unmarked !== null) {
      $body['code'] = 'missing_action_attribute';
      $body['message'] = $unmarked;

      return $body;
    }

    $owner = $reason === 'unknown_action' && $name !== null && $name !== ''
      ? $this->controllerResolver->findControllerWithAction($name)
      : null;

    if ($owner !== null && $owner !== $ctr) {
      $body['code'] = 'wrong_controller';
      $body['message'] = "Action {$name} belongs to {$owner}, not to {$ctr}, the controller of this page: call it from a page {$owner} renders.";
      $body['owner'] = $owner;
    }

    return $body;
  }

  /**
   * Why a public method of the controller is not an action, for the development reply: it has no #[Action] (an
   * #[Action] that names another class stops the development scan before). Null when the controller has no public
   * instance method of that name.
   *
   * @param string $ctr  The resolved controller
   * @param string $name The action name
   */
  private function missingActionAttribute(string $ctr, string $name): ?string {
    if (!method_exists($ctr, $name)) {
      return null;
    }

    $method = new ReflectionMethod($ctr, $name);

    // PHP finds a method whatever the case of its name, the actions are called by their exact name.
    if ($method->getName() !== $name || !$method->isPublic() || $method->isStatic()) {
      return null;
    }

    return "{$ctr}::{$name}() ({$method->getFileName()}:{$method->getStartLine()}) is public but has no #[Action]: only the methods marked #[Action] can be called from the browser. Add #[Action] above it, with use " . Action::class . ';';
  }

  /**
   * Checks if a method name is reserved or a magic method.
   *
   * @param string $methodName The method name to check
   */
  private function isReservedOrMagicMethod(string $methodName): bool {
    return in_array($methodName, self::RESERVED_ACTIONS, true) || str_starts_with($methodName, '_');
  }

  /**
   * Create a stable correlation ID to connect client errors to server logs.
   */
  private function createErrorId(string $prefix): string {
    if (function_exists('wp_generate_uuid4')) {
      return $prefix . '_' . wp_generate_uuid4();
    }

    return $prefix . '_' . uniqid('', true);
  }

  /**
   * Handles a GET request.
   *
   * @param string $controller The controller to handle the request
   */
  private function handleGetRequest(string $controller): void {
    $instance = $controller::getInstance();
    $reply = is_object($instance) && method_exists($instance, 'handle')
      ? $instance->handle($this->request)
      : null;

    if ($reply instanceof Reply) {
      $reply->send();
    }

    $req = $this->request;

    if ($req->is404()) {
      $this->handle404();
    } else {
      throw new RouterException('Controller handle method must return a Reply object ready to be sent.');
    }
  }

  /**
   * Checks if the request should stop the router from resolving (optimized order).
   */
  private function shouldStop(): bool {
    $request = $this->request;

    // Reorder conditions from most common to least common for faster evaluation
    // REST API calls are most frequent, followed by AJAX, then CRON, etc.
    if ($request->isREST()) {
      return true;
    }
    
    if ($request->isAjax() && !$request->isAction()) {
      return true;
    }

    if ($request->isCRON()) {
      return true;
    }

    if ($request->isCLI()) {
      return true;
    }

    // Less common conditions
    return $request->isXMLRPC()
      || $request->isAutoSave()
      || $request->isSitemap()
      || (is_null(\get_queried_object()) && !$request->isAction() && !$this->should404());
  }

  /**
   * Checks if the request should return a 404 error.
   */
  private function should404(): bool {
    // An action is a POST: a GET that carries the action header is a page.
    if ($this->request->isPost() && $this->request->isAction()) {
      return false;
    }

    return $this->request->is404()
      // Always return 404 for attachments as it should never create pages beside the media URL.
      || $this->request->isAttachment()
      || $this->isTurnedOffRoute();
  }

  /**
   * Whether the request is a route the config turns off: a search, an author, tag, category or date archive, or a
   * feed. Each one is off unless `core.routes.enable` lists it. Reads the main query.
   */
  private function isTurnedOffRoute(): bool {
    $req = $this->request;
    $config = $this->config;

    return (self::turnsOff($config, 'author_archive') && $req->isAuthor())
      || (self::turnsOff($config, 'tag_archive') && $req->isTag())
      || (self::turnsOff($config, 'category_archive') && $req->isCategory())
      || (self::turnsOff($config, 'date_archive') && $req->isDate())
      || (self::turnsOff($config, 'feed') && $req->isFeed())
      || (self::turnsOff($config, 'search') && $req->isSearch());
  }

  /**
   * Whether the config turns off a type of route: `core.routes.enable` does not list it.
   *
   * @param RouterConfig                                                                     $config
   * @param 'author_archive'|'tag_archive'|'category_archive'|'date_archive'|'feed'|'search' $type
   */
  private static function turnsOff(array $config, string $type): bool {
    return !in_array($type, (array) ($config['enable'] ?? []), true);
  }
}
