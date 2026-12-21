<?php

declare(strict_types=1);

namespace Assegai\Console\Releases;

use Assegai\Console\Util\ComposerManifest;
use Assegai\Console\Util\RequirementIntent;

/** Validates generated owner receipts; it never turns a plan into publication authority. */
final class ReleaseEvidenceValidator
{
  /** @param array<string, mixed> $canonical
   * @param array<string, mixed> $evidence
   * @param list<array{code: string, path: string, message: string}> $issues
   */
  public function validate(ReleaseInventory $inventory, ReleaseStage $stage, string $inventoryHash, string $modulesHash, array $canonical, array $evidence, array &$issues): void
  {
    if (($evidence['schema'] ?? null) !== 2 || ($evidence['purpose'] ?? null) !== ReleasePurpose::CurrentTrain->value
      || ($evidence['inventorySha256'] ?? null) !== $inventoryHash
      || ($evidence['canonicalModulesSha256'] ?? null) !== $modulesHash) {
      $issues[] = ReleaseInventoryValidator::createIssue('stale-evidence', 'evidence', 'Evidence must bind the exact inventory and canonical module bytes.');
      return;
    }
    $membership = ReleaseInventoryValidator::map($evidence['membership'] ?? null);
    $publishedNames = $membership['publishedPackages'] ?? null;
    $unpublishedNames = $membership['unpublishedModules'] ?? null;
    $retired = ReleaseInventoryValidator::map($canonical['retired']);
    $released = $inventory->getReleasedPackages();
    if (($membership['status'] ?? null) !== 'passed' || ($membership['canonicalModulesSha256'] ?? null) !== $modulesHash
      || !ReleaseInventoryValidator::isHash($membership['catalogSha256'] ?? null)
      || !is_array($publishedNames) || !array_is_list($publishedNames)
      || !is_array($unpublishedNames) || !array_is_list($unpublishedNames)
      || array_filter([...$publishedNames, ...$unpublishedNames], static fn(mixed $name): bool => !is_string($name)) !== []) {
      $issues[] = ReleaseInventoryValidator::createIssue('membership-evidence', 'evidence.membership', 'A catalog reconciliation bound to canonical membership is required.');
    } else {
      $plannedNames = array_keys($inventory->packages);
      if (array_diff($publishedNames, [...array_keys($released), ...array_keys($retired)])
        || array_diff($unpublishedNames, $plannedNames)
        || array_diff($plannedNames, [...$publishedNames, ...$unpublishedNames])
        || array_intersect($publishedNames, $unpublishedNames)) {
        $issues[] = ReleaseInventoryValidator::createIssue('membership-evidence', 'evidence.membership', 'Published, unpublished and retired packages must all be explicitly accounted for.');
      }
    }
    $modules = ReleaseInventoryValidator::map($evidence['modules'] ?? null);
    if (array_diff(array_keys($inventory->packages), array_keys($modules)) || array_diff(array_keys($modules), array_keys($inventory->packages))) {
      $issues[] = ReleaseInventoryValidator::createIssue('module-evidence', 'evidence.modules', 'Source/check evidence must cover exactly the planned modules.');
    }
    $sources = [];
    $dependencies = [];
    foreach ($inventory->packages as $name => $plan) {
      $module = ReleaseInventoryValidator::map($modules[$name] ?? null);
      $source = $module['sourceSha'] ?? null;
      $dependency = $module['dependencySha256'] ?? null;
      if (!self::isGitCommitSha($source) || !ReleaseInventoryValidator::isHash($dependency)
        || !ReleaseInventoryValidator::isHash($module['manifestSha256'] ?? null)) {
        $issues[] = ReleaseInventoryValidator::createIssue('source-identity', 'evidence.modules.' . $name, 'Exact candidate source, manifest and dependency identities are required.');
        continue;
      }
      $isReleased = isset($released[$name]);
      if ($isReleased) {
        $sources[$name] = $source;
        $dependencies[$name] = $dependency;
      }
      $checks = ReleaseInventoryValidator::map($module['checks'] ?? null);
      foreach ($isReleased ? ['package', 'releaseNotes'] : [] as $kind) {
        $check = ReleaseInventoryValidator::map($checks[$kind] ?? null);
        if (($check['status'] ?? null) !== 'passed' || ($check['sourceSha'] ?? null) !== $source
          || ($check['dependencySha256'] ?? null) !== $dependency || ($check['manifestSha256'] ?? null) !== $module['manifestSha256']) {
          $issues[] = ReleaseInventoryValidator::createIssue('candidate-check', 'evidence.modules.' . $name . '.checks.' . $kind,
            'A completed check must name the exact candidate source and dependencies.');
        }
      }
      foreach (['require', 'require-dev'] as $section) {
        foreach (ReleaseInventoryValidator::map($module[$section] ?? null) as $dependencyName => $constraint) {
          if (!str_starts_with($dependencyName, 'assegaiphp/')) {
            continue;
          }
          $dependencyPlan = $inventory->packages[$dependencyName] ?? null;
          $dependencyLine = $inventory->packageReleaseLines[$dependencyName] ?? null;
          if ($dependencyPlan === null || $dependencyLine === null || !is_string($constraint)) {
            $issues[] = ReleaseInventoryValidator::createIssue('dependency-membership', 'evidence.modules.' . $name . '.' . $section,
              'First-party dependencies must identify a planned canonical module and a constraint.');
            continue;
          }
          if ($isReleased && !isset($released[$dependencyName])) {
            $issues[] = ReleaseInventoryValidator::createIssue('unreleased-dependency', 'evidence.modules.' . $name . '.' . $section . '.' . $dependencyName,
              'A released module cannot depend on an unreleased module.');
          }
          if (!ReleaseInventoryValidator::allowsVersion($dependencyPlan['version'], $constraint)) {
            $issues[] = ReleaseInventoryValidator::createIssue('dependency-target', 'evidence.modules.' . $name . '.' . $section . '.' . $dependencyName,
              'Current-train qualification requires acceptance of the exact planned dependency artifact.');
          }
          $sections = isset($module['dependencySupport']) ? ReleaseInventoryValidator::map($module['dependencySupport']) : [];
          $providers = isset($sections[$section]) ? ReleaseInventoryValidator::map($sections[$section]) : [];
          foreach (DependencySupport::findIssues($constraint, $dependencyPlan['installConstraint'], $providers[$dependencyName] ?? null) as $message) {
            $issues[] = ReleaseInventoryValidator::createIssue('dependency-line', 'evidence.modules.' . $name . '.' . $section . '.' . $dependencyName, $message);
          }
        }
      }
    }
    ksort($sources, SORT_STRING);
    ksort($dependencies, SORT_STRING);
    $sourcesHash = 'sha256:' . hash('sha256', json_encode($sources, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $dependenciesHash = 'sha256:' . hash('sha256', json_encode($dependencies, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    $composer = ReleaseInventoryValidator::map($evidence['composer'] ?? null);
    if (($composer['status'] ?? null) !== 'passed' || ($composer['candidateSourcesSha256'] ?? null) !== $sourcesHash
      || ($composer['candidateDependenciesSha256'] ?? null) !== $dependenciesHash
      || !ReleaseInventoryValidator::isHash($composer['lockSha256'] ?? null)) {
      $issues[] = ReleaseInventoryValidator::createIssue('composer-evidence', 'evidence.composer', 'Composer resolution must bind every exact candidate and its resolved lock.');
    }
    $resolved = ReleaseInventoryValidator::map($composer['versions'] ?? null);
    if (array_diff(array_keys($resolved), array_keys($released)) || array_diff(array_keys($released), array_keys($resolved))) {
      $issues[] = ReleaseInventoryValidator::createIssue('composer-versions', 'evidence.composer.versions', 'Resolved packages must match the entire reviewed plan.');
    }
    foreach ($released as $name => $plan) {
      if (!ReleaseInventoryValidator::versionsMatch($resolved[$name] ?? null, $plan['version'])) {
        $issues[] = ReleaseInventoryValidator::createIssue('composer-versions', 'evidence.composer.versions.' . $name, 'The resolved stable version must match the reviewed version after Composer normalization.');
      }
    }
    $this->cliPlans($inventory, $sources[ReleaseInventory::CONSOLE_PACKAGE] ?? null, $dependencies[ReleaseInventory::CONSOLE_PACKAGE] ?? null, $evidence['cli'] ?? null, $issues);
    $this->website($inventoryHash, $modulesHash, $evidence['website'] ?? null, $issues);
    if ($stage === ReleaseStage::Publish) {
      $this->publication($inventory, $sources, $evidence['publication'] ?? null, $issues);
    }
  }

  /** @param list<array{code: string, path: string, message: string}> $issues */
  private function cliPlans(ReleaseInventory $inventory, ?string $source, ?string $dependency, mixed $value, array &$issues): void
  {
    $cli = ReleaseInventoryValidator::map($value);
    if ($source === null || $dependency === null || ($cli['sourceSha'] ?? null) !== $source || ($cli['dependencySha256'] ?? null) !== $dependency) {
      $issues[] = ReleaseInventoryValidator::createIssue('cli-source', 'evidence.cli', 'CLI catalog/default/update observations must name the reviewed Console source and dependencies.');
    }
    foreach (['catalog', 'defaults', 'update'] as $kind) {
      $recommendations = ReleaseInventoryValidator::map($cli[$kind] ?? null);
      if ($kind === 'catalog' && array_diff(array_keys($inventory->getReleasedPackages()), array_keys($recommendations))) {
        $issues[] = ReleaseInventoryValidator::createIssue('cli-membership', 'evidence.cli.catalog', 'CLI recommendations must include every canonical module.');
      }
      if ($recommendations === []) {
        $issues[] = ReleaseInventoryValidator::createIssue('cli-plan', 'evidence.cli.' . $kind, 'A real catalog/default/update observation is required.');
      }
      foreach ($recommendations as $name => $constraint) {
        $plan = $inventory->packages[$name] ?? null;
        $line = $inventory->packageReleaseLines[$name] ?? null;
        if ($plan === null || $line === null || ($inventory->publication[$name] ?? null) !== ModulePublication::Released || !is_string($constraint)) {
          $issues[] = ReleaseInventoryValidator::createIssue('cli-plan', 'evidence.cli.' . $kind, 'CLI plans contain an unplanned package or invalid constraint.');
          continue;
        }
        if ($kind === 'catalog' && $constraint !== $plan['installConstraint']) {
          $issues[] = ReleaseInventoryValidator::createIssue('cli-recommendation', 'evidence.cli.catalog.' . $name, 'The catalog recommendation differs from the reviewed inventory.');
        }
        $messages = $kind === 'update' ? ReleaseInventoryValidator::findRangeIssues($constraint)
          : ReleaseInventoryValidator::findSubsetIssues($constraint, $plan['installConstraint']);
        foreach ($messages as $message) {
          $issues[] = ReleaseInventoryValidator::createIssue('cli-line', 'evidence.cli.' . $kind . '.' . $name, $message);
        }
      }
      if ($kind === 'update') { $this->updateOperation($inventory, $cli['updateOperation'] ?? null, $recommendations, $issues); }
    }
  }

  /** @param array<string, mixed> $after
   * @param list<array{code: string, path: string, message: string}> $issues
   */
  private function updateOperation(ReleaseInventory $inventory, mixed $value, array $after, array &$issues): void
  {
    $operation = ReleaseInventoryValidator::map($value);
    $before = ReleaseInventoryValidator::map($operation['before'] ?? null);
    $intent = is_string($operation['intent'] ?? null) ? RequirementIntent::tryFrom($operation['intent']) : null;
    $expected = 'sha256:' . hash('sha256', json_encode(['before' => $before, 'after' => $after], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    if ($intent === null || $intent === RequirementIntent::EnforceMinimum
      || ($operation['previewSha256'] ?? null) !== $expected || !is_bool($operation['removalsApproved'] ?? null)
      || !ReleaseInventoryValidator::isHash($operation['beforeManifestSha256'] ?? null)
      || !ReleaseInventoryValidator::isHash($operation['afterManifestSha256'] ?? null)) {
      $issues[] = ReleaseInventoryValidator::createIssue('cli-update-intent', 'evidence.cli.updateOperation', 'Update observations require explicit intent, original/final manifest identities and a bound before/after preview.');
      return;
    }
    foreach ($before as $name => $constraint) {
      $next = $after[$name] ?? null;
      if (!is_string($constraint) || !is_string($next) || ReleaseInventoryValidator::findRangeIssues($constraint) !== []
        || ReleaseInventoryValidator::findRangeIssues($next) !== []) {
        $issues[] = ReleaseInventoryValidator::createIssue('cli-update-support', 'evidence.cli.updateOperation.' . $name, 'Update support observations require the complete valid original and final ranges.');
        continue;
      }
      if (($intent === RequirementIntent::PreserveSupport && $constraint !== $next)
        || (ComposerManifest::removesSupport($constraint, $next) && $operation['removalsApproved'] !== true)) {
        $issues[] = ReleaseInventoryValidator::createIssue('cli-update-support', 'evidence.cli.updateOperation.' . $name, 'Existing support must be preserved or its removal explicitly previewed and approved.');
      }
    }
    foreach ($after as $name => $constraint) {
      $recommendation = $inventory->getRecommendedConstraints()[$name] ?? null;
      if (is_string($constraint) && ($recommendation === null || (!isset($before[$name]) && ReleaseInventoryValidator::findSubsetIssues($constraint, $recommendation) !== [])
        || ($intent === RequirementIntent::CoordinatedUpgrade && $inventory->findRequirementIssues($name, $constraint) !== []))) {
        $issues[] = ReleaseInventoryValidator::createIssue('cli-update-target', 'evidence.cli.update.' . $name, 'New recommendations and coordinated upgrades must accept the requested train without an unsupported downgrade.');
      }
    }
  }

  /** @param list<array{code: string, path: string, message: string}> $issues */
  private function website(string $inventoryHash, string $modulesHash, mixed $value, array &$issues): void
  {
    $website = ReleaseInventoryValidator::map($value);
    $receipt = ReleaseInventoryValidator::map($website['content'] ?? null);
    $checks = ReleaseInventoryValidator::map($receipt['checks'] ?? null);
    $content = ReleaseInventoryValidator::map($checks['content'] ?? null);
    $source = $website['sourceSha'] ?? null;
    $lock = $website['composerLockSha256'] ?? null;
    if (!self::isGitCommitSha($source) || !ReleaseInventoryValidator::isHash($lock)
      || ($receipt['schema'] ?? null) !== 1 || ($receipt['kind'] ?? null) !== 'website-content'
      || ($receipt['inventorySha256'] ?? null) !== $inventoryHash || ($receipt['canonicalModulesSha256'] ?? null) !== $modulesHash
      || ($receipt['sourceSha'] ?? null) !== $source || ($receipt['sourceClean'] ?? null) !== true
      || ($receipt['composerLockSha256'] ?? null) !== $lock || ($content['status'] ?? null) !== 'passed'
      || ($content['errors'] ?? null) !== []
      || (array_key_exists('passed', $receipt) && $receipt['passed'] !== true)
      || (array_key_exists('errors', $receipt) && $receipt['errors'] !== [])) {
      $issues[] = ReleaseInventoryValidator::createIssue('website-content', 'evidence.website.content', 'Website content must pass against the reviewed clean candidate and exact lock/input digests.');
    }
    foreach (['runtime', 'render'] as $kind) {
      $check = ReleaseInventoryValidator::map($website[$kind] ?? null);
      if (($check['status'] ?? null) !== 'passed' || ($check['sourceSha'] ?? null) !== $source || ($check['composerLockSha256'] ?? null) !== $lock) {
        $issues[] = ReleaseInventoryValidator::createIssue('website-check', 'evidence.website.' . $kind, 'Website runtime/render evidence must bind the same reviewed candidate and lock.');
      }
    }
  }

  /** @param array<string, string> $sources
   * @param list<array{code: string, path: string, message: string}> $issues
   */
  private function publication(ReleaseInventory $inventory, array $sources, mixed $value, array &$issues): void
  {
    $published = ReleaseInventoryValidator::map($value);
    foreach ($inventory->getReleasedPackages() as $name => $plan) {
      $entry = isset($published[$name]) ? ReleaseInventoryValidator::map($published[$name]) : [];
      if (($entry['status'] ?? null) !== 'observed' || !ReleaseInventoryValidator::versionsMatch($entry['version'] ?? null, $plan['version'])
        || ($entry['stability'] ?? null) !== 'stable' || ($entry['sourceSha'] ?? null) !== ($sources[$name] ?? null)
        || ($entry['tagSourceSha'] ?? null) !== ($sources[$name] ?? null)
        || !is_int($entry['observedAt'] ?? null) || $entry['observedAt'] > time() || $entry['observedAt'] < time() - 86400) {
        $issues[] = ReleaseInventoryValidator::createIssue('package-publication', 'evidence.publication.' . $name,
          'A fresh successful stable-package observation must match the planned version and reviewed tag/source.');
      }
    }
  }

  public static function isGitCommitSha(mixed $value): bool
  {
    return static::gitSha($value);
  }

  /** @deprecated Use isGitCommitSha(). Scheduled for removal in 0.13.0. */
  public static function gitSha(mixed $value): bool
  {
    return is_string($value) && preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $value) === 1;
  }
}
