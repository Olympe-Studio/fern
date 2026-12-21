<?php

declare(strict_types=1);

namespace Fern\Core\Models;

use Fern\Core\Utils\Types;
use InvalidArgumentException;
use WP_Error;
use WP_Post;
use WP_Query;

/**
 * A class that provides more readable methods for working with post types & posts.
 */
abstract class PostTypeModel {
  /**
   * Most posts a finder returns when neither it nor its caller sets `posts_per_page`. Redeclare it in a model to change it.
   */
  public const DEFAULT_LIMIT = 100;

  /**
   * Get the post type.
   */
  abstract public static function getPostType(): string;

  /**
   * What `prime` can preload for all the posts of a query at once.
   */
  private const PRIMES = ['thumbnails', 'terms', 'authors'];

  /**
   * Query the posts: a WP_Query on the model's post type, with WordPress' defaults (`posts_per_page` from the reading
   * settings, a count of the matching rows for pagination).
   *
   * @param array<string, mixed> $args WP_Query arguments, plus `prime`: what to preload for all the posts at once
   *                                   (`thumbnails`, `terms`, `authors`), so that reading them post by post runs no query
   *
   * @throws InvalidArgumentException If `prime` names something else
   */
  public static function query(array $args = []): WP_Query {
    $prime = self::primes($args['prime'] ?? []);
    unset($args['prime']);

    if (in_array('terms', $prime, true)) {
      $args['update_post_term_cache'] = true;
    }

    $query = new WP_Query([...$args, 'post_type' => static::getPostType()]);
    $posts = array_values(array_filter($query->posts, fn($post) => $post instanceof WP_Post));

    // A list of IDs (`fields`) has nothing to preload.
    if ($posts !== []) {
      if (in_array('thumbnails', $prime, true)) {
        update_post_thumbnail_cache($query);
      }

      if (in_array('authors', $prime, true)) {
        update_post_author_caches($posts);
      }
    }

    return $query;
  }

  /**
   * Get a post by its ID.
   *
   * @param 'OBJECT'|'ARRAY_A'|'ARRAY_N' $output Output type (OBJECT, ARRAY_A, or ARRAY_N)
   * @param 'db'|'display'|'edit'|'raw'  $filter Filter type (raw, sanitize, or translate)
   *
   * @return array<int|string, mixed>|WP_Post|null
   */
  public static function getById(int $id, string $output = OBJECT, string $filter = 'raw'): WP_Post|array|null {
    return get_post($id, $output, $filter);
  }

  /**
   * Create a new post.
   *
   * @param array{
   *     post_title?: string,
   *     post_content?: string,
   *     post_status?: string,
   *     post_author?: int,
   *     post_excerpt?: string,
   *     post_date?: string,
   *     post_date_gmt?: string,
   *     post_modified?: string,
   *     post_modified_gmt?: string,
   *     post_parent?: int,
   *     menu_order?: int,
   *     post_password?: string,
   *     comment_status?: string,
   *     ping_status?: string,
   *     post_name?: string,
   *     meta_input?: array<string, mixed>
   * } $data Post data
   *
   * @throws InvalidArgumentException If required fields are missing
   *
   * @return int|WP_Error The post ID on success. The value 0 or WP_Error on failure.
   */
  public static function create(array $data): int|WP_Error {
    return wp_insert_post([
      'post_type' => static::getPostType(),
      ...$data,
    ], true);
  }

  /**
   * Update a post.
   *
   * @param int $id Post ID
   * @param array{
   *     post_title?: string,
   *     post_content?: string,
   *     post_status?: string,
   *     post_author?: int,
   *     post_excerpt?: string,
   *     post_date?: string,
   *     post_date_gmt?: string,
   *     post_parent?: int,
   *     menu_order?: int,
   *     post_password?: string,
   *     comment_status?: string,
   *     ping_status?: string,
   *     post_name?: string,
   *     meta_input?: array<string, mixed>
   * } $data Update data
   *
   * @return int|WP_Error Post ID or error
   */
  public static function update(int $id, array $data): int|WP_Error {
    return wp_update_post([
      'ID' => $id,
      'post_type' => static::getPostType(),
      ...$data,
    ], true, true);
  }

  /**
   * Delete a post.
   *
   * @param int  $id    Post ID
   * @param bool $force Whether to bypass trash
   */
  public static function delete(int $id, bool $force = false): WP_Post|false|null {
    return wp_delete_post($id, $force);
  }

  /**
   * Get multiple posts by IDs, in the order of the IDs.
   *
   * @param array<int>           $ids  Array of post IDs
   * @param array<string, mixed> $args Extra WP_Query arguments, which override the finder's
   *
   * @return array<int, WP_Post>
   */
  public static function findByIds(array $ids, array $args = []): array {
    if ($ids === []) {
      return [];
    }

    $posts = self::find([
      'post__in' => $ids,
      'posts_per_page' => count($ids),
      'orderby' => 'post__in',
    ], $args);

    return array_values(array_filter($posts, fn($post) => $post instanceof WP_Post));
  }

  /**
   * Check if a post exists.
   *
   * @param int $id Post ID
   */
  public static function exists(int $id): bool {
    return static::getById($id) instanceof WP_Post;
  }

  /**
   * Get the latest posts.
   *
   * @param int                  $limit Number of posts to return
   * @param array<string, mixed> $args  Extra WP_Query arguments, which override the finder's
   *
   * @return array<int|WP_Post>
   */
  public static function latest(int $limit = 10, array $args = []): array {
    return self::find([
      'posts_per_page' => $limit,
      'orderby' => 'date',
      'order' => 'DESC',
    ], $args);
  }

  /**
   * Get posts by author.
   *
   * @param int                  $authorId The author ID
   * @param int|null             $limit    Number of posts to return (-1 for all), null for DEFAULT_LIMIT
   * @param array<string, mixed> $args     Extra WP_Query arguments, which override the finder's
   *
   * @return array<int|WP_Post>
   */
  public static function findByAuthor(int $authorId, ?int $limit = null, array $args = []): array {
    return self::find([
      'author' => $authorId,
      'posts_per_page' => $limit ?? static::DEFAULT_LIMIT,
    ], $args);
  }

  /**
   * Get posts by date range.
   *
   * @param string               $after  Date string (Y-m-d)
   * @param string               $before Date string (Y-m-d)
   * @param array<string, mixed> $args   Extra WP_Query arguments, which override the finder's
   *
   * @return array<int|WP_Post>
   */
  public static function findByDateRange(string $after, string $before, array $args = []): array {
    return self::find([
      'date_query' => [
        [
          'after' => $after,
          'before' => $before,
          'inclusive' => true,
        ],
      ],
    ], $args);
  }

  /**
   * Search posts.
   *
   * @param string               $search    Search term
   * @param array<string, mixed> $extraArgs Extra WP_Query arguments, which override the finder's
   *
   * @return array<int|WP_Post>
   */
  public static function search(string $search, array $extraArgs = []): array {
    return self::find(['s' => $search], $extraArgs);
  }

  /**
   * Get posts by their status.
   *
   * @param string               $status Post status (publish, draft, private, etc.)
   * @param array<string, mixed> $args   Extra WP_Query arguments, which override the finder's
   *
   * @return array<int|WP_Post>
   */
  public static function findByStatus(string $status, array $args = []): array {
    return self::find(['post_status' => $status], $args);
  }

  /**
   * Get the IDs of the posts matching WP_Query arguments, without loading the posts: at most DEFAULT_LIMIT unless the
   * arguments set `posts_per_page`.
   *
   * @param array<string, mixed> $args WP_Query arguments
   *
   * @return array<int, int>
   */
  public static function ids(array $args = []): array {
    $ids = self::find([], [...$args, 'fields' => 'ids']);

    return array_values(array_filter($ids, 'is_int'));
  }

  /**
   * Get post counts by status.
   *
   * @param string $status Post status (any, publish, draft, private, etc.)
   *
   * @return array<string, int>|int
   */
  public static function getStatusCounts(string $status = 'any'): array|int {
    $counts = wp_count_posts(static::getPostType());

    if ($status !== 'any') {
      return Types::getSafeInt($counts->{$status});
    }

    $result = [];

    foreach ((array) $counts as $key => $value) {
      $result[(string) $key] = Types::getSafeInt($value);
    }

    return $result;
  }

  /**
   * Run a finder's query: at most DEFAULT_LIMIT posts unless the finder or the caller sets `posts_per_page`, no count
   * of the matching rows (a finder returns no pagination), sticky posts in their place, terms loaded only when `prime`
   * asks for them.
   *
   * @param array<string, mixed> $finderArgs The finder's WP_Query arguments
   * @param array<string, mixed> $args       The caller's, which override them
   *
   * @return array<int|WP_Post>
   */
  private static function find(array $finderArgs, array $args): array {
    // `posts`, not get_posts(): WP_Query already ran in its constructor, get_posts() would run it again.
    return static::query([
      'posts_per_page' => static::DEFAULT_LIMIT,
      'no_found_rows' => true,
      'ignore_sticky_posts' => true,
      'update_post_term_cache' => false,
      ...$finderArgs,
      ...$args,
    ])->posts;
  }

  /**
   * @return list<string> The preloads `prime` asks for
   *
   * @throws InvalidArgumentException If it names something else
   */
  private static function primes(mixed $prime): array {
    $names = [];

    foreach ((array) $prime as $name) {
      if (!is_string($name) || !in_array($name, self::PRIMES, true)) {
        throw new InvalidArgumentException(sprintf(
          'Unknown prime "%s": use thumbnails, terms or authors.',
          is_scalar($name) ? (string) $name : get_debug_type($name),
        ));
      }

      $names[] = $name;
    }

    return $names;
  }
}
