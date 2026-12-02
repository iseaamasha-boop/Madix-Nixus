<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Key/value settings stored as JSON; secrets are encrypted with the application key. */
final class Settings
{
    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(private App $app)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->load();
        return array_key_exists($key, $this->cache) ? $this->cache[$key] : $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->load();
        $this->app->db->exec(
            'INSERT INTO settings (k, v) VALUES (:k, :v) ON DUPLICATE KEY UPDATE v = VALUES(v)',
            ['k' => $key, 'v' => json_out($value)]
        );
        $this->cache[$key] = $value;
    }

    public function forget(string $key): void
    {
        $this->load();
        $this->app->db->exec('DELETE FROM settings WHERE k = ?', [$key]);
        unset($this->cache[$key]);
    }

    public function secret(string $key): ?string
    {
        $sealed = $this->get($key);
        if (!is_string($sealed) || $sealed === '') {
            return null;
        }
        try {
            return $this->app->crypto->decrypt($sealed);
        } catch (\Throwable) {
            return null;
        }
    }

    public function setSecret(string $key, ?string $value): void
    {
        if ($value === null || $value === '') {
            $this->forget($key);
            return;
        }
        $this->set($key, $this->app->crypto->encrypt($value));
    }

    public function reload(): void
    {
        $this->cache = null;
    }

    private function load(): void
    {
        if ($this->cache !== null) {
            return;
        }
        $this->cache = [];
        foreach ($this->app->db->all('SELECT k, v FROM settings') as $row) {
            $this->cache[(string) $row['k']] = $row['v'] === null ? null : json_decode((string) $row['v'], true);
        }
    }
}
