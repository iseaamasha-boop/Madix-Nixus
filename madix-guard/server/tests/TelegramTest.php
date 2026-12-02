<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\Core\Request;
use Guard\Services\TelegramBot;

final class TelegramTest extends TestCase
{
    private const TOKEN = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw0';
    private int $update = 1;

    public function setUp(): void
    {
        parent::setUp();
        $this->app->bot()->setup(self::TOKEN);
        $this->http->reset();
    }

    private function message(int $chat, string $text, int $messageId = 10): void
    {
        $this->app->bot()->handle(['update_id' => $this->update++, 'message' => [
            'message_id' => $messageId, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat, 'first_name' => 'Owner'], 'text' => $text,
        ]]);
    }

    private function press(int $chat, string $data): void
    {
        $this->app->bot()->handle(['update_id' => $this->update++, 'callback_query' => [
            'id' => 'cb' . $this->update, 'data' => $data, 'message' => ['message_id' => 50, 'chat' => ['id' => $chat, 'type' => 'private']],
        ]]);
    }

    private function link(int $chat = 555): void
    {
        $this->message($chat, '/start ' . $this->app->bot()->newLinkCode());
        $this->http->reset();
    }

    public function testSetupSetsWebhookAndArabicMenu(): void
    {
        [$app, $http] = Env::app();
        $res = $app->bot()->setup(self::TOKEN);
        $this->assertSame('madix_guard_test_bot', $res['username']);
        $hook = $http->telegram('setWebhook')[0];
        $this->assertSame('https://so.madix.org/telegram/webhook', $hook['url']);
        $this->assertTrue(strlen($hook['secret_token']) >= 32);
        $menu = $http->telegram('setMyCommands')[0]['commands'];
        $this->assertCount(count(TelegramBot::MENU), $menu);
        foreach ($menu as $c) {
            $this->assertTrue((bool) preg_match('/^[a-z]{2,32}$/', $c['command']), $c['command']);
            $len = mb_strlen($c['description']);
            $this->assertTrue($len >= 3 && $len <= 256, $c['command']);
        }
        $this->assertSame(self::TOKEN, $app->telegram()->token());
        $this->assertNotContains(self::TOKEN, (string) $app->db->value("SELECT v FROM settings WHERE k = 'telegram_token'"), 'token stored encrypted');
        $this->assertThrows(\InvalidArgumentException::class, fn () => $app->bot()->setup('not-a-token'));
    }

    public function testWebhookChecksTheSecret(): void
    {
        $secret = $this->app->settings()->secret(TelegramBot::WEBHOOK_SECRET_KEY);
        $body = json_encode(['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => 9, 'type' => 'private'], 'text' => '/help']]);
        $bad = Phone::kernel($this->app, new Request('POST', '/telegram/webhook', '', ['x-telegram-bot-api-secret-token' => 'wrong'], (string) $body));
        $this->assertSame(403, $bad->status);
        $this->assertSame([], $this->http->telegram('sendMessage'));
        $ok = Phone::kernel($this->app, new Request('POST', '/telegram/webhook', '', ['x-telegram-bot-api-secret-token' => (string) $secret], (string) $body));
        $this->assertSame(200, $ok->status);
        $this->assertContains('بوت خاص', $this->http->texts(), 'unlinked chat gets the private-bot notice');
    }

    public function testLinkingNeedsTheOneTimeCode(): void
    {
        $code = $this->app->bot()->newLinkCode();
        $this->message(555, '/start WRONGCODE');
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM telegram_chats'));
        $this->message(555, '/start ' . $code);
        $this->assertSame(1, (int) $this->app->db->value('SELECT COUNT(*) FROM telegram_chats WHERE chat_id = 555'));
        $this->assertContains('تم ربط هذه المحادثة', $this->http->texts());
        $this->assertContains('/where', $this->http->texts(), 'welcome includes the commands list');
        $this->message(666, '/start ' . $code);
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM telegram_chats WHERE chat_id = 666'), 'code works once');
        $code2 = $this->app->bot()->newLinkCode();
        $this->app->clock->advance(901);
        $this->message(777, '/start ' . $code2);
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM telegram_chats WHERE chat_id = 777'), 'code expires');
    }

    public function testStrangersCannotCommand(): void
    {
        $phone = Phone::paired($this->app);
        $this->message(999, '/alarm 60');
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM commands'));
        $this->http->reset();
        $this->message(999, '/lock');
        $this->assertSame([], $this->http->telegram('sendMessage'), 'the notice is not repeated');
        $this->assertSame([], $phone->sync()['commands']);
    }

    public function testCommandsFromTheOwnerReachThePhone(): void
    {
        $this->link();
        $phone = Phone::paired($this->app);
        $this->message(555, '/alarm 45');
        $this->message(555, '/track off');
        $this->message(555, '/photo back');
        $this->message(555, '/silent');
        $this->message(555, '/guard off');
        $this->message(555, '/message هذا الجوال مسروق');
        $cmds = $phone->sync()['commands'];
        $this->assertSame(['alarm', 'track', 'photo', 'mode', 'mode', 'message'], array_column($cmds, 'type'));
        $this->assertSame(['seconds' => 45], $cmds[0]['args']);
        $this->assertSame(['interval' => 0], $cmds[1]['args']);
        $this->assertSame(['camera' => 'back'], $cmds[2]['args']);
        $this->assertSame(['mode' => 'silent'], $cmds[3]['args']);
        $this->assertSame(['mode' => 'normal'], $cmds[4]['args']);
        $this->assertSame('هذا الجوال مسروق', $cmds[5]['args']['text']);
        $this->assertContains('⏳ أُرسل أمر «الصفارة»', $this->http->texts());
        $this->assertContains('دقيقة كحد أقصى', $this->http->texts(), 'tells how long it may take without Firebase');
    }

    public function testWhereSendsLastKnownPlaceAndAsksForANewOne(): void
    {
        $this->link();
        $phone = Phone::paired($this->app);
        $phone->sync(['locations' => [['seq' => 1, 't' => Env::T0 * 1000, 'lat' => 31.52, 'lng' => 34.45, 'acc' => 20]]]);
        $this->app->clock->advance(600);
        $this->message(555, '/where');
        $this->assertSame(31.52, $this->http->telegram('sendLocation')[0]['latitude']);
        $this->assertContains('آخر موقع معروف', $this->http->texts());
        $this->assertContains('منذ 10 دقائق', $this->http->texts());
        $this->assertSame('locate', $phone->sync()['commands'][0]['type']);
    }

    public function testStatusAndHelp(): void
    {
        $this->link();
        $phone = Phone::paired($this->app);
        $phone->sync(['status' => ['battery' => 77, 'charging' => true, 'network' => 'wifi', 'wifi_ssid' => 'Home<b>', 'mode' => 'normal', 'device_owner' => true, 'location_enabled' => true]]);
        $this->message(555, '/status');
        $t = $this->http->texts();
        $this->assertContains('⚡ 77%', $t);
        $this->assertContains('Home&lt;b&gt;', $t, 'device text is escaped');
        $this->assertContains('✅ مالك الجهاز', $t);
        $this->message(555, '/help');
        foreach (TelegramBot::MENU as [$cmd]) {
            $this->assertContains('/' . $cmd, $this->http->texts(), 'help lists /' . $cmd);
        }
    }

    public function testWipeNeedsPinAndConfirmationAndHidesThePin(): void
    {
        $this->link();
        $this->app->pins()->set('owner_pin', '482913');
        $phone = Phone::paired($this->app);
        $this->message(555, '/wipe 111111', 41);
        $this->assertContains('رمز المالك غير صحيح', $this->http->texts());
        $this->assertSame(41, $this->http->telegram('deleteMessage')[0]['message_id'], 'message with a PIN is deleted');

        $this->http->reset();
        $this->message(555, '/wipe 482913', 42);
        $this->assertContains('تأكيد المسح الكامل', $this->http->texts());
        $this->assertSame([], $phone->sync()['commands'], 'nothing before confirmation');
        $buttons = $this->http->telegram('sendMessage')[0]['reply_markup']['inline_keyboard'][0];
        $yes = $buttons[0]['callback_data'];
        $this->press(555, $yes);
        $cmds = $phone->sync()['commands'];
        $this->assertSame('wipe', $cmds[0]['type']);
        $this->assertSame('482913', $cmds[0]['args']['pin']);
        $this->press(555, $yes);
        $this->assertCount(1, $this->app->db->all("SELECT id FROM commands WHERE type = 'wipe'"), 'a confirmation works once');
    }

    public function testConfirmationExpires(): void
    {
        $this->link();
        $this->app->pins()->set('owner_pin', '482913');
        Phone::paired($this->app);
        $this->http->reset();
        $this->message(555, '/wipedata 482913');
        $yes = $this->http->telegram('sendMessage')[0]['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->app->clock->advance(121);
        $this->press(555, $yes);
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM commands'));
    }

    public function testQuickButtonsAndDeviceChoice(): void
    {
        $this->link();
        $a = Phone::paired($this->app, 'A');
        $b = Phone::paired($this->app, 'B');
        $this->message(555, '/lock');
        $this->assertContains('اختر الجهاز أولاً', $this->http->texts());
        $this->press(555, 'd:' . $b->id);
        $this->message(555, '/lock');
        $this->assertSame([], $a->sync()['commands']);
        $this->assertSame('lock', $b->sync()['commands'][0]['type']);
        $this->press(555, 'c:' . $a->id . ':locate');
        $this->assertSame('locate', $a->sync()['commands'][0]['type']);
        $this->press(555, 'c:' . $a->id . ':evil');
        $this->assertSame([], $a->sync()['commands']);
        $this->assertTrue(count($this->http->telegram('answerCallbackQuery')) >= 3);
    }

    public function testPasscodeCommand(): void
    {
        $this->link();
        $this->app->pins()->set('owner_pin', '482913');
        $phone = Phone::paired($this->app);
        $this->message(555, '/passcode 482913 2468', 70);
        $this->assertSame(70, $this->http->telegram('deleteMessage')[0]['message_id']);
        $cmd = $phone->sync()['commands'][0];
        $this->assertSame('passcode', $cmd['type']);
        $this->assertSame(['new' => '2468', 'pin' => '482913'], $cmd['args']);
    }

    public function testEventsBecomeAlertsWithButtons(): void
    {
        $this->link();
        $phone = Phone::paired($this->app);
        $this->http->reset();
        $phone->sync([
            'locations' => [['seq' => 1, 't' => Env::T0 * 1000, 'lat' => 31.5, 'lng' => 34.4, 'acc' => 9]],
            'events' => [
                ['seq' => 1, 't' => Env::T0 * 1000, 'type' => 'sim_changed', 'data' => ['old' => [['carrier' => 'Jawwal']], 'new' => [['carrier' => 'Ooredoo', 'number' => '+970560000000', 'mcc' => '425', 'mnc' => '06']]]],
                ['seq' => 2, 't' => Env::T0 * 1000, 'type' => 'unlock_failed', 'data' => ['count' => 3]],
                ['seq' => 3, 't' => Env::T0 * 1000, 'type' => 'app_started', 'data' => []],
                ['seq' => 4, 't' => Env::T0 * 1000, 'type' => 'wifi_connected', 'data' => ['ssid' => 'Cafe']],
            ],
        ]);
        $sent = $this->http->telegram('sendMessage');
        $this->assertCount(2, $sent, 'app_started and wifi in normal mode are quiet');
        $this->assertContains('تغيّرت الشريحة', $sent[0]['text']);
        $this->assertContains('+970560000000', $sent[0]['text']);
        $this->assertContains('maps.google.com/?q=31.500000,34.400000', $sent[0]['text']);
        $this->assertContains('المحاولة 3', $sent[1]['text']);
        $this->assertSame('c:' . $phone->id . ':locate', $sent[0]['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        $this->http->reset();
        $phone->sync(['status' => ['mode' => 'silent'], 'events' => [['seq' => 5, 't' => Env::T0 * 1000, 'type' => 'wifi_connected', 'data' => ['ssid' => 'Cafe']]]]);
        $this->assertContains('Cafe', $this->http->texts(), 'in silent mode the Wi-Fi name is reported');
    }

    public function testUnlinkStopsAlerts(): void
    {
        $this->link();
        $phone = Phone::paired($this->app);
        $this->message(555, '/unlink');
        $this->http->reset();
        $phone->sync(['events' => [['seq' => 1, 't' => Env::T0 * 1000, 'type' => 'guard_motion', 'data' => []]]]);
        $this->assertSame([], $this->http->telegram('sendMessage'));
    }

    public function testDuplicateUpdatesAreIgnored(): void
    {
        $this->link();
        Phone::paired($this->app);
        $u = ['update_id' => 5000, 'message' => ['message_id' => 1, 'chat' => ['id' => 555, 'type' => 'private'], 'text' => '/lock']];
        $this->app->bot()->handle($u);
        $this->app->bot()->handle($u);
        $this->assertSame(1, (int) $this->app->db->value('SELECT COUNT(*) FROM commands'));
    }
}
