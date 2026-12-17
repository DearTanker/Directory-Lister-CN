<?php

declare(strict_types=1);

use DirectoryLister\DirectoryLister;
require __DIR__ . '/resources/DirectoryLister.php';
require __DIR__ . '/resources/R2Storage.php';

try {
    $lister = DirectoryLister::fromEnvironment(dirname(__DIR__));
} catch (InvalidArgumentException $exception) {
    error_log('Directory Lister configuration: ' . $exception->getMessage());
    http_response_code(500);
    exit('Site configuration is invalid.');
}

$lister->serve($_SERVER, $_GET);
