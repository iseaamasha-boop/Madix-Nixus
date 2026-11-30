<?php
declare(strict_types=1);

/*
 * ربط صفحة الهوتسبوت على أجهزة MikroTik: الربط التلقائي في المكتبة، «صفحة جاهزة»، «اربط صفحتي»، والنشر والاسترجاع.
 * التوافق: الصفحات القديمة بـ SNHotspot.login اليدوي وواجهات /api/hotspot/* تبقى كما هي.
 */

use App\Core\Platform;
use App\Core\Tenant;
use App\Services\HotspotSdk;
use Tests\Env;
use Tests\Es5;
use Tests\T;

$sdkFile = BASE_PATH . '/public/hotspot/sdk/sohaibnet.js';

$router = static function (Env $env): array {
    $t = $env->tenant('a');
    $pdo = $env->db($t['db']);
    $r = $pdo->query('SELECT * FROM routers ORDER BY id LIMIT 1')->fetch();
    return [$t, $r, $pdo];
};

return [
    'the SDK is ES5 only: no fetch, async, =>, let, const, class (old Android browsers)' => static function (Env $env) use ($sdkFile): void {
        T::eq([], Es5::problems((string) file_get_contents($sdkFile)), 'ES6+ syntax in sohaibnet.js');
        // الفحص نفسه يكشف كل صيغة (حتى لا ينجح فحص معطّل)
        foreach (['=>' => 'var f = () => 1;', 'let' => 'let a = 1;', 'const' => 'const b = 2;', 'class' => 'class A {}', 'async' => 'async function x() {}',
            'fetch(' => 'fetch("/x");', 'template literal' => 'var s = `x`;'] as $name => $code) {
            T::ok(in_array($name, Es5::problems($code), true), 'the ES5 check finds ' . $name);
        }
        T::eq([], Es5::problems('var re = /a=>b/; var s = "let x = 1"; // const y' . "\n" . 'var c = 1;'), 'strings, regexes and comments are ignored');
    },
    'auto mode is opt-in: only the page asks for it, sn-config.js never does' => static function (Env $env) use ($router, $sdkFile): void {
        [$t, $r] = $router($env);
        $sdk = (string) file_get_contents($sdkFile);
        T::contains('auto: auto', $sdk, 'SNHotspot.auto exported');
        T::contains('if (cfg.auto)', $sdk, 'SN_CONFIG.auto set by the page');
        // تحميل المكتبة مرتين لا يعيد تشغيلها
        T::ok(preg_match('/^\s*if \(window\.SNHotspot && window\.SNHotspot\.version\) \{ return; \}/m', $sdk) === 1, 'second load is a no-op');
        // لا تنبيه alert في الوضع التلقائي: رسائل الخطأ في عنصر الصفحة
        T::ok(substr_count($sdk, 'window.alert') === 1, 'alert stays only as the old default of SNHotspot.login');
        $cfg = $env->http()->get($t['path'] . '/hotspot/sdk/config/' . $r['router_key'] . '.js');
        T::status(200, $cfg);
        T::notContains('auto', (string) preg_replace('/^\/\*.*?\*\//s', '', $cfg['body']), 'sn-config.js');
        // المفاتيح القديمة كما هي
        preg_match('/window\.SN_CONFIG = (\{.*\});/', $cfg['body'], $m);
        T::eq(['panel', 'key', 'timeout', 'fallback', 'codeCase', 'router'], array_keys((array) json_decode($m[1] ?? '{}', true)), 'sn-config keys');
    },
    'the library file carries the network name; sohaibnet.js keeps working at its old path' => static function (Env $env) use ($router, $sdkFile): void {
        [$t] = $router($env);
        $h = $env->http();
        $name = $t['slug'] . '.js';
        $named = $h->get($t['path'] . '/hotspot/sdk/' . $name);
        T::status(200, $named);
        T::contains('javascript', $named['headers']['content-type'] ?? '');
        $legacy = $h->get($t['path'] . '/hotspot/sdk/sohaibnet.js');
        T::status(200, $legacy, 'old path');
        T::eq($legacy['body'], $named['body'], 'same library under the network name');
        // الملف المرسل هو الشيفرة نفسها بلا أسطر التعليقات (ES5 ودوالها كما هي)، وأصغر من الملف في المستودع
        T::eq([], Es5::problems($named['body']), 'served library is ES5');
        T::ok(strlen($named['body']) < filesize($sdkFile), 'served library is smaller than the source file');
        foreach (['SNHotspot', 'login: login', 'auto: auto', 'status: status', 'info: info', 'renderAds', 'submitLogin', 'formatBytes', 'formatDuration', 'SN_CONFIG'] as $fn) {
            T::contains($fn, $named['body'], 'served library keeps ' . $fn);
        }
        T::status(404, $h->get($t['path'] . '/hotspot/sdk/other-network.js'), 'another name');
        // اسم ملف المكتبة في الشبكة الأخرى هو اسمها
        $tb = $env->tenant('hpb', 5, 20);
        T::status(200, $h->get($tb['path'] . '/hotspot/sdk/' . $tb['slug'] . '.js'));
        T::status(404, $h->get($tb['path'] . '/hotspot/sdk/' . $name), 'network a file name on network b');
        // صفحة «ربط الهوتسبوت» تعرض اسم الشبكة ولا تعرض sohaibnet.js
        $page = $env->owner('a')->get($t['path'] . '/hotspot');
        T::status(200, $page);
        T::contains('<script src="' . $name . '"></script>', html_entity_decode($page['body']), 'snippet uses the network name');
        T::notContains('sohaibnet.js', $page['body'], 'hotspot page');
        // الاسم في تثبيت الشبكة الواحدة: من اسم الشبكة، ولا يطغى على ملفات المجلد
        Tenant::leave();
        T::eq('sohaibnet.js', HotspotSdk::SDK_FILE);
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        T::eq($name, HotspotSdk::sdkName());
        Tenant::leave();
    },
];
