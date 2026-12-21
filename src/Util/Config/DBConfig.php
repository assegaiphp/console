<?php

namespace Assegai\Console\Util\Config;

use Assegai\Common\Database\DatabaseName;
use Assegai\Console\Core\Database\Enumerations\DatabaseType;
use Assegai\Console\Util\Config\Interfaces\ConfigInterface;
use Assegai\Console\Util\Inspector;
use Assegai\Console\Util\Path;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Class DatabaseConfig. This class is a configuration class for the database.
 *
 * @package Assegai\Console\Util\Config
 */
class DBConfig implements ConfigInterface
{
  /**
   * @var array<string, mixed> $config The configuration array.
   */
  protected array $config = [];
  /**
   * @var string $path The path to the configuration file.
   */
  protected string $path = '';
  /**
   * @var Inspector $inspector The inspector.
   */
  protected Inspector $inspector;
  /**
   * @var string[] $possibleConfigFilenames The possible configuration filenames.
   */
  protected array $possibleConfigFilenames = ['secure.php', 'local.php', 'dev.php', 'default.php'];

  /**
   * DatabaseConfig constructor.
   *
   * @param string $name The name of the database.
   * @param string $type The type of the database.
   */
  public function __construct(
    protected InputInterface $input,
    protected OutputInterface $output,
    protected string $name,
    protected string $type,
  )
  {
    $this->inspector = new Inspector($this->input, $this->output);
  }

  /**
   * @inheritDoc
   */
  public function load(): int
  {
    $workingDirectory = getcwd() ?: '';
    if (! $this->inspector->isValidWorkspace($workingDirectory) )
    {
      $this->output->writeln('<error>Invalid workspace</error>');
      return Command::FAILURE;
    }

    foreach ($this->possibleConfigFilenames as $configFilename)
    {
      $filename = Path::join($workingDirectory, 'config', $configFilename);
      if (file_exists($filename))
      {
        $this->path = $filename;
        break;
      }
    }

    if (empty($this->path))
    {
      $this->output->writeln('<error>Configuration file not found</error>');
      return Command::FAILURE;
    }

    # Get contents of the configuration file
    $this->config = require $this->path;

    return Command::SUCCESS;
  }

  /**
   * @inheritDoc
   */
  public function get(string $path, mixed $default = null): mixed
  {
    $tokens = explode('.', $path);

    $value = $this->config['databases'] ?? [];

    foreach ($tokens as $token)
    {
      if (! array_key_exists($token, $value))
      {
        return $default;
      }

      $value = $value[$token];
    }

    return $value;
  }

  /** @return array<string, mixed> */
  public function getDataSource(): array
  {
    return $this->dataSource();
  }

  /** @return array<string, mixed>
   * @deprecated Use getDataSource(). Scheduled for removal in 0.13.0.
   */
  public function dataSource(): array
  {
    $config = $this->config['databases'][$this->type][$this->name] ?? null;
    if (!is_array($config)) {
      throw new RuntimeException("Configure the {$this->type} data source \"{$this->name}\" before using it.");
    }
    return $config;
  }

  /** The configured SQL database name; the config key still identifies the data source. */
  public function resolvePhysicalDatabaseName(): string
  {
    return $this->physicalDatabaseName();
  }

  /** The configured SQL database name; the config key still identifies the data source.
   * @deprecated Use resolvePhysicalDatabaseName(). Scheduled for removal in 0.13.0.
   */
  public function physicalDatabaseName(): string
  {
    return DatabaseName::resolve($this->name, $this->getDataSource());
  }

  /** @return array{host:string,port:int,username:string,password:string,database:string} */
  public function getSqlConnectionOptions(): array
  {
    return $this->sqlConnection();
  }

  /** @return array{host:string,port:int,username:string,password:string,database:string}
   * @deprecated Use getSqlConnectionOptions(). Scheduled for removal in 0.13.0.
   */
  public function sqlConnection(): array
  {
    $config = $this->getDataSource();
    $type = DatabaseType::from($this->type);
    [$host, $port, $user] = match ($type) {
      DatabaseType::MYSQL => [DEFAULT_MYSQL_HOST, DEFAULT_MYSQL_PORT, DEFAULT_MYSQL_USER],
      DatabaseType::MARIADB => [DEFAULT_MARIADB_HOST, DEFAULT_MARIADB_PORT, DEFAULT_MARIADB_USER],
      DatabaseType::POSTGRESQL => [DEFAULT_POSTGRES_HOST, DEFAULT_POSTGRES_PORT, DEFAULT_POSTGRES_USER],
      DatabaseType::MSSQL => [DEFAULT_MSSQL_HOST, DEFAULT_MSSQL_PORT, DEFAULT_MSSQL_USER],
      DatabaseType::SQLITE => throw new RuntimeException('SQLite uses a configured file path.'),
    };
    $host = (string) ($config['host'] ?? $host);
    if ($type === DatabaseType::MSSQL && preg_match('/[;{}\x00-\x1f\x7f]/', $host) === 1) {
      throw new \InvalidArgumentException('SQL Server host must be a single server name.');
    }
    return [
      'host' => $host,
      'port' => (int) ($config['port'] ?? $port),
      'username' => (string) ($config['username'] ?? $config['user'] ?? $user),
      'password' => (string) ($config['password'] ?? ''),
      'database' => DatabaseName::resolve($this->name, $config),
    ];
  }

  public function sqlServerTrustsCertificate(): bool
  {
    $config = $this->getDataSource();
    $value = array_key_exists('trustServerCertificate', $config)
      ? $config['trustServerCertificate']
      : ($config['trust_server_certificate'] ?? null);

    if ($value === null) {
      return false;
    }
    if (!is_bool($value) && !is_int($value) && !is_string($value) && !is_float($value)) {
      throw new \InvalidArgumentException('SQL Server trustServerCertificate must be a boolean.');
    }

    return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE)
      ?? throw new \InvalidArgumentException('SQL Server trustServerCertificate must be a boolean.');
  }

  /**
   * @inheritDoc
   */
  public function has(string $path): bool
  {
    return null !== $this->get($path);
  }

  /**
   * @inheritDoc
   */
  public function set(string $path, mixed $value): void
  {

    $tokens = explode('.', $path);

    if (! in_array('databases', $tokens) )
    {
      $tokenCount = count($tokens);
      $newTokenCount = array_unshift($tokens, 'databases');
      if ($newTokenCount === $tokenCount )
      {
        throw new RuntimeException('Failed to set database configuration');
      }
    }

    $target = &$this->config;

    foreach ($tokens as $token)
    {
      if (! array_key_exists($token, $target))
      {
        $target[$token] = [];
      }

      $target = &$target[$token];
    }

    $target = $value;
  }

  /**
   * @inheritDoc
   */
  public function commit(): int
  {
    $contents = file_get_contents($this->path);

    if ($contents === false) {
      $this->output->writeln('<error>Failed to read the configuration file</error>');
      return Command::FAILURE;
    }

    $updatedContents = upsert_php_array_config_section($contents, 'databases', $this->config['databases'] ?? []);

    if ($updatedContents === false) {
      $this->output->writeln('<error>Failed to update the database configuration section</error>');
      return Command::FAILURE;
    }

    $bytes = file_put_contents($this->path, $updatedContents);

    if (false === $bytes )
    {
      $this->output->writeln('<error>Failed to write to configuration file</error>');
      return Command::FAILURE;
    }

    $filename = Path::join('config', basename($this->path));
    $this->output->writeln("<fg=bright-blue>UPDATE</> $filename");
    return Command::SUCCESS;
  }
}
