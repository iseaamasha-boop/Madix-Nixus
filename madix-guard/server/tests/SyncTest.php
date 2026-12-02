<?php
declare(strict_types=1);

namespace Guard\Tests;

final class SyncTest extends TestCase
{
    private function loc(int $seq, int $tOffset, float $lat = 31.501234, float $lng = 34.466789, string $src = 'periodic'): array
    {
        return ['seq' => $seq, 't' => (Env::T0 + $tOffset) * 1000, 'lat' => $lat, 'lng' => $lng, 'acc' => 12.5, 'alt' => 40, 'spd' => 1.2, 'brg' => 90, 'prov' => 'gps', 'src' => $src, 'bat' => 54];
    }

    public function testSignedSyncStoresBatchesOnceAndAcks(): void
    {
        $phone = Phone::paired($this->app);
        $payload = [
            'status' => ['battery' => 54, 'charging' => false, 'network' => 'mobile', 'mode' => 'normal', 'device_owner' => true, 'sims' => [['slot' => 0, 'carrier' => 'Jawwal', 'mcc' => '425', 'mnc' => '05', 'sub_id' => 3]]],
            'locations' => [$this->loc(1, -120), $this->loc(2, -60), $this->loc(3, -1, 31.6, 34.5)],
            'events' => [['seq' => 1, 't' => (Env::T0 - 30) * 1000, 'type' => 'app_started', 'data' => ['version' => '1.0.0']]],
        ];
        $res = $phone->sync($payload);
        $this->assertSame(200, $res['_status']);
        $this->assertTrue($res['_signed'], 'response is signed for this request');
        $this->assertSame(['locations' => 3, 'events' => 1], $res['ack']);
        $this->assertSame([], $res['commands']);
        $this->assertSame(3, $this->app->locations()->count($phone->id));

        // The same batch again (phone did not get the answer): stored once.
        $res = $phone->sync($payload);
        $this->assertSame(['locations' => 3, 'events' => 1], $res['ack']);
        $this->assertSame(3, $this->app->locations()->count($phone->id));

        $d = $this->app->devices()->find($phone->id);
        $this->assertSame(54, (int) $d['battery']);
        $this->assertSame('mobile', $d['network']);
        $this->assertSame('normal', $d['reported_mode']);
        $this->assertSame(31.6, (float) $d['last_lat']);
        $status = json_decode($d['status_json'], true);
        $this->assertSame('Jawwal', $status['sims'][0]['carrier']);
        $this->assertTrue($status['device_owner']);

        // Empty sync still answers the last acks.
        $this->assertSame(['locations' => 3, 'events' => 1], $phone->sync()['ack']);
    }

    public function testInvalidPointsAreAckedButNotStored(): void
    {
        $phone = Phone::paired($this->app);
        $res = $phone->sync(['locations' => [
            ['seq' => 1, 't' => Env::T0 * 1000, 'lat' => 95, 'lng' => 34],
            ['seq' => 2, 't' => Env::T0 * 1000, 'lat' => 0, 'lng' => 0],
            ['seq' => 3, 'lat' => 31, 'lng' => 34],
            $this->loc(4, 0),
        ], 'events' => [['seq' => 1, 't' => 1, 'type' => 'unknown_thing']]]);
        $this->assertSame(['locations' => 4, 'events' => 1], $res['ack']);
        $this->assertSame(1, $this->app->locations()->count($phone->id));
        $this->assertSame([], $this->app->events()->recent($phone->id));
    }

    public function testNewStreamAfterReinstallIsKeptApart(): void
    {
        $phone = Phone::paired($this->app);
        $phone->sync(['locations' => [$this->loc(1, -10), $this->loc(2, -5)]]);
        $phone->stream = 99;
        $res = $phone->sync(['locations' => [$this->loc(1, 0)]]);
        $this->assertSame(1, $res['ack']['locations']);
        $this->assertSame(3, $this->app->locations()->count($phone->id));
    }

    public function testAuthenticationFailures(): void
    {
        $phone = Phone::paired($this->app);
        $this->assertSame('bad_signature', $phone->sync([], 0, ['secret' => random_bytes(32)])['error']);
        $skew = $phone->sync([], 0, ['time' => Env::T0 - 301]);
        $this->assertSame('clock_skew', $skew['error']);
        $this->assertSame(Env::T0, $skew['server_time']);
        $this->assertTrue($phone->sync([], 0, ['time' => Env::T0 - 299])['ok']);
        $this->assertSame('unknown_device', $phone->sync([], 0, ['device' => 999])['error']);
        $this->assertSame('bad_signature', $phone->sync([], 0, ['nonce' => 'short'])['error']);

        $first = $phone->sync([], 0, ['nonce' => 'fixed-nonce-1234567']);
        $this->assertTrue($first['ok']);
        $replay = $phone->sync([], 0, ['nonce' => 'fixed-nonce-1234567']);
        $this->assertSame('replay', $replay['error']);
        $this->assertSame(401, $replay['_status']);

        // Tampered body with the original signature.
        $req = $phone->request('sync', '{"stream":4815162342}');
        $req->body = '{"stream":4815162342,"status":{"mode":"lost"}}';
        $resp = Phone::kernel($this->app, $req);
        $this->assertSame(401, $resp->status);
    }

    public function testFailedSignaturesAreThrottled(): void
    {
        $phone = Phone::paired($this->app);
        for ($i = 0; $i < 30; $i++) {
            $phone->sync([], 0, ['secret' => 'x']);
        }
        $this->assertSame('rate_limited', $phone->sync()['error']);
        $this->app->clock->advance(601);
        $this->assertTrue($phone->sync()['ok']);
    }

    public function testCommandsAreDeliveredResentAndAcked(): void
    {
        $phone = Phone::paired($this->app);
        $device = $this->app->devices()->find($phone->id);
        $id = $this->app->commands()->enqueue($device, 'alarm', ['seconds' => 30], 'panel');

        $res = $phone->sync();
        $this->assertCount(1, $res['commands']);
        $this->assertSame($id, $res['commands'][0]['id']);
        $this->assertSame('alarm', $res['commands'][0]['type']);
        $this->assertSame(['seconds' => 30], $res['commands'][0]['args']);
        $this->assertSame(Env::T0 + 900, $res['commands'][0]['expires']);

        $this->assertSame([], $phone->sync()['commands'], 'not resent right away');
        $this->app->clock->advance(46);
        $this->assertCount(1, $phone->sync()['commands'], 'resent when not confirmed');

        $phone->sync(['acks' => [['id' => $id, 'status' => 'received']]]);
        $this->app->clock->advance(60);
        $this->assertSame([], $phone->sync()['commands'], 'received is not resent');
        $phone->sync(['acks' => [['id' => $id, 'status' => 'done', 'result' => []]]]);
        $this->assertSame('done', $this->app->db->value('SELECT status FROM commands WHERE id = ?', [$id]));

        // A command of another device is ignored.
        $other = Phone::paired($this->app, 'B');
        $id2 = $this->app->commands()->enqueue($this->app->devices()->find($other->id), 'lock', [], 'panel');
        $phone->sync(['acks' => [['id' => $id2, 'status' => 'done']]]);
        $this->assertSame('pending', $this->app->db->value('SELECT status FROM commands WHERE id = ?', [$id2]));
    }

    public function testExpiredCommandsAreNotDelivered(): void
    {
        $phone = Phone::paired($this->app);
        $id = $this->app->commands()->enqueue($this->app->devices()->find($phone->id), 'alarm', [], 'panel');
        $this->app->clock->advance(901);
        $this->assertSame([], $phone->sync()['commands']);
        $this->assertSame('expired', $this->app->db->value('SELECT status FROM commands WHERE id = ?', [$id]));
    }

    public function testLongPollWaitsUntilTheDeadline(): void
    {
        $phone = Phone::paired($this->app);
        $start = $this->app->clock->now();
        $res = $phone->sync([], 25);
        $this->assertSame([], $res['commands']);
        $this->assertSame($start + 25, $this->app->clock->now(), 'the fake clock advanced through the wait');
        $this->assertTrue($res['_signed']);
        $phone->sync([], 99);
        $this->assertSame($start + 50, $this->app->clock->now(), 'wait is capped at 25 s');
    }

    public function testLimitsAndBadBodies(): void
    {
        $phone = Phone::paired($this->app);
        $many = [];
        for ($i = 1; $i <= 501; $i++) {
            $many[] = $this->loc($i, 0);
        }
        $res = $phone->sync(['locations' => $many]);
        $this->assertSame(413, $res['_status']);
        $this->assertTrue($res['_signed'], 'errors after authentication are signed too');
        $this->assertSame('invalid_request', $phone->sync(['locations' => 'x'])['error']);
        $phone->stream = 0;
        $this->assertSame('invalid_request', $phone->sync()['error']);
    }

    public function testConfigCarriesPinsAndSettings(): void
    {
        $this->app->pins()->set('owner_pin', '482913');
        $this->app->pins()->set('sms_code', '7391');
        $this->app->settings()->set('trusted_numbers', ['+970599000001']);
        $phone = Phone::paired($this->app);
        $this->app->devices()->updateSettings($phone->id, ['interval_live' => 20, 'wipe_packages' => "com.whatsapp\norg.madix.guard\ncom.example.bank"]);
        $cfg = $phone->sync()['config'];
        $this->assertSame(20, $cfg['interval_live']);
        $this->assertSame(['+970599000001'], $cfg['trusted_numbers']);
        $this->assertSame(['com.whatsapp', 'com.example.bank'], $cfg['wipe_packages']);
        $this->assertTrue(\Guard\Core\Crypto::verifyPinRecord('482913', $cfg['owner_pin']));
        $this->assertTrue(\Guard\Core\Crypto::verifyPinRecord('7391', $cfg['sms_code']));
        $this->assertNull($cfg['firebase']);
        $v1 = $cfg['version'];
        $this->app->devices()->updateSettings($phone->id, ['hardening' => false]);
        $this->assertFalse($v1 === $phone->sync()['config']['version'], 'version changes with the config');
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->devices()->updateSettings($phone->id, ['interval_live' => 5]));
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->devices()->updateSettings($phone->id, ['wipe_packages' => 'not a package']));
    }

    public function testPartialStatusKeepsEarlierFields(): void
    {
        $phone = Phone::paired($this->app);
        $phone->sync(['status' => ['battery' => 80, 'device_owner' => true, 'sims' => [['carrier' => 'Jawwal']], 'tracking' => 30]]);
        $phone->sync();
        $phone->sync(['status' => ['battery' => 79, 'sims' => [], 'tracking' => 0]]);
        $s = json_decode($this->app->devices()->find($phone->id)['status_json'], true);
        $this->assertSame(79, $s['battery']);
        $this->assertTrue($s['device_owner'], 'kept from the first sync');
        $this->assertSame([], $s['sims'], 'an empty SIM list replaces the old one');
        $this->assertSame(0, $s['tracking']);
    }

    public function testStatusIsSanitized(): void
    {
        $phone = Phone::paired($this->app);
        $phone->sync(['status' => ['battery' => 250, 'mode' => 'hacked', 'network' => str_repeat('x', 50), 'evil' => '<script>', 'sims' => [['carrier' => str_repeat('a', 100), 'mcc' => '425']]]]);
        $d = $this->app->devices()->find($phone->id);
        $s = json_decode($d['status_json'], true);
        $this->assertSame(100, $s['battery']);
        $this->assertFalse(isset($s['mode']));
        $this->assertFalse(isset($s['evil']));
        $this->assertSame(12, mb_strlen($s['network']));
        $this->assertSame(64, mb_strlen($s['sims'][0]['carrier']));
    }
}
