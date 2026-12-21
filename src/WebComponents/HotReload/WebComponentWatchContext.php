<?php

declare(strict_types=1);

namespace Assegai\Console\WebComponents\HotReload;

use Assegai\Console\Util\Path;
use Closure;
use InvalidArgumentException;
use RuntimeException;

final class WebComponentWatchContext
{
  public const string STATE_ENV = 'ASSEGAI_WC_STATE_DIR';
  public const string LAUNCH_ENV = 'ASSEGAI_WC_HOT_RELOAD';

  public static function resolveStateDirectory(string $workspace): string
  {
    return static::stateDirectory($workspace);
  }

  /** @deprecated Use resolveStateDirectory(). Scheduled for removal in 0.13.0. */
  public static function stateDirectory(string $workspace): string
  {
    $selected = getenv(self::STATE_ENV, local_only: true);
    if ($selected !== false) {
      if (realpath($selected) !== $selected || !is_dir($selected)) {
        throw new InvalidArgumentException('The Web Component state directory must exist and be canonical.');
      }

      return $selected;
    }

    $root = realpath($workspace);
    if ($root === false) {
      throw new InvalidArgumentException('Cannot resolve the Web Component workspace.');
    }

    $directory = $root;
    foreach (['.cache', 'assegai'] as $segment) {
      $directory .= DIRECTORY_SEPARATOR . $segment;
      if (is_link($directory) || (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))
        || realpath($directory) !== $directory) {
        throw new RuntimeException('Cannot select a private Web Component state directory.');
      }
    }

    return $directory;
  }

  /** @return (Closure(?string): string)|null */
  public static function loadFilenameResolver(string $workspace): ?Closure
  {
    $autoload = Path::join($workspace, 'vendor', 'autoload.php');
    if (!is_file($autoload)) {
      return null;
    }
    require_once $autoload;

    // Core is provided by the app and may predate private browser refresh.
    $applicationPaths = 'Assegai\Core\ApplicationPaths';
    $stateFilename = ['Assegai\Core\WebComponents\WebComponentReload', 'stateFilename'];
    if (!class_exists($applicationPaths) || !is_callable($stateFilename)) {
      return null;
    }

    $paths = new $applicationPaths(applicationRoot: $workspace, stateDirectory: self::resolveStateDirectory($workspace));
    return static function (?string $group) use ($stateFilename, $paths): string {
      $filename = $stateFilename($paths, $group);
      if (!is_string($filename)) {
        throw new RuntimeException('Core did not provide a private reload marker filename.');
      }

      return $filename;
    };
  }
}
