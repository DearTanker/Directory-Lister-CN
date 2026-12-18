<?php

declare(strict_types=1);

use DirectoryLister\DirectoryLister;
require __DIR__ . '/resources/DirectoryLister.php';
require __DIR__ . '/resources/LocalStorage.php';
require __DIR__ . '/resources/R2Storage.php';

try {
    $lister = DirectoryLister::fromEnvironment(dirname(__DIR__));
} catch (InvalidArgumentException $exception) {
    error_log('Directory Lister configuration: ' . $exception->getMessage());
    http_response_code(500);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('站点配置有误，请联系管理员。');
}

$lister->serve($_SERVER, $_GET);
