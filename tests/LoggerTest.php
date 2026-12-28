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

    /** @var list<string> */
    private array $cleanupPaths = [];

    public function run(): bool
    {
        $this->testDisabledDoesNotWrite();
        $this->testCustomLogFile();
        $this->testDefaultPathUsesDocumentRootUpload();
        $this->testTempDirFallbackWhenDocumentRootEmpty();
        $this->testHtaccessCreatedOnFirstWrite();
        $this->testHtaccessNotOverwritten();

        $this->cleanup();

        echo sprintf("LoggerTest: %d passed, %d failed\n", $this->passed, $this->failed);
        foreach ($this->errors as $error) {
            echo "  FAIL: {$error}\n";
        }

        return $this->failed === 0;
    }

    private function testDisabledDoesNotWrite(): void
    {
        $logFile = $this->tempFile('disabled');
        $config = $this->makeConfig();
        $logger = new Logger($config, $logFile);

        $config->setLoggingEnabled(false);
        $logger->info('should not appear');
        $this->assertFalse(is_file($logFile), 'no file when logging disabled');
    }

    private function testCustomLogFile(): void
    {
        $logFile = $this->tempFile('custom');
        $config = $this->makeConfig();
        $logger = new Logger($config, $logFile);

        $config->setLoggingEnabled(true);
        $logger->info('hello', ['orderId' => 42]);
        $this->assertTrue(is_file($logFile), 'custom file created when logging enabled');

        $contents = (string)file_get_contents($logFile);
        $this->assertTrue(str_contains($contents, 'INFO: hello'), 'contains message');
        $this->assertTrue(str_contains($contents, '"orderId":42'), 'contains context');
        $this->assertSame($logFile, $logger->getLogFile(), 'getLogFile returns custom path');
        $this->assertSame(dirname($logFile), $logger->getLogDirectory(), 'getLogDirectory matches custom dirname');
    }

    private function testDefaultPathUsesDocumentRootUpload(): void
    {
        $docRoot = $this->tempDir('docroot');
        $prev = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = $docRoot;

        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-12-28 15:00:00');
        $config = $this->makeConfig();
        $config->setLoggingEnabled(true);
        $logger = new Logger($config, null, $clock);

        $expectedDir = $docRoot . '/upload/bx.orderdealsync';
        $expectedFile = $expectedDir . '/bx.orderdealsync-2026-12-28.log';

        $this->assertSame($expectedDir, $logger->getLogDirectory(), 'default dir under DOCUMENT_ROOT/upload/bx.orderdealsync');
        $this->assertSame($expectedFile, $logger->getLogFile(), 'default file uses daily timestamp');

        $logger->info('docroot write');
        $this->assertTrue(is_file($expectedFile), 'default path file created under upload/bx.orderdealsync');
        $this->assertTrue(
            is_file($expectedDir . '/.htaccess'),
            'htaccess created alongside default log'
        );

        $this->restoreDocumentRoot($prev);
    }

    private function testTempDirFallbackWhenDocumentRootEmpty(): void
    {
        $prev = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = '';

        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-01-15 10:00:00');
        $config = $this->makeConfig();
        $config->setLoggingEnabled(true);
        $logger = new Logger($config, null, $clock);

        $expectedDir = rtrim(sys_get_temp_dir(), '/\\') . '/bx.orderdealsync';
        $expectedFile = $expectedDir . '/bx.orderdealsync-2026-01-15.log';

        $this->assertSame($expectedDir, $logger->getLogDirectory(), 'fallback dir is sys_temp/bx.orderdealsync');
        $this->assertSame($expectedFile, $logger->getLogFile(), 'fallback file uses daily timestamp');

        $logger->info('temp fallback');
        $this->assertTrue(is_file($expectedFile), 'fallback log file created');
        $this->cleanupPaths[] = $expectedFile;
        $this->cleanupPaths[] = $expectedDir . '/.htaccess';

        $this->restoreDocumentRoot($prev);
    }

    private function testHtaccessCreatedOnFirstWrite(): void
    {
        $dir = $this->tempDir('htaccess-create');
        $logFile = $dir . '/test.log';
        $htaccess = $dir . '/.htaccess';

        $config = $this->makeConfig();
        $config->setLoggingEnabled(true);
        $logger = new Logger($config, $logFile);
        $logger->info('create htaccess');

        $this->assertTrue(is_file($htaccess), 'htaccess created on first write');
        $contents = (string)file_get_contents($htaccess);
        $this->assertTrue(str_contains($contents, 'Require all denied'), 'htaccess has Apache 2.4 deny');
        $this->assertTrue(str_contains($contents, 'Deny from all'), 'htaccess has Apache 2.2 deny');
        $this->assertTrue(str_contains($contents, 'mod_authz_core'), 'htaccess has mod_authz_core guards');
    }

    private function testHtaccessNotOverwritten(): void
    {
        $dir = $this->tempDir('htaccess-keep');
        $logFile = $dir . '/test.log';
        $htaccess = $dir . '/.htaccess';
        $custom = "# custom deny\nDeny from all\n";
        file_put_contents($htaccess, $custom);

        $config = $this->makeConfig();
        $config->setLoggingEnabled(true);
        $logger = new Logger($config, $logFile);
        $logger->info('keep custom htaccess');

        $this->assertSame($custom, (string)file_get_contents($htaccess), 'existing htaccess is not overwritten');
    }

    private function makeConfig(): Config
    {
        $this->store = [];

        return new Config(
            reader: function (string $moduleId, string $name, string $default = '') {
                return $this->store[$moduleId . '|' . $name] ?? $default;
            },
            writer: function (string $moduleId, string $name, string $value): void {
                $this->store[$moduleId . '|' . $name] = $value;
            }
        );
    }

    private function tempFile(string $suffix): string
    {
        $dir = $this->tempDir('file-' . $suffix);
        $path = $dir . '/bx.orderdealsync.test.' . $suffix . '.log';
        @unlink($path);

        return $path;
    }

    private function tempDir(string $suffix): string
    {
        $path = sys_get_temp_dir() . '/bx.orderdealsync.test.' . getmypid() . '.' . $suffix;
        if (is_dir($path)) {
            $this->removeTree($path);
        }
        mkdir($path, 0775, true);
        $this->cleanupPaths[] = $path;

        return $path;
    }

    private function restoreDocumentRoot(mixed $prev): void
    {
        if ($prev === null) {
            unset($_SERVER['DOCUMENT_ROOT']);
        } else {
            $_SERVER['DOCUMENT_ROOT'] = $prev;
        }
    }

    private function cleanup(): void
    {
        foreach (array_reverse($this->cleanupPaths) as $path) {
            if (is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeTree($path);
            }
        }
        $this->cleanupPaths = [];
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $dir . '/' . $item;
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($dir);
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
        $this->assertTrue($expected === $actual, $msg . ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')');
    }
}
