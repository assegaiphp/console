<?php

declare(strict_types=1);

namespace Tests\Feature;

use Assegai\Console\Util\ProcessResult;
use Assegai\Console\Util\ProcessRunner;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class SelectedApiCommandsTest extends TestCase
{
  private string $workspace;
  private const string DOCUMENT = '{"openapi":"3.1.0","info":{"title":"Selected"},"paths":{}}';

  protected function setUp(): void
  {
    $this->workspace = sys_get_temp_dir() . '/assegai-selected-api-' . bin2hex(random_bytes(8));
    mkdir($this->workspace . '/vendor', 0700, true);
    mkdir($this->workspace . '/generated');
    file_put_contents($this->workspace . '/composer.json', '{"name":"test/selected-app"}');
    file_put_contents($this->workspace . '/assegai.json', '{}');
    file_put_contents($this->workspace . '/bootstrap.php', '<?php throw new RuntimeException("Authored application must not run.");');
    file_put_contents($this->workspace . '/vendor/autoload.php', '<?php throw new RuntimeException("Authored dependencies must not load.");');
    file_put_contents($this->workspace . '/generated/openapi.json', 'previous standalone document');
    file_put_contents($this->workspace . '/compiler.php', <<<'PHP'
<?php
if (($argv[1] ?? null) !== 'dev:api-export') { exit(71); }
echo file_get_contents(__DIR__ . '/selected-export.json');
PHP);
  }

  protected function tearDown(): void
  {
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->workspace, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
      $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($this->workspace);
  }

  public function testOpenApiReadsTheSelectionWithoutLoadingAuthoredCodeOrReplacingStandaloneOutput(): void
  {
    $this->select('openapi', self::DOCUMENT);
    $result = $this->runCommand(['api:export', 'openapi']);
    self::assertSame(0, $result->status, $result->stderr . $result->stdout);
    self::assertSame(self::DOCUMENT, $result->stdout);
    self::assertSame('', $result->stderr);
    self::assertSame('previous standalone document', file_get_contents($this->workspace . '/generated/openapi.json'));
  }

  public function testDerivedExportsUseTheSelectedArtifactAndKeepStandaloneOpenApi(): void
  {
    foreach ([['api:export', 'postman', '{"info":{"name":"Selected"}}'], ['api:client', 'typescript', 'export const selected = true;']] as [$command, $format, $contents]) {
      $this->select($format, $contents);
      $result = $this->runCommand([$command, $format, '--output=' . $this->workspace . '/derived.txt']);
      self::assertSame(0, $result->status, $result->stderr . $result->stdout);
      self::assertSame($contents, file_get_contents($this->workspace . '/derived.txt'));
      self::assertSame('', $result->stderr);
    }
    self::assertSame('previous standalone document', file_get_contents($this->workspace . '/generated/openapi.json'));
  }

  public function testInvalidSelectionFailsWithoutFallingBackToTheAuthoredApplication(): void
  {
    $this->select('openapi', self::DOCUMENT, 'sha256:' . str_repeat('c', 64));
    $result = $this->runCommand(['api:export', 'openapi']);
    self::assertSame(1, $result->status);
    self::assertStringContainsString('do not match the verified artifact', $result->stdout);
    self::assertStringNotContainsString('Authored', $result->stdout . $result->stderr);
    self::assertSame('previous standalone document', file_get_contents($this->workspace . '/generated/openapi.json'));
  }

  private function select(string $format, string $contents, ?string $artifact = null): void
  {
    file_put_contents($this->workspace . '/selected-export.json', json_encode([
      'formatVersion' => 1, 'kind' => 'selected-api-export', 'framework' => 'assegai',
      'selectionIdentity' => 'sha256:' . str_repeat('a', 64), 'readinessIdentity' => 'sha256:' . str_repeat('b', 64),
      'artifactSha256' => $artifact ?? 'sha256:' . hash('sha256', self::DOCUMENT),
      'exportFormat' => $format, 'contents' => $contents,
    ], JSON_THROW_ON_ERROR));
  }

  /** @param non-empty-list<string> $arguments */
  private function runCommand(array $arguments): ProcessResult
  {
    $entrypoint = realpath(__DIR__ . '/../../bin/assegai') ?: throw new RuntimeException('Console entrypoint is unavailable.');
    $environment = getenv();
    $environment['ASSEGAI_NO_UPDATE_CHECK'] = '1';
    return (new ProcessRunner())->run([
      PHP_BINARY, $entrypoint, ...$arguments, '--directory=' . $this->workspace, '--compiler=' . $this->workspace . '/compiler.php',
    ], $this->workspace, 5, 1048576, $environment);
  }
}
