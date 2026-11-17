<?php

declare(strict_types=1);

namespace Assegai\Console\Testing;

use Assegai\Console\Util\Path;
use DOMDocument;
use DOMXPath;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/NativeTestRunner.php';
require_once __DIR__ . '/../Util/Path.php';

/** Data-only native test ownership. The shared engine authenticates and executes the disposable application. */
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
      $json = json_encode(['formatVersion' => 1, 'kind' => 'native-test-plan-error', 'framework' => 'assegai',
        'message' => substr($error->getMessage(), 0, 2048)], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      $status = 1;
    }
    echo $json, PHP_EOL;
    return $status;
  }

  /** @param list<string> $arguments
   * @return array{formatVersion: int, kind: string, framework: string, command: array{argv: list<string>, workingDirectory: string}, mutableCachePaths: list<string>, inputHashes: array<string, string>}
   */
  public static function create(array $arguments): array
  {
    $options = self::options($arguments);
    $root = self::canonical($options['runtime-root'], directory: true);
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
    foreach ([$entrypoint, __FILE__, __DIR__ . '/NativeTestRunner.php', __DIR__ . '/../Util/Path.php'] as $file) {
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
      throw new RuntimeException('Isolated test planning requires a literal configured bin-dir/pest or bin-dir/phpunit Composer test script, optionally prefixed by @php; other scripts have unqualified cache ownership.');
    }

    $installed = self::json($vendor . '/composer/installed.json', $hashes);
    $packages = $installed['packages'] ?? $installed;
    if (!is_array($packages) || !array_is_list($packages)) {
      throw new RuntimeException('Installed Composer packages must be a list.');
    }
    $packageRoots = [];
    foreach ($packages as $package) {
      if (is_array($package) && in_array($package['name'] ?? null, ['phpunit/phpunit', $runner->package()], true)) {
        $name = $package['name'];
        $major = $name === 'pestphp/pest' ? '4' : '12';
        if (!is_string($package['version'] ?? null) || !preg_match('/\Av?' . $major . '\.\d+\.\d+\z/', $package['version'])) {
          throw new RuntimeException('Native cache ownership is qualified for Pest 4 and PHPUnit 12; this installed test runner requires separate qualification.');
        }
        if (isset($packageRoots[$name]) || !is_string($package['install-path'] ?? null) || $package['install-path'] === '') {
          throw new RuntimeException('Installed native test packages require unique explicit installation paths.');
        }
        $packageRoot = self::canonical(self::contained($root, $vendor . '/composer/' . $package['install-path']), directory: true);
        if (!str_starts_with($packageRoot, $vendor . '/')) {
          throw new RuntimeException('Native test packages must belong to the disposable vendor directory.');
        }
        $packageRoots[$name] = $packageRoot;
      }
    }
    $phpunit = $packageRoots['phpunit/phpunit'] ?? throw new RuntimeException('The native test runner requires installed PHPUnit metadata.');
    self::readInput($phpunit . '/src/TextUI/Configuration/Merger.php', $hashes);
    $pest = null;
    if ($runner === NativeTestRunner::Pest) {
      $pest = $packageRoots[$runner->package()] ?? throw new RuntimeException('The native Pest package is missing.');
      self::readInput($pest . '/src/Plugins/Cache.php', $hashes);
    }

    $xmlFile = is_file($root . '/phpunit.xml') || is_link($root . '/phpunit.xml') ? $root . '/phpunit.xml' : $root . '/phpunit.xml.dist';
    $xml = self::readInput($xmlFile, $hashes);
    if (stripos($xml, '<!DOCTYPE') !== false) {
      throw new RuntimeException('External or document-type XML declarations are unsupported in native test planning.');
    }
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
      if (!$document->loadXML($xml, LIBXML_NONET) || $document->documentElement?->tagName !== 'phpunit') {
        throw new RuntimeException('The native PHPUnit configuration is invalid.');
      }
    } finally {
      libxml_clear_errors();
      libxml_use_internal_errors($previous);
    }
    $configuration = $document->documentElement;
    if ($configuration->namespaceURI !== null && $configuration->namespaceURI !== '') {
      throw new RuntimeException('The PHPUnit configuration root is missing.');
    }
    if ($configuration->hasAttribute('bootstrap')) {
      self::readInput(self::contained($root, $configuration->getAttribute('bootstrap')), $hashes);
    }
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('/phpunit/php/*') ?: [] as $setting) {
      if ($setting instanceof \DOMElement && in_array(strtolower($setting->getAttribute('name')),
        ['assegai_startup', 'path', 'home', 'composer_home', 'composer_disable_network', 'phprc', 'php_ini_scan_dir',
          'auto_prepend_file', 'auto_append_file', 'opcache.enable_cli'], true)) {
        throw new RuntimeException('Project XML cannot override the isolated test startup or process selection.');
      }
    }
    if ($xpath->evaluate('count(/phpunit/logging/* | /phpunit/coverage/report/*)') !== 0.0) {
      throw new RuntimeException('Configured test report outputs need separate mutable-output ownership; they cannot be declared as caches.');
    }
    if ($configuration->hasAttribute('cacheDirectory')) {
      $cache = self::contained($root, $configuration->getAttribute('cacheDirectory'));
      self::xmlCacheOwner($root, $cache, $vendor, $manifest, $xpath, $hashes);
      self::newCache($root, $cache);
      $caches = [$cache];
    } elseif ($pest !== null) {
      // Preserve the package's sealed .temp/.gitkeep; only its new native outputs may change.
      $parent = $pest . '/.temp';
      $caches = [$parent . '/test-results', $parent . '/code-coverage'];
      foreach ($caches as $cache) self::newCache($root, $cache, $parent);
    } else {
      $caches = [$root . '/.phpunit.result.cache'];
      self::newCache($root, $caches[0]);
    }
    ksort($hashes, SORT_STRING);
    return ['formatVersion' => 1, 'kind' => 'native-test-plan', 'framework' => 'assegai',
      'command' => ['argv' => [$php, $composer, 'test', '--ansi'], 'workingDirectory' => $root],
      'mutableCachePaths' => $caches, 'inputHashes' => $hashes];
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
    if (array_diff(self::OPTIONS, array_keys($options)) || $options['format'] !== 'json') {
      throw new RuntimeException('test:plan requires every option and --format=json.');
    }
    return $options;
  }

  private static function canonical(string $path, bool $directory = false): string
  {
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
      throw new RuntimeException('Native test files and caches must be contained in the disposable application.');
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
      || $after['size'] !== strlen($contents) || $after['size'] !== $stat['size'] || $after['mtime'] !== $stat['mtime']) {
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

  private static function newCache(string $root, string $path, ?string $nativeParent = null): void
  {
    self::contained($root, $path);
    if (file_exists($path) || is_link($path)) {
      throw new RuntimeException('Native cache paths must be new and disjoint from all sealed inputs.');
    }
    $parent = dirname($path);
    while ($parent !== $root) {
      if (file_exists($parent) || is_link($parent)) {
        self::canonical($parent, directory: true);
        if ($parent !== $nativeParent) throw new RuntimeException('Native cache ownership conflicts with an existing application directory.');
        return;
      }
      $parent = dirname($parent);
    }
  }

  /** Cache directories cannot claim declared code/resource ownership, including currently absent source paths.
   * @param array<mixed> $manifest
   * @param array<string, string> $hashes
   */
  private static function xmlCacheOwner(string $root, string $cache, string $vendor, array $manifest, DOMXPath $xml, array &$hashes): void
  {
    $owners = [$vendor, $root . '/app', $root . '/src', $root . '/tests', $root . '/config'];
    foreach (['autoload', 'autoload-dev'] as $section) {
      $autoload = $manifest[$section] ?? [];
      if (!is_array($autoload)) throw new RuntimeException('Composer autoload ownership must be an object.');
      foreach (['psr-4', 'psr-0', 'classmap', 'files'] as $kind) {
        $paths = $autoload[$kind] ?? [];
        if (!is_array($paths)) throw new RuntimeException('Composer autoload paths require explicit ownership.');
        foreach ($paths as $value) {
          foreach (is_array($value) ? $value : [$value] as $path) {
            $owners[] = $path === '' || $path === '.' ? $root : self::contained($root, $path);
          }
        }
      }
    }
    if (is_file($root . '/assegai.json') || is_link($root . '/assegai.json')) {
      $project = self::json($root . '/assegai.json', $hashes);
      $owners[] = self::contained($root, $project['sourceRoot'] ?? 'src');
    }
    foreach ($xml->query('/phpunit/testsuites/testsuite/directory | /phpunit/testsuites/testsuite/file | /phpunit/source/include/directory | /phpunit/source/include/file') ?: [] as $path) {
      $owners[] = self::contained($root, trim($path->textContent));
    }
    foreach ($owners as $owner) {
      if ($cache === $owner || str_starts_with($cache, $owner . '/') || str_starts_with($owner, $cache . '/')) {
        throw new RuntimeException('Native XML cache ownership overlaps declared application code or resources.');
      }
    }
  }
}
