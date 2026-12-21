<?php

declare(strict_types=1);

namespace Fern\Core\Models;

use Fern\Core\Utils\Types;
use InvalidArgumentException;
use WP_Error;
use WP_Term;
use WP_Term_Query;

/**
 * A trait that provides more readable methods for working with taxonomies & terms.
 */
abstract class TaxonomyModel {
  /**
   * Most terms query() returns when the caller does not set `number`. Redeclare it in a model to change it.
   */
  public const DEFAULT_LIMIT = 100;

  /**
   * Get the taxonomy name.
   */
  abstract public static function getTaxonomy(): string;

  /**
   * Query the terms: at most DEFAULT_LIMIT unless the arguments set `number` (0 for all).
   *
   * @param array<string, mixed> $args WP_Term_Query arguments
   */
  public static function query(array $args = []): WP_Term_Query {
    /** @var array{taxonomy: string} $queryArgs */
    $queryArgs = [
      'taxonomy' => static::getTaxonomy(),
      'number' => static::DEFAULT_LIMIT,
      ...$args,
    ];

    return new WP_Term_Query($queryArgs);
  }

  /**
   * Get a term by its ID.
   *
   * @param int                          $id     The term ID
   * @param 'OBJECT'|'ARRAY_A'|'ARRAY_N' $output Output type (OBJECT, ARRAY_A, or ARRAY_N)
   * @param 'raw'|'sanitize'|'translate' $filter Filter type (raw, sanitize, or translate)
   *
   * @return WP_Term|array<int<0, max>|string, int|string>|WP_Error|null
   */
  public static function getById(int $id, string $output = OBJECT, string $filter = 'raw'): mixed {
    return get_term($id, static::getTaxonomy(), $output, $filter);
  }

  /**
   * Get a single term by slug.
   *
   * @param string                       $slug   Term slug
   * @param 'OBJECT'|'ARRAY_A'|'ARRAY_N' $output Output type (OBJECT, ARRAY_A, or ARRAY_N)
   * @param 'raw'|'sanitize'|'translate' $filter Filter type (raw, sanitize, or translate)
   *
   * @return array<int<0, max>|string, int|string>|WP_Error|WP_Term|false
   */
  public static function findBySlug(string $slug, string $output = OBJECT, string $filter = 'raw'): mixed {
    return get_term_by('slug', $slug, static::getTaxonomy(), $output, $filter);
  }

  /**
   * Get terms for a specific post.
   *
   * @param int $postId Post ID
   *
   * @return WP_Term[]|false|WP_Error
   */
  public static function getForPost(int $postId): mixed {
    return get_the_terms($postId, static::getTaxonomy());
  }

  /**
   * Get the terms of several posts, loaded at once instead of one query per post.
   *
   * @param array<int> $postIds Post IDs
   *
   * @return array<int, array<int, WP_Term>> The terms of each post, by post ID; [] for a post without terms
   */
  public static function getForPosts(array $postIds): array {
    $postIds = array_values(array_unique($postIds));

    if ($postIds === []) {
      return [];
    }

    // get_the_terms() reads the post, then its terms: load both for every post in one query each.
    _prime_post_caches($postIds, false, false);
    $taxonomy = get_taxonomy(static::getTaxonomy());

    if ($taxonomy !== false) {
      update_object_term_cache($postIds, $taxonomy->object_type);
    }

    $terms = [];

    foreach ($postIds as $postId) {
      $postTerms = static::getForPost($postId);
      $terms[$postId] = is_array($postTerms) ? array_values($postTerms) : [];
    }

    return $terms;
  }

  /**
   * Create a new term.
   *
   * @param string               $name Term name
   * @param array<string, mixed> $args Additional arguments
   */
  public static function create(string $name, array $args = []): mixed {
    /** @var array{alias_of?: string, description?: string, parent?: int, slug?: string} $args */
    return wp_insert_term($name, static::getTaxonomy(), $args);
  }

  /**
   * Update a term.
   *
   * @param int                  $id   Term ID
   * @param array<string, mixed> $args Update arguments
   *
   * @return WP_Error|array<int|string, mixed>
   */
  public static function update(int $id, array $args): mixed {
    /** @var array{alias_of?: string, description?: string, parent?: int, slug?: string} $args */
    return wp_update_term($id, static::getTaxonomy(), $args);
  }

  /**
   * Delete a term.
   *
   * @param int $id Term ID
   *
   * @return bool|int|WP_Error True on success, false if term does not exist. Zero on attempted deletion of default Category. WP_Error if the taxonomy does not exist.
   */
  public static function delete(int $id): mixed {
    return wp_delete_term($id, static::getTaxonomy());
  }

  /**
   * Attach terms to a post.
   *
   * @param int   $postId  Post ID
   * @param int[] $termIds Term IDs
   */
  public static function attachToPost(int $postId, array $termIds, bool $append = false): mixed {
    return wp_set_object_terms($postId, $termIds, static::getTaxonomy(), $append);
  }

  /**
   * Detach all terms from a post.
   *
   * @param int $postId Post ID
   */
  public static function detachFromPost(int $postId): mixed {
    return wp_set_object_terms($postId, [], static::getTaxonomy(), false);
  }

  /**
   * Get the term ancestors, from its parent to the root, in two queries at most whatever the depth.
   *
   * @param int $termId Term ID
   *
   * @return array<int, WP_Term>
   *
   * @throws InvalidArgumentException If term ID is invalid or term not found
   */
  public static function getAncestors(int $termId): array {
    $term = static::getById($termId);

    if (!$term instanceof WP_Term) {
      throw new InvalidArgumentException('Term not found');
    }

    $ancestors = [];
    $seen = [$term->term_id];
    $primed = false;

    while ($term->parent !== 0 && !in_array($term->parent, $seen, true)) {
      $parent = static::getById($term->parent);

      if (!$parent instanceof WP_Term) {
        break;
      }

      $ancestors[] = $parent;
      $seen[] = $parent->term_id;
      $term = $parent;

      // Deeper than one level: load the rest of the chain at once instead of one query per level.
      if (!$primed && $term->parent !== 0) {
        _prime_term_caches(self::ancestorIds($term));
        $primed = true;
      }
    }

    return $ancestors;
  }

  /**
   * Check if a term exists.
   *
   * @param string $termName Term name
   */
  public static function exists(string $termName): bool {
    return term_exists($termName, static::getTaxonomy()) !== null;
  }

  /**
   * Get term counts.
   *
   * @return array{
   *    total: int,
   *    with_posts: int
   * }
   */
  public static function getCounts(): array {
    $total = wp_count_terms(['taxonomy' => static::getTaxonomy()]);
    $totalCount = $total instanceof WP_Error ? 0 : (int) $total;

    $withPosts = wp_count_terms([
      'taxonomy' => static::getTaxonomy(),
      'hide_empty' => true,
    ]);
    $withPostsCount = $withPosts instanceof WP_Error ? 0 : (int) $withPosts;

    return [
      'total' => $totalCount,
      'with_posts' => $withPostsCount,
    ];
  }

  /**
   * The IDs of a term's ancestors, from WordPress' map of the taxonomy's parents (an option, built once), without
   * loading any term.
   *
   * @return array<int, int>
   */
  private static function ancestorIds(WP_Term $term): array {
    $parents = [];

    foreach (_get_term_hierarchy(static::getTaxonomy()) as $parentId => $childIds) {
      foreach ((array) $childIds as $childId) {
        $parents[Types::getSafeInt($childId)] = (int) $parentId;
      }
    }

    $ids = [];

    for ($id = $term->parent; $id !== 0 && $id !== $term->term_id && !in_array($id, $ids, true); $id = $parents[$id] ?? 0) {
      $ids[] = $id;
    }

    return $ids;
  }
}
