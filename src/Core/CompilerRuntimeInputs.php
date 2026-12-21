<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

use Assegai\Console\Util\ComposerManifest;
use Assegai\Console\Util\Path;
use RuntimeException;

/** Read-only structural checks shared by explicit compiler launches. The engine authenticates runtime ownership. */
final readonly class CompilerRuntimeInputs
{
  public function __construct(public string $workspace, public string $environment, public string $composer)
  {
    self::requireCanonical($workspace, directory: true);
    self::requireCanonical($environment);
    self::requireCanonical($composer);
    $secrets = dirname($environment);
    self::requireCanonical($secrets, directory: true);
    $mode = @fileperms($secrets);
    $file = @lstat($environment);
    if ($mode === false || ($mode & 0077) !== 0 || $file === false || $file['nlink'] !== 1
      || ($file['mode'] & 0077) !== 0 || $file['size'] > 1048576 || !is_readable($environment)) {
      throw new RuntimeException('--environment requires a private existing directory and a readable private independent file within one MiB; permissions were not changed.');
    }
    if (!is_readable($composer)) throw new RuntimeException('--composer requires a readable PHP entrypoint.');
    if (self::overlaps($secrets, $workspace) || self::overlaps($secrets, ComposerManifest::resolveVendorDirectory($workspace))) {
      throw new RuntimeException('The explicit environment directory must be separate from authored files and installed dependencies.');
    }
  }

  public static function requireCanonical(string $path, bool $directory = false): void
  {
    if ($path === '' || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path)
      || !Path::isAbsolute($path)) throw new RuntimeException('Compiler paths must be explicit existing canonical absolute locations without links.');
    clearstatcache(true, $path);
    $real = realpath($path);
    if ($real === false || Path::normalize($real) !== $path || is_link($path)
      || ($directory ? !is_dir($path) : !is_file($path))) {
      throw new RuntimeException('Compiler paths must be explicit existing canonical absolute locations without links.');
    }
  }

  public static function overlaps(string $left, string $right): bool
  {
    $left = rtrim(Path::normalize($left), '/');
    $right = rtrim(Path::normalize($right), '/');
    if (PHP_OS_FAMILY === 'Windows') { $left = strtolower($left); $right = strtolower($right); }
    return $left === $right || str_starts_with($left, $right . '/') || str_starts_with($right, $left . '/');
  }
}
