<?php

namespace Assegai\Console\Util;

use Assegai\Console\Core\SourceLayout;
use Composer\Semver\Constraint\Constraint;
use Composer\Semver\Constraint\ConstraintInterface;
use Composer\Semver\Intervals;
use Composer\Semver\VersionParser;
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

  public static function resolveVendorDirectory(string $workspace): string
  {
    return static::vendorDirectory($workspace);
  }

  /** @deprecated Use resolveVendorDirectory(). Scheduled for removal in 0.13.0. */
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

  public static function resolveAutoloadFile(string $workspace): string
  {
    return static::autoloadFile($workspace);
  }

  /** @deprecated Use resolveAutoloadFile(). Scheduled for removal in 0.13.0. */
  public static function autoloadFile(string $workspace): string
  {
    return Path::join(self::resolveVendorDirectory($workspace), 'autoload.php');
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
   * Preserve existing support by default; plan upgrades or an actual minimum only with explicit intent.
   *
   * @param array<string, mixed> $composerConfig
   * @return array<string, mixed>
   */
  public static function ensureRecommendedRequirement(
    array $composerConfig,
    string $packageName,
    string $recommendedConstraint,
    string $section = 'require',
    RequirementIntent $intent = RequirementIntent::PreserveSupport,
  ): array {
    $requirements = $composerConfig[$section] ?? [];

    if (! is_array($requirements)) {
      $requirements = [];
    }

    $existingConstraint = $requirements[$packageName] ?? null;

    if ($existingConstraint === null) {
      return self::ensureRequirement($composerConfig, $packageName, $recommendedConstraint, $section);
    }

    if (!is_string($existingConstraint) || trim($existingConstraint) === '') {
      throw new RuntimeException("Please correct the invalid $packageName constraint in $section before updating.");
    }

    try {
      $existing = self::parseRequirement($existingConstraint, bounded: false);
      $recommended = self::parseRequirement($recommendedConstraint, bounded: false);
      if ($intent === RequirementIntent::PreserveSupport) { return $composerConfig; }
      if (Intervals::isSubsetOf($existing, $recommended)
        || Intervals::isSubsetOf($existing, new Constraint('>=', $recommended->getUpperBound()->getVersion()))) {
        return $composerConfig;
      }
      if (Intervals::isSubsetOf($recommended, $existing)) {
        if ($intent === RequirementIntent::EnforceMinimum && $existing->getLowerBound()->compareTo($recommended->getLowerBound(), '<')) {
          return self::ensureRequirement($composerConfig, $packageName, $recommendedConstraint, $section);
        }
        return $composerConfig;
      }
      if (Intervals::isSubsetOf($existing, new Constraint('<', $recommended->getLowerBound()->getVersion()))) {
        return self::ensureRequirement($composerConfig, $packageName, $recommendedConstraint, $section);
      }
    } catch (\UnexpectedValueException | \InvalidArgumentException $error) {
      throw new RuntimeException("Please correct the $packageName constraint before updating: " . $error->getMessage(), previous: $error);
    }
    throw new RuntimeException("Please review the custom $packageName constraint '$existingConstraint' against '$recommendedConstraint'. The update cannot change it without broadening or downgrading it.");
  }

  /** Parse numeric support; qualification additionally requires finite bounds. */
  public static function parseRequirement(string $constraint, bool $bounded = true): ConstraintInterface
  {
    if ($constraint === '' || strlen($constraint) > 1024 || preg_match('/@(?!stable\b)|-(?:dev|alpha|beta|rc)/i', $constraint)) {
      throw new \InvalidArgumentException('Please review the unsupported requirement or development stability flag.');
    }
    $range = (new VersionParser())->parseConstraints($constraint);
    $intervals = Intervals::get($range);
    if ($intervals['numeric'] === [] || $intervals['branches']['names'] !== [] || $intervals['branches']['exclude']
      || ($bounded && $range->getUpperBound()->isPositiveInfinity())) {
      throw new \InvalidArgumentException('Please review the unsupported development, empty or unbounded requirement.');
    }
    return $range;
  }

  public static function removesSupport(string $before, string $after): bool
  {
    return !Intervals::isSubsetOf(self::parseRequirement($before, bounded: false), self::parseRequirement($after, bounded: false));
  }
}
