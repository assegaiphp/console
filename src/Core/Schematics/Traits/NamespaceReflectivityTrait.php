<?php

namespace Assegai\Console\Core\Schematics\Traits;

/**
 * Trait NamespaceReflectivityTrait
 *
 * @package Assegai\Console\Core\Schematics\Traits
 */
trait NamespaceReflectivityTrait
{
  use SourceLayoutTrait;

  /**
   * Load the namespace from the configuration file.
   *
   * @return void
   */
  public function loadNamespaceFromConfig(): void
  {
    $this->namespace = $this->getSourceLayout()->namespace;
    if ($this->namespaceSuffix !== '') {
      $this->namespace .= '\\' . ltrim($this->namespaceSuffix, '\\');
    }
  }
}
