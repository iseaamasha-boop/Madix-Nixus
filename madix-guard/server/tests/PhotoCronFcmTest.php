<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\Core\HttpResponse;
use Guard\Services\Fcm;

final class PhotoCronFcmTest extends TestCase
{
    private function linkTelegram(): void
    {
        $this->app->settings()->setSecret('telegram_token', '123456:' . str_repeat('A', 35));
        $this->app->db->insert('telegram_chats', ['chat_id' => 555, 'linked_at' => Env::T0]);
    }

    public function testIntruderPhotoIsStoredAndSent(): void
    {
        $this->linkTelegram();
        $phone = Phone::paired($this->app);
        $jpeg = Phone::jpeg();
        $res = $phone->photo($jpeg, 'cmd=0&cam=front&t=' . (Env::T0 * 1000) . '&reason=intruder');
        $this->assertSame(200, $res['_status']);
        $this->assertTrue($res['ok']);
        $row = $this->app->photos()->find($res['photo_id']);
        $this->assertSame('intruder', $row['reason']);
        $this->assertSame(hash('sha256', $jpeg), $row['sha256']);
        $this->assertSame($jpeg, file_get_contents($this->app->photos()->file($row)));
        $sent = $this->http->telegram('sendPhoto');
        $this->assertCount(1, $sent);
        $this->assertContains('حاول فتح قفل الجوال', $sent[0]['caption']);
        $this->assertTrue($sent[0]['photo'] instanceof \CURLFile);
    }

    public function testPhotoValidation(): void
    {
        $phone = Phone::paired($this->app);
        $this->assertSame(415, $phone->photo(str_repeat('x', 500), 'cam=front')['_status']);
        $this->assertSame(413, $phone->photo("\xFF\xD8\xFF" . 'x', 'cam=front')['_status']);
        $req = $phone->request('photo', Phone::jpeg(), 'cam=front', [], 'image/png');
        $this->assertSame(415, Phone::kernel($this->app, $req)->status);
        $this->assertSame(0, (int) $this->app->db->value('SELECT COUNT(*) FROM photos'));
    }

    public function testCommandPhotoGoesBackToTheAskingChat(): void
    {
        $this->linkTelegram();
        $this->app->db->insert('telegram_chats', ['chat_id' => 777, 'linked_at' => Env::T0]);
        $phone = Phone::paired($this->app);
        $id = $this->app->commands()->enqueue($this->app->devices()->find($phone->id), 'photo', ['camera' => 'back'], 'telegram', '777');
        $this->http->reset();
        $phone->photo(Phone::jpeg(), 'cmd=' . $id . '&cam=back&reason=command');
        $sent = $this->http->telegram('sendPhoto');
        $this->assertCount(1, $sent);
        $this->assertSame('777', $sent[0]['chat_id']);
    }

    public function testStaleDeviceAlertAndReturn(): void
    {
        $this->linkTelegram();
        $phone = Phone::paired($this->app);
        $phone->sync();
        $this->app->clock->advance(5 * 3600);
        $this->assertSame([], $this->app->cron()->run()['stale']);
        $this->app->clock->advance(3600 + 1);
        $this->http->reset();
        $this->assertSame([$phone->id], $this->app->cron()->run()['stale']);
        $this->assertContains('لم يتصل بالخادم منذ 6 ساعات', $this->http->texts());
        $this->assertSame([], $this->app->cron()->run()['stale'], 'alerted once');
        $this->http->reset();
        $phone->sync();
        $this->assertContains('عاد الجهاز للاتصال بعد غياب 6 ساعات', $this->http->texts());
    }

    public function testStolenModeIsWatchedClosely(): void
    {
        $this->linkTelegram();
        $phone = Phone::paired($this->app);
        $phone->sync(['status' => ['mode' => 'silent']]);
        $this->app->clock->advance(901);
        $this->assertSame([$phone->id], $this->app->cron()->run()['stale']);
    }

    public function testRetentionAndCleanup(): void
    {
        $phone = Phone::paired($this->app);
        $phone->sync([
            'locations' => [['seq' => 1, 't' => (Env::T0 - 100 * 86400) * 1000, 'lat' => 31, 'lng' => 34], ['seq' => 2, 't' => Env::T0 * 1000, 'lat' => 31, 'lng' => 34]],
            'events' => [['seq' => 1, 't' => (Env::T0 - 100 * 86400) * 1000, 'type' => 'boot', 'data' => []]],
        ]);
        $out = $this->app->cron()->run();
        $this->assertSame(1, $out['retention']['locations']);
        $this->assertSame(1, $out['retention']['events']);
        $this->assertSame(1, $this->app->locations()->count($phone->id));
        $this->assertFalse(isset($this->app->cron()->run()['retention']), 'retention runs hourly');
        $this->app->clock->advance(901);
        $this->assertTrue($this->app->cron()->run()['nonces'] > 0);
    }

    public function testFcmJwtAndPush(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        $pub = openssl_pkey_get_details($key)['key'];
        $sa = ['type' => 'service_account', 'project_id' => 'madix-guard', 'private_key' => $pem, 'client_email' => 'guard@madix-guard.iam.gserviceaccount.com', 'token_uri' => 'https://oauth2.googleapis.com/token'];

        $jwt = Fcm::jwt($sa, Env::T0);
        [$h, $c, $s] = explode('.', $jwt);
        $dec = static fn (string $x) => base64_decode(strtr($x, '-_', '+/') . str_repeat('=', (4 - strlen($x) % 4) % 4));
        $this->assertSame(1, openssl_verify("$h.$c", $dec($s), $pub, OPENSSL_ALGO_SHA256), 'JWT signature verifies with the public key');
        $claims = json_decode($dec($c), true);
        $this->assertSame('https://www.googleapis.com/auth/firebase.messaging', $claims['scope']);
        $this->assertSame(Env::T0 + 3600, $claims['exp']);

        $this->app->fcm()->save(['api_key' => 'AIzaSyD-abcdefghijklmnopqrstuvwxyz12345', 'app_id' => '1:123456789012:android:abcdef0123456789', 'project_id' => 'madix-guard', 'sender_id' => '123456789012'], json_encode($sa));
        $this->assertTrue($this->app->fcm()->configured());
        $this->http->on('#oauth2.googleapis.com/token#', fn () => new HttpResponse(200, '{"access_token":"ya29.test","expires_in":3599}'));
        $this->http->on('#fcm.googleapis.com#', fn () => new HttpResponse(200, '{"name":"projects/madix-guard/messages/1"}'));

        $phone = Phone::paired($this->app);
        $cfg = $phone->sync(['status' => ['fcm_token' => 'tok-123']])['config'];
        $this->assertSame('madix-guard', $cfg['firebase']['project_id']);
        $this->http->reset();
        $this->app->commands()->enqueue($this->app->devices()->find($phone->id), 'locate', [], 'panel');
        $this->app->runDeferred();
        $push = array_values(array_filter($this->http->requests, fn ($r) => str_contains($r['url'], 'fcm.googleapis.com')));
        $this->assertCount(1, $push);
        $this->assertSame('Bearer ya29.test', $push[0]['headers']['Authorization']);
        $msg = json_decode($push[0]['body'], true)['message'];
        $this->assertSame('tok-123', $msg['token']);
        $this->assertSame(['t' => 'sync'], $msg['data']);
        $this->assertSame('HIGH', $msg['android']['priority']);

        // Token cached; an unregistered phone token is dropped.
        $this->http->reset();
        $this->http->on('#fcm.googleapis.com#', fn () => new HttpResponse(404, '{"error":{"status":"NOT_FOUND","details":[{"errorCode":"UNREGISTERED"}]}}'));
        $this->app->commands()->enqueue($this->app->devices()->find($phone->id), 'locate', [], 'panel');
        $this->app->runDeferred();
        $this->assertCount(0, array_filter($this->http->requests, fn ($r) => str_contains($r['url'], 'oauth2')));
        $this->assertNull($this->app->devices()->find($phone->id)['fcm_token']);

        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->fcm()->save(['api_key' => 'x', 'app_id' => 'y', 'project_id' => 'z', 'sender_id' => '1'], null));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->fcm()->save(['api_key' => 'AIzaSyD-abcdefghijklmnopqrstuvwxyz12345', 'app_id' => '1:123456789012:android:abcdef0123456789', 'project_id' => 'other-project', 'sender_id' => '123456789012'], json_encode($sa)));
    }

    public function testHealthAndUnknownRoutes(): void
    {
        $res = Phone::kernel($this->app, new \Guard\Core\Request('GET', '/health'));
        $this->assertSame(200, $res->status);
        $this->assertSame('madix-guard', json_decode($res->body, true)['service']);
        $this->assertSame('nosniff', $res->header('X-Content-Type-Options'));
        $res = Phone::kernel($this->app, new \Guard\Core\Request('GET', '/api/v1/nothing'));
        $this->assertSame(404, $res->status);
        $res = Phone::kernel($this->app, new \Guard\Core\Request('GET', '/api/v1/sync'));
        $this->assertSame(405, $res->status);
    }
}
