<?php
declare(strict_types=1);

namespace Guard\Http;

use Guard\App;
use Guard\Core\ApiError;
use Guard\Core\NotFound;
use Guard\Core\Request;
use Guard\Core\Response;
use Guard\Core\Router;
use Guard\Core\Session;

/** Routes every request and turns errors into proper answers. */
final class Kernel
{
    private Router $router;
    private ?Panel $panel = null;

    public function __construct(private App $app)
    {
        $this->router = new Router();
        $api = new ApiController($app);
        $r = $this->router;

        $r->get('/health', fn (Request $q) => $this->health());
        $r->post('/api/v1/pair', [$api, 'pair']);
        $r->post('/api/v1/sync', [$api, 'sync']);
        $r->post('/api/v1/photo', [$api, 'photo']);
        $r->post('/telegram/webhook', fn (Request $q) => $this->telegram($q));
        $r->get('/app', fn (Request $q) => $this->apk());

        $panel = fn (string $method) => fn (Request $q) => $this->panel()->$method($q);
        $r->get('/login', $panel('loginForm'));
        $r->post('/login', $panel('login'));
        $r->get('/login/2fa', $panel('twoFactorForm'));
        $r->post('/login/2fa', $panel('twoFactor'));
        $r->post('/logout', $panel('logout'));
        $r->get('/', $panel('dashboard'));
        $r->post('/devices', $panel('createDevice'));
        $r->get('/devices/{id}', $panel('device'));
        $r->get('/devices/{id}/track', $panel('track'));
        $r->post('/devices/{id}/pair', $panel('pairDevice'));
        $r->post('/devices/{id}/command', $panel('command'));
        $r->post('/devices/{id}/settings', $panel('deviceSettings'));
        $r->post('/devices/{id}/revoke', $panel('revokeDevice'));
        $r->post('/devices/{id}/delete', $panel('deleteDevice'));
        $r->get('/photos/{id}', $panel('photo'));
        $r->get('/commands', $panel('commandsList'));
        $r->get('/settings', $panel('settings'));
        $r->post('/settings/{section}', $panel('saveSettings'));
    }

    private function panel(): Panel
    {
        return $this->panel ??= new Panel($this->app, new Session($this->app->storage('sessions'), $this->app->clock));
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->router->dispatch($request);
        } catch (ApiError $e) {
            $response = $e->toResponse();
        } catch (NotFound) {
            $response = str_starts_with($request->path, '/api/') || $request->wantsJson()
                ? Response::json(['ok' => false, 'error' => 'not_found'], 404)
                : Response::html($this->app->view()->render('error', ['title' => 'الصفحة غير موجودة', 'message' => 'الرابط الذي فتحته غير موجود.'], 'bare'), 404);
        } catch (\Throwable $e) {
            $this->app->log()->error('Unhandled: ' . $e->getMessage(), ['at' => $e->getFile() . ':' . $e->getLine(), 'path' => $request->path]);
            $response = str_starts_with($request->path, '/api/') || $request->wantsJson()
                ? Response::json(['ok' => false, 'error' => 'server_error', 'message' => 'Internal error.'], 500)
                : Response::html($this->app->view()->render('error', ['title' => 'خطأ في الخادم', 'message' => 'حدث خطأ غير متوقع وسُجّل للمراجعة.'], 'bare'), 500);
        }
        return self::secure($response, $request);
    }

    /** Security headers on every answer. */
    public static function secure(Response $response, Request $request): Response
    {
        $response->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('X-Frame-Options', 'DENY');
        if ($request->https) {
            $response->withHeader('Strict-Transport-Security', 'max-age=31536000');
        }
        if (str_contains($response->header('Content-Type'), 'text/html')) {
            $response->withHeader('Content-Security-Policy', "default-src 'self'; img-src 'self' data: blob: https://*.tile.openstreetmap.org https://server.arcgisonline.com; "
                . "style-src 'self' 'unsafe-inline'; script-src 'self'; worker-src 'self' blob:; connect-src 'self' https://*.tile.openstreetmap.org https://server.arcgisonline.com; "
                . "font-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'self'");
            $response->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        }
        return $response;
    }

    private function health(): Response
    {
        $db = true;
        try {
            $this->app->db->value('SELECT 1');
        } catch (\Throwable) {
            $db = false;
        }
        return Response::json(['ok' => $db, 'service' => 'madix-guard', 'version' => GUARD_VERSION, 'db' => $db, 'time' => $this->app->clock->now()], $db ? 200 : 503);
    }

    private function telegram(Request $r): Response
    {
        $bot = $this->app->bot();
        if (!$bot->checkWebhookSecret($r->header('x-telegram-bot-api-secret-token'))) {
            return Response::text('forbidden', 403);
        }
        $update = json_in($r->body);
        if (is_array($update)) {
            $this->app->defer(fn () => $bot->handle($update));
        }
        return Response::json(['ok' => true]);
    }

    private function apk(): Response
    {
        $file = $this->app->storage('app/MadixGuard.apk');
        if (!is_file($file)) {
            throw new NotFound();
        }
        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => 'application/vnd.android.package-archive',
            'Content-Disposition' => 'attachment; filename="MadixGuard.apk"',
            'Cache-Control' => 'no-cache',
        ]);
    }
}
