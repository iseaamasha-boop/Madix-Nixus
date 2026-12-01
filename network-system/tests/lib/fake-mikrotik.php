<?php
declare(strict_types=1);

/*
 * جهاز MikroTik وهمي يتكلم بروتوكول RouterOS API (للاختبارات فقط، لا يُشحن مع النظام):
 *   php tests/lib/fake-mikrotik.php PORT STATE.json
 *
 * الحالة في ملف JSON يقرؤه الاختبار ويعدّله: الإصدار، خوادم الهوتسبوت وملفات تعريفها، الملفات (بمحتواها)،
 * Walled Garden، وسجل كل الأوامر. /tool/fetch ينزّل الرابط فعلاً ويكتبه في الملفات كما يفعل الجهاز.
 * ros=6 يحاكي RouterOS 6: لا /file/read (no such command).
 * fail_fetch: نص يُرفض كل fetch يحتوي رابطه عليه (لاختبار فشل جهاز).
 */

if (PHP_SAPI !== 'cli' || $argc < 3) {
    exit(1);
}
$port = (int) $argv[1];
$stateFile = $argv[2];

function load_state(string $f): array
{
    $fh = fopen($f, 'c+');
    flock($fh, LOCK_SH);
    $s = json_decode((string) stream_get_contents($fh), true) ?: [];
    flock($fh, LOCK_UN);
    fclose($fh);
    return $s + ['ros' => 7, 'version' => '7.16.2 (stable)', 'servers' => [], 'profiles' => [], 'files' => [], 'walled' => [], 'walled_ip' => [], 'users' => [], 'user_profiles' => [], 'log' => [], 'fail_fetch' => ''];
}

function save_state(string $f, array $s): void
{
    $tmp = $f . '.tmp';
    file_put_contents($tmp, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    rename($tmp, $f);
}

function enc_len(int $n): string
{
    if ($n < 0x80) {
        return chr($n);
    }
    if ($n < 0x4000) {
        return chr(($n >> 8) | 0x80) . chr($n & 0xFF);
    }
    if ($n < 0x200000) {
        return chr(($n >> 16) | 0xC0) . chr(($n >> 8) & 0xFF) . chr($n & 0xFF);
    }
    return chr(($n >> 24) | 0xE0) . chr(($n >> 16) & 0xFF) . chr(($n >> 8) & 0xFF) . chr($n & 0xFF);
}

function sentence(array $words): string
{
    $out = '';
    foreach ($words as $w) {
        $out .= enc_len(strlen($w)) . $w;
    }
    return $out . "\0";
}

function row(array $attrs, string $tag = ''): string
{
    $w = ['!re'];
    foreach ($attrs as $k => $v) {
        $w[] = '=' . $k . '=' . $v;
    }
    if ($tag !== '') {
        $w[] = '.tag=' . $tag;
    }
    return sentence($w);
}

function done(array $attrs = [], string $tag = ''): string
{
    $w = ['!done'];
    foreach ($attrs as $k => $v) {
        $w[] = '=' . $k . '=' . $v;
    }
    if ($tag !== '') {
        $w[] = '.tag=' . $tag;
    }
    return sentence($w);
}

function trap(string $msg, string $tag = ''): string
{
    return sentence(array_merge(['!trap', '=message=' . $msg], $tag !== '' ? ['.tag=' . $tag] : [])) . done([], $tag);
}

/** يقرأ جملة كاملة من المخزن إن وصلت؛ وإلا null */
function take_sentence(string &$buf): ?array
{
    $words = [];
    $i = 0;
    $n = strlen($buf);
    while (true) {
        if ($i >= $n) {
            return null;
        }
        $c = ord($buf[$i]);
        if ($c < 0x80) {
            $len = $c;
            $i += 1;
        } elseif ($c < 0xC0) {
            if ($i + 2 > $n) {
                return null;
            }
            $len = (($c & 0x3F) << 8) | ord($buf[$i + 1]);
            $i += 2;
        } elseif ($c < 0xE0) {
            if ($i + 3 > $n) {
                return null;
            }
            $len = (($c & 0x1F) << 16) | (ord($buf[$i + 1]) << 8) | ord($buf[$i + 2]);
            $i += 3;
        } else {
            if ($i + 4 > $n) {
                return null;
            }
            $len = (($c & 0x0F) << 24) | (ord($buf[$i + 1]) << 16) | (ord($buf[$i + 2]) << 8) | ord($buf[$i + 3]);
            $i += 4;
        }
        if ($len === 0) {
            $buf = substr($buf, $i);
            return $words;
        }
        if ($i + $len > $n) {
            return null;
        }
        $words[] = substr($buf, $i, $len);
        $i += $len;
    }
}

function matches(array $item, array $where): bool
{
    foreach ($where as $k => $v) {
        if ((string) ($item[$k] ?? '') !== $v) {
            return false;
        }
    }
    return true;
}

function handle(array $words, string $stateFile): string
{
    $cmd = array_shift($words);
    $args = [];
    $where = [];
    $tag = '';
    foreach ($words as $w) {
        if (str_starts_with($w, '=')) {
            $p = strpos($w, '=', 1);
            $args[substr($w, 1, $p === false ? null : $p - 1)] = $p === false ? '' : substr($w, $p + 1);
        } elseif (str_starts_with($w, '?')) {
            $p = strpos($w, '=', 1);
            $where[substr($w, 1, $p === false ? null : $p - 1)] = $p === false ? '' : substr($w, $p + 1);
        } elseif (str_starts_with($w, '.tag=')) {
            $tag = substr($w, 5);
        }
    }
    $s = load_state($stateFile);
    $s['log'][] = ['cmd' => $cmd, 'args' => $args, 'where' => $where];
    $out = '';
    $menus = ['/ip/hotspot' => 'servers', '/ip/hotspot/profile' => 'profiles', '/ip/hotspot/walled-garden' => 'walled', '/ip/hotspot/walled-garden/ip' => 'walled_ip', '/ip/hotspot/user' => 'users', '/ip/hotspot/user/profile' => 'user_profiles'];
    switch (true) {
        case $cmd === '/login':
            $out = done([], $tag);
            break;
        case $cmd === '/system/resource/print':
            $out = row(['version' => $s['version'], 'board-name' => 'hAP ac2', 'architecture-name' => 'arm'], $tag) . done([], $tag);
            break;
        case str_ends_with($cmd, '/print') && isset($menus[substr($cmd, 0, -6)]):
            foreach ($s[$menus[substr($cmd, 0, -6)]] as $item) {
                if (matches($item, $where)) {
                    $out .= row($item, $tag);
                }
            }
            $out .= done([], $tag);
            break;
        case str_ends_with($cmd, '/add') && isset($menus[substr($cmd, 0, -4)]):
            $key = $menus[substr($cmd, 0, -4)];
            $id = '*' . strtoupper(dechex(100 + count($s[$key])));
            $s[$key][] = ['.id' => $id] + $args;
            $out = done(['ret' => $id], $tag);
            break;
        case str_ends_with($cmd, '/set') && isset($menus[substr($cmd, 0, -4)]):
            $key = $menus[substr($cmd, 0, -4)];
            $found = false;
            foreach ($s[$key] as &$item) {
                if (($item['.id'] ?? '') === ($args['.id'] ?? '')) {
                    foreach ($args as $k => $v) {
                        if ($k !== '.id') {
                            $item[$k] = $v;
                        }
                    }
                    $found = true;
                }
            }
            unset($item);
            $out = $found ? done([], $tag) : trap('no such item', $tag);
            break;
        case $cmd === '/tool/fetch':
            $url = (string) ($args['url'] ?? '');
            $dst = (string) ($args['dst-path'] ?? '');
            if ($s['fail_fetch'] !== '' && str_contains($url, $s['fail_fetch'])) {
                $out = trap('failure: closing connection: <404 Not Found "fake"> 127.0.0.1:80 (4)', $tag);
                break;
            }
            $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $ctx);
            $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
            if ($body === false || $code !== 200 || $dst === '') {
                $out = trap('failure: ' . ($code ?: 'connection') . ' ' . $url, $tag);
                break;
            }
            // كما يفعل الجهاز: المجلدات في المسار تُنشأ تلقائياً
            $parts = explode('/', $dst);
            for ($i = 1; $i < count($parts); $i++) {
                $dir = implode('/', array_slice($parts, 0, $i));
                if (!isset($s['files'][$dir])) {
                    $s['files'][$dir] = ['type' => 'directory', 'contents' => ''];
                }
            }
            $s['files'][$dst] = ['type' => 'file', 'contents' => base64_encode($body)];
            $out = row(['status' => 'finished', 'downloaded' => (string) intdiv(strlen($body) + 1023, 1024), 'total' => (string) intdiv(strlen($body) + 1023, 1024)], $tag) . done([], $tag);
            break;
        case $cmd === '/file/print':
            $i = 0;
            foreach ($s['files'] as $name => $f) {
                $i++;
                $item = ['.id' => '*' . $i, 'name' => $name, 'type' => $f['type'] === 'directory' ? 'directory' : (pathinfo($name, PATHINFO_EXTENSION) ?: 'file'), 'size' => (string) strlen(base64_decode((string) $f['contents']))];
                if (matches($item, $where)) {
                    $out .= row($item, $tag);
                }
            }
            $out .= done([], $tag);
            break;
        case $cmd === '/file/read':
            if ((int) $s['ros'] < 7) {
                $out = trap('no such command', $tag);
                break;
            }
            $name = (string) ($args['file'] ?? '');
            if (!isset($s['files'][$name])) {
                $out = trap('no such item', $tag);
                break;
            }
            $data = (string) base64_decode((string) $s['files'][$name]['contents']);
            $off = (int) ($args['offset'] ?? 0);
            $size = max(1, min(32768, (int) ($args['chunk-size'] ?? 0)));
            if ($off > strlen($data)) {
                $out = trap('offset is past the end of the file', $tag);
                break;
            }
            $out = row(['data' => (string) substr($data, $off, $size)], $tag) . done([], $tag);
            break;
        case $cmd === '/file/remove':
            $ids = explode(',', (string) ($args['.id'] ?? ''));
            $i = 0;
            foreach (array_keys($s['files']) as $name) {
                $i++;
                if (in_array('*' . $i, $ids, true)) {
                    unset($s['files'][$name]);
                }
            }
            $out = done([], $tag);
            break;
        default:
            $out = trap('no such command', $tag);
    }
    save_state($stateFile, $s);
    return $out;
}

$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if (!$server) {
    fwrite(STDERR, "cannot listen: $errstr\n");
    exit(1);
}
$clients = [];
$buffers = [];
while (true) {
    $read = array_merge([$server], $clients);
    $w = $e = null;
    if (@stream_select($read, $w, $e, 60) === false) {
        continue;
    }
    foreach ($read as $sock) {
        if ($sock === $server) {
            $c = @stream_socket_accept($server, 1);
            if ($c) {
                $clients[(int) $c] = $c;
                $buffers[(int) $c] = '';
            }
            continue;
        }
        $data = @fread($sock, 65536);
        if ($data === '' || $data === false) {
            unset($clients[(int) $sock], $buffers[(int) $sock]);
            @fclose($sock);
            continue;
        }
        $buffers[(int) $sock] .= $data;
        while (($words = take_sentence($buffers[(int) $sock])) !== null) {
            if (!$words) {
                continue;
            }
            @fwrite($sock, handle($words, $stateFile));
        }
    }
}
