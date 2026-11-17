<?php

declare(strict_types=1);

namespace Assegai\Console\Testing;

enum NativeTestRunner: string
{
  case Pest = 'pest';
  case PhpUnit = 'phpunit';
}
