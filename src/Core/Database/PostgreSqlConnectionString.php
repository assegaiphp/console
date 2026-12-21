<?php

declare(strict_types=1);

namespace Assegai\Console\Core\Database;

/** Encodes a literal field for libpq keyword/value connection strings. */
final class PostgreSqlConnectionString
{
  public static function quoteLiteral(string $value): string
  {
    return static::literal($value);
  }

  /** @deprecated Use quoteLiteral(). Scheduled for removal in 0.13.0. */
  public static function literal(string $value): string
  {
    return "'" . strtr($value, ["\\" => "\\\\", "'" => "\'"]) . "'";
  }
}
