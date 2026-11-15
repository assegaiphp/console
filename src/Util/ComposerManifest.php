<?php

namespace Assegai\Console\Util;

use Assegai\Console\Core\SourceLayout;
use RuntimeException;

/**
 * Reads and writes a workspace composer.json manifest.
 */
class ComposerManifest
{
  /**
   * @return array<string, mixed>
   */
  public static function load(string $workspace): array
  {
    $filename = Path::join($workspace, 'composer.json');

    if (! file_exists($filename)) {
      throw new RuntimeException("composer.json not found in workspace: $workspace");
    }

    $decoded = json_decode(file_get_contents($filename) ?: '', true);

    if (! is_array($decoded)) {
      throw new RuntimeException("Failed to decode composer.json in workspace: $workspace");
    }

    return $decoded;
  }

  /**
   * @param array<string, mixed> $composerConfig
   */
  public static function save(string $workspace, array $composerConfig): bool
  {
    $filename = Path::join($workspace, 'composer.json');

    return false !== file_put_contents(
      $filename,
      json_encode($composerConfig, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL
    );
  }

  public static function resolvePsr4Namespace(string $workspace, string $fallback = 'Assegai\\App'): string
  {
    return SourceLayout::load($workspace, namespaceFallback: $fallback)->namespace;
  }

  public static function vendorDirectory(string $workspace): string
  {
    $workspace = realpath($workspace) ?: Path::normalize($workspace);
    $manifest = is_file(Path::join($workspace, 'composer.json')) ? self::load($workspace) : [];
    $config = $manifest['config'] ?? [];
    if (!is_array($config)) {
      throw new RuntimeException('Composer config must be an object.');
    }
    $directory = array_key_exists('vendor-dir', $config) ? $config['vendor-dir'] : 'vendor';
    if (!is_string($directory) || trim($directory) === '' || preg_match('/[\x00-\x1f\x7f]/', $directory)) {
      throw new RuntimeException('Composer config.vendor-dir must be a nonempty local directory path.');
    }
    $driveAbsolute = preg_match('~^[A-Za-z]:[\\\\/]~', $directory) === 1;
    if (str_contains($driveAbsolute ? substr($directory, 2) : $directory, ':')) {
      throw new RuntimeException('Composer config.vendor-dir must be a local directory path.');
    }
    $absolute = str_starts_with($directory, '/') || str_starts_with($directory, '\\\\') || $driveAbsolute;
    $directory = $absolute ? Path::normalize($directory) : Path::join($workspace, $directory);
    $directory = realpath($directory) ?: $directory;
    if ($directory === $workspace || str_starts_with($workspace . '/', rtrim($directory, '/') . '/')) {
      throw new RuntimeException('Composer vendor-dir must not be the project root or an ancestor.');
    }
    return $directory;
  }

  public static function autoloadFile(string $workspace): string
  {
    return Path::join(self::vendorDirectory($workspace), 'autoload.php');
  }

  /**
   * @param array<string, mixed> $composerConfig
   * @return array<string, mixed>
   */
  public static function ensureRequirement(
    array $composerConfig,
    string $packageName,
    string $constraint,
    string $section = 'require',
  ): array
  {
    $requirements = $composerConfig[$section] ?? [];

    if (! is_array($requirements)) {
      $requirements = [];
    }

    $requirements[$packageName] = $constraint;
    ksort($requirements);
    $composerConfig[$section] = $requirements;

    return $composerConfig;
  }

  /**
   * Ensure a package meets at least the recommended constraint without lowering newer app constraints.
   *
   * @param array<string, mixed> $composerConfig
   * @return array<string, mixed>
   */
  public static function ensureRecommendedRequirement(
    array $composerConfig,
    string $packageName,
    string $recommendedConstraint,
    string $section = 'require',
  ): array {
    $requirements = $composerConfig[$section] ?? [];

    if (! is_array($requirements)) {
      $requirements = [];
    }

    $existingConstraint = $requirements[$packageName] ?? null;

    if (! is_string($existingConstraint) || $existingConstraint === '') {
      return self::ensureRequirement($composerConfig, $packageName, $recommendedConstraint, $section);
    }

    if (self::constraintVersionCompare($existingConstraint, $recommendedConstraint) >= 0) {
      return $composerConfig;
    }

    return self::ensureRequirement($composerConfig, $packageName, $recommendedConstraint, $section);
  }

  private static function constraintVersionCompare(string $leftConstraint, string $rightConstraint): int
  {
    $leftVersion = self::extractLowestComparableVersion($leftConstraint);
    $rightVersion = self::extractLowestComparableVersion($rightConstraint);

    if ($leftVersion === null || $rightVersion === null) {
      return 1;
    }

    return version_compare($leftVersion, $rightVersion);
  }

  private static function extractLowestComparableVersion(string $constraint): ?string
  {
    if (preg_match_all('/\d+(?:\.\d+){0,2}/', $constraint, $matches) !== 1 || empty($matches[0])) {
      return null;
    }

    $versions = array_map(self::normalizeComparableVersion(...), $matches[0]);
    usort($versions, static fn(string $left, string $right): int => version_compare($left, $right));

    return $versions[0];
  }

  private static function normalizeComparableVersion(string $version): string
  {
    $parts = explode('.', $version);

    while (count($parts) < 3) {
      $parts[] = '0';
    }

    return implode('.', array_slice($parts, 0, 3));
  }
}
