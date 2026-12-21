<?php declare(strict_types=1);

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Factory\Singleton;
use Fern\Core\Fern;
use Fern\Core\Logger\Logger;
use Fern\Core\Services\Gutenberg\Blocks;
use Fern\Core\Services\Views\Engines\Remote;
use Fern\Core\Services\Views\RenderingEngine;
use Fern\Core\Services\Views\Views;
use Tests\Fixtures\FakeWpCacheStorage;
use WpOrg\Requests\Requests;
use WpOrg\Requests\Response;

/**
 * Stream wrapper whose files "exist" (url_stat succeeds) but cannot be opened,
 * so file_get_contents returns false. Used to drive the read-failure branches
 * and to count the attempts to open a file.
 */
if (!class_exists('FernFailingStreamWrapper')) {
  class FernFailingStreamWrapper {
    /** @var resource|null */
    public $context;

    /** @var int How many times a file was opened */
    public static int $opens = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
      self::$opens++;

      return false;
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array {
      return [
        'dev' => 0, 'ino' => 0, 'mode' => 0100644, 'nlink' => 0, 'uid' => 0,
        'gid' => 0, 'rdev' => 0, 'size' => 0, 'atime' => 0, 'mtime' => 0,
        'ctime' => 0, 'blksize' => -1, 'blocks' => -1,
      ];
    }
  }
}

/**
 * Stream wrapper serving one build manifest, $content modified at $mtime, and counting the times it is opened.
 */
if (!class_exists('FernManifestStreamWrapper')) {
  class FernManifestStreamWrapper {
    /** @var resource|null */
    public $context;

    public static string $content = '';

    public static int $mtime = 1_700_000_000;

    /** @var int How many times the manifest was opened */
    public static int $opens = 0;

    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
      self::$opens++;
      $this->position = 0;

      return true;
    }

    public function stream_read(int $count): string {
      $chunk = substr(self::$content, $this->position, $count);
      $this->position += strlen($chunk);

      return $chunk;
    }

    public function stream_eof(): bool {
      return $this->position >= strlen(self::$content);
    }

    /**
     * @return array<string, int>
     */
    public function stream_stat(): array {
      return $this->url_stat('', 0);
    }

    /**
     * @return array<string, int>
     */
    public function url_stat(string $path, int $flags): array {
      return [
        'dev' => 0, 'ino' => 0, 'mode' => 0100644, 'nlink' => 0, 'uid' => 0,
        'gid' => 0, 'rdev' => 0, 'size' => strlen(self::$content), 'atime' => self::$mtime, 'mtime' => self::$mtime,
        'ctime' => self::$mtime, 'blksize' => -1, 'blocks' => -1,
      ];
    }
  }
}

/**
 * Resets the cached Fern dev flag between tests.
 */
function blocksResetFernDev(): void {
  $prop = new ReflectionProperty(Fern::class, 'isDev');
  $prop->setValue(null, null);
}

/**
 */
function blocksSetFernDev(mixed $value): void {
  $prop = new ReflectionProperty(Fern::class, 'isDev');
  $prop->setValue(null, $value);
}

/**
 * Writes a build manifest in the throwaway root and points the manifest_path filter at it.
 *
 * @param array<string, mixed> $manifest
 */
function useBlocksManifest(array $manifest): string {
  $file = Fern::getRoot() . '/assets-manifest.json';
  file_put_contents($file, json_encode($manifest, JSON_PRESERVE_ZERO_FRACTION));
  Filters\expectApplied('fern:gutenberg:manifest_path')->andReturn($file);

  return $file;
}

/**
 * Starts a new request: forgets the singletons, keeps the root and its cache folder.
 */
function blocksNextRequest(): Blocks {
  $config = Config::all();
  Singleton::flushInstances();
  Config::getInstance()->setConfig($config);

  return Blocks::getInstance();
}

beforeEach(function (): void {
  Functions\when('untrailingslashit')->alias(fn (string $v): string => rtrim($v, '/'));
  Functions\when('trailingslashit')->alias(fn (string $v): string => rtrim($v, '/') . '/');
  $this->blocksRoot = sys_get_temp_dir() . '/fern-blocks-' . uniqid('', true);
  mkdir($this->blocksRoot . '/cache', 0777, true);
  Config::getInstance()->setConfig(['root' => $this->blocksRoot, 'core' => ['cache_dir' => $this->blocksRoot . '/cache']]);
  FakeWpCacheStorage::install(false);
  blocksResetFernDev();
});

afterEach(function (): void {
  blocksResetFernDev();
  exec('rm -rf ' . escapeshellarg($this->blocksRoot));
});

describe('boot', function (): void {
  it('wires categories, font library, init registration, render filters and context', function (): void {
    Filters\expectAdded('block_categories_all')->once();
    Filters\expectAdded('block_editor_settings_all')->once();
    Actions\expectAdded('init')->once();
    Filters\expectAdded('render_block')->twice();
    Filters\expectAdded('fern:core:views:ctx')->once();

    Blocks::boot();
  });
});

describe('editor utilities', function (): void {
  it('disables the font library setting', function (): void {
    $settings = Blocks::getInstance()->disableFontLibrary(['existing' => 1]);

    expect($settings)->toBe(['existing' => 1, 'fontLibraryEnabled' => false]);
  });

  it('passes categories through the block_categories filter', function (): void {
    $existing = [['slug' => 'common', 'title' => 'Common']];

    Filters\expectApplied('fern:gutenberg:block_categories')
        ->once()
        ->andReturn([['slug' => 'fern', 'title' => 'Fern']]);

    expect(Blocks::getInstance()->addBlockCategories($existing))
        ->toBe([['slug' => 'fern', 'title' => 'Fern']]);
  });

  it('falls back to the existing categories when the filter returns a non-array', function (): void {
    $existing = [['slug' => 'common', 'title' => 'Common']];

    Filters\expectApplied('fern:gutenberg:block_categories')->once()->andReturn('nope');

    expect(Blocks::getInstance()->addBlockCategories($existing))->toBe($existing);
  });
});

describe('block data store', function (): void {
  it('registers and merges block data', function (): void {
    $blocks = Blocks::getInstance();
    $blocks->registerBlockData('Hero', ['title' => 'A']);
    $blocks->registerBlockData('Hero', ['subtitle' => 'B']);

    expect($blocks->getBlockData('Hero'))->toBe(['title' => 'A', 'subtitle' => 'B']);
  });

  it('returns an empty array for an unknown block', function (): void {
    expect(Blocks::getInstance()->getBlockData('Missing'))->toBe([]);
  });

  it('preRenderBlock registers then returns the stored data', function (): void {
    expect(Blocks::preRenderBlock('Card', ['x' => 1]))->toBe(['x' => 1]);
  });
});

describe('asset collection', function (): void {
  it('queues a block once, lower-cased', function (): void {
    $blocks = Blocks::getInstance();
    $blocks->queueBlock('Hero');
    $blocks->queueBlock('hero');

    $reflection = new ReflectionProperty($blocks, 'queuedBlocks');

    expect($reflection->getValue($blocks))->toBe(['hero']);
  });

  it('adds unique css and js assets and rejects an invalid type', function (): void {
    $blocks = Blocks::getInstance();
    $blocks->addAssets('css', '/a.css');
    $blocks->addAssets('css', '/a.css');
    $blocks->addAssets('js', '/a.js');

    expect($blocks->getAssets())->toBe(['css' => ['/a.css'], 'js' => ['/a.js']]);
    expect(fn () => $blocks->addAssets('font', '/a.woff'))
        ->toThrow(Exception::class, 'Invalid asset type. Must be css or js.');
  });
});

describe('manifest loading', function (): void {
  it('reads the manifest the manifest_path filter names and keeps it in a generated PHP file', function (): void {
    $built = ['pages' => ['/blocks/hero' => []], 'values' => ["it's", 'C:\\a\\', '\\\'', 'é', '', 7, -1.5, 2.0, true, false, null, ['x' => 1]]];
    useBlocksManifest($built);

    $manifest = Blocks::getInstance()->getManifest();

    expect($manifest)->toBe($built)
      ->and((include $this->blocksRoot . '/cache/blocks-manifest.php')['manifest'])->toBe($built);
  });

  it('reads a new build of the manifest at the next request', function (): void {
    $file = useBlocksManifest(['pages' => ['/blocks/hero' => []]]);
    Blocks::getInstance()->getManifest();

    file_put_contents($file, json_encode(['pages' => ['/blocks/hero' => [], '/blocks/infobox' => []]]));
    touch($file, time() + 60);
    clearstatcache();

    expect(blocksNextRequest()->getManifest())->toBe(['pages' => ['/blocks/hero' => [], '/blocks/infobox' => []]]);
  });

  it('throws when the manifest file is missing', function (): void {
    Filters\expectApplied('fern:gutenberg:manifest_path')->andReturn('/nope/missing-manifest.json');

    expect(fn () => Blocks::getInstance()->getManifest())
        ->toThrow(Exception::class, 'Manifest file not found. Has Astro been built?');
  });

  it('throws when an existing manifest file cannot be read', function (): void {
    // The manifest path reports as existing (url_stat) but cannot be opened, so
    // file_get_contents returns false and the read-failure branch is hit.
    stream_wrapper_register('fernfail', FernFailingStreamWrapper::class);

    Filters\expectApplied('fern:gutenberg:manifest_path')->andReturn('fernfail://manifest.json');

    set_error_handler(static fn (): bool => true);

    try {
      expect(fn () => Blocks::getInstance()->getManifest())
          ->toThrow(Exception::class, 'Unable to read manifest file.');
    } finally {
      restore_error_handler();
      stream_wrapper_unregister('fernfail');
    }
  });
});

/**
 * A build manifest whose block pages are keyed like Astro writes them (PascalCase), each loading the shared bundle.
 *
 * @return array<string, mixed>
 */
function blocksManifest(): array {
  return [
    'pages' => [
      '/blocks/Hero' => [
        'styles' => [
          ['type' => 'external', 'src' => '/shared.css'],
          ['type' => 'external', 'src' => '/hero.css'],
          ['type' => 'inline', 'src' => '/skip.css'],
        ],
        'scripts' => [
          ['type' => 'external', 'value' => '/shared.js'],
          ['type' => 'external', 'value' => '/hero.js'],
        ],
      ],
      '/blocks/InfoBox' => [
        'styles' => [
          ['type' => 'external', 'src' => '/shared.css'],
        ],
        'scripts' => [
          ['type' => 'external', 'value' => '/shared.js'],
        ],
      ],
    ],
  ];
}

describe('addBlockAssets', function (): void {
  it('extracts the external css and js of a PascalCase block page, without the assets every block shares', function (): void {
    useBlocksManifest(blocksManifest());

    $blocks = Blocks::getInstance();
    $blocks->addBlockAssets('Hero');

    expect($blocks->getAssets())->toBe([
      'css' => ['/hero.css'],
      'js' => ['/hero.js'],
    ]);
  });

  it('keeps the shared bundle out of a block whose own inline css comes first', function (): void {
    useBlocksManifest([
      'pages' => [
        '/blocks/imageslider' => [
          'styles' => [
            ['type' => 'inline', 'value' => '.slider{}'],
            ['type' => 'external', 'src' => '/shared.css'],
          ],
        ],
        '/blocks/infobox' => [
          'styles' => [
            ['type' => 'external', 'src' => '/shared.css'],
          ],
        ],
      ],
    ]);

    $blocks = Blocks::getInstance();
    $blocks->addBlockAssets('ImageSlider');

    expect($blocks->getAssets())->toBe(['css' => [], 'js' => []]);
  });

  it('logs and skips when the block is absent from the manifest', function (): void {
    useBlocksManifest(['pages' => []]);
    Functions\when('current_time')->justReturn('now');

    $blocks = Blocks::getInstance();
    $blocks->addBlockAssets('Unknown');

    expect($blocks->getAssets())->toBe(['css' => [], 'js' => []]);
  });

  it('processes a block only once', function (): void {
    useBlocksManifest(blocksManifest());

    $blocks = Blocks::getInstance();
    $blocks->addBlockAssets('hero');
    $blocks->addBlockAssets('hero');

    expect($blocks->getAssets()['css'])->toBe(['/hero.css']);
  });
});

describe('handleQueue', function (): void {
  it('collects the assets of a queued block from its PascalCase manifest page', function (): void {
    useBlocksManifest(blocksManifest());

    $blocks = Blocks::getInstance();
    $blocks->queueBlock('Hero');

    expect($blocks->handleQueue())->toBe(['css' => ['/hero.css'], 'js' => ['/hero.js']]);
  });
});

describe('block assets of a build', function (): void {
  it('computes the assets of the blocks once per build of the manifest, not for each queued block or request', function (): void {
    // 40 block pages and 20 other pages, all loading the shared bundle.
    $pages = [];

    for ($i = 0; $i < 40; $i++) {
      $pages["/blocks/Block{$i}"] = [
        'styles' => [['type' => 'external', 'src' => '/shared.css'], ['type' => 'external', 'src' => "/b{$i}.css"]],
        'scripts' => [['type' => 'external', 'value' => '/shared.js'], ['type' => 'external', 'value' => "/b{$i}.js"]],
      ];
    }

    for ($i = 0; $i < 20; $i++) {
      $pages["/page{$i}"] = ['styles' => [['type' => 'external', 'src' => '/shared.css']]];
    }

    stream_wrapper_register('fernmanifest', FernManifestStreamWrapper::class);
    FernManifestStreamWrapper::$content = (string) json_encode(['pages' => $pages]);
    FernManifestStreamWrapper::$opens = 0;
    Filters\expectApplied('fern:gutenberg:manifest_path')->andReturn('fernmanifest://assets-manifest.json');
    $assets = [];

    try {
      for ($request = 0; $request < 3; $request++) {
        $blocks = blocksNextRequest();
        $blocks->queueBlock('Block7');
        $blocks->queueBlock('Block12');
        $blocks->handleQueue();

        for ($i = 0; $i < 40; $i++) {
          $blocks->queueBlock("Block{$i}");
        }

        $assets[] = $blocks->handleQueue();
      }
    } finally {
      stream_wrapper_unregister('fernmanifest');
    }

    expect(FernManifestStreamWrapper::$opens)->toBe(1)
      ->and($assets[0]['css'])->toHaveCount(40)
      ->and(array_slice($assets[0]['css'], 0, 4))->toBe(['/b7.css', '/b12.css', '/b0.css', '/b1.css'])
      ->and(array_slice($assets[0]['js'], 0, 4))->toBe(['/b7.js', '/b12.js', '/b0.js', '/b1.js'])
      ->and($assets[0]['css'])->not->toContain('/shared.css')
      ->and($assets[0]['js'])->not->toContain('/shared.js')
      ->and($assets[1])->toBe($assets[0])
      ->and($assets[2])->toBe($assets[0]);
  });

  it('logs a block absent from the manifest once per request', function (): void {
    blocksSetFernDev(true);
    Functions\when('current_time')->justReturn('now');
    useBlocksManifest(blocksManifest());

    $blocks = Blocks::getInstance();
    $blocks->queueBlock('Unknown');
    $blocks->handleQueue();
    $blocks->queueBlock('Hero');
    $blocks->handleQueue();
    $blocks->addBlockAssets('Unknown');

    $log = (string) file_get_contents(Logger::getLogFilePath());

    expect(substr_count($log, 'Block not found in manifest: /blocks/unknown'))->toBe(1)
      ->and($blocks->getAssets())->toBe(['css' => ['/hero.css'], 'js' => ['/hero.js']]);
  });
});

describe('getBlockName', function (): void {
  it('returns the explicit view attribute when present', function (): void {
    expect(Blocks::getBlockName(['view' => 'CustomView']))->toBe('CustomView');
  });

  it('derives the name from a namespaced block name', function (): void {
    expect(Blocks::getBlockName(['name' => 'acf/hero-banner']))->toBe('Hero-banner');
  });

  it('uses the single segment when the name is not namespaced', function (): void {
    expect(Blocks::getBlockName(['name' => 'standalone']))->toBe('Standalone');
  });

  it('returns an empty string when neither view nor name is set', function (): void {
    expect(Blocks::getBlockName([]))->toBe('');
  });
});

describe('filterRenderBlock', function (): void {
  it('passes the html through the render_block:html filter', function (): void {
    Filters\expectApplied('fern:gutenberg:render_block:html')
        ->once()
        ->andReturn('<filtered>');

    expect(Blocks::getInstance()->filterRenderBlock('<raw>', ['blockName' => 'core/group']))
        ->toBe('<filtered>');
  });
});

describe('collectAssetsOnRender', function (): void {
  it('returns the html untouched in dev mode without queueing', function (): void {
    blocksSetFernDev(true);

    $blocks = Blocks::getInstance();
    $html = $blocks->collectAssetsOnRender('<x>', ['blockName' => 'acf/hero']);

    $reflection = new ReflectionProperty($blocks, 'queuedBlocks');

    expect($html)->toBe('<x>')
        ->and($reflection->getValue($blocks))->toBe([]);
  });

  it('returns early when the should_queue filter opts out', function (): void {
    blocksSetFernDev(false);

    Filters\expectApplied('fern:gutenberg:assets:should_queue')->once()->andReturn(false);

    $blocks = Blocks::getInstance();
    $html = $blocks->collectAssetsOnRender('<x>', ['blockName' => 'acf/hero']);

    $reflection = new ReflectionProperty($blocks, 'queuedBlocks');

    expect($html)->toBe('<x>')
        ->and($reflection->getValue($blocks))->toBe([]);
  });

  it('queues the resolved block name in production', function (): void {
    blocksSetFernDev(false);

    Filters\expectApplied('fern:gutenberg:assets:should_queue')->andReturn(true);
    Filters\expectApplied('fern:gutenberg:assets:block_name')->andReturnUsing(fn ($name) => $name);

    $blocks = Blocks::getInstance();
    $blocks->collectAssetsOnRender('<x>', [
      'blockName' => 'acf/hero',
      'attrs' => ['name' => 'acf/hero-banner'],
    ]);

    $reflection = new ReflectionProperty($blocks, 'queuedBlocks');

    expect($reflection->getValue($blocks))->toBe(['hero-banner']);
  });
});

describe('addAssetsToContext', function (): void {
  it('returns the context untouched in dev mode', function (): void {
    blocksSetFernDev(true);

    expect(Blocks::getInstance()->addAssetsToContext(['a' => 1]))->toBe(['a' => 1]);
  });

  it('injects the collected assets under _assets in production', function (): void {
    blocksSetFernDev(false);

    $ctx = Blocks::getInstance()->addAssetsToContext(['a' => 1]);

    expect($ctx)->toBe(['a' => 1, '_assets' => ['css' => [], 'js' => []]]);
  });
});

describe('registerBlocks', function (): void {
  it('hands each block.json directory returned by the register filter to WordPress, with only the render callback', function (): void {
    $dir = sys_get_temp_dir() . '/fern-block-' . uniqid('', true);
    mkdir($dir, 0777, true);
    file_put_contents($dir . '/block.json', json_encode(['name' => 'acf/hero', 'title' => 'Hero']));

    Filters\expectApplied('fern:gutenberg:blocks_base_path')->andReturn('/base/App/Blocks');
    Filters\expectApplied('fern:gutenberg:blocks_register')->andReturn([$dir]);

    Functions\expect('register_block_type')->once()->with($dir, ['render_callback' => [Blocks::class, 'renderBlock']]);

    Blocks::getInstance()->registerBlocks();

    unlink($dir . '/block.json');
    rmdir($dir);
  });

  it('skips a path with no block.json file', function (): void {
    $dir = sys_get_temp_dir() . '/fern-empty-' . uniqid('', true);
    mkdir($dir, 0777, true);

    Filters\expectApplied('fern:gutenberg:blocks_base_path')->andReturn('/base/App/Blocks');
    Filters\expectApplied('fern:gutenberg:blocks_register')->andReturn([$dir]);

    Functions\expect('register_block_type')->never();

    Blocks::getInstance()->registerBlocks();

    rmdir($dir);
  });

  it('resolves relative paths against the configured base path', function (): void {
    $base = sys_get_temp_dir() . '/fern-base-' . uniqid('', true);
    mkdir($base . '/hero', 0777, true);
    file_put_contents($base . '/hero/block.json', json_encode(['name' => 'acf/hero']));

    Filters\expectApplied('fern:gutenberg:blocks_base_path')->andReturn($base);
    Filters\expectApplied('fern:gutenberg:blocks_register')->andReturn(['hero']);

    Functions\expect('register_block_type')->once()->with($base . '/hero', Mockery::type('array'));

    Blocks::getInstance()->registerBlocks();

    unlink($base . '/hero/block.json');
    rmdir($base . '/hero');
    rmdir($base);
  });

  it('does nothing when the register filter yields no paths', function (): void {
    Filters\expectApplied('fern:gutenberg:blocks_base_path')->andReturn('/base/App/Blocks');
    Filters\expectApplied('fern:gutenberg:blocks_register')->andReturn([]);

    Functions\expect('register_block_type')->never();

    Blocks::getInstance()->registerBlocks();
  });

  it('never opens block.json itself: WordPress reads it, once', function (): void {
    // The stream wrapper reports block.json as existing and counts every attempt to open it.
    stream_wrapper_register('fernfail', FernFailingStreamWrapper::class);
    FernFailingStreamWrapper::$opens = 0;

    Filters\expectApplied('fern:gutenberg:blocks_base_path')->andReturn('fernfail://blocks');
    Filters\expectApplied('fern:gutenberg:blocks_register')->andReturn(['hero', 'infobox']);
    Functions\expect('register_block_type')->twice();

    try {
      Blocks::getInstance()->registerBlocks();
    } finally {
      stream_wrapper_unregister('fernfail');
    }

    expect(FernFailingStreamWrapper::$opens)->toBe(0);
  });
});

describe('renderBlock', function (): void {
  it('does nothing when given a non-array payload', function (): void {
    ob_start();
    Blocks::renderBlock(null);
    $output = ob_get_clean();

    expect($output)->toBe('');
  });

  it('echoes html produced by the render_block_override filter', function (): void {
    Filters\expectApplied('fern:gutenberg:pre_render_block')->andReturn([]);
    Filters\expectApplied('fern:gutenberg:render_block_view')->andReturnUsing(fn ($v) => $v);
    Filters\expectApplied('fern:gutenberg:render_block_override')->andReturn('<block-html>');
    Filters\expectApplied('fern:gutenberg:render_block_data')->andReturnUsing(fn ($d) => $d);
    Filters\expectApplied('fern:gutenberg:render_block_html')->andReturnUsing(fn ($h) => $h);

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['heading' => 'Hi']]);
    $output = ob_get_clean();

    expect($output)->toBe('<block-html>');
  });

  it('merges pre-render data into the block data before rendering', function (): void {
    $capturedData = null;

    Filters\expectApplied('fern:gutenberg:pre_render_block')->andReturn(['injected' => true]);
    Filters\expectApplied('fern:gutenberg:render_block_view')->andReturnUsing(fn ($v) => $v);
    Filters\expectApplied('fern:gutenberg:render_block_override')->andReturn('<x>');
    Filters\expectApplied('fern:gutenberg:render_block_data')
        ->andReturnUsing(function ($data) use (&$capturedData) {
          $capturedData = $data;

          return $data;
        });
    Filters\expectApplied('fern:gutenberg:render_block_html')->andReturnUsing(fn ($h) => $h);

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['existing' => 1]]);
    ob_get_clean();

    expect($capturedData)->toBe(['fields' => ['existing' => 1, 'injected' => true]]);
  });

  it('renders via Views when the override filter does not return a string', function (): void {
    $engine = Mockery::mock(RenderingEngine::class);
    $engine->shouldReceive('render')->once()->andReturn('<rendered>');
    (new ReflectionProperty(Views::class, 'engine'))->setValue(null, $engine);

    Filters\expectApplied('fern:gutenberg:pre_render_block')->andReturn([]);
    Filters\expectApplied('fern:gutenberg:render_block_view')->andReturnUsing(fn ($v) => $v);
    Filters\expectApplied('fern:gutenberg:render_block_override')->andReturn(null);
    Filters\expectApplied('fern:gutenberg:render_block_data')->andReturnUsing(fn ($d) => $d);
    Filters\expectApplied('fern:gutenberg:render_block_html')->andReturnUsing(fn ($h) => $h);

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['heading' => 'Hi']]);
    $output = ob_get_clean();

    expect($output)->toBe('<rendered>');
  });

  it('renders the simple view the block data names, under the name the view filter returns', function (): void {
    $engine = Mockery::mock(RenderingEngine::class);
    $engine->shouldReceive('render')->once()->with('theme/blocks/Hero-v2_b', Mockery::any())->andReturn('<hero>');
    (new ReflectionProperty(Views::class, 'engine'))->setValue(null, $engine);

    Filters\expectApplied('fern:gutenberg:render_block_view')->once()->with('Blocks/Hero-v2_b', Mockery::any())
        ->andReturnUsing(fn (string $view): string => 'theme/' . lcfirst($view));

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['fields' => [], 'view' => 'blocks/Hero-v2_b']]);
    $output = ob_get_clean();

    expect($output)->toBe('<hero>');
  });

  it('renders a view named with its .php extension, as the Vanilla engine takes it', function (): void {
    $engine = Mockery::mock(RenderingEngine::class);
    $engine->shouldReceive('render')->once()->with('Hero.php', Mockery::any())->andReturn('<hero>');
    (new ReflectionProperty(Views::class, 'engine'))->setValue(null, $engine);

    Filters\expectApplied('fern:gutenberg:render_block_view')->once()->with('Hero.php', Mockery::any())
        ->andReturnUsing(fn (string $view): string => $view);

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['fields' => [], 'view' => 'Hero.php']]);
    $output = ob_get_clean();

    expect($output)->toBe('<hero>');
  });

  it('renders nothing and logs a warning when the block data names a view that is not a simple name', function (string $view): void {
    Functions\when('current_time')->justReturn('now');
    $log = Logger::getLogFilePath();

    if (is_file($log)) {
      unlink($log);
    }

    $engine = Mockery::mock(RenderingEngine::class);
    $engine->shouldNotReceive('render');
    (new ReflectionProperty(Views::class, 'engine'))->setValue(null, $engine);

    Filters\expectApplied('fern:gutenberg:render_block_override')->never();

    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['fields' => [], 'view' => $view]]);
    $output = ob_get_clean();

    expect($output)->toBe('')
        ->and(is_file($log) ? (string) file_get_contents($log) : '')->toContain('WARNING');

    unlink($log);
  })->with([
    'parent folder' => '../../../../tmp/x',
    'absolute path' => '/tmp/x',
    'dot inside' => 'blocks/../Hero',
    'query string' => 'Hero?debug=1',
    'empty' => '',
    'parent folder with .php' => '../Hero.php',
    'dot inside with .php' => 'blocks/../Hero.php',
    'absolute path with .php' => '/tmp/x.php',
    '.php alone' => '.php',
    'two extensions' => 'Hero.php.php',
    'other extension' => 'Hero.phtml',
  ]);

  it('lets a block of the content wait for the parallel round, and filters its HTML once rendered', function (): void {
    Requests::$rounds = [];
    Requests::$answer = static fn (array $request): Response => new Response('<p>' . basename($request['url']) . '</p>');
    Functions\when('wp_remote_retrieve_response_code')->alias(static fn (array $response): int => $response['response']['code']);
    Functions\when('wp_remote_retrieve_body')->alias(static fn (array $response): string => $response['body']);
    Filters\expectApplied('fern:core:views:engines:remote_parallel')->andReturn(true);
    Config::getInstance()->setConfig([...Config::all(), 'rendering_engine' => new Remote(['protocol' => 'http', 'host' => 'bun', 'port' => 3000])]);
    $filtered = [];
    Filters\expectApplied('fern:gutenberg:render_block_html')->twice()->andReturnUsing(static function (string $html) use (&$filtered): string {
      $filtered[] = $html;

      return "<div>{$html}</div>";
    });

    Views::openContent('');
    ob_start();
    Blocks::renderBlock(['name' => 'acf/hero', 'data' => ['heading' => 'Hi']]);
    Blocks::renderBlock(['name' => 'acf/faq', 'data' => []]);
    $content = (string) ob_get_clean();

    expect($filtered)->toBe([])
      ->and(Views::closeContent($content))->toBe('<div><p>Hero</p></div><div><p>Faq</p></div>')
      ->and($filtered)->toBe(['<p>Hero</p>', '<p>Faq</p>'])
      ->and(Requests::$rounds)->toHaveCount(1);
  });
});
