<?php

namespace Assegai\Console\Core\Schematics\Enumerations;

use Assegai\Console\Core\Schematics\PpphpSourceRenderer;

enum ProjectLanguage: string
{
  case PHP = 'php';
  case PPPHP = 'ppphp';

  public function getExtension(): string
  {
    return $this->extension();
  }

  /** @deprecated Use getExtension(). Scheduled for removal in 0.13.0. */
  public function extension(): string
  {
    return '.' . $this->value;
  }

  public function render(string $content): string
  {
    return $this === self::PHP ? $content : (new PpphpSourceRenderer())->render($content);
  }
}
