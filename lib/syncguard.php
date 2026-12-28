<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Recursion protection for bidirectional sync.
 *
 * While a sync write is in progress, nested event handlers must no-op
 * to avoid order→deal→order (and reverse) infinite loops.
 *
 * Full sync logic that uses this guard lands in a later PR; the class is
 * provided here so handlers and services share one re-entrancy contract.
 */
final class SyncGuard
{
    private static int $depth = 0;

    /**
     * Whether a sync operation is currently running.
     */
    public static function isActive(): bool
    {
        return self::$depth > 0;
    }

    /**
     * Enter a guarded sync section. Always pair with {@see leave()}.
     */
    public static function enter(): void
    {
        self::$depth++;
    }

    /**
     * Leave a guarded sync section.
     */
    public static function leave(): void
    {
        if (self::$depth > 0) {
            self::$depth--;
        }
    }

    /**
     * Run $callback inside a guarded section; depth is restored even on throw.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::enter();
        try {
            return $callback();
        } finally {
            self::leave();
        }
    }

    /**
     * Reset depth (for unit tests only).
     */
    public static function reset(): void
    {
        self::$depth = 0;
    }
}
