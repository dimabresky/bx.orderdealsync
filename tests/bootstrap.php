<?php

declare(strict_types=1);

/**
 * Minimal PSR-4-like autoload for Bx\OrderDealSync without Bitrix runtime.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Bx\\OrderDealSync\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . '/lib/' . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});
