<?php

declare(strict_types=1);

// Runs the real Console bootstrap with an explicit source/dependency binding, without copying vendor.
$cliArguments = $_SERVER['argv'] ?? [];
$autoload = $cliArguments[1] ?? null;
$source = $cliArguments[2] ?? null;
if (!is_string($autoload) || !is_string($source)) {
  throw new RuntimeException('Select a Composer dependency loader and Console source directory.');
}
$loader = require $autoload;
if (!$loader instanceof Composer\Autoload\ClassLoader) throw new RuntimeException('Select an existing Composer dependency loader.');
$loader->setPsr4('Assegai\\Console\\', $source . '/src');
$arguments = [$source . '/bin/assegai', ...array_slice($cliArguments, 3)];
$_SERVER['argv'] = $arguments;
exit(Assegai\Console\ApplicationFactory::create(argv: $arguments)->run());
