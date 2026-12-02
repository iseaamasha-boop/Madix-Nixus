<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\Core\Http;
use Guard\Core\HttpResponse;

/** Records outbound requests and answers like Telegram / Google would. */
final class FakeHttp implements Http
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: string|array|null}> */
    public array $requests = [];
    /** @var list<array{string, callable}> url regex => fn(array $request): HttpResponse */
    private array $routes = [];
    private int $messageId = 100;

    public function on(string $urlRegex, callable $respond): void
    {
        array_unshift($this->routes, [$urlRegex, $respond]);
    }

    public function request(string $method, string $url, array $headers = [], string|array|null $body = null, int $timeout = 15): HttpResponse
    {
        $req = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $this->requests[] = $req;
        foreach ($this->routes as [$re, $fn]) {
            if (preg_match($re, $url)) {
                return $fn($req);
            }
        }
        if (str_contains($url, 'api.telegram.org')) {
            $method = substr($url, strrpos($url, '/') + 1);
            $result = match ($method) {
                'getMe' => ['id' => 1234, 'is_bot' => true, 'first_name' => 'Guard', 'username' => 'madix_guard_test_bot'],
                'sendMessage', 'sendLocation', 'sendPhoto' => ['message_id' => ++$this->messageId],
                default => true,
            };
            return new HttpResponse(200, json_encode(['ok' => true, 'result' => $result]));
        }
        return new HttpResponse(404, '{"error":"not mocked"}');
    }

    /**
     * Telegram calls of one method, with decoded parameters.
     * @return list<array<string, mixed>>
     */
    public function telegram(string $method): array
    {
        $out = [];
        foreach ($this->requests as $r) {
            if (str_contains($r['url'], 'api.telegram.org') && str_ends_with($r['url'], '/' . $method)) {
                $out[] = is_array($r['body']) ? $r['body'] : (json_decode((string) $r['body'], true) ?? []);
            }
        }
        return $out;
    }

    /** All Telegram texts sent so far (messages and captions). */
    public function texts(): string
    {
        $all = [];
        foreach (['sendMessage', 'sendPhoto'] as $m) {
            foreach ($this->telegram($m) as $p) {
                $all[] = (string) ($p['text'] ?? $p['caption'] ?? '');
            }
        }
        return implode("\n----\n", $all);
    }

    public function reset(): void
    {
        $this->requests = [];
    }
}
