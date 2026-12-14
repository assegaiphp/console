<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
  $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
  $publicDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'public';
  if ($documentRoot === '' || realpath($documentRoot) !== $publicDirectory) {
    http_response_code(500);
    exit('Start the development server with public/ as its document root.');
  }
}

require __DIR__ . '/bootstrap.php';
