<?php

use Assegai\Console\Testing\NativeTestPlan;
use Assegai\Console\Util\ProcessRunner;

beforeEach(function () {
  $directory = sys_get_temp_dir() . '/assegai-test-plan-' . bin2hex(random_bytes(8));
  mkdir($directory, 0700);
  $this->directory = realpath($directory);
  $this->root = $this->directory . '/application';
  foreach (['src', 'vendor/composer', 'vendor/bin', 'vendor/phpunit/phpunit/src/TextUI/Configuration',
    'vendor/pestphp/pest/src/Plugins', 'vendor/pestphp/pest/.temp'] as $relative) {
    mkdir($this->root . '/' . $relative, 0700, true);
  }
  file_put_contents($this->root . '/src/Service.php', '<?php class Service {}');
  file_put_contents($this->root . '/app.php', '<?php throw new RuntimeException("Application must not start.");');
  file_put_contents($this->root . '/vendor/autoload.php', '<?php throw new RuntimeException("Workspace autoload must not run.");');
  file_put_contents($this->root . '/vendor/bin/pest', '#!/usr/bin/env php');
  file_put_contents($this->root . '/vendor/bin/phpunit', '#!/usr/bin/env php');
  file_put_contents($this->root . '/vendor/pestphp/pest/.temp/.gitkeep', 'sealed');
  foreach (['phpunit/phpunit/src/TextUI/Configuration/Merger.php', 'pestphp/pest/src/Plugins/Cache.php'] as $file) {
    copy(__DIR__ . '/../../vendor/' . $file, $this->root . '/vendor/' . $file);
  }
  $this->manifest = ['scripts' => ['test' => 'vendor/bin/pest'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]];
  $this->writeManifest = function (): void {
    file_put_contents($this->root . '/composer.json', json_encode($this->manifest, JSON_THROW_ON_ERROR));
  };
  ($this->writeManifest)();
  file_put_contents($this->root . '/vendor/composer/installed.json', json_encode(['packages' => [
    ['name' => 'pestphp/pest', 'version' => 'v4.6.3', 'install-path' => '../pestphp/pest'],
    ['name' => 'phpunit/phpunit', 'version' => '12.5.23', 'install-path' => '../phpunit/phpunit'],
  ]], JSON_THROW_ON_ERROR));
  $this->xml = '<phpunit bootstrap="vendor/autoload.php"><testsuites><testsuite name="app"><directory>src</directory></testsuite></testsuites></phpunit>';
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

it('queries native test ownership before autoload, startup or update checking and preserves all project bytes', function () {
  $before = [];
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
    if ($entry->isFile()) $before[$entry->getPathname()] = hash_file('sha256', $entry->getPathname());
  }
  $environment = array_merge(getenv(), ['HOME' => $this->directory . '/unused-home', 'XDG_CACHE_HOME' => $this->directory . '/unused-cache']);
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $this->testPlanOptions['console-entrypoint'],
    'test:plan', ...($this->arguments)($this->testPlanOptions)], $this->root, 5, 32768, $environment);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('');
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect(array_keys($plan))->toBe(['formatVersion', 'kind', 'framework', 'command', 'mutableCachePaths', 'inputHashes'])
    ->and($plan['kind'])->toBe('native-test-plan')->and($plan['formatVersion'])->toBe(1)
    ->and($plan['command'])->toBe(['argv' => [realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi'], 'workingDirectory' => $this->root])
    ->and($plan['mutableCachePaths'])->toBe([$this->root . '/vendor/pestphp/pest/.temp/test-results', $this->root . '/vendor/pestphp/pest/.temp/code-coverage'])
    ->and(file_exists($this->directory . '/unused-home'))->toBeFalse()->and(file_exists($this->directory . '/unused-cache'))->toBeFalse();
  foreach ($plan['inputHashes'] as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
  foreach ($before as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
  expect(file_get_contents($this->root . '/composer.json'))->toBe(json_encode($this->manifest, JSON_THROW_ON_ERROR))
    ->and(file_get_contents($this->root . '/phpunit.xml'))->toBe($this->xml)
    ->and(file_get_contents($this->root . '/vendor/pestphp/pest/.temp/.gitkeep'))->toBe('sealed');
});

it('preserves supported literal Composer scripts rather than replacing them with a runner invocation', function (string $script) {
  $this->manifest['scripts']['test'] = $script;
  ($this->writeManifest)();
  $plan = ($this->plan)();
  expect($plan['command']['argv'])->toBe([realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi'])
    ->and(file_get_contents($this->root . '/composer.json'))->toBe(json_encode($this->manifest, JSON_THROW_ON_ERROR));
})->with(['vendor/bin/pest', '@php vendor/bin/pest', 'vendor/bin/phpunit', '@php vendor/bin/phpunit']);

it('plans with both Console and application autoloaders unavailable', function () {
  $tool = $this->directory . '/tool';
  foreach (['bin', 'src/Testing', 'src/Util', 'vendor'] as $directory) mkdir($tool . '/' . $directory, 0700, true);
  foreach (['bin/assegai', 'src/Testing/NativeTestPlan.php', 'src/Testing/NativeTestRunner.php', 'src/Util/Path.php'] as $file) {
    copy(__DIR__ . '/../../' . $file, $tool . '/' . $file);
  }
  file_put_contents($tool . '/vendor/autoload.php', '<?php throw new RuntimeException("Console autoload must not run.");');
  $this->testPlanOptions['console-entrypoint'] = $tool . '/bin/assegai';
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $tool . '/bin/assegai', 'test:plan',
    ...($this->arguments)($this->testPlanOptions)], $this->root, 5);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('')
    ->and(json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR)['kind'])->toBe('native-test-plan');
});

it('uses project configured vendor and bin locations', function () {
  rename($this->root . '/vendor', $this->root . '/dependencies');
  rename($this->root . '/dependencies/bin', $this->root . '/tools');
  $this->manifest['config'] = ['vendor-dir' => 'dependencies', 'bin-dir' => 'tools'];
  $this->manifest['scripts']['test'] = 'tools/pest';
  ($this->writeManifest)();
  file_put_contents($this->root . '/phpunit.xml', '<phpunit bootstrap="dependencies/autoload.php"/>');
  $plan = ($this->plan)();
  expect($plan['mutableCachePaths'])->toBe([$this->root . '/dependencies/pestphp/pest/.temp/test-results', $this->root . '/dependencies/pestphp/pest/.temp/code-coverage']);
});

it('uses project XML cache ownership and preserves phpunit.xml.dist precedence', function () {
  file_put_contents($this->root . '/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php" cacheDirectory=".cache/testing"/>');
  file_put_contents($this->root . '/phpunit.xml.dist', '<phpunit cacheDirectory="src"/>');
  $plan = ($this->plan)();
  expect($plan['mutableCachePaths'])->toBe([$this->root . '/.cache/testing'])
    ->and($plan['inputHashes'])->toHaveKey($this->root . '/phpunit.xml')
    ->and($plan['inputHashes'])->not->toHaveKey($this->root . '/phpunit.xml.dist')
    ->and(file_exists($this->root . '/.cache'))->toBeFalse();
  unlink($this->root . '/phpunit.xml');
  file_put_contents($this->root . '/phpunit.xml.dist', '<phpunit cacheDirectory=".new-phpunit-cache"/>');
  expect(($this->plan)()['mutableCachePaths'])->toBe([$this->root . '/.new-phpunit-cache']);
});

it('declares the native default PHPUnit result file without allowing the surrounding application to change', function () {
  $this->manifest['scripts']['test'] = 'vendor/bin/phpunit';
  ($this->writeManifest)();
  expect(($this->plan)()['mutableCachePaths'])->toBe([$this->root . '/.phpunit.result.cache']);
});

it('rejects cache owners that overlap sealed, private, external, linked or existing paths', function (string $value) {
  mkdir($this->root . '/app');
  mkdir($this->root . '/config');
  file_put_contents($this->root . '/config/app.php', '<?php return [];');
  file_put_contents($this->root . '/.existing-cache', 'sealed');
  file_put_contents($this->root . '/phpunit.xml', '<phpunit cacheDirectory="' . $value . '"/>');
  expect($this->plan)->toThrow(RuntimeException::class);
})->with(['.', 'app', 'src', 'vendor', 'config', 'src/new-cache', '.existing-cache', '../private-cache', '/tmp/foreign-test-cache']);

it('rejects symbolic and hard links in native cache or metadata ownership', function () {
  if (PHP_OS_FAMILY === 'Windows') $this->markTestSkipped('Requires POSIX fixture links; Windows link privileges are unqualified here.');
  symlink($this->directory, $this->root . '/linked');
  file_put_contents($this->root . '/phpunit.xml', '<phpunit cacheDirectory="linked/new-cache"/>');
  expect($this->plan)->toThrow(RuntimeException::class);
  file_put_contents($this->root . '/phpunit.xml', $this->xml);
  link($this->root . '/composer.json', $this->directory . '/manifest-copy');
  expect($this->plan)->toThrow(RuntimeException::class);
});

it('protects declared source ownership even before its directory exists', function (string $owner) {
  if ($owner === 'autoload') {
    $this->manifest['autoload']['psr-4']['Future\\'] = 'future-code/';
    ($this->writeManifest)();
    $cache = 'future-code/cache';
  } elseif ($owner === 'project') {
    file_put_contents($this->root . '/assegai.json', '{"sourceRoot":"future-code/Pages"}');
    $cache = 'future-code';
  } else {
    $cache = 'app';
  }
  file_put_contents($this->root . '/phpunit.xml', '<phpunit cacheDirectory="' . $cache . '"/>');
  expect($this->plan)->toThrow(RuntimeException::class, 'declared application code');
})->with(['autoload', 'project', 'native-app']);

it('never declares an existing Pest cache control or result file as mutable', function () {
  file_put_contents($this->root . '/vendor/pestphp/pest/.temp/test-results', 'sealed old result');
  expect($this->plan)->toThrow(RuntimeException::class, 'sealed inputs');
});

it('fails unsupported project script and report layouts explicitly', function (mixed $script) {
  $this->manifest['scripts']['test'] = $script;
  ($this->writeManifest)();
  expect($this->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['vendor/bin/pest --cache-directory=/active', 'vendor/bin/pest && php post-test.php', '@custom-test', [['vendor/bin/pest']], 'php tests/custom.php']);

it('rejects shell syntax in configured binary paths without parsing or rewriting the project script', function (string $bin) {
  rename($this->root . '/vendor/bin', $this->root . '/' . $bin);
  $this->manifest['config']['bin-dir'] = $bin;
  $this->manifest['scripts']['test'] = $bin . '/pest';
  ($this->writeManifest)();
  expect($this->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['bin;extra', 'bin&extra', '$HOME', 'space in bin']);

it('preserves unrelated Composer scripts without treating their names as automatic test hooks', function (string $hook) {
  $this->manifest['scripts'][$hook] = '@php change-state.php';
  ($this->writeManifest)();
  expect(($this->plan)()['command']['argv'])->toBe([realpath(PHP_BINARY), $this->testPlanOptions['composer'], 'test', '--ansi'])
    ->and(file_get_contents($this->root . '/composer.json'))->toBe(json_encode($this->manifest, JSON_THROW_ON_ERROR));
})->with(['pre-test', 'post-test']);

it('rejects project XML overrides of isolated startup and process selection', function (string $setting) {
  file_put_contents($this->root . '/phpunit.xml', '<phpunit><php><env name="' . $setting . '" value="other"/></php></phpunit>');
  expect($this->plan)->toThrow(RuntimeException::class, 'cannot override');
})->with(['ASSEGAI_STARTUP', 'PATH', 'COMPOSER_HOME', 'PHPRC']);

it('rejects XML external declarations, malformed XML and mutable reports without executing them', function (string $xml) {
  file_put_contents($this->root . '/phpunit.xml', $xml);
  expect($this->plan)->toThrow(RuntimeException::class);
})->with(['<!DOCTYPE phpunit [<!ENTITY path SYSTEM "file:///etc/passwd">]><phpunit cacheDirectory="&path;"/>',
  '<broken', '<phpunit><logging><junit outputFile="/active/report.xml"/></logging></phpunit>',
  '<phpunit><coverage><report><html outputDirectory="report"/></report></coverage></phpunit>']);

it('returns a bounded protocol error for invalid or duplicate plan fields', function () {
  foreach ([['--unknown=value'], ['--format=json'], ['--php=relative']] as $extra) {
    $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $this->testPlanOptions['console-entrypoint'],
      'test:plan', ...($this->arguments)($this->testPlanOptions), ...$extra], $this->root, 5);
    $error = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
    expect($result->status)->toBe(1)->and($result->stderr)->toBe('')
      ->and($error['kind'])->toBe('native-test-plan-error')->and(strlen($result->stdout))->toBeLessThanOrEqual(16385);
  }
});
