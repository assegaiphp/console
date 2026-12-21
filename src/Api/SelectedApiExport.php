<?php

declare(strict_types=1);

namespace Assegai\Console\Api;

use JsonException;
use RuntimeException;

/** A verified engine response; selection files and application code remain engine-owned. */
final readonly class SelectedApiExport
{
  public const int MAX_CONTENT_BYTES = 8388608;
  public const int MAX_ENVELOPE_BYTES = 25165824;

  private function __construct(
    public ApiFormat $format,
    public string $selectionIdentity,
    public string $readinessIdentity,
    public string $artifactSha256,
    public string $contents,
  ) {}

  public static function parseJson(string $json, ApiFormat $format): self
  {
    return static::fromJson($json, $format);
  }

  /** @deprecated Use parseJson(). Scheduled for removal in 0.13.0. */
  public static function fromJson(string $json, ApiFormat $format): self
  {
    if (strlen($json) > self::MAX_ENVELOPE_BYTES) {
      throw new RuntimeException('The selected API export response exceeds 24 MiB.');
    }
    try {
      $document = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException $error) {
      throw new RuntimeException('The compiler returned invalid selected API export JSON.', previous: $error);
    }
    $keys = ['formatVersion', 'kind', 'framework', 'selectionIdentity', 'readinessIdentity', 'artifactSha256', 'exportFormat', 'contents'];
    if (!is_array($document) || count($document) !== count($keys) || array_diff(array_keys($document), $keys)
      || ($document['formatVersion'] ?? null) !== 1 || ($document['kind'] ?? null) !== 'selected-api-export'
      || ($document['framework'] ?? null) !== 'assegai' || ($document['exportFormat'] ?? null) !== $format->value
      || !is_string($document['contents'] ?? null) || $document['contents'] === ''
      || strlen($document['contents']) > self::MAX_CONTENT_BYTES) {
      throw new RuntimeException('The compiler did not return the requested bounded selected API export.');
    }
    foreach (['selectionIdentity', 'readinessIdentity', 'artifactSha256'] as $key) {
      if (!is_string($document[$key] ?? null) || preg_match('/\Asha256:[a-f0-9]{64}\z/', $document[$key]) !== 1) {
        throw new RuntimeException('The selected API export requires exact selection, readiness and artifact identities.');
      }
    }
    if ($format === ApiFormat::OpenApi && !hash_equals($document['artifactSha256'], 'sha256:' . hash('sha256', $document['contents']))) {
      throw new RuntimeException('The selected OpenAPI bytes do not match the verified artifact.');
    }
    return new self($format, $document['selectionIdentity'], $document['readinessIdentity'], $document['artifactSha256'], $document['contents']);
  }
}
