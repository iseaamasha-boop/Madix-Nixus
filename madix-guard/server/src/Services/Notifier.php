<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Sends alerts and results to the owner's linked Telegram chats. */
final class Notifier
{
    public function __construct(private App $app)
    {
    }

    /** @return list<int> */
    public function chats(): array
    {
        return array_map('intval', array_column($this->app->db->all('SELECT chat_id FROM telegram_chats ORDER BY id'), 'chat_id'));
    }

    /** Quick buttons under every alert. */
    public static function keyboard(int $deviceId): array
    {
        return ['inline_keyboard' => [
            [
                ['text' => '📍 الموقع', 'callback_data' => "c:$deviceId:locate"],
                ['text' => '🔊 صفارة', 'callback_data' => "c:$deviceId:alarm"],
                ['text' => '🔒 قفل', 'callback_data' => "c:$deviceId:lock"],
            ],
            [
                ['text' => '📷 صورة', 'callback_data' => "c:$deviceId:photo"],
                ['text' => '🛰️ تتبع مباشر', 'callback_data' => "c:$deviceId:track"],
                ['text' => '🚨 وضع السرقة', 'callback_data' => "c:$deviceId:silent"],
            ],
        ]];
    }

    private function head(array $device): string
    {
        return '📱 <b>' . e($device['name']) . '</b>';
    }

    /** An alert from the phone: device name, text, last known place and quick buttons. */
    public function alert(array $device, string $text, ?string $when = null): void
    {
        if (!$this->app->telegram()->configured()) {
            return;
        }
        $fresh = $this->app->devices()->find((int) $device['id']) ?? $device;
        $lines = [$this->head($fresh), e($text) . ($when !== null && $when !== 'الآن' ? ' <i>(' . e($when) . ')</i>' : '')];
        if ($fresh['last_lat'] !== null && $fresh['last_lng'] !== null) {
            $f = $this->app->format();
            $lines[] = '📍 <a href="' . e(Format::mapLink((float) $fresh['last_lat'], (float) $fresh['last_lng'])) . '">آخر موقع</a> '
                . e(trim(Format::accuracy($fresh['last_acc']) . ' · ' . $f->ago($fresh['last_loc_t'] ? intdiv((int) $fresh['last_loc_t'], 1000) : null), ' ·'));
        }
        if ($fresh['battery'] !== null) {
            $lines[] = e(Format::battery($fresh['battery'], $fresh['charging']));
        }
        foreach ($this->chats() as $chat) {
            $this->app->telegram()->sendMessage($chat, implode("\n", $lines), ['reply_markup' => self::keyboard((int) $device['id'])]);
        }
    }

    /** Free HTML text (the caller escapes) to one chat or to every linked chat. */
    public function text(array $device, string $html, ?int $chatId = null): void
    {
        if (!$this->app->telegram()->configured()) {
            return;
        }
        $html = $this->head($device) . "\n" . $html;
        foreach ($chatId !== null ? [$chatId] : $this->chats() as $chat) {
            $this->app->telegram()->sendMessage($chat, $html);
        }
    }

    public function location(array $device, float $lat, float $lng, string $caption, ?int $chatId = null): void
    {
        if (!$this->app->telegram()->configured()) {
            return;
        }
        foreach ($chatId !== null ? [$chatId] : $this->chats() as $chat) {
            $this->app->telegram()->sendLocation($chat, $lat, $lng);
            $this->app->telegram()->sendMessage(
                $chat,
                $this->head($device) . "\n" . e($caption) . "\n" . '<a href="' . e(Format::mapLink($lat, $lng)) . '">فتح في الخرائط</a>',
                ['reply_markup' => self::keyboard((int) $device['id'])]
            );
        }
    }

    public function photo(array $device, string $file, string $caption, ?int $chatId = null): void
    {
        if (!$this->app->telegram()->configured()) {
            return;
        }
        foreach ($chatId !== null ? [$chatId] : $this->chats() as $chat) {
            $this->app->telegram()->sendPhoto($chat, $file, $this->head($device) . "\n" . e($caption));
        }
    }
}
