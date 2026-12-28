<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Lightweight file logger. Writes timestamped entries only when logging is enabled.
 *
 * Default directory: `<DOCUMENT_ROOT>/upload/bx.orderdealsync/`
 * (falls back to `<sys_temp_dir>/bx.orderdealsync/` when DOCUMENT_ROOT is unavailable).
 * Default filename: `bx.orderdealsync-YYYY-MM-DD.log` (resolved on each write / getLogFile).
 * Ensures a deny-all `.htaccess` exists in the log directory (created once, never overwritten).
 */
final class Logger
{
    private const HTACCESS_CONTENT = <<<'HTACCESS'
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>
<IfModule !mod_authz_core.c>
    Order allow,deny
    Deny from all
</IfModule>
HTACCESS;

    private Config $config;
    private ?string $customLogFile;
    private string $logDirectory;

    /** @var callable(): \DateTimeInterface */
    private $clock;

    /**
     * @param callable(): \DateTimeInterface|null $clock Injectable clock for deterministic filenames in tests.
     */
    public function __construct(?Config $config = null, ?string $logFile = null, ?callable $clock = null)
    {
        $this->config = $config ?? new Config();
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
        $this->customLogFile = $logFile;
        $this->logDirectory = $logFile !== null
            ? dirname($logFile)
            : $this->defaultLogDirectory();
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    public function debug(string $message, array $context = []): void
    {
        $this->write('DEBUG', $message, $context);
    }

    /**
     * Absolute path to the current log file (useful for admin UI and tests).
     * For the default daily path, the date is resolved from the clock at call time.
     */
    public function getLogFile(): string
    {
        return $this->customLogFile ?? $this->defaultLogPath();
    }

    /**
     * Absolute path to the log directory.
     */
    public function getLogDirectory(): string
    {
        return $this->logDirectory;
    }

    private function write(string $level, string $message, array $context): void
    {
        if (!$this->config->isLoggingEnabled()) {
            return;
        }

        $logFile = $this->getLogFile();
        $dir = dirname($logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $this->ensureHtaccess($dir);

        $now = ($this->clock)();
        $timestamp = $now->format('Y-m-d H:i:s');
        $line = sprintf('[%s] %s: %s', $timestamp, $level, $message);

        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $line .= ' ' . $encoded;
            }
        }

        $line .= PHP_EOL;

        @file_put_contents($logFile, $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Create deny-all `.htaccess` once; never overwrite an existing file.
     */
    private function ensureHtaccess(string $dir): void
    {
        if ($dir === '' || !is_dir($dir)) {
            return;
        }

        $htaccess = rtrim($dir, '/\\') . '/.htaccess';
        if (is_file($htaccess)) {
            return;
        }

        $fh = @fopen($htaccess, 'x');
        if ($fh === false) {
            return;
        }

        @fwrite($fh, self::HTACCESS_CONTENT . "\n");
        @fclose($fh);
    }

    private function defaultLogPath(): string
    {
        $date = ($this->clock)();
        $filename = 'bx.orderdealsync-' . $date->format('Y-m-d') . '.log';

        return rtrim($this->logDirectory, '/\\') . '/' . $filename;
    }

    private function defaultLogDirectory(): string
    {
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if (is_string($docRoot) && $docRoot !== '' && is_dir($docRoot)) {
            return rtrim($docRoot, '/\\') . '/upload/bx.orderdealsync';
        }

        return rtrim(sys_get_temp_dir(), '/\\') . '/bx.orderdealsync';
    }
}
