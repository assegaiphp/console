<?php

declare(strict_types=1);

// Runs the real Console bootstrap with an explicit source/dependency binding, without copying vendor.
$loader = require $argv[1];
if (!$loader instanceof Composer\Autoload\ClassLoader) throw new RuntimeException('Select an existing Composer dependency loader.');
$source = $argv[2];
$loader->setPsr4('Assegai\\Console\\', $source . '/src');
$arguments = [$source . '/bin/assegai', ...array_slice($argv, 3)];
$_SERVER['argv'] = $arguments;
exit(Assegai\Console\ApplicationFactory::create(argv: $arguments)->run());
