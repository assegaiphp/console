<?php

namespace Assegai\Console\Core\Schematics\Traits;

use Assegai\Console\Core\SourceLayout;

trait SourceLayoutTrait
{
  private ?SourceLayout $sourceLayout = null;

  protected function getSourceLayout(): SourceLayout
  {
    $language = $this->input->hasOption('language') ? $this->input->getOption('language') : null;
    if ($language !== null && !is_string($language)) {
      throw new \RuntimeException('The source language must be php or ppphp.');
    }
    return $this->sourceLayout ??= SourceLayout::load($this->path, $language);
  }
}
