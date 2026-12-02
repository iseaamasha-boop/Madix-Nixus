<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Firebase Cloud Messaging (HTTP v1): wakes the phone when a command is queued. Optional. */
final class Fcm
{
    public const SERVICE_ACCOUNT_KEY = 'firebase_service_account';
    public const CLIENT_KEY = 'firebase_client';
    private const TOKEN_CACHE = 'firebase_access';
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    public function __construct(private App $app)
    {
    }

    /** @return array{api_key: string, app_id: string, project_id: string, sender_id: string}|null */
    public function clientConfig(): ?array
    {
        $c = $this->app->settings()->get(self::CLIENT_KEY);
        if (!is_array($c)) {
            return null;
        }
        foreach (['api_key', 'app_id', 'project_id', 'sender_id'] as $k) {
            if (empty($c[$k]) || !is_string($c[$k])) {
                return null;
            }
        }
        return ['api_key' => $c['api_key'], 'app_id' => $c['app_id'], 'project_id' => $c['project_id'], 'sender_id' => $c['sender_id']];
    }

    /** @return array<string, mixed>|null */
    public function serviceAccount(): ?array
    {
        $sa = json_in($this->app->settings()->secret(self::SERVICE_ACCOUNT_KEY));
        if (!$sa || empty($sa['private_key']) || empty($sa['client_email']) || empty($sa['project_id'])) {
            return null;
        }
        return $sa;
    }

    public function configured(): bool
    {
        return $this->clientConfig() !== null && $this->serviceAccount() !== null;
    }

    /**
     * Validates and stores the Firebase settings from the panel.
     * @param array<string, string> $client
     */
    public function save(array $client, ?string $serviceAccountJson): void
    {
        $clean = [];
        foreach (['api_key' => '/^[A-Za-z0-9_\-]{20,60}$/', 'app_id' => '/^\d:\d+:android:[0-9a-f]+$/', 'project_id' => '/^[a-z][a-z0-9\-]{4,40}$/', 'sender_id' => '/^\d{6,20}$/'] as $k => $re) {
            $v = trim((string) ($client[$k] ?? ''));
            if (!preg_match($re, $v)) {
                throw new \InvalidArgumentException('قيمة Firebase غير صالحة: ' . $k);
            }
            $clean[$k] = $v;
        }
        if ($serviceAccountJson !== null && trim($serviceAccountJson) !== '') {
            $sa = json_in($serviceAccountJson);
            if (!$sa || ($sa['type'] ?? '') !== 'service_account' || empty($sa['private_key']) || empty($sa['client_email'])) {
                throw new \InvalidArgumentException('ملف حساب الخدمة (service account) غير صالح.');
            }
            if (($sa['project_id'] ?? '') !== $clean['project_id']) {
                throw new \InvalidArgumentException('ملف حساب الخدمة لمشروع آخر غير ' . $clean['project_id'] . '.');
            }
            if (openssl_pkey_get_private((string) $sa['private_key']) === false) {
                throw new \InvalidArgumentException('المفتاح الخاص في ملف حساب الخدمة غير صالح.');
            }
            $this->app->settings()->setSecret(self::SERVICE_ACCOUNT_KEY, json_out($sa));
            $this->app->settings()->forget(self::TOKEN_CACHE);
        } elseif ($this->serviceAccount() === null) {
            throw new \InvalidArgumentException('ارفع ملف حساب الخدمة (JSON) من Firebase.');
        }
        $this->app->settings()->set(self::CLIENT_KEY, $clean);
    }

    public function clear(): void
    {
        foreach ([self::CLIENT_KEY, self::SERVICE_ACCOUNT_KEY, self::TOKEN_CACHE] as $k) {
            $this->app->settings()->forget($k);
        }
    }

    /** Sends {"t": "sync"} to the phone. Returns true when Firebase accepted it. */
    public function push(array $device): bool
    {
        $fresh = $this->app->devices()->find((int) $device['id']);
        $token = (string) ($fresh['fcm_token'] ?? '');
        $sa = $this->serviceAccount();
        if ($token === '' || $sa === null || $this->clientConfig() === null) {
            return false;
        }
        $access = $this->accessToken();
        if ($access === null) {
            return false;
        }
        $res = $this->app->http->request(
            'POST',
            'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string) $sa['project_id']) . '/messages:send',
            ['Authorization' => 'Bearer ' . $access, 'Content-Type' => 'application/json'],
            json_out(['message' => ['token' => $token, 'data' => ['t' => 'sync'], 'android' => ['priority' => 'HIGH', 'ttl' => '3600s']]]),
            10
        );
        if ($res->ok()) {
            return true;
        }
        $body = $res->body;
        if ($res->status === 404 || str_contains($body, 'UNREGISTERED') || ($res->status === 400 && str_contains($body, 'registration token'))) {
            $this->app->db->update('devices', ['fcm_token' => null], 'id = :id', ['id' => (int) $device['id']]);
        }
        $this->app->log()->error('FCM send failed', ['status' => $res->status, 'body' => mb_substr($body, 0, 300)]);
        return false;
    }

    public function accessToken(): ?string
    {
        $sa = $this->serviceAccount();
        if ($sa === null) {
            return null;
        }
        $now = $this->app->clock->now();
        $cached = json_in($this->app->settings()->secret(self::TOKEN_CACHE));
        if ($cached && ($cached['email'] ?? '') === $sa['client_email'] && (int) ($cached['exp'] ?? 0) > $now + 120) {
            return (string) $cached['token'];
        }
        try {
            $jwt = self::jwt($sa, $now);
        } catch (\Throwable $e) {
            $this->app->log()->error('FCM JWT failed: ' . $e->getMessage());
            return null;
        }
        $res = $this->app->http->request(
            'POST',
            (string) ($sa['token_uri'] ?? 'https://oauth2.googleapis.com/token'),
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt]),
            15
        );
        $data = $res->json();
        if (!$res->ok() || empty($data['access_token'])) {
            $this->app->log()->error('FCM token request failed', ['status' => $res->status, 'body' => mb_substr($res->body, 0, 300)]);
            return null;
        }
        $this->app->settings()->setSecret(self::TOKEN_CACHE, json_out([
            'token' => $data['access_token'],
            'exp' => $now + (int) ($data['expires_in'] ?? 3600),
            'email' => $sa['client_email'],
        ]));
        return (string) $data['access_token'];
    }

    /** RS256 JWT for the OAuth token exchange of a service account. */
    public static function jwt(array $sa, int $now): string
    {
        $b64 = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b64(json_out(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $b64(json_out([
            'iss' => $sa['client_email'],
            'scope' => self::SCOPE,
            'aud' => $sa['token_uri'] ?? 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $key = openssl_pkey_get_private((string) $sa['private_key']);
        if ($key === false || !openssl_sign($head . '.' . $claims, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Cannot sign with the service account key.');
        }
        return $head . '.' . $claims . '.' . $b64($sig);
    }
}
