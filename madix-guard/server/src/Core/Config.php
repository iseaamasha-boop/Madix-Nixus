<?php
declare(strict_types=1);

namespace Guard\Core;

final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(private array $values)
    {
    }

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Configuration file is missing: ' . $file);
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new \RuntimeException('Configuration file must return an array: ' . $file);
        }
        return new self($values);
    }

    /** Reads a value by dotted key, e.g. "db.host". */
    public function get(string $key, mixed $default = null): mixed
    {
        $node = $this->values;
        foreach (explode('.', $key) as $part) {
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return $default;
            }
            $node = $node[$part];
        }
        return $node;
    }

    public function baseUrl(): string
    {
        return rtrim((string) $this->get('base_url', 'https://so.madix.org'), '/');
    }

    public function storage(): string
    {
        return rtrim((string) $this->get('storage', GUARD_ROOT . '/storage'), '/');
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->values;
    }
}
