<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\Crypto;

/** The owner's private Telegram bot: linking, the commands list and quick buttons. */
final class TelegramBot
{
    public const LINK_TTL = 900;
    public const WEBHOOK_SECRET_KEY = 'telegram_webhook_secret';
    public const CONFIRM_TTL = 120;

    /** The "/" menu shown by Telegram (setMyCommands). */
    public const MENU = [
        ['status', 'حالة الجهاز: آخر اتصال والبطارية والشريحة'],
        ['where', 'الموقع الآن'],
        ['track', 'تتبع مباشر: /track 30 أو /track off'],
        ['history', 'المسار على الخريطة'],
        ['alarm', 'صفارة بأعلى صوت: /alarm 60 أو /alarm off'],
        ['lock', 'قفل الشاشة فوراً'],
        ['message', 'رسالة على شاشة القفل: /message النص'],
        ['photo', 'التقاط صورة: /photo أو /photo back'],
        ['silent', 'وضع السرقة الصامت'],
        ['lost', 'وضع السرقة الظاهر'],
        ['guard', 'وضع الحراسة: /guard on أو /guard off'],
        ['normal', 'العودة للوضع العادي'],
        ['info', 'الشبكة والشريحة والأبراج القريبة'],
        ['sync', 'مزامنة فورية'],
        ['passcode', 'تغيير رمز القفل: /passcode رمز-المالك الرمز-الجديد'],
        ['wipedata', 'حذف البيانات الحساسة: /wipedata رمز-المالك'],
        ['wipe', 'مسح كامل للجهاز: /wipe رمز-المالك'],
        ['cancel', 'إلغاء الأوامر المعلقة'],
        ['devices', 'الأجهزة واختيار الجهاز'],
        ['panel', 'رابط لوحة التحكم'],
        ['help', 'قائمة الأوامر كاملة'],
    ];

    /** Quick-button actions: action => [command type, args]. */
    private const ACTIONS = [
        'locate' => ['locate', []],
        'alarm' => ['alarm', ['seconds' => 60]],
        'lock' => ['lock', []],
        'photo' => ['photo', ['camera' => 'front']],
        'track' => ['track', ['interval' => 30]],
        'silent' => ['mode', ['mode' => 'silent']],
        'lost' => ['mode', ['mode' => 'lost']],
        'normal' => ['mode', ['mode' => 'normal']],
        'info' => ['info', []],
    ];

    public function __construct(private App $app)
    {
    }

    /** Connects a bot token: checks it, sets the webhook and the commands menu. */
    public function setup(string $token): array
    {
        $token = trim($token);
        if (!Telegram::validToken($token)) {
            throw new \InvalidArgumentException('رمز البوت غير صالح. انسخه كما هو من BotFather.');
        }
        $tg = $this->app->telegram();
        $me = $tg->getMe($token);
        if ($me === null || empty($me['username'])) {
            throw new \InvalidArgumentException('تعذّر الاتصال بتيليجرام بهذا الرمز. تأكد من الرمز ومن اتصال الخادم بالإنترنت.');
        }
        $secret = Crypto::token(32);
        if (!$tg->setWebhook($this->app->url('telegram/webhook'), $secret, $token)) {
            throw new \InvalidArgumentException('تعذّر ضبط Webhook. تأكد أن الموقع يعمل بشهادة HTTPS صالحة.');
        }
        $tg->setCommands(array_map(static fn ($c) => ['command' => $c[0], 'description' => $c[1]], self::MENU), $token);
        $settings = $this->app->settings();
        $settings->setSecret(Telegram::TOKEN_KEY, $token);
        $settings->setSecret(self::WEBHOOK_SECRET_KEY, $secret);
        $settings->set('telegram_bot', ['username' => $me['username'], 'name' => $me['first_name'] ?? '', 'id' => $me['id'] ?? null]);
        return ['username' => (string) $me['username']];
    }

    public function disconnect(): void
    {
        $this->app->telegram()->deleteWebhook();
        $s = $this->app->settings();
        $s->forget(Telegram::TOKEN_KEY);
        $s->forget(self::WEBHOOK_SECRET_KEY);
        $s->forget('telegram_bot');
        $s->forget('telegram_link');
        $this->app->db->exec('DELETE FROM telegram_chats');
    }

    /** One-time code to link a chat: /start CODE (valid 15 minutes). */
    public function newLinkCode(): string
    {
        $code = Crypto::randomCode(8);
        $this->app->settings()->set('telegram_link', ['hash' => hash('sha256', $code), 'exp' => $this->app->clock->now() + self::LINK_TTL]);
        return $code;
    }

    public function linkUrl(string $code): ?string
    {
        $bot = $this->app->settings()->get('telegram_bot');
        return is_array($bot) && !empty($bot['username']) ? 'https://t.me/' . $bot['username'] . '?start=' . $code : null;
    }

    public function checkWebhookSecret(string $given): bool
    {
        $secret = $this->app->settings()->secret(self::WEBHOOK_SECRET_KEY);
        return $secret !== null && $given !== '' && hash_equals($secret, $given);
    }

    /** @param array<string, mixed> $update */
    public function handle(array $update): void
    {
        $id = (int) ($update['update_id'] ?? 0);
        $last = (int) $this->app->settings()->get('telegram_last_update', 0);
        if ($id > 0 && $id <= $last) {
            return;
        }
        if ($id > 0) {
            $this->app->settings()->set('telegram_last_update', $id);
        }
        try {
            if (isset($update['callback_query']) && is_array($update['callback_query'])) {
                $this->onCallback($update['callback_query']);
            } elseif (isset($update['message']) && is_array($update['message'])) {
                $this->onMessage($update['message']);
            }
        } catch (\Throwable $e) {
            $this->app->log()->error('Telegram update failed: ' . $e->getMessage(), ['at' => $e->getFile() . ':' . $e->getLine()]);
        }
    }

    private function onMessage(array $m): void
    {
        $chatId = (int) ($m['chat']['id'] ?? 0);
        $text = trim((string) ($m['text'] ?? ''));
        if ($chatId === 0 || ($m['chat']['type'] ?? '') !== 'private') {
            return;
        }
        $linked = $this->chat($chatId);
        if (preg_match('#^/start(?:@\w+)?(?:\s+(\S+))?#u', $text, $mm)) {
            if ($linked) {
                $this->reply($chatId, "👋 أهلاً بك من جديد.\n\n" . $this->helpText());
                return;
            }
            if (!empty($mm[1]) && $this->consumeLinkCode($mm[1])) {
                $title = trim(($m['from']['first_name'] ?? '') . ' ' . ($m['from']['last_name'] ?? '')) ?: ($m['from']['username'] ?? '');
                $this->app->db->insert('telegram_chats', ['chat_id' => $chatId, 'title' => mb_substr((string) $title, 0, 128), 'linked_at' => $this->app->clock->now()]);
                $this->app->audit()->log('telegram:' . $chatId, 'telegram.linked');
                $this->reply($chatId, "✅ تم ربط هذه المحادثة بنظام MADIX Guard. ستصلك هنا تنبيهات الجهاز، ومنها تتحكم به.\n\n" . $this->helpText());
                return;
            }
            $this->deny($chatId);
            return;
        }
        if (!$linked) {
            $this->deny($chatId);
            return;
        }
        if ($text === '' || $text[0] !== '/') {
            $this->reply($chatId, 'اكتب /help لعرض قائمة الأوامر.');
            return;
        }
        $parts = preg_split('/\s+/u', $text, 2) ?: [''];
        $cmd = strtolower((string) preg_replace('/@.*$/', '', substr($parts[0], 1)));
        $arg = trim($parts[1] ?? '');
        try {
            $this->command($linked, $cmd, $arg, (int) ($m['message_id'] ?? 0));
        } catch (\InvalidArgumentException $e) {
            $this->reply($chatId, '⚠️ ' . e($e->getMessage()));
        }
    }

    private function command(array $chat, string $cmd, string $arg, int $messageId): void
    {
        $chatId = (int) $chat['chat_id'];
        switch ($cmd) {
            case 'help':
                $this->reply($chatId, $this->helpText());
                return;
            case 'panel':
                $this->reply($chatId, '🖥️ لوحة التحكم: ' . e($this->app->url()));
                return;
            case 'devices':
                $this->listDevices($chat);
                return;
            case 'unlink':
                $this->app->db->exec('DELETE FROM telegram_chats WHERE chat_id = ?', [$chatId]);
                $this->app->audit()->log('telegram:' . $chatId, 'telegram.unlinked');
                $this->reply($chatId, 'تم إلغاء ربط هذه المحادثة. لن تصلك تنبيهات بعد الآن.');
                return;
        }

        $known = ['status', 'where', 'track', 'history', 'alarm', 'lock', 'message', 'photo', 'silent', 'lost', 'guard', 'normal', 'info', 'sync', 'passcode', 'wipedata', 'wipe', 'cancel'];
        if (!in_array($cmd, $known, true)) {
            $this->reply($chatId, 'أمر غير معروف. اكتب /help لعرض قائمة الأوامر.');
            return;
        }
        $device = $this->deviceFor($chat);
        if ($device === null) {
            $this->listDevices($chat, 'اختر الجهاز أولاً:');
            return;
        }
        $a = preg_split('/\s+/u', ascii_digits($arg), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $first = strtolower($a[0] ?? '');
        switch ($cmd) {
            case 'status':
                $this->reply($chatId, $this->statusText($device), ['reply_markup' => Notifier::keyboard((int) $device['id'])]);
                return;
            case 'history':
                $count = (int) $this->app->db->value('SELECT COUNT(*) FROM locations WHERE device_id = ? AND t >= ?', [(int) $device['id'], ($this->app->clock->now() - 86400) * 1000]);
                $this->reply($chatId, '🗺️ المسار: ' . e($this->app->url('devices/' . $device['id'])) . "\n" . 'نقاط آخر 24 ساعة: ' . $count);
                return;
            case 'cancel':
                $n = $this->app->commands()->cancelPending((int) $device['id']);
                $this->reply($chatId, $n > 0 ? '🛑 أُلغي ' . $n . ' من الأوامر المعلقة.' : 'لا توجد أوامر معلقة.');
                return;
            case 'where':
                $loc = $this->app->locations()->latest((int) $device['id']);
                if ($loc !== null) {
                    $f = $this->app->format();
                    $this->app->notifier()->location($device, (float) $loc['lat'], (float) $loc['lng'], 'آخر موقع معروف · ' . Format::accuracy($loc['acc']) . ' · ' . $f->ago(intdiv((int) $loc['t'], 1000)), $chatId);
                }
                $this->send($chat, $device, 'locate', []);
                return;
            case 'track':
                $this->send($chat, $device, 'track', ['interval' => in_array($first, ['off', 'stop', 'ايقاف', 'إيقاف'], true) ? 0 : ($first !== '' ? $first : 30)]);
                return;
            case 'alarm':
                $this->send($chat, $device, 'alarm', in_array($first, ['off', 'stop', 'ايقاف', 'إيقاف'], true) ? ['stop' => true] : ['seconds' => $first !== '' ? $first : 60]);
                return;
            case 'lock':
            case 'info':
            case 'sync':
                $this->send($chat, $device, ['lock' => 'lock', 'info' => 'info', 'sync' => 'sync'][$cmd], []);
                return;
            case 'message':
                if ($arg === '') {
                    throw new \InvalidArgumentException('اكتب الرسالة بعد الأمر، مثل: /message هذا الجوال مسروق، اتصل بـ 0599000000');
                }
                $this->send($chat, $device, 'message', ['text' => $arg, 'number' => (string) $this->app->settings()->get('contact_number', '')]);
                return;
            case 'photo':
                $this->send($chat, $device, 'photo', ['camera' => in_array($first, ['back', 'rear', 'خلفية'], true) ? 'back' : 'front']);
                return;
            case 'silent':
            case 'lost':
            case 'normal':
                $this->send($chat, $device, 'mode', ['mode' => $cmd]);
                return;
            case 'guard':
                $this->send($chat, $device, 'mode', ['mode' => in_array($first, ['off', 'stop', 'ايقاف', 'إيقاف'], true) ? 'normal' : 'guard']);
                return;
            case 'passcode':
                $this->forget($chatId, $messageId);
                if (count($a) < 2) {
                    throw new \InvalidArgumentException('الصيغة: /passcode رمز-المالك الرمز-الجديد');
                }
                $this->send($chat, $device, 'passcode', ['new' => $a[1]], $a[0]);
                return;
            case 'wipedata':
            case 'wipe':
                $this->forget($chatId, $messageId);
                if (count($a) < 1) {
                    throw new \InvalidArgumentException('الصيغة: /' . $cmd . ' رمز-المالك');
                }
                $this->askConfirm($chat, $device, $cmd === 'wipe' ? 'wipe' : 'wipe_data', $a[0]);
                return;
        }
    }

    private function send(array $chat, array $device, string $type, array $args, ?string $pin = null): void
    {
        $this->app->commands()->enqueue($device, $type, $args, 'telegram', (string) $chat['chat_id'], $pin);
        $this->reply((int) $chat['chat_id'], '⏳ أُرسل أمر «' . e(Commands::label($type)) . '» إلى ' . e($device['name']) . '. ' . e($this->eta($device)));
    }

    /** When the phone should pick the command up. */
    public function eta(array $device): string
    {
        $status = json_in($device['status_json'] ?? null) ?? [];
        $f = $this->app->format();
        $seen = (int) ($device['last_seen_at'] ?? 0);
        $prefix = '';
        if ($seen > 0 && $this->app->clock->now() - $seen > 3600) {
            $prefix = 'آخر اتصال للجهاز ' . $f->ago($seen) . '، سيُنفذ عند اتصاله. ';
        }
        if (!empty($device['fcm_token']) && $this->app->fcm()->configured()) {
            return $prefix . 'يصل فوراً عبر Firebase.';
        }
        if (in_array($device['reported_mode'], ['silent', 'lost'], true) || !empty($status['tracking'])) {
            return $prefix . 'يصل خلال ثوانٍ.';
        }
        $minutes = (int) round($this->app->devices()->settingsFor($device)['interval_normal'] / 60);
        return $prefix . 'يصل خلال ' . $minutes . ' دقيقة كحد أقصى (وأسرع برسالة SMS).';
    }

    private function askConfirm(array $chat, array $device, string $type, string $pin): void
    {
        $chatId = (int) $chat['chat_id'];
        $key = 'pin:telegram:' . $chatId;
        if ($this->app->rateLimit()->blocked($key, 5, 900)) {
            throw new \InvalidArgumentException('محاولات كثيرة برمز خاطئ. انتظر 15 دقيقة.');
        }
        if (!$this->app->pins()->isSet(Pins::OWNER)) {
            throw new \InvalidArgumentException('حدّد رمز المالك أولاً من الإعدادات في لوحة التحكم.');
        }
        if (!$this->app->pins()->verify(Pins::OWNER, $pin)) {
            $this->app->rateLimit()->hit($key, 5, 900);
            throw new \InvalidArgumentException('رمز المالك غير صحيح.');
        }
        $nonce = Crypto::randomCode(10);
        $this->app->settings()->set('tg_confirm_' . $chatId, [
            'nonce' => $nonce,
            'type' => $type,
            'device' => (int) $device['id'],
            'pin' => $this->app->crypto->encrypt(ascii_digits($pin)),
            'exp' => $this->app->clock->now() + self::CONFIRM_TTL,
        ]);
        $warn = $type === 'wipe'
            ? '⚠️ <b>تأكيد المسح الكامل</b>' . "\n" . 'سيُمسح كل ما على «' . e($device['name']) . '» ويعود لإعدادات المصنع، ويتوقف التتبع بعده. يبقى الجهاز مقفلاً بحساب Google الخاص بك.'
            : '⚠️ <b>تأكيد حذف البيانات الحساسة</b>' . "\n" . 'ستُحذف بيانات التطبيقات المحددة (واتساب، تيليجرام، المتصفح…) والصور إن سمحت بذلك، ويبقى التتبع يعمل.';
        $this->reply($chatId, $warn . "\n\nالتأكيد صالح دقيقتين.", ['reply_markup' => ['inline_keyboard' => [[
            ['text' => '✅ نعم، نفّذ', 'callback_data' => 'y:' . $nonce],
            ['text' => 'إلغاء', 'callback_data' => 'n:' . $nonce],
        ]]]]);
    }

    private function onCallback(array $q): void
    {
        $chatId = (int) ($q['message']['chat']['id'] ?? 0);
        $data = (string) ($q['data'] ?? '');
        $qid = (string) ($q['id'] ?? '');
        $chat = $this->chat($chatId);
        $tg = $this->app->telegram();
        if ($chat === null) {
            $tg->answerCallback($qid, 'هذه المحادثة غير مربوطة.');
            return;
        }
        try {
            if (preg_match('/^c:(\d+):([a-z]+)$/', $data, $m) && isset(self::ACTIONS[$m[2]])) {
                $device = $this->app->devices()->find((int) $m[1]);
                if ($device === null || $device['state'] !== 'active') {
                    $tg->answerCallback($qid, 'الجهاز غير متاح.');
                    return;
                }
                [$type, $args] = self::ACTIONS[$m[2]];
                $this->send($chat, $device, $type, $args);
                $tg->answerCallback($qid, 'تم الإرسال');
                return;
            }
            if (preg_match('/^d:(\d+)$/', $data, $m)) {
                $device = $this->app->devices()->find((int) $m[1]);
                if ($device !== null && $device['state'] === 'active') {
                    $this->app->db->update('telegram_chats', ['device_id' => (int) $device['id']], 'chat_id = :c', ['c' => $chatId]);
                    $tg->answerCallback($qid, 'تم اختيار ' . $device['name']);
                    $this->reply($chatId, '✅ الجهاز المحدد الآن: <b>' . e($device['name']) . '</b>');
                }
                return;
            }
            if (preg_match('/^([yn]):([A-Z0-9]{10})$/', $data, $m)) {
                $key = 'tg_confirm_' . $chatId;
                $pending = $this->app->settings()->get($key);
                $this->app->settings()->forget($key);
                if (!is_array($pending) || ($pending['nonce'] ?? '') !== $m[2] || (int) $pending['exp'] < $this->app->clock->now()) {
                    $tg->answerCallback($qid, 'انتهت صلاحية هذا التأكيد.');
                    return;
                }
                if ($m[1] === 'n') {
                    $tg->answerCallback($qid, 'أُلغي.');
                    $this->reply($chatId, 'أُلغي الأمر.');
                    return;
                }
                $device = $this->app->devices()->find((int) $pending['device']);
                if ($device === null) {
                    $tg->answerCallback($qid, 'الجهاز غير موجود.');
                    return;
                }
                $this->send($chat, $device, (string) $pending['type'], [], $this->app->crypto->decrypt((string) $pending['pin']));
                $tg->answerCallback($qid, 'تم الإرسال');
                return;
            }
            $tg->answerCallback($qid);
        } catch (\InvalidArgumentException $e) {
            $tg->answerCallback($qid, mb_substr($e->getMessage(), 0, 190));
            $this->reply($chatId, '⚠️ ' . e($e->getMessage()));
        }
    }

    private function listDevices(array $chat, string $title = 'الأجهزة:'): void
    {
        $devices = $this->app->devices()->active();
        if (!$devices) {
            $this->reply((int) $chat['chat_id'], 'لا يوجد جهاز مربوط بعد. أضف الجهاز من لوحة التحكم: ' . e($this->app->url()));
            return;
        }
        $f = $this->app->format();
        $lines = [e($title)];
        $buttons = [];
        foreach ($devices as $d) {
            $sel = (int) $chat['device_id'] === (int) $d['id'] ? ' ✅' : '';
            $lines[] = '• <b>' . e($d['name']) . '</b>' . $sel . ' — آخر اتصال ' . e($f->ago((int) $d['last_seen_at']));
            $buttons[] = [['text' => $d['name'], 'callback_data' => 'd:' . $d['id']]];
        }
        $this->reply((int) $chat['chat_id'], implode("\n", $lines), ['reply_markup' => ['inline_keyboard' => $buttons]]);
    }

    public function statusText(array $device): string
    {
        $f = $this->app->format();
        $s = json_in($device['status_json'] ?? null) ?? [];
        $lines = ['📱 <b>' . e($device['name']) . '</b>'];
        $lines[] = '🛡️ ' . e($this->app->events()->modeName($device['reported_mode'] ?? 'normal')) . (!empty($s['tracking']) ? ' · تتبع مباشر كل ' . (int) $s['tracking'] . ' ث' : '');
        $lines[] = '⏱️ آخر اتصال: ' . e($f->ago((int) $device['last_seen_at']));
        $lines[] = e(Format::battery($device['battery'], $device['charging'])) . ' · 🌐 ' . e(Format::network($device['network'])) . (!empty($s['wifi_ssid']) ? ' (' . e($s['wifi_ssid']) . ')' : '');
        foreach (array_slice((array) ($s['sims'] ?? []), 0, 2) as $sim) {
            if (is_array($sim)) {
                $lines[] = '📶 ' . e(trim(($sim['carrier'] ?? 'شريحة') . ' ' . ($sim['number'] ?? '')));
            }
        }
        if (isset($s['sims']) && !$s['sims']) {
            $lines[] = '📶 لا توجد شريحة';
        }
        if ($device['last_lat'] !== null) {
            $lines[] = '📍 <a href="' . e(Format::mapLink((float) $device['last_lat'], (float) $device['last_lng'])) . '">آخر موقع</a> ' . e(Format::accuracy($device['last_acc'])) . ' · ' . e($f->ago($device['last_loc_t'] ? intdiv((int) $device['last_loc_t'], 1000) : null));
        }
        $checks = [];
        if (array_key_exists('device_owner', $s)) {
            $checks[] = ($s['device_owner'] ? '✅' : '❌') . ' مالك الجهاز';
        }
        if (array_key_exists('location_enabled', $s)) {
            $checks[] = ($s['location_enabled'] ? '✅' : '❌') . ' الموقع';
        }
        if (array_key_exists('reset_token', $s)) {
            $checks[] = ($s['reset_token'] ? '✅' : '⚪') . ' تغيير الرمز عن بُعد';
        }
        if ($checks) {
            $lines[] = implode(' · ', $checks);
        }
        if (!empty($device['app_version'])) {
            $lines[] = '<i>' . e(trim(($device['manufacturer'] ?? '') . ' ' . ($device['model'] ?? ''))) . ' · Android ' . e($device['android'] ?? '?') . ' · التطبيق ' . e($device['app_version']) . '</i>';
        }
        return implode("\n", $lines);
    }

    public function helpText(): string
    {
        return implode("\n", [
            '🛡️ <b>MADIX Guard — قائمة الأوامر</b>',
            '',
            '<b>المعلومات</b>',
            '/status — حالة الجهاز: آخر اتصال والبطارية والشبكة والشريحة',
            '/where — الموقع الآن (يرسل آخر موقع معروف فوراً ويطلب موقعاً جديداً)',
            '/history — المسار على الخريطة في لوحة التحكم',
            '/info — الشبكة والشريحة والأبراج وشبكات الواي فاي القريبة',
            '',
            '<b>التتبع</b>',
            '/track 30 — تتبع مباشر كل 30 ثانية · /track off للإيقاف',
            '/sync — مزامنة فورية',
            '',
            '<b>التحكم</b>',
            '/alarm 60 — صفارة بأعلى صوت لمدة 60 ثانية حتى لو كان صامتاً · /alarm off',
            '/lock — قفل الشاشة فوراً',
            '/message النص — رسالة على شاشة القفل (مع رقم التواصل من الإعدادات)',
            '/photo — صورة من الكاميرا الأمامية · /photo back للخلفية',
            '',
            '<b>الأوضاع</b>',
            '/silent — وضع السرقة الصامت: تتبع مكثف بلا أي إشارة للسارق',
            '/lost — وضع السرقة الظاهر: شاشة «هذا الجوال مسروق» وقفل كامل',
            '/guard on — وضع الحراسة: تنبيه فوري إذا تحرك الجوال · /guard off',
            '/normal — العودة للوضع العادي',
            '',
            '<b>أوامر الخطر (تحتاج رمز المالك)</b>',
            '/passcode رمز-المالك الرمز-الجديد — تغيير رمز قفل الشاشة',
            '/wipedata رمز-المالك — حذف البيانات الحساسة مع بقاء التتبع',
            '/wipe رمز-المالك — مسح كامل للجهاز (يتوقف التتبع بعده)',
            '',
            '<b>أخرى</b>',
            '/devices — الأجهزة · /cancel — إلغاء الأوامر المعلقة',
            '/panel — رابط لوحة التحكم · /unlink — إلغاء ربط هذه المحادثة · /help — هذه القائمة',
            '',
            '<i>الرسائل التي فيها رمز المالك تُحذف من المحادثة تلقائياً. أوامر SMS في لوحة التحكم ← قائمة الأوامر.</i>',
        ]);
    }

    /** @return array<string, mixed>|null */
    private function chat(int $chatId): ?array
    {
        return $chatId === 0 ? null : $this->app->db->one('SELECT * FROM telegram_chats WHERE chat_id = ?', [$chatId]);
    }

    /** @return array<string, mixed>|null */
    private function deviceFor(array $chat): ?array
    {
        if (!empty($chat['device_id'])) {
            $d = $this->app->devices()->find((int) $chat['device_id']);
            if ($d !== null && $d['state'] === 'active') {
                return $d;
            }
        }
        $active = $this->app->devices()->active();
        return count($active) === 1 ? $active[0] : null;
    }

    private function consumeLinkCode(string $code): bool
    {
        $link = $this->app->settings()->get('telegram_link');
        if (!is_array($link) || (int) ($link['exp'] ?? 0) < $this->app->clock->now()) {
            return false;
        }
        if (!hash_equals((string) $link['hash'], hash('sha256', Crypto::normalizeCode($code)))) {
            return false;
        }
        $this->app->settings()->forget('telegram_link');
        return true;
    }

    private function deny(int $chatId): void
    {
        if ($this->app->rateLimit()->hit('tg_deny:' . $chatId, 1, 3600)) {
            $this->reply($chatId, 'هذا بوت خاص بنظام MADIX Guard. لربط محادثتك افتح لوحة التحكم ← الإعدادات ← تيليجرام.');
        }
    }

    private function forget(int $chatId, int $messageId): void
    {
        if ($messageId > 0) {
            $this->app->telegram()->deleteMessage($chatId, $messageId);
        }
    }

    private function reply(int $chatId, string $html, array $extra = []): void
    {
        $this->app->telegram()->sendMessage($chatId, $html, $extra);
    }
}
