<?php

use Assegai\Console\WebComponents\Builder\WebComponentSuccessReceipt;
use Assegai\Console\WebComponents\WebComponentGroup;

$fixture = new class {
  public string $receiptDirectory;
  public string $authoredRoot;
  public string $receiptFile;
  public string $receiptSession;
  /** @var list<WebComponentGroup> */
  public array $receiptGroups;
  /** @var Closure(int):string */
  public Closure $buildVersion;
};

beforeEach(function () use ($fixture) {
  $fixture->receiptDirectory = sys_get_temp_dir() . '/assegai-wc-receipt-' . bin2hex(random_bytes(8));
  mkdir($fixture->receiptDirectory . '/app/public/js', 0755, true);
  mkdir($fixture->receiptDirectory . '/state');
  $fixture->receiptDirectory = realpath($fixture->receiptDirectory) ?: throw new RuntimeException('Cannot resolve the fixture directory.');
  $fixture->authoredRoot = $fixture->receiptDirectory . '/app';
  $fixture->receiptFile = $fixture->receiptDirectory . '/state/wc.json';
  $fixture->receiptSession = str_repeat('s', 32);
  $fixture->receiptGroups = [];
  foreach (['site', 'admin'] as $name) {
    file_put_contents($fixture->authoredRoot . '/public/js/' . $name . '.js', 'const ' . $name . ' = 1;');
    $fixture->receiptGroups[] = new WebComponentGroup($fixture->authoredRoot, $name, [], 'public/js/' . $name . '.js', $fixture->authoredRoot . '/.cache/' . $name, 'unused');
  }
  $fixture->buildVersion = function (int $number) use ($fixture): string {
    $output = $fixture->authoredRoot . '/' . $fixture->receiptGroups[$number]->output;
    $css = substr($output, 0, -3) . '.css';
    return sha1(hash_file('sha1', $output) . (is_file($css) ? hash_file('sha1', $css) : ''));
  };
});

afterEach(function () use ($fixture) {
  $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture->receiptDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($items as $item) {
    if ($item->isDir() && !$item->isLink()) {
      rmdir($item->getPathname());
    } else {
      unlink($item->getPathname());
    }
  }
  rmdir($fixture->receiptDirectory);
});

it('publishes one canonical receipt only after every group succeeds, including CSS and its removal', function () use ($fixture) {
  file_put_contents($fixture->authoredRoot . '/public/js/site.css', 'body{color:red}');
  $receipt = new WebComponentSuccessReceipt($fixture->authoredRoot, $fixture->receiptFile, $fixture->receiptSession, $fixture->receiptGroups);
  expect($receipt->synchronize([0 => ($fixture->buildVersion)(0)]))->toBeFalse()
    ->and(file_exists($fixture->receiptFile))->toBeFalse();
  expect($receipt->synchronize([1 => ($fixture->buildVersion)(1)]))->toBeTrue();
  $first = file_get_contents($fixture->receiptFile);
  $document = json_decode($first ?: throw new RuntimeException('Missing receipt.'), true, flags: JSON_THROW_ON_ERROR);
  expect($document['groups'])->toBe(['admin', 'site'])
    ->and($document['assets']['/js/site.css'])->toBe(['path' => 'js/site.css', 'sha256' => hash('sha256', 'body{color:red}')])
    ->and($document['absent'])->toBe(['js/admin.css'])
    ->and($receipt->synchronize([]))->toBeTrue()->and(file_get_contents($fixture->receiptFile))->toBe($first);
  unlink($fixture->authoredRoot . '/public/js/site.css');
  expect($receipt->synchronize([0 => ($fixture->buildVersion)(0)]))->toBeTrue();
  $document = json_decode(file_get_contents($fixture->receiptFile) ?: throw new RuntimeException('Missing receipt.'), true, flags: JSON_THROW_ON_ERROR);
  expect($document['assets'])->not->toHaveKey('/js/site.css')
    ->and($document['absent'])->toBe(['js/admin.css', 'js/site.css'])
    ->and(glob($fixture->receiptDirectory . '/state/.wc-success-*'))->toBe([]);
});

it('preserves the previous receipt when a failed or newer build changes output bytes', function () use ($fixture) {
  $receipt = new WebComponentSuccessReceipt($fixture->authoredRoot, $fixture->receiptFile, $fixture->receiptSession, $fixture->receiptGroups);
  $version = ($fixture->buildVersion)(0);
  expect($receipt->synchronize([0 => $version, 1 => ($fixture->buildVersion)(1)]))->toBeTrue();
  $previous = file_get_contents($fixture->receiptFile);
  file_put_contents($fixture->authoredRoot . '/public/js/site.js', 'partial failed output');
  expect($receipt->synchronize([0 => $version]))->toBeFalse()
    ->and($receipt->synchronize([1 => ($fixture->buildVersion)(1)]))->toBeFalse()
    ->and(file_get_contents($fixture->receiptFile))->toBe($previous);
  expect($receipt->synchronize([0 => ($fixture->buildVersion)(0)]))->toBeTrue()
    ->and(file_get_contents($fixture->receiptFile))->not->toBe($previous);
});

it('rejects public receipt destinations and receipts owned by another session', function () use ($fixture) {
  expect(fn() => new WebComponentSuccessReceipt($fixture->authoredRoot, $fixture->authoredRoot . '/public/receipt.json', $fixture->receiptSession, $fixture->receiptGroups))
    ->toThrow(RuntimeException::class);
  file_put_contents($fixture->receiptFile, '{"sessionId":"another-session","authoredRoot":"other-root"}');
  expect(fn() => new WebComponentSuccessReceipt($fixture->authoredRoot, $fixture->receiptFile, $fixture->receiptSession, $fixture->receiptGroups))
    ->toThrow(RuntimeException::class);
});

it('rejects a successful output that escapes the public directory', function () use ($fixture) {
  if (PHP_OS_FAMILY === 'Windows') {
    \PHPUnit\Framework\TestCase::markTestSkipped('POSIX symlink fixture.');
  }
  unlink($fixture->authoredRoot . '/public/js/site.js');
  file_put_contents($fixture->receiptDirectory . '/private.js', 'private');
  symlink($fixture->receiptDirectory . '/private.js', $fixture->authoredRoot . '/public/js/site.js');
  $receipt = new WebComponentSuccessReceipt($fixture->authoredRoot, $fixture->receiptFile, $fixture->receiptSession, $fixture->receiptGroups);
  expect(fn() => $receipt->synchronize([0 => ($fixture->buildVersion)(0)]))->toThrow(RuntimeException::class)
    ->and(file_exists($fixture->receiptFile))->toBeFalse();
});
