<?php

declare(strict_types=1);

namespace Assegai\Console\Development;

use Assegai\Console\Util\BrowserCommand;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Util/BrowserCommand.php';

/** Metadata-only protocol: this file must not load Console or application dependencies. */
final class NativeDevelopmentPlan
{
  private const int MAX_BYTES = 16384;
  private const array OPTIONS = [
    'authored-root', 'runtime-root', 'php', 'runtime', 'host', 'port',
    'console-entrypoint', 'launch-context', 'development-receipt', 'format',
  ];
  private const array OPTIONAL_OPTIONS = ['open'];

  /** @param list<string> $arguments */
  public static function run(array $arguments): int
  {
    try {
      $encoded = json_encode(self::create($arguments), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      if (strlen($encoded) > self::MAX_BYTES) {
        throw new RuntimeException('The native plan exceeds 16384 bytes.');
      }
      $status = 0;
    } catch (Throwable $error) {
      $encoded = json_encode([
        'formatVersion' => 1,
        'kind' => 'native-development-plan-error',
        'framework' => 'assegai',
        'message' => substr($error->getMessage(), 0, 2048),
      ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      $status = 1;
    }
    echo $encoded, PHP_EOL;
    return $status;
  }

  /** @param list<string> $arguments
   * @return array<string, mixed>
   */
  public static function create(array $arguments): array
  {
    $options = self::options($arguments);
    $authored = self::localPath($options['authored-root'], directory: true);
    $runtimeRoot = self::localPath($options['runtime-root'], directory: true);
    $php = self::localPath($options['php']);
    if (!is_executable($php)) {
      throw new RuntimeException('--php must identify an executable PHP binary.');
    }
    $entrypoint = self::localPath($options['console-entrypoint']);
    if ($entrypoint !== realpath(__DIR__ . '/../../bin/assegai')) {
      throw new RuntimeException('--console-entrypoint must identify this Console installation.');
    }
    $runtime = $options['runtime'];
    if (!in_array($runtime, ['php', 'openswoole'], true)) {
      throw new RuntimeException('--runtime must be php or openswoole.');
    }
    $host = $options['host'];
    $ip = str_starts_with($host, '[') && str_ends_with($host, ']') ? substr($host, 1, -1) : $host;
    if ($host === '' || str_contains($host, ':') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
      || filter_var($ip, FILTER_VALIDATE_IP) === false && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
      throw new RuntimeException('--host must identify a hostname or IP address.');
    }
    if (!ctype_digit($options['port']) || strlen($options['port']) > 5 || (int) $options['port'] < 1 || (int) $options['port'] > 65535) {
      throw new RuntimeException('--port must be between 1 and 65535.');
    }
    $port = (int) $options['port'];
    $development = json_decode($options['launch-context'], true, 16, JSON_THROW_ON_ERROR);
    if (!is_array($development) || array_is_list($development)) {
      throw new RuntimeException('--launch-context must contain a development context object.');
    }
    $required = ['applicationId', 'sessionId', 'instanceId', 'stateFile', 'initial'];
    if (array_diff($required, array_keys($development))
      || array_diff(array_keys($development), [...$required, 'endpoint', 'pollIntervalMs', 'maxAgeSeconds'])) {
      throw new RuntimeException('The development context must contain only the explicit Core reload options.');
    }
    foreach (['applicationId', 'sessionId', 'instanceId'] as $key) {
      if (!is_string($development[$key] ?? null) || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $development[$key]) !== 1) {
        throw new RuntimeException('The development context requires bounded launch identities.');
      }
    }
    if (preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $development['sessionId']) !== 1
      || preg_match('/\A[A-Za-z0-9_-]{16,128}\z/', $development['instanceId']) !== 1
      || !is_string($development['stateFile']) || $development['stateFile'] === ''
      || strlen($development['stateFile']) > 1024 || str_starts_with($development['stateFile'], '/')
      || preg_match('~[\\\\:\x00-\x1f\x7f]~', $development['stateFile'])
      || array_intersect(explode('/', $development['stateFile']), ['', '.', '..'])) {
      throw new RuntimeException('The development context requires unique launch IDs and a contained relative state filename.');
    }
    foreach (['pollIntervalMs' => [250, 5000], 'maxAgeSeconds' => [1, 60]] as $key => [$minimum, $maximum]) {
      if (array_key_exists($key, $development)
        && (!is_int($development[$key]) || $development[$key] < $minimum || $development[$key] > $maximum)) {
        throw new RuntimeException('The development context polling and state lifetime are out of range.');
      }
    }
    $initial = $development['initial'] ?? null;
    if (!is_array($initial) || count($initial) !== 2 || !is_array($initial['bundles'] ?? null) || !is_string($initial['version'] ?? null)
      || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $initial['version']) !== 1) {
      throw new RuntimeException('The development context requires the selected initial version.');
    }
    foreach ($initial['bundles'] as $source => $bundle) {
      if (!is_string($source) || !is_array($bundle) || count($bundle) !== 2
        || !is_string($bundle['url'] ?? null) || !is_string($bundle['sha256'] ?? null)
        || preg_match('/\A[a-f0-9]{64}\z/', $bundle['sha256']) !== 1) {
        throw new RuntimeException('The development context requires an explicit managed bundle map.');
      }
    }
    $endpoint = $development['endpoint'] ?? '/_assegai/development/reload/' . $development['sessionId'];
    if (!is_string($endpoint) || strlen($endpoint) > 512 || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\z~', $endpoint) !== 1) {
      throw new RuntimeException('The development context requires an exact local readiness endpoint.');
    }
    $development['endpoint'] = $endpoint;
    $receipt = $options['development-receipt'];
    $receiptDirectory = self::localPath(dirname($receipt), directory: true);
    if (!str_ends_with($receipt, '.json') || is_link($receipt)
      || $receiptDirectory === $runtimeRoot || str_starts_with($receiptDirectory, $runtimeRoot . DIRECTORY_SEPARATOR)) {
      throw new RuntimeException('The development receipt must be a JSON file outside the selected application.');
    }
    $receipt = $receiptDirectory . DIRECTORY_SEPARATOR . basename($receipt);
    $project = is_file($authored . '/assegai.json') ? @file_get_contents($authored . '/assegai.json', length: 1048577) : '{}';
    if ($project === false || strlen($project) > 1048576) {
      throw new RuntimeException('The authored project metadata exceeds its size limit.');
    }
    $project = json_decode($project, true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($project)) {
      throw new RuntimeException('The authored project metadata must be an object.');
    }
    $webComponents = $project['webComponents'] ?? null;
    if ($webComponents !== null && !is_array($webComponents)) {
      throw new RuntimeException('webComponents must be an object.');
    }
    $launcher = self::localPath(__DIR__ . '/../../bin/assegai-dev-server');
    $context = json_encode([
      'formatVersion' => 1, 'runtime' => $runtime, 'host' => $ip, 'port' => $port,
      'applicationRoot' => $runtimeRoot, 'development' => $development,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($context) > self::MAX_BYTES) {
      throw new RuntimeException('The launch context exceeds 16384 bytes.');
    }
    $contextArgument = 'assegai.development.context=' . rtrim(base64_encode($context), '=');
    $argv = [$php, '-d', $contextArgument];
    $public = null;
    if ($runtime === 'php') {
      $public = self::localPath($runtimeRoot . '/public', directory: true);
      if (!str_starts_with($public, $runtimeRoot . DIRECTORY_SEPARATOR)) {
        throw new RuntimeException('The selected public directory must be contained in the selected application.');
      }
      $binding = (str_contains($ip, ':') ? '[' . $ip . ']' : $host) . ':' . $port;
      array_push($argv, '-S', $binding, '-t', $public);
    }
    $argv[] = $launcher;
    $state = [];
    foreach (['publish', 'heartbeat', 'deactivate'] as $action) {
      $state[$action] = [
        'argv' => [$php, '-d', $contextArgument, $launcher, $action],
        'workingDirectory' => $runtimeRoot,
      ];
    }
    $browser = null;
    if (isset($options['open'])) {
      if ($options['open'] !== '1') {
        throw new RuntimeException('--open must be 1 when requested.');
      }
      $uri = 'http://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $host) . ':' . $port;
      $browserArguments = BrowserCommand::buildForUri($uri);
      if ($browserArguments === null) {
        throw new RuntimeException('No supported browser opener is available for --open.');
      }
      $browser = ['argv' => $browserArguments, 'workingDirectory' => $authored];
    }
    return [
      'formatVersion' => 1,
      'kind' => 'native-development-plan',
      'framework' => 'assegai',
      'preparation' => [],
      'browser' => $browser,
      'state' => $state,
      'server' => [
        'argv' => $argv, 'workingDirectory' => $runtimeRoot,
        'documentRoot' => $public, 'bootstrap' => $runtime === 'openswoole' ? $launcher : null,
        'router' => $runtime === 'php' ? $launcher : null,
        'readiness' => [
          'path' => $endpoint, 'sessionId' => $development['sessionId'],
          'selectionIdentity' => $initial['version'], 'instanceId' => $development['instanceId'],
        ],
      ],
      'watcher' => $webComponents === null || ($webComponents['enabled'] ?? true) === false ? null : [
        'argv' => [$php, $entrypoint, 'wc:watch', '--directory=' . $authored, '--no-hot-reload',
          '--development-receipt=' . $receipt, '--session-id=' . $development['sessionId']],
        'workingDirectory' => $authored,
      ],
    ];
  }

  /** @param list<string> $arguments
   * @return array<string, string>
   */
  private static function options(array $arguments): array
  {
    $options = [];
    foreach ($arguments as $argument) {
      $parts = explode('=', $argument, 2);
      $name = substr($parts[0], 2);
      if (!str_starts_with($parts[0], '--') || !in_array($name, [...self::OPTIONS, ...self::OPTIONAL_OPTIONS], true)
        || count($parts) !== 2 || $parts[1] === '' || isset($options[$name])
        || strlen($argument) > self::MAX_BYTES || preg_match('/[\x00-\x1f\x7f]/', $argument)) {
        throw new RuntimeException('dev:plan requires unique, recognized --name=value options.');
      }
      $options[$name] = $parts[1];
    }
    if (array_diff(self::OPTIONS, array_keys($options)) || ($options['format'] ?? null) !== 'json') {
      throw new RuntimeException('dev:plan requires every native plan option and --format=json.');
    }
    return $options;
  }

  private static function localPath(string $path, bool $directory = false): string
  {
    if (preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\[^\\\\/]+[\\\\/])~', $path) !== 1
      || preg_match('/[\x00-\x1f\x7f]/', $path) || str_contains($path, '://')) {
      throw new RuntimeException('Native plan paths must be absolute local paths.');
    }
    $resolved = realpath($path);
    if ($resolved === false || !is_readable($resolved) || ($directory ? !is_dir($resolved) : !is_file($resolved))) {
      throw new RuntimeException('Native plan inputs must identify existing readable files or directories.');
    }
    return $resolved;
  }
}
