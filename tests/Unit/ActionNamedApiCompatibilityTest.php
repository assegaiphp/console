<?php

use Assegai\Console\Api\ApiFormat;
use Assegai\Console\Core\Migrations\SQLiteDatabaseMigrator;
use Assegai\Console\Core\Schematics\Enumerations\ProjectLanguage;
use Assegai\Console\Util\Text;

it('keeps the earlier names callable through the documented deprecation window', function () {
    $text = new Text('Example Widget');
    expect($text->toKebabCase())->toBe('example-widget')
        ->and($text->kebabCase())->toBe($text->toKebabCase())
        ->and(ApiFormat::OpenApi->defaultOutput())->toBe(ApiFormat::OpenApi->getDefaultOutput())
        ->and(ProjectLanguage::PHP->extension())->toBe(ProjectLanguage::PHP->getExtension())
        ->and((new ReflectionMethod(Text::class, 'kebabCase'))->getDocComment())
        ->toContain('@deprecated', 'toKebabCase()', '0.13.0');
});

it('honors existing migrator overrides when callers adopt the action names', function () {
    $migrator = new class extends SQLiteDatabaseMigrator {
        public function __construct() {}

        public function up(?int $runs = null): int
        {
            return $runs ?? 1;
        }

        public function down(?int $rollbacks = null): int
        {
            return $rollbacks ?? 2;
        }
    };

    expect($migrator->applyMigrations(runs: 3))->toBe($migrator->up(runs: 3))
        ->and($migrator->rollbackMigrations(rollbacks: 4))->toBe($migrator->down(rollbacks: 4));
});
