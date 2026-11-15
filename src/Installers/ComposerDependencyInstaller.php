<?php

namespace Assegai\Console\Installers;

use Assegai\Console\Util\ProcessRunner;
use Assegai\Console\Util\ProcessResult;
use Symfony\Component\Console\Command\Command;

class ComposerDependencyInstaller extends AbstractInstaller
{

  /**
   * @inheritDoc
   */
  public function install(): int
  {
    return $this->runComposer(['install', '--ansi']);
  }

  public function refreshAutoload(): int
  {
    if ($this->runComposer(['update', '--lock', '--no-install', '--no-scripts', '--no-plugins', '--no-audit', '--no-interaction']) !== Command::SUCCESS) {
      return Command::FAILURE;
    }
    return $this->runComposer(['dump-autoload', '--no-scripts', '--no-plugins', '--no-interaction', '--ansi']);
  }

  /** @param non-empty-list<string> $arguments */
  private function runComposer(array $arguments): int
  {
    try {
      $result = $this->executeComposer($arguments);
      $this->output->write($result->stdout . $result->stderr, false, \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
      if ($result->successful) {
        return Command::SUCCESS;
      }
    } catch (\RuntimeException $error) {
      $this->output->writeln($error->getMessage(), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
    }
    $this->output->writeln('<error>The Composer operation failed.</error>');
    return Command::FAILURE;
  }

  /** @param non-empty-list<string> $arguments */
  protected function executeComposer(array $arguments): ProcessResult
  {
    return (new ProcessRunner())->run(['composer', ...$arguments], $this->projectPath, 300);
  }
}
