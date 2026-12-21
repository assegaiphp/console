<?php

namespace Assegai\Console\Commands\Migration;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Core\Database\Traits\DatabaseNameValidatorTrait;
use Assegai\Console\Core\Migrations\Interfaces\MigrationRunnerInterface;
use Assegai\Console\Core\Migrations\Interfaces\MigratorInterface;
use Assegai\Console\Core\Migrations\MariaDbDatabaseMigrator;
use Assegai\Console\Core\Migrations\MsSqlDatabaseMigrator;
use Assegai\Console\Core\Migrations\MySQLDatabaseMigrator;
use Assegai\Console\Core\Migrations\PostgreSQLDatabaseMigrator;
use Assegai\Console\Core\Migrations\SQLiteDatabaseMigrator;
use Assegai\Console\Util\Config\AppConfig;
use Assegai\Console\Util\Enumerations\ParameterKey;
use Assegai\Console\Util\Inspector;
use Assegai\Console\Util\Path;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use function Laravel\Prompts\select;

#[AsCommand(
    name: 'migration:down',
    description: 'Rollback the migrations',
    aliases: ['m:down', 'migration:rollback', 'migrate:down']
)]
class MigrationDown extends Command
{
  use DatabaseNameValidatorTrait;

  /**
   * @inheritDoc
   */
  public function configure(): void
  {
    $this
      ->addArgument(ParameterKey::DB_NAME->value, InputArgument::REQUIRED, 'The database to rollback the migrations on')
      ->addOption(ParameterKey::DB_TYPE->value, ParameterKey::DB_TYPE->getShortName(), InputArgument::OPTIONAL, 'The type of the database', DEFAULT_DATABASE_TYPE)
      ->addOption('steps', 's', InputArgument::OPTIONAL, 'The number of migrations to rollback', 1)
      ->addOption(DatabaseType::MYSQL->value, null, InputOption::VALUE_NONE, 'Run the migrations on a MySQL database')
      ->addOption(DatabaseType::MARIADB->value, null, InputOption::VALUE_NONE, 'Run the migrations on a MariaDB database')
      ->addOption(DatabaseType::POSTGRESQL->value, null, InputOption::VALUE_NONE, 'Run the migrations on a PostgreSQL database')
      ->addOption(DatabaseType::SQLITE->value, null, InputOption::VALUE_NONE, 'Run the migrations on a SQLite database')
      ->addOption(DatabaseType::MSSQL->value, null, InputOption::VALUE_NONE, 'Run the migrations on an MSSQL database');
  }

  /**
   * @inheritDoc
   * @noinspection DuplicatedCode
   */
  public function execute(InputInterface $input, OutputInterface $output): int
  {
    $inspector = new Inspector($input, $output);
    $workingDirectory = getcwd() ?: '';
    $appConfig = new AppConfig($input, $output);

    if (Command::SUCCESS !== $appConfig->load()) {
      $output->writeln('<error>Failed to load the configuration file</error>');
      return Command::FAILURE;
    }

    if ($inspector->isNotAValidWorkspace($workingDirectory)) {
      $output->writeln("<error>Invalid workspace.</error>\n");
      return Command::FAILURE;
    }

    $databaseType = get_datasource_type($input, $output);

    if (! $databaseType || ! DatabaseType::isValid($databaseType)) {
      $databaseTypes = DatabaseType::toArray();
      $configuredTypes = array_keys($appConfig->get('databases', []));
      $databaseTypes = array_intersect($databaseTypes, $configuredTypes);
      $databaseTypeChoices = array_values($databaseTypes);

      $databaseType = select('Select the type of the database', $databaseTypeChoices);
    }

    $databaseType = DatabaseType::tryFrom($databaseType);

    if (! $databaseType) {
      $output->writeln("<error>Invalid database type</error>\n");
      return Command::FAILURE;
    }

    $dbName = get_datasource_name($input, $output, $databaseType->value);

    if (! $dbName) {
      /** @var array<int|string, string> $databaseChoices */
      $databaseChoices = array_keys($appConfig->get("databases.$databaseType->value", []));
      $dbName = select("<info>?</info> Which <question>$databaseType->value</question> database do you want to run the migrations on? ", $databaseChoices);
    }

    if (! is_string($dbName)) {
      $output->writeln("<error>Invalid database name</error>\n");
      return Command::FAILURE;
    }

    if (! $this->isValidDbName($dbName, $databaseType->value, $input, $output)) {
      $output->writeln("<error>Invalid database name</error>\n");
      return Command::FAILURE;
    }

    $migrationsDirectory = Path::join($workingDirectory, 'migrations', $databaseType->value, $dbName);

    if (! file_exists($migrationsDirectory)) {
      $output->writeln("<error>Migrations directory does not exist</error>\n");
      return Command::FAILURE;
    }

    $migrator = $this->createMigrator($databaseType, $dbName, $input, $output);

    $numberOfRollbacks = $input->getOption('steps');

    if (! is_numeric($numberOfRollbacks)) {
      $numberOfRollbacks = null;
    } else {
      $numberOfRollbacks = (int) $numberOfRollbacks;
    }

    if ($numberOfRollbacks < 0) {
      $numberOfRollbacks = null;
    }

    $numberOfSuccessfulRollbacks = $migrator instanceof MigrationRunnerInterface
      ? $migrator->rollbackMigrations($numberOfRollbacks)
      : $migrator->down($numberOfRollbacks);

    if (false === $numberOfSuccessfulRollbacks) {
      $output->writeln("<error>Failed to roll back the migrations</error>\n");
      return Command::FAILURE;
    }

    if ($numberOfSuccessfulRollbacks === 0) {
      return Command::SUCCESS;
    }

    $output->writeln(" <info>Successfully rolled back $numberOfSuccessfulRollbacks migrations</info>\n");
    return Command::SUCCESS;
  }

  /**
   * @return class-string<MigratorInterface>
   */
  protected function getMigratorClass(DatabaseType $databaseType): string
  {
    return match ($databaseType) {
      DatabaseType::MYSQL => MySQLDatabaseMigrator::class,
      DatabaseType::MARIADB => MariaDbDatabaseMigrator::class,
      DatabaseType::POSTGRESQL => PostgreSQLDatabaseMigrator::class,
      DatabaseType::SQLITE => SQLiteDatabaseMigrator::class,
      DatabaseType::MSSQL => MsSqlDatabaseMigrator::class,
    };
  }

  protected function createMigrator(
    DatabaseType $databaseType,
    string $dbName,
    InputInterface $input,
    OutputInterface $output,
  ): MigratorInterface {
    /** @var class-string<MigratorInterface> $migratorClass */
    $migratorClass = $this->getMigratorClass($databaseType);

    return new $migratorClass($dbName, $input, $output);
  }
}
