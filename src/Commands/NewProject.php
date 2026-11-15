<?php

namespace Assegai\Console\Commands;

use Assegai\Console\Core\WorkspaceManager;
use Assegai\Console\Core\ProjectCompiler;
use Assegai\Console\Core\Schematics\Enumerations\ProjectLanguage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
  name: 'new',
  description: 'Creates a new project',
  aliases: ['n']
)]
class NewProject extends Command
{
  /**
   * @inheritDoc
   */
  public function configure(): void
  {
    $this->addArgument('name', InputArgument::OPTIONAL, 'The name of the project');
    $this
      ->addOption('directory', 'd', InputOption::VALUE_REQUIRED, 'The path to create the project in', getcwd() ?: '.')
      ->addOption('language', null, InputOption::VALUE_REQUIRED, 'The authored source language: php or ppphp.', 'php')
      ->addOption('compiler', null, InputOption::VALUE_REQUIRED, 'Absolute path to a local ++PHP PHP script supporting managed framework setup (required for ppphp).')
      ->addOption('skip-git', 'g', InputOption::VALUE_NONE, 'Skip git repository initialization');
  }

  /**
   * @inheritDoc
   */
  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $projectName = $input->getArgument('name');
    $projectDirectory = $input->getOption('directory');

    $languageValue = $input->getOption('language');
    $language = is_string($languageValue) ? ProjectLanguage::tryFrom($languageValue) : null;
    $compilerPath = $input->getOption('compiler');
    if ($language === null || ($projectName !== null && !is_string($projectName)) || !is_string($projectDirectory)) {
      $output->writeln('<error>Specify a valid project name, directory and language (php or ppphp).</error>');
      return Command::INVALID;
    }
    $compiler = null;
    try {
      if ($language === ProjectLanguage::PPPHP) {
        if (!is_string($compilerPath) || $compilerPath === '') {
          throw new \RuntimeException('Creating a ++PHP project requires an explicit local --compiler path.');
        }
        $compiler = new ProjectCompiler($compilerPath);
        $compiler->assertSupported(getcwd() ?: '.');
      } elseif ($compilerPath !== null) {
        throw new \RuntimeException('--compiler requires --language=ppphp.');
      }
    } catch (\RuntimeException $error) {
      $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
      return Command::INVALID;
    }
    $workspaceManager = $this->createWorkspaceManager($input, $output);

    if ($errorCode = $workspaceManager->init($projectName, $projectDirectory, $language)) {
      $output->writeln('<error>Failed to create project.</error>');
      return $errorCode;
    }

    $projectPath = $workspaceManager->getProjectPath() ?? '';

    $output->writeln('');
    if ($errorCode = $workspaceManager->install()) {
      $output->writeln('<error>Failed to install project.</error>');
      return $errorCode;
    }

    if ($compiler !== null) {
      $output->writeln('<info>Initializing and building the ++PHP project...</info>');
      try {
        $compiler->prepare($projectPath);
        if ($workspaceManager->refreshAutoload() !== Command::SUCCESS) {
          return Command::FAILURE;
        }
        $compiler->verifyFinalBuild($projectPath);
      } catch (\RuntimeException $error) {
        $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
        return Command::FAILURE;
      }
    }

    $output->writeln('');
    $this->printSuccessMessage($output, $projectPath);
    return Command::SUCCESS;
  }

  protected function createWorkspaceManager(InputInterface $input, OutputInterface $output): WorkspaceManager
  {
    $formatter = $this->getHelper('formatter');
    $questionHelper = $this->getHelper('question');
    if (!$formatter instanceof FormatterHelper || !$questionHelper instanceof QuestionHelper) {
      throw new \LogicException('Project creation requires the standard console helpers.');
    }
    return new WorkspaceManager($input, $output, $formatter, $questionHelper);
  }

  /**
   * Print the success message.
   *
   * @param OutputInterface $output The output interface.
   * @param string $projectPath The created project path.
   */
  private function printSuccessMessage(OutputInterface $output, string $projectPath): void
  {
    $displayPath = $projectPath;
    $workingDirectory = getcwd() ?: '';

    if ($workingDirectory && dirname($projectPath) === $workingDirectory) {
      $displayPath = basename($projectPath);
    }

    $quotedDisplayPath = escapeshellarg($displayPath);
    $guideLink = 'https://assegaiphp.com/guide';
    $supportLink = 'https://assegaiphp.com/support';

    $output->writeln([
      "",
      '<info>Project ready.</info>',
      '',
      "Created <info>$displayPath</info>",
      '',
      'Next:',
      "<fg=gray>$ cd $quotedDisplayPath</>",
      '<fg=gray>$ assegai serve</>',
      '',
      "Guide:   <href=$guideLink>$guideLink</>",
      "Support: <href=$supportLink>$supportLink</>",
      "Donate:  <href=" . DONATION_LINK . '>' . DONATION_LINK . '</>',
      '',
    ]);
  }
}
