<?php

declare(strict_types=1);

namespace Assegai\Console\Core\Database;

/** Encodes a literal field for libpq keyword/value connection strings. */
final class PostgreSqlConnectionString
{
  public static function literal(string $value): string
  {
    return "'" . strtr($value, ["\\" => "\\\\", "'" => "\'"]) . "'";
  }
}
