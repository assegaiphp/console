<?php

declare(strict_types=1);

namespace Assegai\Console\Testing;

enum NativeTestRunner: string
{
  case Pest = 'pest';
  case PhpUnit = 'phpunit';

  public function package(): string
  {
    return match ($this) {
      self::Pest => 'pestphp/pest',
      self::PhpUnit => 'phpunit/phpunit',
    };
  }
}
