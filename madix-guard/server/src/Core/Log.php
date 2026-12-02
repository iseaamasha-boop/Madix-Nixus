<?php
declare(strict_types=1);

namespace Guard\Core;

final class Log
{
    private const MAX_BYTES = 2_000_000;

    public function __construct(private string $file)
    {
    }

    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    private function write(string $level, string $message, array $context): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }
        if (is_file($this->file) && (int) @filesize($this->file) > self::MAX_BYTES) {
            @rename($this->file, $this->file . '.1');
        }
        $line = gmdate('Y-m-d\TH:i:s\Z') . ' ' . $level . ' ' . $message;
        if ($context) {
            $line .= ' ' . json_out($context);
        }
        @file_put_contents($this->file, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
