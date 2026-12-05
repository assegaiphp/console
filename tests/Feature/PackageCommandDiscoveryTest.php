<?php

use Assegai\Console\ApplicationFactory;
use Assegai\Console\Util\ProcessRunner;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

function createPackageDiscoveryWorkspace(): string
{
  $workspace = sys_get_temp_dir() . '/' . uniqid('package-discovery-', true);

  if (!mkdir($workspace . '/vendor/assegaiphp/orm/src/Assegai/Orm/Assegai/Console/Commands/Database', 0755, true) && !is_dir($workspace . '/vendor/assegaiphp/orm/src/Assegai/Orm/Assegai/Console/Commands/Database')) {
    throw new RuntimeException("Failed to create test workspace: $workspace");
  }

  file_put_contents($workspace . '/vendor/assegaiphp/orm/composer.json', json_encode([
    'name' => 'assegaiphp/orm',
    'extra' => [
      'assegai' => [
        'aliases' => ['orm'],
        'commands' => [
          'Assegai\\Orm\\Assegai\\Console\\Commands\\Database\\DatabaseSetup',
        ],
      ],
    ],
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

  file_put_contents($workspace . '/vendor/assegaiphp/orm/src/Assegai/Orm/Assegai/Console/Commands/Database/DatabaseSetup.php', <<<'PHP'
<?php

namespace Assegai\Orm\Assegai\Console\Commands\Database;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

#[AsCommand(
  name: 'database:setup',
  description: 'Setup the database',
  aliases: ['db:setup']
)]
class DatabaseSetup extends Command
{
}
PHP);

  file_put_contents($workspace . '/vendor/autoload.php', <<<'PHP'
<?php

spl_autoload_register(function (string $class): void {
  $prefix = 'Assegai\\Orm\\Assegai\\Console\\Commands\\Database\\';

  if (!str_starts_with($class, $prefix)) {
    return;
  }

  $relative = substr($class, strlen($prefix));
  $filename = __DIR__ . '/assegaiphp/orm/src/Assegai/Orm/Assegai/Console/Commands/Database/' . str_replace('\\', '/', $relative) . '.php';

  if (is_file($filename)) {
    require_once $filename;
  }
});
PHP);

  return $workspace;
}

function removePackageDiscoveryWorkspace(string $directory): void
{
  if (!is_dir($directory)) {
    return;
  }

  $items = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );

  foreach ($items as $item) {
    if ($item->isDir()) {
      rmdir($item->getPathname());
      continue;
    }

    unlink($item->getPathname());
  }

  rmdir($directory);
}

describe('ApplicationFactory package command discovery', function () {
  it('rejects malformed argv before loading authored extensions', function () {
    $workspace = createPackageDiscoveryWorkspace();
    file_put_contents($workspace . '/vendor/autoload.php', '<?php throw new LogicException("Authored discovery must not run.");');
    try {
      expect(fn() => ApplicationFactory::create($workspace, ['assegai', 'test', []]))
        ->toThrow(InvalidArgumentException::class, 'CLI arguments must be strings.');
    } finally {
      removePackageDiscoveryWorkspace($workspace);
    }
  });

  it('does not expose internal release tooling as public commands', function () {
    $workspace = sys_get_temp_dir() . '/' . uniqid('command-surface-', true);

    if (!mkdir($workspace, 0755, true) && !is_dir($workspace)) {
      throw new RuntimeException("Failed to create test workspace: $workspace");
    }

    try {
      $application = ApplicationFactory::create($workspace);

      expect($application->has('updates:scaffold'))->toBeFalse();
    } finally {
      removePackageDiscoveryWorkspace($workspace);
    }
  });

  it('keeps the CLI database resolver when a workspace prepends an older Common', function () {
    $workspace = createPackageDiscoveryWorkspace();
    try {
      $vendor = $workspace . '/vendor';
      file_put_contents($vendor . '/old-common.php', <<<'PHP'
<?php
namespace Assegai\Common\Database;
final class DatabaseName
{
  public static function resolve(string $key, array $config): string
  {
    return $config['name'] ?? $key;
  }
}
PHP);
      file_put_contents($vendor . '/autoload.php', "\n" . <<<'PHP'
$loader = new \Composer\Autoload\ClassLoader();
$loader->addClassMap([
  'Assegai\Common\Database\DatabaseName' => __DIR__ . '/old-common.php',
  'Assegai\Common\Database\WorkspaceDatabaseType' => __DIR__ . '/workspace-type.php',
]);
$loader->register(true);
PHP, FILE_APPEND);
      file_put_contents($vendor . '/workspace-type.php', '<?php namespace Assegai\\Common\\Database; final class WorkspaceDatabaseType {}');
      $code = <<<'PHP'
require $argv[1];
$application = \Assegai\Console\ApplicationFactory::create(getcwd(), ['assegai', 'db:setup']);
$command = $application->find('db:setup');
echo json_encode([
  $command->getName(),
  \Assegai\Common\Database\DatabaseName::resolve('logical', ['database' => 'physical']),
  class_exists(\Assegai\Common\Database\WorkspaceDatabaseType::class),
], JSON_THROW_ON_ERROR);
PHP;
      $result = (new ProcessRunner())->run(
        [PHP_BINARY, '-r', $code, dirname(__DIR__, 2) . '/vendor/autoload.php'],
        $workspace,
      );
      expect($result->status)->toBe(0)
        ->and(json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(['database:setup', 'physical', true]);
    } finally {
      removePackageDiscoveryWorkspace($workspace);
    }
  });

  it('loads command classes declared by installed package manifests', function () {
    $workspace = createPackageDiscoveryWorkspace();

    try {
      $application = ApplicationFactory::create($workspace);

      expect($application->has('database:setup'))->toBeTrue();
      expect($application->find('database:setup'))->toBeInstanceOf(Command::class);
    } finally {
      removePackageDiscoveryWorkspace($workspace);
    }
  });
});
