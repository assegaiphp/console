<?php

declare(strict_types=1);

namespace Assegai\Console\Testing;

use RuntimeException;

/** Guards native configuration precedence, optional project metadata and their absences during a query. */
final readonly class NativeTestSelection
{
  public string $configuration;
  public ?string $projectConfiguration;
  /** @var array<string, array<string, int>|null> */
  private array $snapshot;

  public function __construct(private string $root)
  {
    $this->snapshot = $this->capture();
    $configuration = null;
    foreach (['phpunit.xml', 'phpunit.dist.xml', 'phpunit.xml.dist'] as $name) {
      if (is_file($root . '/' . $name)) {
        $configuration = $root . '/' . $name;
        break;
      }
    }
    $this->configuration = $configuration ?? throw new RuntimeException('Native test planning requires a default PHPUnit XML configuration.');
    $this->projectConfiguration = $this->snapshot[$root . '/assegai.json'] === null ? null : $root . '/assegai.json';
  }

  public function verify(): void
  {
    if ($this->snapshot !== $this->capture()) {
      throw new RuntimeException('Native test configuration selection changed during the metadata query.');
    }
  }

  /** @return array<string, array<string, int>|null> */
  private function capture(): array
  {
    $snapshot = [];
    foreach (['', '/assegai.json', '/phpunit.xml', '/phpunit.dist.xml', '/phpunit.xml.dist'] as $relative) {
      $path = $this->root . $relative;
      clearstatcache(true, $path);
      $present = file_exists($path) || is_link($path);
      $stat = $present ? @lstat($path) : false;
      if ($stat === false && $present) throw new RuntimeException('Cannot inspect native test selection metadata.');
      $snapshot[$path] = $stat === false ? null : array_intersect_key($stat, array_fill_keys(['dev', 'ino', 'mode', 'nlink', 'size', 'mtime', 'ctime'], true));
    }
    return $snapshot;
  }
}
