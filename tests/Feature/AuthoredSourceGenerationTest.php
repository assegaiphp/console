<?php

use Assegai\Console\Api\WorkspaceApiBridge;
use Assegai\Console\Commands\Generate;
use Assegai\Console\Core\Packages\RootModuleIntegrator;
use Assegai\Console\Core\Packages\InstalledPackageExtensionLoader;
use Assegai\Console\Core\SourceLayout;
use Assegai\Console\Util\ComposerManifest;
use Assegai\Console\WebComponents\Scanner\WebComponentScanner;
use Assegai\Console\WebComponents\WebComponentGroupResolver;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/** @param callable(string): void $test */
function withAuthoredSourceWorkspace(callable $test): void
{
  $workspace = sys_get_temp_dir() . '/assegai-authored-' . bin2hex(random_bytes(8));
  mkdir($workspace . '/app/Core', 0755, true);
  mkdir($workspace . '/vendor');
  file_put_contents($workspace . '/vendor/autoload.php', '<?php');
  file_put_contents($workspace . '/bootstrap.php', '<?php throw new RuntimeException("Do not execute discovery inputs");');
  file_put_contents($workspace . '/app.php', '<?php throw new RuntimeException("Do not construct an app during discovery");');
  file_put_contents($workspace . '/assegai.json', json_encode([
    'sourceRoot' => 'app', 'sourceNamespace' => 'Acme\\Catalog', 'language' => 'ppphp',
  ], JSON_THROW_ON_ERROR));
  file_put_contents($workspace . '/composer.json', json_encode([
    'autoload' => ['psr-4' => ['Acme\\Catalog\\' => 'emitted/app/']],
    'extra' => ['assegai' => ['appFactory' => 'app.php', 'rootModule' => 'Acme\\Catalog\\Core\\KernelModule']],
  ], JSON_THROW_ON_ERROR));
  file_put_contents($workspace . '/app/Core/KernelModule.ppphp', <<<'PHP'
<?php
declare(strict_types=1);
namespace Acme\Catalog\Core;
use Assegai\Core\Attributes\Modules\Module;
#[Module(imports: [], providers: [], controllers: [], declarations: [])]
final class KernelModule {}
PHP);

  try {
    $test($workspace);
  } finally {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
      if ($item->isDir() && !$item->isLink()) {
        rmdir($item->getPathname());
      } else {
        unlink($item->getPathname());
      }
    }
    rmdir($workspace);
  }
}

it('generates typed authored sources and wires the explicit root independently of projected autoloading', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'service', 'name' => 'Members/profile', '--directory' => $workspace]))->toBe(0);
    $source = file_get_contents($workspace . '/app/Members/Profile/ProfileService.ppphp');
    expect($source)->toContain('declare(strict_types=1);', 'namespace Acme\\Catalog\\Members\\Profile;');
    expect(file_get_contents($workspace . '/app/Core/KernelModule.ppphp'))
      ->toContain('use Acme\\Catalog\\Members\\Profile\\ProfileService;', 'providers: [ProfileService::class]');
    expect(is_dir($workspace . '/src'))->toBeFalse();
  });
});

it('renders every maintained source schematic for the selected language', function (string $schematic, string $filename) {
  withAuthoredSourceWorkspace(function (string $workspace) use ($schematic, $filename): void {
    $tester = new CommandTester(new Generate());
    expect($tester->execute([
      'schematic' => $schematic, 'name' => 'sample', '--directory' => $workspace, '--path' => 'Features', '--flat' => true,
    ]))->toBe(0);
    $source = file_get_contents($workspace . '/app/Features/' . $filename . '.ppphp');
    expect($source)->toContain('declare(strict_types=1);', 'namespace Acme\\Catalog\\Features;');
    if ($schematic === 'interceptor') {
      expect($source)->toContain('use ($context): ExecutionContext');
    }
    if ($schematic === 'page') {
      expect($source)->toContain('getSamplePage(): ComponentInterface throws ReflectionException, ContainerException');
      expect(file_get_contents($workspace . '/app/Features/SampleController.ppphp'))
        ->toContain('getSamplePage(): ComponentInterface throws ReflectionException, ContainerException');
    }
  });
})->with([
  ['class', 'Sample'], ['interface', 'SampleInterface'], ['enum', 'Sample'],
  ['service', 'SampleService'], ['controller', 'SampleController'], ['module', 'SampleModule'],
  ['guard', 'SampleGuard'], ['pipe', 'SamplePipe'], ['interceptor', 'SampleInterceptor'],
  ['queue-processor', 'SampleProcessor'], ['component', 'SampleComponent'],
  ['page', 'SampleService'], ['resource', 'SampleService'],
]);

it('uses the closest mixed-language module and keeps paired Web Component assets beside source', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    mkdir($workspace . '/app/Features');
    file_put_contents($workspace . '/app/Features/FeaturesModule.php', '<?php namespace Acme\\Catalog\\Features; use Assegai\\Core\\Attributes\\Modules\\Module; #[Module(declarations: [])] class FeaturesModule {}');
    $root = file_get_contents($workspace . '/app/Core/KernelModule.ppphp');
    $tester = new CommandTester(new Generate());
    expect($tester->execute([
      'schematic' => 'component', 'name' => 'sample', '--directory' => $workspace, '--path' => 'app/Features', '--flat' => true, '--wc' => true,
    ]))->toBe(0);
    expect(file_get_contents($workspace . '/app/Features/FeaturesModule.php'))->toContain('SampleComponent::class');
    expect(file_get_contents($workspace . '/app/Core/KernelModule.ppphp'))->toBe($root);
    expect(is_file($workspace . '/app/Features/SampleComponent.wc.ts'))->toBeTrue();
    expect(is_file($workspace . '/app/Features/SampleComponent.twig'))->toBeTrue();
    expect(is_file($workspace . '/app/WebComponents/runtime/index.ts'))->toBeTrue();
    expect((new WebComponentScanner())->scan($workspace))->toHaveCount(1);
    expect((new WebComponentScanner())->scan($workspace)[0]['relativePath'])->toBe('app/Features/SampleComponent.wc.ts');
    expect((new WebComponentGroupResolver())->resolve($workspace)[0]->sources)->toBe([realpath($workspace) . '/app']);
  });
});

it('preserves custom stub contents and exposes explicit language extension tokens', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    mkdir($workspace . '/schematics/custom', 0755, true);
    file_put_contents($workspace . '/schematics/custom/schematic.json', json_encode([
      'name' => 'custom', 'description' => 'Custom source',
      'arguments' => [['name' => 'name', 'required' => true]],
      'templates' => [['source' => 'source.stub', 'target' => '__SOURCE_ROOT__/__NAME____SOURCE_EXTENSION__']],
    ], JSON_THROW_ON_ERROR));
    $stub = '<?php namespace __BASE_NAMESPACE__; string $message = "owned by the stub";';
    file_put_contents($workspace . '/schematics/custom/source.stub', $stub);
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'custom', 'name' => 'sample', '--directory' => $workspace]))->toBe(0);
    expect(file_get_contents($workspace . '/app/Sample.ppphp'))->toBe(str_replace('__BASE_NAMESPACE__', 'Acme\\Catalog', $stub));
  });
});

it('supports a per-command language override without changing workspace settings', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    $config = file_get_contents($workspace . '/assegai.json');
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'service', 'name' => 'sample', '--directory' => $workspace, '--language' => 'php']))->toBe(0);
    expect(file_get_contents($workspace . '/app/Sample/SampleService.php'))->not->toContain('declare(strict_types=1);');
    expect(file_get_contents($workspace . '/assegai.json'))->toBe($config);
  });
});

it('keeps native PHP page error documentation without adding ++PHP clauses', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'page', 'name' => 'sample', '--directory' => $workspace, '--language' => 'php']))->toBe(0);
    foreach (['Service', 'Controller'] as $kind) {
      $source = file_get_contents($workspace . '/app/Sample/Sample' . $kind . '.php');
      expect($source)->toContain('@throws ReflectionException', '@throws ContainerException');
      expect($source)->not->toContain(' throws ');
    }
  });
});

it('uses explicit identity for API and package discovery without executing the factory', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    unlink($workspace . '/vendor/autoload.php');
    expect((new WorkspaceApiBridge($workspace))->resolveRootModuleClass())->toBe('Acme\\Catalog\\Core\\KernelModule');
    expect(RootModuleIntegrator::resolveRootModuleFilename($workspace))->toBe('Core/KernelModule.ppphp');
    expect(RootModuleIntegrator::importModule($workspace, ['Vendor\\EventsModule'], ['EventsModule::class'], new BufferedOutput()))->toBe(0);
    expect(file_get_contents($workspace . '/app/Core/KernelModule.ppphp'))->toContain('EventsModule::class');
  });
});

it('rejects ambiguous authored classes and unsafe output paths', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    copy($workspace . '/app/Core/KernelModule.ppphp', $workspace . '/app/Core/KernelModule.php');
    $layout = SourceLayout::load($workspace);
    expect(fn() => $layout->findSourceFile('Core/KernelModule'))->toThrow(RuntimeException::class, 'Ambiguous authored class');
    expect(fn() => $layout->resolveOutputPath('app/Core/KernelModule.ppphp'))->toThrow(RuntimeException::class, 'other language extension');
    expect(fn() => $layout->resolveDestination('../escaped.php'))->toThrow(RuntimeException::class);
    symlink($workspace . '/vendor', $workspace . '/app/Linked');
    expect(fn() => $layout->resolveDestination('app/Linked/Escaped.php'))->toThrow(RuntimeException::class);
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'service', 'name' => 'sample', '--directory' => $workspace, '--language' => 'javascript']))->toBe(1);
    expect($tester->getDisplay())->toContain('Supported source languages: php, ppphp.');
  });
});

it('requires authored namespace ownership when runtime mappings no longer identify it', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    file_put_contents($workspace . '/assegai.json', '{"sourceRoot":"app","language":"ppphp"}');
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'class', 'name' => 'sample', '--directory' => $workspace]))->toBe(1);
    expect($tester->getDisplay())->toContain('Set sourceNamespace in assegai.json');
    expect(is_dir($workspace . '/app/Sample'))->toBeFalse();
  });
});

it('preserves an existing source when the requested language would create a duplicate class', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    mkdir($workspace . '/app/Sample');
    $existing = '<?php namespace Acme\\Catalog\\Sample; final class SampleService {}';
    file_put_contents($workspace . '/app/Sample/SampleService.php', $existing);
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'service', 'name' => 'sample', '--directory' => $workspace]))->toBe(1);
    expect($tester->getDisplay())->toContain('other language extension already exists');
    expect(file_get_contents($workspace . '/app/Sample/SampleService.php'))->toBe($existing);
    expect(is_file($workspace . '/app/Sample/SampleService.ppphp'))->toBeFalse();
    expect($tester->execute(['schematic' => 'service', 'name' => 'escape', '--directory' => $workspace, '--path' => '../outside']))->toBe(1);
    expect($tester->getDisplay())->toContain('dot segments');
  });
});

it('discovers package extensions and generators from the Composer-owned dependency directory', function () {
  withAuthoredSourceWorkspace(function (string $workspace): void {
    mkdir($workspace . '/dependencies');
    rename($workspace . '/vendor', $workspace . '/dependencies/vendor');
    $manifest = ComposerManifest::load($workspace);
    $manifest['config'] = ['vendor-dir' => 'dependencies/vendor'];
    ComposerManifest::save($workspace, $manifest);
    $package = $workspace . '/dependencies/vendor/acme/schematics';
    mkdir($package, 0755, true);
    file_put_contents($package . '/composer.json', json_encode([
      'name' => 'acme/schematics',
      'extra' => ['assegai' => ['aliases' => ['acme-package'], 'schematics' => ['schematic.json']]],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($package . '/schematic.json', json_encode([
      'name' => 'package-source', 'arguments' => [['name' => 'name', 'required' => true]],
      'templates' => [['source' => 'source.stub', 'target' => '__SOURCE_ROOT__/__NAME____SOURCE_EXTENSION__']],
    ], JSON_THROW_ON_ERROR));
    file_put_contents($package . '/source.stub', '<?php namespace __BASE_NAMESPACE__; final class __NAME__ {}');
    file_put_contents($workspace . '/dependencies/vendor/autoload.php', '<?php file_put_contents(__DIR__ . "/loaded", "ok");');
    expect(InstalledPackageExtensionLoader::resolve($workspace, 'acme-package', false)?->packageName)->toBe('acme/schematics');
    expect(is_file($workspace . '/dependencies/vendor/loaded'))->toBeFalse();
    $tester = new CommandTester(new Generate());
    expect($tester->execute(['schematic' => 'package-source', 'name' => 'sample', '--directory' => $workspace]))->toBe(0);
    expect(file_get_contents($workspace . '/dependencies/vendor/loaded'))->toBe('ok');
    expect(file_get_contents($workspace . '/app/Sample.ppphp'))->toContain('namespace Acme\\Catalog;');
  });
});
