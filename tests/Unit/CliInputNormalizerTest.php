<?php

use Assegai\Console\Util\CliInputNormalizer;

describe('CliInputNormalizer', function () {
  it('normalizes the long global update form', function () {
    expect(CliInputNormalizer::normalize(['assegai', 'global', 'update', '--dry-run']))
      ->toBe(['assegai', 'global:update', '--dry-run']);
  });

  it('normalizes the short global update form', function () {
    expect(CliInputNormalizer::normalize(['assegai', '-g', 'update']))
      ->toBe(['assegai', 'global:update']);
  });

  it('normalizes the explicit global option form', function () {
    expect(CliInputNormalizer::normalize(['assegai', '--global', 'update']))
      ->toBe(['assegai', 'global:update']);
  });

  it('does not reinterpret command-specific global flags', function () {
    expect(CliInputNormalizer::normalize(['assegai', 'new', 'demo', '-g']))
      ->toBe(['assegai', 'new', 'demo', '-g']);
  });

  it('rejects non-string raw argv instead of silently skipping malformed values', function (mixed $value) {
    expect(fn() => CliInputNormalizer::normalize(['assegai', 'test', $value]))
      ->toThrow(InvalidArgumentException::class, 'CLI arguments must be strings.');
  })->with(['integer' => [123], 'null' => [null], 'boolean' => [true], 'array' => [[]], 'object' => [new stdClass()]]);

  it('returns a validated ordered list before normalizing command prefixes', function () {
    expect(CliInputNormalizer::normalize(['program' => 'assegai', 'command' => 'global', 9 => 'update']))
      ->toBe(['assegai', 'global:update']);
  });
});
