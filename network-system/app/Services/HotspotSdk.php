<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\Crypto;
use App\Core\DB;
use App\Core\Settings;
use App\MikroTik\Gateway;
use App\MikroTik\MikroTikException;

/**
 * ملفات ربط صفحة الهوتسبوت بالنظام، ونشرها على أجهزة MikroTik، وسكربت تجهيز جهاز MikroTik.
 */
final class HotspotSdk
{
    public const SDK_FILE = 'sohaibnet.js';
    public const CONFIG_FILE = 'sn-config.js';

    public static function panelHost(): string
    {
        return (string) parse_url(Settings::panelUrl(), PHP_URL_HOST);
    }

    /** محتوى ملف الإعداد الخاص بكل جهاز MikroTik */
    /** إعداد ربط جهاز MikroTik بالنظام (العنوان، المفتاح، المهلة، الدخول المباشر عند تعذّر الوصول) */
    public static function config(array $router): array
    {
        return [
            'panel'    => Settings::panelUrl(),
            'key'      => $router['router_key'],
            'timeout'  => max(2, Settings::int('hotspot.timeout', 8)),
            'fallback' => Settings::bool('hotspot.fallback'),
            'codeCase' => (string) Settings::get('hotspot.code_case', 'none'),
            'router'   => $router['name'],
        ];
    }

    public static function configJs(array $router): string
    {
        return "/* إعداد ربط الهوتسبوت — " . $router['name'] . " — " . date('Y-m-d H:i') . " */\n"
            . 'window.SN_CONFIG = ' . json_encode(self::config($router), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ";\n";
    }

    /**
     * إعداد الجهاز داخل الصفحة المنشورة نفسها بدل وسم sn-config.js: متصفح الزبون قد يحتفظ بنسخة قديمة من الملف
     * (بمفتاح جهاز حُذف أو أُضيف من جديد فيرد النظام «تعذّر التعرف على نقطة الاتصال»)، أما الصفحة فتأتي بإعداد
     * الجهاز الحالي في كل فتح. الملف نفسه يبقى على الجهاز للصفحات المربوطة يدوياً. بلا «$(» ولا وسوم (HotspotPage::js).
     */
    public static function withConfig(string $html, array $router): string
    {
        $tag = '<script src="' . self::CONFIG_FILE . '"></script>';
        if (!str_contains($html, $tag)) {
            return $html;
        }
        return str_replace($tag, '<script>window.SN_CONFIG=' . HotspotPage::js(self::config($router)) . ';</script>', $html);
    }

    public static function sdkPath(): string
    {
        return PUBLIC_PATH . '/hotspot/sdk/' . self::SDK_FILE;
    }

    /**
     * المكتبة كما تُرسل لصفحات الهوتسبوت وأجهزة MikroTik: الشيفرة نفسها بلا أسطر التعليقات والمسافات البادئة
     * (مساحة الملفات على أجهزة MikroTik صغيرة). الملف في المستودع يبقى مقروءاً. تُحفظ نسخة لكل محتوى للملف.
     */
    public static function served(): string
    {
        $path = self::sdkPath();
        $cache = storage_path('cache/sdk-' . (string) @md5_file($path) . '.js');
        if (is_file($cache)) {
            return (string) file_get_contents($cache);
        }
        $out = [];
        $block = false;
        foreach (explode("\n", (string) file_get_contents($path)) as $line) {
            $t = trim($line);
            if ($block) {
                $block = !str_contains($t, '*/');
                continue;
            }
            if ($t === '' || str_starts_with($t, '//')) {
                continue;
            }
            if (str_starts_with($t, '/*')) {
                $block = !str_contains($t, '*/');
                continue;
            }
            $out[] = $t;
        }
        $js = '/*! SN Hotspot SDK */' . "\n" . implode("\n", $out) . "\n";
        if (!is_dir(dirname($cache))) {
            @mkdir(dirname($cache), 0775, true);
        }
        @file_put_contents($cache, $js, LOCK_EX);
        return $js;
    }

    /**
     * اسم ملف المكتبة باسم الشبكة: galaxy.js لشبكة madix.org/galaxy (وفي تثبيت الشبكة الواحدة من اسمها أو نطاقها).
     * المحتوى نفسه؛ sohaibnet.js يبقى بمساره للصفحات القديمة.
     */
    public static function sdkName(): string
    {
        $name = self::slugify((string) (\App\Core\Tenant::slug() ?? ''));
        if ($name === '') {
            $name = self::slugify(Settings::networkName());
        }
        if ($name === '') {
            $host = self::panelHost();
            $name = filter_var($host, FILTER_VALIDATE_IP) ? '' : self::slugify((string) strtok($host, '.'));
        }
        if ($name === '') {
            return self::SDK_FILE;
        }
        // لا يطغى على ملفات المجلد الأخرى
        if (in_array($name, ['sn-config', 'md5'], true)) {
            $name .= '-net';
        }
        return $name . '.js';
    }

    private static function slugify(string $s): string
    {
        $s = trim(strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', $s)), '-');
        $s = trim(substr($s, 0, 40), '-');
        return strlen($s) >= 2 ? $s : '';
    }

    /** رابط المكتبة باسم الشبكة على النظام */
    public static function sdkUrl(): string
    {
        $panel = rtrim(Settings::panelUrl(), '/');
        return $panel . '/hotspot/sdk/' . self::sdkName() . '?v=' . (is_file(self::sdkPath()) ? filemtime(self::sdkPath()) : 0);
    }

    /** المكتبة إلى مجلد على جهاز MikroTik: باسم الشبكة، وsohaibnet.js فقط إن كان موجوداً عليه (صفحات قديمة تستخدمه) */
    public static function fetchSdk(Gateway $gw, string $dir, ?array $files = null): void
    {
        if ($files === null && self::sdkName() !== self::SDK_FILE) {
            $files = array_column($gw->files(), 'name');
        }
        foreach (self::sdkOps($gw->router, $dir, $files ?? []) as [$url, $dst]) {
            $gw->fetch($url, $dst);
        }
    }

    /**
     * أوامر تنزيل المكتبة وملف الإعداد إلى مجلد على الجهاز: [[الرابط، المسار على الجهاز]، ...].
     * $files: أسماء ملفات الجهاز (sohaibnet.js يُحدَّث فقط إن كان موجوداً في المجلد).
     */
    public static function sdkOps(array $router, string $dir, array $files): array
    {
        $dir = rtrim($dir, '/');
        $panel = rtrim(Settings::panelUrl(), '/');
        $name = self::sdkName();
        $ops = [[self::sdkUrl(), $dir . '/' . $name], [$panel . '/hotspot/sdk/config/' . $router['router_key'] . '.js', $dir . '/' . self::CONFIG_FILE]];
        if ($name !== self::SDK_FILE && in_array($dir . '/' . self::SDK_FILE, $files, true)) {
            $ops[] = [$panel . '/hotspot/sdk/' . self::SDK_FILE . '?v=' . filemtime(self::sdkPath()), $dir . '/' . self::SDK_FILE];
        }
        return $ops;
    }

    /**
     * نشر الملفين على مجلدات الهوتسبوت في جهاز MikroTik وضبط Walled Garden.
     * @return array{ok:bool, message:string}
     */
    public static function deploy(array $router): array
    {
        $panel = Settings::panelUrl();
        if ($panel === '' || !preg_match('#^https?://#', $panel)) {
            return ['ok' => false, 'message' => 'اضبط الرابط العام للنظام في الإعدادات أولاً.'];
        }
        try {
            $gw = Gateway::for($router, 10.0);
            $dirs = $gw->hotspotHtmlDirectories();
            if (!$dirs) {
                $dirs = [$router['hotspot_dir'] ?: 'hotspot'];
            }
            $files = array_column($gw->files(), 'name');
            foreach ($dirs as $dir) {
                self::fetchSdk($gw, $dir, $files);
            }
            self::ensureWalledGarden($gw);
            DB::update('routers', ['hotspot_dir' => $dirs[0]], 'id = ?', [$router['id']]);
            $gw->close();
            Audit::log('hotspot.deploy', 'نشر ملفات ربط الهوتسبوت على ' . $router['name'], 'router', (int) $router['id'], ['dirs' => $dirs]);
            return ['ok' => true, 'message' => 'تم النشر في: ' . implode('، ', $dirs)];
        } catch (MikroTikException $e) {
            return ['ok' => false, 'message' => $e->friendly()];
        }
    }

    /** السماح بالوصول إلى النظام قبل تسجيل الدخول */
    public static function ensureWalledGarden(Gateway $gw): void
    {
        $host = self::panelHost();
        if ($host === '') {
            return;
        }
        $c = $gw->client();
        $exists = false;
        foreach ($c->print('/ip/hotspot/walled-garden', [], ['.id', 'dst-host', 'comment']) as $r) {
            if (($r['dst-host'] ?? '') === $host) {
                $exists = true;
            }
        }
        if (!$exists) {
            $c->add('/ip/hotspot/walled-garden', ['dst-host' => $host, 'action' => 'allow', 'comment' => 'sn:panel']);
        }
        $exists = false;
        foreach ($c->print('/ip/hotspot/walled-garden/ip', [], ['.id', 'dst-host', 'comment']) as $r) {
            if (($r['dst-host'] ?? '') === $host) {
                $exists = true;
            }
        }
        if (!$exists) {
            $c->add('/ip/hotspot/walled-garden/ip', ['dst-host' => $host, 'action' => 'accept', 'comment' => 'sn:panel']);
        }
    }

    /** سكربت تجهيز جهاز MikroTik (يُلصق في Terminal) */
    public static function setupScript(array $router, bool $withPassword): string
    {
        $host = self::panelHost() ?: 'panel.example.com';
        $user = $router['api_username'];
        $pass = '';
        if ($withPassword) {
            try {
                $pass = Crypto::decrypt((string) $router['api_password']);
            } catch (\Throwable $e) {
                $pass = '';
            }
        }
        $passArg = $pass !== '' && !preg_match('/["\\\\$?]/', $pass) ? $pass : 'CHANGE-ME';
        $port = (int) $router['api_port'];
        $service = $router['api_ssl'] ? 'api-ssl' : 'api';
        $lines = [
            '# ' . Settings::networkName() . ' — تجهيز جهاز MikroTik: ' . $router['name'],
            '# 1) مستخدم واجهة API للنظام',
            '/user group add name=sn-api policy=read,write,api,test,reboot,ftp,sensitive,policy comment="SN panel"',
            '/user add name=' . $user . ' group=sn-api password="' . $passArg . '" comment="SN panel"',
            '# 2) تفعيل خدمة API على المنفذ ' . $port,
            '/ip service set ' . $service . ' disabled=no port=' . $port,
        ];
        if ($router['api_ssl']) {
            $lines[] = '/certificate add name=sn-api common-name=sn-api days-valid=3650 key-usage=digital-signature,key-encipherment,tls-server';
            $lines[] = '/certificate sign sn-api';
            $lines[] = ':delay 15s';
            $lines[] = '/ip service set api-ssl certificate=sn-api';
        }
        $lines[] = '# 3) السماح لصفحة الهوتسبوت بالوصول إلى النظام قبل الدخول';
        $lines[] = '/ip hotspot walled-garden add dst-host=' . $host . ' action=allow comment="sn:panel"';
        $lines[] = '/ip hotspot walled-garden ip add dst-host=' . $host . ' action=accept comment="sn:panel"';
        return implode("\n", $lines) . "\n";
    }
}
