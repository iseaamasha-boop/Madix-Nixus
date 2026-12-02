<?php
declare(strict_types=1);

namespace Guard\Core;

/** Panel session: secure cookie, idle and absolute timeouts, CSRF token, flash messages. */
final class Session
{
    public const IDLE_SECONDS = 8 * 3600;
    public const MAX_SECONDS = 14 * 86400;

    private bool $started = false;

    public function __construct(private string $savePath, private Clock $clock)
    {
    }

    public function start(Request $request): void
    {
        if ($this->started) {
            return;
        }
        if (!is_dir($this->savePath)) {
            @mkdir($this->savePath, 0700, true);
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.gc_maxlifetime', (string) self::MAX_SECONDS);
        session_save_path($this->savePath);
        session_name('mg_session');
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $request->https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
        $this->started = true;

        $now = $this->clock->now();
        if (isset($_SESSION['uid'])) {
            $idle = $now - (int) ($_SESSION['seen'] ?? 0);
            $age = $now - (int) ($_SESSION['born'] ?? 0);
            if ($idle > self::IDLE_SECONDS || $age > self::MAX_SECONDS) {
                $_SESSION = [];
                session_regenerate_id(true);
                $_SESSION['expired'] = 1;
            }
        }
        $_SESSION['seen'] = $now;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    public function userId(): ?int
    {
        return isset($_SESSION['uid']) ? (int) $_SESSION['uid'] : null;
    }

    public function login(int $userId): void
    {
        session_regenerate_id(true);
        $csrf = $_SESSION['csrf'] ?? null;
        $_SESSION = ['uid' => $userId, 'born' => $this->clock->now(), 'seen' => $this->clock->now()];
        if ($csrf) {
            $_SESSION['csrf'] = $csrf;
        }
    }

    public function logout(): void
    {
        $_SESSION = [];
        if ($this->started) {
            session_regenerate_id(true);
        }
    }

    public function csrf(): string
    {
        if (empty($_SESSION['csrf'])) {
            $_SESSION['csrf'] = Crypto::token(24);
        }
        return (string) $_SESSION['csrf'];
    }

    public function checkCsrf(?string $token): bool
    {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals((string) $_SESSION['csrf'], $token);
    }

    public function flash(string $type, string $message): void
    {
        $_SESSION['flash'][] = [$type, $message];
    }

    /** @return list<array{string, string}> */
    public function flashes(): array
    {
        $all = $_SESSION['flash'] ?? [];
        unset($_SESSION['flash']);
        return is_array($all) ? $all : [];
    }
}
