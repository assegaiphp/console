<?php

namespace Assegai\Console\Core\Schematics\Registry;

use Assegai\Console\Util\Path;
use Assegai\Console\Util\ComposerManifest;

class PackageSchematicLoader
{
  /**
   * @return SchematicDefinition[]
   */
  public static function load(string $workspace): array
  {
    if (! SchematicWorkspaceConfig::shouldDiscoverPackages($workspace)) {
      return [];
    }

    $vendorPath = ComposerManifest::resolveVendorDirectory($workspace);

    if (! is_dir($vendorPath)) {
      return [];
    }

    $definitions = [];
    $packageManifests = glob($vendorPath . '/*/*/composer.json') ?: [];

    foreach ($packageManifests as $composerJsonPath) {
      $decodedManifest = json_decode(file_get_contents($composerJsonPath) ?: '', true);

      if (! is_array($decodedManifest)) {
        continue;
      }

      $schematics = $decodedManifest['extra']['assegai']['schematics'] ?? [];

      if (! is_array($schematics) || $schematics === []) {
        continue;
      }

      $packageRoot = dirname($composerJsonPath);
      $packageName = (string) ($decodedManifest['name'] ?? $packageRoot);

      foreach ($schematics as $relativeManifestPath) {
        if (! is_string($relativeManifestPath) || trim($relativeManifestPath) === '') {
          continue;
        }

        $manifestPath = Path::join($packageRoot, trim($relativeManifestPath, '/'));

        $definitions[] = SchematicManifestLoader::loadFromFile(
          $manifestPath,
          'package',
          $packageName . ':' . $relativeManifestPath,
        );
      }
    }

    return $definitions;
  }
}
