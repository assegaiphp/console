<?php

namespace Assegai\Console\Core\Migrations\Concerns;

/** Preserve existing overrides of the migration methods during the deprecation window. */
trait AdaptsMigratorMethods
{
  public function applyMigrations(?int $runs = null): int|false
  {
    return $this->up($runs);
  }

  public function rollbackMigrations(?int $rollbacks = null): int|false
  {
    return $this->down($rollbacks);
  }

  public function findLastMigration(): string|false
  {
    return $this->last();
  }

  public function findNextMigration(): string|false
  {
    return $this->next();
  }
}
