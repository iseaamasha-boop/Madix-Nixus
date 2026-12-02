<?php
declare(strict_types=1);

namespace Guard\Core;

/** Server time. Tests move it with set()/advance(). */
class Clock
{
    private ?float $fixed = null;

    public function now(): int
    {
        return (int) floor($this->fixed ?? microtime(true));
    }

    public function nowMs(): int
    {
        return (int) floor(($this->fixed ?? microtime(true)) * 1000);
    }

    public function set(?float $seconds): void
    {
        $this->fixed = $seconds;
    }

    public function advance(float $seconds): void
    {
        $this->fixed = ($this->fixed ?? microtime(true)) + $seconds;
    }

    public function sleep(int $seconds): void
    {
        if ($this->fixed !== null) {
            $this->fixed += $seconds;
            return;
        }
        sleep($seconds);
    }
}
