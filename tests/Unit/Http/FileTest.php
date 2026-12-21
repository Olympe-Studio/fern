<?php declare(strict_types=1);

namespace Fern\Core\Services\HTTP {
  /*
   * Local pass-through shim for function_exists() inside the File namespace.
   *
   * File::upload() only calls loadWordPressDependencies() when
   * function_exists('wp_handle_upload') is false. That global is defined by the
   * first Brain Monkey stub and can never be undefined again, so the on-demand
   * branch is otherwise unreachable once any upload test has run. The shim
   * delegates to the real function unless a test sets the toggle to the exact
   * name it wants reported as missing, keeping every other caller untouched.
   */
  if (!function_exists('Fern\\Core\\Services\\HTTP\\function_exists')) {
    function function_exists(string $function): bool {
      if (($GLOBALS['__fern_force_missing_function'] ?? null) === $function) {
        return false;
      }

      return \function_exists($function);
    }
  }

  /*
   * Local shim for is_uploaded_file() inside the File namespace: a temporary file
   * a test registered in $GLOBALS['__fern_uploaded_files'] stands for a file PHP
   * received in an HTTP upload, which no CLI process can create.
   */
  if (!function_exists('Fern\\Core\\Services\\HTTP\\is_uploaded_file')) {
    function is_uploaded_file(string $filename): bool {
      return isset($GLOBALS['__fern_uploaded_files'][$filename]) || \is_uploaded_file($filename);
    }
  }
}

namespace {

use Brain\Monkey\Functions;
use Fern\Core\Config;
use Fern\Core\Errors\FileHandlingError;
use Fern\Core\Services\HTTP\File;
use Fern\Core\Services\HTTP\FileConstants;

it('exposes its constants via the correct autoloadable namespace', function (): void {
  expect(class_exists(FileConstants::class))->toBeTrue()
    ->and(FileConstants::class)->toBe('Fern\Core\Services\HTTP\FileConstants');
});

/**
 * A temporary file standing for one PHP received in an HTTP upload.
 */
function makeTmpFile(string $contents = 'hello world'): string {
  $path = makeLocalFile($contents);
  $GLOBALS['__fern_uploaded_files'][$path] = true;

  return $path;
}

/**
 * A file already on the server, that no HTTP upload brought.
 */
function makeLocalFile(string $contents = 'hello world'): string {
  $path = tempnam(sys_get_temp_dir(), 'fern-file-test-');
  file_put_contents($path, $contents);

  return $path;
}

function makeTextFile(string $name = 'doc.txt', int $error = UPLOAD_ERR_OK): File {
  $tmp = makeTmpFile('plain text content');

  return new File($name, $name, $tmp, 'text/plain', $tmp, $error, 18);
}

function removeDirRecursive(string $dir): void {
  if (!is_dir($dir)) {
    return;
  }

  foreach (scandir($dir) ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
      continue;
    }

    $path = $dir . '/' . $entry;
    is_dir($path) ? removeDirRecursive($path) : @unlink($path);
  }

  @rmdir($dir);
}

afterEach(function (): void {
  foreach (glob(sys_get_temp_dir() . '/fern-file-test-*') ?: [] as $leftover) {
    if (is_file($leftover)) {
      @unlink($leftover);
    }
  }
});

describe('construction and name parsing', function (): void {
  it('splits the file name into base name and extension', function (): void {
    $file = new File('avatar', 'photo.JPG', '/tmp/x', 'image/jpeg', '/tmp/x', 0, 1024);

    expect($file->getId())->toBe('avatar')
      ->and($file->getName())->toBe('photo.JPG')
      ->and($file->getFileName())->toBe('photo')
      ->and($file->getFileExtension())->toBe('JPG')
      ->and($file->getType())->toBe('image/jpeg')
      ->and($file->getTmpName())->toBe('/tmp/x')
      ->and($file->getError())->toBe(0)
      ->and($file->getSize())->toBe(1024)
      ->and($file->getFullPath())->toBe('/tmp/x')
      ->and($file->getUrl())->toBeNull();
  });

  it('leaves the extension empty when the name has no dot', function (): void {
    $file = new File('id', 'README', '/tmp/x', 'text/plain', '/tmp/x', 0, 1);

    expect($file->getFileName())->toBe('README')
      ->and($file->getFileExtension())->toBe('');
  });
});

describe('getAllFromCurrentRequest', function (): void {
  it('returns an empty array when no files were uploaded', function (): void {
    $_FILES = [];

    expect(File::getAllFromCurrentRequest())->toBe([]);
  });

  it('parses a single uploaded file from the superglobal', function (): void {
    $_FILES = [
      'avatar' => [
        'name' => 'me.png',
        'full_path' => 'me.png',
        'type' => 'image/png',
        'tmp_name' => '/tmp/php123',
        'error' => 0,
        'size' => 2048,
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(1)
      ->and($files[0]->getId())->toBe('avatar')
      ->and($files[0]->getName())->toBe('me.png')
      ->and($files[0]->getType())->toBe('image/png')
      ->and($files[0]->getTmpName())->toBe('/tmp/php123')
      ->and($files[0]->getSize())->toBe(2048);
  });

  it('defaults missing optional keys to safe empty values', function (): void {
    $_FILES = [
      'doc' => [
        'name' => 'a.pdf',
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(1)
      ->and($files[0]->getType())->toBe('')
      ->and($files[0]->getTmpName())->toBe('')
      ->and($files[0]->getError())->toBe(0)
      ->and($files[0]->getSize())->toBe(0)
      ->and($files[0]->getFullPath())->toBe('');
  });

  it('skips entries that are not arrays', function (): void {
    $_FILES = [
      'broken' => 'not-an-array',
      'avatar' => [
        'name' => 'me.png',
        'type' => 'image/png',
        'tmp_name' => '/tmp/php123',
        'error' => 0,
        'size' => 10,
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(1)
      ->and($files[0]->getId())->toBe('avatar');
  });

  it('flattens a multi-file input into individual File objects', function (): void {
    $_FILES = [
      'gallery' => [
        'name' => ['one.jpg', 'two.png'],
        'full_path' => ['one.jpg', 'two.png'],
        'type' => ['image/jpeg', 'image/png'],
        'tmp_name' => ['/tmp/a', '/tmp/b'],
        'error' => [0, 0],
        'size' => [100, 200],
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(2)
      ->and($files[0]->getId())->toBe('gallery_0')
      ->and($files[0]->getName())->toBe('one.jpg')
      ->and($files[0]->getSize())->toBe(100)
      ->and($files[1]->getId())->toBe('gallery_1')
      ->and($files[1]->getName())->toBe('two.png')
      ->and($files[1]->getSize())->toBe(200);
  });

  it('keeps the files of an input with named keys', function (): void {
    $_FILES = [
      'docs' => [
        'name' => ['cv' => 'cv.pdf', 'letter' => 'letter.pdf'],
        'type' => ['cv' => 'application/pdf', 'letter' => 'application/pdf'],
        'tmp_name' => ['cv' => '/tmp/a', 'letter' => '/tmp/b'],
        'error' => ['cv' => 0, 'letter' => 0],
        'size' => ['cv' => 100, 'letter' => 200],
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(2)
      ->and($files[0]->getId())->toBe('docs_cv')
      ->and($files[0]->getName())->toBe('cv.pdf')
      ->and($files[0]->getTmpName())->toBe('/tmp/a')
      ->and($files[1]->getId())->toBe('docs_letter')
      ->and($files[1]->getName())->toBe('letter.pdf')
      ->and($files[1]->getSize())->toBe(200);
  });

  it('never takes the client full_path as the server path that delete() removes', function (): void {
    $victim = makeTmpFile('precious');
    $_FILES = [
      'doc' => [
        'name' => 'a.txt',
        'full_path' => $victim,
        'type' => 'text/plain',
        'tmp_name' => '/tmp/does-not-exist-a',
        'error' => 0,
        'size' => 1,
      ],
      'gallery' => [
        'name' => ['b.txt'],
        'full_path' => [$victim],
        'type' => ['text/plain'],
        'tmp_name' => ['/tmp/does-not-exist-b'],
        'error' => [0],
        'size' => [1],
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    foreach ($files as $file) {
      $file->delete();
    }

    expect(file_exists($victim))->toBeTrue()
      ->and($files[0]->getFullPath())->toBe('')
      ->and($files[1]->getFullPath())->toBe('');
  });

  it('combines single and multiple inputs while keeping sequential indexes', function (): void {
    $_FILES = [
      'single' => [
        'name' => 'solo.txt',
        'type' => 'text/plain',
        'tmp_name' => '/tmp/solo',
        'error' => 0,
        'size' => 5,
      ],
      'gallery' => [
        'name' => ['one.jpg', 'two.png'],
        'type' => ['image/jpeg', 'image/png'],
        'tmp_name' => ['/tmp/a', '/tmp/b'],
        'error' => [0, 0],
        'size' => [100, 200],
      ],
    ];

    $files = File::getAllFromCurrentRequest();

    expect($files)->toHaveCount(3)
      ->and($files[0]->getId())->toBe('single')
      ->and($files[1]->getId())->toBe('gallery_0')
      ->and($files[2]->getId())->toBe('gallery_1');
  });
});

describe('allowed extensions filter', function (): void {
  it('returns the default disallowed extension list', function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);

    expect(File::getNotAllowedFileExtensions())->toContain('exe', 'php', 'sh');
  });

  it('falls back to an empty list when the filter returns a non-array', function (): void {
    Functions\when('apply_filters')->justReturn('not-an-array');

    expect(File::getNotAllowedFileExtensions())->toBe([]);
  });

  it('honours a custom disallowed list returned by the filter', function (): void {
    Functions\when('apply_filters')->justReturn(['custom']);

    $allowed = new File('id', 'safe.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);
    $blocked = new File('id', 'bad.custom', '/tmp/x', 'application/x', '/tmp/x', 0, 1);

    expect($allowed->isFileExtensionAllowed())->toBeTrue()
      ->and($blocked->isFileExtensionAllowed())->toBeFalse();
  });

  it('refuses a disallowed extension whatever its case', function (string $name): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);

    expect((new File('id', $name, '/tmp/x', 'text/plain', '/tmp/x', 0, 1))->isFileExtensionAllowed())->toBeFalse();
  })->with(['evil.php', 'evil.PHP', 'evil.Php']);

  it('refuses the other extensions a web server runs or renders', function (string $name): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);

    expect((new File('id', $name, '/tmp/x', 'text/plain', '/tmp/x', 0, 1))->isFileExtensionAllowed())->toBeFalse();
  })->with(['shell.phtml', 'shell.phar', 'shell.pht', 'shell.php5', 'shell.phps', 'page.shtml', 'page.html', 'page.htm', 'drawing.svg', 'drawing.svgz']);
});

describe('mutators and serialisation', function (): void {
  it('updates the full path and url', function (): void {
    $file = new File('id', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);

    $file->setFullPath('/uploads/a.png');
    $file->setUrl('https://site.test/a.png');

    expect($file->getFullPath())->toBe('/uploads/a.png')
      ->and($file->getUrl())->toBe('https://site.test/a.png');
  });

  it('exposes a public array representation', function (): void {
    $file = new File('avatar', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 99);
    $file->setUrl('https://site.test/a.png');

    expect($file->toArray())->toBe([
      'id' => 'avatar',
      'name' => 'a.png',
      'type' => 'image/png',
      'size' => 99,
      'url' => 'https://site.test/a.png',
    ]);
  });
});

describe('delete', function (): void {
  it('unlinks both the destination and temporary files when present', function (): void {
    $dest = makeTmpFile('dest');
    $tmp = makeTmpFile('tmp');

    $file = new File('id', 'a.txt', $dest, 'text/plain', $tmp, 0, 4);
    $file->delete();

    expect(file_exists($dest))->toBeFalse()
      ->and(file_exists($tmp))->toBeFalse();
  });

  it('is a no-op when neither file exists', function (): void {
    $file = new File('id', 'a.txt', '/tmp/does-not-exist-x', 'text/plain', '/tmp/does-not-exist-y', 0, 4);

    $file->delete();

    expect(true)->toBeTrue();
  });
});

describe('makeFilenameUnique', function (): void {
  it('delegates to wp_unique_filename', function (): void {
    Functions\expect('wp_unique_filename')
      ->once()
      ->with('/uploads', 'a.png')
      ->andReturn('a-1.png');

    $file = new File('id', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);

    expect($file->makeFilenameUnique('/uploads', 'a.png'))->toBe('a-1.png');
  });
});

describe('validateUploadDir', function (): void {
  it('returns the uploads array when the directory is created and writable', function (): void {
    Functions\expect('wp_mkdir_p')->once()->with('/uploads/sub')->andReturn(true);
    Functions\expect('wp_is_writable')->once()->with('/uploads/sub')->andReturn(true);

    $file = new File('id', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);
    $uploads = ['path' => '/uploads/sub'];

    expect($file->validateUploadDir($uploads))->toBe($uploads);
  });

  it('throws when the upload directory cannot be created', function (): void {
    Functions\when('wp_mkdir_p')->justReturn(false);

    $file = new File('id', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);

    expect(fn (): array => $file->validateUploadDir(['path' => '/uploads/sub']))
      ->toThrow(FileHandlingError::class, 'Failed to create upload directory');
  });

  it('throws when the upload directory is not writable', function (): void {
    Functions\when('wp_mkdir_p')->justReturn(true);
    Functions\when('wp_is_writable')->justReturn(false);

    $file = new File('id', 'a.png', '/tmp/x', 'image/png', '/tmp/x', 0, 1);

    expect(fn (): array => $file->validateUploadDir(['path' => '/uploads/sub']))
      ->toThrow(FileHandlingError::class, 'Upload directory is not writable');
  });
});

describe('upload validation (canUpload branches)', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
  });

  it('rejects a disallowed file extension before touching WordPress', function (): void {
    $file = makeTextFile('payload.php');

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'File type not allowed. Received : php');
  });

  it('rejects a file carrying an upload error code', function (): void {
    $file = makeTextFile('doc.txt', UPLOAD_ERR_INI_SIZE);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'exceeds the upload_max_filesize');
  });

  it('maps each upload error code to its message', function (int $code, string $fragment): void {
    $file = makeTextFile('doc.txt', $code);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, $fragment);
  })->with([
    'form size' => [UPLOAD_ERR_FORM_SIZE, 'MAX_FILE_SIZE directive'],
    'partial' => [UPLOAD_ERR_PARTIAL, 'only partially uploaded'],
    'no file' => [UPLOAD_ERR_NO_FILE, 'No file was uploaded'],
    'no tmp dir' => [UPLOAD_ERR_NO_TMP_DIR, 'Missing a temporary folder'],
    'cant write' => [UPLOAD_ERR_CANT_WRITE, 'Failed to write file to disk'],
    'extension' => [UPLOAD_ERR_EXTENSION, 'stopped by extension'],
  ]);

  it('rejects an SVG whatever extension it is sent with', function (): void {
    $tmp = makeTmpFile('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $file = new File('id', 'logo.png', $tmp, 'image/png', $tmp, UPLOAD_ERR_OK, 80);
    Functions\when('wp_handle_upload')->justReturn(['file' => '/uploads/logo.png', 'url' => 'https://site.test/logo.png']);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'File type not allowed. Received : image/png');
  });

  it('refuses a file that no HTTP upload brought, leaving it in place', function (): void {
    $local = makeLocalFile('plain text content');
    $file = new File('doc', 'note.txt', '', 'text/plain', $local, UPLOAD_ERR_OK, 18);
    Functions\expect('wp_handle_upload')->never();

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'File was not uploaded through HTTP.')
      ->and(file_get_contents($local))->toBe('plain text content');

    unlink($local);
  });

  it('rejects a file whose real MIME type is not allowed', function (): void {
    $tmp = makeTmpFile("\x00\x01\x02binary-not-allowed");
    $file = new File('id', 'thing.bin', $tmp, 'application/octet-stream', $tmp, UPLOAD_ERR_OK, 10);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'File type not allowed. Received : application/octet-stream');
  });
});

describe('upload success flow', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
    Functions\when('add_filter')->justReturn(true);
    Functions\when('remove_filter')->justReturn(true);
  });

  it('moves the file via wp_handle_upload and records the result', function (): void {
    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\expect('wp_handle_upload')
      ->once()
      ->andReturn([
        'file' => '/var/www/uploads/note.txt',
        'url' => 'https://site.test/uploads/note.txt',
        'type' => 'text/plain',
      ]);

    $file->upload();

    expect($file->getFullPath())->toBe('/var/www/uploads/note.txt')
      ->and($file->getUrl())->toBe('https://site.test/uploads/note.txt')
      ->and(file_exists($tmp))->toBeFalse();
  });

  it('throws when wp_handle_upload reports an error', function (): void {
    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_handle_upload')->justReturn(['error' => 'disk full']);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'File upload failed : disk full');
  });

  it('validates the target path stays inside the uploads directory', function (): void {
    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_upload_dir')->justReturn(['basedir' => '/etc']);

    expect(fn (): null => $file->upload('../../escape'))
      ->toThrow(FileHandlingError::class, 'Invalid upload path');
  });

  it('refuses a path that climbs into a sibling folder sharing the uploads prefix', function (): void {
    $uploadsDir = sys_get_temp_dir() . '/fern-file-test-uploads-' . uniqid('', true);
    mkdir($uploadsDir, 0777, true);
    mkdir($uploadsDir . '-private', 0777, true);

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_upload_dir')->justReturn(['basedir' => $uploadsDir]);
    Functions\when('wp_handle_upload')->justReturn(['file' => $uploadsDir . '-private/note.txt', 'url' => 'https://site.test/note.txt']);

    expect(fn (): null => $file->upload('../' . basename($uploadsDir) . '-private'))
      ->toThrow(FileHandlingError::class, 'Invalid upload path');

    removeDirRecursive($uploadsDir);
    removeDirRecursive($uploadsDir . '-private');
  });

  it('accepts a path whose folder does not exist yet, for the upload to create it', function (): void {
    $uploadsDir = sys_get_temp_dir() . '/fern-file-test-uploads-' . uniqid('', true);
    mkdir($uploadsDir, 0777, true);

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_upload_dir')->justReturn(['basedir' => $uploadsDir]);
    Functions\expect('wp_handle_upload')
      ->once()
      ->andReturn(['file' => $uploadsDir . '/forms/2026/note.txt', 'url' => 'https://site.test/forms/2026/note.txt']);

    $file->upload('forms/2026');

    expect($file->getFullPath())->toBe($uploadsDir . '/forms/2026/note.txt');

    removeDirRecursive($uploadsDir);
  });

  it('accepts a path within the uploads directory and applies the dir filter', function (): void {
    $uploadsDir = sys_get_temp_dir() . '/fern-file-test-uploads-' . uniqid('', true);
    mkdir($uploadsDir . '/sub', 0777, true);

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_upload_dir')->justReturn(['basedir' => $uploadsDir]);
    Functions\expect('wp_handle_upload')
      ->once()
      ->andReturn(['file' => $uploadsDir . '/sub/note.txt', 'url' => 'https://site.test/sub/note.txt']);

    $file->upload('sub');

    expect($file->getFullPath())->toBe($uploadsDir . '/sub/note.txt');

    if (file_exists($uploadsDir . '/sub/note.txt')) {
      unlink($uploadsDir . '/sub/note.txt');
    }
    @rmdir($uploadsDir . '/sub');
    @rmdir($uploadsDir);
  });
});

describe('upload_dir path filter', function (): void {
  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
    Functions\when('remove_filter')->justReturn(true);
  });

  it('rewrites path/url/subdir for arrays and passes non-arrays through', function (): void {
    $uploadsDir = sys_get_temp_dir() . '/fern-file-test-uploads-' . uniqid('', true);
    mkdir($uploadsDir . '/sub', 0777, true);

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    Functions\when('wp_upload_dir')->justReturn(['basedir' => $uploadsDir]);

    $captured = null;
    Functions\when('add_filter')->alias(function (string $hook, $callback, int $priority = 10, int $args = 1) use (&$captured): bool {
      if ($hook === 'upload_dir' && $callback instanceof Closure) {
        $captured = $callback;
      }

      return true;
    });
    Functions\expect('wp_handle_upload')
      ->once()
      ->andReturn(['file' => $uploadsDir . '/sub/note.txt', 'url' => 'https://site.test/sub/note.txt']);

    $file->upload('sub');

    expect($captured)->toBeInstanceOf(Closure::class)
      ->and($captured('left-unchanged'))->toBe('left-unchanged');

    $rewritten = $captured([
      'basedir' => '/base',
      'baseurl' => 'https://site.test/base',
      'path' => '/base',
      'url' => 'https://site.test/base',
      'subdir' => '',
    ]);

    expect($rewritten['path'])->toBe('/base/sub')
      ->and($rewritten['url'])->toBe('https://site.test/base/sub')
      ->and($rewritten['subdir'])->toBe('/sub');

    removeDirRecursive($uploadsDir);
  });
});

describe('upload_dir filters lifetime', function (): void {
  it('removes every upload_dir filter it added once the upload is done', function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
    $registered = [];
    Functions\when('add_filter')->alias(function (string $hook, $callback, int $priority = 10) use (&$registered): bool {
      $registered[] = [$hook, $callback, $priority];

      return true;
    });
    Functions\when('remove_filter')->alias(function (string $hook, $callback, int $priority = 10) use (&$registered): bool {
      foreach ($registered as $index => [$name, $registeredCallback, $registeredPriority]) {
        if ($name === $hook && $registeredCallback === $callback && $registeredPriority === $priority) {
          unset($registered[$index]);

          return true;
        }
      }

      return false;
    });

    $uploadsDir = sys_get_temp_dir() . '/fern-file-test-uploads-' . uniqid('', true);
    mkdir($uploadsDir . '/forms', 0777, true);
    Functions\when('wp_upload_dir')->justReturn(['basedir' => $uploadsDir]);
    Functions\when('wp_handle_upload')->justReturn(['file' => $uploadsDir . '/forms/note.txt', 'url' => 'https://site.test/forms/note.txt']);

    $tmp = makeTmpFile('plain text content');
    (new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18))->upload('forms');

    expect($registered)->toBe([]);

    removeDirRecursive($uploadsDir);
  });
});

describe('on-demand WordPress dependency loading', function (): void {
  afterEach(function (): void {
    unset($GLOBALS['__fern_force_missing_function']);
  });

  beforeEach(function (): void {
    Functions\when('apply_filters')->alias(fn (string $hook, mixed $value): mixed => $value);
    Functions\when('trailingslashit')->alias(fn (string $s): string => rtrim($s, '/') . '/');
    Functions\when('add_filter')->justReturn(true);
    Functions\when('remove_filter')->justReturn(true);
  });

  it('requires the WordPress upload includes when wp_handle_upload is undefined', function (): void {
    $root = sys_get_temp_dir() . '/fern-file-test-root-' . uniqid('', true) . '/';
    mkdir($root . 'public/wp/wp-admin/includes', 0777, true);

    foreach (['file', 'image', 'media'] as $include) {
      file_put_contents($root . 'public/wp/wp-admin/includes/' . $include . '.php', '<?php');
    }

    Config::boot(['root' => $root]);
    $GLOBALS['__fern_force_missing_function'] = 'wp_handle_upload';

    Functions\expect('wp_handle_upload')
      ->once()
      ->andReturn(['file' => $root . 'note.txt', 'url' => 'https://site.test/note.txt']);

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    $file->upload();

    expect($file->getFullPath())->toBe($root . 'note.txt');

    removeDirRecursive(rtrim($root, '/'));
  });

  it('throws when the WordPress upload includes cannot be resolved', function (): void {
    $root = sys_get_temp_dir() . '/fern-file-test-missing-' . uniqid('', true) . '/';

    Config::boot(['root' => $root]);
    $GLOBALS['__fern_force_missing_function'] = 'wp_handle_upload';

    $tmp = makeTmpFile('plain text content');
    $file = new File('doc', 'note.txt', $tmp, 'text/plain', $tmp, UPLOAD_ERR_OK, 18);

    expect(fn (): null => $file->upload())
      ->toThrow(FileHandlingError::class, 'Cannot resolve Wordpress upload handling files.');
  });
});

}
