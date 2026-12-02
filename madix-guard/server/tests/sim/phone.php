<?php
declare(strict_types=1);

/*
 * A pretend phone that speaks the real protocol over HTTP (for local end-to-end checks).
 *   php tests/sim/phone.php pair  URL CODE        pair and remember the secret in STATE (env PHONE_STATE)
 *   php tests/sim/phone.php trail URL [POINTS]    send status, a walk around Gaza city and some events
 *   php tests/sim/phone.php photo URL             upload an intruder photo
 *   php tests/sim/phone.php poll  URL [WAIT]      sync once, print the commands and confirm them as done
 */

use Guard\Services\DeviceAuth;

define('GUARD_ROOT', dirname(__DIR__, 2));
require GUARD_ROOT . '/src/bootstrap.php';

$stateFile = getenv('PHONE_STATE') ?: sys_get_temp_dir() . '/guard-phone.json';
[$cmd, $url] = [$argv[1] ?? '', rtrim($argv[2] ?? '', '/')];
if ($cmd === '' || $url === '') {
    fwrite(STDERR, "usage: phone.php pair|trail|photo|poll URL ...\n");
    exit(1);
}
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : [];
$save = static fn (array $s) => file_put_contents($stateFile, json_encode($s, JSON_PRETTY_PRINT));

$http = static function (string $method, string $fullUrl, array $headers, string $body): array {
    $ch = curl_init($fullUrl);
    $h = [];
    foreach ($headers as $k => $v) {
        $h[] = "$k: $v";
    }
    $respHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $h, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$respHeaders): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $respHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $out = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    return [$status, $out, $respHeaders];
};

$signed = static function (string $endpoint, string $body, string $query = '', string $type = 'application/json') use (&$state, $url, $http): array {
    $secret = base64_decode($state['secret']);
    $time = (string) (time() + (int) ($state['offset'] ?? 0));
    $nonce = 'sim-' . bin2hex(random_bytes(10));
    $sig = DeviceAuth::signature($secret, DeviceAuth::canonical('POST', $endpoint, $query, $time, $nonce, $body));
    [$status, $out, $headers] = $http('POST', $url . '/api/v1/' . $endpoint . ($query !== '' ? '?' . $query : ''), [
        'Content-Type' => $type, 'X-Guard-Device' => (string) $state['device_id'], 'X-Guard-Time' => $time, 'X-Guard-Nonce' => $nonce, 'X-Guard-Signature' => $sig,
    ], $body);
    $valid = isset($headers['x-guard-response-signature']) && hash_equals(DeviceAuth::responseSignature($secret, $nonce, $out), $headers['x-guard-response-signature']);
    return [$status, json_decode($out, true) ?? ['raw' => $out], $valid];
};

$next = static function (string $key) use (&$state): int {
    $state[$key] = ($state[$key] ?? 0) + 1;
    return $state[$key];
};

switch ($cmd) {
    case 'pair':
        $body = json_encode(['code' => $argv[3] ?? '', 'device' => ['manufacturer' => 'samsung', 'model' => 'SM-A525F', 'android' => '14', 'sdk' => 34, 'app_version' => '1.0.0', 'app_build' => 1]]);
        [$status, $out] = $http('POST', $url . '/api/v1/pair', ['Content-Type' => 'application/json'], (string) $body);
        $res = json_decode($out, true) ?? [];
        if ($status !== 200 || empty($res['ok'])) {
            fwrite(STDERR, "pair failed ($status): $out\n");
            exit(1);
        }
        $state = ['device_id' => $res['device_id'], 'secret' => $res['secret'], 'stream' => random_int(1, 2 ** 40), 'offset' => $res['server_time'] - time()];
        $save($state);
        echo "paired as device {$res['device_id']} ({$res['name']})\n";
        break;

    case 'trail':
        $n = (int) ($argv[3] ?? 40);
        $now = (int) (microtime(true) * 1000);
        $locs = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $i / max(1, $n - 1);
            $locs[] = ['seq' => $next('lseq'), 't' => $now - (int) ((1 - $a) * 3 * 3600 * 1000), 'lat' => 31.5017 + 0.012 * $a + 0.0012 * sin($i / 3), 'lng' => 34.4668 + 0.018 * $a,
                'acc' => 6 + ($i % 5) * 3, 'alt' => 35, 'spd' => 1.4, 'brg' => 45, 'prov' => $i % 7 === 0 ? 'network' : 'gps', 'src' => $i === $n - 1 ? 'command' : 'periodic', 'bat' => 80 - (int) ($a * 30)];
        }
        $events = [
            ['seq' => $next('eseq'), 't' => $now - 3 * 3600 * 1000, 'type' => 'app_started', 'data' => ['version' => '1.0.0', 'build' => 1]],
            ['seq' => $next('eseq'), 't' => $now - 2 * 3600 * 1000, 'type' => 'unlock_failed', 'data' => ['count' => 2]],
            ['seq' => $next('eseq'), 't' => $now - 90 * 60 * 1000, 'type' => 'sim_changed', 'data' => ['old' => [['carrier' => 'Jawwal', 'mcc' => '425', 'mnc' => '05']], 'new' => [['carrier' => 'Ooredoo', 'mcc' => '425', 'mnc' => '06', 'number' => '+970560000000']]]],
            ['seq' => $next('eseq'), 't' => $now - 89 * 60 * 1000, 'type' => 'mode_changed', 'data' => ['from' => 'normal', 'to' => 'silent', 'by' => 'auto']],
            ['seq' => $next('eseq'), 't' => $now - 30 * 60 * 1000, 'type' => 'wifi_connected', 'data' => ['ssid' => 'Cafe-Net']],
        ];
        $status = ['battery' => 50, 'charging' => false, 'network' => 'wifi', 'wifi_ssid' => 'Cafe-Net', 'mode' => 'silent', 'device_owner' => true, 'admin' => true, 'hardening' => true,
            'location_enabled' => true, 'screen_secure' => true, 'reset_token' => true, 'battery_exempt' => true, 'tracking' => 30,
            'permissions' => ['location' => true, 'background_location' => true, 'camera' => true, 'sms' => true, 'phone' => true, 'notifications' => true],
            'sims' => [['slot' => 0, 'carrier' => 'Ooredoo', 'mcc' => '425', 'mnc' => '06', 'sub_id' => 7, 'number' => '+970560000000']],
            'app_version' => '1.0.0', 'app_build' => 1, 'android' => '14', 'sdk' => 34, 'manufacturer' => 'samsung', 'model' => 'SM-A525F'];
        [$code, $res, $valid] = $signed('sync', (string) json_encode(['stream' => $state['stream'], 'status' => $status, 'locations' => $locs, 'events' => $events]));
        $save($state);
        echo "sync $code signed=" . ($valid ? 'yes' : 'NO') . ' ack=' . json_encode($res['ack'] ?? null) . ' commands=' . count($res['commands'] ?? []) . "\n";
        exit($code === 200 && $valid ? 0 : 1);

    case 'photo':
        $img = imagecreatetruecolor(480, 640);
        imagefill($img, 0, 0, imagecolorallocate($img, 40, 52, 80));
        imagefilledellipse($img, 240, 260, 220, 280, imagecolorallocate($img, 196, 160, 130));
        imagestring($img, 5, 150, 560, 'MADIX Guard test', imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagejpeg($img, null, 82);
        $jpeg = (string) ob_get_clean();
        [$code, $res, $valid] = $signed('photo', $jpeg, 'cmd=0&cam=front&t=' . (int) (microtime(true) * 1000) . '&reason=intruder', 'image/jpeg');
        echo "photo $code signed=" . ($valid ? 'yes' : 'NO') . ' ' . json_encode($res) . "\n";
        exit($code === 200 && $valid ? 0 : 1);

    case 'poll':
        $wait = (int) ($argv[3] ?? 0);
        [$code, $res, $valid] = $signed('sync', (string) json_encode(['stream' => $state['stream']]), $wait > 0 ? 'wait=' . $wait : '');
        $acks = [];
        foreach ($res['commands'] ?? [] as $c) {
            echo "command #{$c['id']} {$c['type']} " . json_encode($c['args']) . "\n";
            $result = $c['type'] === 'locate' ? ['lat' => 31.5139, 'lng' => 34.4851, 'acc' => 7, 'prov' => 'gps', 't' => (int) (microtime(true) * 1000)] : [];
            $acks[] = ['id' => $c['id'], 'status' => 'done', 'result' => $result, 't' => (int) (microtime(true) * 1000)];
        }
        if ($acks) {
            [$code2] = $signed('sync', (string) json_encode(['stream' => $state['stream'], 'acks' => $acks]));
            echo "acked " . count($acks) . " ($code2)\n";
        }
        $save($state);
        echo "sync $code signed=" . ($valid ? 'yes' : 'NO') . "\n";
        exit($code === 200 && $valid ? 0 : 1);

    default:
        fwrite(STDERR, "unknown command\n");
        exit(1);
}
