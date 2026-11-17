<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

use Assegai\Console\Util\ComposerManifest;
use Assegai\Console\Util\Path;
use RuntimeException;

/** Explicit frontend locations. The engine owns saved configuration, input identities and session storage. */
final readonly class CompiledDevelopmentOptions
{
  public function __construct(
    public string $workspace,
    public string $state,
    public string $environment,
    public string $composer,
    public string $generationParent,
    public ?int $buildTimeout = null,
  ) {
    self::canonical($workspace, directory: true);
    self::canonical($state, directory: true);
    self::canonical($generationParent, directory: true);
    self::canonical($environment);
    self::canonical($composer);
    $secrets = dirname($environment);
    self::canonical($secrets, directory: true);
    foreach ([$generationParent, $secrets] as $private) {
      $mode = @fileperms($private);
      if ($mode === false || ($mode & 0077) !== 0) {
        throw new RuntimeException('Compiled development requires private existing generation and environment directories; permissions were not changed.');
      }
    }
    $secret = @lstat($environment);
    if ($secret === false || $secret['nlink'] !== 1 || ($secret['mode'] & 0077) !== 0
      || $secret['size'] > 1048576 || !is_readable($environment)) {
      throw new RuntimeException('--environment must identify a readable private independent file within one MiB.');
    }
    if (!is_readable($composer) || !is_writable($state) || !is_writable($generationParent)) {
      throw new RuntimeException('Compiled development requires readable Composer and writable state/generation locations.');
    }
    $roots = [$workspace, $state, $secrets, $generationParent];
    foreach ($roots as $index => $left) {
      foreach (array_slice($roots, $index + 1) as $right) {
        if (self::overlaps($left, $right)) {
          throw new RuntimeException('Authored files, state, secrets and worker generations require disjoint development locations.');
        }
      }
    }
    $vendor = ComposerManifest::vendorDirectory($workspace);
    foreach ([$state, $secrets, $generationParent] as $path) {
      if (self::overlaps($path, $vendor)) {
        throw new RuntimeException('Compiled development storage cannot overlap installed dependencies.');
      }
    }
    if ($buildTimeout !== null && ($buildTimeout < 1 || $buildTimeout > 600)) {
      throw new RuntimeException('--build-timeout must be between 1 and 600 seconds.');
    }
  }

  /** @return non-empty-list<string> */
  public function arguments(): array
  {
    $arguments = ['--state=' . $this->state, '--environment=' . $this->environment,
      '--composer=' . $this->composer, '--generation-parent=' . $this->generationParent];
    if ($this->buildTimeout !== null) $arguments[] = '--build-timeout=' . $this->buildTimeout;
    return $arguments;
  }

  private static function canonical(string $path, bool $directory = false): void
  {
    if ($path === '' || strlen($path) > 4096 || preg_match('/[\x00-\x1f\x7f]/', $path)
      || preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $path) !== 1) {
      throw new RuntimeException('Compiled development paths must be explicit existing canonical absolute locations without links.');
    }
    $real = realpath($path);
    if ($real === false
      || Path::normalize($real) !== $path || is_link($path) || ($directory ? !is_dir($path) : !is_file($path))) {
      throw new RuntimeException('Compiled development paths must be explicit existing canonical absolute locations without links.');
    }
  }

  private static function overlaps(string $left, string $right): bool
  {
    $left = rtrim(Path::normalize($left), '/');
    $right = rtrim(Path::normalize($right), '/');
    if (PHP_OS_FAMILY === 'Windows') { $left = strtolower($left); $right = strtolower($right); }
    return $left === $right || str_starts_with($left, $right . '/') || str_starts_with($right, $left . '/');
  }
}
