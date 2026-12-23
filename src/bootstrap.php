<?php

declare(strict_types=1);

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'MarketplaceStock\\')) {
        require __DIR__ . '/' . substr($class, strlen('MarketplaceStock\\')) . '.php';
    }
});
