<?php

namespace Assegai\Console\WebComponents;

use Assegai\Console\Util\Path;

final readonly class WebComponentGroup
{
  /** @param list<string> $sources Absolute source files or directories. */
  public function __construct(
    public string $workspace,
    public ?string $name,
    public array $sources,
    public string $output,
    public string $cacheDirectory,
  ) {
  }

  public function getEntryFilename(): string
  {
    return $this->entryFilename();
  }

  /** @deprecated Use getEntryFilename(). Scheduled for removal in 0.13.0. */
  public function entryFilename(): string
  {
    return Path::join($this->cacheDirectory, WebComponentConfig::ENTRY_FILENAME);
  }

  public function getManifestFilename(): string
  {
    return $this->manifestFilename();
  }

  /** @deprecated Use getManifestFilename(). Scheduled for removal in 0.13.0. */
  public function manifestFilename(): string
  {
    return Path::join($this->cacheDirectory, WebComponentConfig::MANIFEST_FILENAME);
  }

  public function getMetafileFilename(): string
  {
    return $this->metafileFilename();
  }

  /** @deprecated Use getMetafileFilename(). Scheduled for removal in 0.13.0. */
  public function metafileFilename(): string
  {
    return Path::join($this->cacheDirectory, 'esbuild-meta.json');
  }
}
