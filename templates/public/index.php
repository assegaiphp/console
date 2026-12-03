<?php

declare(strict_types=1);

if (PHP_SAPI === 'cli-server') {
  $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
  if ($documentRoot === '' || realpath($documentRoot) !== __DIR__) {
    http_response_code(500);
    exit('Start the development server with public/ as its document root.');
  }
}

require dirname(__DIR__) . '/bootstrap.php';
