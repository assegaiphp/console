<?php

declare(strict_types=1);

namespace Assegai\Console\Testing;

use Assegai\Console\Core\SourceLayout;
use Assegai\Console\Util\Path;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/NativeTestRunner.php';
require_once __DIR__ . '/NativeTestSelection.php';
require_once __DIR__ . '/../Core/SourceLayout.php';
require_once __DIR__ . '/../Util/Path.php';

/** Native command/selection metadata only. The shared engine owns PHPUnit/Pest XML and cache policy. */
final class NativeTestPlan
{
  private const array OPTIONS = ['runtime-root', 'php', 'composer', 'console-entrypoint', 'format'];
  private const int MAX_BYTES = 16384;

  /** @param list<string> $arguments */
  public static function run(array $arguments): int
  {
    try {
      $json = json_encode(self::create($arguments), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
      if (strlen($json) > self::MAX_BYTES) {
        throw new RuntimeException('The native test plan exceeds its sixteen-KiB bound.');
      }
      $status = 0;
    } catch (Throwable $error) {
      $json = json_encode(['formatVersion' => 2, 'kind' => 'native-test-plan-error', 'framework' => 'assegai',
        'message' => substr($error->getMessage(), 0, 2048)], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      $status = 1;
    }
    echo $json, PHP_EOL;
    return $status;
  }

  /** @param list<string> $arguments
   * @return array{formatVersion: int, kind: string, framework: string, command: array{argv: list<string>, workingDirectory: string}, runner: array{tool: string, entrypoint: string, configuration: string, protectedPaths: list<string>}, inputHashes: array<string, string>}
   */
  public static function create(array $arguments): array
  {
    $options = self::options($arguments);
    $root = self::canonical($options['runtime-root'], directory: true);
    $selection = new NativeTestSelection($root);
    $php = self::canonical($options['php']);
    if (!is_executable($php) || $php !== Path::normalize((string) realpath(PHP_BINARY))) {
      throw new RuntimeException('--php must identify the PHP executable running this query.');
    }
    $entrypoint = self::canonical($options['console-entrypoint']);
    if ($entrypoint !== Path::normalize((string) realpath(__DIR__ . '/../../bin/assegai'))) {
      throw new RuntimeException('--console-entrypoint must identify this Console installation.');
    }
    $composer = self::canonical($options['composer']);
    $hashes = [];
    self::hashInput($composer, $hashes, 16777216, independent: false);
    foreach ([$entrypoint, __FILE__, __DIR__ . '/NativeTestRunner.php', __DIR__ . '/NativeTestSelection.php',
      __DIR__ . '/../Core/SourceLayout.php', __DIR__ . '/../Util/Path.php'] as $file) {
      self::hashInput(self::canonical($file), $hashes);
    }
    $manifest = self::json($root . '/composer.json', $hashes);
    $scripts = $manifest['scripts'] ?? [];
    if (!is_array($scripts)) throw new RuntimeException('Composer scripts must be an object.');
    $script = $scripts['test'] ?? null;
    $scriptPath = is_string($script) ? (str_starts_with($script, '@php ') ? substr($script, 5) : $script) : '';
    $config = $manifest['config'] ?? [];
    if (!is_array($config)) {
      throw new RuntimeException('Composer config must be an object.');
    }
    $vendor = self::canonical(self::contained($root, $config['vendor-dir'] ?? 'vendor'), directory: true);
    $bin = self::contained($root, $config['bin-dir'] ?? substr($vendor, strlen($root) + 1) . '/bin');
    $runner = null;
    foreach (NativeTestRunner::cases() as $candidate) {
      $relative = substr($bin, strlen($root) + 1) . '/' . $candidate->value;
      if (is_string($script) && preg_match('~\A[\p{L}\p{N}\p{M}_./:-]+\z~u', $scriptPath) === 1
        && in_array($script, [$relative, '@php ' . $relative, $bin . '/' . $candidate->value, '@php ' . $bin . '/' . $candidate->value], true)) {
        $runner = $candidate;
        self::readInput($bin . '/' . $candidate->value, $hashes);
        break;
      }
    }
    if ($runner === null) {
      throw new RuntimeException('Isolated test planning requires a literal configured bin-dir/pest or bin-dir/phpunit Composer test script, optionally prefixed by @php; other scripts require native command qualification.');
    }

    // Native project ownership is additive to the shared inspector's Composer/XML source policy.
    $roots = ['app', 'src', 'tests', 'config', 'public'];
    if ($selection->projectConfiguration !== null) {
      $project = self::json($selection->projectConfiguration, $hashes);
      $sourceRoot = $project['sourceRoot'] ?? 'src';
      if (!is_string($sourceRoot)) throw new RuntimeException('Authored sourceRoot must be a string.');
      $sourceRoot = rtrim($sourceRoot, '/');
      SourceLayout::validateRelativePath($sourceRoot);
      $roots[] = $sourceRoot;
    }
    $protected = array_values(array_unique(array_map(static fn(string $path): string => self::contained($root, $path), $roots)));
    self::readInput($selection->configuration, $hashes);
    foreach ($hashes as $file => $hash) {
      $current = [];
      self::readInput($file, $current, $file === $composer ? 16777216 : 1048576, independent: $file !== $composer);
      if ($current[$file] !== $hash) throw new RuntimeException('Native test metadata changed during the query.');
    }
    $selection->verify();
    ksort($hashes, SORT_STRING);
    return ['formatVersion' => 2, 'kind' => 'native-test-plan', 'framework' => 'assegai',
      'command' => ['argv' => [$php, $composer, 'test', '--ansi'], 'workingDirectory' => $root],
      'runner' => ['tool' => $runner->value, 'entrypoint' => $bin . '/' . $runner->value,
        'configuration' => $selection->configuration, 'protectedPaths' => $protected], 'inputHashes' => $hashes];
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
      if (!str_starts_with($parts[0], '--') || !in_array($name, self::OPTIONS, true) || count($parts) !== 2
        || $parts[1] === '' || isset($options[$name]) || strlen($argument) > self::MAX_BYTES || preg_match('/[\x00-\x1f\x7f]/', $argument)) {
        throw new RuntimeException('test:plan requires unique recognized bounded --name=value options.');
      }
      $options[$name] = $parts[1];
    }
    if (array_diff(self::OPTIONS, array_keys($options)) || ($options['format'] ?? null) !== 'json') {
      throw new RuntimeException('test:plan requires every option and --format=json.');
    }
    return $options;
  }

  private static function canonical(string $path, bool $directory = false): string
  {
    if ($path === '' || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path)) {
      throw new RuntimeException('Native test inputs require bounded control-free local paths.');
    }
    $normalized = Path::normalize($path);
    $real = realpath($path);
    if (preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $path) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $path)
      || str_contains($path, '://') || $real === false || Path::normalize($real) !== $normalized || is_link($path)
      || ($directory ? !is_dir($path) : !is_file($path))) {
      throw new RuntimeException('Native test inputs require canonical absolute paths without symbolic links.');
    }
    return $normalized;
  }

  private static function contained(string $root, mixed $value): string
  {
    if (!is_string($value) || $value === '' || str_contains($value, '://') || preg_match('/[\x00-\x1f\x7f]/', $value)) {
      throw new RuntimeException('Native test paths must be nonempty local paths.');
    }
    $path = Path::normalize(preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $value) ? $value : $root . '/' . $value);
    if (!str_starts_with($path, $root . '/')) {
      throw new RuntimeException('Native test files and declared sources must be contained in the disposable application.');
    }
    return $path;
  }

  /** @param array<string, string> $hashes
   * @param int<1, 16777216> $limit
   */
  private static function hashInput(string $file, array &$hashes, int $limit = 1048576, bool $independent = true): void
  {
    self::readInput($file, $hashes, $limit, $independent);
  }

  /** @param array<string, string> $hashes
   * @param int<1, 16777216> $limit
   */
  private static function readInput(string $file, array &$hashes, int $limit = 1048576, bool $independent = true): string
  {
    clearstatcache(true, $file);
    $file = self::canonical($file);
    $stat = lstat($file);
    if ($stat === false || $stat['size'] > $limit || ($independent && $stat['nlink'] !== 1) || !is_readable($file)
    ) {
      throw new RuntimeException('Native test metadata must be bounded independent readable regular files.');
    }
    $contents = file_get_contents($file, length: $limit + 1);
    clearstatcache(true, $file);
    $after = lstat($file);
    if ($contents === false || strlen($contents) > $limit || $after === false
      || $after['dev'] !== $stat['dev'] || $after['ino'] !== $stat['ino'] || $after['nlink'] !== $stat['nlink']
      || $after['size'] !== strlen($contents) || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']
      || $after['mode'] !== $stat['mode'] || $after['ctime'] !== $stat['ctime']) {
      throw new RuntimeException('Native test metadata changed while being read.');
    }
    $hashes[$file] = hash('sha256', $contents);
    return $contents;
  }

  /** @param array<string, string> $hashes
   * @return array<mixed>
   */
  private static function json(string $file, array &$hashes): array
  {
    $value = json_decode(self::readInput($file, $hashes), true, 32, JSON_THROW_ON_ERROR);
    if (!is_array($value)) throw new RuntimeException('Native test metadata must be a JSON object or package list.');
    return $value;
  }
}
