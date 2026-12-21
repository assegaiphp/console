<?php

namespace Assegai\Console\Core\Migrations\Interfaces;

interface MigrationRunnerInterface extends MigratorInterface
{
  public function applyMigrations(?int $runs = null): int|false;

  public function rollbackMigrations(?int $rollbacks = null): int|false;

  public function findLastMigration(): string|false;

  public function findNextMigration(): string|false;
}
