<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

use RuntimeException;

/** Native frontend inputs only. Test state and worker generations belong to the shared engine. */
final readonly class CompiledTestOptions
{
  public function __construct(public CompilerRuntimeInputs $paths, public ?string $configuration = null,
    public ?int $buildTimeout = null, public ?int $testTimeout = null)
  {
    if ($configuration !== null && ($configuration === '' || strlen($configuration) > 4096
      || preg_match('/[\x00-\x1f\x7f]/', $configuration))) {
      throw new RuntimeException('--config requires a nonempty bounded configuration path.');
    }
    foreach (['build-timeout' => $buildTimeout, 'test-timeout' => $testTimeout] as $name => $limit) {
      if ($limit !== null && ($limit < 1 || $limit > 600)) throw new RuntimeException('--' . $name . ' must be between 1 and 600 seconds.');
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
    $arguments = ['--environment=' . $this->paths->environment, '--composer=' . $this->paths->composer];
    if ($this->configuration !== null) $arguments[] = '--config=' . $this->configuration;
    if ($this->buildTimeout !== null) $arguments[] = '--build-timeout=' . $this->buildTimeout;
    if ($this->testTimeout !== null) $arguments[] = '--test-timeout=' . $this->testTimeout;
    return $arguments;
  }
}
