<?php

namespace Assegai\Console\Core\Packages;

use Assegai\Console\Releases\BundledRelease;

class FirstPartyPackageCatalog
{
  private const PACKAGE_VENDOR = 'assegaiphp';

  /** @return array<string, string> Reviewed public-module recommendations for the coordinated release. */
  public static function getRecommendedConstraints(): array
  {
    return static::recommendedConstraints();
  }

  /** @return array<string, string> Reviewed public-module recommendations for the coordinated release.
   * @deprecated Use getRecommendedConstraints(). Scheduled for removal in 0.13.0.
   */
  public static function recommendedConstraints(): array
  {
    return BundledRelease::getInventory()->getRecommendedConstraints();
  }

  /** Use caret notation in project manifests while retaining the reviewed minor range. */
  public static function formatProjectConstraint(string $constraint): string
  {
    return static::projectConstraint($constraint);
  }

  /** Use caret notation in project manifests while retaining the reviewed minor range.
   * @deprecated Use formatProjectConstraint(). Scheduled for removal in 0.13.0.
   */
  public static function projectConstraint(string $constraint): string
  {
    if (preg_match('/\A~((\d+)\.(\d+)\.\d+)\z/', $constraint, $version) !== 1) {
      return $constraint;
    }

    [, $minimum, $major, $minor] = $version;
    if ($major === '0') {
      return $minor === '0' ? '^0.0 >=' . $minimum : '^' . $minimum;
    }

    return sprintf('^%s <%s.%d', $minimum, $major, $minor + 1);
  }

  /**
   * @return array{packageName: string, constraint: string}|null
   */
  public static function resolve(string $requestedPackage): ?array
  {
    $packageName = self::normalizePackageName($requestedPackage);

    $constraints = self::getRecommendedConstraints();
    if ($packageName === null || !isset($constraints[$packageName])) {
      return null;
    }

    return [
      'packageName' => $packageName,
      'constraint' => $constraints[$packageName],
    ];
  }

  private static function normalizePackageName(string $requestedPackage): ?string
  {
    $requestedPackage = strtolower(trim($requestedPackage));

    if (preg_match('/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/D', $requestedPackage) === 1) {
      return self::PACKAGE_VENDOR . '/' . $requestedPackage;
    }

    if (preg_match('/^' . self::PACKAGE_VENDOR . '\/[a-z0-9]+(?:[._-][a-z0-9]+)*$/D', $requestedPackage) === 1) {
      return $requestedPackage;
    }

    return null;
  }
}
