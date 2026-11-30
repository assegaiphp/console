<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
  $publicDirectory = __DIR__ . DIRECTORY_SEPARATOR . 'public';
  if (!is_dir($publicDirectory) || realpath($publicDirectory) !== $publicDirectory
    || realpath($_SERVER['DOCUMENT_ROOT'] ?? '') !== $publicDirectory) {
    http_response_code(500);
    exit('Start the development server with public/ as its document root.');
  }
}

require __DIR__ . '/bootstrap.php';
