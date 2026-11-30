<?php

namespace Assegai\Console\Core\Schematics;

class ClassSchematic extends AbstractClassSchematic
{
  public function configure(): void
  {
    $this->namespaceSuffix = $this->getResolvedNamespaceSuffix();
  }
}
