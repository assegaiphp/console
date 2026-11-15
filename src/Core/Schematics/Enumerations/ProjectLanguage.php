<?php

namespace Assegai\Console\Core\Schematics\Enumerations;

enum ProjectLanguage: string
{
  case PHP = 'php';
  case PPPHP = 'ppphp';

  public function extension(): string
  {
    return '.' . $this->value;
  }

  public function render(string $content): string
  {
    if ($this === self::PHP || str_contains($content, 'declare(strict_types=1)')) {
      return $content;
    }

    if (!str_starts_with($content, '<?php')) {
      throw new \RuntimeException('A ++PHP source template must start with <?php.');
    }

    return substr_replace($content, "\n\ndeclare(strict_types=1);", 5, 0);
  }
}
