<?php

namespace Assegai\Console\Core\Packages;

use Assegai\Console\Core\ApplicationMetadata;
use Assegai\Console\Core\SourceLayout;
use Assegai\Console\Util\Path;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

class RootModuleIntegrator
{
  public static function resolveRootModuleFilename(string $workspace): ?string
  {
    $layout = SourceLayout::load($workspace);
    $rootModule = ApplicationMetadata::getRootModule($workspace);
    if ($rootModule !== null) {
      $filename = $layout->findClassFile($rootModule);
      if ($filename === null) {
        throw new \RuntimeException('The declared root module is missing from the authored source tree: ' . $rootModule);
      }
      return substr($filename, strlen($layout->sourceDirectory) + 1);
    }
    $bootstrapFile = Path::join($workspace, BOOTSTRAP_FILE);

    if (is_file($bootstrapFile)) {
      $contents = file_get_contents($bootstrapFile);

      if ($contents !== false && preg_match('/AssegaiFactory::(?:create|createFromProject)\(\s*([\\\\A-Za-z0-9_]+)::class/', $contents, $matches)) {
        $candidate = trim($matches[1]);
        $basename = basename(str_replace('\\', '/', $candidate));

        if ($basename !== '') {
          return preg_replace('/\.php$/', '', $basename) ?: null;
        }
      }
    }

    return $layout->findSourceFile('AppModule') !== null ? 'AppModule' : null;
  }

  /**
   * @param string[] $useStatements
   * @param string[] $imports
   */
  public static function importModule(string $workspace, array $useStatements, array $imports, OutputInterface $output): int
  {
    $moduleFilename = self::resolveRootModuleFilename($workspace);

    if ($moduleFilename === null) {
      $output->writeln('<comment>Skipped root module update because the root module could not be detected.</comment>');
      return Command::SUCCESS;
    }

    $previousWorkingDirectory = getcwd() ?: $workspace;
    chdir($workspace);

    try {
      return update_module_file([
        'use' => $useStatements,
        'imports' => $imports,
      ], $moduleFilename, $output);
    } finally {
      chdir($previousWorkingDirectory);
    }
  }
}
