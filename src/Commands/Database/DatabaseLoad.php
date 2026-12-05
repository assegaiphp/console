<?php

namespace Assegai\Console\Commands\Database;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Core\Database\SchemaImporter;
use Assegai\Console\Exceptions\AssegaiConsoleException;
use Assegai\Console\Util\Config\DBConfig;
use Assegai\Console\Util\Enumerations\ParameterKey;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'database:load',
    description: 'Load a schema.sql file to the database',
    aliases: ['db:load']
)]
class DatabaseLoad extends Command
{
  public function configure(): void
  {
    $this
      ->addArgument(ParameterKey::DB_NAME->value, InputArgument::REQUIRED, 'The name of the database')
      ->addArgument('file', InputArgument::REQUIRED, 'The path to the schema.sql file')
      ->addOption(ParameterKey::DB_TYPE->value, ParameterKey::DB_TYPE->getShortName(), InputArgument::OPTIONAL, 'The type of the database', DatabaseType::MYSQL->value, DatabaseType::toArray())
      ->addOption(DatabaseType::MYSQL->value, null, InputOption::VALUE_NONE, 'Use MySQL database')
      ->addOption(DatabaseType::MARIADB->value, null, InputOption::VALUE_NONE, 'Use MariaDB database')
      ->addOption(DatabaseType::POSTGRESQL->value, null, InputOption::VALUE_NONE, 'Use PostgreSQL database')
      ->addOption(DatabaseType::SQLITE->value, null, InputOption::VALUE_NONE, 'Use SQLite database')
      ->addOption(DatabaseType::MSSQL->value, null, InputOption::VALUE_NONE, 'Use MSSQL database');
  }

  /**
   * @throws AssegaiConsoleException
   */
  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $database = (string) $input->getArgument(ParameterKey::DB_NAME->value);
    $file = realpath((string) $input->getArgument('file'));
    $type = get_datasource_type($input, $output) ?: throw new AssegaiConsoleException('Database type is not specified. Use the --db-type option to specify the database type.');

    if ($file === false || !is_file($file) || !is_readable($file)) {
      $output->writeln('<error>File not found</error>');
      return Command::FAILURE;
    }

    if (! DatabaseType::isValid($type)) {
      $output->writeln('<error>Invalid database type</error>');
      return Command::FAILURE;
    }

    $config = new DBConfig($input, $output, $database, $type);
    if (Command::SUCCESS !== $config->load()) {
      $output->writeln('<error>Failed to load the database configuration</error>');
      return Command::FAILURE;
    }

    try {
      $status = (new SchemaImporter())->import(DatabaseType::from($type), $config, $file);
    } catch (\InvalidArgumentException|\RuntimeException $error) {
      $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
      return Command::FAILURE;
    }

    if ($status !== 0) {
      $output->writeln('<error>Failed to load the schema.sql file</error>');
      return Command::FAILURE;
    }

    $output->writeln('<info>Schema.sql file loaded successfully</info>');
    return Command::SUCCESS;
  }
}
