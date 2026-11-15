<?php

use Assegai\App\AppModule;
use Assegai\Core\ApplicationPaths;
use Assegai\Core\AssegaiFactory;
use Assegai\Core\App;

// Keep application configuration here so every entrypoint creates the same app.
return static function (?ApplicationPaths $paths = null): App {
  $workingDirectory = $paths?->applicationRoot ?? getenv('ASSEGAI_WORKING_DIR');

  if (!is_string($workingDirectory) || trim($workingDirectory) === '') {
    $workingDirectory = __DIR__;
  }

  return AssegaiFactory::createFromProject(AppModule::class, $workingDirectory, paths: $paths);
};
