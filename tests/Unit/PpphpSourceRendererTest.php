<?php

use Assegai\Console\Core\Schematics\Enumerations\ProjectLanguage;

it('renders named callable error contracts while preserving documentation and attributes', function () {
  $source = <<<'PHP'
<?php
namespace Acme;
use Domain\Failure;
abstract class Service
{
  /**
   * Fetch the record.
   * @throws Failure | \Storage\Failure when storage fails
   * @throws Failure
   * @return (Result&Valid)|Missing
   */
  #[Route(options: ['nested' => [1, 2]])]
  #[Audit]
  abstract protected function fetch(#[Param] string $id): (Result&Valid)|Missing;

  /** @throws Failure */
  public function __construct(string $id) {}
}
/** @throws \Domain\Failure */
function readRecord(): void {}
PHP;
  $rendered = ProjectLanguage::PPPHP->render($source);
  expect($rendered)->toContain('fetch(#[Param] string $id): (Result&Valid)|Missing throws Failure, \\Storage\\Failure;');
  expect($rendered)->toContain('function __construct(string $id) throws Failure {}');
  expect($rendered)->toContain('function readRecord(): void throws \\Domain\\Failure {}');
  expect($rendered)->toContain('@throws Failure | \\Storage\\Failure when storage fails', '@return (Result&Valid)|Missing', '#[Audit]');
  expect(ProjectLanguage::PHP->render($source))->toBe($source);
  expect(ProjectLanguage::PPPHP->render($rendered))->toBe($rendered);
});

it('renders contracts in already strict sources and preserves unrelated strings and comments', function () {
  $source = <<<'PHP'
<?php
declare(strict_types=1);
/** @throws Failure */
class Example
{
  /** @throws Failure */
  private string $property;
  // function fake(): void {}
  /** This description mentions @throws without declaring an error contract. */
  public function untouched(): string { return 'function fake(): void {}'; }
  /** @throws Failure */
  public function checked(): void {}
}
PHP;
  $rendered = ProjectLanguage::PPPHP->render($source);
  expect($rendered)->toContain('function untouched(): string {', 'return \'function fake(): void {}\';');
  expect($rendered)->toContain('function checked(): void throws Failure {}');
  expect(substr_count($rendered, ' throws '))->toBe(1);
  expect(substr_count($rendered, 'declare(strict_types=1)'))->toBe(1);
});

it('recognizes strict declarations lexically and upgrades a weak declaration', function () {
  $commented = "<?php\n// declare(strict_types=1);\nfunction value(): string { return 'declare(strict_types=1)'; }";
  expect(ProjectLanguage::PPPHP->render($commented))->toStartWith("<?php\n\ndeclare(strict_types=1);");
  $weak = "<?php\ndeclare /* keep this */ ( strict_types = 0 );\nfunction value(): int { return 0; }";
  expect(ProjectLanguage::PPPHP->render($weak))->toContain('declare /* keep this */ ( strict_types = 1 );');
  expect(ProjectLanguage::PHP->render($weak))->toBe($weak);
});

it('does not confuse a return type named throws with a native clause', function () {
  $source = '<?php /** @throws Failure */ function read(): throws {}';
  expect(ProjectLanguage::PPPHP->render($source))->toContain('function read(): throws throws Failure {}');
});

it('rejects an unrecognized opening tag for ++PHP generation', function () {
  expect(fn() => ProjectLanguage::PPPHP->render('<?phpinvalid'))
    ->toThrow(RuntimeException::class, 'opening tag');
});

it('rejects unsupported documented contracts instead of losing part of the error set', function (string $contract) {
  $source = '<?php /** @throws ' . $contract . ' */ function read(): void {}';
  expect(fn() => ProjectLanguage::PPPHP->render($source))->toThrow(RuntimeException::class, '@throws contract');
  expect(ProjectLanguage::PHP->render($source))->toBe($source);
})->with(['?Failure', 'Failure<Other>', 'Failure&Other', 'Failure & Other', 'Failure[]', 'Failure | ?Other']);

it('rejects checked contracts at boundaries that have no native throws clause', function (string $source) {
  expect(fn() => ProjectLanguage::PPPHP->render($source))->toThrow(RuntimeException::class, 'must be handled');
  expect(ProjectLanguage::PHP->render($source))->toBe($source);
})->with([
  '<?php return /** @throws Failure */ function (): void {};',
  '<?php return /** @throws Failure */ fn(): int => 1;',
  '<?php class Example { /** @throws Failure */ public function __destruct() {} }',
]);
