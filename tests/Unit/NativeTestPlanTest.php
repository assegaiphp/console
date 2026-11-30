<?php

use Assegai\Console\Testing\NativeTestPlan;
use Assegai\Console\Testing\NativeTestSelection;
use Assegai\Console\Util\ProcessRunner;

$fixture = new class {
  public string $directory;
  public string $root;
  /** @var array{scripts:array<string,mixed>,autoload:array{'psr-4':array<string,string>},config?:array<string,mixed>} */
  public array $manifest;
  /** @var Closure():void */
  public Closure $writeManifest;
  /** @var array<string, string> */
  public array $testPlanOptions;
  /** @var Closure(array<string,string>):list<string> */
  public Closure $arguments;
  /** @var Closure():array{command:array{argv:list<string>,workingDirectory:string},runner:array{tool:string,entrypoint:string,configuration:string,protectedPaths:list<string>},inputHashes:array<string,string>} */
  public Closure $plan;
};

beforeEach(function () use ($fixture) {
  $directory = sys_get_temp_dir() . '/assegai-test-plan-' . bin2hex(random_bytes(8));
  mkdir($directory, 0700);
  $fixture->directory = realpath($directory) ?: throw new RuntimeException('Cannot resolve the fixture directory.');
  $fixture->root = $fixture->directory . '/application';
  foreach (['src', 'vendor/bin'] as $relative) mkdir($fixture->root . '/' . $relative, 0700, true);
  file_put_contents($fixture->root . '/app.php', '<?php throw new RuntimeException("Application must not start.");');
  file_put_contents($fixture->root . '/vendor/autoload.php', '<?php throw new RuntimeException("Workspace autoload must not run.");');
  foreach (['pest', 'phpunit'] as $tool) file_put_contents($fixture->root . '/vendor/bin/' . $tool, '#!/usr/bin/env php');
  $fixture->manifest = ['scripts' => ['test' => 'vendor/bin/pest'], 'autoload' => ['psr-4' => ['App\\' => 'src/']]];
  $fixture->writeManifest = function () use ($fixture): void {
    file_put_contents($fixture->root . '/composer.json', json_encode($fixture->manifest, JSON_THROW_ON_ERROR));
  };
  ($fixture->writeManifest)();
  file_put_contents($fixture->root . '/phpunit.xml', '<phpunit bootstrap="vendor/autoload.php"/>');
  file_put_contents($fixture->directory . '/composer.php', '<?php throw new RuntimeException("Composer must not execute in a metadata query.");');
  $fixture->testPlanOptions = ['runtime-root' => $fixture->root, 'php' => realpath(PHP_BINARY) ?: throw new RuntimeException('Cannot resolve PHP_BINARY.'),
    'composer' => $fixture->directory . '/composer.php', 'console-entrypoint' => realpath(__DIR__ . '/../../bin/assegai') ?: throw new RuntimeException('Cannot resolve the Console entrypoint.'), 'format' => 'json'];
  $fixture->arguments = static fn(array $options): array => array_map(
    static fn(string $name, string $value): string => '--' . $name . '=' . $value,
    array_keys($options), array_values($options));
  $fixture->plan = fn(): array => NativeTestPlan::create(($fixture->arguments)($fixture->testPlanOptions));
});

afterEach(function () use ($fixture) {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
  }
  rmdir($fixture->directory);
});

it('describes the native command before autoload, startup or update checking and preserves project bytes', function () use ($fixture) {
  $before = [];
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture->directory, FilesystemIterator::SKIP_DOTS)) as $entry) {
    if ($entry->isFile()) $before[$entry->getPathname()] = hash_file('sha256', $entry->getPathname());
  }
  $environment = array_merge(getenv(), ['HOME' => $fixture->directory . '/unused-home', 'XDG_CACHE_HOME' => $fixture->directory . '/unused-cache']);
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $fixture->testPlanOptions['console-entrypoint'],
    'test:plan', ...($fixture->arguments)($fixture->testPlanOptions)], $fixture->root, 5, 32768, $environment);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('');
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect(array_keys($plan))->toBe(['formatVersion', 'kind', 'framework', 'command', 'runner', 'inputHashes'])
    ->and($plan['kind'])->toBe('native-test-plan')->and($plan['formatVersion'])->toBe(2)
    ->and($plan['framework'])->toBe('assegai')
    ->and($plan['command'])->toBe(['argv' => [realpath(PHP_BINARY), $fixture->testPlanOptions['composer'], 'test', '--ansi'], 'workingDirectory' => $fixture->root])
    ->and($plan['runner'])->toBe(['tool' => 'pest', 'entrypoint' => $fixture->root . '/vendor/bin/pest',
      'configuration' => $fixture->root . '/phpunit.xml', 'protectedPaths' => array_map(fn(string $path): string => $fixture->root . '/' . $path, ['app', 'src', 'tests', 'config', 'public'])])
    ->and(file_exists($fixture->directory . '/unused-home'))->toBeFalse()->and(file_exists($fixture->directory . '/unused-cache'))->toBeFalse();
  foreach ($plan['inputHashes'] as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
  foreach (['bin/assegai', 'src/Testing/NativeTestPlan.php', 'src/Testing/NativeTestSelection.php',
    'src/Testing/NativeTestRunner.php', 'src/Core/SourceLayout.php', 'src/Util/Path.php'] as $file) {
    expect($plan['inputHashes'])->toHaveKey(realpath(__DIR__ . '/../../' . $file) ?: throw new RuntimeException('Missing fixture input.'));
  }
  expect($plan['inputHashes'])->toHaveKey($fixture->testPlanOptions['composer']);
  foreach ($before as $file => $hash) expect(hash_file('sha256', $file))->toBe($hash);
});

it('preserves supported literal Composer scripts and identifies the selected runner', function (string $tool, string $prefix, bool $absolute) use ($fixture) {
  $fixture->manifest['scripts']['test'] = $prefix . ($absolute ? $fixture->root . '/' : '') . 'vendor/bin/' . $tool;
  ($fixture->writeManifest)();
  $plan = ($fixture->plan)();
  expect($plan['command']['argv'])->toBe([realpath(PHP_BINARY), $fixture->testPlanOptions['composer'], 'test', '--ansi'])
    ->and($plan['runner']['tool'])->toBe($tool)->and($plan['runner']['entrypoint'])->toBe($fixture->root . '/vendor/bin/' . $tool)
    ->and(file_get_contents($fixture->root . '/composer.json'))->toBe(json_encode($fixture->manifest, JSON_THROW_ON_ERROR));
})->with([
  ['pest', '', false], ['pest', '@php ', false], ['pest', '', true], ['pest', '@php ', true],
  ['phpunit', '', false], ['phpunit', '@php ', false], ['phpunit', '', true], ['phpunit', '@php ', true],
]);

it('describes selection with both Console and application autoloaders unavailable', function () use ($fixture) {
  file_put_contents($fixture->root . '/assegai.json', '{"sourceRoot":"future-native-code"}');
  $tool = $fixture->directory . '/tool';
  foreach (['bin', 'src/Testing', 'src/Util', 'src/Core', 'vendor'] as $directory) mkdir($tool . '/' . $directory, 0700, true);
  foreach (['bin/assegai', 'src/Testing/NativeTestPlan.php', 'src/Testing/NativeTestSelection.php',
    'src/Testing/NativeTestRunner.php', 'src/Util/Path.php', 'src/Core/SourceLayout.php'] as $file) {
    copy(__DIR__ . '/../../' . $file, $tool . '/' . $file);
  }
  file_put_contents($tool . '/vendor/autoload.php', '<?php throw new RuntimeException("Console autoload must not run.");');
  $fixture->testPlanOptions['console-entrypoint'] = $tool . '/bin/assegai';
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $tool . '/bin/assegai', 'test:plan',
    ...($fixture->arguments)($fixture->testPlanOptions)], $fixture->root, 5);
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('')
    ->and($plan['formatVersion'])->toBe(2)
    ->and($plan['runner']['protectedPaths'])->toContain($fixture->root . '/future-native-code');
});

it('uses configured vendor and bin locations without inspecting installed test-tool policy', function () use ($fixture) {
  rename($fixture->root . '/vendor', $fixture->root . '/dependencies');
  rename($fixture->root . '/dependencies/bin', $fixture->root . '/tools');
  $fixture->manifest['config'] = ['vendor-dir' => 'dependencies', 'bin-dir' => 'tools'];
  $fixture->manifest['scripts']['test'] = 'tools/pest';
  ($fixture->writeManifest)();
  expect(($fixture->plan)()['runner']['entrypoint'])->toBe($fixture->root . '/tools/pest');
});

it('selects PHPUnit default configuration precedence without reading unselected files', function () use ($fixture) {
  file_put_contents($fixture->root . '/phpunit.dist.xml', 'second');
  file_put_contents($fixture->root . '/phpunit.xml.dist', 'third');
  foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $selected) {
    $plan = ($fixture->plan)();
    expect($plan['runner']['configuration'])->toBe($fixture->root . '/' . $selected)
      ->and($plan['inputHashes'])->toHaveKey($fixture->root . '/' . $selected);
    foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $other) {
      if ($selected !== $other) expect($plan['inputHashes'])->not->toHaveKey($fixture->root . '/' . $other);
    }
    unlink($fixture->root . '/' . $selected);
  }
  expect($fixture->plan)->toThrow(RuntimeException::class, 'requires a default PHPUnit XML');
});

it('leaves XML parsing, runner versions and cache/report policy to the shared inspector', function () use ($fixture) {
  file_put_contents($fixture->root . '/phpunit.xml', '<broken cacheDirectory="/active"><logging>');
  mkdir($fixture->root . '/vendor/composer');
  file_put_contents($fixture->root . '/vendor/composer/installed.json', 'not parsed by native selection');
  $plan = ($fixture->plan)();
  expect($plan)->not->toHaveKey('mutableCachePaths')
    ->and($plan['inputHashes'])->not->toHaveKey($fixture->root . '/vendor/composer/installed.json')
    ->and($plan['inputHashes'][$fixture->root . '/phpunit.xml'])->toBe(hash_file('sha256', $fixture->root . '/phpunit.xml'));
});

it('protects configured native source ownership even while absent', function () use ($fixture) {
  file_put_contents($fixture->root . '/assegai.json', '{"sourceRoot":"future-code/Pages/"}');
  $plan = ($fixture->plan)();
  expect($plan['runner']['protectedPaths'])->toContain($fixture->root . '/future-code/Pages')
    ->and($plan['inputHashes'])->toHaveKey($fixture->root . '/assegai.json')
    ->and(is_dir($fixture->root . '/future-code'))->toBeFalse();
});

it('rejects source roots outside native authored-path rules', function (mixed $root) use ($fixture) {
  file_put_contents($fixture->root . '/assegai.json', json_encode(['sourceRoot' => $root], JSON_THROW_ON_ERROR));
  expect($fixture->plan)->toThrow(RuntimeException::class);
})->with([1, '', '.', '../foreign', '/tmp/foreign', 'a//b', 'a/../b', 'a\\b']);

it('guards selected and absent native metadata before and after a query', function (string $change) use ($fixture) {
  unlink($fixture->root . '/phpunit.xml');
  file_put_contents($fixture->root . '/phpunit.xml.dist', '<phpunit/>');
  $selection = new NativeTestSelection($fixture->root);
  $selection->verify();
  if ($change === 'remove selected') unlink($fixture->root . '/phpunit.xml.dist');
  elseif ($change === 'replace root') { rename($fixture->root, $fixture->root . '-original'); mkdir($fixture->root); }
  else file_put_contents($fixture->root . '/' . $change, '{}');
  expect(fn() => $selection->verify())->toThrow(RuntimeException::class, 'selection changed');
})->with(['phpunit.xml', 'phpunit.dist.xml', 'assegai.json', 'remove selected', 'replace root']);

it('rejects linked selection inputs', function (string $input) use ($fixture) {
  if (PHP_OS_FAMILY === 'Windows') \PHPUnit\Framework\TestCase::markTestSkipped('POSIX links; Windows link privileges remain unqualified.');
  $file = $fixture->root . '/' . $input;
  if ($input === 'composer.json') link($file, $fixture->directory . '/manifest-copy');
  else { rename($file, $file . '-original'); symlink($file . '-original', $file); }
  expect($fixture->plan)->toThrow(RuntimeException::class);
})->with(['composer.json', 'phpunit.xml', 'vendor/bin/pest']);

it('fails unsupported project scripts explicitly', function (mixed $script) use ($fixture) {
  $fixture->manifest['scripts']['test'] = $script;
  ($fixture->writeManifest)();
  expect($fixture->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['vendor/bin/pest --cache-directory=/active', 'vendor/bin/pest && php post-test.php', '@custom-test', [['vendor/bin/pest']], 'php tests/custom.php']);

it('rejects shell syntax in configured binary paths without rewriting scripts', function (string $bin) use ($fixture) {
  rename($fixture->root . '/vendor/bin', $fixture->root . '/' . $bin);
  $fixture->manifest['config']['bin-dir'] = $bin;
  $fixture->manifest['scripts']['test'] = $bin . '/pest';
  ($fixture->writeManifest)();
  expect($fixture->plan)->toThrow(RuntimeException::class, 'literal configured');
})->with(['bin;extra', 'bin&extra', '$HOME', 'space in bin']);

it('preserves unrelated scripts without inventing automatic test hooks', function (string $hook) use ($fixture) {
  $fixture->manifest['scripts'][$hook] = '@php change-state.php';
  ($fixture->writeManifest)();
  expect(($fixture->plan)()['command']['argv'])->toBe([realpath(PHP_BINARY), $fixture->testPlanOptions['composer'], 'test', '--ansi']);
})->with(['pre-test', 'post-test']);

it('returns bounded v2 errors for invalid or duplicate options', function () use ($fixture) {
  foreach ([['--unknown=value'], ['--format=json'], ['--php=relative']] as $extra) {
    $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=64M', $fixture->testPlanOptions['console-entrypoint'],
      'test:plan', ...($fixture->arguments)($fixture->testPlanOptions), ...$extra], $fixture->root, 5);
    $error = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
    expect($result->status)->toBe(1)->and($result->stderr)->toBe('')
      ->and($error['formatVersion'])->toBe(2)->and($error['kind'])->toBe('native-test-plan-error')
      ->and(strlen($result->stdout))->toBeLessThanOrEqual(16385);
  }
});
