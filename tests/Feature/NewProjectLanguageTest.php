<?php

use Assegai\Console\Commands\NewProject;
use Assegai\Console\Core\WorkspaceManager;
use Assegai\Console\Prompts\CliPrompt;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

/** @param callable(string, CommandTester): void $test */
function withNewProjectLanguageTest(string $mode, callable $test): void
{
  $parent = sys_get_temp_dir() . '/assegai-new-language-' . bin2hex(random_bytes(8));
  mkdir($parent);
  file_put_contents($parent . '/mode', $mode);
  // This protocol double checks orchestration and failure handling, not compilation.
  file_put_contents($parent . '/compiler.php', <<<'PHP'
<?php
$command = $argv[1];
$mode = file_get_contents(__DIR__ . '/mode');
file_put_contents(__DIR__ . '/operations', $command . "\n", FILE_APPEND);
if ($mode === 'fail-' . $command) { fwrite(STDERR, 'expected compiler failure'); exit(3); }
if ($mode === 'invalid-json' && $command !== 'list') { echo 'not JSON'; exit(0); }
$document = ['summary' => ['errors' => 0]];
if ($command === 'list') {
  $document = ['commands' => $mode === 'unsupported' ? [] : [
    ['name' => 'init', 'definition' => ['options' => ['framework' => []]]],
    ['name' => 'composer:configure', 'definition' => ['options' => ['build-first' => []]]],
    ['name' => 'build'], ['name' => 'doctor'],
  ]];
} elseif ($command === 'init' && $mode === 'init-errors') {
  $document['summary']['errors'] = 1;
} elseif ($command === 'composer:configure' && $mode !== 'missing-proof') {
  $document['operation'] = ['kind' => 'composer-configure', 'changed' => true, 'dryRun' => false,
    'buildCompleteProject' => true, 'buildCommitted' => true, 'receiptSha256' => 'sha256:' . str_repeat('a', 64)];
} elseif ($command === 'doctor') {
  $document['operation'] = ['kind' => 'doctor', 'readOnly' => true, 'buildStatus' => $mode === 'stale-proof' ? 'invalid' : 'current',
    'inputSha256' => 'sha256:' . str_repeat('b', 64), 'manifestSha256' => 'sha256:' . str_repeat('c', 64)];
}
echo json_encode($document, JSON_THROW_ON_ERROR);
PHP);
  $command = new class extends NewProject {
    protected function createWorkspaceManager(InputInterface $input, OutputInterface $output): WorkspaceManager
    {
      return new class($input, $output, new FormatterHelper(), new QuestionHelper()) extends WorkspaceManager {
        public function install(): int
        {
          file_put_contents(dirname($this->projectPath ?? '') . '/operations', "install\n", FILE_APPEND);
          return file_get_contents(dirname($this->projectPath ?? '') . '/mode') === 'fail-install' ? 1 : 0;
        }
        public function refreshAutoload(): int
        {
          file_put_contents(dirname($this->projectPath ?? '') . '/operations', "refresh\n", FILE_APPEND);
          return file_get_contents(dirname($this->projectPath ?? '') . '/mode') === 'fail-refresh' ? 1 : 0;
        }
      };
    }
  };
  CliPrompt::fake(['text' => ['', '0.0.1', 'acme/demo', 'Acme\\Demo\\']]);
  try {
    $test($parent, new CommandTester($command));
  } finally {
    CliPrompt::flushFake();
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($parent, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
      if ($item->isDir() && !$item->isLink()) {
        rmdir($item->getPathname());
      } else {
        unlink($item->getPathname());
      }
    }
    rmdir($parent);
  }
}

it('keeps new projects native PHP by default', function () {
  withNewProjectLanguageTest('success', function (string $parent, CommandTester $tester): void {
    expect($tester->execute(['name' => 'demo', '--directory' => $parent, '--skip-git' => true]))->toBe(0);
    expect(is_file($parent . '/demo/src/AppModule.php'))->toBeTrue();
    expect(is_file($parent . '/demo/src/AppModule.ppphp'))->toBeFalse();
    expect(file_get_contents($parent . '/operations'))->toBe("install\n");
    $composer = json_decode(file_get_contents($parent . '/demo/composer.json') ?: '', true);
    expect($composer['require'][PACKAGE_NAME_CORE])->toBe('^0.11.1');
  });
});

it('requires a supported explicit compiler before creating a ++PHP project', function (string $mode, bool $provideCompiler) {
  withNewProjectLanguageTest($mode, function (string $parent, CommandTester $tester) use ($provideCompiler): void {
    $input = ['name' => 'demo', '--directory' => $parent, '--skip-git' => true, '--language' => 'ppphp'];
    if ($provideCompiler) {
      $input['--compiler'] = $parent . '/compiler.php';
    }
    expect($tester->execute($input))->toBe(2);
    expect(is_dir($parent . '/demo'))->toBeFalse();
    expect($tester->getDisplay())->not->toContain('Project ready.');
  });
})->with([['success', false], ['unsupported', true]]);

it('creates mixed sources and requires the complete compiler and Composer sequence before success', function () {
  withNewProjectLanguageTest('success', function (string $parent, CommandTester $tester): void {
    expect($tester->execute(['name' => 'demo', '--directory' => $parent, '--skip-git' => true,
      '--language' => 'ppphp', '--compiler' => $parent . '/compiler.php']))->toBe(0);
    expect(file_get_contents($parent . '/operations'))->toBe("list\ninstall\ninit\ncomposer:configure\nrefresh\nbuild\ndoctor\n");
    expect(file_get_contents($parent . '/demo/src/AppModule.ppphp'))->toContain('declare(strict_types=1);', 'namespace Acme\\Demo;');
    expect(file_get_contents($parent . '/demo/src/AppController.ppphp'))->toContain('declare(strict_types=1);');
    expect(is_file($parent . '/demo/src/AppModule.php'))->toBeFalse();
    expect(is_file($parent . '/demo/src/AppService.php'))->toBeTrue();
    expect(is_file($parent . '/demo/app.php'))->toBeTrue();
    $config = json_decode(file_get_contents($parent . '/demo/assegai.json') ?: '', true);
    expect($config['language'])->toBe('ppphp');
    expect($config['sourceNamespace'])->toBe('Acme\\Demo');
    $composer = json_decode(file_get_contents($parent . '/demo/composer.json') ?: '', true);
    expect($composer['require'][PACKAGE_NAME_CORE])->toBe('^0.11.1');
    expect($tester->getDisplay())->toContain('Project ready.');
  });
});

it('does not report success when any setup stage or its evidence fails', function (string $mode) {
  withNewProjectLanguageTest($mode, function (string $parent, CommandTester $tester): void {
    expect($tester->execute(['name' => 'demo', '--directory' => $parent, '--skip-git' => true,
      '--language' => 'ppphp', '--compiler' => $parent . '/compiler.php']))->toBe(1);
    expect($tester->getDisplay())->not->toContain('Project ready.');
    $operations = file_get_contents($parent . '/operations') ?: '';
    if (in_array(file_get_contents($parent . '/mode'), ['fail-install', 'fail-init', 'init-errors', 'invalid-json', 'fail-composer:configure', 'missing-proof'], true)) {
      expect($operations)->not->toContain("refresh\n");
    }
    if (file_get_contents($parent . '/mode') === 'fail-refresh') {
      expect($operations)->not->toContain("build\n");
    }
  });
})->with(['fail-install', 'fail-init', 'init-errors', 'invalid-json', 'fail-composer:configure', 'missing-proof', 'fail-refresh', 'fail-build', 'fail-doctor', 'stale-proof']);
