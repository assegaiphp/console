<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

use Assegai\Console\Util\ComposerManifest;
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
    new CompilerRuntimeInputs($workspace, $environment, $composer);
    CompilerRuntimeInputs::requireCanonical($state, directory: true);
    CompilerRuntimeInputs::requireCanonical($generationParent, directory: true);
    $secrets = dirname($environment);
    foreach ([$generationParent, $secrets] as $private) {
      $mode = @fileperms($private);
      if ($mode === false || ($mode & 0077) !== 0) {
        throw new RuntimeException('Compiled development requires private existing generation and environment directories; permissions were not changed.');
      }
    }
    if (!is_writable($state) || !is_writable($generationParent)) {
      throw new RuntimeException('Compiled development requires readable Composer and writable state/generation locations.');
    }
    $roots = [$workspace, $state, $secrets, $generationParent];
    foreach ($roots as $index => $left) {
      foreach (array_slice($roots, $index + 1) as $right) {
        if (CompilerRuntimeInputs::overlaps($left, $right)) {
          throw new RuntimeException('Authored files, state, secrets and worker generations require disjoint development locations.');
        }
      }
    }
    $vendor = ComposerManifest::resolveVendorDirectory($workspace);
    foreach ([$state, $secrets, $generationParent] as $path) {
      if (CompilerRuntimeInputs::overlaps($path, $vendor)) {
        throw new RuntimeException('Compiled development storage cannot overlap installed dependencies.');
      }
    }
    if ($buildTimeout !== null && ($buildTimeout < 1 || $buildTimeout > 600)) {
      throw new RuntimeException('--build-timeout must be between 1 and 600 seconds.');
    }
  }

  /** @return non-empty-list<string> */
  public function buildArguments(): array
  {
    return $this->arguments();
  }

  /** @return non-empty-list<string>
   * @deprecated Use buildArguments(). Scheduled for removal in 0.13.0.
   */
  public function arguments(): array
  {
    $arguments = ['--state=' . $this->state, '--environment=' . $this->environment,
      '--composer=' . $this->composer, '--generation-parent=' . $this->generationParent];
    if ($this->buildTimeout !== null) $arguments[] = '--build-timeout=' . $this->buildTimeout;
    return $arguments;
  }
}
