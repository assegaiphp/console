<?php

namespace Assegai\Console\Util;

class TermInfo
{
  /**
   * Returns the size of the terminal window.
   *
   * @return array{width: int, height: int} The width and height of the terminal window.
   */
  public static function getWindowSize(): array
  {
    return static::windowSize();
  }

  /**
   * Returns the size of the terminal window.
   *
   * @return array{width: int, height: int} The width and height of the terminal window.
   * @deprecated Use getWindowSize(). Scheduled for removal in 0.13.0.
   */
  public static function windowSize(): array
  {
    return [
      'width' => intval(exec('tput cols')),
      'height' => intval(exec('tput lines'))
    ];
  }
}