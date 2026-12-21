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
  it('resolves the physical SQL database from database, name, or the logical key in that order', function () {
    $workspace = createMigrationSetupWorkspace(['mariadb' => [
      'conflicting' => ['database' => 'primary_db', 'name' => 'alternate_db'],
      'database_only' => ['database' => 'configured_db'],
      'name_only' => ['name' => 'alias_db'],
      'unmapped' => ['host' => 'localhost'],
    ]]);
    $previousWorkingDirectory = getcwd() ?: throw new RuntimeException('Could not determine the test working directory.');
    try {
      chdir($workspace);
      $targets = [
        'conflicting' => 'primary_db',
        'database_only' => 'configured_db',
        'name_only' => 'alias_db',
        'unmapped' => 'unmapped',
      ];
      foreach ($targets as $logical => $physical) {
        $config = new DBConfig(new ArrayInput([]), new NullOutput(), $logical, 'mariadb');
        expect($config->load())->toBe(Command::SUCCESS);
        expect($config->resolvePhysicalDatabaseName())->toBe($physical);
      }
    } finally {
      chdir($previousWorkingDirectory);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

  it('imports the configured target using private client credentials and the actual script', function (
    string $type, string $client, array $trust, bool $go, bool $trustExpected,
  ) {
    if (PHP_OS_FAMILY === 'Windows') {
      \PHPUnit\Framework\TestCase::markTestSkipped('The fake client uses a Unix interpreter directive.');
    }

    $driver = DatabaseType::from($type);
    $password = 'synthetic:pass\\with"quotes';
    $connection = ['host' => 'test.invalid', 'username' => 'fixture', 'password' => $password, ...$trust];
    $workspace = createMigrationSetupWorkspace([$type => [
      'database.only' => ['database' => 'first tenant', 'path' => 'first.sqlite', ...$connection],
      'logical.key' => ['database' => 'physical tenant', 'name' => 'alternate tenant', 'path' => 'tenant.sqlite', ...$connection],
    ]]);
    $previous = getcwd() ?: throw new RuntimeException('Missing test working directory.');
    $environment = ['PATH' => getenv('PATH'), 'MYSQL_PWD' => getenv('MYSQL_PWD'),
      'PGPASSWORD' => getenv('PGPASSWORD'), 'SQLCMDPASSWORD' => getenv('SQLCMDPASSWORD'),
      'OSQLPASSWORD' => getenv('OSQLPASSWORD')];
    $file = "$workspace/schema with spaces.sql";
    $receipt = "$workspace/import-receipt";
    $script = <<<'PHP_SCRIPT'
<?php
$client = basename($argv[0]);
if ($argv === [$argv[0], '--help']) {
  if (getenv('SQLCMDPASSWORD') !== false || getenv('OSQLPASSWORD') !== false) {
    exit(2);
  }
  echo is_file('go-sqlcmd') ? '      --sqlconfig string' : 'Microsoft SQL Server Command Line Tool';
  exit;
}
$args = array_slice($argv, 1);
$fileArg = array_search('-i', $args, true);
$input = $fileArg === false ? stream_get_contents(STDIN) : file_get_contents($args[$fileArg + 1]);
$file = match ($client) {
  'mariadb', 'mysql' => substr($args[0], strlen('--defaults-file=')),
  'psql' => getenv('PGPASSFILE'),
  default => false,
};
file_put_contents('import-receipt', json_encode([
  'client' => $client,
  'args' => $args,
  'input' => $input,
  'file' => $file,
  'fileMode' => $file === false ? null : fileperms($file) & 0777,
  'directoryMode' => $file === false ? null : fileperms(dirname($file)) & 0777,
  'credentials' => $file === false ? null : file_get_contents($file),
  'passwordEnv' => getenv('SQLCMDPASSWORD'),
  'mysqlPasswordEnv' => getenv('MYSQL_PWD'),
  'pgPasswordEnv' => getenv('PGPASSWORD'),
], JSON_THROW_ON_ERROR));
if (is_file('import-fails')) {
  fwrite(STDERR, 'private client diagnostics');
  exit(9);
}
PHP_SCRIPT;

    try {
      chdir($workspace);
      putenv("PATH=$workspace" . PATH_SEPARATOR . ($environment['PATH'] ?: ''));
      foreach (['MYSQL_PWD', 'PGPASSWORD', 'SQLCMDPASSWORD', 'OSQLPASSWORD'] as $variable) {
        putenv("$variable=inherited synthetic password");
      }
      file_put_contents("$workspace/$client", '#!' . PHP_BINARY . "\n" . $script);
      chmod("$workspace/$client", 0700);
      if ($go) {
        touch("$workspace/go-sqlcmd");
      }
      file_put_contents($file, "SELECT 1;\n");
      $test = new CommandTester(new DatabaseLoad());
      $arguments = ["--$type" => true, 'file' => $file];
      expect($test->execute([ParameterKey::DB_NAME->value => 'unknown', ...$arguments]))->toBe(Command::FAILURE)
        ->and(is_file($receipt))->toBeFalse()
        ->and($test->getDisplay())->toContain('Configure the');

      expect($test->execute([ParameterKey::DB_NAME->value => 'database.only', ...$arguments]))->toBe(Command::SUCCESS);
      $json = file_get_contents($receipt);
      if ($json === false) {
        throw new RuntimeException('Missing fake client receipt.');
      }
      $seen = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
      $root = realpath($workspace) ?: $workspace;
      match ($driver) {
        DatabaseType::MYSQL, DatabaseType::MARIADB => expect($seen['args'])->toContain('--database=first tenant'),
        DatabaseType::POSTGRESQL => expect($seen['args'])->toContain("--dbname=dbname='first tenant'"),
        DatabaseType::MSSQL => expect($seen['args'])->toContain('first tenant'),
        DatabaseType::SQLITE => expect($seen['args'])->toContain("$root/first.sqlite"),
      };
      if (is_string($seen['file'])) {
        expect(is_dir(dirname($seen['file'])))->toBeFalse();
      }

      $arguments[ParameterKey::DB_NAME->value] = 'logical.key';
      foreach ([Command::SUCCESS, Command::FAILURE] as $status) {
        if ($status === Command::FAILURE) {
          touch("$workspace/import-fails");
        }
        expect($test->execute($arguments))->toBe($status);
        $json = file_get_contents($receipt);
        if ($json === false) {
          throw new RuntimeException('Missing fake client receipt.');
        }
        $seen = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        expect($seen['client'])->toBe($client)
          ->and($seen['input'])->toBe("SELECT 1;\n")
          ->and(json_encode($seen['args'], JSON_THROW_ON_ERROR))->not->toContain('synthetic')
          ->and($test->getDisplay())->not->toContain('private client diagnostics');

        match ($driver) {
          DatabaseType::MYSQL, DatabaseType::MARIADB => expect($seen['args'])->toContain('--database=physical tenant')
            ->and($seen['credentials'])->toBe("[client]\npassword=\"synthetic:pass\\\\with\\\"quotes\"\n")
            ->and($seen['mysqlPasswordEnv'])->toBeFalse(),
          DatabaseType::POSTGRESQL => expect($seen['args'])->toContain("--dbname=dbname='physical tenant'", '--set=ON_ERROR_STOP=1')
            ->and($seen['credentials'])->toBe("test.invalid:5432:physical tenant:fixture:synthetic\\:pass\\\\with\"quotes\n")
            ->and($seen['pgPasswordEnv'])->toBeFalse(),
          DatabaseType::MSSQL => expect($seen['args'])->toBe([
            '-S', 'test.invalid,1433', '-U', 'fixture', '-N',
            ...($go ? ['true'] : []), ...($trustExpected ? ['-C'] : []), '-b', '-d', 'physical tenant',
            '-i', (realpath($file) ?: $file),
          ])->and($seen['passwordEnv'])->toBe($password),
          DatabaseType::SQLITE => expect($seen['args'])->toBe(['-bail', (realpath($workspace) ?: $workspace) . '/tenant.sqlite'])
            ->and($seen['file'])->toBeFalse(),
        };

        if (is_string($seen['file'])) {
          expect($seen['fileMode'])->toBe(0600)
            ->and($seen['directoryMode'])->toBe(0700)
            ->and(is_dir(dirname($seen['file'])))->toBeFalse();
        }
      }
    } finally {
      foreach ($environment as $variable => $value) {
        putenv($value === false ? $variable : "$variable=$value");
      }
      chdir($previous);
      deleteMigrationSetupWorkspace($workspace);
    }
  })->with([
    'MySQL' => ['mysql', 'mysql', [], false, false],
    'MariaDB' => ['mariadb', 'mariadb', [], false, false],
    'PostgreSQL' => ['pgsql', 'psql', [], false, false],
    'SQL Server ODBC default' => ['mssql', 'sqlcmd', [], false, false],
    'SQL Server Go opt-in' => ['mssql', 'sqlcmd', ['trust_server_certificate' => 'true'], true, true],
    'SQL Server Go explicit false' => ['mssql', 'sqlcmd', ['trustServerCertificate' => 'false'], true, false],
    'SQLite' => ['sqlite', 'sqlite3', [], false, false],
  ]);

  it('validates the SQL Server certificate setting for PDO and rejects malformed opt-ins', function () {
    $workspace = createMigrationSetupWorkspace(['mssql' => [
      'default' => [], 'legacy' => ['trust_server_certificate' => 'yes'],
      'precedence' => ['trustServerCertificate' => false, 'trust_server_certificate' => true],
      'invalid' => ['trustServerCertificate' => 'unexpected'],
      'invalid_host' => ['host' => 'test.invalid;invalid'],
    ]]);
    $previous = getcwd() ?: throw new RuntimeException('Missing test working directory.');
    try {
      chdir($workspace);
      $method = new ReflectionMethod(\Assegai\Console\Core\Database\MsSqlDatabase::class, 'buildDsn');
      foreach (['default' => false, 'legacy' => true, 'precedence' => false] as $key => $trust) {
        $config = new DBConfig(new ArrayInput([]), new NullOutput(), $key, 'mssql');
        expect($config->load())->toBe(Command::SUCCESS)
          ->and($config->sqlServerTrustsCertificate())->toBe($trust)
          ->and($method->invoke(null, 'test.invalid', 1433, 'fixture', $config->sqlServerTrustsCertificate()))
          ->toBe('sqlsrv:Server=test.invalid,1433;Database=fixture;Encrypt=yes;TrustServerCertificate=' . ($trust ? 'yes' : 'no'));
      }
      $config = new DBConfig(new ArrayInput([]), new NullOutput(), 'invalid', 'mssql');
      expect($config->load())->toBe(Command::SUCCESS);
      expect($config->sqlServerTrustsCertificate(...))->toThrow(InvalidArgumentException::class);
      $config = new DBConfig(new ArrayInput([]), new NullOutput(), 'invalid_host', 'mssql');
      expect($config->load())->toBe(Command::SUCCESS);
      expect($config->getSqlConnectionOptions(...))->toThrow(InvalidArgumentException::class, 'SQL Server host');
    } finally {
      chdir($previous);
      deleteMigrationSetupWorkspace($workspace);
    }
  });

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
        'database' => $physical,
        ...($environment === 'production' ? ['name' => $drifted] : []),
      ]]]);

      try {
        chdir($workspace);
        $admin->exec("CREATE DATABASE `$drifted`");
        $admin->exec("CREATE TABLE `$drifted`.sentinel (id INT PRIMARY KEY)");
        $admin->exec("INSERT INTO `$drifted`.sentinel (id) VALUES (42)");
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
        $file = "$workspace/config/secure.php";
        $contents = file_get_contents($file);
        if ($contents === false) throw new RuntimeException('Missing fixture configuration.');
        file_put_contents($file, str_replace($physical, $drifted, $contents));
        expect($handle->drop())->toBe(Command::SUCCESS);
        $logicalExists->execute([$physical]);
        expect($logicalExists->fetchColumn())->toEqual(0);
        $logicalExists->execute([$drifted]);
        expect($logicalExists->fetchColumn())->toEqual(1);
        expect(migrationSetupColumn($admin, "SELECT id FROM `$drifted`.sentinel"))->toEqual(42);
        $tables = $admin->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? ORDER BY table_name');
        $tables->execute([$drifted]);
        expect($tables->fetchAll(PDO::FETCH_COLUMN))->toBe(['sentinel']);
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
      'host' => '127.0.0.1', 'port' => $port, 'user' => 'assegai_test', 'password' => $password,
      'database' => $physical, 'name' => $drifted,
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
      foreach ([$physical, $logical, $drifted] as $name) {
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
