<?php

namespace Assegai\Console\Commands\Api;

use Assegai\Console\Api\WorkspaceApiBridge;
use Assegai\Console\Api\ApiFormat;
use Assegai\Console\Core\ProjectCompiler;
use Assegai\Console\Util\Inspector;
use Assegai\Console\Util\Path;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
  name: 'api:export',
  description: 'Export generated API metadata into other formats.',
)]
class ApiExport extends Command
{
  public function configure(): void
  {
    $this
      ->addArgument('format', InputArgument::REQUIRED, 'The export format. Supported values: openapi, postman, typescript.')
      ->addOption('directory', 'd', InputOption::VALUE_REQUIRED, 'The workspace directory.', getcwd())
      ->addOption('compiler', null, InputOption::VALUE_REQUIRED, 'Read the selected API export using this absolute ++PHP compiler script.')
      ->addOption('output', 'o', InputOption::VALUE_REQUIRED, 'The output filename.', null);
  }

  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $workspace = Path::normalize((string) ($input->getOption('directory') ?: getcwd() ?: ''));
    $format = ApiFormat::tryFrom(strtolower(trim((string) $input->getArgument('format'))));
    $inspector = new Inspector($input, $output);

    if (!$inspector->isValidWorkspace($workspace)) {
      $output->writeln('<error>This is not a valid Assegai workspace.</error>');
      return Command::FAILURE;
    }

    if ($format === null) {
      $output->writeln('<error>Unsupported export format. Supported values: openapi, postman, typescript.</error>');
      return Command::FAILURE;
    }

    try {
      $compiler = $input->getOption('compiler');
      if ($compiler !== null) {
        if (!is_string($compiler)) {
          throw new RuntimeException('--compiler must identify an absolute compiler script.');
        }
        $encoded = (new ProjectCompiler($compiler))->readSelectedApiExport($workspace, $format)->contents;
        if ($format === ApiFormat::OpenApi && $input->getOption('output') === null) {
          $output->write($encoded, options: OutputInterface::OUTPUT_RAW);
          return Command::SUCCESS;
        }
      } else {
        $bridge = new WorkspaceApiBridge($workspace);
        $document = $bridge->generateOpenApiDocument();
        $payload = match ($format) {
          ApiFormat::Postman => $bridge->generatePostmanCollection($document),
          ApiFormat::TypeScript => $bridge->generateTypeScriptClient($document),
          ApiFormat::OpenApi => $document,
        };
        $encoded = is_string($payload)
          ? (str_ends_with($payload, PHP_EOL) ? $payload : $payload . PHP_EOL)
          : json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
      }
      $outputFile = $this->resolveOutputFile(
        $workspace,
        (string) ($input->getOption('output') ?: $format->getDefaultOutput())
      );

      if (!is_dir(dirname($outputFile)) && !mkdir(dirname($outputFile), 0775, true) && !is_dir(dirname($outputFile))) {
        throw new RuntimeException('Failed to create the output directory.');
      }

      if (false === file_put_contents($outputFile, $encoded)) {
        throw new RuntimeException('Failed to write the exported API artifact.');
      }

      $output->writeln('<info>CREATE</info> ' . $outputFile);

      return Command::SUCCESS;
    } catch (RuntimeException | \JsonException $exception) {
      $output->writeln('<error>' . $exception->getMessage() . '</error>');
      return Command::FAILURE;
    }
  }

  private function resolveOutputFile(string $workspace, string $output): string
  {
    if (str_starts_with($output, '/')) {
      return Path::normalize($output);
    }

    return Path::join($workspace, $output);
  }
}
