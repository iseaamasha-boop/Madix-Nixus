<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\Crypto;

/**
 * Owner PIN (dangerous commands, exiting lost mode) and SMS code (SMS commands).
 * The server keeps a password hash to check what the owner types; the phone receives a PBKDF2 record.
 */
final class Pins
{
    public const OWNER = 'owner_pin';
    public const SMS = 'sms_code';

    public function __construct(private App $app)
    {
    }

    public static function validate(string $kind, string $value): ?string
    {
        $value = ascii_digits(trim($value));
        if ($kind === self::OWNER && !preg_match('/^\d{6,16}$/', $value)) {
            return 'رمز المالك يجب أن يكون من 6 إلى 16 رقماً.';
        }
        if ($kind === self::SMS && !preg_match('/^\d{4,12}$/', $value)) {
            return 'رمز الرسائل يجب أن يكون من 4 إلى 12 رقماً.';
        }
        if (preg_match('/^(\d)\1+$/', $value) || str_contains('0123456789012345', $value) || str_contains('9876543210987654', $value)) {
            return 'اختر رمزاً غير متسلسل وغير مكرر.';
        }
        return null;
    }

    public function set(string $kind, string $value): void
    {
        $value = ascii_digits(trim($value));
        $error = self::validate($kind, $value);
        if ($error !== null) {
            throw new \InvalidArgumentException($error);
        }
        $this->app->settings()->set($kind, [
            'server' => password_hash($value, PASSWORD_DEFAULT),
            'device' => Crypto::pinRecord($value),
            'set_at' => $this->app->clock->now(),
        ]);
    }

    public function isSet(string $kind): bool
    {
        $v = $this->app->settings()->get($kind);
        return is_array($v) && !empty($v['server']);
    }

    public function verify(string $kind, string $value): bool
    {
        $v = $this->app->settings()->get($kind);
        if (!is_array($v) || empty($v['server'])) {
            return false;
        }
        return password_verify(ascii_digits(trim($value)), (string) $v['server']);
    }

    /** @return array{salt: string, iter: int, hash: string}|null */
    public function deviceRecord(string $kind): ?array
    {
        $v = $this->app->settings()->get($kind);
        return is_array($v) && is_array($v['device'] ?? null) ? $v['device'] : null;
    }
}
