<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

use RuntimeException;

/** Replaces this foreground CLI process; the engine owns its output, signals and child cleanup. */
final class ForegroundCompiler
{
  /** @param non-empty-list<string> $command */
  public static function run(array $command, string $workingDirectory): int
  {
    if (!function_exists('pcntl_exec')) throw new RuntimeException('This platform cannot hand foreground process ownership to the compiler.');
    $previous = getcwd();
    if (!chdir($workingDirectory)) throw new RuntimeException('Cannot enter the authored project directory.');
    try {
      $executable = array_shift($command);
      pcntl_exec($executable, $command);
      throw new RuntimeException('Cannot start the selected compiler.');
    } finally {
      if ($previous !== false) chdir($previous);
    }
  }
}
