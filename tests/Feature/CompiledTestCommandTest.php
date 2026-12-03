<?php

use Assegai\Console\Commands\Test as TestCommand;
use Assegai\Console\Util\ProcessRunner;
use Composer\Autoload\ClassLoader;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** @return array<string, mixed> */
function compiledTestCapabilities(): array
{
  return ['formatVersion' => 1, 'kind' => 'framework-test-capabilities', 'testPlanProtocol' => 2,
    'frameworks' => ['assegai', 'laravel'], 'processTreeSupport' => true,
    'disposableApplicationRequired' => true, 'explicitTestEnvironmentRequired' => true];
}

final class CompiledTestCommandProbe extends TestCommand
{
  /** @var array{}|array{non-empty-list<string>, string} */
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
}

$fixture = new class {
  public string $directory;
  public string $workspace;
  public string $compiler;
  /** @var Closure(array<string, mixed>=):void */
  public Closure $writeCompiler;
  /** @var array<string, string> */
  public array $compiledOptions;
  public CompiledTestCommandProbe $compiledCommand;
};

beforeEach(function () use ($fixture) {
  $directory = sys_get_temp_dir() . '/assegai-compiled-test-' . bin2hex(random_bytes(8));
  mkdir($directory, 0700);
  $fixture->directory = realpath($directory) ?: throw new RuntimeException('Cannot resolve the fixture directory.');
  $fixture->workspace = $fixture->directory . '/application';
  mkdir($fixture->workspace . '/public', 0700, true);
  mkdir($fixture->directory . '/secrets', 0700);
  file_put_contents($fixture->workspace . '/composer.json', '{}');
  // The frontend must not load authored project configuration or bootstrap.
  file_put_contents($fixture->workspace . '/assegai.json', 'not parsed by the test frontend');
  file_put_contents($fixture->directory . '/secrets/testing.env', 'APP_SECRET_KEY=private-test-marker');
  chmod($fixture->directory . '/secrets/testing.env', 0600);
  file_put_contents($fixture->directory . '/composer.php', '<?php throw new RuntimeException("Composer must be owned by the engine.");');
  $fixture->compiler = $fixture->directory . '/compiler.php';
  $fixture->writeCompiler = function (array $capabilities = []) use ($fixture): void {
    $document = json_encode(array_replace(compiledTestCapabilities(), $capabilities), JSON_THROW_ON_ERROR);
    file_put_contents($fixture->compiler, '<?php if (array_slice($argv, 1) === ["test", "--capabilities", "--format=json"]) { file_put_contents(__DIR__ . "/queried", "yes"); echo '
      . var_export($document, true) . '; exit(0); } echo json_encode(["argv" => $argv, "cwd" => getcwd(), "php" => PHP_BINARY]); fwrite(STDERR, "\033[31mnative test failure\033[0m\n"); exit(7);');
  };
  ($fixture->writeCompiler)();
  $fixture->compiledOptions = ['--compiler' => $fixture->compiler, '--root' => $fixture->workspace,
    '--environment' => $fixture->directory . '/secrets/testing.env', '--composer' => $fixture->directory . '/composer.php'];
  $fixture->compiledCommand = new CompiledTestCommandProbe();
});

afterEach(function () use ($fixture) {
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture->directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
    $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }
  rmdir($fixture->directory);
});

it('forwards only explicit test inputs and preserves the engine exit status', function (bool $limits) use ($fixture) {
  $options = $fixture->compiledOptions;
  if ($limits) $options += ['--config' => 'ppphp.testing.json', '--build-timeout' => '120', '--test-timeout' => '45'];
  $tester = new CommandTester($fixture->compiledCommand);
  expect($tester->execute($options))->toBe(7)->and($tester->getDisplay())->toBe('');
  $entrypoint = realpath(__DIR__ . '/../../bin/assegai') ?: throw new RuntimeException('Cannot resolve the Console entrypoint.');
  $expected = [PHP_BINARY, $fixture->compiler, 'test', '--framework=assegai', '--assegai-console=' . $entrypoint,
    '--php=' . PHP_BINARY, '--working-directory=' . $fixture->workspace, '--format=console',
    '--environment=' . $options['--environment'], '--composer=' . $options['--composer']];
  if ($limits) array_push($expected, '--config=ppphp.testing.json', '--build-timeout=120', '--test-timeout=45');
  expect($fixture->compiledCommand->handoff)->toBe([$expected, $fixture->workspace])
    ->and(is_file($fixture->directory . '/queried'))->toBeTrue();
})->with([false, true]);

it('rejects each compiled-only option without compiler selection', function (string $name) use ($fixture) {
  $tester = new CommandTester($fixture->compiledCommand);
  expect($tester->execute(['--' . $name => '/unused']))->toBe(Command::FAILURE)
    ->and($tester->getDisplay())->toContain('--' . $name . ' requires an explicit --compiler')
    ->and($fixture->compiledCommand->handoff)->toBe([]);
})->with(['root', 'config', 'environment', 'composer', 'build-timeout', 'test-timeout']);

it('rejects invalid explicit test inputs before querying the compiler', function (string $invalid) use ($fixture) {
  $options = $fixture->compiledOptions;
  switch ($invalid) {
    case 'missing environment': unset($options['--environment']); break;
    case 'missing composer': unset($options['--composer']); break;
    case 'relative environment': $options['--environment'] = 'testing.env'; break;
    case 'public environment': chmod($options['--environment'], 0644); break;
    case 'public secrets': chmod(dirname($options['--environment']), 0755); break;
    case 'linked environment': link($options['--environment'], $fixture->directory . '/alias.env'); break;
    case 'missing root': $options['--root'] .= '/missing'; break;
    case 'authored overlap':
      file_put_contents($fixture->workspace . '/testing.env', 'private'); chmod($fixture->workspace . '/testing.env', 0600);
      $options['--environment'] = $fixture->workspace . '/testing.env';
      break;
    case 'vendor overlap': file_put_contents($fixture->workspace . '/composer.json', json_encode(['config' => ['vendor-dir' => dirname($options['--environment'])]], JSON_THROW_ON_ERROR)); break;
    case 'empty configuration': $options['--config'] = ''; break;
    default:
      [$name, $value] = explode('=', $invalid, 2);
      $options['--' . $name] = $value;
  }
  $tester = new CommandTester($fixture->compiledCommand);
  expect($tester->execute($options))->toBe(Command::FAILURE)
    ->and(is_file($fixture->directory . '/queried'))->toBeFalse()
    ->and($fixture->compiledCommand->handoff)->toBe([])
    ->and($tester->getDisplay())->not->toContain('private-test-marker');
})->with(['missing environment', 'missing composer', 'relative environment', 'public environment', 'public secrets',
  'linked environment', 'missing root', 'authored overlap', 'vendor overlap', 'empty configuration',
  'build-timeout=0', 'build-timeout=601', 'build-timeout=-1', 'build-timeout=abc', 'build-timeout=0001',
  'test-timeout=0', 'test-timeout=601', 'test-timeout=1.5']);

it('fails unsupported test capability contracts without handing over execution', function (array $override) use ($fixture) {
  ($fixture->writeCompiler)($override);
  $tester = new CommandTester($fixture->compiledCommand);
  expect($tester->execute($fixture->compiledOptions))->toBe(Command::FAILURE)
    ->and(is_file($fixture->directory . '/queried'))->toBeTrue()
    ->and($fixture->compiledCommand->handoff)->toBe([]);
})->with([
  [['formatVersion' => 2]], [['kind' => 'development-capabilities']], [['testPlanProtocol' => 1]],
  [['frameworks' => ['laravel']]], [['processTreeSupport' => false]],
  [['disposableApplicationRequired' => false]], [['explicitTestEnvironmentRequired' => false]], [['unexpected' => true]],
]);

it('runs test and its alias before authored discovery and hands raw output to one engine', function (string $alias, bool $equals) use ($fixture) {
  if (!function_exists('pcntl_exec')) \PHPUnit\Framework\TestCase::markTestSkipped('POSIX foreground handoff; Windows remains unqualified.');
  $source = dirname(__DIR__, 2);
  $hashes = [];
  foreach (['composer.json', 'assegai.json', 'app.php', 'bootstrap.php', 'public/index.php'] as $file) {
    copy($source . '/templates/' . $file, $fixture->workspace . '/' . $file);
    $hashes[$file] = hash_file('sha256', $fixture->workspace . '/' . $file);
  }
  mkdir($fixture->workspace . '/vendor');
  file_put_contents($fixture->workspace . '/vendor/autoload.php', '<?php throw new RuntimeException("Authored autoload executed.");');
  $hashes['vendor/autoload.php'] = hash_file('sha256', $fixture->workspace . '/vendor/autoload.php');
  $privateHash = hash_file('sha256', $fixture->compiledOptions['--environment']);
  // Normal Composer loader binds this candidate to existing read-only dependencies; no vendor copy/install.
  $loader = (new ReflectionClass(ClassLoader::class))->getFileName() ?: throw new RuntimeException('Cannot resolve the Composer class loader.');
  $autoload = dirname($loader, 2) . '/autoload.php';
  $arguments = [$alias];
  foreach (array_diff_key($fixture->compiledOptions, ['--root' => true]) as $name => $value) {
    if ($equals) $arguments[] = $name . '=' . $value;
    else array_push($arguments, $name, $value);
  }
  $environment = getenv();
  $environment['ASSEGAI_NO_UPDATE_CHECK'] = '1';
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/Support/CompiledTestConsole.php',
    $autoload, $source, ...$arguments], $fixture->workspace, 5, 65536, $environment);
  expect($result->status)->toBe(7)->and($result->stderr)->toBe("\033[31mnative test failure\033[0m\n");
  $received = json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR);
  expect($received)->toBe(['argv' => [$fixture->compiler, 'test', '--framework=assegai', '--assegai-console=' . $source . '/bin/assegai',
    '--php=' . PHP_BINARY, '--working-directory=' . $fixture->workspace, '--format=console',
    '--environment=' . $fixture->compiledOptions['--environment'], '--composer=' . $fixture->compiledOptions['--composer']],
    'cwd' => $fixture->workspace, 'php' => PHP_BINARY])
    ->and(is_dir($fixture->workspace . '/.ppphp'))->toBeFalse()
    ->and(is_file($fixture->workspace . '/.env'))->toBeFalse()
    ->and(hash_file('sha256', $fixture->compiledOptions['--environment']))->toBe($privateHash);
  foreach ($hashes as $file => $hash) expect(hash_file('sha256', $fixture->workspace . '/' . $file))->toBe($hash);
})->with([['test', false], ['test', true], ['t', false], ['t', true]]);

it('matches the committed real compiler capability contract without reading project inputs', function () use ($fixture) {
  $compiler = getenv('ASSEGAI_TEST_COMPILER');
  if (!is_string($compiler) || !is_file($compiler)) \PHPUnit\Framework\TestCase::markTestSkipped('Requires an explicitly selected existing local compiler.');
  $result = (new ProcessRunner())->run([PHP_BINARY, '-d', 'memory_limit=128M', $compiler, 'test', '--capabilities', '--format=json'], $fixture->workspace, 5, 65536);
  expect($result->status)->toBe(0)->and($result->stderr)->toBe('')
    ->and(json_decode($result->stdout, true, flags: JSON_THROW_ON_ERROR))->toBe(compiledTestCapabilities())
    ->and(is_dir($fixture->workspace . '/.ppphp'))->toBeFalse();
});
