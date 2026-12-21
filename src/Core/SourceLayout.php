<?php

namespace Assegai\Console\Core;

use Assegai\Console\Core\Schematics\Enumerations\ProjectLanguage;
use Assegai\Console\Util\ComposerManifest;
use Assegai\Console\Util\Path;
use RuntimeException;

/** Authored source locations remain independent of emitted Composer mappings. */
final class SourceLayout
{
  public string $sourceDirectory {
    get => Path::join($this->workspace, $this->sourceRoot);
  }

  public function __construct(
    public private(set) string $workspace,
    public private(set) string $sourceRoot = 'src',
    public private(set) string $namespace = DEFAULT_NAMESPACE,
    public private(set) ProjectLanguage $language = ProjectLanguage::PHP,
  ) {
    $this->workspace = realpath($workspace) ?: Path::normalize($workspace);
    self::validateRelativePath($sourceRoot);
    if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $namespace) !== 1) {
      throw new RuntimeException('The authored source namespace must be a valid namespace.');
    }
  }

  public static function load(string $workspace, ?string $language = null, string $namespaceFallback = DEFAULT_NAMESPACE): self
  {
    $filename = Path::join($workspace, 'assegai.json');
    $config = is_file($filename) ? json_decode(file_get_contents($filename) ?: '', true, flags: JSON_THROW_ON_ERROR) : [];
    if (!is_array($config)) {
      throw new RuntimeException('assegai.json must contain an object.');
    }

    $sourceRoot = $config['sourceRoot'] ?? 'src';
    $namespace = $config['sourceNamespace'] ?? null;
    $configuredLanguage = $language ?? $config['language'] ?? 'php';
    if (!is_string($sourceRoot) || ($namespace !== null && !is_string($namespace)) || !is_string($configuredLanguage)) {
      throw new RuntimeException('Authored sourceRoot, sourceNamespace and language must be strings.');
    }
    $sourceRoot = rtrim($sourceRoot, '/');
    $selectedLanguage = ProjectLanguage::tryFrom($configuredLanguage);
    if ($selectedLanguage === null) {
      throw new RuntimeException('Supported source languages: php, ppphp.');
    }

    if ($namespace === null && is_file(Path::join($workspace, 'composer.json'))) {
      try {
        $manifest = ComposerManifest::load($workspace);
      } catch (RuntimeException) {
        $manifest = [];
      }
      $mappings = $manifest['autoload']['psr-4'] ?? [];
      if (is_array($mappings)) {
        foreach ($mappings as $candidate => $paths) {
          if (is_string($candidate) && (is_string($paths) || is_array($paths)) && in_array($sourceRoot, array_map(
            static fn(mixed $path): string => is_string($path) ? Path::normalize($path) : '',
            is_array($paths) ? $paths : [$paths],
          ), true)) {
            $namespace = rtrim($candidate, '\\');
            break;
          }
        }
      }
    }

    if ($namespace === null && $selectedLanguage === ProjectLanguage::PPPHP) {
      throw new RuntimeException('Set sourceNamespace in assegai.json before generating ++PHP with projected Composer mappings.');
    }
    return new self($workspace, $sourceRoot, $namespace ?? $namespaceFallback, $selectedLanguage);
  }

  public static function validateRelativePath(string $path): void
  {
    if ($path === '' || preg_match('~[\\\\:\x00-\x1f\x7f]~', $path) || str_starts_with($path, '/')) {
      throw new RuntimeException('Source paths must be contained, relative paths.');
    }
    foreach (explode('/', $path) as $segment) {
      if ($segment === '' || $segment === '.' || $segment === '..') {
        throw new RuntimeException('Source paths must not contain empty or dot segments.');
      }
    }
  }

  /** Reject escapes and linked ancestors before creating authored files. */
  public function resolveDestination(string $relativePath): string
  {
    return $this->destination($relativePath);
  }

  /** Reject escapes and linked ancestors before creating authored files.
   * @deprecated Use resolveDestination(). Scheduled for removal in 0.13.0.
   */
  public function destination(string $relativePath): string
  {
    self::validateRelativePath($relativePath);
    $path = $this->workspace;
    foreach (explode('/', $relativePath) as $segment) {
      $path = Path::join($path, $segment);
      if (is_link($path)) {
        throw new RuntimeException('Authored output must not traverse symbolic links: ' . $relativePath);
      }
    }
    return $path;
  }

  public function resolveOutputPath(string $relativePath): string
  {
    return $this->outputPath($relativePath);
  }

  /** @deprecated Use resolveOutputPath(). Scheduled for removal in 0.13.0. */
  public function outputPath(string $relativePath): string
  {
    $path = $this->resolveDestination($relativePath);
    $extension = pathinfo($path, PATHINFO_EXTENSION);
    if (in_array($extension, ['php', 'ppphp'], true)) {
      $alternative = substr($path, 0, -strlen($extension)) . ($extension === 'php' ? 'ppphp' : 'php');
      if (file_exists($alternative) || is_link($alternative)) {
        throw new RuntimeException('An authored source with the other language extension already exists: ' . $relativePath);
      }
    }
    return $path;
  }

  /** Resolve an authored class without consulting projected runtime autoloading. */
  public function findClassFile(string $class): ?string
  {
    return $this->classFile($class);
  }

  /** Resolve an authored class without consulting projected runtime autoloading.
   * @deprecated Use findClassFile(). Scheduled for removal in 0.13.0.
   */
  public function classFile(string $class): ?string
  {
    $prefix = $this->namespace . '\\';
    if (!str_starts_with($class, $prefix)) {
      return null;
    }
    return $this->findSourceFile(str_replace('\\', '/', substr($class, strlen($prefix))));
  }

  public function findSourceFile(string $relativeName): ?string
  {
    $relativeName = preg_replace('/\.(?:php|ppphp)$/D', '', $relativeName) ?? $relativeName;
    self::validateRelativePath($relativeName);
    $matches = [];
    foreach (['.php', '.ppphp'] as $extension) {
      $candidate = $this->resolveDestination($this->sourceRoot . '/' . $relativeName . $extension);
      if (is_file($candidate)) {
        $matches[] = $candidate;
      }
    }
    if (count($matches) > 1) {
      throw new RuntimeException('Ambiguous authored class: both .php and .ppphp files exist for ' . $relativeName . '.');
    }
    return $matches[0] ?? null;
  }

  public function findNearestModule(string $directory, ?string $exclude = null): ?string
  {
    return $this->nearestModule($directory, $exclude);
  }

  /** @deprecated Use findNearestModule(). Scheduled for removal in 0.13.0. */
  public function nearestModule(string $directory, ?string $exclude = null): ?string
  {
    $root = $this->sourceDirectory;
    while ($directory === $root || str_starts_with($directory, $root . '/')) {
      $entries = is_dir($directory) ? scandir($directory) : [];
      if ($entries === false) {
        throw new RuntimeException('Cannot scan authored directory: ' . $directory);
      }
      $modules = array_values(array_filter($entries, static fn(string $file): bool =>
        preg_match('/Module\.(?:php|ppphp)$/D', $file) === 1 && pathinfo($file, PATHINFO_FILENAME) !== $exclude
      ));
      sort($modules);
      foreach ($modules as $module) {
        $relativeName = substr(Path::join($directory, pathinfo($module, PATHINFO_FILENAME)), strlen($root) + 1);
        $this->findSourceFile($relativeName);
      }
      $preferred = basename($directory) . 'Module';
      foreach ($modules as $module) {
        if (pathinfo($module, PATHINFO_FILENAME) === $preferred) {
          return substr(Path::join($directory, $module), strlen($root) + 1);
        }
      }
      if ($modules !== []) {
        return substr(Path::join($directory, $modules[0]), strlen($root) + 1);
      }
      if ($directory === $root) {
        break;
      }
      $directory = dirname($directory);
    }
    return null;
  }
}
