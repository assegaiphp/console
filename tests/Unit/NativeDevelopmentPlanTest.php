<?php

use Assegai\Console\Development\NativeDevelopmentPlan;
use Assegai\Console\Util\ProcessRunner;

beforeEach(function () {
  $this->directory = sys_get_temp_dir() . '/assegai-native-plan-' . bin2hex(random_bytes(8));
  mkdir($this->directory . '/authored/vendor', 0755, true);
  mkdir($this->directory . '/selected/public', 0755, true);
  mkdir($this->directory . '/state');
  $this->directory = realpath($this->directory);
  file_put_contents($this->directory . '/authored/vendor/autoload.php', '<?php throw new RuntimeException("Workspace autoload must not run.");');
  file_put_contents($this->directory . '/selected/app.php', '<?php throw new RuntimeException("Selected application must not run.");');
  file_put_contents($this->directory . '/authored/assegai.json', '{"webComponents":{"enabled":true}}');
  $this->context = [
    'applicationId' => 'test-app', 'sessionId' => str_repeat('s', 32), 'instanceId' => str_repeat('i', 32),
    'stateFile' => 'development/reload.json', 'initial' => ['version' => 'sha256:' . str_repeat('a', 64), 'bundles' => []],
  ];
  $this->planOptions = [
    'authored-root' => $this->directory . '/authored', 'runtime-root' => $this->directory . '/selected',
    'php' => PHP_BINARY, 'runtime' => 'php', 'host' => '127.0.0.1', 'port' => '5050',
    'console-entrypoint' => realpath(__DIR__ . '/../../bin/assegai'),
    'launch-context' => json_encode($this->context, JSON_THROW_ON_ERROR), 'format' => 'json',
    'development-receipt' => $this->directory . '/state/wc-success.json',
  ];
  $this->arguments = static fn(array $options): array => array_map(
    static fn(string $name, string $value): string => '--' . $name . '=' . $value,
    array_keys($options), array_values($options),
  );
});

afterEach(function () {
  $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($items as $item) {
    if ($item->isDir() && !$item->isLink()) {
      rmdir($item->getPathname());
    } else {
      unlink($item->getPathname());
    }
  }
  rmdir($this->directory);
});

it('queries a selected native plan without discovering workspace or application dependencies', function () {
  $result = (new ProcessRunner())->run([
    PHP_BINARY, $this->planOptions['console-entrypoint'], 'dev:plan', ...($this->arguments)($this->planOptions),
  ], $this->directory . '/authored', 5);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('');
  $plan = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($plan['formatVersion'])->toBe(1)->and($plan['kind'])->toBe('native-development-plan')
    ->and($plan['server']['workingDirectory'])->toBe($this->directory . '/selected')
    ->and($plan['server']['documentRoot'])->toBe($this->directory . '/selected/public')
    ->and($plan['server']['argv'][0])->toBe(realpath(PHP_BINARY))
    ->and($plan['watcher']['workingDirectory'])->toBe($this->directory . '/authored')
    ->and($plan['watcher']['argv'])->toContain('--directory=' . $this->directory . '/authored', '--no-hot-reload')
    ->and($plan['server']['readiness'])->toBe([
      'path' => '/_assegai/development/reload/' . $this->context['sessionId'], 'sessionId' => $this->context['sessionId'],
      'selectionIdentity' => $this->context['initial']['version'], 'instanceId' => $this->context['instanceId'],
    ]);
  $encoded = substr($plan['server']['argv'][2], strlen('assegai.development.context='));
  $context = json_decode(base64_decode($encoded, true), true, flags: JSON_THROW_ON_ERROR);
  expect($context['applicationRoot'])->toBe($this->directory . '/selected')
    ->and($context['development']['initial'])->toBe($this->context['initial'])
    ->and($encoded)->not->toContain('=')
    ->and($plan['state']['publish']['argv'])->toBe([
      realpath(PHP_BINARY), '-d', $plan['server']['argv'][2], realpath(__DIR__ . '/../../bin/assegai-dev-server'), 'publish',
    ]);
  $roundTrip = (new ProcessRunner())->run([
    PHP_BINARY, '-d', $plan['server']['argv'][2], '-r', 'echo get_cfg_var("assegai.development.context");',
  ], $this->directory, 5);
  expect($roundTrip->status)->toBe(0)->and($roundTrip->stderr)->toBe('')->and($roundTrip->stdout)->toBe($encoded);
});

it('builds an IPv6 OpenSwoole launch without importing or requiring the extension in the plan process', function () {
  $this->planOptions['runtime'] = 'openswoole';
  $this->planOptions['host'] = '[::1]';
  $plan = NativeDevelopmentPlan::create(($this->arguments)($this->planOptions));
  expect($plan['server']['documentRoot'])->toBeNull()->and($plan['server']['router'])->toBeNull()
    ->and($plan['server']['bootstrap'])->toEndWith('/bin/assegai-dev-server')
    ->and($plan['server']['argv'])->not->toContain('-S');
});

it('rejects invalid plan inputs as one bounded versioned JSON diagnostic', function (string $option, string $value) {
  $this->planOptions[$option] = $value;
  $result = (new ProcessRunner())->run([PHP_BINARY, $this->planOptions['console-entrypoint'], 'dev:plan', ...($this->arguments)($this->planOptions)], $this->directory, 5);
  $document = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($result->status)->toBe(1)->and($result->stderr)->toBe('')
    ->and(strlen($result->stdout))->toBeLessThanOrEqual(16385)
    ->and($document['formatVersion'])->toBe(1)->and($document['kind'])->toBe('native-development-plan-error');
})->with([
  ['runtime', 'swoole'], ['host', 'bad host'], ['host', '[[::1]]'], ['port', '65536'], ['port', '1x'],
  ['authored-root', '.'], ['runtime-root', '/missing/selected'], ['format', 'jsonl'],
  ['launch-context', '{broken'], ['launch-context', '{}'], ['unknown', 'value'],
]);

it('rejects duplicate flags and missing explicit context', function () {
  $arguments = ($this->arguments)($this->planOptions);
  expect(fn() => NativeDevelopmentPlan::create([...$arguments, '--runtime=php']))->toThrow(RuntimeException::class);
  unset($this->planOptions['launch-context']);
  expect(fn() => NativeDevelopmentPlan::create(($this->arguments)($this->planOptions)))->toThrow(RuntimeException::class);
});

it('requires the same token characters for session and instance identities as Core', function () {
  foreach (['sessionId', 'instanceId'] as $key) {
    $context = $this->context;
    $context[$key] = str_repeat('a', 16) . '.invalid';
    $this->planOptions['launch-context'] = json_encode($context, JSON_THROW_ON_ERROR);
    expect(fn() => NativeDevelopmentPlan::create(($this->arguments)($this->planOptions)))->toThrow(RuntimeException::class, 'launch IDs');
  }
});

it('requires a selected public directory and rejects an escaping public symlink', function () {
  rmdir($this->directory . '/selected/public');
  expect(fn() => NativeDevelopmentPlan::create(($this->arguments)($this->planOptions)))->toThrow(RuntimeException::class);
  if (PHP_OS_FAMILY === 'Windows') {
    return;
  }
  symlink($this->directory . '/authored', $this->directory . '/selected/public');
  expect(fn() => NativeDevelopmentPlan::create(($this->arguments)($this->planOptions)))->toThrow(RuntimeException::class);
});

it('preserves disabled and absent Web Component configuration without starting a watcher', function () {
  foreach (['{}', '{"webComponents":{"enabled":false}}'] as $config) {
    file_put_contents($this->directory . '/authored/assegai.json', $config);
    $plan = NativeDevelopmentPlan::create(($this->arguments)($this->planOptions));
    expect($plan['watcher'])->toBeNull();
  }
});

it('removes API export side effects from launch preparation even when authored configuration requests export on serve', function () {
  file_put_contents($this->directory . '/authored/assegai.json', '{"apiDocs":{"exportOnServe":true}}');
  $plan = NativeDevelopmentPlan::create(($this->arguments)($this->planOptions));
  expect($plan['preparation'])->toBe([])
    ->and(file_exists($this->directory . '/state/openapi.json'))->toBeFalse();
  $this->planOptions['api-export'] = $this->directory . '/state/openapi.json';
  expect(fn() => NativeDevelopmentPlan::create(($this->arguments)($this->planOptions)))->toThrow(RuntimeException::class, 'recognized');
});

it('plans an explicit browser request without opening a browser', function () {
  if (PHP_OS_FAMILY !== 'Darwin') {
    $this->markTestSkipped('Uses the installed macOS browser opener; other platforms need their own process fixture.');
  }
  $this->planOptions['open'] = '1';
  $plan = NativeDevelopmentPlan::create(($this->arguments)($this->planOptions));
  expect($plan['browser']['argv'])->toBe(['/usr/bin/open', 'http://127.0.0.1:5050'])
    ->and($plan['browser']['workingDirectory'])->toBe($this->directory . '/authored');
});
