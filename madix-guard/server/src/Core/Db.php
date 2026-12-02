<?php
declare(strict_types=1);

namespace Guard\Core;

use PDO;
use PDOStatement;

final class Db
{
    private ?PDO $pdo = null;
    private int $depth = 0;

    /** @param array<string, mixed> $cfg host, port, name, user, pass, socket */
    public function __construct(private array $cfg)
    {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $socket = (string) ($this->cfg['socket'] ?? '');
            $dsn = $socket !== ''
                ? sprintf('mysql:unix_socket=%s;dbname=%s;charset=utf8mb4', $socket, $this->cfg['name'] ?? '')
                : sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $this->cfg['host'] ?? '127.0.0.1', (int) ($this->cfg['port'] ?? 3306), $this->cfg['name'] ?? '');
            $this->pdo = new PDO($dsn, (string) ($this->cfg['user'] ?? ''), (string) ($this->cfg['pass'] ?? ''), [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $this->pdo->exec("SET time_zone = '+00:00'");
        }
        return $this->pdo;
    }

    /** @param array<int|string, mixed> $params */
    public function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->pdo()->prepare($sql);
        foreach ($params as $k => $v) {
            $name = is_int($k) ? $k + 1 : (str_starts_with($k, ':') ? $k : ':' . $k);
            $type = match (true) {
                is_int($v) => PDO::PARAM_INT,
                is_bool($v) => PDO::PARAM_INT,
                $v === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $st->bindValue($name, is_bool($v) ? (int) $v : $v, $type);
        }
        $st->execute();
        return $st;
    }

    /** @return list<array<string, mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    /** @return array<string, mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    public function value(string $sql, array $params = []): mixed
    {
        $v = $this->run($sql, $params)->fetchColumn();
        return $v === false ? null : $v;
    }

    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** @param array<string, mixed> $data */
    public function insert(string $table, array $data, bool $ignore = false): int
    {
        $cols = array_keys($data);
        $sql = sprintf(
            'INSERT %sINTO %s (%s) VALUES (%s)',
            $ignore ? 'IGNORE ' : '',
            $table,
            implode(', ', $cols),
            implode(', ', array_map(static fn ($c) => ':' . $c, $cols))
        );
        $st = $this->run($sql, $data);
        if ($ignore && $st->rowCount() === 0) {
            return 0;
        }
        return (int) $this->pdo()->lastInsertId();
    }

    /**
     * INSERT IGNORE for tables without an auto-increment key.
     * @param array<string, mixed> $data
     * @return bool true when a new row was written
     */
    public function insertIgnore(string $table, array $data): bool
    {
        $cols = array_keys($data);
        $sql = sprintf('INSERT IGNORE INTO %s (%s) VALUES (%s)', $table, implode(', ', $cols), implode(', ', array_map(static fn ($c) => ':' . $c, $cols)));
        return $this->run($sql, $data)->rowCount() > 0;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $whereParams named parameters used by $where (must not clash with column names)
     */
    public function update(string $table, array $data, string $where, array $whereParams = []): int
    {
        $set = [];
        $params = [];
        foreach ($data as $col => $v) {
            $set[] = "$col = :set_$col";
            $params["set_$col"] = $v;
        }
        return $this->exec(sprintf('UPDATE %s SET %s WHERE %s', $table, implode(', ', $set), $where), $params + $whereParams);
    }

    /**
     * Runs $fn inside a transaction (nested calls join the outer one).
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function tx(callable $fn): mixed
    {
        $pdo = $this->pdo();
        if ($this->depth > 0) {
            return $fn();
        }
        $pdo->beginTransaction();
        $this->depth++;
        try {
            $result = $fn();
            $this->depth--;
            $pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->depth--;
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Runs every statement of a .sql file (statements end with ";" at the end of a line). */
    public function runFile(string $file): void
    {
        $sql = (string) file_get_contents($file);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? $sql;
        foreach (preg_split('/;\s*$/m', $sql) ?: [] as $stmt) {
            $stmt = trim($stmt);
            if ($stmt !== '') {
                $this->pdo()->exec($stmt);
            }
        }
    }
}
