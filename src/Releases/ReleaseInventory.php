<?php

declare(strict_types=1);

namespace Assegai\Console\Releases;

/** Core owns this reviewed data; candidate/check identities live in separate receipts. */
final readonly class ReleaseInventory
{
  public const string CONSOLE_PACKAGE = 'assegaiphp/console';
  public const string CORE_PACKAGE = 'assegaiphp/core';
  /** @param array<string, array{version: string, installConstraint: string}> $packages
   * @param array<string, string> $packageReleaseLines Derived from canonical module policy.
   * @param array<string, ModulePublication> $publication Derived from canonical module lifecycle.
   */
  public function __construct(public string $releaseLine, public array $packages, public WebsiteRequirements $website, public array $packageReleaseLines, public array $publication) {}

  /** @return array<string, array{version: string, installConstraint: string}> */
  public function getReleasedPackages(): array
  {
    return $this->releasedPackages();
  }

  /** @return array<string, array{version: string, installConstraint: string}>
   * @deprecated Use getReleasedPackages(). Scheduled for removal in 0.13.0.
   */
  public function releasedPackages(): array
  {
    return array_filter($this->packages, fn(array $package, string $name): bool => ($this->publication[$name] ?? null) === ModulePublication::Released, ARRAY_FILTER_USE_BOTH);
  }

  /** @return array<string, string> */
  public function getRecommendedConstraints(): array
  {
    return $this->recommendedConstraints();
  }

  /** @return array<string, string>
   * @deprecated Use getRecommendedConstraints(). Scheduled for removal in 0.13.0.
   */
  public function recommendedConstraints(): array
  {
    return array_map(static fn(array $package): string => $package['installConstraint'], $this->getReleasedPackages());
  }

  /** Recommendation planning only; full release qualification requires owner evidence.
   * @return list<string>
   */
  public function findRequirementIssues(string $name, string $constraint, ReleasePurpose $purpose = ReleasePurpose::CurrentTrain): array
  {
    return $this->requirementIssues($name, $constraint, $purpose);
  }

  /** Recommendation planning only; full release qualification requires owner evidence.
   * @return list<string>
   * @deprecated Use findRequirementIssues(). Scheduled for removal in 0.13.0.
   */
  public function requirementIssues(string $name, string $constraint, ReleasePurpose $purpose = ReleasePurpose::CurrentTrain): array
  {
    $package = $this->getReleasedPackages()[$name] ?? null;
    $line = $this->packageReleaseLines[$name] ?? null;
    if ($package === null || $line === null) { return ['The package is not a released module in this inventory.']; }
    if ($purpose === ReleasePurpose::PublishedCompatibility) { return ReleaseInventoryValidator::findRangeIssues($constraint); }
    if (ReleaseInventoryValidator::findSubsetIssues($constraint, $package['installConstraint']) === []
      || ReleaseInventoryValidator::findSubsetIssues($package['installConstraint'], $constraint) === []) { return []; }
    return ['The custom or newer requirement conflicts with the coordinated release plan.'];
  }

  /** @return array{schema: int, inventorySha256: string, canonicalModulesSha256: string, requirements: array<string, mixed>} */
  public function buildWebsiteRequest(string $inventorySha256, string $canonicalModulesSha256): array
  {
    return $this->websiteRequest($inventorySha256, $canonicalModulesSha256);
  }

  /** @return array{schema: int, inventorySha256: string, canonicalModulesSha256: string, requirements: array<string, mixed>}
   * @deprecated Use buildWebsiteRequest(). Scheduled for removal in 0.13.0.
   */
  public function websiteRequest(string $inventorySha256, string $canonicalModulesSha256): array
  {
    return ['schema' => 1, 'inventorySha256' => $inventorySha256, 'canonicalModulesSha256' => $canonicalModulesSha256,
      'requirements' => $this->website->toArray()];
  }
}
