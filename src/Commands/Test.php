<?php

namespace Assegai\Console\Commands;

use Assegai\Console\Core\CompiledTestOptions;
use Assegai\Console\Core\CompilerRuntimeInputs;
use Assegai\Console\Core\ForegroundCompiler;
use Assegai\Console\Core\ProjectCompiler;
use Assegai\Console\Util\Path;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
  name: 'test',
  description: 'Run unit tests in a project.',
  aliases: ['t'],
)]
class Test extends Command
{
  /**
   * @inheritDoc
   */
  public function configure(): void
  {
    $this->setHelp("This command runs unit tests in a project. It is an alias for the assegai test runner. Once executed, it will run all tests in the project.");
    foreach (['compiler' => 'Explicit local ++PHP compiler PHP entrypoint.',
      'root' => 'Authored project root for compiled tests; defaults to the current directory.',
      'config' => 'Saved compiler configuration path for compiled tests.',
      'environment' => 'Explicit private test environment file; never inferred from production.',
      'composer' => 'Installed Composer PHP entrypoint for compiled tests.',
      'build-timeout' => 'Optional compiled build limit, 1 through 600 seconds.',
      'test-timeout' => 'Optional native test limit, 1 through 600 seconds.'] as $name => $description) {
      $this->addOption($name, null, InputOption::VALUE_REQUIRED, $description);
    }
  }

  /**
   * @inheritDoc
   */
  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $compiler = $input->getOption('compiler');
    if ($compiler !== null) return $this->runCompiledTests($compiler, $input, $output);
    foreach (['root', 'config', 'environment', 'composer', 'build-timeout', 'test-timeout'] as $name) {
      if ($input->getOption($name) !== null) {
        $output->writeln('<error>--' . $name . ' requires an explicit --compiler.</error>');
        return Command::FAILURE;
      }
    }
    $result = $this->runComposerTests();

    if ($result['stdout'] !== '') {
      $output->write($result['stdout'], false, OutputInterface::OUTPUT_RAW);
    }

    if ($result['status'] !== Command::SUCCESS) {
      if ($result['stderr'] !== '') {
        $output->write($result['stderr'], false, OutputInterface::OUTPUT_RAW);
      }

      $output->writeln('<error>Tests failed.</error>');
      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  private function runCompiledTests(mixed $compiler, InputInterface $input, OutputInterface $output): int
  {
    try {
      if (!is_string($compiler) || $compiler === '') throw new RuntimeException('--compiler requires a local PHP entrypoint.');
      $root = $input->getOption('root') ?? getcwd();
      if (!is_string($root) || $root === '' || str_contains($root, "\0")) throw new RuntimeException('--root requires an existing project directory.');
      $workspace = realpath($root);
      if ($workspace === false) throw new RuntimeException('--root requires an existing project directory.');
      $environment = $input->getOption('environment');
      $composer = $input->getOption('composer');
      $configuration = $input->getOption('config');
      if (!is_string($environment) || !is_string($composer)) throw new RuntimeException('--compiler requires explicit --environment and --composer paths.');
      if ($configuration !== null && !is_string($configuration)) throw new RuntimeException('--config requires a literal path.');
      $options = new CompiledTestOptions(new CompilerRuntimeInputs(Path::normalize($workspace), $environment, $composer),
        $configuration, $this->readLimit($input->getOption('build-timeout'), 'build-timeout'),
        $this->readLimit($input->getOption('test-timeout'), 'test-timeout'));
      $entrypoint = realpath(__DIR__ . '/../../bin/assegai');
      if ($entrypoint === false) throw new RuntimeException('Cannot identify this Console installation.');
      $command = (new ProjectCompiler($compiler))->buildTestCommand($options, $entrypoint);
      return $this->runCompilerSession($command, $options->paths->workspace);
    } catch (RuntimeException $error) {
      $output->writeln('<error>' . $error->getMessage() . '</error>');
      return Command::FAILURE;
    }
  }

  private function readLimit(mixed $value, string $name): ?int
  {
    if ($value === null) return null;
    if (!is_string($value) || strlen($value) > 3 || !ctype_digit($value) || (int) $value < 1 || (int) $value > 600) {
      throw new RuntimeException('--' . $name . ' must be a whole number from 1 through 600 seconds.');
    }
    return (int) $value;
  }

  /** @param non-empty-list<string> $command */
  protected function runCompilerSession(array $command, string $workingDirectory): int
  {
    return ForegroundCompiler::run($command, $workingDirectory);
  }

  /**
   * @return array{status: int, stdout: string, stderr: string}
   */
  protected function runComposerTests(): array
  {
    $descriptors = [
      0 => ['file', 'php://stdin', 'r'],
      1 => ['pipe', 'w'],
      2 => ['pipe', 'w'],
    ];

    $process = proc_open(
      ['composer', 'test', '--ansi'],
      $descriptors,
      $pipes,
      getcwd() ?: null
    );

    if (!is_resource($process)) {
      return [
        'status' => Command::FAILURE,
        'stdout' => '',
        'stderr' => 'Failed to start the Composer test process.' . PHP_EOL,
      ];
    }

    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);

    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);

    $status = proc_close($process);

    return [
      'status' => $status,
      'stdout' => $stdout === false ? '' : $stdout,
      'stderr' => $stderr === false ? '' : $stderr,
    ];
  }
}
