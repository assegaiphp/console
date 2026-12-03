<?php

namespace Assegai\Console\Core\Database;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;

class MariaDbDatabase extends MySqlFamilyDatabase
{
  protected static function databaseType(): DatabaseType
  {
    return DatabaseType::MARIADB;
  }
}
