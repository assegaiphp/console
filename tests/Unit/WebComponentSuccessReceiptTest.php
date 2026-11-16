<?php

use Assegai\Console\WebComponents\Builder\WebComponentSuccessReceipt;
use Assegai\Console\WebComponents\WebComponentGroup;

beforeEach(function () {
  $this->receiptDirectory = sys_get_temp_dir() . '/assegai-wc-receipt-' . bin2hex(random_bytes(8));
  mkdir($this->receiptDirectory . '/app/public/js', 0755, true);
  mkdir($this->receiptDirectory . '/state');
  $this->receiptDirectory = realpath($this->receiptDirectory);
  $this->authoredRoot = $this->receiptDirectory . '/app';
  $this->receiptFile = $this->receiptDirectory . '/state/wc.json';
  $this->receiptSession = str_repeat('s', 32);
  $this->receiptGroups = [];
  foreach (['site', 'admin'] as $name) {
    file_put_contents($this->authoredRoot . '/public/js/' . $name . '.js', 'const ' . $name . ' = 1;');
    $this->receiptGroups[] = new WebComponentGroup($this->authoredRoot, $name, [], 'public/js/' . $name . '.js', $this->authoredRoot . '/.cache/' . $name, 'unused');
  }
  $this->buildVersion = function (int $number): string {
    $output = $this->authoredRoot . '/' . $this->receiptGroups[$number]->output;
    $css = substr($output, 0, -3) . '.css';
    return sha1(hash_file('sha1', $output) . (is_file($css) ? hash_file('sha1', $css) : ''));
  };
});

afterEach(function () {
  $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->receiptDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
  foreach ($items as $item) {
    if ($item->isDir() && !$item->isLink()) {
      rmdir($item->getPathname());
    } else {
      unlink($item->getPathname());
    }
  }
  rmdir($this->receiptDirectory);
});

it('publishes one canonical receipt only after every group succeeds, including CSS and its removal', function () {
  file_put_contents($this->authoredRoot . '/public/js/site.css', 'body{color:red}');
  $receipt = new WebComponentSuccessReceipt($this->authoredRoot, $this->receiptFile, $this->receiptSession, $this->receiptGroups);
  expect($receipt->synchronize([0 => ($this->buildVersion)(0)]))->toBeFalse()
    ->and(file_exists($this->receiptFile))->toBeFalse();
  expect($receipt->synchronize([1 => ($this->buildVersion)(1)]))->toBeTrue();
  $first = file_get_contents($this->receiptFile);
  $document = json_decode($first, true, flags: JSON_THROW_ON_ERROR);
  expect($document['groups'])->toBe(['admin', 'site'])
    ->and($document['assets']['/js/site.css'])->toBe(['path' => 'js/site.css', 'sha256' => hash('sha256', 'body{color:red}')])
    ->and($document['absent'])->toBe(['js/admin.css'])
    ->and($receipt->synchronize([]))->toBeTrue()->and(file_get_contents($this->receiptFile))->toBe($first);
  unlink($this->authoredRoot . '/public/js/site.css');
  expect($receipt->synchronize([0 => ($this->buildVersion)(0)]))->toBeTrue();
  $document = json_decode(file_get_contents($this->receiptFile), true, flags: JSON_THROW_ON_ERROR);
  expect($document['assets'])->not->toHaveKey('/js/site.css')
    ->and($document['absent'])->toBe(['js/admin.css', 'js/site.css'])
    ->and(glob($this->receiptDirectory . '/state/.wc-success-*'))->toBe([]);
});

it('preserves the previous receipt when a failed or newer build changes output bytes', function () {
  $receipt = new WebComponentSuccessReceipt($this->authoredRoot, $this->receiptFile, $this->receiptSession, $this->receiptGroups);
  $version = ($this->buildVersion)(0);
  expect($receipt->synchronize([0 => $version, 1 => ($this->buildVersion)(1)]))->toBeTrue();
  $previous = file_get_contents($this->receiptFile);
  file_put_contents($this->authoredRoot . '/public/js/site.js', 'partial failed output');
  expect($receipt->synchronize([0 => $version]))->toBeFalse()
    ->and($receipt->synchronize([1 => ($this->buildVersion)(1)]))->toBeFalse()
    ->and(file_get_contents($this->receiptFile))->toBe($previous);
  expect($receipt->synchronize([0 => ($this->buildVersion)(0)]))->toBeTrue()
    ->and(file_get_contents($this->receiptFile))->not->toBe($previous);
});

it('rejects public receipt destinations and receipts owned by another session', function () {
  expect(fn() => new WebComponentSuccessReceipt($this->authoredRoot, $this->authoredRoot . '/public/receipt.json', $this->receiptSession, $this->receiptGroups))
    ->toThrow(RuntimeException::class);
  file_put_contents($this->receiptFile, '{"sessionId":"another-session","authoredRoot":"other-root"}');
  expect(fn() => new WebComponentSuccessReceipt($this->authoredRoot, $this->receiptFile, $this->receiptSession, $this->receiptGroups))
    ->toThrow(RuntimeException::class);
});

it('rejects a successful output that escapes the public directory', function () {
  if (PHP_OS_FAMILY === 'Windows') {
    $this->markTestSkipped('POSIX symlink fixture.');
  }
  unlink($this->authoredRoot . '/public/js/site.js');
  file_put_contents($this->receiptDirectory . '/private.js', 'private');
  symlink($this->receiptDirectory . '/private.js', $this->authoredRoot . '/public/js/site.js');
  $receipt = new WebComponentSuccessReceipt($this->authoredRoot, $this->receiptFile, $this->receiptSession, $this->receiptGroups);
  expect(fn() => $receipt->synchronize([0 => ($this->buildVersion)(0)]))->toThrow(RuntimeException::class)
    ->and(file_exists($this->receiptFile))->toBeFalse();
});
