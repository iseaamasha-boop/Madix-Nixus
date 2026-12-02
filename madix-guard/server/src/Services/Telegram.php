<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Telegram Bot API client. */
final class Telegram
{
    public const API = 'https://api.telegram.org';
    public const TOKEN_KEY = 'telegram_token';

    public function __construct(private App $app)
    {
    }

    public function token(): ?string
    {
        return $this->app->settings()->secret(self::TOKEN_KEY);
    }

    public function configured(): bool
    {
        return $this->token() !== null;
    }

    public static function validToken(string $token): bool
    {
        return (bool) preg_match('/^\d{5,15}:[A-Za-z0-9_-]{30,64}$/', $token);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null the "result" (wrapped in ['value' => ...] when it is not an object)
     */
    public function call(string $method, array $params = [], ?string $token = null, bool $multipart = false): ?array
    {
        $token ??= $this->token();
        if ($token === null) {
            return null;
        }
        $url = self::API . '/bot' . $token . '/' . $method;
        if ($multipart) {
            $res = $this->app->http->request('POST', $url, [], $params, 30);
        } else {
            $res = $this->app->http->request('POST', $url, ['Content-Type' => 'application/json'], json_out((object) $params), 20);
        }
        $data = $res->json();
        if (!is_array($data) || empty($data['ok'])) {
            $this->app->log()->error('Telegram ' . $method . ' failed', [
                'status' => $res->status,
                'error' => $res->error,
                'description' => is_array($data) ? ($data['description'] ?? null) : mb_substr($res->body, 0, 200),
            ]);
            return null;
        }
        $result = $data['result'] ?? true;
        return is_array($result) ? $result : ['value' => $result];
    }

    /** @param array<string, mixed> $extra */
    public function sendMessage(int $chatId, string $html, array $extra = []): ?array
    {
        return $this->call('sendMessage', [
            'chat_id' => $chatId,
            'text' => mb_substr($html, 0, 4000),
            'parse_mode' => 'HTML',
            'disable_web_page_preview' => true,
        ] + $extra);
    }

    public function sendLocation(int $chatId, float $lat, float $lng, array $extra = []): ?array
    {
        return $this->call('sendLocation', ['chat_id' => $chatId, 'latitude' => $lat, 'longitude' => $lng] + $extra);
    }

    public function sendPhoto(int $chatId, string $file, string $caption, array $extra = []): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $params = [
            'chat_id' => (string) $chatId,
            'photo' => new \CURLFile($file, 'image/jpeg', 'photo.jpg'),
            'caption' => mb_substr($caption, 0, 1000),
            'parse_mode' => 'HTML',
        ];
        foreach ($extra as $k => $v) {
            $params[$k] = is_array($v) ? json_out($v) : (string) $v;
        }
        return $this->call('sendPhoto', $params, null, true);
    }

    public function answerCallback(string $id, string $text = ''): void
    {
        $this->call('answerCallbackQuery', array_filter(['callback_query_id' => $id, 'text' => $text]));
    }

    public function deleteMessage(int $chatId, int $messageId): void
    {
        $this->call('deleteMessage', ['chat_id' => $chatId, 'message_id' => $messageId]);
    }

    /** @return array<string, mixed>|null */
    public function getMe(?string $token = null): ?array
    {
        return $this->call('getMe', [], $token);
    }

    public function setWebhook(string $url, string $secret, ?string $token = null): bool
    {
        return $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => ['message', 'callback_query'],
            'drop_pending_updates' => false,
            'max_connections' => 10,
        ], $token) !== null;
    }

    public function deleteWebhook(?string $token = null): bool
    {
        return $this->call('deleteWebhook', [], $token) !== null;
    }

    /** @return array<string, mixed>|null */
    public function webhookInfo(): ?array
    {
        return $this->call('getWebhookInfo');
    }

    /** @param list<array{command: string, description: string}> $commands */
    public function setCommands(array $commands, ?string $token = null): bool
    {
        return $this->call('setMyCommands', ['commands' => $commands], $token) !== null;
    }
}
