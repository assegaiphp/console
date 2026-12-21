<?php

declare(strict_types=1);

namespace Assegai\Console\Util;

/** Resolves an explicit foreground browser request without executing a shell. */
final class BrowserCommand
{
  /** @return non-empty-list<string>|null */
  public static function buildForUri(string $uri): ?array
  {
    return static::forUri($uri);
  }

  /** @return non-empty-list<string>|null
   * @deprecated Use buildForUri(). Scheduled for removal in 0.13.0.
   */
  public static function forUri(string $uri): ?array
  {
    if (!in_array(parse_url($uri, PHP_URL_SCHEME), ['http', 'https'], true) || preg_match('/[\x00-\x20\x7f]/', $uri)) {
      return null;
    }
    if (PHP_OS_FAMILY === 'Darwin') {
      return is_executable('/usr/bin/open') ? ['/usr/bin/open', $uri] : null;
    }
    foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
      if ($directory === '') {
        continue;
      }
      foreach (['sensible-browser', 'xdg-open'] as $name) {
        $filename = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_file($filename) && is_executable($filename) && ($resolved = realpath($filename)) !== false) {
          return [$resolved, $uri];
        }
      }
    }
    return null;
  }
}
