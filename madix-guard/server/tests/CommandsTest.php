<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\Services\Commands;

final class CommandsTest extends TestCase
{
    public function testValidation(): void
    {
        $this->assertSame(['interval' => 0], Commands::validate('track', ['interval' => 'off']));
        $this->assertSame(['interval' => 30], Commands::validate('track', ['interval' => '٣٠']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('track', ['interval' => 5]));
        $this->assertSame(['stop' => true], Commands::validate('alarm', ['stop' => true]));
        $this->assertSame(['seconds' => 60], Commands::validate('alarm', []));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('alarm', ['seconds' => 601]));
        $this->assertSame(['text' => 'مسروق', 'number' => '+970599000000'], Commands::validate('message', ['text' => ' مسروق ', 'number' => '+970599000000']));
        $this->assertSame(['clear' => true], Commands::validate('message', ['clear' => true]));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('message', ['text' => str_repeat('a', 201)]));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('message', ['text' => 'x', 'number' => 'abc']));
        $this->assertSame(['mode' => 'lost'], Commands::validate('mode', ['mode' => 'lost']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('mode', ['mode' => 'party']));
        $this->assertSame(['camera' => 'back'], Commands::validate('photo', ['camera' => 'back']));
        $this->assertSame(['new' => '1357'], Commands::validate('passcode', ['new' => '١٣٥٧']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('passcode', ['new' => '12a']));
        $this->assertThrows(\InvalidArgumentException::class, fn () => Commands::validate('reboot', []));
    }

    public function testDangerousCommandsNeedTheOwnerPin(): void
    {
        $phone = Phone::paired($this->app);
        $device = $this->app->devices()->find($phone->id);
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->commands()->enqueue($device, 'wipe', [], 'panel'), 'رمز المالك');

        $this->app->pins()->set('owner_pin', '482913');
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->commands()->enqueue($device, 'wipe', [], 'panel', 'u1', '000000'), 'غير صحيح');
        $id = $this->app->commands()->enqueue($device, 'wipe', [], 'panel', 'u1', '٤٨٢٩١٣');

        $cmd = $phone->sync()['commands'][0];
        $this->assertSame($id, $cmd['id']);
        $this->assertSame(['pin' => '482913'], $cmd['args'], 'the phone receives the PIN to check it again');
        $stored = (string) $this->app->db->value('SELECT args_enc FROM commands WHERE id = ?', [$id]);
        $this->assertNotContains('482913', $stored, 'stored encrypted');
        $history = $this->app->commands()->history($phone->id);
        $this->assertFalse(isset($history[0]['args']['pin']), 'history never shows the PIN');
        $audit = json_encode($this->app->audit()->recent());
        $this->assertNotContains('482913', (string) $audit);
    }

    public function testPinGuessingIsThrottled(): void
    {
        $phone = Phone::paired($this->app);
        $device = $this->app->devices()->find($phone->id);
        $this->app->pins()->set('owner_pin', '482913');
        for ($i = 0; $i < 5; $i++) {
            try {
                $this->app->commands()->enqueue($device, 'wipe_data', [], 'telegram', '77', '111111');
            } catch (\InvalidArgumentException) {
            }
        }
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->commands()->enqueue($device, 'wipe_data', [], 'telegram', '77', '482913'), 'محاولات كثيرة');
        $this->app->clock->advance(901);
        $this->assertTrue($this->app->commands()->enqueue($device, 'wipe_data', [], 'telegram', '77', '482913') > 0);
    }

    public function testPinRules(): void
    {
        $pins = $this->app->pins();
        $this->assertThrows(\InvalidArgumentException::class, fn () => $pins->set('owner_pin', '12345'));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $pins->set('owner_pin', '123456'));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $pins->set('owner_pin', '777777'));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $pins->set('sms_code', '12a4'));
        $pins->set('sms_code', '7391');
        $this->assertTrue($pins->verify('sms_code', '7391'));
        $this->assertFalse($pins->verify('sms_code', '7392'));
        $this->assertFalse($pins->verify('owner_pin', '7391'));
    }

    public function testCommandsNeedAnActiveDeviceAndCanBeCancelled(): void
    {
        $id = $this->app->devices()->create('pending');
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->commands()->enqueue($this->app->devices()->find($id), 'lock', [], 'panel'), 'غير مربوط');
        $phone = Phone::paired($this->app);
        $device = $this->app->devices()->find($phone->id);
        $this->app->commands()->enqueue($device, 'lock', [], 'panel');
        $this->app->commands()->enqueue($device, 'locate', [], 'panel');
        $this->assertSame(2, $this->app->commands()->cancelPending($phone->id));
        $this->assertSame([], $phone->sync()['commands']);
    }

    public function testFailedResultIsReportedToTheAskingChat(): void
    {
        $this->app->settings()->setSecret('telegram_token', '123456:' . str_repeat('A', 35));
        $this->app->db->insert('telegram_chats', ['chat_id' => 555, 'linked_at' => Env::T0]);
        $phone = Phone::paired($this->app);
        $device = $this->app->devices()->find($phone->id);
        $id = $this->app->commands()->enqueue($device, 'photo', [], 'telegram', '555');
        $phone->sync();
        $this->http->reset();
        $phone->sync(['acks' => [['id' => $id, 'status' => 'failed', 'result' => ['error' => 'camera_failed']]]]);
        $sent = $this->http->telegram('sendMessage');
        $this->assertCount(1, $sent);
        $this->assertSame(555, $sent[0]['chat_id']);
        $this->assertContains('تعذّر تنفيذ «التقاط صورة»', $sent[0]['text']);
        $this->assertContains('تعذّر فتح الكاميرا', $sent[0]['text']);
    }

    public function testLocateResultSendsAPin(): void
    {
        $this->app->settings()->setSecret('telegram_token', '123456:' . str_repeat('A', 35));
        $this->app->db->insert('telegram_chats', ['chat_id' => 555, 'linked_at' => Env::T0]);
        $phone = Phone::paired($this->app);
        $id = $this->app->commands()->enqueue($this->app->devices()->find($phone->id), 'locate', [], 'telegram', '555');
        $phone->sync();
        $this->http->reset();
        $phone->sync(['acks' => [['id' => $id, 'status' => 'done', 'result' => ['lat' => 31.5, 'lng' => 34.46, 'acc' => 8, 'prov' => 'gps', 't' => Env::T0 * 1000]]]]);
        $loc = $this->http->telegram('sendLocation');
        $this->assertCount(1, $loc);
        $this->assertSame(31.5, $loc[0]['latitude']);
        $this->assertContains('±8 م', $this->http->texts());
        $this->assertContains('maps.google.com/?q=31.500000,34.460000', $this->http->texts());
    }
}
