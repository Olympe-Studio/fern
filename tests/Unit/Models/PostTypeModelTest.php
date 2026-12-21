<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Models\PostTypeModel;

/**
 * Concrete fixture binding the abstract PostTypeModel to the built-in 'page'
 * post type so the static surface can be exercised.
 */
final class TestPageModel extends PostTypeModel {
  public static function getPostType(): string {
    return 'page';
  }
}

/**
 * Page model that records the arguments its finders pass to query().
 */
final class RecordingPageModel extends PostTypeModel {
  /** @var array<string, mixed> */
  public static array $lastArgs = [];

  public static ?WP_Query $lastQuery = null;

  public static function getPostType(): string {
    return 'page';
  }

  public static function query(array $args = []): WP_Query {
    self::$lastArgs = $args;

    return self::$lastQuery = parent::query($args);
  }
}

/**
 * Page model whose finders return at most 3 posts by default.
 */
final class SmallPageModel extends PostTypeModel {
  public const DEFAULT_LIMIT = 3;

  /** @var array<string, mixed> */
  public static array $lastArgs = [];

  public static function getPostType(): string {
    return 'page';
  }

  public static function query(array $args = []): WP_Query {
    self::$lastArgs = $args;

    return parent::query($args);
  }
}

/**
 * WP_Query that counts the calls to get_posts(), which runs the whole query again in WordPress.
 */
final class CountingQuery extends WP_Query {
  public static int $runs = 0;

  public function get_posts(): array {
    self::$runs++;

    return parent::get_posts();
  }
}

/**
 * Page model whose queries count how many times they run.
 */
final class CountingPageModel extends PostTypeModel {
  public static function getPostType(): string {
    return 'page';
  }

  public static function query(array $args = []): WP_Query {
    return new CountingQuery([...$args, 'post_type' => 'page']);
  }
}

beforeEach(function (): void {
  WP_Query::$mockPosts = [];
});

afterEach(function (): void {
  WP_Query::$mockPosts = [];
});

describe('getPostType', function (): void {
  it('returns the bound post type', function (): void {
    expect(TestPageModel::getPostType())->toBe('page');
  });
});

describe('query', function (): void {
  it('injects the post type into the query vars', function (): void {
    $query = TestPageModel::query(['posts_per_page' => 5]);

    expect($query)->toBeInstanceOf(WP_Query::class)
        ->and($query->query_vars)->toBe(['posts_per_page' => 5, 'post_type' => 'page']);
  });

  it('overrides a caller supplied post type with the bound one', function (): void {
    $query = TestPageModel::query(['post_type' => 'post']);

    expect($query->query_vars['post_type'])->toBe('page');
  });

  it('returns the mocked posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 1]), new WP_Post(['ID' => 2])];

    $query = TestPageModel::query();

    expect($query->posts)->toHaveCount(2)
        ->and($query->post_count)->toBe(2)
        ->and($query->found_posts)->toBe(2);
  });
});

describe('getById', function (): void {
  it('returns the WP_Post from get_post with default output and filter', function (): void {
    $post = new WP_Post(['ID' => 7]);

    Functions\expect('get_post')
        ->once()
        ->with(7, OBJECT, 'raw')
        ->andReturn($post);

    expect(TestPageModel::getById(7))->toBe($post);
  });

  it('passes through a custom output and filter', function (): void {
    Functions\expect('get_post')
        ->once()
        ->with(7, ARRAY_A, 'display')
        ->andReturn(['ID' => 7]);

    expect(TestPageModel::getById(7, ARRAY_A, 'display'))->toBe(['ID' => 7]);
  });

  it('returns null when the post is not found', function (): void {
    Functions\when('get_post')->justReturn(null);

    expect(TestPageModel::getById(999))->toBeNull();
  });
});

describe('create', function (): void {
  it('merges the post type ahead of the data and forwards to wp_insert_post', function (): void {
    Functions\expect('wp_insert_post')
        ->once()
        ->with(['post_type' => 'page', 'post_title' => 'Hello'], true)
        ->andReturn(42);

    expect(TestPageModel::create(['post_title' => 'Hello']))->toBe(42);
  });

  it('lets the data override the default post type', function (): void {
    Functions\expect('wp_insert_post')
        ->once()
        ->with(['post_type' => 'custom'], true)
        ->andReturn(1);

    TestPageModel::create(['post_type' => 'custom']);
  });

  it('returns the WP_Error from wp_insert_post', function (): void {
    $error = new WP_Error('db_error', 'insert failed');

    Functions\expect('wp_insert_post')->once()->andReturn($error);

    expect(TestPageModel::create([]))->toBe($error);
  });
});

describe('update', function (): void {
  it('forwards the id and post type with wp_error and fire_after_hooks enabled', function (): void {
    Functions\expect('wp_update_post')
        ->once()
        ->with(['ID' => 5, 'post_type' => 'page', 'post_title' => 'Edited'], true, true)
        ->andReturn(5);

    expect(TestPageModel::update(5, ['post_title' => 'Edited']))->toBe(5);
  });

  it('returns the WP_Error from wp_update_post', function (): void {
    $error = new WP_Error('update_failed', 'nope');

    Functions\expect('wp_update_post')->once()->andReturn($error);

    expect(TestPageModel::update(5, []))->toBe($error);
  });
});

describe('delete', function (): void {
  it('passes the force flag to wp_delete_post and returns the deleted post', function (): void {
    $post = new WP_Post(['ID' => 3]);

    Functions\expect('wp_delete_post')
        ->once()
        ->with(3, true)
        ->andReturn($post);

    expect(TestPageModel::delete(3, true))->toBe($post);
  });

  it('defaults force to false', function (): void {
    Functions\expect('wp_delete_post')
        ->once()
        ->with(3, false)
        ->andReturn(false);

    expect(TestPageModel::delete(3))->toBeFalse();
  });

  it('returns null when wp_delete_post returns null', function (): void {
    Functions\when('wp_delete_post')->justReturn(null);

    expect(TestPageModel::delete(3))->toBeNull();
  });
});

describe('exists', function (): void {
  it('is true when getById yields a WP_Post', function (): void {
    Functions\when('get_post')->justReturn(new WP_Post(['ID' => 1]));

    expect(TestPageModel::exists(1))->toBeTrue();
  });

  it('is false when getById yields null', function (): void {
    Functions\when('get_post')->justReturn(null);

    expect(TestPageModel::exists(1))->toBeFalse();
  });

  it('is false when getById yields an array', function (): void {
    Functions\when('get_post')->justReturn(['ID' => 1]);

    expect(TestPageModel::exists(1))->toBeFalse();
  });
});

describe('getStatusCounts', function (): void {
  it('returns a single status count cast to int', function (): void {
    Functions\expect('wp_count_posts')
        ->once()
        ->with('page')
        ->andReturn((object) ['publish' => '12', 'draft' => 3]);

    expect(TestPageModel::getStatusCounts('publish'))->toBe(12);
  });

  it('returns every status as an int map when status is any', function (): void {
    Functions\expect('wp_count_posts')
        ->once()
        ->with('page')
        ->andReturn((object) ['publish' => '12', 'draft' => '3', 'trash' => 0]);

    expect(TestPageModel::getStatusCounts())->toBe([
      'publish' => 12,
      'draft' => 3,
      'trash' => 0,
    ]);
  });

  it('defaults the requested status to any', function (): void {
    Functions\when('wp_count_posts')->justReturn((object) ['publish' => 1]);

    expect(TestPageModel::getStatusCounts())->toBe(['publish' => 1]);
  });
});

describe('get_posts backed finders', function (): void {
  beforeEach(function (): void {
    WP_Query::$mockPosts = [];
  });

  afterEach(function (): void {
    WP_Query::$mockPosts = [];
  });

  it('findByIds queries post__in ordered and filters to WP_Post instances', function (): void {
    $post = new WP_Post(['ID' => 7]);
    WP_Query::$mockPosts = [$post, 'not-a-post', new WP_Post(['ID' => 9])];

    $result = TestPageModel::findByIds([7, 9]);

    expect($result)->toHaveCount(2)
        ->and($result[0])->toBe($post);
  });

  it('latest returns the queried posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 1]), new WP_Post(['ID' => 2])];

    expect(TestPageModel::latest(2))->toHaveCount(2);
  });

  it('findByAuthor returns the queried posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 3])];

    expect(TestPageModel::findByAuthor(5))->toHaveCount(1);
  });

  it('findByDateRange returns the queried posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 4])];

    expect(TestPageModel::findByDateRange('2026-01-01', '2026-12-31'))->toHaveCount(1);
  });

  it('search returns the queried posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 5])];

    expect(TestPageModel::search('fern'))->toHaveCount(1);
  });

  it('findByStatus returns the queried posts', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 6])];

    expect(TestPageModel::findByStatus('draft'))->toHaveCount(1);
  });

  it('findByIds returns no post for an empty id list instead of every post', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 1])];

    expect(TestPageModel::findByIds([]))->toBe([]);
  });

});

describe('bounded finders', function (): void {
  it('returns at most 100 posts unless the caller asks for more', function (Closure $find): void {
    $find();

    expect(RecordingPageModel::$lastArgs['posts_per_page'] ?? null)->toBe(100);
  })->with([
    'findByStatus' => [fn () => RecordingPageModel::findByStatus('publish')],
    'findByDateRange' => [fn () => RecordingPageModel::findByDateRange('2026-01-01', '2026-12-31')],
    'search' => [fn () => RecordingPageModel::search('fern')],
    'findByAuthor' => [fn () => RecordingPageModel::findByAuthor(5)],
  ]);

  it('takes its default limit from the model', function (): void {
    SmallPageModel::findByStatus('publish');

    expect(SmallPageModel::$lastArgs['posts_per_page'])->toBe(3);
  });

  it('accepts WP_Query arguments that override its own', function (Closure $find): void {
    $find(['posts_per_page' => -1, 'orderby' => 'title']);

    expect(RecordingPageModel::$lastArgs['posts_per_page'])->toBe(-1)
      ->and(RecordingPageModel::$lastArgs['orderby'])->toBe('title');
  })->with([
    'findByIds' => [fn (array $args) => RecordingPageModel::findByIds([1, 2], $args)],
    'latest' => [fn (array $args) => RecordingPageModel::latest(10, $args)],
    'findByAuthor' => [fn (array $args) => RecordingPageModel::findByAuthor(5, null, $args)],
    'findByDateRange' => [fn (array $args) => RecordingPageModel::findByDateRange('2026-01-01', '2026-12-31', $args)],
    'search' => [fn (array $args) => RecordingPageModel::search('fern', $args)],
    'findByStatus' => [fn (array $args) => RecordingPageModel::findByStatus('draft', $args)],
  ]);

  it('keeps a limit the caller passes to findByAuthor', function (): void {
    RecordingPageModel::findByAuthor(5, 7);

    expect(RecordingPageModel::$lastArgs['posts_per_page'])->toBe(7)
      ->and(RecordingPageModel::$lastArgs['author'])->toBe(5);
  });

  it('does not count the matching rows nor put sticky posts first', function (Closure $find): void {
    $find();

    expect(RecordingPageModel::$lastArgs)->toMatchArray([
      'no_found_rows' => true,
      'ignore_sticky_posts' => true,
    ]);
  })->with([
    'findByIds' => [fn () => RecordingPageModel::findByIds([1, 2])],
    'latest' => [fn () => RecordingPageModel::latest()],
    'findByAuthor' => [fn () => RecordingPageModel::findByAuthor(5)],
    'findByDateRange' => [fn () => RecordingPageModel::findByDateRange('2026-01-01', '2026-12-31')],
    'search' => [fn () => RecordingPageModel::search('fern')],
    'findByStatus' => [fn () => RecordingPageModel::findByStatus('draft')],
  ]);

  it('returns the posts the query fetched without running it a second time', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 1]), new WP_Post(['ID' => 2])];
    CountingQuery::$runs = 0;

    $posts = CountingPageModel::latest(2);

    expect($posts)->toHaveCount(2)
      ->and(CountingQuery::$runs)->toBe(0);
  });

  it('asks findByIds for as many posts as ids, in their order', function (): void {
    RecordingPageModel::findByIds([4, 9, 2]);

    expect(RecordingPageModel::$lastArgs)->toMatchArray([
      'post__in' => [4, 9, 2],
      'posts_per_page' => 3,
      'orderby' => 'post__in',
    ]);
  });
});

describe('preloading', function (): void {
  it('does not load the terms of the posts a finder returns unless asked', function (): void {
    RecordingPageModel::latest(5);

    expect(RecordingPageModel::$lastQuery?->query_vars['update_post_term_cache'] ?? null)->toBeFalse();
  });

  it('loads the thumbnails, terms and authors of a list in a fixed number of calls, whatever its length', function (int $count): void {
    WP_Query::$mockPosts = array_map(fn (int $id): WP_Post => new WP_Post(['ID' => $id, 'post_author' => '1']), range(1, $count));
    Functions\expect('update_post_thumbnail_cache')->once()->with(Mockery::type(WP_Query::class));
    Functions\expect('update_post_author_caches')->once()->with(WP_Query::$mockPosts);

    foreach (['get_the_terms', 'wp_get_object_terms', 'get_post_thumbnail_id', 'get_post', 'get_userdata'] as $perPost) {
      Functions\expect($perPost)->never();
    }

    $posts = RecordingPageModel::latest($count, ['prime' => ['thumbnails', 'terms', 'authors']]);

    expect($posts)->toHaveCount($count)
      ->and(RecordingPageModel::$lastQuery?->query_vars)->toMatchArray(['update_post_term_cache' => true, 'no_found_rows' => true])
      ->and(RecordingPageModel::$lastQuery?->query_vars)->not->toHaveKey('prime');
  })->with([1, 12, 40]);

  it('preloads for a query built with query() too, for a paginated list', function (): void {
    WP_Query::$mockPosts = [new WP_Post(['ID' => 1])];
    Functions\expect('update_post_thumbnail_cache')->once();

    $query = TestPageModel::query(['paged' => 2, 'posts_per_page' => 12, 'prime' => ['thumbnails']]);

    expect($query->query_vars)->toBe(['paged' => 2, 'posts_per_page' => 12, 'post_type' => 'page']);
  });

  it('preloads nothing for a list of IDs', function (): void {
    WP_Query::$mockPosts = [1, 2];
    Functions\expect('update_post_thumbnail_cache')->never();
    Functions\expect('update_post_author_caches')->never();

    expect(TestPageModel::latest(2, ['fields' => 'ids', 'prime' => ['thumbnails', 'authors']]))->toBe([1, 2]);
  });

  it('refuses a preload it does not know', function (): void {
    expect(fn () => TestPageModel::latest(5, ['prime' => ['images']]))
      ->toThrow(InvalidArgumentException::class, 'Unknown prime "images": use thumbnails, terms or authors.');
  });
});

describe('ids', function (): void {
  it('returns the IDs of the matching posts, bounded and without a count query', function (): void {
    WP_Query::$mockPosts = [4, 9];

    expect(RecordingPageModel::ids(['author' => 5]))->toBe([4, 9])
      ->and(RecordingPageModel::$lastArgs)->toMatchArray([
        'author' => 5,
        'fields' => 'ids',
        'posts_per_page' => 100,
        'no_found_rows' => true,
      ]);
  });

  it('lets the caller raise the limit', function (): void {
    RecordingPageModel::ids(['posts_per_page' => -1]);

    expect(RecordingPageModel::$lastArgs['posts_per_page'])->toBe(-1);
  });
});
