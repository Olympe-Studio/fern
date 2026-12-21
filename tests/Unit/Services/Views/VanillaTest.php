<?php declare(strict_types=1);

use Brain\Monkey\Functions;
use Fern\Core\Services\Views\Engines\Vanilla;

beforeEach(function (): void {
  Functions\when('trailingslashit')->alias(static fn (string $string): string => rtrim($string, '/\\') . '/');

  $this->root = sys_get_temp_dir() . '/fern-vanilla-' . uniqid();
  $this->templatesDir = $this->root . '/templates';
  $this->blocksDir = $this->root . '/blocks';

  mkdir($this->templatesDir, 0o777, true);
  mkdir($this->blocksDir, 0o777, true);

  $this->writeTemplate = function (string $dir, string $name, string $contents): string {
    $path = $dir . '/' . $name . '.php';
    file_put_contents($path, $contents);

    return $path;
  };

  $this->makeEngine = fn (): Vanilla => new Vanilla([
      'path' => $this->templatesDir,
      'blocks_path' => $this->blocksDir,
    ]);
});

afterEach(function (): void {
  $remove = function (string $dir) use (&$remove): void {
    if (!is_dir($dir)) {
      return;
    }

    foreach (scandir($dir) ?: [] as $entry) {
      if ($entry === '.' || $entry === '..') {
        continue;
      }

      $path = $dir . '/' . $entry;
      is_dir($path) && !is_link($path) ? $remove($path) : unlink($path);
    }

    rmdir($dir);
  };

  $remove($this->root);
});

describe('boot', function (): void {
  it('boots when the configured path is a real directory', function (): void {
    $engine = ($this->makeEngine)();

    $engine->boot();

    expect(true)->toBeTrue();
  });

  it('throws when the configured path is not a directory', function (): void {
    $engine = new Vanilla([
      'path' => $this->root . '/does-not-exist',
      'blocks_path' => $this->blocksDir,
    ]);

    expect(fn (): null => $engine->boot() ?? null)
        ->toThrow(InvalidArgumentException::class, 'Invalid path. Must be a valid directory.');
  });
});

describe('render', function (): void {
  it('renders a template and returns its echoed output', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'home', '<?php echo "hello world"; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->render('home'))->toBe('hello world');
  });

  it('strips a trailing .php from the template name', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'home', '<?php echo "static"; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->render('home.php'))->toBe('static');
  });

  it('extracts the data array into the template scope', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'greet', '<?php echo "Hi " . $name . " (" . $count . ")"; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->render('greet', ['name' => 'Ada', 'count' => 3]))->toBe('Hi Ada (3)');
  });

  it('hands data keys named path and data to the template instead of its own locals', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'card', '<?php echo $path . "|" . $data; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->render('card', ['path' => '/fr/contact/', 'data' => 'Contact']))->toBe('/fr/contact/|Contact');
  });

  it('closes its output buffer when the template throws', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'broken', '<?php echo "partial"; throw new RuntimeException("boom"); ?>');

    $engine = ($this->makeEngine)();
    $level = ob_get_level();

    expect(fn (): string => $engine->render('broken'))->toThrow(RuntimeException::class, 'boom')
        ->and(ob_get_level())->toBe($level);
  });

  it('renders a template that produces no output as an empty string', function (): void {
    ($this->writeTemplate)($this->templatesDir, 'silent', '<?php $unused = 1; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->render('silent'))->toBe('');
  });

  it('throws when the template file is missing', function (): void {
    $engine = ($this->makeEngine)();

    expect(fn (): string => $engine->render('missing'))
        ->toThrow(InvalidArgumentException::class, 'Template not found.');
  });

  it('renders a template from a subfolder, through a symlinked templates folder', function (): void {
    mkdir($this->templatesDir . '/partials');
    ($this->writeTemplate)($this->templatesDir . '/partials', 'card', '<?php echo "card"; ?>');
    symlink($this->templatesDir, $this->root . '/linked');

    $engine = new Vanilla(['path' => $this->root . '/linked', 'blocks_path' => $this->blocksDir]);

    expect($engine->render('partials/card'))->toBe('card');
  });

  it('refuses a template outside the templates folder without including it', function (string $template): void {
    ($this->writeTemplate)($this->root, 'outside', '<?php echo "outside"; ?>');
    symlink($this->root . '/outside.php', $this->templatesDir . '/escape.php');

    $engine = ($this->makeEngine)();
    $level = ob_get_level();

    expect(fn (): string => $engine->render($template))
        ->toThrow(InvalidArgumentException::class, 'Invalid template name.')
        ->and(ob_get_level())->toBe($level);
  })->with([
    'parent folder' => '../outside',
    'parent folder with the extension' => '../outside.php',
    'absolute path' => '/outside',
    'symlink resolved outside' => 'escape',
  ]);
});

describe('renderBlock', function (): void {
  it('renders a block from the blocks path', function (): void {
    ($this->writeTemplate)($this->blocksDir, 'callout', '<?php echo "block:" . $label; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->renderBlock('callout', ['label' => 'note']))->toBe('block:note');
  });

  it('strips a trailing .php from the block name', function (): void {
    ($this->writeTemplate)($this->blocksDir, 'hero', '<?php echo "hero-block"; ?>');

    $engine = ($this->makeEngine)();

    expect($engine->renderBlock('hero.php'))->toBe('hero-block');
  });

  it('throws when the block file is missing', function (): void {
    $engine = ($this->makeEngine)();

    expect(fn (): string => $engine->renderBlock('nope'))
        ->toThrow(InvalidArgumentException::class, 'Template not found.');
  });

  it('refuses a block outside the blocks folder, even one in the templates folder', function (string $block): void {
    ($this->writeTemplate)($this->templatesDir, 'home', '<?php echo "home"; ?>');

    $engine = ($this->makeEngine)();

    expect(fn (): string => $engine->renderBlock($block))
        ->toThrow(InvalidArgumentException::class, 'Invalid template name.');
  })->with([
    'parent folder' => '../templates/home',
    'absolute path' => '/home',
  ]);
});
