<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Panel accounts: password login with throttling and optional TOTP two-step check. */
final class Auth
{
    public function __construct(private App $app)
    {
    }

    public static function validatePassword(string $password): ?string
    {
        if (mb_strlen($password) < 10) {
            return 'كلمة المرور 10 أحرف على الأقل.';
        }
        if (mb_strlen($password) > 200) {
            return 'كلمة المرور طويلة جداً.';
        }
        return null;
    }

    public function createUser(string $username, string $password): int
    {
        $username = trim($username);
        if (!preg_match('/^[A-Za-z0-9_.\-]{3,64}$/', $username)) {
            throw new \InvalidArgumentException('اسم المستخدم من 3 إلى 64 حرفاً إنجليزياً أو رقماً.');
        }
        if (($err = self::validatePassword($password)) !== null) {
            throw new \InvalidArgumentException($err);
        }
        if ($this->app->db->value('SELECT 1 FROM users WHERE username = ?', [$username])) {
            throw new \InvalidArgumentException('اسم المستخدم موجود.');
        }
        $now = $this->app->clock->now();
        return $this->app->db->insert('users', [
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'created_at' => $now,
            'password_changed_at' => $now,
        ]);
    }

    public function setPassword(int $userId, string $password): void
    {
        if (($err = self::validatePassword($password)) !== null) {
            throw new \InvalidArgumentException($err);
        }
        $this->app->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT), 'password_changed_at' => $this->app->clock->now()], 'id = :id', ['id' => $userId]);
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->app->db->one('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed>|null */
    public function findByName(string $username): ?array
    {
        return $this->app->db->one('SELECT * FROM users WHERE username = ?', [trim($username)]);
    }

    public function count(): int
    {
        return (int) $this->app->db->value('SELECT COUNT(*) FROM users');
    }

    /**
     * Checks a username and password. Throws when the login is throttled.
     * @return array<string, mixed>|null
     */
    public function attempt(string $username, string $password, string $ip): ?array
    {
        $rl = $this->app->rateLimit();
        $ipKey = 'login:ip:' . $ip;
        $userKey = 'login:user:' . strtolower(trim($username));
        if ($rl->blocked($ipKey, 10, 900) || $rl->blocked($userKey, 10, 900)) {
            throw new \RuntimeException('محاولات دخول كثيرة. انتظر 15 دقيقة ثم حاول مجدداً.');
        }
        $user = $this->findByName($username);
        $hash = $user['password_hash'] ?? '$2y$10$abcdefghijklmnopqrstuuJ1c3Y1Zl0z5bS2Vv8ZKpQ9Gd8m7sX2W';
        $ok = password_verify($password, (string) $hash) && $user !== null;
        if (!$ok) {
            $rl->hit($ipKey, 10, 900);
            $rl->hit($userKey, 10, 900);
            $this->app->audit()->log($username !== '' ? mb_substr($username, 0, 64) : '?', 'login.failed', null, [], $ip);
            return null;
        }
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->app->db->update('users', ['password_hash' => password_hash($password, PASSWORD_DEFAULT)], 'id = :id', ['id' => (int) $user['id']]);
        }
        $rl->clear($userKey);
        return $user;
    }

    public function recordLogin(array $user, string $ip): void
    {
        $this->app->db->update('users', ['last_login_at' => $this->app->clock->now()], 'id = :id', ['id' => (int) $user['id']]);
        $this->app->audit()->log((string) $user['username'], 'login.ok', null, [], $ip);
    }

    public function totpSecret(array $user): ?string
    {
        if (empty($user['totp_secret'])) {
            return null;
        }
        try {
            return $this->app->crypto->decrypt((string) $user['totp_secret']);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Checks a TOTP code for a user with replay protection and throttling. */
    public function verifyTotp(array $user, string $code, string $ip): bool
    {
        $rl = $this->app->rateLimit();
        $key = 'totp:' . $user['id'];
        if ($rl->blocked($key, 6, 900)) {
            throw new \RuntimeException('محاولات كثيرة. انتظر 15 دقيقة.');
        }
        $secret = $this->totpSecret($user);
        $step = $secret === null ? null : Totp::verify($secret, $code, $this->app->clock->now(), $user['totp_last_step'] !== null ? (int) $user['totp_last_step'] : null);
        if ($step === null) {
            $rl->hit($key, 6, 900);
            $this->app->audit()->log((string) $user['username'], 'login.totp_failed', null, [], $ip);
            return false;
        }
        $rl->clear($key);
        $this->app->db->update('users', ['totp_last_step' => $step], 'id = :id', ['id' => (int) $user['id']]);
        return true;
    }

    public function enableTotp(array $user, string $secret, string $code): bool
    {
        $step = Totp::verify($secret, $code, $this->app->clock->now());
        if ($step === null) {
            return false;
        }
        $this->app->db->update('users', [
            'totp_secret' => $this->app->crypto->encrypt($secret),
            'totp_enabled' => 1,
            'totp_last_step' => $step,
        ], 'id = :id', ['id' => (int) $user['id']]);
        return true;
    }

    public function disableTotp(int $userId): void
    {
        $this->app->db->update('users', ['totp_secret' => null, 'totp_enabled' => 0, 'totp_last_step' => null], 'id = :id', ['id' => $userId]);
    }
}
