<?php

namespace Assegai\Console\Core\Database;

use Assegai\Console\Core\Database\Enumerations\DatabaseType;

class MySQLDatabase extends MySqlFamilyDatabase
{
  public const int ERROR_UNKNOWN_DATABASE = 1049;
  public const int ERROR_INVALID_CREDENTIALS = 1045;

  protected static function databaseType(): DatabaseType
  {
    return DatabaseType::MYSQL;
  }
}
