<?php
declare(strict_types=1);

namespace Guard\Core;

final class Crypto
{
    /** Code alphabet without look-alike characters (no 0/O, 1/I/L). */
    public const CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
    public const PIN_ITERATIONS = 60000;

    private string $key;

    public function __construct(string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('The application key must be 32 bytes.');
        }
        $this->key = $key;
    }

    /** Accepts "base64:..." (as written by the installer) or a raw 32-byte string. */
    public static function keyFromConfig(string $value): string
    {
        if (str_starts_with($value, 'base64:')) {
            $raw = base64_decode(substr($value, 7), true);
            if ($raw === false) {
                throw new \InvalidArgumentException('The application key is not valid base64.');
            }
            return $raw;
        }
        return $value;
    }

    public static function newKey(): string
    {
        return 'base64:' . base64_encode(random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    /** Authenticated encryption for secrets kept in the database. */
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $sealed): string
    {
        if (!str_starts_with($sealed, 'v1:')) {
            throw new \RuntimeException('Unknown secret format.');
        }
        $raw = base64_decode(substr($sealed, 3), true);
        if ($raw === false || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new \RuntimeException('Damaged secret.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key
        );
        if ($plain === false) {
            throw new \RuntimeException('Secret cannot be opened with this key.');
        }
        return $plain;
    }

    public static function randomCode(int $length, string $alphabet = self::CODE_ALPHABET): string
    {
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }
        return $out;
    }

    /** URL-safe random token. */
    public static function token(int $bytes = 24): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    /** Normalizes a code typed by a person: upper case, digits ASCII, no spaces or dashes. */
    public static function normalizeCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[\s\-_]+/u', '', ascii_digits($code)));
    }

    /**
     * PIN record shared with the phone: PBKDF2-HMAC-SHA256, 32 bytes.
     * @return array{salt: string, iter: int, hash: string}
     */
    public static function pinRecord(string $pin, int $iterations = self::PIN_ITERATIONS): array
    {
        $salt = random_bytes(16);
        return [
            'salt' => base64_encode($salt),
            'iter' => $iterations,
            'hash' => base64_encode(hash_pbkdf2('sha256', $pin, $salt, $iterations, 32, true)),
        ];
    }

    /** @param array{salt?: string, iter?: int, hash?: string} $record */
    public static function verifyPinRecord(string $pin, array $record): bool
    {
        $salt = base64_decode((string) ($record['salt'] ?? ''), true);
        $hash = base64_decode((string) ($record['hash'] ?? ''), true);
        $iter = (int) ($record['iter'] ?? 0);
        if ($salt === false || $hash === false || $iter < 1000 || $iter > 2000000) {
            return false;
        }
        return hash_equals($hash, hash_pbkdf2('sha256', $pin, $salt, $iter, 32, true));
    }
}
