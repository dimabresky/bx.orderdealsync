<?php

declare(strict_types=1);

/**
 * Minimal autoload for Bx\OrderDealSync without Bitrix runtime.
 *
 * Resolves Bitrix-style lowercase paths (lib/orderstate.php, lib/event/handlers.php)
 * and keeps a PascalCase fallback.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Bx\\OrderDealSync\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = str_replace('\\', '/', substr($class, strlen($prefix)));
    $base = dirname(__DIR__) . '/lib/';
    $candidates = [
        $base . strtolower($relative) . '.php',
        $base . $relative . '.php',
    ];

    foreach ($candidates as $file) {
        if (is_file($file)) {
            require_once $file;

            return;
        }
    }
});
