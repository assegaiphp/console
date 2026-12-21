<?php

namespace Assegai\Console\Core\Schematics\Traits;

use Assegai\Console\Core\Formatting\InlineAttributePropertiesFormatter;
use Assegai\Console\Core\Formatting\StackedAttributePropertiesFormatter;
use Assegai\Console\Util\Path;
use Symfony\Component\Console\Command\Command;

trait SchematicModuleManagementTrait
{
  /**
   * For the AppModule.php file update.
   *
   * @return array{use: ?string[], declarations: ?string[], providers: ?string[], controllers: ?string[], imports: ?string[], exports: ?string[], config: ?string[]} The array of statements for the AppModule.php file
   */
  public function getModuleUpdates(): array
  {
    return [
      'use' => [],
      'declarations' => [],
      'providers' => [],
      'controllers' => [],
      'imports' => [],
      'exports' => [],
      'config' => [],
    ];
  }

  /**
   * Retrieve the nearest module filename if it exists.
   *
   * @return false|string The nearest module filename, or false if not found
   */
  private function getLocalModuleFilename(): false|string
  {
    return $this->getSourceLayout()->findNearestModule(
      dirname($this->getFilePath()),
      $this->getClassName(),
    ) ?? false;
  }

  /**
   * Update the local module file.
   *
   * @param string $localModuleFilename The local module filename
   * @param array{use: ?string[], declarations: ?string[], providers: ?string[], controllers: ?string[], imports: ?string[], exports: ?string[], config: ?string[]} $props
   * @return int The status of the update
   */
  protected function updateLocalModule(
    string $localModuleFilename,
    array $props
  ): int
  {
    return $this->runModuleUpdateInWorkspace(
      fn(): int => update_module_file($props, $localModuleFilename, $this->output)
    );
  }

  /**
   * Update the AppModule.php file.
   *
   * @param array{use?: ?string[], declarations?: ?string[], providers?: ?string[], controllers?: ?string[], imports?: ?string[], exports?: ?string[], config?: ?string[]} $props
   * @return int The status of the update.
   */
  protected function updateAppModule(
    array $props = [
      'use' => [],
      'declarations' => [],
      'providers' => [],
      'controllers' => [],
      'imports' => [],
      'exports' => [],
      'config' => [],
    ]
  ): int
  {
    return $this->runModuleUpdateInWorkspace(
      fn(): int => update_module_file($props, output: $this->output)
    );
  }

  /**
   * @param callable(): int $update
   */
  private function runModuleUpdateInWorkspace(callable $update): int
  {
    $previousWorkingDirectory = getcwd();

    if (!@chdir($this->path)) {
      $this->output->writeln("<error>Failed to enter the workspace directory: $this->path</error>");
      return Command::FAILURE;
    }

    try {
      return $update();
    } finally {
      if ($previousWorkingDirectory !== false) {
        chdir($previousWorkingDirectory);
      }
    }
  }
}
