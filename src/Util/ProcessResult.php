<?php

namespace Assegai\Console\Util;

final class ProcessResult
{
  public bool $successful {
    get => $this->status === 0;
  }

  public function __construct(
    public private(set) int $status,
    public private(set) string $stdout,
    public private(set) string $stderr,
  ) {}
}
