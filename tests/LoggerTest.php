<?php

declare(strict_types=1);

use Bx\OrderDealSync\Config;
use Bx\OrderDealSync\Logger;

final class LoggerTest
{
    private int $passed = 0;
    private int $failed = 0;

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, string> */
    private array $store = [];

    public function run(): bool
    {
        $logFile = sys_get_temp_dir() . '/bx.orderdealsync.test.' . getmypid() . '.log';
        @unlink($logFile);

        $config = new Config(
            reader: function (string $moduleId, string $name, string $default = '') {
                return $this->store[$moduleId . '|' . $name] ?? $default;
            },
            writer: function (string $moduleId, string $name, string $value): void {
                $this->store[$moduleId . '|' . $name] = $value;
            }
        );

        $logger = new Logger($config, $logFile);

        $config->setLoggingEnabled(false);
        $logger->info('should not appear');
        $this->assertFalse(is_file($logFile), 'no file when logging disabled');

        $config->setLoggingEnabled(true);
        $logger->info('hello', ['orderId' => 42]);
        $this->assertTrue(is_file($logFile), 'file created when logging enabled');

        $contents = (string)file_get_contents($logFile);
        $this->assertTrue(str_contains($contents, 'INFO: hello'), 'contains message');
        $this->assertTrue(str_contains($contents, '"orderId":42'), 'contains context');

        @unlink($logFile);

        echo sprintf("LoggerTest: %d passed, %d failed\n", $this->passed, $this->failed);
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
}
