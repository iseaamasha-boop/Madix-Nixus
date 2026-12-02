<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\ApiError;
use Guard\Core\Request;
use Guard\Core\Response;

/** Checks signed device requests and signs the answers (docs/PROTOCOL.md section 2). */
final class DeviceAuth
{
    public const MAX_SKEW = 300;
    public const NONCE_TTL = 900;

    public function __construct(private App $app)
    {
    }

    public static function canonical(string $method, string $endpoint, string $query, string $time, string $nonce, string $body): string
    {
        return implode("\n", ['GUARD1', strtoupper($method), $endpoint, $query, $time, $nonce, hash('sha256', $body)]);
    }

    public static function signature(string $secret, string $canonical): string
    {
        return base64_encode(hash_hmac('sha256', $canonical, $secret, true));
    }

    public static function responseSignature(string $secret, string $nonce, string $body): string
    {
        return base64_encode(hash_hmac('sha256', "GUARD1-RESP\n" . $nonce . "\n" . hash('sha256', $body), $secret, true));
    }

    /**
     * @return array{device: array<string, mixed>, secret: string, nonce: string}
     */
    public function verify(Request $r, string $endpoint): array
    {
        $ipKey = 'authfail:' . $r->ip;
        if ($this->app->rateLimit()->blocked($ipKey, 30, 600)) {
            throw new ApiError(429, 'rate_limited', 'Too many failed requests.');
        }
        $id = $r->header('x-guard-device');
        $time = $r->header('x-guard-time');
        $nonce = $r->header('x-guard-nonce');
        $sig = $r->header('x-guard-signature');
        if (!ctype_digit($id) || !ctype_digit($time) || !preg_match('/^[A-Za-z0-9_-]{16,64}$/', $nonce) || $sig === '') {
            $this->fail($ipKey);
            throw new ApiError(401, 'bad_signature', 'Missing or malformed signature headers.');
        }
        $device = $this->app->devices()->find((int) $id);
        if ($device === null || $device['state'] === 'pending') {
            $this->fail($ipKey);
            throw new ApiError(401, 'unknown_device', 'Unknown device.');
        }
        if ($device['state'] === 'revoked') {
            throw new ApiError(403, 'revoked', 'This device was removed from the server.');
        }
        $now = $this->app->clock->now();
        if (abs($now - (int) $time) > self::MAX_SKEW) {
            throw new ApiError(401, 'clock_skew', 'Device clock is too far from server time.', ['server_time' => $now]);
        }
        $secret = $this->app->devices()->secret($device);
        $expected = self::signature($secret, self::canonical($r->method, $endpoint, $r->query, $time, $nonce, $r->body));
        if (!hash_equals($expected, $sig)) {
            $this->fail($ipKey);
            throw new ApiError(401, 'bad_signature', 'Signature does not match.');
        }
        if (!$this->app->db->insertIgnore('device_nonces', ['device_id' => (int) $device['id'], 'nonce' => $nonce, 'created_at' => $now])) {
            throw new ApiError(401, 'replay', 'This request was already received.');
        }
        return ['device' => $device, 'secret' => $secret, 'nonce' => $nonce];
    }

    public function sign(Response $response, string $secret, string $nonce): Response
    {
        return $response->withHeader('X-Guard-Response-Signature', self::responseSignature($secret, $nonce, $response->body));
    }

    public function cleanup(): int
    {
        return $this->app->db->exec('DELETE FROM device_nonces WHERE created_at < ?', [$this->app->clock->now() - self::NONCE_TTL]);
    }

    private function fail(string $key): void
    {
        $this->app->rateLimit()->hit($key, 30, 600);
    }
}
