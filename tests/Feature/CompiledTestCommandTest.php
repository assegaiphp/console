<?php

use Assegai\Console\Commands\Test as TestCommand;
use Assegai\Console\Util\ProcessRunner;
use Composer\Autoload\ClassLoader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function compiledTestCapabilities(): array
{
  return ['formatVersion' => 1, 'kind' => 'framework-test-capabilities', 'testPlanProtocol' => 2,
    'frameworks' => ['assegai', 'laravel'], 'processTreeSupport' => true,
    'disposableApplicationRequired' => true, 'explicitTestEnvironmentRequired' => true];
}

beforeEach(function () {
  $directory = sys_get_temp_dir() . '/assegai-compiled-test-' . bin2hex(random_bytes(8));
  mkdir($directory, 0700);
  $this->directory = realpath($directory);
  $this->workspace = $this->directory . '/application';
  mkdir($this->workspace, 0700);
  mkdir($this->directory . '/secrets', 0700);
  file_put_contents($this->workspace . '/composer.json', '{}');
  // The frontend must not load authored project configuration or bootstrap.
  file_put_contents($this->workspace . '/assegai.json', 'not parsed by the test frontend');
  file_put_contents($this->directory . '/secrets/testing.env', 'APP_SECRET_KEY=private-test-marker');
  chmod($this->directory . '/secrets/testing.env', 0600);
  file_put_contents($this->directory . '/composer.php', '<?php throw new RuntimeException("Composer must be owned by the engine.");');
  $this->compiler = $this->directory . '/compiler.php';
  $this->writeCompiler = function (array $capabilities = []): void {
    $document = json_encode(array_replace(compiledTestCapabilities(), $capabilities), JSON_THROW_ON_ERROR);
    file_put_contents($this->compiler, '<?php if (array_slice($argv, 1) === ["test", "--capabilities", "--format=json"]) { file_put_contents(__DIR__ . "/queried", "yes"); echo '
      . var_export($document, true) . '; exit(0); } echo json_encode(["argv" => $argv, "cwd" => getcwd(), "php" => PHP_BINARY]); fwrite(STDERR, "\033[31mnative test failure\033[0m\n"); exit(7);');
  };
  ($this->writeCompiler)();
  $this->compiledOptions = ['--compiler' => $this->compiler, '--root' => $this->workspace,
    '--environment' => $this->directory . '/secrets/testing.env', '--composer' => $this->directory . '/composer.php'];
  $this->compiledCommand = new class extends TestCommand {
    public array $handoff = [];
    protected function runCompilerSession(array $command, string $workingDirectory): int
    {
      $this->handoff = [$command, $workingDirectory];
      return 7;
    }
    protected function runComposerTests(): array
    {
      throw new RuntimeException('The compiled frontend must not run a second native Composer command.');
    }
  };
});

afterEach(function () {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }
  rmdir($this->directory);
});

it('forwards only explicit test inputs and preserves the engine exit status', function (bool $limits) {
  $options = $this->compiledOptions;
  if ($limits) $options += ['--config' => 'ppphp.testing.json', '--build-timeout' => '120', '--test-timeout' => '45'];
  $tester = new CommandTester($this->compiledCommand);
  expect($tester->execute($options))->toBe(7)->and($tester->getDisplay())->toBe('');
  $expected = [PHP_BINARY, $this->compiler, 'test', '--framework=assegai', '--assegai-console=' . realpath(__DIR__ . '/../../bin/assegai'),
    '--php=' . PHP_BINARY, '--working-directory=' . $this->workspace, '--format=console',
    '--environment=' . $options['--environment'], '--composer=' . $options['--composer']];
  if ($limits) array_push($expected, '--config=ppphp.testing.json', '--build-timeout=120', '--test-timeout=45');
  expect($this->compiledCommand->handoff)->toBe([$expected, $this->workspace])
    ->and(is_file($this->directory . '/queried'))->toBeTrue();
})->with([false, true]);

it('rejects each compiled-only option without compiler selection', function (string $name) {
  $tester = new CommandTester($this->compiledCommand);
  expect($tester->execute(['--' . $name => '/unused']))->toBe(Command::FAILURE)
    ->and($tester->getDisplay())->toContain('--' . $name . ' requires an explicit --compiler')
    ->and($this->compiledCommand->handoff)->toBe([]);
})->with(['root', 'config', 'environment', 'composer', 'build-timeout', 'test-timeout']);

it('rejects invalid explicit test inputs before querying the compiler', function (string $invalid) {
  $options = $this->compiledOptions;
  switch ($invalid) {
    case 'missing environment': unset($options['--environment']); break;
    case 'missing composer': unset($options['--composer']); break;
    case 'relative environment': $options['--environment'] = 'testing.env'; break;
    case 'public environment': chmod($options['--environment'], 0644); break;
    case 'public secrets': chmod(dirname($options['--environment']), 0755); break;
    case 'linked environment': link($options['--environment'], $this->directory . '/alias.env'); break;
    case 'missing root': $options['--root'] .= '/missing'; break;
    case 'authored overlap':
      file_put_contents($this->workspace . '/testing.env', 'private'); chmod($this->workspace . '/testing.env', 0600);
      $options['--environment'] = $this->workspace . '/testing.env';
      break;
    case 'vendor overlap': file_put_contents($this->workspace . '/composer.json', json_encode(['config' => ['vendor-dir' => dirname($options['--environment'])]], JSON_THROW_ON_ERROR)); break;
    case 'empty configuration': $options['--config'] = ''; break;
    default:
      [$name, $value] = explode('=', $invalid, 2);
      $options['--' . $name] = $value;
  }
  $tester = new CommandTester($this->compiledCommand);
  expect($tester->execute($options))->toBe(Command::FAILURE)
    ->and(is_file($this->directory . '/queried'))->toBeFalse()
    ->and($this->compiledCommand->handoff)->toBe([])
    ->and($tester->getDisplay())->not->toContain('private-test-marker');
})->with(['missing environment', 'missing composer', 'relative environment', 'public environment', 'public secrets',
  'linked environment', 'missing root', 'authored overlap', 'vendor overlap', 'empty configuration',
  'build-timeout=0', 'build-timeout=601', 'build-timeout=-1', 'build-timeout=abc', 'build-timeout=0001',
  'test-timeout=0', 'test-timeout=601', 'test-timeout=1.5']);

it('fails unsupported test capability contracts without handing over execution', function (array $override) {
  ($this->writeCompiler)($override);
  $tester = new CommandTester($this->compiledCommand);
  expect($tester->execute($this->compiledOptions))->toBe(Command::FAILURE)
    ->and(is_file($this->directory . '/queried'))->toBeTrue()
    ->and($this->compiledCommand->handoff)->toBe([]);
})->with([
  [['formatVersion' => 2]], [['kind' => 'development-capabilities']], [['testPlanProtocol' => 1]],
  [['frameworks' => ['laravel']]], [['processTreeSupport' => false]],
  [['disposableApplicationRequired' => false]], [['explicitTestEnvironmentRequired' => false]], [['unexpected' => true]],
]);

it('runs test and its alias before authored discovery and hands raw output to one engine', function (string $alias, bool $equals) {
  if (!function_exists('pcntl_exec')) $this->markTestSkipped('POSIX foreground handoff; Windows remains unqualified.');
  $source = dirname(__DIR__, 2);
  $hashes = [];
  foreach (['composer.json', 'assegai.json', 'app.php', 'bootstrap.php', 'index.php'] as $file) {
    copy($source . '/templates/' . $file, $this->workspace . '/' . $file);
    $hashes[$file] = hash_file('sha256', $this->workspace . '/' . $file);
  }
  mkdir($this->workspace . '/vendor');
  file_put_contents($this->workspace . '/vendor/autoload.php', '<?php throw new RuntimeException("Authored autoload executed.");');
  $hashes['vendor/autoload.php'] = hash_file('sha256', $this->workspace . '/vendor/autoload.php');
  $privateHash = hash_file('sha256', $this->compiledOptions['--environment']);
  // Normal Composer loader binds this candidate to existing read-only dependencies; no vendor copy/install.
  $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
  $arguments = [$alias];
  foreach (array_diff_key($this->compiledOptions, ['--root' => true]) as $name => $value) {
    if ($equals) $arguments[] = $name . '=' . $value;
    else array_push($arguments, $name, $value);
  }
  $environment = getenv();
  $environment['ASSEGAI_NO_UPDATE_CHECK'] = '1';
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/Support/CompiledTestConsole.php',
    $autoload, $source, ...$arguments], $this->workspace, 5, 65536, $environment);
  expect($result->status)->toBe(7)->and($result->stderr)->toBe("\033[31mnative test failure\033[0m\n");
  $received = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($received)->toBe(['argv' => [$this->compiler, 'test', '--framework=assegai', '--assegai-console=' . $source . '/bin/assegai',
    '--php=' . PHP_BINARY, '--working-directory=' . $this->workspace, '--format=console',
    '--environment=' . $this->compiledOptions['--environment'], '--composer=' . $this->compiledOptions['--composer']],
    'cwd' => $this->workspace, 'php' => PHP_BINARY])
    ->and(is_dir($this->workspace . '/.ppphp'))->toBeFalse()
    ->and(is_file($this->workspace . '/.env'))->toBeFalse()
    ->and(hash_file('sha256', $this->compiledOptions['--environment']))->toBe($privateHash);
  foreach ($hashes as $file => $hash) expect(hash_file('sha256', $this->workspace . '/' . $file))->toBe($hash);
})->with([['test', false], ['test', true], ['t', false], ['t', true]]);

it('matches the committed real compiler capability contract without reading project inputs', function () {
  $compiler = getenv('ASSEGAI_TEST_COMPILER');
  if (!is_string($compiler) || !is_file($compiler)) $this->markTestSkipped('Requires an explicitly selected existing local compiler.');
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=128M', $compiler, 'test', '--capabilities', '--format=json'], $this->workspace, 5, 65536);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('')
    ->and(json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(compiledTestCapabilities())
    ->and(is_dir($this->workspace . '/.ppphp'))->toBeFalse();
});
