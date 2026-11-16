<?php

declare(strict_types=1);

namespace Assegai\Console\WebComponents\Builder;

use Assegai\Console\WebComponents\WebComponentGroup;
use Assegai\Console\WebComponents\WebComponentGroupResolver;
use RuntimeException;

/** Reports complete native builds. The engine alone activates selected applications. */
final class WebComponentSuccessReceipt
{
  private const int MAX_BYTES = 16384;
  private const int MAX_ASSET_BYTES = 16777216;
  /** @var array<int, array{assets: array<string, array{path: string, sha256: string}>, absent: list<string>}> */
  private array $completed = [];
  private string $workspace;
  private string $filename;

  /** @param list<WebComponentGroup> $groups */
  public function __construct(string $workspace, string $filename, private readonly string $sessionId, private readonly array $groups)
  {
    $root = realpath($workspace);
    $directory = realpath(dirname($filename));
    if ($root === false || $directory === false || !is_dir($directory)
      || preg_match('~^(?:/|[A-Za-z]:[\\\\/]|\\\\\\\\)~', $filename) !== 1
      || preg_match('/[\x00-\x1f\x7f]/', $filename) || is_link($filename) || !str_ends_with($filename, '.json')
      || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{15,127}\z/', $sessionId) !== 1
      || count($groups) > 64) {
      throw new RuntimeException('Development receipts require a bounded session and an existing external JSON destination.');
    }
    if (WebComponentGroupResolver::contains($root . '/public', $directory)) {
      throw new RuntimeException('Development receipts must be outside the authored public directory.');
    }
    $this->workspace = $root;
    $this->filename = $directory . DIRECTORY_SEPARATOR . basename($filename);
    if (is_file($this->filename)) {
      $existing = file_get_contents($this->filename, length: self::MAX_BYTES + 1);
      $document = is_string($existing) && strlen($existing) <= self::MAX_BYTES ? json_decode($existing, true) : null;
      if (!is_array($document) || ($document['sessionId'] ?? null) !== $sessionId || ($document['authoredRoot'] ?? null) !== $root) {
        throw new RuntimeException('The development receipt is owned by another session or is invalid.');
      }
    }
    foreach ($groups as $group) {
      $this->relativeOutput($group);
    }
  }

  /** @param array<int, string> $versions Successful builder versions for this tick. */
  public function synchronize(array $versions): bool
  {
    foreach ($versions as $number => $version) {
      $group = $this->groups[$number] ?? null;
      if ($group === null) {
        throw new RuntimeException('The builder reported an unknown Web Component group.');
      }
      $relative = $this->relativeOutput($group);
      $css = substr($relative, 0, -3) . '.css';
      $javascript = $this->readAsset($relative);
      $stylesheet = $this->readAsset($css);
      if ($javascript === null || sha1(sha1($javascript) . ($stylesheet === null ? '' : sha1($stylesheet))) !== $version) {
        return false; // A later build has already changed the reported outputs.
      }
      $assets = ['/' . $relative => ['path' => $relative, 'sha256' => hash('sha256', $javascript)]];
      $absent = [];
      if ($stylesheet === null) {
        $absent[] = $css;
      } else {
        $assets['/' . $css] = ['path' => $css, 'sha256' => hash('sha256', $stylesheet)];
      }
      $this->completed[$number] = ['assets' => $assets, 'absent' => $absent];
    }
    if (count($this->completed) !== count($this->groups)) {
      return false;
    }
    $assets = [];
    $absent = [];
    foreach ($this->completed as $success) {
      foreach ($success['assets'] as $url => $asset) {
        $contents = $this->readAsset($asset['path']);
        if ($contents === null || !hash_equals($asset['sha256'], hash('sha256', $contents))) {
          return false;
        }
        if (isset($assets[$url])) {
          throw new RuntimeException('Web Component success assets must have distinct public URLs.');
        }
        $assets[$url] = $asset;
      }
      foreach ($success['absent'] as $path) {
        if (file_exists($this->workspace . '/public/' . $path) || is_link($this->workspace . '/public/' . $path)) {
          return false;
        }
        $absent[] = $path;
      }
    }
    ksort($assets, SORT_STRING);
    sort($absent, SORT_STRING);
    $names = array_map(static fn(WebComponentGroup $group): ?string => $group->name, $this->groups);
    sort($names, SORT_STRING);
    $payload = json_encode([
      'formatVersion' => 1, 'kind' => 'web-component-success', 'authoredRoot' => $this->workspace,
      'sessionId' => $this->sessionId, 'groups' => $names, 'assets' => $assets === [] ? new \stdClass() : $assets, 'absent' => $absent,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
    if (strlen($payload) > self::MAX_BYTES || count($assets) > 128) {
      throw new RuntimeException('The complete Web Component receipt exceeds its 16 KiB or 128-asset limit.');
    }
    if (is_file($this->filename) && file_get_contents($this->filename, length: self::MAX_BYTES + 1) === $payload) {
      return true;
    }
    $temporary = tempnam(dirname($this->filename), '.wc-success-');
    if ($temporary === false) {
      throw new RuntimeException('Cannot create a temporary Web Component receipt.');
    }
    try {
      if (file_put_contents($temporary, $payload, LOCK_EX) !== strlen($payload) || !rename($temporary, $this->filename)) {
        throw new RuntimeException('Cannot publish the complete Web Component success receipt.');
      }
    } finally {
      if (is_file($temporary)) {
        unlink($temporary);
      }
    }
    return true;
  }

  private function relativeOutput(WebComponentGroup $group): string
  {
    if (realpath($group->workspace) !== $this->workspace || !str_starts_with($group->output, 'public/')
      || !str_ends_with($group->output, '.js') || strlen($group->output) > 2048
      || preg_match('~[\\\\?#:\x00-\x20\x7f]~', $group->output)
      || array_intersect(explode('/', $group->output), ['', '.', '..'])) {
      throw new RuntimeException('Development Web Component outputs must be contained public JavaScript files.');
    }
    return substr($group->output, strlen('public/'));
  }

  private function readAsset(string $relative): ?string
  {
    $filename = $this->workspace . '/public/' . $relative;
    if (!file_exists($filename) && !is_link($filename)) {
      return null;
    }
    $resolved = realpath($filename);
    if ($resolved === false || !is_file($resolved) || is_link($filename)
      || !WebComponentGroupResolver::contains($this->workspace . '/public', $resolved)) {
      throw new RuntimeException('Web Component success assets must be regular contained public files.');
    }
    $contents = file_get_contents($resolved, length: self::MAX_ASSET_BYTES + 1);
    if ($contents === false || strlen($contents) > self::MAX_ASSET_BYTES) {
      throw new RuntimeException('A Web Component success asset is unreadable or exceeds 16 MiB.');
    }
    return $contents;
  }
}
