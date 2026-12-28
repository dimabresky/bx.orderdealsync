<?php

declare(strict_types=1);

use Bx\OrderDealSync\SyncGuard;

final class SyncGuardTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    public function run(): bool
    {
        SyncGuard::reset();

        $this->assertFalse(SyncGuard::isActive(), 'inactive by default');

        SyncGuard::enter();
        $this->assertTrue(SyncGuard::isActive(), 'active after enter');
        SyncGuard::leave();
        $this->assertFalse(SyncGuard::isActive(), 'inactive after leave');

        $value = SyncGuard::run(static function (): string {
            return SyncGuard::isActive() ? 'inside' : 'outside';
        });
        $this->assertSame('inside', $value, 'run sees active guard');
        $this->assertFalse(SyncGuard::isActive(), 'inactive after run');

        try {
            SyncGuard::run(static function (): void {
                throw new RuntimeException('boom');
            });
        } catch (RuntimeException) {
            // expected
        }
        $this->assertFalse(SyncGuard::isActive(), 'depth restored after exception');

        echo sprintf("SyncGuardTest: %d passed, %d failed\n", $this->passed, $this->failed);
        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function assertTrue(bool $cond, string $msg): void
    {
        if ($cond) {
            $this->passed++;
        } else {
            $this->failed++;
            $this->errors[] = $msg;
        }
    }

    private function assertFalse(bool $cond, string $msg): void
    {
        $this->assertTrue(!$cond, $msg);
    }

    private function assertSame(mixed $expected, mixed $actual, string $msg): void
    {
        if ($expected === $actual) {
            $this->passed++;
        } else {
            $this->failed++;
            $this->errors[] = $msg;
        }
    }
}
