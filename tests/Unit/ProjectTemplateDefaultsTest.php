<?php

use Assegai\Console\Core\ProjectTemplateDefaults;

describe('Project template defaults', function () {
  it('does not invent startup identity or an authored namespace for legacy projects', function () {
    $composer = ProjectTemplateDefaults::hydrateComposerConfig(['name' => 'acme/legacy']);
    $project = ProjectTemplateDefaults::hydrateAssegaiConfig(['sourceRoot' => 'app']);
    expect($composer['extra']['assegai'] ?? [])->not->toHaveKeys(['appFactory', 'rootModule']);
    expect($project)->not->toHaveKey('sourceNamespace');
    $existing = ['extra' => ['assegai' => ['appFactory' => 'custom.php', 'rootModule' => 'Acme\\CustomModule']]];
    expect(ProjectTemplateDefaults::hydrateComposerConfig($existing)['extra'])->toBe($existing['extra']);
    expect(ProjectTemplateDefaults::hydrateAssegaiConfig(['sourceNamespace' => 'Acme\\Custom'])['sourceNamespace'])->toBe('Acme\\Custom');
  });
  it('includes the current assegai.json defaults for new projects', function () {
    $config = ProjectTemplateDefaults::loadAssegaiConfig();

    expect($config['development']['server']['runtime'])->toBe('php');
    expect($config['development']['server']['host'])->toBe(DEFAULT_DEV_SERVER_HOST);
    expect($config['development']['server']['port'])->toBe(DEFAULT_DEV_SERVER_PORT);
    expect($config['development']['server']['openBrowser'])->toBeFalse();
    expect($config['development']['server']['openswoole']['workerNum'])->toBe(1);
    expect($config['development']['server']['openswoole']['taskWorkerNum'])->toBe(0);
    expect($config['development']['server']['openswoole']['maxRequest'])->toBe(0);
    $openswoole = $config['development']['server']['openswoole'];
    expect(array_key_exists('enableCoroutine', $openswoole))->toBeFalse()
      ->and(array_key_exists('hookFlags', $openswoole))->toBeFalse();
    expect($config['cli']['schematics']['paths'])->toBe(['schematics']);
    expect($config['cli']['schematics']['discoverPackages'])->toBeTrue();
    expect($config['cli']['schematics']['allowOverrides'])->toBeFalse();
    expect($config['apiDocs']['enabled'])->toBeTrue();
    expect($config['apiDocs']['exportOnServe'])->toBeFalse();
    expect($config['apiDocs']['exportPath'])->toBe('generated/openapi.json');
    expect($config['webComponents']['enabled'])->toBeTrue();
    expect($config['webComponents']['prefix'])->toBe('app');
    expect($config['webComponents']['bundleUrl'])->toBeNull();
    expect($config['webComponents']['bundlePath'])->toBeNull();
    expect($config['webComponents']['output'])->toBe('public/js/assegai-components.min.js');
    expect($config['webComponents']['buildOnDumpAutoload'])->toBeFalse();
    expect($config['webComponents']['hotReload']['enabled'])->toBeTrue();
    expect($config['webComponents']['hotReload'])->not->toHaveKey('path');
    expect($config['webComponents']['hotReload']['pollInterval'])->toBe(1000);
    expect($config['webComponents']['hotReload']['ttl'])->toBe(43200);
  });

  it('pins the recommended core dependency for new projects', function () {
    $composer = ProjectTemplateDefaults::loadComposerConfig();

    expect($composer['require'][PACKAGE_NAME_CORE])->toBe('^0.11.5');
    $template = json_decode(file_get_contents(__DIR__ . '/../../templates/composer.json') ?: '', true);
    expect($template['require'])->not->toHaveKey(PACKAGE_NAME_CORE);
    expect($composer['require']['php'])->toBe('^' . MIN_PHP_VERSION);
    expect($composer['require']['vlucas/phpdotenv'])->toBe('^5.8.1');
    expect($composer['autoload']['psr-4'])->toBe([]);
  });

  it('includes framework-owned session defaults for new projects', function () {
    $config = require __DIR__ . '/../../templates/config/auth.php';

    expect($config['session'])->toBe([
      'name' => 'assegai_session',
      'cookieLifetime' => 0,
      'cookiePath' => '/',
      'cookieDomain' => '',
      'cookieSecure' => null,
      'cookieHttpOnly' => true,
      'cookieSameSite' => 'Lax',
    ])->and($config['authentication']['loginRedirect'])->toBe([
      'url' => '/auth/login',
      'statusCode' => 302,
      'preserveTarget' => true,
      'targetSessionKey' => 'auth.intended_url',
      'excludedPaths' => [],
    ]);
  });

  it('uses the coordinated inventory minimums for Core and companion packages', function () {
    expect(recommended_framework_release_line())->toBe('~0.11.5');
    expect(RECOMMENDED_FRAMEWORK_RELEASE_LINE)->toBe('~0.11.5');
    expect(RECOMMENDED_ORM_VERSION_CONSTRAINT)->toBe('~0.11.5');
    expect(RECOMMENDED_EVENTS_VERSION_CONSTRAINT)->toBe('~0.11.0');
  });

  it('derives framework release lines from semantic CLI versions', function () {
    expect(recommended_framework_release_line_for_version('0.8.2'))->toBe('^0.8.0');
    expect(recommended_framework_release_line_for_version('v0.9.4'))->toBe('^0.9.0');
    expect(recommended_framework_release_line_for_version('0.10.x-dev'))->toBe('^0.10.0');
    expect(recommended_framework_release_line_for_version('1.1.3'))->toBe('^1.1.0');
    expect(recommended_framework_release_line_for_version('unknown'))->toBe(RECOMMENDED_FRAMEWORK_RELEASE_LINE_FALLBACK);
  });
});
