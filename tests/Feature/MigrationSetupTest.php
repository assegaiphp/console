<?php

use Assegai\Console\Commands\Database\DatabaseLoad;
use Assegai\Console\Commands\Database\DatabaseSetup;
use Assegai\Console\Commands\Migration\MigrationDown;
use Assegai\Console\Commands\Migration\MigrationList;
use Assegai\Console\Commands\Migration\MigrationSetup;
use Assegai\Console\Commands\Migration\MigrationUp;
use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Prompts\CliPrompt;
use Assegai\Console\Util\Config\DBConfig;
use Assegai\Console\Util\Enumerations\ParameterKey;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @param array<string, array<string, mixed>> $databases
 */
function createMigrationSetupWorkspace(array $databases): string
{
  $workspace = sys_get_temp_dir() . '/' . uniqid('migration-setup-', true);

  if (! mkdir($workspace . '/config', 0755, true) && ! is_dir($workspace . '/config')) {
    throw new RuntimeException("Failed to create test workspace: $workspace");
  }

  file_put_contents($workspace . '/composer.json', json_encode([
    'autoload' => [
      'psr-4' => [
        'Acme\\BlogApi\\' => 'src/',
      ],
    ],
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
  file_put_contents($workspace . '/assegai.json', "{}\n");
  file_put_contents($workspace . '/bootstrap.php', "<?php\n");

  $config = array_to_string(['databases' => $databases]);

  if ($config === false) {
    throw new RuntimeException('Failed to create migration setup config.');
  }

  file_put_contents($workspace . '/config/secure.php', "<?php\n\nreturn $config;\n");

  return $workspace;
}

function deleteMigrationSetupWorkspace(string $directory): void
{
  if (! is_dir($directory)) {
    return;
  }

  $items = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );

  foreach ($items as $item) {
    if ($item->isDir()) {
      rmdir($item->getPathname());
      continue;
    }

    unlink($item->getPathname());
  }

  rmdir($directory);
}

function migrationSetupColumn(PDO $connection, string $sql): mixed
{
  $result = $connection->query($sql) ?: throw new RuntimeException('Could not query the migration fixture.');
  return $result->fetchColumn();
}

describe('migration:setup', function () {
  it('resolves a named SQL connection from name or its logical key only', function () {
    $workspace = createMigrationSetupWorkspace(['mariadb' => [
      'overridden' => ['name' => 'hosting_db', 'database' => 'ignored_db'],
      'fallback' => ['database' => 'ignored_db'],
      'unmapped' => ['host' => 'localhost'],
    ]]);
    $previousWorkingDirectory = getcwd() ?: throw new RuntimeException('Could not determine the test working directory.');
    try {
      chdir($workspace);
      foreach (['overridden' => 'hosting_db', 'fallback' => 'fallback', 'unmapped' => 'unmapped'] as $logical => $physical) {
        $config = new DBConfig(new ArrayInput([]), new NullOutput(), $logical, 'mariadb');
        expect($config->load())->toBe(Command::SUCCESS);
        expect($config->physicalDatabaseName())->toBe($physical);
      }
    } finally {
      chdir($previousWorkingDirectory);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('requires a configured key and sends the resolved database or file to the selected import client', function (string $type) {
    $workspace = createMigrationSetupWorkspace([$type => ['logical.key' => [
      'name' => 'physical tenant',
      'path' => 'tenant.sqlite',
    ]]]);
    $previous = getcwd() ?: throw new RuntimeException('Missing test working directory.');
    try {
      chdir($workspace);
      file_put_contents("$workspace/schema.sql", 'SELECT 1;');
      $command = new class extends DatabaseLoad {
        /** @var list<string> */
        public array $destinations = [];

        protected function buildMySqlLoadCommand(string $binary, string $host, int $port, string $user, string $password, string $database, string $file): string {
          return $this->record($database);
        }

        protected function buildPostgreSqlLoadCommand(string $host, int $port, string $user, string $password, string $database, string $file): string {
          return $this->record($database);
        }

        protected function buildSqliteLoadCommand(string $path, string $file): string {
          return $this->record($path);
        }

        protected function buildMsSqlLoadCommand(string $host, int $port, string $user, string $password, string $database, string $file): string {
          return $this->record($database);
        }

        private function record(string $destination): string {
          $this->destinations[] = $destination;
          return 'true';
        }
      };
      $test = new CommandTester($command);
      $arguments = ["--$type" => true, 'file' => "$workspace/schema.sql"];
      expect($test->execute([ParameterKey::DB_NAME->value => 'unknown', ...$arguments]))->toBe(Command::FAILURE)
        ->and($command->destinations)->toBe([])
        ->and($test->getDisplay())->toContain('Configure the');
      expect($test->execute([ParameterKey::DB_NAME->value => 'logical.key', ...$arguments]))->toBe(Command::SUCCESS)
        ->and($command->destinations)->toBe([$type === 'sqlite' ? (realpath($workspace) ?: $workspace) . '/tenant.sqlite' : 'physical tenant']);
    } finally {
      chdir($previous);
      deleteMigrationSetupWorkspace($workspace);
    }
  })->with(['mysql', 'mariadb', 'pgsql', 'mssql', 'sqlite']);

  it('uses the logical migration directory and physical MySQL-family database for setup, up, list and down', function (string $type) {
    $port = filter_var(getenv('ASSEGAI_TEST_MARIADB_PORT'), FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 1024, 'max_range' => 65535],
    ]);
    $password = getenv('ASSEGAI_TEST_MARIADB_PASSWORD');
    if (!is_int($port) || $port === 3306 || $password === false || $password === '' || !in_array('mysql', PDO::getAvailableDrivers(), true)) {
      \PHPUnit\Framework\TestCase::markTestSkipped('Requires an isolated loopback MariaDB server and the assegai_test fixture account.');
    }

    $suffix = bin2hex(random_bytes(6));
    $logical = "assegai_logical_$suffix";
    $dsn = "mysql:host=127.0.0.1;port=$port";
    $admin = new PDO($dsn, 'assegai_test', $password);
    $drifted = "assegai_retarget_$suffix";
    $class = $type === 'mysql' ? \Assegai\Console\Core\Database\MySQLDatabase::class
      : \Assegai\Console\Core\Database\MariaDbDatabase::class;
    $previousWorkingDirectory = getcwd() ?: throw new RuntimeException('Could not determine the test working directory.');
    $arguments = [ParameterKey::DB_NAME->value => $logical, "--$type" => true];
    $run = static function (Command $command, array $options = []) use ($arguments): string {
      $tester = new CommandTester($command);
      $status = $tester->execute([...$arguments, ...$options], ['interactive' => false]);
      expect($tester->getDisplay())->not->toContain('Failed');
      expect($status)->toBe(Command::SUCCESS);
      return $tester->getDisplay();
    };


    foreach (['staging', 'production'] as $environment) {
      $physical = "assegai_{$environment}_$suffix";
      $workspace = createMigrationSetupWorkspace([$type => [$logical => [
        'host' => '127.0.0.1',
        'port' => $port,
        'user' => 'assegai_test',
        'password' => $password,
        'name' => $physical,
      ]]]);

      try {
        chdir($workspace);
        $run(new DatabaseSetup());
        $run(new MigrationSetup());
        $directories = $workspace . "/migrations/$type";
        expect(is_dir("$directories/$physical"))->toBeFalse();
        $migration = "$directories/$logical/20261202000000_create_fixtures";
        expect(mkdir($migration))->toBeTrue();
        file_put_contents("$migration/up.sql", 'CREATE TABLE fixtures (id INT PRIMARY KEY);');
        file_put_contents("$migration/down.sql", 'DROP TABLE fixtures;');

        $run(new MigrationUp());
        $connected = new PDO($dsn . ";dbname=$physical", 'assegai_test', $password);
        expect(migrationSetupColumn($connected, 'SELECT COUNT(*) FROM fixtures'))->toEqual(0);
        expect(migrationSetupColumn($connected, 'SELECT migration FROM __migrations'))->toBe('20261202000000_create_fixtures');
        expect($run(new MigrationList(), ['--executed' => true]))->toContain('Create Fixtures');
        $run(new MigrationDown());
        expect(migrationSetupColumn($connected, 'SHOW TABLES LIKE "fixtures"'))->toBeFalse();
        expect(migrationSetupColumn($connected, 'SELECT COUNT(*) FROM __migrations'))->toEqual(0);
        if (getenv('ASSEGAI_TEST_DATABASE_LOAD_CLIENTS') === '1') {
          file_put_contents($workspace . '/schema.sql', 'CREATE TABLE loaded_fixture (id INT PRIMARY KEY);');
          $run(new DatabaseLoad(), ['file' => $workspace . '/schema.sql']);
          expect(migrationSetupColumn($connected, 'SHOW TABLES LIKE "loaded_fixture"'))->toBe('loaded_fixture');
        }
        $logicalExists = $admin->prepare('SELECT COUNT(*) FROM information_schema.schemata WHERE schema_name = ?');
        $logicalExists->execute([$logical]);
        expect($logicalExists->fetchColumn())->toEqual(0);
        $handle = new $class($logical, new ArrayInput([]), new NullOutput());
        $admin->exec("CREATE DATABASE `$drifted`");
        $file = "$workspace/config/secure.php";
        $contents = file_get_contents($file);
        if ($contents === false) throw new RuntimeException('Missing fixture configuration.');
        file_put_contents($file, str_replace($physical, $drifted, $contents));
        expect($handle->drop())->toBe(Command::SUCCESS);
        $logicalExists->execute([$physical]);
        expect($logicalExists->fetchColumn())->toEqual(0);
        $logicalExists->execute([$drifted]);
        expect($logicalExists->fetchColumn())->toEqual(1);
      } finally {
        chdir($previousWorkingDirectory);
        $admin->exec("DROP DATABASE IF EXISTS `$physical`");
        $admin->exec("DROP DATABASE IF EXISTS `$logical`");
        $admin->exec("DROP DATABASE IF EXISTS `$drifted`");
        deleteMigrationSetupWorkspace($workspace);
      }
    }
  })->with(['mysql', 'mariadb']);

  it('preserves the PostgreSQL target across PDO, migrations, schema import, and drop', function () {
    $port = filter_var(getenv('ASSEGAI_TEST_POSTGRES_PORT'), FILTER_VALIDATE_INT, [
      'options' => ['min_range' => 1024, 'max_range' => 65535],
    ]);
    $password = getenv('ASSEGAI_TEST_POSTGRES_PASSWORD');
    if (!is_int($port) || $port === 5432 || !is_string($password) || $password === ''
      || !in_array('pgsql', PDO::getAvailableDrivers(), true)) {
      \PHPUnit\Framework\TestCase::markTestSkipped('Requires a disposable loopback PostgreSQL server and psql.');
    }

    $suffix = bin2hex(random_bytes(5));
    $logical = "logical_$suffix";
    $physical = "tenant's database=$suffix";
    $drifted = "drifted_$suffix";
    $workspace = createMigrationSetupWorkspace(['pgsql' => [$logical => [
      'host' => '127.0.0.1', 'port' => $port, 'user' => 'assegai_test', 'password' => $password, 'name' => $physical,
    ]]]);
    $previous = getcwd() ?: throw new RuntimeException('Missing test working directory.');
    $admin = new PDO("pgsql:host=127.0.0.1;port=$port;dbname=postgres", 'assegai_test', $password);
    $arguments = [ParameterKey::DB_NAME->value => $logical, '--pgsql' => true];
    try {
      chdir($workspace);
      expect((new CommandTester(new DatabaseSetup()))->execute($arguments))->toBe(Command::SUCCESS);
      expect((new CommandTester(new MigrationSetup()))->execute($arguments))->toBe(Command::SUCCESS);
      $migration = "$workspace/migrations/pgsql/$logical/20261202000000_create_fixtures";
      expect(mkdir($migration))->toBeTrue();
      file_put_contents("$migration/up.sql", 'CREATE TABLE fixtures (id INT PRIMARY KEY);');
      file_put_contents("$migration/down.sql", 'DROP TABLE fixtures;');
      expect((new CommandTester(new MigrationUp()))->execute($arguments))->toBe(Command::SUCCESS);
      $handle = new \Assegai\Console\Core\Database\PostgreSQLDatabase($logical, new ArrayInput([]), new NullOutput());
      expect(migrationSetupColumn($handle, 'SELECT current_database()'))->toBe($physical);
      expect(migrationSetupColumn($handle, 'SELECT COUNT(*) FROM __migrations'))->toEqual(1);
      $list = new CommandTester(new MigrationList());
      expect($list->execute([...$arguments, '--executed' => true]))->toBe(Command::SUCCESS)
        ->and($list->getDisplay())->toContain('Create Fixtures');
      expect((new CommandTester(new MigrationDown()))->execute($arguments))->toBe(Command::SUCCESS);
      expect(migrationSetupColumn($handle, 'SELECT COUNT(*) FROM __migrations'))->toEqual(0);

      $schema = "$workspace/schema.sql";
      $load = new CommandTester(new DatabaseLoad());
      file_put_contents($schema, 'CREATE TABLE imported (id INT PRIMARY KEY);');
      expect($load->execute([...$arguments, 'file' => $schema]))->toBe(Command::SUCCESS);
      expect(migrationSetupColumn($handle, 'SELECT COUNT(*) FROM imported'))->toEqual(0);
      file_put_contents($schema, 'INVALID SQL; CREATE TABLE must_not_run (id INT);');
      expect($load->execute([...$arguments, 'file' => $schema]))->toBe(Command::FAILURE);
      expect(migrationSetupColumn($handle, "SELECT to_regclass('must_not_run')"))->toBeNull();

      $admin->exec('CREATE DATABASE "' . $drifted . '"');
      $file = "$workspace/config/secure.php";
      $contents = file_get_contents($file);
      if ($contents === false) throw new RuntimeException('Missing fixture configuration.');
      file_put_contents($file, str_replace($physical, $drifted, $contents));
      expect($handle->drop())->toBe(Command::SUCCESS);
      $exists = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
      $exists->execute([$physical]);
      expect($exists->fetchColumn())->toBeFalse();
      $exists->execute([$drifted]);
      expect($exists->fetchColumn())->toEqual(1);
    } finally {
      chdir($previous);
      foreach ([$physical, $drifted] as $name) {
        $admin->exec('DROP DATABASE IF EXISTS "' . $name . '" WITH (FORCE)');
      }
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('imports SQLite into the configured file and stops at the first statement error', function () {
    if (!is_installed('sqlite3') || !in_array('sqlite', PDO::getAvailableDrivers(), true)) {
      \PHPUnit\Framework\TestCase::markTestSkipped('Requires sqlite3 and PDO SQLite.');
    }
    $workspace = createMigrationSetupWorkspace(['sqlite' => ['logical' => ['path' => 'actual.sqlite', 'name' => 'ignored']]]);
    $previous = getcwd() ?: throw new RuntimeException('Missing test working directory.');
    try {
      chdir($workspace);
      $schema = "$workspace/schema.sql";
      $arguments = [ParameterKey::DB_NAME->value => 'logical', '--sqlite' => true, 'file' => $schema];
      $load = new CommandTester(new DatabaseLoad());
      file_put_contents($schema, 'CREATE TABLE imported (id INT PRIMARY KEY);');
      expect($load->execute($arguments))->toBe(Command::SUCCESS);
      $database = new PDO('sqlite:actual.sqlite');
      expect(migrationSetupColumn($database, 'SELECT COUNT(*) FROM imported'))->toEqual(0);
      file_put_contents($schema, 'INVALID SQL; CREATE TABLE must_not_run (id INT);');
      expect($load->execute($arguments))->toBe(Command::FAILURE);
      expect(migrationSetupColumn($database, "SELECT name FROM sqlite_master WHERE name = 'must_not_run'"))->toBeFalse();
    } finally {
      chdir($previous);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('uses the configured datasource type without prompting', function () {
    $workspace = createMigrationSetupWorkspace([
      DatabaseType::SQLITE->value => [
        'blog_api' => [
          'path' => '.data/blog_api.sq3',
        ],
      ],
    ]);
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to determine the current working directory.');
    }

    chdir($workspace);

    try {
      $tester = new CommandTester(new MigrationSetup());
      $status = $tester->execute([ParameterKey::DB_NAME->value => 'blog_api'], ['interactive' => false]);

      expect($status)->toBe(Command::SUCCESS);
      expect($tester->getDisplay())->not->toContain('Which type of data source do you want to use?');
      expect(file_exists($workspace . '/migrations/sqlite/blog_api'))->toBeTrue();
      expect(file_exists($workspace . '/.data/blog_api.sq3'))->toBeTrue();
    } finally {
      chdir($previousWorkingDirectory);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('creates sqlite config for a missing datasource when the type is explicit', function () {
    $workspace = createMigrationSetupWorkspace([]);
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to determine the current working directory.');
    }

    chdir($workspace);

    try {
      $tester = new CommandTester(new MigrationSetup());
      $status = $tester->execute([
        ParameterKey::DB_NAME->value => 'blog_api',
        '--' . DatabaseType::SQLITE->value => true,
      ], ['interactive' => false]);

      $config = require $workspace . '/config/secure.php';

      expect($status)->toBe(Command::SUCCESS);
      expect($config['databases']['sqlite']['blog_api']['path'])->toBe('.data/blog_api.sq3');
      expect(file_exists($workspace . '/migrations/sqlite/blog_api'))->toBeTrue();
      expect(file_exists($workspace . '/.data/blog_api.sq3'))->toBeTrue();
    } finally {
      chdir($previousWorkingDirectory);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('asks for type only when the datasource is missing and then creates config', function () {
    $workspace = createMigrationSetupWorkspace([]);
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to determine the current working directory.');
    }

    chdir($workspace);

    try {
      CliPrompt::fake([
        'select' => [DatabaseType::SQLITE->value],
      ]);

      $tester = new CommandTester(new MigrationSetup());
      $status = $tester->execute([ParameterKey::DB_NAME->value => 'blog_api'], ['interactive' => true]);
      $config = require $workspace . '/config/secure.php';

      expect($status)->toBe(Command::SUCCESS);
      expect($config['databases']['sqlite']['blog_api']['path'])->toBe('.data/blog_api.sq3');
      expect(file_exists($workspace . '/migrations/sqlite/blog_api'))->toBeTrue();
      expect(file_exists($workspace . '/.data/blog_api.sq3'))->toBeTrue();
    } finally {
      CliPrompt::flushFake();
      chdir($previousWorkingDirectory);
      deleteMigrationSetupWorkspace($workspace);
    }
  });
});
