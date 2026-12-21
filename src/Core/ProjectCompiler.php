<?php

namespace Assegai\Console\Core;

use Assegai\Console\Api\ApiFormat;
use Assegai\Console\Api\SelectedApiExport;
use Assegai\Console\Util\ProcessRunner;
use RuntimeException;

/** The compiler owns framework configuration, builds and Composer projection. */
final class ProjectCompiler
{
  private string $filename;

  public function __construct(string $filename, private readonly ProcessRunner $runner = new ProcessRunner())
  {
    if (preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $filename) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $filename)
      || !is_file($filename) || !is_readable($filename)) {
      throw new RuntimeException('--compiler must identify an absolute readable local ++PHP script.');
    }
    $this->filename = realpath($filename) ?: $filename;
  }

  public function assertSupported(string $directory): void
  {
    $document = $this->execute(['list', '--format=json'], $directory);
    $commands = $document['commands'] ?? [];
    $supported = [];
    if (is_array($commands)) {
      foreach ($commands as $command) {
        if (!is_array($command)) {
          continue;
        }
        $options = $command['definition']['options'] ?? [];
        if (is_array($options) && ($command['name'] ?? null) === 'init' && isset($options['framework'])) {
          $supported['init'] = true;
        }
        if (is_array($options) && ($command['name'] ?? null) === 'composer:configure' && isset($options['build-first'])) {
          $supported['configure'] = true;
        }
        if (in_array($command['name'] ?? null, ['build', 'doctor'], true)) {
          $supported[$command['name']] = true;
        }
      }
    }
    if (count($supported) !== 4) {
      throw new RuntimeException('The selected compiler must support managed init, first-build configuration, build and doctor.');
    }
  }

  /** @return non-empty-list<string> */
  public function buildDevelopmentCommand(CompiledDevelopmentOptions $options, string $consoleEntrypoint, ServerRuntime $runtime, string $host, int $port, bool $open = false): array
  {
    return $this->developmentCommand($options, $consoleEntrypoint, $runtime, $host, $port, $open);
  }

  /** @return non-empty-list<string>
   * @deprecated Use buildDevelopmentCommand(). Scheduled for removal in 0.13.0.
   */
  public function developmentCommand(CompiledDevelopmentOptions $options, string $consoleEntrypoint, ServerRuntime $runtime, string $host, int $port, bool $open = false): array
  {
    $workspace = $options->workspace;
    $capabilities = $this->execute(['dev', '--capabilities', '--format=json'], $workspace, timeoutSeconds: 5);
    if (($capabilities['formatVersion'] ?? null) !== 1 || ($capabilities['kind'] ?? null) !== 'development-capabilities'
      || ($capabilities['sessionProtocol'] ?? null) !== 1 || ($capabilities['nativePlanProtocol'] ?? null) !== 1
      || ($capabilities['explicitRuntimePathsRequired'] ?? null) !== true
      || !is_array($capabilities['frameworks'] ?? null) || !in_array('assegai', $capabilities['frameworks'], true)
      || !is_array($capabilities['runtimes'] ?? null) || !in_array($runtime->value, $capabilities['runtimes'], true)) {
      throw new RuntimeException('The selected compiler does not support the required Assegai development session protocol and runtime.');
    }
    if (($capabilities['processTreeSupport'] ?? null) !== true || !function_exists('pcntl_exec')) {
      throw new RuntimeException('Compiled development sessions require supported foreground process ownership on this platform.');
    }
    $command = [
      PHP_BINARY, $this->filename, 'dev', '--framework=assegai', '--working-directory=' . $workspace,
      '--console-entrypoint=' . $consoleEntrypoint, '--php=' . PHP_BINARY, '--runtime=' . $runtime->value,
      '--host=' . $host, '--port=' . $port, ...$options->buildArguments(),
    ];
    if ($open) {
      $command[] = '--open';
    }
    return $command;
  }

  /** @return non-empty-list<string> */
  public function buildTestCommand(CompiledTestOptions $options, string $consoleEntrypoint): array
  {
    return $this->testCommand($options, $consoleEntrypoint);
  }

  /** @return non-empty-list<string>
   * @deprecated Use buildTestCommand(). Scheduled for removal in 0.13.0.
   */
  public function testCommand(CompiledTestOptions $options, string $consoleEntrypoint): array
  {
    $capabilities = $this->execute(['test', '--capabilities', '--format=json'], $options->paths->workspace, timeoutSeconds: 5);
    if (count($capabilities) !== 7 || ($capabilities['formatVersion'] ?? null) !== 1
      || ($capabilities['kind'] ?? null) !== 'framework-test-capabilities' || ($capabilities['testPlanProtocol'] ?? null) !== 2
      || ($capabilities['disposableApplicationRequired'] ?? null) !== true || ($capabilities['explicitTestEnvironmentRequired'] ?? null) !== true
      || !is_array($capabilities['frameworks'] ?? null) || !array_is_list($capabilities['frameworks'])
      || !in_array('assegai', $capabilities['frameworks'], true)) {
      throw new RuntimeException('The selected compiler does not support the required disposable Assegai test protocol.');
    }
    if (($capabilities['processTreeSupport'] ?? null) !== true || !function_exists('pcntl_exec')) {
      throw new RuntimeException('Compiled tests require supported foreground process ownership on this platform.');
    }
    return [PHP_BINARY, $this->filename, 'test', '--framework=assegai', '--assegai-console=' . $consoleEntrypoint,
      '--php=' . PHP_BINARY, '--working-directory=' . $options->paths->workspace, '--format=console', ...$options->buildArguments()];
  }

  public function readSelectedApiExport(string $workspace, ApiFormat $format): SelectedApiExport
  {
    return $this->selectedApiExport($workspace, $format);
  }

  /** @deprecated Use readSelectedApiExport(). Scheduled for removal in 0.13.0. */
  public function selectedApiExport(string $workspace, ApiFormat $format): SelectedApiExport
  {
    $entrypoint = realpath(__DIR__ . '/../../bin/assegai');
    if ($entrypoint === false) {
      throw new RuntimeException('Cannot identify this Console installation.');
    }
    $result = $this->runner->run([
      PHP_BINARY, '-d', 'memory_limit=512M', $this->filename, 'dev:api-export', '--framework=assegai',
      '--working-directory=' . $workspace, '--console-entrypoint=' . $entrypoint,
      '--export-format=' . $format->value, '--format=json',
    ], $workspace, timeoutSeconds: 30, maxOutputBytes: SelectedApiExport::MAX_ENVELOPE_BYTES + 4096);
    if (!$result->successful) {
      throw new RuntimeException('The compiler could not read the selected API export. ' . trim(substr($result->stderr, 0, 4096)));
    }
    return SelectedApiExport::parseJson($result->stdout, $format);
  }

  public function verifyFinalBuild(string $workspace): void
  {
    $build = $this->execute(['build', '--working-directory=' . $workspace, '--format=json'], $workspace);
    if (($build['summary']['errors'] ?? null) !== 0) {
      throw new RuntimeException('The final project build failed.');
    }
    $doctor = $this->execute(['doctor', '--working-directory=' . $workspace, '--format=json'], $workspace);
    $operation = $doctor['operation'] ?? [];
    if (($doctor['summary']['errors'] ?? null) !== 0 || !is_array($operation)
      || ($operation['kind'] ?? null) !== 'doctor' || ($operation['readOnly'] ?? null) !== true
      || ($operation['buildStatus'] ?? null) !== 'current'
      || !self::isIdentity($operation['inputSha256'] ?? null) || !self::isIdentity($operation['manifestSha256'] ?? null)) {
      throw new RuntimeException('The compiler could not verify the build against the final Composer metadata.');
    }
  }

  private static function isIdentity(mixed $value): bool
  {
    return is_string($value) && preg_match('/^sha256:[a-f0-9]{64}$/D', $value) === 1;
  }

  public function prepare(string $workspace): void
  {
    $initialized = $this->execute(['init', '--framework=assegai', '--working-directory=' . $workspace, '--format=json'], $workspace);
    if (($initialized['summary']['errors'] ?? null) !== 0) {
      throw new RuntimeException('The compiler did not confirm framework initialization.');
    }
    $built = $this->execute(['composer:configure', '--build-first', '--working-directory=' . $workspace, '--format=json'], $workspace);
    $operation = $built['operation'] ?? [];
    if (($built['summary']['errors'] ?? null) !== 0
      || !is_array($operation) || ($operation['kind'] ?? null) !== 'composer-configure'
      || ($operation['dryRun'] ?? null) !== false || ($operation['buildCompleteProject'] ?? null) !== true
      || ($operation['buildCommitted'] ?? null) !== true || !is_bool($operation['changed'] ?? null)) {
      throw new RuntimeException('The compiler did not confirm a complete committed first build and Composer configuration.');
    }
    if ($operation['changed'] && !self::isIdentity($operation['receiptSha256'] ?? null)) {
      throw new RuntimeException('The compiler did not identify the Composer recovery receipt.');
    }
  }

  /**
   * @param non-empty-list<string> $arguments
   * @return array<string, mixed>
   */
  private function execute(array $arguments, string $directory, int $timeoutSeconds = 120): array
  {
    $result = $this->runner->run([PHP_BINARY, '-d', 'memory_limit=512M', $this->filename, ...$arguments], $directory, $timeoutSeconds);
    if (!$result->successful) {
      throw new RuntimeException('++PHP ' . $arguments[0] . ' failed. ' . trim($result->stderr . "\n" . $result->stdout));
    }
    try {
      $document = json_decode($result->stdout, true, 32, JSON_THROW_ON_ERROR);
    } catch (\JsonException $error) {
      throw new RuntimeException('The selected compiler returned invalid JSON.', previous: $error);
    }
    if (!is_array($document) || array_is_list($document)) {
      throw new RuntimeException('The selected compiler must return a JSON document.');
    }
    return $document;
  }
}
