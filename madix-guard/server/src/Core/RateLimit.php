<?php
declare(strict_types=1);

namespace Guard\Core;

/** Fixed-window counters kept in the database (works across PHP workers). */
final class RateLimit
{
    public function __construct(private Db $db, private Clock $clock)
    {
    }

    /** Counts one hit and returns false when the key is over $max hits in $window seconds. */
    public function hit(string $key, int $max, int $window): bool
    {
        $now = $this->clock->now();
        $this->db->exec(
            'INSERT INTO rate_limits (k, hits, window_start) VALUES (:k, 1, :now)
             ON DUPLICATE KEY UPDATE hits = IF(window_start + :w1 <= :now1, 1, hits + 1),
                                     window_start = IF(window_start + :w2 <= :now2, :now3, window_start)',
            ['k' => $key, 'now' => $now, 'w1' => $window, 'now1' => $now, 'w2' => $window, 'now2' => $now, 'now3' => $now]
        );
        return (int) $this->db->value('SELECT hits FROM rate_limits WHERE k = ?', [$key]) <= $max;
    }

    /** True when the key already used all of its hits (does not count a new one). */
    public function blocked(string $key, int $max, int $window): bool
    {
        $row = $this->db->one('SELECT hits, window_start FROM rate_limits WHERE k = ?', [$key]);
        return $row !== null && (int) $row['window_start'] + $window > $this->clock->now() && (int) $row['hits'] >= $max;
    }

    public function clear(string $key): void
    {
        $this->db->exec('DELETE FROM rate_limits WHERE k = ?', [$key]);
    }

    public function cleanup(int $olderThan = 86400): int
    {
        return $this->db->exec('DELETE FROM rate_limits WHERE window_start < ?', [$this->clock->now() - $olderThan]);
    }
}
