<?php

use Assegai\Console\Testing\NativeTestPlan;
use Assegai\Console\Testing\NativeTestSelection;
use Assegai\Console\Util\ProcessRunner;

beforeEach(function () {
  $directory = sys_get_temp_dir() . '/assegai-test-plan-' . bin2hex(random_bytes(8));
  mkdir($directory, 0700);
  $this->directory = realpath($directory);
  $this->root = $this->directory . '/application';
  foreach (['src', 'vendor/bin'] as $relative) mkdir($this->root . '/' . $relative, 0700, true);
  file_put_contents($this->root . '/app.php', '<?php throw new RuntimeException("Application must not start.");');
  file_put_contents($this->root . '/vendor/autoload.php', '<?php throw new RuntimeException("Workspace autoload must not run.");');
  foreach (['pest', 'phpunit'] as $tool) file_put_contents($this->root . '/vendor/bin/' . $tool, '#!/usr/bin/env php');
  $this->manifest = ['scripts' => ['test' => 'vendor/bin/pest'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]];
  $this->writeManifest = function (): void {
    file_put_contents($this->root . '/composer.json', json_encode($this->manifest, JSON_THROW_ON_ERROR));
  };
  ($this->writeManifest)();
  $this->xml = '<phpunit bootstrap="vendor/autoload.php"/>';
  file_put_contents($this->root . '/phpunit.xml', $this->xml);
  file_put_contents($this->directory . '/composer.php', '<?php throw new RuntimeException("Composer must not execute in a metadata query.");');
  $this->testPlanOptions = ['runtime-root' => $this->root, 'php' => realpath(PHP_BINARY),
    'composer' => $this->directory . '/composer.php', 'console-entrypoint' => realpath(__DIR__ . '/../../bin/assegai'), 'format' => 'json'];
  $this->arguments = static fn(array $options): array => array_map(
    static fn(string $name, string $value): string => '--' . $name . '=' . $value,
    array_keys($options), array_values($options));
  $this->plan = fn(): array => NativeTestPlan::create(($this->arguments)($this->testPlanOptions));
});

afterEach(function () {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
  }
  rmdir($this->directory);
});

it('describes the native command before autoload, startup or update checking and preserves project bytes', function () {
  $before = [];
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
    if ($entry->isFile()) $before[$entry->getPathname()] = hash_file('sha256', $entry->getPathname());
  }
  $environment = array_merge(getenv(), ['HOME' => $this->directory . '/unused-home', 'XDG_CACHE_HOME' => $this->directory . '/unused-cache']);
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $this->testPlanOptions['console-entrypoint'],
    'test:plan', ...($this->arguments)($this->testPlanOptions)], $this->root, 5, 32768, $environment);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('');
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect(array_keys($plan))->toBe(['formatVersion', 'kind', 'framework', 'command', 'runner', 'inputHashes'])
    ->and($plan['kind'])->toBe('native-test-plan')->and($plan['formatVersion'])->toBe(2)
    ->and($plan['framework'])->toBe('assegai')
    ->and($plan['command'])->toBe(['argv' => [realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi'], 'workingDirectory' => $this->root])
    ->and($plan['runner'])->toBe(['tool' => 'pest', 'entrypoint' => $this->root . '/vendor/bin/pest',
      'configuration' => $this->root . '/phpunit.xml', 'protectedPaths' => array_map(fn(string $path): string => $this->root . '/' . $path, ['app', 'src', 'tests', 'config', 'public'])])
    ->and(file_exists($this->directory . '/unused-home'))->toBeFalse()->and(file_exists($this->directory . '/unused-cache'))->toBeFalse();
  foreach ($plan['inputHashes'] as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
  foreach (['bin/assegai', 'src/Testing/NativeTestPlan.php', 'src/Testing/NativeTestSelection.php',
    'src/Testing/NativeTestRunner.php', 'src/Core/SourceLayout.php', 'src/Util/Path.php'] as $file) {
    expect($plan['inputHashes'])->toHaveKey(realpath(__DIR__ . '/../../' . $file));
  }
  expect($plan['inputHashes'])->toHaveKey($this->testPlanOptions['composer']);
  foreach ($before as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
});

it('preserves supported literal Composer scripts and identifies the selected runner', function (string $tool, string $prefix, bool $absolute) {
  $this->manifest['scripts']['test'] = $prefix . ($absolute ? $this->root . '/' : '') . 'vendor/bin/' . $tool;
  ($this->writeManifest)();
  $plan = ($this->plan)();
  expect($plan['command']['argv'])->toBe([realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi'])
    ->and($plan['runner']['tool'])->toBe($tool)->and($plan['runner']['entrypoint'])->toBe($this->root . '/vendor/bin/' . $tool)
    ->and(file_get_contents($this->root . '/composer.json'))->toBe(json_encode($this->manifest, JSON_THROW_ON_ERROR));
})->with([
  ['pest', '', false], ['pest', '@php ', false], ['pest', '', true], ['pest', '@php ', true],
  ['phpunit', '', false], ['phpunit', '@php ', false], ['phpunit', '', true], ['phpunit', '@php ', true],
]);

it('describes selection with both Console and application autoloaders unavailable', function () {
  file_put_contents($this->root . '/assegai.json', '{"sourceRoot":"future-native-code"}');
  $tool = $this->directory . '/tool';
  foreach (['bin', 'src/Testing', 'src/Util', 'src/Core', 'vendor'] as $directory) mkdir($tool . '/' . $directory, 0700, true);
  foreach (['bin/assegai', 'src/Testing/NativeTestPlan.php', 'src/Testing/NativeTestSelection.php',
    'src/Testing/NativeTestRunner.php', 'src/Util/Path.php', 'src/Core/SourceLayout.php'] as $file) {
    copy(__DIR__ . '/../../' . $file, $tool . '/' . $file);
  }
  file_put_contents($tool . '/vendor/autoload.php', '<?php throw new RuntimeException("Console autoload must not run.");');
  $this->testPlanOptions['console-entrypoint'] = $tool . '/bin/assegai';
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $tool . '/bin/assegai', 'test:plan',
    ...($this->arguments)($this->testPlanOptions)], $this->root, 5);
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('')
    ->and($plan['formatVersion'])->toBe(2)
    ->and($plan['runner']['protectedPaths'])->toContain($this->root . '/future-native-code');
});

it('uses configured vendor and bin locations without inspecting installed test-tool policy', function () {
  rename($this->root . '/vendor', $this->root . '/dependencies');
  rename($this->root . '/dependencies/bin', $this->root . '/tools');
  $this->manifest['config'] = ['vendor-dir' => 'dependencies', 'bin-dir' => 'tools'];
  $this->manifest['scripts']['test'] = 'tools/pest';
  ($this->writeManifest)();
  expect(($this->plan)()['runner']['entrypoint'])->toBe($this->root . '/tools/pest');
});

it('selects PHPUnit default configuration precedence without reading unselected files', function () {
  file_put_contents($this->root . '/phpunit.dist.xml', 'second');
  file_put_contents($this->root . '/phpunit.xml.dist', 'third');
  foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $selected) {
    $plan = ($this->plan)();
    expect($plan['runner']['configuration'])->toBe($this->root . '/' . $selected)
      ->and($plan['inputHashes'])->toHaveKey($this->root . '/' . $selected);
    foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $other) {
      if ($selected !== $other) expect($plan['inputHashes'])->not->toHaveKey($this->root . '/' . $other);
    }
    unlink($this->root . '/' . $selected);
  }
  expect($this->plan)->toThrow(RuntimeException::class, 'requires a default PHPUnit XML');
});

it('leaves XML parsing, runner versions and cache/report policy to the shared inspector', function () {
  file_put_contents($this->root . '/phpunit.xml', '<broken cacheDirectory="/active"><logging>');
  mkdir($this->root . '/vendor/composer');
  file_put_contents($this->root . '/vendor/composer/installed.json', 'not parsed by native selection');
  $plan = ($this->plan)();
  expect($plan)->not->toHaveKey('mutableCachePaths')
    ->and($plan['inputHashes'])->not->toHaveKey($this->root . '/vendor/composer/installed.json')
    ->and($plan['inputHashes'][$this->root . '/phpunit.xml'])->toBe(hash_file('sha256', $this->root . '/phpunit.xml'));
});

it('protects configured native source ownership even while absent', function () {
  file_put_contents($this->root . '/assegai.json', '{"sourceRoot":"future-code/Pages/"}');
  $plan = ($this->plan)();
  expect($plan['runner']['protectedPaths'])->toContain($this->root . '/future-code/Pages')
    ->and($plan['inputHashes'])->toHaveKey($this->root . '/assegai.json')
    ->and(is_dir($this->root . '/future-code'))->toBeFalse();
});

it('rejects source roots outside native authored-path rules', function (mixed $root) {
  file_put_contents($this->root . '/assegai.json', json_encode(['sourceRoot' => $root], JSON_THROW_ON_ERROR));
  expect($this->plan)->toThrow(RuntimeException::class);
})->with([1, '', '.', '../foreign', '/tmp/foreign', 'a//b', 'a/../b', 'a\\b']);

it('guards selected and absent native metadata before and after a query', function (string $change) {
  unlink($this->root . '/phpunit.xml');
  file_put_contents($this->root . '/phpunit.xml.dist', '<phpunit/>');
  $selection = new NativeTestSelection($this->root);
  $selection->verify();
  if ($change === 'remove selected') unlink($this->root . '/phpunit.xml.dist');
  elseif ($change === 'replace root') { rename($this->root, $this->root . '-original'); mkdir($this->root); }
  else file_put_contents($this->root . '/' . $change, '{}');
  expect(fn() => $selection->verify())->toThrow(RuntimeException::class, 'selection changed');
})->with(['phpunit.xml', 'phpunit.dist.xml', 'assegai.json', 'remove selected', 'replace root']);

it('rejects linked selection inputs', function (string $input) {
  if (PHP_OS_FAMILY === 'Windows') $this->markTestSkipped('POSIX links; Windows link privileges remain unqualified.');
  $file = $this->root . '/' . $input;
  if ($input === 'composer.json') link($file, $this->directory . '/manifest-copy');
  else { rename($file, $file . '-original'); symlink($file . '-original', $file); }
  expect($this->plan)->toThrow(RuntimeException::class);
})->with(['composer.json', 'phpunit.xml', 'vendor/bin/pest']);

it('fails unsupported project scripts explicitly', function (mixed $script) {
  $this->manifest['scripts']['test'] = $script;
  ($this->writeManifest)();
  expect($this->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['vendor/bin/pest --cache-directory=/active', 'vendor/bin/pest && php post-test.php', '@custom-test', [['vendor/bin/pest']], 'php tests/custom.php']);

it('rejects shell syntax in configured binary paths without rewriting scripts', function (string $bin) {
  rename($this->root . '/vendor/bin', $this->root . '/' . $bin);
  $this->manifest['config']['bin-dir'] = $bin;
  $this->manifest['scripts']['test'] = $bin . '/pest';
  ($this->writeManifest)();
  expect($this->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['bin;extra', 'bin&extra', '$HOME', 'space in bin']);

it('preserves unrelated scripts without inventing automatic test hooks', function (string $hook) {
  $this->manifest['scripts'][$hook] = '@php change-state.php';
  ($this->writeManifest)();
  expect(($this->plan)()['command']['argv'])->toBe([realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi']);
})->with(['pre-test', 'post-test']);

it('returns bounded v2 errors for invalid or duplicate options', function () {
  foreach ([['--unknown=value'], ['--format=json'], ['--php=relative']] as $extra) {
    $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $this->testPlanOptions['console-entrypoint'],
      'test:plan', ...($this->arguments)($this->testPlanOptions), ...$extra], $this->root, 5);
    $error = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
    expect($result->status)->toBe(1)->and($result->stderr)->toBe('')
      ->and($error['formatVersion'])->toBe(2)->and($error['kind'])->toBe('native-test-plan-error')
      ->and(strlen($result->stdout))->toBeLessThanOrEqual(16385);
  }
});
