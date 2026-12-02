<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\Core\Crypto;
use Guard\Services\DeviceAuth;
use Guard\Services\Totp;

/** Vectors from docs/PROTOCOL.md section 9 — the Android tests pin the same values. */
final class ProtocolTest extends TestCase
{
    private const SECRET = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=';

    public function testRequestSignatureVector(): void
    {
        $canonical = DeviceAuth::canonical('post', 'sync', 'wait=25', '1733100000', 'n0nce-Test_123456', '{"stream":1}');
        $this->assertSame("GUARD1\nPOST\nsync\nwait=25\n1733100000\nn0nce-Test_123456\n6e6688ee2a05ff69e7aa1b571a9f5e14ababa7ca6b77095490c72ca5248e48bf", $canonical);
        $this->assertSame('ZFI8aks2OLvA1tteubpGFgkBSLiGM++aCROT4C3CnbQ=', DeviceAuth::signature(base64_decode(self::SECRET), $canonical));
    }

    public function testResponseSignatureVector(): void
    {
        $this->assertSame('qkGUZxj0udgIOqkrTIj2NrOboYsYrbGJpbQniVOqmiQ=', DeviceAuth::responseSignature(base64_decode(self::SECRET), 'n0nce-Test_123456', '{"ok":true}'));
    }

    public function testPinRecordVector(): void
    {
        $record = ['salt' => 'c2FsdHNhbHRzYWx0c2FsdA==', 'iter' => 60000, 'hash' => 'DtSLBvQHAQ/R5rXXS0Av6Sfuv/HVItDSLT6YN39doPo='];
        $this->assertTrue(Crypto::verifyPinRecord('123456', $record));
        $this->assertFalse(Crypto::verifyPinRecord('123457', $record));
        $this->assertFalse(Crypto::verifyPinRecord('123456', ['iter' => 5] + $record), 'too few iterations is refused');
        $fresh = Crypto::pinRecord('482913');
        $this->assertSame(60000, $fresh['iter']);
        $this->assertTrue(Crypto::verifyPinRecord('482913', $fresh));
    }

    public function testEncryptionRoundTripAndTamper(): void
    {
        $c = $this->app->crypto;
        $sealed = $c->encrypt('سر الجهاز');
        $this->assertContains('v1:', $sealed);
        $this->assertSame('سر الجهاز', $c->decrypt($sealed));
        $raw = base64_decode(substr($sealed, 3));
        $raw[30] = chr(ord($raw[30]) ^ 1);
        $this->assertThrows(\RuntimeException::class, fn () => $c->decrypt('v1:' . base64_encode($raw)));
        $other = new Crypto(random_bytes(32));
        $this->assertThrows(\RuntimeException::class, fn () => $other->decrypt($sealed));
    }

    public function testCodesUseTheSafeAlphabet(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $code = Crypto::randomCode(8);
            $this->assertTrue((bool) preg_match('/^[23456789ABCDEFGHJKMNPQRSTUVWXYZ]{8}$/', $code), $code);
        }
        $this->assertSame('ABCD2345', Crypto::normalizeCode(' abcd-٢٣٤٥ '));
    }

    public function testTotpMatchesRfc6238(): void
    {
        // RFC 6238 appendix B, SHA-1 secret "12345678901234567890", T = 59 s -> 94287082 (8 digits) -> 287082 (6 digits).
        $secret = Totp::base32Encode('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);
        $this->assertSame('287082', Totp::code($secret, intdiv(59, 30)));
        $this->assertSame('081804', Totp::code($secret, intdiv(1111111109, 30)));
        $step = Totp::verify($secret, '287082', 59);
        $this->assertSame(1, $step);
        $this->assertNull(Totp::verify($secret, '287082', 59, 1), 'a used step is refused');
        $this->assertNull(Totp::verify($secret, '287082', 59 + 120), 'outside the window');
        $this->assertSame('12345678901234567890', Totp::base32Decode($secret));
    }
}
