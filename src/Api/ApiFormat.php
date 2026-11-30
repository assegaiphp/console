<?php

declare(strict_types=1);

namespace Assegai\Console\Api;

enum ApiFormat: string
{
  case OpenApi = 'openapi';
  case Postman = 'postman';
  case TypeScript = 'typescript';

  public function defaultOutput(): string
  {
    return match ($this) {
      self::OpenApi => 'generated/openapi.json',
      self::Postman => 'generated/assegai.postman.collection.json',
      self::TypeScript => 'generated/assegai-api-client.ts',
    };
  }
}
