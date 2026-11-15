<?php

use Assegai\Core\ApplicationPaths;

/**
 * Bootstraps the application.
 *
 * @return void
 */
function bootstrap(): void
{
  $selection = getenv('ASSEGAI_STARTUP');
  $autoload = __DIR__ . '/vendor/autoload.php';
  $paths = null;
  $selectedPaths = null;

  if ($selection !== false) {
    if ($selection === '' || strlen($selection) > 16384) {
      throw new RuntimeException('ASSEGAI_STARTUP must contain a JSON object of at most 16384 bytes.');
    }

    $startup = json_decode($selection, associative: true, depth: 8, flags: JSON_THROW_ON_ERROR);

    if (!is_array($startup) || array_diff(array_keys($startup), ['autoload', 'paths']) || count($startup) !== 2) {
      throw new RuntimeException('ASSEGAI_STARTUP requires only autoload and paths.');
    }

    $autoload = $startup['autoload'];
    $selectedPaths = $startup['paths'];
    $directoryKeys = ['applicationRoot', 'configurationDirectory', 'secretsDirectory', 'stateDirectory', 'composerDirectory'];
    $pathKeys = [...$directoryKeys, 'environmentFile', 'readOnly'];

    if (!is_array($selectedPaths) || array_diff(array_keys($selectedPaths), $pathKeys) || count($selectedPaths) !== count($pathKeys)) {
      throw new RuntimeException('ASSEGAI_STARTUP paths must explicitly contain every ApplicationPaths field.');
    }

    foreach ($directoryKeys as $key) {
      if (!is_string($selectedPaths[$key]) || trim($selectedPaths[$key]) === '') {
        throw new RuntimeException('ASSEGAI_STARTUP directories must be nonempty strings.');
      }
    }

    if ((!is_string($selectedPaths['environmentFile']) && $selectedPaths['environmentFile'] !== null) || !is_bool($selectedPaths['readOnly'])) {
      throw new RuntimeException('ASSEGAI_STARTUP requires environmentFile string or null and readOnly boolean.');
    }

    if (!is_string($autoload) || preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\[^\\\\/]+[\\\\/])~', $autoload) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $autoload)) {
      throw new RuntimeException('ASSEGAI_STARTUP autoload must be an absolute local file path.');
    }

    if (realpath($selectedPaths['applicationRoot']) !== __DIR__) {
      throw new RuntimeException('ASSEGAI_STARTUP applicationRoot must identify this application.');
    }
  }

  if (!is_file($autoload) || !is_readable($autoload)) {
    throw new RuntimeException('The selected application autoloader must be a readable regular file.');
  }

  require_once $autoload;

  if ($selectedPaths !== null) {
    $paths = new ApplicationPaths(...$selectedPaths);
  }

  $factory = require __DIR__ . '/app.php';
  $factory($paths)->run();
}

bootstrap();
