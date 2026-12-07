<?php

use Assegai\Console\Commands\Serve;
use Assegai\Console\Util\ProcessRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function createServeWorkspace(): string
{
  $workspace = sys_get_temp_dir() . '/' . uniqid('serve-command-', true);

  if (!mkdir($workspace . '/public', 0755, true) && !is_dir($workspace . '/public')) {
    throw new RuntimeException("Failed to create test workspace: $workspace");
  }

  file_put_contents($workspace . '/bootstrap.php', "<?php\n");
  file_put_contents($workspace . '/public/index.php', "<?php\nreturn false;\n");
  file_put_contents($workspace . '/assegai.json', json_encode([
    'development' => [
      'server' => [
        'runtime' => 'php',
        'host' => '127.0.0.1',
        'port' => 5050,
        'openBrowser' => false,
      ],
    ],
    'apiDocs' => [
      'enabled' => true,
      'exportOnServe' => false,
      'exportPath' => 'generated/openapi.json',
    ],
    'webComponents' => [
      'enabled' => true,
      'output' => 'public/js/assegai-components.min.js',
      'hotReload' => [
        'enabled' => true,
        'path' => 'public/.assegai/wc-hot-reload.json',
      ],
    ],
  ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

  $canonicalWorkspace = realpath($workspace);

  if ($canonicalWorkspace === false) {
    throw new RuntimeException("Failed to canonicalize test workspace: $workspace");
  }

  return $canonicalWorkspace;
}

function deleteServeWorkspace(string $directory): void
{
  if (!is_dir($directory)) {
    return;
  }

  $items = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
  );

  foreach ($items as $item) {
    if ($item->isDir() && !$item->isLink()) {
      rmdir($item->getPathname());
      continue;
    }

    unlink($item->getPathname());
  }

  rmdir($directory);
}

/** @param array<string, mixed> $capabilities */
function createDevelopmentCompilerFixture(string $workspace, array $capabilities = []): string
{
  $document = array_replace([
    'formatVersion' => 1, 'kind' => 'development-capabilities', 'sessionProtocol' => 1,
    'nativePlanProtocol' => 1, 'frameworks' => ['assegai'], 'runtimes' => ['php'], 'processTreeSupport' => true,
    'explicitRuntimePathsRequired' => true,
  ], $capabilities);
  $filename = $workspace . '/compiler.php';
  file_put_contents($filename, '<?php if (array_slice($argv, 1) !== ["dev", "--capabilities", "--format=json"]) { exit(3); } file_put_contents(__DIR__ . "/engine-query.txt", "queried"); echo ' . var_export(json_encode($document, JSON_THROW_ON_ERROR), true) . ';');
  return $filename;
}

/** @return array<string, string> */
function createCompiledServeOptions(string $workspace): array
{
  $owner = $workspace . '.runtime';
  foreach (['', '/state', '/secrets', '/generations'] as $relative) mkdir($owner . $relative, 0700);
  file_put_contents($owner . '/secrets/test.env', 'APP_SECRET_KEY=not-for-command-output');
  chmod($owner . '/secrets/test.env', 0600);
  file_put_contents($owner . '/composer.php', '<?php throw new RuntimeException("Composer must not execute in native forwarding fixtures.");');
  return ['--state' => $owner . '/state', '--environment' => $owner . '/secrets/test.env',
    '--composer' => $owner . '/composer.php', '--generation-parent' => $owner . '/generations'];
}

describe('Serve', function () {
  it('rejects numeric OpenSwoole settings keys', function () {
    $command = new class extends Serve {
      /** @param array<array-key, mixed> $settings */
      public function inspectSettings(array $settings): ?string
      {
        return $this->validateOpenSwooleSettings($settings);
      }
    };
    expect($command->inspectSettings([0 => 'workerNum']))->toContain('Unsupported OpenSwoole setting [0]');
  });

  it('selects canonical console entrypoints from the raw program path', function () {
    $workspace = createServeWorkspace();
    $previous = $_SERVER['argv'];
    try {
      $_SERVER['argv'][0] = $workspace . '/public/../bootstrap.php';
      $command = new class extends Serve {
        public function entrypoint(): ?string { return $this->resolveConsoleEntrypoint(); }
      };
      expect($command->entrypoint())->toBe($workspace . '/bootstrap.php');
    } finally {
      $_SERVER['argv'] = $previous;
      deleteServeWorkspace($workspace);
    }
  });

  it('preserves native console entrypoint fallback for malformed or unavailable raw paths', function (mixed $value) {
    $workspace = createServeWorkspace();
    $previous = $_SERVER['argv'];
    try {
      $_SERVER['argv'][0] = $value === 'directory' ? $workspace . '/public' : $value;
      $command = new class extends Serve {
        public function entrypoint(): ?string { return $this->resolveConsoleEntrypoint(); }
      };
      expect($command->entrypoint())->toBe(realpath(__DIR__ . '/../../bin/assegai'));
    } finally {
      $_SERVER['argv'] = $previous;
      deleteServeWorkspace($workspace);
    }
  })->with(['absent' => [null], 'integer' => [123], 'array' => [[]], 'missing' => ['/not/a/console/entrypoint'], 'directory' => ['directory']]);

  it('resolves a relative serve root before building the server command', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    chdir(dirname($workspace));

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = [
            'type' => 'serve',
            'command' => $command,
            'workingDirectory' => $workingDirectory,
          ];

          return Command::SUCCESS;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => basename($workspace),
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(1);
      expect($command->calls[0]['workingDirectory'])->toBe($workspace);
      expect($command->calls[0]['command'])->toContain('-t ' . escapeshellarg($workspace . '/public'));
      expect($command->calls[0]['command'])->toContain(escapeshellarg($workspace . '/public/index.php'));
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('selects a native PHP router independently of the public document root', function (
    bool $hasPublicRouter,
    bool $legacyRouter,
    string $expectedRouter,
  ) {
    $workspace = createServeWorkspace();
    try {
      copy($workspace . '/public/index.php', $workspace . '/index.php');
      if (!$hasPublicRouter) {
        unlink($workspace . '/public/index.php');
      }

      $command = new class extends Serve {
        /** @var list<string> */
        public array $commands = [];

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->commands[] = $command;
          return Command::SUCCESS;
        }
      };
      $tester = new CommandTester($command);
      $options = ['--root' => $workspace];
      if ($legacyRouter) {
        $options['--legacy-router'] = true;
      }

      expect($tester->execute($options))->toBe(Command::SUCCESS)
        ->and($command->commands)->toHaveCount(1)
        ->and($command->commands[0])->toContain(
          '-t ' . escapeshellarg($workspace . '/public') . ' ' . escapeshellarg($workspace . '/' . $expectedRouter),
          'ASSEGAI_WC_HOT_RELOAD=0',
        );
    } finally {
      deleteServeWorkspace($workspace);
    }
  })->with([
    'root router only' => [false, false, 'index.php'],
    'public router takes precedence' => [true, false, 'public/index.php'],
    'explicit root router override' => [true, true, 'index.php'],
  ]);

  it('rejects a malformed public router even when the root router is valid', function (?string $target) {
    $workspace = createServeWorkspace();
    try {
      $publicRouter = $workspace . '/public/index.php';
      rename($publicRouter, $workspace . '/index.php');
      if ($target === null) {
        mkdir($publicRouter);
      } elseif (!symlink($workspace . '/' . $target, $publicRouter)) {
        \PHPUnit\Framework\TestCase::markTestSkipped('This filesystem cannot create file symlinks.');
      }

      $command = new class extends Serve {
        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          throw new LogicException('An invalid router reached server startup.');
        }
      };
      $tester = new CommandTester($command);

      expect($tester->execute(['--root' => $workspace]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('public/index.php must be a regular file');
    } finally {
      deleteServeWorkspace($workspace);
    }
  })->with(['directory' => [null], 'symlink' => ['index.php'], 'dangling symlink' => ['missing.php']]);

  it('rejects a missing or aliased public root before any startup work', function (bool $symlink) {
    $workspace = createServeWorkspace();
    try {
      unlink($workspace . '/public/index.php');
      rmdir($workspace . '/public');
      if ($symlink && !symlink($workspace, $workspace . '/public')) {
        \PHPUnit\Framework\TestCase::markTestSkipped('This filesystem cannot create directory symlinks.');
      }

      $command = new class extends Serve {
        protected function exportApiDocsIfConfigured(string $root, \Symfony\Component\Console\Output\OutputInterface $output): int
        {
          throw new LogicException('Invalid layout reached API export.');
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          throw new LogicException('Invalid layout reached server startup.');
        }
      };
      $tester = new CommandTester($command);

      expect($tester->execute(['--root' => $workspace]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('real public/ directory');
    } finally {
      deleteServeWorkspace($workspace);
    }
  })->with(['missing directory' => [false], 'symlink to project root' => [true]]);

  it('resolves parent-relative serve roots from the current directory', function () {
    $workspace = createServeWorkspace();
    $currentDirectory = dirname($workspace) . '/' . uniqid('serve-current-', true);
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    if (!mkdir($currentDirectory, 0755, true) && !is_dir($currentDirectory)) {
      throw new RuntimeException('Failed to create test current directory: ' . $currentDirectory);
    }

    chdir($currentDirectory);

    try {
      $command = new class extends Serve {
        public function exposeProjectRoot(string $root): string
        {
          return $this->resolveProjectRoot($root);
        }
      };

      $relativeRoot = '../' . basename($workspace);

      expect($command->exposeProjectRoot($relativeRoot))->toBe($workspace);
    } finally {
      chdir($previousWorkingDirectory);
      rmdir($currentDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('resolves symlinked serve roots before collapsing parent segments', function () {
    $workspace = createServeWorkspace();
    $baseDirectory = dirname($workspace) . '/' . uniqid('serve-symlink-base-', true);
    $currentTarget = dirname($workspace) . '/' . uniqid('serve-symlink-current-', true);
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    if (!mkdir($baseDirectory, 0755, true) && !is_dir($baseDirectory)) {
      throw new RuntimeException('Failed to create test base directory: ' . $baseDirectory);
    }

    if (!mkdir($currentTarget, 0755, true) && !is_dir($currentTarget)) {
      throw new RuntimeException('Failed to create test symlink target: ' . $currentTarget);
    }

    $linkPath = $baseDirectory . '/link';

    if (!symlink($currentTarget, $linkPath)) {
      throw new RuntimeException('Failed to create test symlink: ' . $linkPath);
    }

    chdir($baseDirectory);

    try {
      $command = new class extends Serve {
        public function exposeProjectRoot(string $root): string
        {
          return $this->resolveProjectRoot($root);
        }
      };

      $relativeRoot = 'link/../' . basename($workspace);

      expect($command->exposeProjectRoot($relativeRoot))->toBe($workspace);
    } finally {
      chdir($previousWorkingDirectory);
      if (is_link($linkPath)) {
        unlink($linkPath);
      }
      rmdir($currentTarget);
      rmdir($baseDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('does not prepend the current directory to Windows absolute serve roots', function () {
    $command = new class extends Serve {
      public function exposeProjectRoot(string $root): string
      {
        return $this->resolveProjectRoot($root);
      }
    };

    expect($command->exposeProjectRoot('C:\app'))->toBe('C:/app');
    expect($command->exposeProjectRoot('C:/app'))->toBe('C:/app');
  });

  it('runs serve shell commands from the project root', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    try {
      $command = new class extends Serve {
        public function runProbe(string $command, string $workingDirectory): int
        {
          return $this->runServeCommand($command, $workingDirectory);
        }
      };

      $status = $command->runProbe(
        escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('file_put_contents("cwd.txt", getcwd());'),
        $workspace,
      );

      expect($status)->toBe(Command::SUCCESS);
      expect(file_get_contents($workspace . '/cwd.txt') ?: '')->toBe($workspace);
      expect(getcwd())->toBe($previousWorkingDirectory);
    } finally {
      deleteServeWorkspace($workspace);
    }
  });

  it('starts the Web Components watcher in dev mode and keeps normal serve untouched', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if (false === $previousWorkingDirectory) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    chdir($workspace);

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        /** @return resource|false */
        protected function startWebComponentWatchProcess(string $root, \Symfony\Component\Console\Output\OutputInterface $output): mixed
        {
          $this->calls[] = ['type' => 'watch', 'root' => $root];

          return fopen('php://temp', 'r+');
        }

        protected function stopWebComponentWatchProcess(mixed $process, string $root): void
        {
          if (is_resource($process)) {
            fclose($process);
          }

          $this->calls[] = ['type' => 'stop-watch', 'root' => $root];
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return Command::SUCCESS;
        }
      };

      $commandTester = new CommandTester($command);
      $status = $commandTester->execute([
        '--root' => $workspace,
        '--dev' => true,
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(3);
      expect($command->calls[0])->toMatchArray([
        'type' => 'watch',
        'root' => $workspace,
      ]);
      expect($command->calls[1]['type'])->toBe('serve');
      expect($command->calls[1]['command'])->toContain("ASSEGAI_RUNTIME='php'");
      expect($command->calls[1]['command'])->toContain("php -S '127.0.0.1:5050'");
      expect($command->calls[1]['command'])->toContain('-t ' . escapeshellarg($workspace . '/public'));
      expect($command->calls[1]['command'])->toContain($workspace . '/public/index.php');
      expect($command->calls[2])->toMatchArray([
        'type' => 'stop-watch',
        'root' => $workspace,
      ]);
      expect($commandTester->getDisplay())->toContain('Assegai dev server listening on http://127.0.0.1:5050 using the php runtime');

      $regularServe = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        protected function startWebComponentWatchProcess(string $root, \Symfony\Component\Console\Output\OutputInterface $output): mixed
        {
          $this->calls[] = ['type' => 'watch', 'root' => $root];
          return null;
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return Command::SUCCESS;
        }
      };

      $regularTester = new CommandTester($regularServe);
      $status = $regularTester->execute([
        '--root' => $workspace,
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($regularServe->calls)->toHaveCount(1);
      expect($regularServe->calls[0]['type'])->toBe('serve');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });


  it('treats interrupted serve exits as a normal shutdown in dev mode', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    chdir($workspace);

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        /** @return resource|false */
        protected function startWebComponentWatchProcess(string $root, \Symfony\Component\Console\Output\OutputInterface $output): mixed
        {
          $this->calls[] = ['type' => 'watch', 'root' => $root];

          return fopen('php://temp', 'r+');
        }

        protected function stopWebComponentWatchProcess(mixed $process, string $root): void
        {
          if (is_resource($process)) {
            fclose($process);
          }

          $this->calls[] = ['type' => 'stop-watch', 'root' => $root];
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return 130;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
        '--dev' => true,
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(3);
      expect($command->calls[2])->toMatchArray([
        'type' => 'stop-watch',
        'root' => $workspace,
      ]);
      expect($tester->getDisplay())->not->toContain('Failed to serve the project');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('can export OpenAPI on serve when configured', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    $config = json_decode(file_get_contents($workspace . '/assegai.json') ?: '', true);
    $config['apiDocs']['exportOnServe'] = true;
    file_put_contents($workspace . '/assegai.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chdir($workspace);

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        protected function writeOpenApiExport(string $root, string $outputFile, \Symfony\Component\Console\Output\OutputInterface $output): int
        {
          $this->calls[] = ['type' => 'export-openapi', 'root' => $root, 'output' => $outputFile];
          return Command::SUCCESS;
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return Command::SUCCESS;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(2);
      expect($command->calls[0])->toMatchArray([
        'type' => 'export-openapi',
        'root' => $workspace,
        'output' => $workspace . '/generated/openapi.json',
      ]);
      expect($command->calls[1]['type'])->toBe('serve');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('can boot the OpenSwoole runtime through the serve command', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    $config = json_decode(file_get_contents($workspace . '/assegai.json') ?: '', true);
    $config['development']['server']['runtime'] = 'openswoole';
    $config['development']['server']['host'] = '127.0.0.1';
    $config['development']['server']['port'] = 9510;
    file_put_contents($workspace . '/assegai.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chdir($workspace);

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return null;
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return Command::SUCCESS;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(1);
      expect($command->calls[0]['command'])->toContain("ASSEGAI_RUNTIME='openswoole'");
      expect($command->calls[0]['command'])->toContain("ASSEGAI_HOST='127.0.0.1'");
      expect($command->calls[0]['command'])->toContain("ASSEGAI_PORT='9510'");
      expect($command->calls[0]['command'])->toContain("ASSEGAI_WORKING_DIR='$workspace'");
      expect($command->calls[0]['command'])->toContain(escapeshellarg(PHP_BINARY));
      expect($command->calls[0]['command'])->toContain($workspace . '/bootstrap.php');
      expect($command->calls[0]['command'])->not->toContain('php -S');
      expect($tester->getDisplay())->toContain('using the openswoole runtime');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('fails early when the selected runtime is unavailable', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    chdir($workspace);

    try {
      $command = new class extends Serve {
        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return $runtime === 'openswoole'
            ? 'The OpenSwoole runtime requires the openswoole PHP extension. Install and enable ext-openswoole before serving with --runtime=openswoole.'
            : null;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
        '--runtime' => 'openswoole',
      ]);

      expect($status)->toBe(Command::FAILURE);
      expect($tester->getDisplay())->toContain('requires the openswoole PHP extension');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('fails early when the configured OpenSwoole settings are invalid', function () {
    $workspace = createServeWorkspace();
    $previousWorkingDirectory = getcwd();

    if ($previousWorkingDirectory === false) {
      throw new RuntimeException('Failed to resolve the current working directory.');
    }

    $config = json_decode(file_get_contents($workspace . '/assegai.json') ?: '', true);
    $config['development']['server']['runtime'] = 'openswoole';
    $config['development']['server']['openswoole'] = [
      'workerNum' => 0,
    ];
    file_put_contents($workspace . '/assegai.json', json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    chdir($workspace);

    try {
      $command = new class extends Serve {
        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return null;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
      ]);

      expect($status)->toBe(Command::FAILURE);
      expect($tester->getDisplay())->toContain('workerNum');
      expect($tester->getDisplay())->toContain('greater than or equal to 1');
    } finally {
      chdir($previousWorkingDirectory);
      deleteServeWorkspace($workspace);
    }
  });

  it('fails early when the serve binding is invalid', function () {
    $workspace = createServeWorkspace();

    try {
      $command = new class extends Serve {
        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return null;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
        '--host' => '',
      ]);

      expect($status)->toBe(Command::FAILURE);
      expect($tester->getDisplay())->toContain('host must be a non-empty hostname or IP address');
    } finally {
      deleteServeWorkspace($workspace);
    }
  });

  it('fails early when the serve host contains shell metacharacters', function () {
    $workspace = createServeWorkspace();

    try {
      $command = new class extends Serve {
        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return null;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
        '--host' => '127.0.0.1; touch /tmp/pwned #',
      ]);

      expect($status)->toBe(Command::FAILURE);
      expect($tester->getDisplay())->toContain('host must be a non-empty hostname or IP address');
    } finally {
      deleteServeWorkspace($workspace);
    }
  });
  it('passes the configured project root into the runtime environment prefix', function () {
    $workspace = createServeWorkspace();

    try {
      $command = new class extends Serve {
        /** @var array<int, mixed> */
        public array $calls = [];

        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          return null;
        }

        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          $this->calls[] = ['type' => 'serve', 'command' => $command];
          return Command::SUCCESS;
        }
      };

      $tester = new CommandTester($command);
      $status = $tester->execute([
        '--root' => $workspace,
        '--runtime' => 'openswoole',
      ]);

      expect($status)->toBe(Command::SUCCESS);
      expect($command->calls)->toHaveCount(1);
      expect($command->calls[0]['command'])->toContain("ASSEGAI_WORKING_DIR='$workspace'");
    } finally {
      deleteServeWorkspace($workspace);
    }
  });

  it('hands explicit compiled development to one foreground engine before authored API export or native serving', function (?string $timeout) {
    if (!function_exists('pcntl_exec')) {
      \PHPUnit\Framework\TestCase::markTestSkipped('POSIX foreground handoff fixture.');
    }
    $workspace = createServeWorkspace();
    try {
      $json = file_get_contents($workspace . '/assegai.json');
      $config = json_decode($json === false ? '' : $json, true, flags: JSON_THROW_ON_ERROR);
      $config['apiDocs']['exportOnServe'] = true;
      file_put_contents($workspace . '/assegai.json', json_encode($config, JSON_THROW_ON_ERROR));
      $compiler = createDevelopmentCompilerFixture($workspace);
      $options = createCompiledServeOptions($workspace);
      if ($timeout !== null) $options['--build-timeout'] = $timeout;
      $command = new class extends Serve {
        /** @var array{}|array{non-empty-list<string>, string} */
        public array $engineArguments = [];
        protected function runCompilerSession(array $command, string $workingDirectory): int
        {
          $this->engineArguments = [$command, $workingDirectory];
          return 17;
        }
        protected function writeOpenApiExport(string $root, string $outputFile, \Symfony\Component\Console\Output\OutputInterface $output): int
        {
          throw new RuntimeException('Authored API export must not run in compiled development.');
        }
        protected function runServeCommand(string $command, string $workingDirectory): int
        {
          throw new RuntimeException('A second server must not run.');
        }
      };
      $tester = new CommandTester($command);
      expect($tester->execute(['--root' => $workspace, '--dev' => true, '--compiler' => $compiler, '--open' => true, ...$options]))->toBe(17);
      expect($command->engineArguments)->toBe([[
          PHP_BINARY, $compiler, 'dev', '--framework=assegai', '--working-directory=' . $workspace,
          '--console-entrypoint=' . realpath(__DIR__ . '/../../bin/assegai'), '--php=' . PHP_BINARY,
          '--runtime=php', '--host=127.0.0.1', '--port=5050',
          ...array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($options), array_values($options)), '--open',
        ], $workspace])->and($tester->getDisplay())->not->toContain('listening');
    } finally {
      deleteServeWorkspace($workspace);
      deleteServeWorkspace($workspace . '.runtime');
    }
  })->with([null, '75']);

  it('rejects unsupported compiler capabilities without starting a session', function (array $capabilities) {
    $workspace = createServeWorkspace();
    try {
      $compiler = createDevelopmentCompilerFixture($workspace, $capabilities);
      $options = createCompiledServeOptions($workspace);
      $tester = new CommandTester(new Serve());
      expect($tester->execute(['--root' => $workspace, '--dev' => true, '--compiler' => $compiler, ...$options]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('does not support the required Assegai development session protocol');
    } finally {
      deleteServeWorkspace($workspace);
      deleteServeWorkspace($workspace . '.runtime');
    }
  })->with([
    'session protocol' => [['sessionProtocol' => 2]],
    'native plan protocol' => [['nativePlanProtocol' => 2]],
    'explicit paths' => [['explicitRuntimePathsRequired' => false]],
  ]);

  it('rejects invalid compiled development options before querying the engine', function (string $invalid) {
    $workspace = createServeWorkspace();
    try {
      $compiler = createDevelopmentCompilerFixture($workspace);
      $options = createCompiledServeOptions($workspace);
      switch ($invalid) {
        case 'missing': unset($options['--state']); break;
        case 'relative': $options['--state'] = 'state'; break;
        case 'missing directory': $options['--state'] .= '/missing'; break;
        case 'file role': $options['--environment'] = dirname($options['--environment']); break;
        case 'public environment': chmod($options['--environment'], 0644); break;
        case 'public secrets': chmod(dirname($options['--environment']), 0755); break;
        case 'public generations': chmod($options['--generation-parent'], 0755); break;
        case 'hardlinked environment': link($options['--environment'], $workspace . '.runtime/alias.env'); break;
        case 'symlink':
          symlink($options['--state'], $workspace . '.runtime/state-link');
          $options['--state'] = $workspace . '.runtime/state-link';
          break;
        case 'authored overlap': $options['--state'] = $workspace; break;
        case 'storage overlap': $options['--generation-parent'] = $options['--state']; break;
        case 'custom vendor overlap':
          file_put_contents($workspace . '/composer.json', json_encode(['config' => ['vendor-dir' => $options['--state']]], JSON_THROW_ON_ERROR));
          break;
        default: $options['--build-timeout'] = $invalid;
      }
      $tester = new CommandTester(new Serve());
      expect($tester->execute(['--root' => $workspace, '--dev' => true, '--compiler' => $compiler, ...$options]))->toBe(Command::FAILURE)
        ->and(is_file($workspace . '/engine-query.txt'))->toBeFalse()
        ->and($tester->getDisplay())->not->toContain('APP_SECRET_KEY')
        ->and(is_dir($workspace . '/.ppphp'))->toBeFalse();
    } finally {
      deleteServeWorkspace($workspace);
      deleteServeWorkspace($workspace . '.runtime');
    }
  })->with(['missing', 'relative', 'missing directory', 'file role', 'public environment', 'public secrets',
    'public generations', 'hardlinked environment', 'symlink', 'authored overlap', 'storage overlap',
    'custom vendor overlap', '0', '601', '-1', '1.5', 'abc', '0001']);

  it('requires compiler selection for each compiler-only option', function (string $option) {
    $tester = new CommandTester(new Serve());
    expect($tester->execute([$option => '/unused']))->toBe(Command::FAILURE)
      ->and($tester->getDisplay())->toContain($option . ' requires --compiler');
  })->with(['--state', '--environment', '--composer', '--generation-parent', '--build-timeout']);

  it('preserves configured browser intent and the legacy runtime alias for compiled development', function () {
    $workspace = createServeWorkspace();
    try {
      $options = createCompiledServeOptions($workspace);
      $compiler = createDevelopmentCompilerFixture($workspace, ['runtimes' => ['openswoole']]);
      $json = file_get_contents($workspace . '/assegai.json');
      $config = json_decode($json === false ? '' : $json, true, flags: JSON_THROW_ON_ERROR);
      $config['development']['server']['openBrowser'] = true;
      file_put_contents($workspace . '/assegai.json', json_encode($config, JSON_THROW_ON_ERROR));
      $command = new class extends Serve {
        /** @var list<string> */
        public array $engineArguments = [];
        protected function runCompilerSession(array $command, string $workingDirectory): int
        {
          $this->engineArguments = $command;
          return 0;
        }
        protected function validateRuntimeAvailability(string $runtime, string $root): ?string
        {
          throw new RuntimeException('The engine owns runtime availability.');
        }
      };
      expect((new CommandTester($command))->execute(['--root' => $workspace, '--dev' => true,
        '--compiler' => $compiler, '--runtime' => ' SWOOLE ', ...$options]))->toBe(Command::SUCCESS)
        ->and($command->engineArguments)->toContain('--runtime=openswoole', '--open');
    } finally {
      deleteServeWorkspace($workspace);
      deleteServeWorkspace($workspace . '.runtime');
    }
  });

  it('hands the real prototype to the engine without authored autoload or a first build', function (bool $brokenAutoload) {
    if (!function_exists('pcntl_exec')) \PHPUnit\Framework\TestCase::markTestSkipped('POSIX foreground handoff fixture.');
    $workspace = createServeWorkspace();
    try {
      $prototype = dirname(__DIR__, 2) . '/templates';
      $hashes = [];
      foreach (['assegai.json', 'composer.json', 'app.php', 'bootstrap.php', 'public/index.php',
        'src/AppModule.php', 'src/AppController.php', 'src/AppService.php'] as $relative) {
        if (!is_dir(dirname($workspace . '/' . $relative))) mkdir(dirname($workspace . '/' . $relative), 0755, true);
        copy($prototype . '/' . $relative, $workspace . '/' . $relative);
        $hashes[$relative] = hash_file('sha256', $workspace . '/' . $relative);
      }
      if ($brokenAutoload) {
        mkdir($workspace . '/vendor');
        file_put_contents($workspace . '/vendor/autoload.php', '<?php throw new RuntimeException("Authored autoload executed.");');
        $hashes['vendor/autoload.php'] = hash_file('sha256', $workspace . '/vendor/autoload.php');
      }
      $options = createCompiledServeOptions($workspace);
      $privateHash = hash_file('sha256', $options['--environment']);
      $compiler = createDevelopmentCompilerFixture($workspace);
      // A protocol receiver only. No application, framework, build or server is substituted.
      $script = file_get_contents($compiler);
      if ($script === false) {
        throw new RuntimeException('Cannot read the compiler fixture.');
      }
      file_put_contents($compiler, str_replace('<?php ', '<?php if (($argv[2] ?? null) !== "--capabilities") { echo json_encode(["argv" => $argv, "cwd" => getcwd(), "php" => PHP_BINARY]); exit(17); } ', $script));
      $arguments = array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($options), array_values($options));
      $entrypoint = realpath(dirname(__DIR__, 2) . '/bin/assegai') ?: throw new RuntimeException('Cannot resolve the Console entrypoint.');
      $environment = getenv();
      $environment['ASSEGAI_NO_UPDATE_CHECK'] = '1';
      $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=128M', $entrypoint,
        'serve', '--dev', '--compiler=' . $compiler, ...$arguments], $workspace, 5, 65536, $environment);
      expect($result->status)->toBe(17)->and($result->stderr)->toBe('');
      $received = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
      expect($received['cwd'])->toBe($workspace)->and($received['php'])->toBe(PHP_BINARY)
        ->and($received['argv'])->toBe([$compiler, 'dev', '--framework=assegai', '--working-directory=' . $workspace,
          '--console-entrypoint=' . $entrypoint, '--php=' . PHP_BINARY, '--runtime=php', '--host=localhost', '--port=5000', ...$arguments])
        ->and(is_dir($workspace . '/.ppphp'))->toBeFalse()
        ->and(is_dir($workspace . '/generated'))->toBeFalse()
        ->and(is_dir($workspace . '/public/.assegai'))->toBeFalse()
        ->and(hash_file('sha256', $options['--environment']))->toBe($privateHash)
        ->and($result->stdout)->not->toContain('APP_SECRET_KEY');
      foreach ($hashes as $relative => $hash) expect(hash_file('sha256', $workspace . '/' . $relative))->toBe($hash);
    } finally {
      deleteServeWorkspace($workspace);
      deleteServeWorkspace($workspace . '.runtime');
    }
  })->with(['fresh' => false, 'broken authored autoload' => true]);

  it('requires an explicit HTTP development session for the compiler option', function (array $options) {
    $workspace = createServeWorkspace();
    try {
      $tester = new CommandTester(new Serve());
      expect($tester->execute(['--root' => $workspace, '--compiler' => '/not-started.php', ...$options]))->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('--compiler requires --dev');
    } finally {
      deleteServeWorkspace($workspace);
    }
  })->with([ [[]], [['--dev' => true, '--https' => true]] ]);
});
