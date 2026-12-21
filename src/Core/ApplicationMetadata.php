<?php

namespace Assegai\Console\Core;

use Assegai\Console\Util\ComposerManifest;
use RuntimeException;

/** Explicit application identity is data; discovery never executes app.php. */
final class ApplicationMetadata
{
  public static function getRootModule(string $workspace): ?string
  {
    return static::rootModule($workspace);
  }

  /** @deprecated Use getRootModule(). Scheduled for removal in 0.13.0. */
  public static function rootModule(string $workspace): ?string
  {
    $manifest = ComposerManifest::load($workspace);
    $rootModule = $manifest['extra']['assegai']['rootModule'] ?? null;
    if ($rootModule === null) {
      return null;
    }
    if (!is_string($rootModule) || preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $rootModule) !== 1) {
      throw new RuntimeException('extra.assegai.rootModule must contain a fully qualified class name.');
    }
    return $rootModule;
  }
}
