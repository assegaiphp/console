<?php

namespace Assegai\Console\Core\Packages;

use Assegai\Common\Database\DatabaseName;
use Assegai\Console\Util\Path;
use Assegai\Console\Util\ComposerManifest;
use Composer\Autoload\ClassLoader;
use RuntimeException;

class InstalledPackageExtensionLoader
{
  private static ?ClassLoader $consoleLoader = null;

  /**
   * @return InstalledPackageExtension[]
   */
  public static function load(string $workspace, bool $requireAutoload = true): array
  {
    $vendorPath = ComposerManifest::resolveVendorDirectory($workspace);

    if (!is_dir($vendorPath)) {
      return [];
    }

    if ($requireAutoload) {
      $workspaceAutoload = Path::join($vendorPath, 'autoload.php');

      if (is_file($workspaceAutoload)) {
        // The CLI owns database target selection for both built-in and discovered commands.
        // Resolve this class before a workspace can prepend an older Common autoloader.
        if (!class_exists(DatabaseName::class)) {
          throw new RuntimeException('The Console installation is missing its database name resolver.');
        }
        require_once $workspaceAutoload;
      }
    }

    // Workspace autoloaders can prepend an older Console. Protect discovery
    // itself as well as later commands, without reordering other namespaces.
    self::$consoleLoader ??= new ClassLoader();
    self::$consoleLoader->setPsr4('Assegai\\Console\\', dirname(__DIR__, 2));
    self::$consoleLoader->unregister();
    self::$consoleLoader->register(true);

    $extensions = [];
    $packageManifests = glob($vendorPath . '/*/*/composer.json') ?: [];

    foreach ($packageManifests as $composerJsonPath) {
      $decodedManifest = json_decode(file_get_contents($composerJsonPath) ?: '', true);

      if (!is_array($decodedManifest)) {
        continue;
      }

      $extension = self::fromComposerManifest($decodedManifest, dirname($composerJsonPath));

      if ($extension === null) {
        continue;
      }

      $extensions[] = $extension;
    }

    return $extensions;
  }

  public static function find(string $workspace, string $packageName, bool $requireAutoload = true): ?InstalledPackageExtension
  {
    foreach (self::load($workspace, $requireAutoload) as $extension) {
      if ($extension->packageName === $packageName) {
        return $extension;
      }
    }

    return null;
  }

  public static function resolve(string $workspace, string $nameOrAlias, bool $requireAutoload = true): ?InstalledPackageExtension
  {
    foreach (self::load($workspace, $requireAutoload) as $extension) {
      if ($extension->matches($nameOrAlias)) {
        return $extension;
      }
    }

    return null;
  }

  /**
   * @param array<string, mixed> $manifest
   */
  private static function fromComposerManifest(array $manifest, string $packageRoot): ?InstalledPackageExtension
  {
    $packageName = trim((string) ($manifest['name'] ?? ''));

    if ($packageName === '') {
      return null;
    }

    $assegai = $manifest['extra']['assegai'] ?? null;

    if (!is_array($assegai)) {
      return null;
    }

    $aliases = array_values(array_filter(
      array_map(static fn(mixed $alias): string => is_string($alias) ? trim($alias) : '', (array) ($assegai['aliases'] ?? [])),
      static fn(string $alias): bool => $alias !== '',
    ));

    $commandClasses = array_values(array_filter(
      array_map(static fn(mixed $commandClass): string => is_string($commandClass) ? trim($commandClass) : '', (array) ($assegai['commands'] ?? [])),
      static fn(string $commandClass): bool => $commandClass !== '',
    ));

    $installerClass = isset($assegai['installer']) && is_string($assegai['installer']) && trim($assegai['installer']) !== ''
      ? trim($assegai['installer'])
      : null;

    if ($aliases === [] && $commandClasses === [] && $installerClass === null) {
      return null;
    }

    return new InstalledPackageExtension(
      packageName: $packageName,
      packageRoot: $packageRoot,
      aliases: $aliases,
      commandClasses: $commandClasses,
      installerClass: $installerClass,
    );
  }
}
