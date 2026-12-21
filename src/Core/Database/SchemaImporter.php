<?php

declare(strict_types=1);

namespace Assegai\Console\Core\Database;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Util\Config\DBConfig;
use Assegai\Console\Util\ProcessRunner;
use RuntimeException;

/** Runs the configured database client's schema import without a shell. */
final class SchemaImporter
{
  public function import(DatabaseType $type, DBConfig $config, string $file): int
  {
    $runner = new ProcessRunner();
    $directory = getcwd() ?: throw new RuntimeException('Cannot determine the workspace directory.');
    if ($type === DatabaseType::SQLITE) {
      $path = SQLiteDatabase::normalizePath((string) ($config->getDataSource()['path'] ?? DEFAULT_SQLITE_PATH));
      return $runner->run(['sqlite3', '-bail', $path], $directory, timeoutSeconds: null,
        inputFile: $file, discardOutput: true)->status;
    }

    ['host' => $host, 'port' => $port, 'username' => $user, 'password' => $password, 'database' => $database]
      = $config->getSqlConnectionOptions();
    if (str_contains($password, "\0")) {
      throw new RuntimeException('Database import passwords cannot contain null bytes.');
    }
    $environment = getenv();
    $credentialsDirectory = null;
    $credentialsFile = null;
    try {
      switch ($type) {
        case DatabaseType::MYSQL:
        case DatabaseType::MARIADB:
          $client = $type === DatabaseType::MARIADB && is_installed('mariadb') ? 'mariadb' : 'mysql';
          $credentialsDirectory = self::createCredentialsDirectory();
          $credentialsFile = $credentialsDirectory . DIRECTORY_SEPARATOR . 'my.cnf';
          $escaped = strtr($password, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t', "\x08" => '\\b']);
          self::writeCredentials($credentialsFile, "[client]\npassword=\"$escaped\"\n");
          unset($environment['MYSQL_PWD'], $environment['MYSQL_GROUP_SUFFIX'], $environment['MARIADB_GROUP_SUFFIX']);
          $environment['MYSQL_TEST_LOGIN_FILE'] = $credentialsDirectory . DIRECTORY_SEPARATOR . 'unused-login';
          $argv = [$client, "--defaults-file=$credentialsFile", "--user=$user", "--host=$host", "--port=$port", "--database=$database"];
          break;

        case DatabaseType::POSTGRESQL:
          $credentialsDirectory = self::createCredentialsDirectory();
          $credentialsFile = $credentialsDirectory . DIRECTORY_SEPARATOR . 'pgpass';
          $entries = [];
          foreach (explode(',', $host) as $entryHost) {
            $fields = [$entryHost, (string) $port, $database, $user, $password];
            $entries[] = implode(':', array_map(self::pgpassField(...), $fields));
            if (str_starts_with($entryHost, '/')) {
              $fields[0] = 'localhost';
              $entries[] = implode(':', array_map(self::pgpassField(...), $fields));
            }
          }
          self::writeCredentials($credentialsFile, implode("\n", $entries) . "\n");
          unset($environment['PGPASSWORD'], $environment['PGHOSTADDR'], $environment['PGSERVICE']);
          $environment['PGPASSFILE'] = $credentialsFile;
          $argv = ['psql', '--no-psqlrc', '--no-password', '--set=ON_ERROR_STOP=1',
            "--username=$user", "--host=$host", "--port=$port",
            '--dbname=dbname=' . PostgreSqlConnectionString::quoteLiteral($database)];
          break;

        case DatabaseType::MSSQL:
          $trust = $config->sqlServerTrustsCertificate();
          if ($password === '') {
            throw new RuntimeException('SQL Server schema import requires a configured password.');
          }
          unset($environment['SQLCMDPASSWORD'], $environment['OSQLPASSWORD'], $environment['SQLCMDINI']);
          $help = $runner->run(['sqlcmd', '--help'], $directory, timeoutSeconds: 5, environment: $environment);
          $argv = ['sqlcmd', '-S', "$host,$port", '-U', $user, '-N'];
          if (str_contains($help->stdout . $help->stderr, '--sqlconfig')) {
            $argv[] = 'true';
          }
          if ($trust) {
            $argv[] = '-C';
          }
          array_push($argv, '-b', '-d', $database, '-i', $file);
          $environment['SQLCMDPASSWORD'] = $password;
          break;
      }

      return $runner->run($argv, $directory, timeoutSeconds: null, environment: $environment,
        inputFile: $type === DatabaseType::MSSQL ? null : $file, discardOutput: true)->status;
    } finally {
      if ($credentialsDirectory !== null) {
        if ($credentialsFile !== null && is_file($credentialsFile)) {
          unlink($credentialsFile);
        }
        rmdir($credentialsDirectory);
      }
    }
  }

  private static function createCredentialsDirectory(): string
  {
    $path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'assegai-db-' . bin2hex(random_bytes(16));
    if (!@mkdir($path, 0700)) {
      throw new RuntimeException('Cannot create a private database credentials directory.');
    }
    return $path;
  }

  private static function writeCredentials(string $file, #[\SensitiveParameter] string $contents): void
  {
    if (!@touch($file) || !@chmod($file, 0600) || @file_put_contents($file, $contents) !== strlen($contents)) {
      throw new RuntimeException('Cannot write a private database credentials file.');
    }
  }

  private static function pgpassField(#[\SensitiveParameter] string $value): string
  {
    if (strpbrk($value, "\r\n\0") !== false) {
      throw new RuntimeException('PostgreSQL password file fields cannot contain line breaks or null bytes.');
    }
    return strtr($value, ["\\" => "\\\\", ':' => '\\:', '*' => '\\*']);
  }
}
