<?php

declare(strict_types=1);

namespace Assegai\Console\Core;

enum ServerRuntime: string
{
  case Php = 'php';
  case OpenSwoole = 'openswoole';
}
