<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\App;
use Guard\Core\Clock;
use Guard\Core\Config;
use Guard\Core\Crypto;
use Guard\Core\Db;
use Guard\Core\Request;
use Guard\Core\Response;
use Guard\Http\Kernel;
use Guard\Services\DeviceAuth;

/** Test database, configuration and a simulated phone. */
final class Env
{
    public const DB = 'guard_test';
    public const T0 = 1764633600; // 2025-12-02 00:00:00 UTC

    private static ?Db $db = null;
    private static ?string $storage = null;
    private static string $key = '';

    public static function dbConfig(): array
    {
        $socket = getenv('GUARD_TEST_SOCKET') ?: (is_file('/run/mysqld/mysqld.sock') || file_exists('/run/mysqld/mysqld.sock') ? '/run/mysqld/mysqld.sock' : '');
        return [
            'host' => getenv('GUARD_TEST_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('GUARD_TEST_PORT') ?: 3306),
            'socket' => $socket,
            'user' => getenv('GUARD_TEST_USER') ?: 'root',
            'pass' => getenv('GUARD_TEST_PASS') ?: '',
            'name' => self::DB,
        ];
    }

    /** Creates the test database once per run. */
    public static function prepare(): void
    {
        $cfg = self::dbConfig();
        $server = new Db(['name' => ''] + $cfg);
        $server->pdo()->exec('DROP DATABASE IF EXISTS ' . self::DB);
        $server->pdo()->exec('CREATE DATABASE ' . self::DB . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        self::$db = new Db($cfg);
        self::$db->runFile(GUARD_ROOT . '/database/schema.sql');
        self::$storage = sys_get_temp_dir() . '/guard-test-' . getmypid();
        @mkdir(self::$storage, 0700, true);
        self::$key = Crypto::newKey();
    }

    public static function config(array $extra = []): Config
    {
        return new Config($extra + [
            'db' => self::dbConfig(),
            'app_key' => self::$key,
            'base_url' => 'https://so.madix.org',
            'timezone' => 'Asia/Gaza',
            'storage' => self::$storage,
        ]);
    }

    /** @return array{0: App, 1: FakeHttp} a fresh app on empty tables with the clock at T0 */
    public static function app(): array
    {
        $db = self::$db ?? throw new \RuntimeException('Env::prepare() first');
        $db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->all('SHOW TABLES') as $row) {
            $db->pdo()->exec('TRUNCATE TABLE ' . array_values($row)[0]);
        }
        $clock = new Clock();
        $clock->set(self::T0);
        $http = new FakeHttp();
        return [new App(self::config(), $db, $http, $clock), $http];
    }

    public static function cleanup(): void
    {
        if (self::$storage && is_dir(self::$storage)) {
            exec('rm -rf ' . escapeshellarg(self::$storage));
        }
        if (self::$db) {
            self::$db->pdo()->exec('DROP DATABASE IF EXISTS ' . self::DB);
        }
    }
}

/** Plays the phone against the real kernel (no network). */
final class Phone
{
    public int $id = 0;
    public string $secret = '';
    public int $stream = 4815162342;
    private int $n = 0;
    public ?Response $last = null;

    public function __construct(private App $app)
    {
    }

    public static function kernel(App $app, Request $r): Response
    {
        $resp = (new Kernel($app))->handle($r);
        $app->runDeferred();
        return $resp;
    }

    /** Creates a device in the panel and pairs this phone with it. */
    public static function paired(App $app, string $name = 'الجوال الثاني'): self
    {
        $id = $app->devices()->create($name);
        $code = $app->devices()->newPairingCode($id);
        $phone = new self($app);
        $res = $phone->pair($code);
        if (($res['ok'] ?? false) !== true) {
            throw new \RuntimeException('pairing failed: ' . json_encode($res));
        }
        return $phone;
    }

    /** @return array<string, mixed> */
    public function pair(string $code, string $ip = '10.0.0.5'): array
    {
        $body = json_encode(['code' => $code, 'device' => ['manufacturer' => 'samsung', 'model' => 'SM-A525F', 'android' => '14', 'sdk' => 34, 'app_version' => '1.0.0', 'app_build' => 1]]);
        $this->last = self::kernel($this->app, new Request('POST', '/api/v1/pair', '', ['content-type' => 'application/json'], (string) $body, [], [], $ip, true));
        $data = json_decode($this->last->body, true) ?? [];
        if (!empty($data['ok'])) {
            $this->id = (int) $data['device_id'];
            $this->secret = base64_decode($data['secret']);
        }
        return $data;
    }

    /** Builds a signed request exactly like the app does. */
    public function request(string $endpoint, string $body, string $query = '', array $override = [], string $contentType = 'application/json'): Request
    {
        $time = (string) ($override['time'] ?? $this->app->clock->now());
        $nonce = $override['nonce'] ?? sprintf('nonce-%010d-%s', ++$this->n, bin2hex(random_bytes(4)));
        $sig = $override['sig'] ?? DeviceAuth::signature($override['secret'] ?? $this->secret, DeviceAuth::canonical('POST', $endpoint, $query, $time, $nonce, $body));
        parse_str($query, $get);
        return new Request('POST', '/api/v1/' . $endpoint, $query, [
            'content-type' => $contentType,
            'x-guard-device' => (string) ($override['device'] ?? $this->id),
            'x-guard-time' => $time,
            'x-guard-nonce' => $nonce,
            'x-guard-signature' => $sig,
        ], $body, $get, [], '10.0.0.5', true);
    }

    /**
     * Sends a sync and checks the response signature.
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function sync(array $payload = [], int $wait = 0, array $override = []): array
    {
        $body = json_encode(['stream' => $this->stream] + $payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $query = $wait > 0 ? 'wait=' . $wait : '';
        $req = $this->request('sync', (string) $body, $query, $override);
        $this->last = self::kernel($this->app, $req);
        $data = json_decode($this->last->body, true) ?? [];
        $data['_status'] = $this->last->status;
        $data['_signed'] = $this->last->header('X-Guard-Response-Signature') !== ''
            && hash_equals(DeviceAuth::responseSignature($this->secret, $req->header('x-guard-nonce'), $this->last->body), $this->last->header('X-Guard-Response-Signature'));
        return $data;
    }

    /** @return array<string, mixed> */
    public function photo(string $jpeg, string $query): array
    {
        $req = $this->request('photo', $jpeg, $query, [], 'image/jpeg');
        $this->last = self::kernel($this->app, $req);
        $data = json_decode($this->last->body, true) ?? [];
        $data['_status'] = $this->last->status;
        return $data;
    }

    /** A tiny valid JPEG. */
    public static function jpeg(): string
    {
        $img = imagecreatetruecolor(16, 16);
        imagefill($img, 0, 0, imagecolorallocate($img, 200, 30, 30));
        ob_start();
        imagejpeg($img, null, 80);
        return (string) ob_get_clean();
    }
}
