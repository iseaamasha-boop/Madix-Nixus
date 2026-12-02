<?php
declare(strict_types=1);

namespace Guard\Http;

use Guard\App;
use Guard\Core\ApiError;
use Guard\Core\Request;
use Guard\Core\Response;

/** Device API: /api/v1/pair, /api/v1/sync, /api/v1/photo. */
final class ApiController
{
    public function __construct(private App $app)
    {
    }

    public function pair(Request $r): Response
    {
        if (!$this->app->rateLimit()->hit('pair:' . $r->ip, 10, 3600)) {
            throw new ApiError(429, 'rate_limited', 'Too many pairing attempts. Try again later.');
        }
        $data = $r->json();
        if (!is_string($data['code'] ?? null)) {
            throw new ApiError(400, 'invalid_request', 'code is required.');
        }
        $info = is_array($data['device'] ?? null) ? $data['device'] : [];
        $res = $this->app->devices()->pair($data['code'], $info, $r->ip);
        $device = $res['device'];
        $model = trim(($device['manufacturer'] ?? '') . ' ' . ($device['model'] ?? ''));
        $this->app->defer(fn () => $this->app->notifier()->alert($device, '✅ تم ربط الجهاز بالخادم' . ($model !== '' ? ' (' . $model . ')' : '') . '.'));
        return Response::json([
            'ok' => true,
            'device_id' => (int) $device['id'],
            'secret' => base64_encode($res['secret']),
            'name' => $device['name'],
            'server_time' => $this->app->clock->now(),
            'config' => $this->app->devices()->config($device),
        ]);
    }

    public function sync(Request $r): Response
    {
        $auth = $this->app->deviceAuth()->verify($r, 'sync');
        try {
            $payload = $r->json();
            $wait = isset($r->get['wait']) && is_numeric($r->get['wait']) ? (int) $r->get['wait'] : 0;
            $response = Response::json($this->app->sync()->handle($auth['device'], $payload, $wait, $r->ip));
        } catch (ApiError $e) {
            $response = $e->toResponse();
        }
        return $this->app->deviceAuth()->sign($response, $auth['secret'], $auth['nonce']);
    }

    public function photo(Request $r): Response
    {
        $auth = $this->app->deviceAuth()->verify($r, 'photo');
        try {
            if (!str_starts_with(strtolower($r->header('content-type')), 'image/jpeg')) {
                throw new ApiError(415, 'invalid_photo', 'Content-Type must be image/jpeg.');
            }
            $id = $this->app->photos()->store($auth['device'], $r->body, $r->get, $this->app->clock->now());
            $response = Response::json(['ok' => true, 'photo_id' => $id]);
        } catch (ApiError $e) {
            $response = $e->toResponse();
        }
        return $this->app->deviceAuth()->sign($response, $auth['secret'], $auth['nonce']);
    }
}
