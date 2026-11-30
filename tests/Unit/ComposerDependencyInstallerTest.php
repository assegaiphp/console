<?php

use Assegai\Console\Installers\ComposerDependencyInstaller;
use Assegai\Console\Tests\Mocks\MockInput;
use Assegai\Console\Tests\Mocks\MockOutput;
use Assegai\Console\Util\ProcessResult;
use Symfony\Component\Console\Helper\FormatterHelper;
use Symfony\Component\Console\Helper\QuestionHelper;

final class RecordingComposerInstaller extends ComposerDependencyInstaller
{
  /** @var list<non-empty-list<string>> */
  public array $commands = [];

  public function __construct(private bool $failure)
  {
    parent::__construct(new MockInput(), new MockOutput(), new FormatterHelper(), new QuestionHelper(), __DIR__);
  }

  protected function executeComposer(array $arguments): ProcessResult
  {
    $this->commands[] = $arguments;
    return new ProcessResult($this->failure ? 7 : 0, '', '');
  }
}

it('reports Composer failures instead of treating captured output as success', function () {
  expect((new RecordingComposerInstaller(true))->install())->toBe(1);
  expect((new RecordingComposerInstaller(false))->install())->toBe(0);
});

it('stops before autoload regeneration when lock refresh fails', function () {
  $installer = new RecordingComposerInstaller(true);
  expect($installer->refreshAutoload())->toBe(1);
  expect($installer->commands)->toHaveCount(1);
  expect($installer->commands[0])->toContain('--lock', '--no-install', '--no-scripts', '--no-plugins');
});

it('refreshes only the lock metadata before regenerating autoloading', function () {
  $installer = new RecordingComposerInstaller(false);
  expect($installer->refreshAutoload())->toBe(0);
  expect($installer->commands)->toHaveCount(2);
  expect($installer->commands[0][0])->toBe('update');
  expect($installer->commands[0])->toContain('--lock', '--no-install', '--no-scripts', '--no-plugins');
  expect($installer->commands[1][0])->toBe('dump-autoload');
  expect($installer->commands[1])->toContain('--no-scripts', '--no-plugins');
});
