<?php

use Assegai\Console\Api\ApiFormat;
use Assegai\Console\Api\SelectedApiExport;

/** @param array<string, mixed> $overrides */
function selectedApiResponse(array $overrides = []): string
{
  $contents = '{"openapi":"3.1.0","info":{"title":"Selected"},"paths":{}}' . PHP_EOL;
  return json_encode(array_replace([
    'formatVersion' => 1, 'kind' => 'selected-api-export', 'framework' => 'assegai',
    'selectionIdentity' => 'sha256:' . str_repeat('a', 64), 'readinessIdentity' => 'sha256:' . str_repeat('b', 64),
    'artifactSha256' => 'sha256:' . hash('sha256', $contents), 'exportFormat' => 'openapi', 'contents' => $contents,
  ], $overrides), JSON_THROW_ON_ERROR);
}

it('accepts exact selected OpenAPI bytes and retains their engine identities', function () {
  $export = SelectedApiExport::parseJson(selectedApiResponse(), ApiFormat::OpenApi);
  expect($export->format)->toBe(ApiFormat::OpenApi)->and($export->selectionIdentity)->toBe('sha256:' . str_repeat('a', 64))
    ->and($export->artifactSha256)->toBe('sha256:' . hash('sha256', $export->contents));
});

it('rejects invalid or mismatched selected export responses', function (array $overrides) {
  expect(fn() => SelectedApiExport::parseJson(selectedApiResponse($overrides), ApiFormat::OpenApi))->toThrow(RuntimeException::class);
})->with([
  [['formatVersion' => 2]], [['kind' => 'prepared-api-export']], [['framework' => 'laravel']],
  [['selectionIdentity' => 'unverified']], [['readinessIdentity' => 'sha256:' . str_repeat('x', 64)]],
  [['exportFormat' => 'typescript']], [['contents' => 'tampered']], [['contents' => '']],
  [['artifactSha256' => 'sha256:' . str_repeat('c', 64)]], [['extra' => true]],
]);

it('rejects malformed JSON and oversized result contents', function () {
  expect(fn() => SelectedApiExport::parseJson('{broken', ApiFormat::OpenApi))->toThrow(RuntimeException::class, 'invalid')
    ->and(fn() => SelectedApiExport::parseJson(selectedApiResponse(['contents' => str_repeat('x', SelectedApiExport::MAX_CONTENT_BYTES + 1)]), ApiFormat::OpenApi))
    ->toThrow(RuntimeException::class, 'bounded');
});

it('reads a derived result while keeping the original selected artifact pin', function () {
  $export = SelectedApiExport::parseJson(selectedApiResponse(['exportFormat' => 'typescript', 'contents' => 'export const selected = true;']), ApiFormat::TypeScript);
  expect($export->contents)->toBe('export const selected = true;')->and($export->artifactSha256)->toStartWith('sha256:');
});
