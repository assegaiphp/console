<?php

namespace Assegai\Console\WebComponents\HotReload;

use Assegai\Console\Util\Path;
use Assegai\Console\WebComponents\WebComponentConfig;
use Assegai\Console\WebComponents\WebComponentGroup;
use Closure;

final class WebComponentHotReloadState
{
  private ?string $lastVersion = null;
  private float $lastWriteAt = 0.0;

  /** @param Closure(): string $resolveFilename */
  public function __construct(
    private readonly string $workspace,
    private readonly Closure $resolveFilename,
    private readonly ?WebComponentGroup $group = null,
  ) {}

  public function activate(): bool
  {
    $filename = $this->getFilename();
    $directory = dirname($filename);

    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
      return false;
    }

    $this->lastVersion = $this->resolveBundleVersion() ?? $this->makeVersion();

    return $this->writeState($this->lastVersion);
  }

  public function synchronize(?string $version = null, bool $checkBundle = true): bool
  {
    $version ??= ($checkBundle ? $this->resolveBundleVersion() : null) ?? $this->lastVersion ?? $this->makeVersion();
    $heartbeatSeconds = max(0.25, WebComponentConfig::getHotReloadPollInterval($this->workspace) / 1000);

    if ($version === $this->lastVersion && (microtime(true) - $this->lastWriteAt) < $heartbeatSeconds) {
      return true;
    }

    $this->lastVersion = $version;

    return $this->writeState($version);
  }

  public function deactivate(): void
  {
    $filename = $this->getFilename();
    if (!is_file($filename)) {
      return;
    }

    $existingState = $this->readState();
    $version = $existingState['version'] ?? $this->lastVersion ?? $this->resolveBundleVersion() ?? $this->makeVersion();
    $pollInterval = WebComponentConfig::getHotReloadPollInterval($this->workspace);
    $graceSeconds = max(5, (int) ceil(($pollInterval / 1000) * 3));
    $payload = [
      'active' => false,
      'bundleUrl' => $existingState['bundleUrl'] ?? $this->getBundleUrl(),
      'interval' => $pollInterval,
      'version' => $version,
      'createdAt' => $existingState['createdAt'] ?? gmdate(DATE_ATOM),
      'updatedAt' => gmdate(DATE_ATOM),
      'expiresAt' => gmdate(DATE_ATOM, time() + $graceSeconds),
    ];

    if ($this->publish($filename, $payload)) {
      $this->lastWriteAt = microtime(true);
    }
  }

  private function getFilename(): string
  {
    return ($this->resolveFilename)();
  }

  private function getBundleUrl(): string
  {
    $path = '/' . ltrim($this->group->output ?? WebComponentConfig::getOutputPath($this->workspace), '/');

    if (str_starts_with($path, '/public/')) {
      return substr($path, strlen('/public'));
    }

    return $path;
  }

  private function writeState(string $version): bool
  {
    $filename = $this->getFilename();
    $existingState = $this->readState();
    $payload = [
      'active' => true,
      'bundleUrl' => $this->getBundleUrl(),
      'interval' => WebComponentConfig::getHotReloadPollInterval($this->workspace),
      'version' => $version,
      'createdAt' => $existingState['createdAt'] ?? gmdate(DATE_ATOM),
      'updatedAt' => gmdate(DATE_ATOM),
      'expiresAt' => gmdate(DATE_ATOM, time() + WebComponentConfig::getHotReloadTtl($this->workspace)),
    ];

    if ($this->publish($filename, $payload)) {
      $this->lastWriteAt = microtime(true);
      return true;
    }

    return false;
  }

  /** @param array<string, mixed> $payload */
  private function publish(string $filename, array $payload): bool
  {
    $contents = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $directory = dirname($filename);
    $temporary = @tempnam($directory, '.wc-marker-');
    if ($temporary === false) {
      return false;
    }
    try {
      return dirname($temporary) === $directory
        && @file_put_contents($temporary, $contents, LOCK_EX) === strlen($contents)
        && @rename($temporary, $filename);
    } finally {
      if (is_file($temporary)) {
        unlink($temporary);
      }
    }
  }

  /**
   * @return array<string, mixed>|null
   */
  private function readState(): ?array
  {
    $filename = $this->getFilename();

    if (!is_file($filename)) {
      return null;
    }

    $contents = file_get_contents($filename);

    if (!$contents) {
      return null;
    }

    $state = json_decode($contents, true);

    return is_array($state) ? $state : null;
  }

  private function resolveBundleVersion(): ?string
  {
    $bundleFilename = Path::join($this->workspace, $this->group->output ?? WebComponentConfig::getOutputPath($this->workspace));

    if (!is_file($bundleFilename)) {
      return null;
    }

    $hash = hash_file('sha1', $bundleFilename);

    return $hash !== false
      ? $hash
      : null;
  }

  private function makeVersion(): string
  {
    return sha1((string)microtime(true));
  }
}
