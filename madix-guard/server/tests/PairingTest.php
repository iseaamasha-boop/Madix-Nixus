<?php
declare(strict_types=1);

namespace Guard\Tests;

final class PairingTest extends TestCase
{
    public function testPairingGivesSecretConfigAndActivatesTheDevice(): void
    {
        $id = $this->app->devices()->create('الجوال الثاني');
        $code = $this->app->devices()->newPairingCode($id);
        $this->assertSame(8, strlen($code));
        $this->assertContains('madixguard://pair?u=https%3A%2F%2Fso.madix.org&c=' . $code, $this->app->devices()->pairingLink($code));

        $phone = new Phone($this->app);
        $res = $phone->pair(strtolower(substr($code, 0, 4)) . '-' . substr($code, 4));
        $this->assertTrue($res['ok']);
        $this->assertSame($id, $res['device_id']);
        $this->assertSame(32, strlen(base64_decode($res['secret'])));
        $this->assertSame('الجوال الثاني', $res['name']);
        $this->assertSame(Env::T0, $res['server_time']);
        $this->assertSame(900, $res['config']['interval_normal']);
        $this->assertSame('MX', $res['config']['sms_prefix']);
        $this->assertNull($res['config']['owner_pin']);
        $this->assertTrue(is_int($res['config']['version']));

        $d = $this->app->devices()->find($id);
        $this->assertSame('active', $d['state']);
        $this->assertSame('SM-A525F', $d['model']);
        $this->assertSame(34, (int) $d['sdk']);
        $this->assertNotContains(base64_encode($phone->secret), (string) $d['secret'], 'the secret is stored encrypted');
        $this->assertSame($phone->secret, $this->app->devices()->secret($d));
    }

    public function testCodeIsSingleUseAndExpires(): void
    {
        $id = $this->app->devices()->create('A');
        $code = $this->app->devices()->newPairingCode($id);
        $this->assertTrue((new Phone($this->app))->pair($code)['ok']);
        $again = (new Phone($this->app))->pair($code);
        $this->assertSame('expired_code', $again['error']);

        $code2 = $this->app->devices()->newPairingCode($id);
        $this->app->clock->advance(1801);
        $late = (new Phone($this->app))->pair($code2);
        $this->assertSame('expired_code', $late['error']);

        $this->assertSame('invalid_code', (new Phone($this->app))->pair('ZZZZZZZZ')['error']);
        $this->assertSame('invalid_code', (new Phone($this->app))->pair('bad')['error']);
    }

    public function testNewCodeCancelsTheOldOneAndRepairingReplacesTheSecret(): void
    {
        $phone = Phone::paired($this->app);
        $old = $phone->secret;
        $c1 = $this->app->devices()->newPairingCode($phone->id);
        $c2 = $this->app->devices()->newPairingCode($phone->id);
        $this->assertSame('expired_code', (new Phone($this->app))->pair($c1)['error']);
        $fresh = new Phone($this->app);
        $this->assertTrue($fresh->pair($c2)['ok']);
        $this->assertFalse($old === $fresh->secret);
        $this->assertSame('bad_signature', $phone->sync()['error'], 'the old install stops working');
        $this->assertTrue($fresh->sync()['ok']);
    }

    public function testPairingIsRateLimitedPerAddress(): void
    {
        for ($i = 0; $i < 10; $i++) {
            (new Phone($this->app))->pair('ZZZZZZZZ', '10.9.9.9');
        }
        $res = (new Phone($this->app))->pair('ZZZZZZZZ', '10.9.9.9');
        $this->assertSame('rate_limited', $res['error']);
        $this->assertSame('invalid_code', (new Phone($this->app))->pair('ZZZZZZZZ', '10.9.9.8')['error']);
    }

    public function testRevokedDeviceIsRefused(): void
    {
        $phone = Phone::paired($this->app);
        $this->app->devices()->revoke($phone->id);
        $res = $phone->sync();
        $this->assertSame(403, $res['_status']);
        $this->assertSame('revoked', $res['error']);
        $this->assertThrows(\InvalidArgumentException::class, fn () => $this->app->devices()->newPairingCode($phone->id));
    }
}
