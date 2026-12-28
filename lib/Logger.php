<?php

declare(strict_types=1);

namespace Bx\OrderDealSync;

/**
 * Lightweight file logger. Writes timestamped entries only when logging is enabled.
 */
final class Logger
{
    private Config $config;
    private string $logFile;

    public function __construct(?Config $config = null, ?string $logFile = null)
    {
        $this->config = $config ?? new Config();
        $this->logFile = $logFile ?? $this->defaultLogPath();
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
     * Absolute path to the current log file (useful for tests).
     */
    public function getLogFile(): string
    {
        return $this->logFile;
    }

    private function write(string $level, string $message, array $context): void
    {
        if (!$this->config->isLoggingEnabled()) {
            return;
        }

        $dir = dirname($this->logFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $timestamp = date('Y-m-d H:i:s');
        $line = sprintf('[%s] %s: %s', $timestamp, $level, $message);

        if ($context !== []) {
            $encoded = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false) {
                $line .= ' ' . $encoded;
            }
        }

        $line .= PHP_EOL;

        @file_put_contents($this->logFile, $line, FILE_APPEND | LOCK_EX);
    }

    private function defaultLogPath(): string
    {
        $docRoot = $_SERVER['DOCUMENT_ROOT'] ?? '';
        if ($docRoot !== '' && is_dir($docRoot)) {
            return rtrim($docRoot, '/') . '/local/logs/bx.orderdealsync.log';
        }

        return sys_get_temp_dir() . '/bx.orderdealsync.log';
    }
}
