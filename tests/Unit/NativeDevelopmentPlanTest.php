<?php

use Assegai\Console\Development\NativeDevelopmentPlan;
use Assegai\Console\Util\ProcessRunner;

$fixture = new class {
  public string $directory;
  /** @var array{applicationId:string, sessionId:string, instanceId:string, stateFile:string, initial:array{version:string,bundles:list<never>}} */
  public array $context;
  /** @var array<string, string> */
  public array $planOptions;
  /** @var Closure(array<string, string>):list<string> */
  public Closure $arguments;
};

beforeEach(function () use ($fixture) {
  $fixture->directory = sys_get_temp_dir() . '/assegai-native-plan-' . bin2hex(random_bytes(8));
  mkdir($fixture->directory . '/authored/vendor', 0755, true);
  mkdir($fixture->directory . '/selected/public', 0755, true);
  mkdir($fixture->directory . '/state');
  $fixture->directory = realpath($fixture->directory) ?: throw new RuntimeException('Cannot resolve the fixture directory.');
  file_put_contents($fixture->directory . '/authored/vendor/autoload.php', '<?php throw new RuntimeException("Workspace autoload must not run.");');
  file_put_contents($fixture->directory . '/selected/app.php', '<?php throw new RuntimeException("Selected application must not run.");');
  file_put_contents($fixture->directory . '/authored/assegai.json', '{"webComponents":{"enabled":true}}');
  $fixture->context = [
    'applicationId' => 'test-app', 'sessionId' => str_repeat('s', 32), 'instanceId' => str_repeat('i', 32),
    'stateFile' => 'development/reload.json', 'initial' => ['version' => 'sha256:' . str_repeat('a', 64), 'bundles' => []],
  ];
  $fixture->planOptions = [
    'authored-root' => $fixture->directory . '/authored', 'runtime-root' => $fixture->directory . '/selected',
    'php' => PHP_BINARY, 'runtime' => 'php', 'host' => '127.0.0.1', 'port' => '5050',
    'console-entrypoint' => realpath(__DIR__ . '/../../bin/assegai') ?: throw new RuntimeException('Cannot resolve the Console entrypoint.'),
    'launch-context' => json_encode($fixture->context, JSON_THROW_ON_ERROR), 'format' => 'json',
    'development-receipt' => $fixture->directory . '/state/wc-success.json',
  ];
  $fixture->arguments = static fn(array $options): array => array_map(
    static fn(string $name, string $value): string => '--' . $name . '=' . $value,
    array_keys($options), array_values($options),
  );
});

afterEach(function () use ($fixture) {
  $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($items as $item) {
    if ($item->isDir() && !$item->isLink()) {
      rmdir($item->getPathname());
    } else {
      unlink($item->getPathname());
    }
  }
  rmdir($fixture->directory);
});

it('queries a selected native plan without discovering workspace or application dependencies', function () use ($fixture) {
  $result = (new ProcessRunner())->run([
    PHP_BINARY, $fixture->planOptions['console-entrypoint'], 'dev:plan', ...($fixture->arguments)($fixture->planOptions),
  ], $fixture->directory . '/authored', 5);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('');
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($plan['formatVersion'])->toBe(1)->and($plan['kind'])->toBe('native-development-plan')
    ->and($plan['server']['workingDirectory'])->toBe($fixture->directory . '/selected')
    ->and($plan['server']['documentRoot'])->toBe($fixture->directory . '/selected/public')
    ->and($plan['server']['argv'][0])->toBe(realpath(PHP_BINARY))
    ->and($plan['watcher']['workingDirectory'])->toBe($fixture->directory . '/authored')
    ->and($plan['watcher']['argv'])->toContain('--directory=' . $fixture->directory . '/authored', '--no-hot-reload')
    ->and($plan['server']['readiness'])->toBe([
      'path' => '/_assegai/development/reload/' . $fixture->context['sessionId'], 'sessionId' => $fixture->context['sessionId'],
      'selectionIdentity' => $fixture->context['initial']['version'], 'instanceId' => $fixture->context['instanceId'],
    ]);
  $encoded = substr($plan['server']['argv'][2], strlen('assegai.development.context='));
  $context = json_decode(base64_decode($encoded, true) ?: throw new RuntimeException('Invalid context encoding.'), true, flags: JSON_THROW_ON_ERROR);
  expect($context['applicationRoot'])->toBe($fixture->directory . '/selected')
    ->and($context['development']['initial'])->toBe($fixture->context['initial'])
    ->and($encoded)->not->toContain('=')
    ->and($plan['state']['publish']['argv'])->toBe([
      realpath(PHP_BINARY), '-d', $plan['server']['argv'][2], realpath(__DIR__ . '/../../bin/assegai-dev-server'), 'publish',
    ]);
  $roundTrip = (new ProcessRunner())->run([
    PHP_BINARY, '-d', $plan['server']['argv'][2], '-r', 'echo get_cfg_var("assegai.development.context");',
  ], $fixture->directory, 5);
  expect($roundTrip->status)->toBe(0)->and($roundTrip->stderr)->toBe('')->and($roundTrip->stdout)->toBe($encoded);
});

it('builds an IPv6 OpenSwoole launch without importing or requiring the extension in the plan process', function () use ($fixture) {
  $fixture->planOptions['runtime'] = 'openswoole';
  $fixture->planOptions['host'] = '[::1]';
  $plan = NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions));
  expect($plan['server']['documentRoot'])->toBeNull()->and($plan['server']['router'])->toBeNull()
    ->and($plan['server']['bootstrap'])->toEndWith('/bin/assegai-dev-server')
    ->and($plan['server']['argv'])->not->toContain('-S');
});

it('rejects invalid plan inputs as one bounded versioned JSON diagnostic', function (string $option, string $value) use ($fixture) {
  $fixture->planOptions[$option] = $value;
  $result = (new ProcessRunner())->run([PHP_BINARY, $fixture->planOptions['console-entrypoint'], 'dev:plan', ...($fixture->arguments)($fixture->planOptions)], $fixture->directory, 5);
  $document = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($result->status)->toBe(1)->and($result->stderr)->toBe('')
    ->and(strlen($result->stdout))->toBeLessThanOrEqual(16385)
    ->and($document['formatVersion'])->toBe(1)->and($document['kind'])->toBe('native-development-plan-error');
})->with([
  ['runtime', 'swoole'], ['host', 'bad host'], ['host', '[[::1]]'], ['port', '65536'], ['port', '1x'],
  ['authored-root', '.'], ['runtime-root', '/missing/selected'], ['format', 'jsonl'],
  ['launch-context', '{broken'], ['launch-context', '{}'], ['unknown', 'value'],
]);

it('rejects duplicate flags and missing explicit context', function () use ($fixture) {
  $arguments = ($fixture->arguments)($fixture->planOptions);
  expect(fn() => NativeDevelopmentPlan::create([...$arguments, '--runtime=php']))->toThrow(RuntimeException::class);
  unset($fixture->planOptions['launch-context']);
  expect(fn() => NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions)))->toThrow(RuntimeException::class);
});

it('requires the same token characters for session and instance identities as Core', function () use ($fixture) {
  foreach (['sessionId', 'instanceId'] as $key) {
    $context = $fixture->context;
    $context[$key] = str_repeat('a', 16) . '.invalid';
    $fixture->planOptions['launch-context'] = json_encode($context, JSON_THROW_ON_ERROR);
    expect(fn() => NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions)))->toThrow(RuntimeException::class, 'launch IDs');
  }
});

it('requires a selected public directory and rejects an escaping public symlink', function () use ($fixture) {
  rmdir($fixture->directory . '/selected/public');
  expect(fn() => NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions)))->toThrow(RuntimeException::class);
  if (PHP_OS_FAMILY === 'Windows') {
    return;
  }
  symlink($fixture->directory . '/authored', $fixture->directory . '/selected/public');
  expect(fn() => NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions)))->toThrow(RuntimeException::class);
});

it('preserves disabled and absent Web Component configuration without starting a watcher', function () use ($fixture) {
  foreach (['{}', '{"webComponents":{"enabled":false}}'] as $config) {
    file_put_contents($fixture->directory . '/authored/assegai.json', $config);
    $plan = NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions));
    expect($plan['watcher'])->toBeNull();
  }
});

it('removes API export side effects from launch preparation even when authored configuration requests export on serve', function () use ($fixture) {
  file_put_contents($fixture->directory . '/authored/assegai.json', '{"apiDocs":{"exportOnServe":true}}');
  $plan = NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions));
  expect($plan['preparation'])->toBe([])
    ->and(file_exists($fixture->directory . '/state/openapi.json'))->toBeFalse();
  $fixture->planOptions['api-export'] = $fixture->directory . '/state/openapi.json';
  expect(fn() => NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions)))->toThrow(RuntimeException::class, 'recognized');
});

it('plans an explicit browser request without opening a browser', function () use ($fixture) {
  if (PHP_OS_FAMILY !== 'Darwin') {
    \PHPUnit\Framework\TestCase::markTestSkipped('Uses the installed macOS browser opener; other platforms need their own process fixture.');
  }
  $fixture->planOptions['open'] = '1';
  $plan = NativeDevelopmentPlan::create(($fixture->arguments)($fixture->planOptions));
  expect($plan['browser']['argv'])->toBe(['/usr/bin/open', 'http://127.0.0.1:5050'])
    ->and($plan['browser']['workingDirectory'])->toBe($fixture->directory . '/authored');
});
