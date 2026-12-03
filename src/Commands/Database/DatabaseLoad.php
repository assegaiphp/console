<?php

namespace Assegai\Console\Commands\Database;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Core\Database\PostgreSqlConnectionString;
use Assegai\Console\Core\Database\SQLiteDatabase;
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
      if ($type === DatabaseType::SQLITE->value) {
        $source = $config->dataSource();
        $command = $this->buildSqliteLoadCommand(
          SQLiteDatabase::normalizePath((string) ($source['path'] ?? DEFAULT_SQLITE_PATH)), $file,
        );
      } else {
        ['host' => $host, 'port' => $port, 'username' => $user, 'password' => $password, 'database' => $name]
          = $config->sqlConnection();
        $command = match (DatabaseType::from($type)) {
          DatabaseType::MYSQL => $this->buildMySqlLoadCommand('mysql', $host, $port, $user, $password, $name, $file),
          DatabaseType::MARIADB => $this->buildMySqlLoadCommand(
            is_installed('mariadb') ? 'mariadb' : 'mysql', $host, $port, $user, $password, $name, $file,
          ),
          DatabaseType::POSTGRESQL => $this->buildPostgreSqlLoadCommand($host, $port, $user, $password, $name, $file),
          DatabaseType::MSSQL => $this->buildMsSqlLoadCommand($host, $port, $user, $password, $name, $file),
          DatabaseType::SQLITE => throw new \LogicException('SQLite import is handled by the file-based client.'),
        };
      }
    } catch (\InvalidArgumentException|\RuntimeException $error) {
      $output->writeln($error->getMessage(), OutputInterface::OUTPUT_RAW);
      return Command::FAILURE;
    }

    if (false === exec($command, $commandOutput, $exitCode) || $exitCode !== 0) {
      $output->writeln('<error>Failed to load the schema.sql file</error>');
      return Command::FAILURE;
    }

    $output->writeln('<info>Schema.sql file loaded successfully</info>');
    return Command::SUCCESS;
  }

  protected function buildMySqlLoadCommand(
    string $binary,
    string $host,
    int $port,
    string $user,
    string $password,
    string $database,
    string $file,
  ): string {
    return $binary . ' ' .
      '-u ' . escapeshellarg($user) . ' ' .
      '-h ' . escapeshellarg($host) . ' ' .
      '-P ' . escapeshellarg((string) $port) . ' ' .
      ($password === '' ? '--skip-password' : '--password=' . escapeshellarg($password)) . ' ' .
      '--database=' . escapeshellarg($database) . ' ' .
      '< ' . escapeshellarg($file);
  }

  protected function buildPostgreSqlLoadCommand(
    string $host,
    int $port,
    string $user,
    string $password,
    string $database,
    string $file,
  ): string {
    return 'PGPASSWORD=' . escapeshellarg($password) . ' ' .
      'psql --no-psqlrc --no-password --set=ON_ERROR_STOP=1 ' .
      '-U ' . escapeshellarg($user) . ' ' .
      '-h ' . escapeshellarg($host) . ' ' .
      '-p ' . escapeshellarg((string) $port) . ' ' .
      '--dbname=' . escapeshellarg('dbname=' . PostgreSqlConnectionString::literal($database)) . ' ' .
      '< ' . escapeshellarg($file);
  }

  protected function buildSqliteLoadCommand(string $path, string $file): string
  {
    return 'sqlite3 -bail ' . escapeshellarg($path) . ' < ' . escapeshellarg($file);
  }

  protected function buildMsSqlLoadCommand(
    string $host,
    int $port,
    string $user,
    string $password,
    string $database,
    string $file,
  ): string {
    return 'sqlcmd ' .
      '-S ' . escapeshellarg($host . ',' . $port) . ' ' .
      '-U ' . escapeshellarg($user) . ' ' .
      '-P ' . escapeshellarg($password) . ' ' .
      '-C -b ' .
      '-d ' . escapeshellarg($database) . ' ' .
      '-i ' . escapeshellarg($file);
  }
}
