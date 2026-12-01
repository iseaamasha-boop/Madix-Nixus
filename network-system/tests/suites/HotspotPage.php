<?php
declare(strict_types=1);

/*
 * ربط صفحة Hot Spot على أجهزة MikroTik: الربط التلقائي في المكتبة، «صفحة جاهزة»، «اربط صفحتي»، والنشر والاسترجاع.
 * التوافق: الصفحات القديمة بـ SNHotspot.login اليدوي وواجهات /api/hotspot/* تبقى كما هي.
 */

use App\Core\Platform;
use App\Core\Tenant;
use App\Services\HotspotBundle;
use App\Services\HotspotPage;
use App\Services\HotspotPageDeploy;
use App\Services\HotspotSdk;
use App\Services\HotspotThemes;
use Tests\Env;
use Tests\Es5;
use Tests\T;

/** صفحات المجلد فقط (بلا الخطوط والصور) */
function self_pages(array $files): array
{
    return array_filter($files, static fn ($n) => str_ends_with((string) $n, '.html'), ARRAY_FILTER_USE_KEY);
}

$sdkFile = BASE_PATH . '/public/hotspot/sdk/sohaibnet.js';

$router = static function (Env $env): array {
    $t = $env->tenant('a');
    $pdo = $env->db($t['db']);
    $r = $pdo->query('SELECT * FROM routers ORDER BY id LIMIT 1')->fetch();
    return [$t, $r, $pdo];
};


/** جهاز MikroTik وهمي (tests/lib/fake-mikrotik.php) على منفذ حر، وحالته في ملف JSON */
$fakeRouter = static function (Env $env, array $state): array {
    $port = Env::freePort();
    $file = $env->dir . '/fake-mt-' . $port . '.json';
    file_put_contents($file, json_encode($state + ['ros' => 7, 'files' => [], 'walled' => [], 'walled_ip' => [], 'log' => []], JSON_UNESCAPED_SLASHES));
    $proc = proc_open([PHP_BINARY, BASE_PATH . '/tests/lib/fake-mikrotik.php', (string) $port, $file], [0 => ['pipe', 'r'], 1 => ['file', $env->dir . '/fake-mt.log', 'a'], 2 => ['file', $env->dir . '/fake-mt.log', 'a']], $pipes);
    for ($i = 0; $i < 50; $i++) {
        $sock = @fsockopen('127.0.0.1', $port, $e, $es, 0.2);
        if ($sock) {
            fclose($sock);
            break;
        }
        usleep(100000);
    }
    $read = static fn (): array => (array) json_decode((string) file_get_contents($file), true);
    $write = static function (array $patch) use ($file, $read): void {
        file_put_contents($file, json_encode(array_replace($read(), $patch), JSON_UNESCAPED_SLASHES));
    };
    $stop = static function () use ($proc): void {
        $st = proc_get_status($proc);
        if (!empty($st['pid'])) {
            @posix_kill((int) $st['pid'], 15);
        }
        proc_close($proc);
    };
    return [$port, $read, $write, $stop];
};

/** جهاز MikroTik في قاعدة الشبكة يشير إلى الجهاز الوهمي */
$addRouter = static function (PDO $pdo, string $name, int $port): array {
    $key = bin2hex(random_bytes(16));
    $pdo->prepare("INSERT INTO routers (name, host, api_port, api_ssl, api_username, api_password, router_key, is_active, status, created_at) VALUES (?, '127.0.0.1', ?, 0, 'test', 'x', ?, 1, 'online', NOW())")
        ->execute([$name, $port, $key]);
    return $pdo->query('SELECT * FROM routers WHERE id = ' . (int) $pdo->lastInsertId())->fetch();
};

/**
 * المهام المجدولة «حديثة» في قاعدة الشبكة: زيارة اللوحة (بعد تسجيل الدخول) لا تشغّلها احتياطياً في الخلفية،
 * فلا تلتقط العملية الخلفية التي يدفعها الاختبار بنفسه خطوة خطوة.
 */
$cronFresh = static function (PDO $pdo): void {
    $at = (new DateTimeImmutable('+1 hour', new DateTimeZone('Asia/Gaza')))->format('Y-m-d H:i:s');
    $pdo->prepare("INSERT INTO settings (`key`, `value`) VALUES ('cron.last_run', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([$at]);
};

/** تشغيل عملية خلفية عبر صفحتها حتى تنتهي (كما يفعل المتصفح) */
$runJob = static function (Tests\Http $h, array $t, array $res): array {
    T::status(302, $res, 'job created');
    T::ok(preg_match('#/jobs/(\d+)#', $res['location'], $m) === 1, 'redirect to the job: ' . $res['location']);
    $h->get($t['path'] . '/jobs/' . $m[1]);
    $last = [];
    for ($i = 0; $i < 30; $i++) {
        $last = $h->ajax('POST', $t['path'] . '/jobs/' . $m[1] . '/step')['json'] ?? [];
        if (in_array($last['status'] ?? '', ['done', 'failed'], true)) {
            break;
        }
    }
    return $last;
};

/** أوامر /tool/fetch التي نفذها الجهاز */
$fetches = static fn (array $state): array => array_values(array_map(static fn ($l) => [$l['args']['url'], $l['args']['dst-path']], array_filter($state['log'], static fn ($l) => $l['cmd'] === '/tool/fetch')));

/** ملف zip بمدخلات [اسم => محتوى] (وخيارات: روابط رمزية، تشفير) */
$zipOf = static function (string $file, array $entries, array $symlinks = [], array $encrypted = []): string {
    @unlink($file);
    $z = new ZipArchive();
    $z->open($file, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    foreach ($entries as $name => $content) {
        $z->addFromString((string) $name, (string) $content);
    }
    foreach ($symlinks as $name => $target) {
        $z->addFromString((string) $name, (string) $target);
        $z->setExternalAttributesName((string) $name, ZipArchive::OPSYS_UNIX, (0120777 << 16));
    }
    foreach ($encrypted as $name => $content) {
        $z->addFromString((string) $name, (string) $content);
        $z->setEncryptionName((string) $name, ZipArchive::EM_AES_256, 'secret');
    }
    $z->close();
    return $file;
};

/** صورة PNG صغيرة حقيقية */
$png = static function (int $w = 2, int $h = 2, int $rgb = 0x2453d6): string {
    $i = imagecreatetruecolor($w, $h);
    imagefill($i, 0, 0, $rgb);
    ob_start();
    imagepng($i);
    return (string) ob_get_clean();
};

/** مجلد صفحة زبون كامل كما يرفعه في ملف مضغوط (المسارات داخل «My Page/hotspot/») */
$folder = static function () use ($png): array {
    return [
        'login.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><link rel=\"stylesheet\" href=\"css/style.css\"></head><body><div class=\"card\"><img src=\"img/logo.png\" alt=\"\">"
            . "<form name=\"login\" action=\"$(link-login-only)\" method=\"post\"><input name=\"username\"><input name=\"password\" type=\"password\"><button>دخول</button></form>"
            . "$(if error)<p class=\"err\">$(error)</p>$(endif)</div></body></html>\n",
        'status.html' => "<!doctype html><html><head><meta charset=\"utf-8\"><link rel=\"stylesheet\" href=\"css/style.css\"></head><body><div class=\"card\"><h1>$(username)</h1><p>$(uptime)</p><a href=\"$(link-logout)\">خروج</a></div></body></html>\n",
        'alogin.html' => "<html><head><meta http-equiv=\"refresh\" content=\"2; url=$(link-redirect)\"></head><body><div class=\"card\">تم الاتصال</div></body></html>\n",
        'logout.html' => "<html><body><div class=\"card\"><p>$(uptime)</p><a href=\"$(link-login)\">دخول</a></div></body></html>\n",
        'error.html' => "<html><body><div class=\"card\"><p>$(error)</p></div></body></html>\n",
        'redirect.html' => "$(if http-status == 302)Hotspot redirect$(endif)\n<html><head><meta http-equiv=\"refresh\" content=\"0; url=$(link-redirect)\"></head><body></body></html>\n",
        'css/style.css' => "body{margin:0;background:#0b1020 url(../img/bg.png)}.card{max-width:360px;margin:40px auto}\n",
        'img/logo.png' => $png(),
        'img/bg.png' => $png(4, 4, 0x0b1020),
        'xml/login.html' => "<html><!-- <WISPAccessGatewayParam/> --></html>\n",
    ];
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
        // صفحة «ربط Hot Spot» تعرض اسم الشبكة ولا تعرض sohaibnet.js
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

    // ---------------------------------------------------------------- «صفحة جاهزة»
    'ready page: ten designs, every owner text escaped (HTML, JavaScript, $( ), ES5, fonts on the device, size budget' => static function (Env $env): void {
        $t = $env->tenant('a');
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            T::eq(['madix', 'emerald', 'ocean', 'midnight', 'royal', 'sunset', 'glass', 'minimal', 'carbon', 'mint'], array_keys(HotspotPage::TEMPLATES));
            T::eq(HotspotThemes::labels(), HotspotPage::TEMPLATES, 'labels match the designs');
            $evil = 'شبكة <script>alert(1)</script> "\' $(ip) $(if error)x$(endif) </script><b>';
            $base = ['name' => $evil, 'tagline' => $evil, 'ticker' => $evil, 'footer' => $evil, 'color' => '', 'font' => '', 'whatsapp' => '970599000111', 'phone' => '0594509940',
                'show_prices' => true, 'show_ads' => true, 'logo' => '', 'logo_plain' => false, 'bg' => '', 'pay_on' => true, 'pay_label' => $evil, 'pay_link' => 'https://example.com/pay?a=1&b=2', 'pay_icon' => '',
                'cards' => ['7' => ['on' => true, 'badge' => $evil, 'desc' => $evil], '8' => ['on' => false, 'badge' => '', 'desc' => '']]];
            $skeletons = [];
            foreach (array_keys(HotspotPage::TEMPLATES) as $tpl) {
                $files = HotspotPage::readyFiles(['template' => $tpl] + $base);
                T::eq(HotspotPage::READY_PAGES, array_slice(array_keys($files), 0, 7), $tpl . ': pages first');
                $font = HotspotThemes::fontKey('', $tpl);
                T::eq(array_keys(HotspotThemes::fontFiles($font)), array_values(array_filter(array_keys($files), static fn ($n) => str_starts_with($n, 'fonts/'))), $tpl . ': the design font shipped (' . $font . ')');
                foreach (self_pages($files) as $n => $html) {
                    // لا «$(» إلا متغيرات MikroTik التي يكتبها القالب نفسه
                    preg_match_all('/\$\(([^)\s]+)/', $html, $m);
                    T::eq([], array_values(array_diff(array_unique($m[1]), array_merge(HotspotPage::SERVLET_VARS, ['if', 'elif', 'else', 'endif']))), $tpl . '/' . $n . ': only MikroTik variables');
                    T::notContains('<script>alert(1)', $html, $tpl . '/' . $n . ': HTML escaped');
                    T::notContains('$(ip) $(if error)', $html, $tpl . '/' . $n . ': owner $( neutralised');
                    foreach (Es5::inlineScripts($html) as $js) {
                        T::eq([], Es5::problems($js), $tpl . '/' . $n . ': inline script is ES5');
                    }
                    // لا ملفات خارجية: الخط والصور من مجلد الصفحة؛ الروابط الخارجية واتساب وزر الدفع فقط
                    T::ok(preg_match('/(src|href)="https?:\/\/(?!wa\.me\/|example\.com\/pay)|@import|<link\b/i', $html) === 0, $tpl . '/' . $n . ': no external files');
                    if (!in_array($n, ['rlogin.html', 'redirect.html'], true)) {
                        T::contains('dir="rtl"', $html, $tpl . '/' . $n . ': RTL');
                    }
                }
                $login = $files['login.html'];
                T::contains('&#36;(ip)', $login, $tpl . ': $ written as &#36;');
                foreach (['id="sn-form"', 'id="sn-code"', 'id="sn-pass"', 'id="sn-go"', 'id="sn-error"', 'id="sn-ads"', 'id="sn-cards"', 'id="sn-nav"', 'action="$(link-login-only)"'] as $needle) {
                    T::contains($needle, $login, $tpl . ': ' . $needle);
                }
                T::contains('href="https://wa.me/970599000111"', $login, $tpl . ': WhatsApp link');
                // رسالة الخطأ فوق حقل اسم المستخدم، حمراء وتهتز عند ظهورها، وتختفي فارغة (فتهتز من جديد مع كل خطأ)
                T::ok(strpos($login, 'id="sn-error"') < strpos($login, 'id="sn-code"'), $tpl . ': error message above the username field');
                T::ok(preg_match('/\.err\{[^}]*animation:snShake/', $login) === 1 && str_contains($login, '@keyframes snShake') && str_contains($login, '.err:empty{display:none}'), $tpl . ': error shakes in, hidden while empty');
                preg_match_all('/class="([^"]+)"/', $login, $cm);
                $classes = array_unique(preg_split('/\s+/', implode(' ', $cm[1])));
                sort($classes);
                $skeletons[$tpl] = implode(' ', $classes);
                T::contains('href="tel:0594509940"', $login, $tpl . ': phone link');
                T::contains('<a class="pay" href="https://example.com/pay?a=1&amp;b=2"><span>شبكة &lt;script&gt;', $login, $tpl . ': pay button with its escaped label');
                T::contains('<script src="' . HotspotSdk::sdkName() . '">', $login, $tpl . ': network-named library');
                T::contains("SNHotspot.auto({form:'#sn-form'", $login, $tpl . ': auto mode asked by the page');
                T::contains('src:url("fonts/', $login, $tpl . ': font from the page folder');
                T::notContains('</script> "', strstr($login, 'var SN_CARDS=') ?: '', $tpl . ': card texts cannot close the script');
                T::contains('"8":{"h":1}', $login, $tpl . ': hidden card marked');
                T::contains('http-equiv="refresh"', $files['alogin.html'], $tpl . ': after login: redirect kept on the device');
                T::contains('id="sn-msg"', $files['error.html'], $tpl . ': error message place');
                $sz = HotspotPage::sizes($files);
                T::ok($sz['login'] < HotspotPage::LOGIN_BUDGET, $tpl . ': login.html ' . $sz['login'] . ' < ' . HotspotPage::LOGIN_BUDGET);
                T::ok($sz['folder'] < HotspotPage::FOLDER_BUDGET, $tpl . ': folder ' . $sz['folder'] . ' < ' . HotspotPage::FOLDER_BUDGET);
            }
            // عشرة هياكل مختلفة (عناصر الصفحة نفسها تختلف)، لا تخطيط واحد بعشرة ألوان
            T::eq(10, count(array_unique($skeletons)), 'ten different structures');
            // الخط: خط الجهاز بلا ملفات، وكل خط مختار بملفاته الأربعة
            $sys = HotspotPage::readyFiles(['template' => 'emerald', 'font' => 'system'] + $base);
            T::ok(!preg_grep('#^fonts/#', array_keys($sys)) && !str_contains($sys['login.html'], '@font-face'), 'device font: no font files');
            foreach (array_keys(HotspotThemes::FONTS) as $fk) {
                if ($fk !== 'system') {
                    T::eq(4, count(HotspotThemes::fontFiles($fk)), 'font ' . $fk . ': Arabic and Latin, 400 and 700');
                }
            }
            // القوالب السابقة إلى أقرب تصميم، وزر الدفع بروابط آمنة فقط
            T::eq(['minimal', 'ocean', 'glass', 'midnight', 'madix', 'madix'], array_map([HotspotThemes::class, 'key'], ['simple', 'photo', 'glass', 'dark', 'elegant', 'nope']));
            foreach (['https://pay.example/x' => true, 'http://pay.example' => true, 'tel:+970599000111' => true, 'javascript:alert(1)' => false, 'data:text/html,x' => false, 'https://x/$(ip)' => false, 'https://a b' => false, '' => false] as $link => $okay) {
                T::eq($okay, HotspotThemes::safeLink($link), 'pay link ' . $link);
            }
            $noPay = HotspotPage::readyFiles(['template' => 'royal', 'pay_link' => 'javascript:alert(1)'] + $base);
            T::notContains('class="pay"', $noPay['login.html'], 'unsafe pay link: no button');
            // الشعار بخلفية شفافة، وأيقونة زر الدفع مع الصفحة
            $withLogo = HotspotPage::readyFiles(['template' => 'mint', 'logo_plain' => true] + $base, ['logo.png', 'PNG'], null, ['pay.png', 'ICON']);
            T::ok(isset($withLogo['logo.png'], $withLogo['pay.png']), 'logo and pay icon shipped with the page');
            T::contains('<span class="ava plain"><img src="logo.png"', $withLogo['login.html'], 'logo without its frame (the design\'s own logo place)');
            T::contains('<span class="logo plain"><img src="logo.png"', HotspotPage::readyFiles(['template' => 'madix', 'logo_plain' => true] + $base, ['logo.png', 'PNG'])['login.html'], 'logo without its frame in Madix');
            T::contains('<img src="pay.png"', $withLogo['login.html'], 'pay icon on the button');
            // البطاقات معطّلة: لا شريط سفلي ولا قسم بطاقات
            $noCards = HotspotPage::readyFiles(['template' => 'ocean', 'show_prices' => false] + $base);
            T::ok(!str_contains($noCards['login.html'], 'id="sn-nav"') && !str_contains($noCards['login.html'], 'id="sn-cards"'), 'cards off: no bottom bar, no cards section');
            // JavaScript: نص صاحب الشبكة داخل <script> بلا كسر ولا $
            $j = HotspotPage::js("</script> $(x) '");
            T::ok(!str_contains($j, '</') && !str_contains($j, '$') && !str_contains(substr($j, 1, -1), "'") && !str_contains(substr($j, 1, -1), '"'), 'JavaScript escaping: no </, $, quotes');
            T::eq("</script> $(x) '", json_decode($j), 'JavaScript value round-trips');
            T::eq('&lt;b&gt; &#36;(x) &quot;&#039;', HotspotPage::h('<b> $(x) "\''));
            // الشعار في المجلد (خارج ميزانية login.html) والمجموع ضمن حد المجلد مع أثقل خط وأكبر شعار وأيقونة
            $logo = ['logo.png', str_repeat('x', HotspotPage::LOGO_MAX)];
            $files = HotspotPage::readyFiles(['template' => 'midnight', 'name' => 'x', 'color' => '#0e7490', 'font' => 'ibm-plex', 'whatsapp' => '', 'show_prices' => true, 'show_ads' => true, 'logo' => '', 'bg' => ''], $logo, null, ['pay.png', str_repeat('y', HotspotPage::ICON_MAX)]);
            T::ok(isset($files['logo.png']) && str_contains($files['login.html'], 'src="logo.png"'), 'logo shipped with the page');
            T::ok(HotspotPage::sizes($files)['folder'] < HotspotPage::FOLDER_BUDGET, 'folder with the heaviest font, largest logo and icon < ' . HotspotPage::FOLDER_BUDGET);
            // المعاينة: متغيرات MikroTik بقيم تجريبية والشروط
            $r = HotspotPage::servlet('a$(mac)b$(if error)E=$(error)$(else)none$(endif)c$(link-orig-esc)', HotspotPage::sampleVars(['error' => '']));
            T::eq('a02:AA:BB:CC:DD:01bnonechttp%3A%2F%2Fexample.com%2F', $r, 'servlet preview');
            T::eq('xE', HotspotPage::servlet('x$(if error == bad)E$(elif error)F$(endif)', ['error' => 'bad']), 'if ==');
        } finally {
            Tenant::leave();
        }
    },
    'ready page: save, preview and permissions; $( refused in the name' => static function (Env $env): void {
        $t = $env->tenant('a');
        $h = $env->owner('a');
        T::status(200, $h->get($t['path'] . '/hotspot/page'));
        $bad = $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'glass', 'name' => 'نت $(ip)', 'color' => '#7c3aed', 'show_prices' => '1']);
        T::status(302, $bad);
        T::eq(0, (int) $env->db($t['db'])->query("SELECT COUNT(*) FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), '$( in the name is refused');
        $h->get($t['path'] . '/hotspot/page');
        foreach ([['footer' => 'نص $(ip)'], ['pay_on' => '1', 'pay_link' => 'javascript:alert(1)'], ['cards' => ['3' => ['on' => '1', 'badge' => '$(mac)', 'desc' => '']]], ['phone' => 'abc']] as $wrong) {
            $h->get($t['path'] . '/hotspot/page');
            $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'royal', 'name' => 'شبكة'] + $wrong);
            T::eq(0, (int) $env->db($t['db'])->query("SELECT COUNT(*) FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), 'refused: ' . json_encode($wrong, JSON_UNESCAPED_UNICODE));
        }
        $h->get($t['path'] . '/hotspot/page');
        $ok = $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'midnight', 'name' => 'شبكة جالاكسي', 'tagline' => 'إنترنت أسرع', 'color' => '#be123c', 'font' => 'cairo', 'whatsapp' => '٠٥٩٩١٢٣٤٥٦',
            'phone' => '٠٥٩٤٥٠٩٩٤٠', 'footer' => 'نص التذييل', 'ticker' => 'أهلاً', 'logo_plain' => '1', 'pay_on' => '1', 'pay_label' => 'ادفع', 'pay_link' => 'https://pay.example/x',
            'cards' => ['3' => ['on' => '1', 'badge' => 'الأكثر طلباً', 'desc' => 'وصف'], '4' => ['badge' => '']], 'show_prices' => '1', 'show_ads' => '1']);
        T::status(302, $ok);
        $row = $env->db($t['db'])->query("SELECT * FROM hotspot_pages WHERE mode = 'ready'")->fetch();
        T::eq('midnight', $row['template']);
        $s = json_decode($row['settings'], true);
        T::eq(['شبكة جالاكسي', '#be123c', '0599123456', true, true], [$s['name'], $s['color'], $s['whatsapp'], $s['show_prices'], $s['show_ads']]);
        T::eq(['إنترنت أسرع', 'cairo', '0594509940', 'نص التذييل', 'أهلاً', true, true, 'ادفع', 'https://pay.example/x'], [$s['tagline'], $s['font'], $s['phone'], $s['footer'], $s['ticker'], $s['logo_plain'], $s['pay_on'], $s['pay_label'], $s['pay_link']], 'new settings saved');
        T::eq(['3' => ['on' => true, 'badge' => 'الأكثر طلباً', 'desc' => 'وصف'], '4' => ['on' => false, 'badge' => '', 'desc' => '']], $s['cards'], 'cards: shown, badge, description; unchecked hidden');
        $h->get($t['path'] . '/hotspot/page');
        $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'midnight', 'name' => 'شبكة جالاكسي', 'color' => 'auto']);
        T::eq('', json_decode((string) $env->db($t['db'])->query("SELECT settings FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), true)['color'], 'colour «auto»: the design colour');
        T::ok((int) $env->db($t['db'])->query("SELECT COUNT(*) FROM audit_log WHERE action = 'hotspot.page.save'")->fetchColumn() >= 1, 'audit on save');
        // المعاينة الحية: JSON بصفحة كاملة وأحجام
        $h->get($t['path'] . '/hotspot/page');
        $p = $h->request('POST', $t['path'] . '/hotspot/page/preview', http_build_query(['_token' => $h->csrf, 'template' => 'sunset', 'name' => 'معاينة', 'color' => '#0f766e', 'show_prices' => '1', 'page' => 'status']), ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        T::status(200, $p);
        T::ok(($p['json']['ok'] ?? false) && str_contains($p['json']['html'], 'معاينة') && str_contains($p['json']['html'], 'تفاصيل اتصالك'), 'status page preview');
        T::notContains('$(', $p['json']['html'], 'preview has MikroTik values filled');
        T::notContains('<script src=', $p['json']['html'], 'preview loads nothing from outside the frame');
        T::ok($p['json']['sizes']['login'] < $p['json']['budget']['login'], 'sizes reported');
        T::eq('midnight', $env->db($t['db'])->query("SELECT template FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), 'preview saves nothing');
        // الصلاحيات: موظف بلا hotspot.manage لا يصل
        $env->employee('a', 'nopage', 'NoPage12345', ['hotspot.log']);
        $emp = $env->owner('a', ['nopage', 'NoPage12345']);
        T::status([403, 302], $emp->get($t['path'] . '/hotspot/page'), 'no hotspot.manage');
        T::status([403, 302, 419], $emp->post($t['path'] . '/hotspot/page/ready', ['template' => 'minimal', 'name' => 'x']), 'save without permission');
        T::eq('midnight', $env->db($t['db'])->query("SELECT template FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), 'nothing changed by the employee');
    },
    'migrations 24 and 25 add the hotspot page tables and columns only, twice safely' => static function (Env $env): void {
        $t = $env->tenant('hpm', 3, 10);
        $pdo = $env->db($t['db']);
        $before = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        T::ok(in_array('hotspot_pages', $before, true) && in_array('hotspot_page_deploys', $before, true) && in_array('hotspot_page_files', $before, true), 'new network has the tables');
        $cols = static fn (): array => $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'hotspot_page_deploys'")->fetchAll(PDO::FETCH_COLUMN);
        T::ok(in_array('files', $cols(), true) && in_array('originals', $cols(), true), 'deploy record has files and originals');
        $cards = (int) $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn();
        // شبكة على الإصدار 23: بلا الجداول الثلاثة
        $pdo->exec('DROP TABLE hotspot_page_files');
        $pdo->exec('DROP TABLE hotspot_page_deploys');
        $pdo->exec('DROP TABLE hotspot_pages');
        $pdo->exec("UPDATE settings SET `value` = '23' WHERE `key` = 'app.schema_version'");
        for ($i = 0; $i < 2; $i++) {
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            App\Core\Migrator::reset();
            App\Core\Migrator::run();
            Tenant::leave();
        }
        $after = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        T::eq([], array_values(array_diff($before, $after)), 'nothing removed');
        T::eq([], array_values(array_diff($after, $before)), 'only the three tables re-added');
        // شبكة على الإصدار 24 (نشرت صفحتها قبل هذا التحديث): الخطوة 25 تضيف الجدول والعمودين فقط وتبقي السجل
        $pdo->exec('DROP TABLE hotspot_page_files');
        $pdo->exec('ALTER TABLE hotspot_page_deploys DROP COLUMN files, DROP COLUMN originals');
        $rid = (int) $pdo->query('SELECT id FROM routers ORDER BY id LIMIT 1')->fetchColumn();
        $pdo->exec("INSERT INTO hotspot_page_deploys (router_id, mode, dir, old_dirs, original, page_hash, status, created_at) VALUES ($rid, 'custom', 'hotspot', '[]', '<html>old</html>', 'abc', 'deployed', NOW())");
        $pdo->exec("UPDATE settings SET `value` = '24' WHERE `key` = 'app.schema_version'");
        for ($i = 0; $i < 2; $i++) {
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            App\Core\Migrator::reset();
            App\Core\Migrator::run();
            Tenant::leave();
        }
        T::ok(in_array('files', $cols(), true) && in_array('originals', $cols(), true), 'step 25 adds the two columns');
        T::eq('<html>old</html>', (string) $pdo->query('SELECT original FROM hotspot_page_deploys ORDER BY id DESC LIMIT 1')->fetchColumn(), 'deploy record of the previous version kept');
        $again = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        T::eq([[], []], [array_values(array_diff($before, $again)), array_values(array_diff($again, $before))], 'tables as on a new network');
        T::eq((string) App\Core\Migrator::VERSION, (string) $pdo->query("SELECT `value` FROM settings WHERE `key` = 'app.schema_version'")->fetchColumn());
        T::eq($cards, (int) $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn(), 'no data lost');
        T::eq('25', (string) App\Core\Migrator::VERSION);
        $pdo->exec('DELETE FROM hotspot_page_deploys');
    },

    // ---------------------------------------------------------------- «اربط صفحتي»
    'link my page: upload limits, UTF-8, BOM, injection once and byte-exact original' => static function (Env $env): void {
        $t = $env->tenant('a');
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            T::eq(false, HotspotPage::acceptUpload('login.php', '<html></html>')['ok'], 'html only');
            T::eq(false, HotspotPage::acceptUpload('login.html', str_repeat('a', HotspotPage::UPLOAD_MAX + 1))['ok'], '300KB');
            T::eq(false, HotspotPage::acceptUpload('login.html', "<html>\xC3\x28</html>")['ok'], 'invalid UTF-8');
            T::eq(false, HotspotPage::acceptUpload('login.html', 'just text')['ok'], 'not HTML');
            $bom = HotspotPage::acceptUpload('login.htm', "\xEF\xBB\xBF<html><body>x</body></html>");
            T::eq("<html><body>x</body></html>", $bom['html'] ?? null, 'BOM removed');
            $orig = "<!DOCTYPE html>\r\n<html><body class=\"x\">\r\n<form name=\"login\" action=\"$(link-login-only)\"><input name=\"username\"></form>\r\n</BODY>\r\n</html>";
            $block = HotspotPage::block([], true, false);
            $once = HotspotPage::inject($orig, $block);
            T::eq(1, substr_count($once, HotspotPage::BEGIN), 'one block');
            T::ok(strpos($once, HotspotPage::END) < stripos($once, '</body>'), 'before </body>');
            T::eq($orig, HotspotPage::strip($once), 'page minus the block = original, byte for byte');
            T::eq($once, HotspotPage::inject($once, $block), 're-injecting replaces, never repeats');
            $twice = HotspotPage::inject($once, HotspotPage::block(['code' => '#code'], false, false));
            T::eq(1, substr_count($twice, HotspotPage::BEGIN), 'still one block after new selectors');
            T::eq($orig, HotspotPage::strip($twice), 'original kept after re-injection');
            T::contains('SNHotspot.auto({"code":"#code"})', $twice, 'selectors JS-escaped in the block');
            // بلا </body>
            T::eq('<p>x</p>', HotspotPage::strip(HotspotPage::inject('<p>x</p>', $block)), 'no body tag');
            // مكان الإعلانات من النظام، ولا يتكرر إذا كان في الصفحة
            T::contains('<div id="sn-ads" data-sn-move></div>', $block);
            T::notContains('sn-ads', HotspotPage::block([], true, true), 'page has its own #sn-ads');
            T::notContains('sn-ads', HotspotPage::block([], false, false), 'ads off');
            // محدِّد فيه $( أو < لا يدخل الكتلة
            T::notContains('evil', HotspotPage::block(['code' => '#x $(ip) evil', 'submit' => '<b>evil'], false, false));
            foreach (Es5::inlineScripts($block) as $js) {
                T::eq([], Es5::problems($js), 'block script is ES5');
            }
        } finally {
            Tenant::leave();
        }
    },
    'field detection on the standard MikroTik page and modified pages' => static function (Env $env): void {
        $std = '<html><body>$(if chap-id)<form name="sendin" action="$(link-login-only)" method="post"><input type="hidden" name="username"><input type="hidden" name="password"></form>$(endif)'
            . '<form name="login" action="$(link-login-only)" method="post" $(if chap-id) onSubmit="return doLogin()" $(endif)><input type="hidden" name="dst" value="$(link-orig)">'
            . '<input name="username" type="text" value="$(username)"><input name="password" type="password"><input type="submit" value="OK"></form></body></html>';
        $d = HotspotPage::detect($std);
        T::eq([true, true, true, true, false, false], [$d['form'], $d['code'], $d['password'], $d['submit'], $d['linked'], $d['ads']], 'standard page');
        // صفحة معدّلة: أسماء أخرى وزر button
        $mod = '<html><body><div class="card"><form id="f1" action="$(link-login)"><input id="voucher" class="big" placeholder="code"><button class="go">دخول</button></form></div><div id="sn-ads"></div></body></html>';
        $d = HotspotPage::detect($mod);
        T::eq([true, true, false, true, true], [$d['form'], $d['code'], $d['password'], $d['submit'], $d['ads']], 'modified page');
        // صفحة بلا نموذج (JavaScript فقط): تحتاج شاشة التحديد
        $d = HotspotPage::detect('<html><body><input id="c"><a href="#" onclick="go()">دخول</a></body></html>');
        T::eq([false, false], [$d['form'], $d['code']], 'no form: picker needed');
        // صفحة مربوطة يدوياً
        T::eq(true, HotspotPage::detect('<html><body><script>SNHotspot.login({code:1})</script></body></html>')['linked']);
    },
    'link my page over HTTP: upload, picker token answers 204, selectors saved, downloads' => static function (Env $env): void {
        $t = $env->tenant('a');
        $h = $env->owner('a');
        $h->get($t['path'] . '/hotspot/page');
        $file = $env->dir . '/login-upload.html';
        $orig = "\xEF\xBB\xBF<!doctype html><html><body><form name=\"login\" action=\"$(link-login-only)\" method=\"post\"><input name=\"username\"><input name=\"password\" type=\"password\"><button>دخول</button></form></body></html>\n";
        file_put_contents($file, $orig);
        T::status(302, $h->upload($t['path'] . '/hotspot/page/custom', [], ['page' => [$file, 'login.html', 'text/html']]));
        $pdo = $env->db($t['db']);
        $row = $pdo->query("SELECT * FROM hotspot_pages WHERE mode = 'custom'")->fetch();
        T::eq(substr($orig, 3), $row['original'], 'original stored without BOM');
        T::ok((int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = 'hotspot.page.upload'")->fetchColumn() >= 1, 'audit on upload');
        // ملف أكبر من 300KB يُرفض
        file_put_contents($file, '<html>' . str_repeat('x', 310 * 1024) . '</html>');
        $h->get($t['path'] . '/hotspot/page');
        $h->upload($t['path'] . '/hotspot/page/custom', [], ['page' => [$file, 'login.html', 'text/html']]);
        T::eq(substr($orig, 3), $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'big file refused');
        // المصدر بقيم تجريبية لشاشة التحديد
        $src = $h->ajax('GET', $t['path'] . '/hotspot/page/custom/source');
        T::ok(($src['json']['ok'] ?? false) && str_contains($src['json']['html'], 'http://10.5.50.1/login'), 'sample values in the picker source');
        // رمز التحديد: النقرة من الإطار المعزول بلا جلسة ترد 204 وتُقرأ من اللوحة
        $h->get($t['path'] . '/hotspot/page');
        $start = $h->ajax('POST', $t['path'] . '/hotspot/page/pick/start');
        $token = (string) ($start['json']['token'] ?? '');
        T::ok(preg_match('/^[a-f0-9]{32}$/', $token) === 1, 'token');
        $anon = $env->http();
        T::status(204, $anon->get($t['path'] . '/hotspot/page/pick/' . $token . '?i=3'), 'pick answers 204');
        $state = $h->ajax('GET', $t['path'] . '/hotspot/page/pick/state?t=' . $token);
        T::eq('3', explode(':', (string) ($state['json']['last'] ?? ''))[0], 'pick read by the panel');
        T::status(204, $anon->get($t['path'] . '/hotspot/page/pick/' . str_repeat('a', 32) . '?i=1'), 'unknown token: 204, nothing stored');
        T::eq(false, $h->ajax('GET', $t['path'] . '/hotspot/page/pick/state?t=' . str_repeat('a', 32))['json']['ok'], 'wrong token');
        // الرمز لشبكة واحدة: لا يعمل على شبكة أخرى
        $tb = $env->tenant('hpb', 5, 20);
        T::status(204, $anon->get($tb['path'] . '/hotspot/page/pick/' . $token . '?i=9'));
        T::eq('3', explode(':', (string) ($h->ajax('GET', $t['path'] . '/hotspot/page/pick/state?t=' . $token)['json']['last'] ?? ''))[0], 'other network did not touch it');
        // حفظ المحدِّدات (والمرفوض)
        $h->get($t['path'] . '/hotspot/page');
        $h->post($t['path'] . '/hotspot/page/custom/selectors', ['code' => 'form[name="login"] input[name="username"]', 'submit' => 'form[name="login"] button', 'show_ads' => '1']);
        $sel = json_decode((string) $pdo->query("SELECT selectors FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), true);
        T::eq('form[name="login"] input[name="username"]', $sel['code'] ?? null);
        $h->get($t['path'] . '/hotspot/page');
        $h->post($t['path'] . '/hotspot/page/custom/selectors', ['code' => '#a $(ip)']);
        T::eq($sel, json_decode((string) $pdo->query("SELECT selectors FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), true), '$( selector refused');
        // التنزيل: الأصل والمربوطة (الأصل + كتلة واحدة)
        $o = $h->get($t['path'] . '/hotspot/page/custom/download/orig');
        T::eq(substr($orig, 3), $o['body']);
        $l = $h->get($t['path'] . '/hotspot/page/custom/download/linked');
        T::eq(substr($orig, 3), HotspotPage::strip($l['body']), 'linked = original + block');
        T::contains(trim(HotspotPage::js('form[name="login"] input[name="username"]'), '"'), $l['body'], 'saved selector in the page (JS-escaped)');
    },
    // ---------------------------------------------------------------- «صفحتي» مجلداً كاملاً
    'my folder from a zip: root found, junk and system files left out, unsafe entries refused, page names unified' => static function (Env $env) use ($zipOf, $folder): void {
        $t = $env->tenant('a');
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            $f = $folder();
            $entries = [];
            foreach ($f as $p => $c) {
                $entries['My Page/hotspot/' . ($p === 'login.html' ? 'Login.HTM' : $p)] = ($p === 'login.html' ? "\xEF\xBB\xBF" : '') . $c;
            }
            $entries += [
                'My Page/hotspot/sn-config.js' => 'old', 'My Page/hotspot/' . HotspotSdk::sdkName() => 'old sdk', 'My Page/hotspot/sohaibnet.js' => 'old sdk',
                'My Page/hotspot/login.orig.html' => '<html>x</html>', 'My Page/hotspot/.DS_Store' => 'x', '__MACOSX/My Page/hotspot/._login.html' => 'x',
                'My Page/hotspot/.git/config' => 'x', 'My Page/readme.txt' => 'outside', 'My Page/hotspot/../../../evil.html' => '<html>evil</html>',
                'My Page/hotspot/tool.exe' => 'MZ', 'My Page/hotspot/img/fake.png' => 'not an image', 'My Page/hotspot/big.js' => str_repeat('a', HotspotBundle::FILE_MAX + 1),
            ];
            $z = HotspotBundle::unzip($zipOf($env->dir . '/folder.zip', $entries, ['My Page/hotspot/link.png' => '/etc/passwd']));
            T::ok($z['ok'], 'unzipped');
            $paths = array_column($z['items'], 'path');
            T::ok(in_array('Login.HTM', $paths, true) && in_array('css/style.css', $paths, true) && in_array('xml/login.html', $paths, true), 'paths relative to the folder of login.html');
            foreach ($paths as $p) {
                T::ok(!str_contains($p, 'My Page') && !str_contains($p, '..') && !str_contains($p, '__MACOSX') && !str_contains($p, '.git') && $p !== '.DS_Store', 'no junk or unsafe path: ' . $p);
            }
            $why = static fn (array $skipped, string $path): string => (string) (array_column($skipped, 1, 0)[$path] ?? '');
            T::eq('خارج مجلد الصفحة', $why($z['skipped'], 'My Page/readme.txt'), 'file outside the page folder');
            T::eq('رابط رمزي', $why($z['skipped'], 'My Page/hotspot/link.png'), 'symbolic link refused');
            T::eq('أكبر من 2MB', $why($z['skipped'], 'My Page/hotspot/big.js'), 'big file refused before reading it');
            T::ok(in_array('مسار غير مقبول', array_column($z['skipped'], 1), true), 'zip slip refused');
            $items = array_map(static fn (array $it): array => ['path' => $it['path'], 'name' => basename($it['path']), 'bytes' => $it['bytes'], 'origin' => 'zip'], $z['items']);
            $in = HotspotBundle::intake($items);
            $keys = array_keys($in['files']);
            sort($keys);
            $want = array_keys($f);
            sort($want);
            T::eq($want, $keys, 'the folder exactly: pages, styles, images and the xml folder');
            T::eq($f['login.html'], $in['files']['login.html']['bytes'], 'Login.HTM became login.html, BOM removed, bytes kept');
            T::eq('ينشره النظام', $why($in['skipped'], 'sn-config.js'), 'sn-config.js comes from the system');
            T::eq('ينشره النظام', $why($in['skipped'], HotspotSdk::sdkName()), 'the library comes from the system');
            T::eq('ينشره النظام', $why($in['skipped'], 'login.orig.html'), 'login.orig.html comes from the system');
            T::eq('نوع غير مقبول', $why($in['skipped'], 'tool.exe'), 'unknown type refused');
            T::eq('صورة غير صالحة', $why($in['skipped'], 'img/fake.png'), 'a file named .png that is not an image refused');
            // ملف مضغوط محمي، وتالف، وبلا ملفات صفحة، وأكبر من المسموح بعد فكّه
            if (method_exists(ZipArchive::class, 'setEncryptionName')) {
                $enc = HotspotBundle::unzip($zipOf($env->dir . '/enc.zip', ['login.html' => '<html></html>'], [], ['status.html' => '<html>s</html>']));
                T::eq([false, 'الملف المضغوط محمي بكلمة مرور.'], [$enc['ok'], $enc['error'] ?? ''], 'encrypted zip');
            }
            file_put_contents($env->dir . '/bad.zip', random_bytes(300));
            T::eq(false, HotspotBundle::unzip($env->dir . '/bad.zip')['ok'], 'not a zip');
            T::eq(false, HotspotBundle::unzip($zipOf($env->dir . '/junk.zip', ['.DS_Store' => 'x', '__MACOSX/._a' => 'x']))['ok'], 'only junk');
            $bomb = [];
            for ($i = 0; $i < 5; $i++) {
                $bomb['img/' . $i . '.png'] = str_repeat("\0", HotspotBundle::FILE_MAX - 10);
            }
            $b = HotspotBundle::unzip($zipOf($env->dir . '/bomb.zip', ['login.html' => '<html></html>'] + $bomb));
            T::ok(filesize($env->dir . '/bomb.zip') < 200 * 1024 && $b['ok'] === false && str_contains($b['error'], '8MB'), 'small zip that unpacks to more than 8MB refused');
        } finally {
            Tenant::leave();
        }
    },
    'files without a folder go where the pages point; broken links fixed; old Arabic encodings converted' => static function (Env $env) use ($folder): void {
        $t = $env->tenant('a');
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            $f = $folder();
            // ملفات منفردة بلا مجلد (من هاتف): الأنماط إلى حيث تشير الصفحة، وصور الأنماط من مكانها النهائي
            $in = HotspotBundle::intake([
                ['path' => null, 'name' => 'style.css', 'bytes' => $f['css/style.css']],
                ['path' => null, 'name' => 'bg.png', 'bytes' => $f['img/bg.png']],
                ['path' => null, 'name' => 'LOGO.png', 'bytes' => $f['img/logo.png']],
                ['path' => null, 'name' => 'icon.png', 'bytes' => $f['img/logo.png']],
            ]);
            $out = HotspotBundle::arrange($in['files'], ['login.html' => $f['login.html']]);
            $keys = array_keys($out);
            sort($keys);
            T::eq(['css/style.css', 'icon.png', 'img/bg.png', 'img/logo.png'], $keys, 'placed by the references (case-insensitive name), the rest at the root');
            T::eq('file', $out['img/bg.png']['origin']);
            // مسار معروف لا يشير إليه شيء واسمه مشار إليه في مكان آخر: يُنسخ إلى ذلك المكان (يُصلح الرابط)
            $known = HotspotBundle::intake([['path' => 'images/logo.png', 'name' => 'logo.png', 'bytes' => $f['img/logo.png'], 'origin' => 'zip']]);
            $out = HotspotBundle::arrange($known['files'], ['login.html' => $f['login.html']]);
            T::ok(isset($out['images/logo.png'], $out['img/logo.png']), 'copied to the path the page points to, original path kept');
            // المراجع: نسبية، ../، url()، srcset، بلا روابط خارجية ولا متغيرات MikroTik
            $refs = HotspotBundle::references('sub/p.html', '<img src="../img/a.png?v=2#x"><img srcset="i/b.png 1x, i/c.png 2x"><a href="http://x.com/y.png"></a><img src="$(link-login)">'
                . '<div style="background:url(\'bg/d.jpg\')"></div><link href="/css/e.css" rel="stylesheet"><script src="data:text/javascript,1"></script><img src="../../x.png">');
            sort($refs);
            T::eq(['css/e.css', 'img/a.png', 'sub/bg/d.jpg', 'sub/i/b.png', 'sub/i/c.png'], $refs, 'references resolved inside the folder only');
            T::eq([], HotspotBundle::missing($f), 'nothing missing in a complete folder');
            T::eq(['img/bg.png' => ['css/style.css']], HotspotBundle::missing(array_diff_key($f, ['img/bg.png' => 1])), 'missing file with who points to it');
            // صفحة windows-1256 معلنة تتحوّل إلى UTF-8، وبلا إعلان تُرفض كما كانت
            $legacy = iconv('UTF-8', 'WINDOWS-1256', '<html><head><meta http-equiv="Content-Type" content="text/html; charset=windows-1256"></head><body><p>شبكة النور</p></body></html>');
            $acc = HotspotPage::acceptUpload('status.html', $legacy);
            T::ok($acc['ok'] && $acc['converted'], 'windows-1256 page converted');
            T::contains('شبكة النور', $acc['html']);
            T::contains('charset=utf-8', $acc['html'], 'declared charset updated');
            T::eq(false, HotspotPage::acceptUpload('status.html', iconv('UTF-8', 'WINDOWS-1256', '<html><body>شبكة</body></html>'))['ok'], 'undeclared non UTF-8 still refused');
            T::eq(['ok' => false, 'error' => 'الملف فارغ.'], HotspotBundle::check('img/a.png', 'image', ''), 'empty file refused');
            T::eq(null, HotspotBundle::cleanPath('a/../b.html'));
            T::eq(null, HotspotBundle::cleanPath("a\0b.png"));
            T::eq(null, HotspotBundle::cleanPath('C:\\evil\\x.html'));
            T::eq('img/a b.png', HotspotBundle::cleanPath('\\img\\\\a b.png'), 'backslashes and doubled slashes');
            T::eq('login.html', HotspotBundle::canonical('LOGIN.htm'));
            T::eq('xml/Login.HTM', HotspotBundle::canonical('xml/Login.HTM'), 'only MikroTik pages at the root are renamed');
            // نسخ المتصفح وأنظمة التشغيل
            foreach (['login (1).html' => 'login.html', 'login(2).html' => 'login.html', 'status-2.html' => 'status.html', 'error - Copy.html' => 'error.html', 'Logout copy.htm' => 'logout.html',
                'login.orig.html' => 'login.orig.html', 'terms (1).html' => 'terms (1).html'] as $in => $want) {
                T::eq($want, HotspotBundle::canonical($in), 'canonical: ' . $in);
            }
            $two = HotspotBundle::intake([['path' => null, 'name' => 'login (1).html', 'bytes' => '<html><body>copy</body></html>'], ['path' => null, 'name' => 'login.html', 'bytes' => $f['login.html']]]);
            T::eq($f['login.html'], $two['files']['login.html']['bytes'] ?? null, 'the exactly named page wins over its copy');
            T::eq([['login (1).html', 'اسم مكرر']], $two['skipped'], 'the copy is reported');
            // جذر ملف مضغوط لمجلد قالب بلا login.html، ولا يُحذف مجلد الصور وحده
            T::eq('Template/hotspot', HotspotBundle::root(['Template/hotspot/index.html', 'Template/hotspot/css/a.css']), 'single top folders with pages');
            T::eq('', HotspotBundle::root(['img/a.png', 'img/b.png']), 'a folder of images keeps its folder');
            T::eq('', HotspotBundle::root(['index.html', 'img/a.png']), 'pages at the top');
        } finally {
            Tenant::leave();
        }
    },
    'linked pages: status, alogin and logout show the remaining time, error speaks Arabic, manual pages left alone, originals byte for byte' => static function (Env $env) use ($folder): void {
        $t = $env->tenant('hpl', 3, 10);
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            $f = $folder();
            $f['logout.html'] = "<html><body><script src=\"sn-config.js\"></script><script src=\"" . HotspotSdk::sdkName() . "\"></script><script>SNHotspot.status({onResult:function(){}});</script></body></html>\n";
            HotspotPage::store('custom', ['original' => $f['login.html'], 'original_name' => 'login.html', 'original_from' => 'upload', 'settings' => json_encode(['show_ads' => true])]);
            HotspotBundle::store(array_map(static fn (string $c): array => ['bytes' => $c, 'origin' => 'zip'], array_diff_key($f, ['login.html' => 1])), true);
            $pub = HotspotBundle::published();
            T::eq(array_keys($f), array_values(array_intersect(array_keys($f), array_keys($pub))), 'every file published');
            foreach (['login.html', 'status.html', 'alogin.html', 'error.html'] as $p) {
                T::ok($pub[$p]['linked'], $p . ' linked');
                T::eq(1, substr_count($pub[$p]['content'], HotspotPage::BEGIN), $p . ': one block');
                T::eq($f[$p], HotspotPage::strip($pub[$p]['content']), $p . ': page minus the block = original, byte for byte');
                T::ok(strpos($pub[$p]['content'], HotspotPage::END) < stripos($pub[$p]['content'], '</body>'), $p . ': before </body>');
                $blk = substr($pub[$p]['content'], (int) strpos($pub[$p]['content'], HotspotPage::BEGIN));
                preg_match_all('/\$\(([^)\s]+)/', substr($blk, 0, (int) strpos($blk, HotspotPage::END)), $m);
                T::eq([], array_values(array_diff(array_unique($m[1]), HotspotPage::SERVLET_VARS)), $p . ': the block writes only MikroTik variables');
                foreach (Es5::inlineScripts($pub[$p]['content']) as $js) {
                    if (str_contains($js, 'snD') || str_contains($js, 'SNHotspot') || str_contains($js, 'SN_TR')) {
                        T::eq([], Es5::problems($js), $p . ': block script is ES5');
                    }
                }
            }
            T::contains('SNHotspot.statusBox()', $pub['status.html']['content'], 'status page shows the remaining time and data');
            T::contains('SNHotspot.statusBox()', $pub['alogin.html']['content'], 'after-login page too');
            T::contains('<div id="sn-ads" data-sn-move></div>', $pub['status.html']['content'], 'ads place on the status page');
            T::notContains('sn-ads', $pub['alogin.html']['content'], 'no ads on the short after-login page');
            T::contains("username:snD('$(username-esc)')", $pub['status.html']['content'], 'username from MikroTik');
            T::contains('SN_TR', $pub['error.html']['content'], 'error page translates the MikroTik message');
            T::notContains('<script src="sn-config.js">', $pub['error.html']['content'], 'error page needs no library');
            T::contains('SN_TR', $pub['login.html']['content'], 'login page translates the message MikroTik writes in it');
            T::ok(!$pub['logout.html']['linked'] && $pub['logout.html']['content'] === $f['logout.html'], 'a page linked by hand with SNHotspot.status is left as it is');
            foreach (['redirect.html', 'css/style.css', 'img/logo.png', 'xml/login.html'] as $p) {
                T::ok(!$pub[$p]['linked'] && $pub[$p]['content'] === $f[$p], $p . ' as it is');
            }
            T::eq(true, HotspotBundle::manual('status', $f['logout.html']));
            T::eq(false, HotspotBundle::manual('status', $f['status.html']));
            // الصفحات الثلاث فقط بالبطاقة: الصفحة المحقونة مرتين تبقى بكتلة واحدة
            T::eq($pub['status.html']['content'], HotspotPage::inject($pub['status.html']['content'], HotspotPage::statusBlock(true, false)), 're-linking replaces the block');
            // ترجمة الرسائل: الجدول نفسه في الصفحات الجاهزة وفي صفحات الزبون
            $ready = HotspotPage::readyFiles(['template' => 'simple', 'name' => 'x', 'color' => '#2453d6', 'whatsapp' => '', 'show_prices' => false, 'show_ads' => false, 'logo' => '', 'bg' => '']);
            preg_match('/var SN_TR=\[.*?\];/', $ready['error.html'], $a);
            preg_match('/var SN_TR=\[.*?\];/', $pub['error.html']['content'], $b);
            T::ok(($a[0] ?? '') !== '' && ($a[0] ?? '') === ($b[0] ?? ''), 'same translations as the ready pages');
        } finally {
            Tenant::leave();
        }
    },
    'my folder over HTTP: zip replaces, files add by path, batches, previews with styles and images, downloads, deletes' => static function (Env $env) use ($zipOf, $folder, $png): void {
        $t = $env->tenant('hpu', 3, 10);
        $pdo = $env->db($t['db']);
        $h = $env->owner('hpu');
        $f = $folder();
        $entries = [];
        foreach ($f as $p => $c) {
            $entries['hotspot/' . $p] = $c;
        }
        $zip = $zipOf($env->dir . '/up.zip', $entries + ['hotspot/sn-config.js' => 'old']);
        $h->get($t['path'] . '/hotspot/page');
        $up = $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$zip, 'my-page.zip', 'application/zip']]);
        T::status(302, $up);
        T::contains('preview=1', $up['location'], 'the preview opens after the upload');
        T::eq($f['login.html'], $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'login.html from the zip');
        $rows = $pdo->query('SELECT path, role, origin, content, size, sha1 FROM hotspot_page_files ORDER BY path')->fetchAll();
        $byPath = array_column($rows, null, 'path');
        T::eq(count($f) - 1, count($rows), 'every other file stored');
        foreach ($f as $p => $c) {
            if ($p !== 'login.html') {
                T::ok(isset($byPath[$p]) && $byPath[$p]['content'] === $c && (int) $byPath[$p]['size'] === strlen($c) && $byPath[$p]['sha1'] === sha1($c), $p . ' stored byte for byte');
            }
        }
        T::eq(['status', 'image', 'style'], [$byPath['status.html']['role'], $byPath['img/logo.png']['role'], $byPath['css/style.css']['role']], 'roles');
        $settings = json_decode((string) $pdo->query("SELECT settings FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), true);
        T::eq(count($f), (int) $settings['report']['saved'], 'report: saved');
        T::eq('sn-config.js', $settings['report']['skipped'][0][0] ?? '', 'report: system file not saved');
        $page = $h->get($t['path'] . '/hotspot/page?tab=custom')['body'];
        foreach (['css/style.css', 'img/logo.png', 'xml/login.html', 'مربوطة', 'الحالة', 'بعد الدخول', 'data-hp-folder-list'] as $s) {
            T::contains($s, $page, 'folder list: ' . $s);
        }
        T::notContains('غير موجودة في المجلد', $page, 'nothing missing');
        // ملف منفرد بلا مجلد: يُضاف إلى حيث تشير إليه الأنماط، ويستبدل الموجود بمساره
        $newBg = $png(6, 6, 0xff0000);
        file_put_contents($env->dir . '/bg.png', $newBg);
        file_put_contents($env->dir . '/terms.html', "<html><body>الشروط</body></html>\n");
        $h->get($t['path'] . '/hotspot/page');
        T::status(302, $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$env->dir . '/bg.png', 'bg.png', 'image/png'], 'files[1]' => [$env->dir . '/terms.html', 'terms.html', 'text/html']]));
        T::eq($newBg, $pdo->query("SELECT content FROM hotspot_page_files WHERE path = 'img/bg.png'")->fetchColumn(), 'bg.png replaced at img/bg.png');
        T::eq(0, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_files WHERE path = 'bg.png'")->fetchColumn(), 'not left at the root');
        T::eq(1, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_files WHERE path = 'terms.html'")->fetchColumn(), 'other page added at the root');
        T::eq(count($f), (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn(), 'terms.html added, nothing else changed');
        // على دفعات (المتصفح): الدفعة الأولى ترد JSON، والأخيرة تُبلغ بالمجموع؛ ومسارات المجلد المختار كما هي
        file_put_contents($env->dir . '/a.css', '.a{}');
        file_put_contents($env->dir . '/b.css', '.b{}');
        $h->get($t['path'] . '/hotspot/page');
        $one = $h->upload($t['path'] . '/hotspot/page/custom', ['batch' => '1', 'batches' => '2', 'paths[0]' => 'css/a.css'], ['files[0]' => [$env->dir . '/a.css', 'a.css', 'text/css']], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        T::eq(true, $one['json']['ok'] ?? null, 'batch 1 answers JSON');
        $two = $h->upload($t['path'] . '/hotspot/page/custom', ['batch' => '2', 'batches' => '2', 'paths[0]' => 'css/sub/b.css'], ['files[0]' => [$env->dir . '/b.css', 'b.css', 'text/css']], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        T::ok(($two['json']['ok'] ?? false) && str_contains((string) ($two['json']['message'] ?? ''), '2'), 'last batch reports the total: ' . ($two['json']['message'] ?? ''));
        T::eq(2, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_files WHERE path IN ('css/a.css', 'css/sub/b.css') AND origin = 'folder'")->fetchColumn(), 'folder paths kept');
        // ملف مضغوط تالف: رسالة واضحة ولا يتغير شيء
        $before = (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn();
        file_put_contents($env->dir . '/broken.zip', 'PK' . random_bytes(100));
        $h->get($t['path'] . '/hotspot/page');
        $bad = $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$env->dir . '/broken.zip', 'broken.zip', 'application/zip']], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        T::status(422, $bad, 'broken zip refused');
        T::contains('broken.zip', (string) ($bad['json']['message'] ?? ''));
        T::eq($before, (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn(), 'nothing changed');
        // معاينة كل ملف بنوعه: الصفحات بقيم تجريبية وأنماطها وصورها، والصور data:، والأنماط نصاً، والمسار المجهول 404
        $pv = static fn (string $path): array => $h->ajax('GET', $t['path'] . '/hotspot/page/custom/preview?path=' . rawurlencode($path));
        $sp = $pv('status.html');
        $sh = (string) ($sp['json']['html'] ?? '');
        T::eq(['page', 'status', true, true], [$sp['json']['kind'] ?? null, $sp['json']['role'] ?? null, $sp['json']['complete'] ?? null, $sp['json']['linked'] ?? null], 'status.html is a page, complete and linked');
        T::contains('d0012345', $sh, 'page with sample MikroTik values');
        T::contains('url("data:image/png;base64,', $sh, 'its stylesheet and the image the stylesheet uses inlined');
        // كاملة كما يراها الزبون: كتلة الربط والمكتبة بواجهة وهمية مكان ملف الإعداد، وسياسة تمنع الاتصال بالشبكة
        T::contains('SNHotspot.statusBox()', $sh, 'the status block runs in the preview');
        T::contains('window.XMLHttpRequest=X', $sh, 'mock API instead of the system');
        T::contains('SNHotspot', $sh);
        T::notContains('<script src="sn-config.js">', $sh, 'no real config file');
        T::contains("connect-src 'none'", $sh, 'the preview cannot reach the network');
        T::ok(strpos($sh, "connect-src 'none'") < strpos($sh, 'window.XMLHttpRequest=X'), 'the policy comes before any script');
        T::notContains('http-equiv="refresh"', (string) ($pv('alogin.html')['json']['html'] ?? ''), 'no automatic redirect in the preview');
        // الإطار يبقى على الصفحة: روابط MikroTik والروابط النسبية إلى رابط في النظام يرد 204 (بلا جلسة)
        $stay = $t['path'] . '/hotspot/page/stay/';
        $anon = $env->http();
        $ah = (string) ($pv('alogin.html')['json']['html'] ?? '');
        T::contains('<base href="' . $stay . '" target="_self">', $ah, 'relative links resolve under the stay link');
        T::notContains('example.com', $ah, 'no sample link to another site');
        T::notContains('10.5.50.1', $ah, 'no sample link to the router');
        T::ok(strpos($ah, '<base href=') < strpos($ah, "connect-src 'none'") && strpos($ah, "connect-src 'none'") < strpos($ah, '<script'), 'base, then the policy, then the first script');
        T::contains('window.open=function(){return null;}', $ah, 'popups answered as a popup blocker would, without console errors');
        foreach (['', 'orig', 'status.html?x=1', 'a/b/c.png'] as $rest) {
            $r = $anon->get($stay . $rest);
            T::ok($r['status'] === 204 && $r['body'] === '', 'stay link ' . $rest . ': 204, empty, no login');
        }
        // alogin.html الافتراضية من MikroTik: التحويل بسكربت بعد التحميل يذهب إلى رابط البقاء، والحارس قبل أي سكربت للصفحة
        $mt = "<html>\n<head>\n<title>mikrotik hotspot > redirect</title>\n" . '<meta http-equiv="refresh" content="2; url=$(link-redirect)">'
            . "\n<script language=\"JavaScript\">\nfunction startClock() {\n" . "\tlocation.href = unescape('$(link-redirect-esc)');\n}\n</script>\n</head>\n"
            . '<body onLoad="startClock()">You are logged in <a href="$(link-redirect)">here</a> <a href="$(link-status)">status</a></body>' . "\n</html>\n";
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            $doc = HotspotBundle::previewPage($mt, 'alogin.html', ['alogin.html' => $mt], HotspotPage::sampleVars(), [], '/n/hotspot/page/stay/');
            T::contains("unescape('%2Fn%2Fhotspot%2Fpage%2Fstay%2Forig')", $doc, 'the redirect after login goes to the stay link');
            T::contains('<a href="/n/hotspot/page/stay/orig">here</a> <a href="/n/hotspot/page/stay/status">', $doc, 'MikroTik links too');
            T::notContains('http-equiv="refresh"', $doc);
            T::ok(str_starts_with($doc, '<base href="/n/hotspot/page/stay/" target="_self">'), 'no doctype: the guard opens the document');
            $early = "<!DOCTYPE html>\n<script>var early=1;</script>\n<html><head><title>x</title></head><body>x</body></html>";
            T::ok(str_starts_with(HotspotBundle::previewPage($early, 'x.html', ['x.html' => $early], HotspotPage::sampleVars(), [], '/s/'), "<!DOCTYPE html>\n<base href=\"/s/\""), 'after the doctype (standards mode kept) and before a script that comes before <head>');
            $xhtml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">' . "\n<html><head></head><body>x</body></html>";
            $doc = HotspotBundle::previewPage($xhtml, 'x.html', ['x.html' => $xhtml], HotspotPage::sampleVars(), [], '/s/');
            T::ok(strpos($doc, '<base href="/s/"') > strpos($doc, 'xhtml1-transitional.dtd">'), 'after an XHTML doctype with its XML line');
            // النشر: أنماط الصفحة داخلها، ومسارات الخطوط والصور فيها من مكان الصفحة (الجذر أو مجلد فرعي)، والملفات تبقى على الجهاز
        $ff = ['css/a.css' => "@font-face{src:url(../fonts/t.woff2)}\nbody{background:url('../img/bg.png?v=2') no-repeat}\n.x{background:url(data:image/png;base64,AA==)}\n.y{background:url(https://cdn.example/x.png)}\n.z{background:url(/abs/y.png)}\n@import \"more.css\";</style>",
            'fonts/t.woff2' => 'F', 'img/bg.png' => 'P', 'css/v.css' => '.v{background:url($(link-login-only))}'];
        $page = '<head><link rel="preload" href="css/a.css" as="style"><link rel="stylesheet" media="screen" href="css/a.css"><link rel="stylesheet" href="https://cdn.example/x.css"><link rel="stylesheet" href="css/missing.css"><link rel="stylesheet" href="css/v.css"></head>';
        $root = HotspotBundle::inlineStyles($page, 'login.html', $ff);
        T::contains('<style media="screen">@font-face{src:url("fonts/t.woff2")}', $root, 'root page: font path from the page');
        T::contains("url(\"img/bg.png?v=2\")", $root, 'query kept');
        T::contains('url(data:image/png;base64,AA==)', $root, 'data: kept');
        T::contains('url(https://cdn.example/x.png)', $root, 'external kept');
        T::contains('url(/abs/y.png)', $root, 'root-absolute kept');
        T::contains('@import "css/more.css"', $root, '@import path from the page');
        T::contains('<\/style>', $root, 'a </style inside the stylesheet cannot close the tag');
        T::contains('<link rel="preload" href="css/a.css" as="style">', $root, 'preload left alone');
        T::contains('<link rel="stylesheet" href="https://cdn.example/x.css">', $root, 'external stylesheet left alone');
        T::contains('<link rel="stylesheet" href="css/missing.css">', $root, 'missing file left alone');
        T::contains('<link rel="stylesheet" href="css/v.css">', $root, 'stylesheet with $( stays a file');
        T::contains('<link rel="stylesheet" media="screen" href="css/a.css">', HotspotBundle::inlineStyles($page, 'xml/login.html', $ff), 'page in a folder: css/a.css means xml/css/a.css, not there, left alone');
        T::contains('url("../fonts/t.woff2")', HotspotBundle::inlineStyles('<link rel="stylesheet" href="../css/a.css">', 'xml/login.html', $ff), 'page in a folder linking ../css');
        // الصفحة الجاهزة: صفحة بعد الدخول بلا تحديث تلقائي في المعاينة، وروابطها إلى رابط البقاء
            $ready = HotspotPage::previewDocument(HotspotPage::readyFiles(HotspotPage::readySettings()), 'alogin.html', null, [], '/n/hotspot/page/stay/');
            T::notContains('http-equiv="refresh"', $ready, 'ready page after login: no automatic redirect in the preview');
            T::contains('href="/n/hotspot/page/stay/orig"', $ready, 'ready page: links to the stay link');
            T::notContains('example.com', $ready);
            T::contains('http-equiv="refresh"', HotspotPage::readyFiles(HotspotPage::readySettings())['alogin.html'], 'the page sent to MikroTik keeps its redirect');
        } finally {
            Tenant::leave();
        }
        T::contains('SN_TR', (string) ($pv('error.html')['json']['html'] ?? ''), 'error page with its Arabic message');
        T::eq(['image', 'data:image/png;base64,' . base64_encode($f['img/logo.png'])], [$pv('img/logo.png')['json']['kind'] ?? null, $pv('img/logo.png')['json']['data'] ?? null], 'image as data:');
        T::eq(['text', $f['css/style.css']], [$pv('css/style.css')['json']['kind'] ?? null, $pv('css/style.css')['json']['text'] ?? null], 'stylesheet as text');
        T::eq('page', $pv('login.html')['json']['kind'] ?? null, 'login.html');
        T::eq('page', $pv('xml/login.html')['json']['kind'] ?? null, 'any page of the folder');
        T::status(404, $pv('../config/config.php'), 'unsafe path');
        T::status(404, $pv('img/none.png'), 'unknown file');
        T::ok(!preg_match('/[\x{0600}-\x{06FF}]/u', $sp['body']) && str_contains((string) $sp['json']['html'], 'خروج'), 'the customer\'s Arabic travels escaped');
        $h->get($t['path'] . '/lang/en');
        T::contains('dir="ltr"', $h->get($t['path'] . '/hotspot/page?tab=custom')['body'], 'English interface on');
        T::contains('خروج', (string) ($pv('status.html')['json']['html'] ?? ''), 'English interface: the customer\'s page is not translated');
        T::contains('خروج', (string) ($h->ajax('GET', $t['path'] . '/hotspot/page/custom/source?page=status')['json']['html'] ?? ''), 'English interface: picker source not translated');
        $h->get($t['path'] . '/lang/ar');
        // المعاينة: الصفحة بقيم تجريبية والأنماط والصور مضمّنة، وصفحة غير موجودة 404
        $src = $h->ajax('GET', $t['path'] . '/hotspot/page/custom/source?page=status');
        T::ok(($src['json']['ok'] ?? false), 'status preview');
        T::contains('<style>body{margin:0;background:#0b1020 url("data:image/png;base64,', $src['json']['html'] ?? '', 'stylesheet and its image inlined');
        T::contains('d0012345', $src['json']['html'] ?? '', 'sample MikroTik values');
        $login = $h->ajax('GET', $t['path'] . '/hotspot/page/custom/source');
        T::contains('src="data:image/png;base64,', $login['json']['html'] ?? '', 'login preview shows the logo');
        T::ok(isset($login['json']['detect']['form']), 'picker data kept for login');
        T::status(404, $h->ajax('GET', $t['path'] . '/hotspot/page/custom/source?page=radvert'), 'page not in the folder');
        // التنزيل: ملف واحد كما رُفع (معزول)، والمجلد مضغوطاً أصلاً ومربوطاً
        $id = (int) $pdo->query("SELECT id FROM hotspot_page_files WHERE path = 'status.html'")->fetchColumn();
        $one = $h->get($t['path'] . '/hotspot/page/custom/file/' . $id);
        T::eq($f['status.html'], $one['body'], 'file download as uploaded');
        T::contains('attachment', $one['headers']['content-disposition'] ?? '');
        T::contains('sandbox', $one['headers']['content-security-policy'] ?? '');
        foreach (['orig' => false, 'linked' => true] as $which => $isLinked) {
            $res = $h->get($t['path'] . '/hotspot/page/custom/zip/' . $which);
            T::status(200, $res);
            file_put_contents($env->dir . '/dl.zip', $res['body']);
            $z = new ZipArchive();
            T::eq(true, $z->open($env->dir . '/dl.zip'), $which . ' zip opens');
            T::eq($f['img/logo.png'], $z->getFromName('img/logo.png'), $which . ': image as uploaded');
            $status = (string) $z->getFromName('status.html');
            T::eq($isLinked, str_contains($status, HotspotPage::BEGIN), $which . ': status.html ' . ($isLinked ? 'linked' : 'original'));
            T::eq($isLinked, $z->locateName($t['slug'] . '.js') !== false, $which . ': library under the network name');
            $z->close();
        }
        // حذف ملف، ثم ملف مضغوط بلا login.html يستبدل الملفات الأخرى ويبقي login.html
        $h->get($t['path'] . '/hotspot/page');
        T::status(302, $h->post($t['path'] . '/hotspot/page/custom/file/' . $id . '/delete'));
        T::eq(0, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_files WHERE path = 'status.html'")->fetchColumn(), 'file deleted');
        $h->get($t['path'] . '/hotspot/page');
        T::status(302, $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$zipOf($env->dir . '/assets.zip', ['error.html' => $f['error.html'], 'img/logo.png' => $f['img/logo.png']]), 'assets.zip', 'application/zip']]));
        $left = $pdo->query('SELECT path FROM hotspot_page_files ORDER BY path')->fetchAll(PDO::FETCH_COLUMN);
        T::eq(['error.html', 'img/logo.png'], $left, 'zip replaced the other files');
        T::eq($f['login.html'], $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'login.html kept');
        T::contains('غير موجودة في المجلد', $h->get($t['path'] . '/hotspot/page?tab=custom')['body'], 'missing styles shown');
        // حذف الكل
        $h->get($t['path'] . '/hotspot/page');
        T::status(302, $h->post($t['path'] . '/hotspot/page/custom/delete'));
        T::eq(0, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn() + (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn(), 'my page deleted');
        foreach (['hotspot.page.upload', 'hotspot.page.file_delete', 'hotspot.page.delete'] as $a) {
            T::ok((int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = '$a'")->fetchColumn() >= 1, 'audit: ' . $a);
        }
        // صفحة الدخول باسم آخر في مجلد قالب (index.html) ولا login.html في المجلد: هي صفحة الدخول
        $h->get($t['path'] . '/hotspot/page');
        $tpl = $zipOf($env->dir . '/tpl.zip', ['Template/index.html' => $f['login.html'], 'Template/terms/terms.html' => '<html><body>t</body></html>', 'Template/css/style.css' => $f['css/style.css']]);
        T::status(302, $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$tpl, 'tpl.zip', 'application/zip']]));
        T::eq($f['login.html'], $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'index.html became login.html');
        T::eq(['css/style.css', 'terms/terms.html'], $pdo->query('SELECT path FROM hotspot_page_files ORDER BY path')->fetchAll(PDO::FETCH_COLUMN), 'the rest under the template folder');
        $settings = json_decode((string) $pdo->query("SELECT settings FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), true);
        T::eq('index.html', $settings['report']['login_from'] ?? null, 'reported');
        T::contains('index.html', $h->get($t['path'] . '/hotspot/page?tab=custom')['body'], 'shown in the folder');
        // وحين يكون login.html موجوداً تبقى الصفحة الأخرى باسمها
        file_put_contents($env->dir . '/about.html', "<html><body>عن الشبكة</body></html>\n");
        $h->get($t['path'] . '/hotspot/page');
        $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$env->dir . '/about.html', 'about.html', 'text/html']]);
        T::eq($f['login.html'], $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'login.html kept');
        T::eq(1, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_files WHERE path = 'about.html'")->fetchColumn(), 'about.html added under its name');
        $h->get($t['path'] . '/hotspot/page');
        $h->post($t['path'] . '/hotspot/page/custom/delete');
        // صلاحية: موظف بلا hotspot.manage لا يرفع ولا يحذف
        $env->employee('hpu', 'hpviewer', 'ViewPass123', ['routers.view']);
        $v = $env->owner('hpu', ['hpviewer', 'ViewPass123']);
        $v->get($t['path'] . '/routers');
        T::status(403, $v->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$zip, 'my-page.zip', 'application/zip']]), 'upload needs hotspot.manage');
        T::eq(0, (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn(), 'nothing stored');
    },
    // ---------------------------------------------------------------- النشر والاسترجاع
    'deploy the ready page on every MikroTik: fetch from the system, html-directory switched last, walled garden, restore puts it back' => static function (Env $env) use ($fakeRouter, $addRouter, $runJob, $fetches): void {
        $t = $env->tenant('hpd', 3, 10);
        $pdo = $env->db($t['db']);
        $pdo->exec('UPDATE routers SET is_active = 0');
        $customer = '<html><body>customer page</body></html>';
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hotspot1', 'profile' => 'hsprof1', 'interface' => 'bridge']],
            'profiles' => [['.id' => '*1', 'name' => 'default', 'html-directory' => 'hotspot'], ['.id' => '*2', 'name' => 'hsprof1', 'html-directory' => 'hotspot', 'html-directory-override' => '']],
            'files' => ['hotspot' => ['type' => 'directory', 'contents' => ''], 'hotspot/login.html' => ['type' => 'file', 'contents' => base64_encode($customer)]],
        ]);
        // جهاز ثانٍ مطفأ (منفذ لا يرد): فشله لا يوقف الأول
        $dead = Env::freePort();
        try {
            $r1 = $addRouter($pdo, 'hp-ok', $port);
            $r2 = $addRouter($pdo, 'hp-dead', $dead);
            $h = $env->owner('hpd');
            $h->get($t['path'] . '/hotspot/page');
            $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'glass', 'name' => 'شبكة النشر', 'color' => '#0e7490', 'show_prices' => '1', 'show_ads' => '1']);
            $h->get($t['path'] . '/hotspot/page');
            $job = $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'ready', 'routers' => [$r1['id'], $r2['id']]]));
            T::eq('done', $job['status'] ?? null, 'job finished');
            T::eq(1, (int) ($job['errors'] ?? -1), 'one device failed, the other did not stop');
            $log = implode("\n", $job['log'] ?? []);
            T::contains('✔ hp-ok', $log, 'result for the working device');
            T::contains('✘ hp-dead', $log, 'clear reason for the dead device');
            $st = $read();
            $f = $fetches($st);
            $panel = $env->base . $t['path'];
            $dst = array_column($f, 1);
            foreach (HotspotPage::READY_PAGES as $page) {
                T::ok(in_array('madix-page/' . $page, $dst, true), 'fetched ' . $page);
            }
            T::ok(in_array('madix-page/' . $t['slug'] . '.js', $dst, true) && in_array('madix-page/sn-config.js', $dst, true), 'library under the network name and sn-config.js');
            T::ok(!in_array('madix-page/sohaibnet.js', $dst, true), 'no sohaibnet.js on a router that never had it');
            foreach ($f as [$url]) {
                T::ok(str_starts_with($url, $panel . '/hotspot/'), 'files come from the system: ' . $url);
                if (str_contains($url, '/hotspot/page/files/')) {
                    T::contains('/hotspot/page/files/' . $r1['router_key'] . '/', $url, 'URL carries the device key');
                }
            }
            // الملف على الجهاز = الصفحة المولّدة
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            $ready = HotspotPage::savedReadyFiles();
            $expect = HotspotSdk::withConfig($ready['login.html'], \App\Core\DB::row('SELECT * FROM routers WHERE id = ?', [$r1['id']]));
            Tenant::leave();
            $onDevice = base64_decode($st['files']['madix-page/login.html']['contents']);
            T::eq($expect, $onDevice, 'login.html on the device = the generated page with its device settings inside');
            // إعداد الجهاز داخل الصفحة: متصفح الزبون لا يستعمل نسخة قديمة محفوظة من sn-config.js بمفتاح جهاز محذوف
            T::contains('window.SN_CONFIG={', $onDevice, 'device settings written in the page');
            T::contains($r1['router_key'], $onDevice, 'with this device key');
            T::notContains('<script src="sn-config.js">', $onDevice, 'no separate config file to go stale in the browser');
            T::ok(strpos($onDevice, 'window.SN_CONFIG={') < strpos($onDevice, '<script src="' . $t['slug'] . '.js">'), 'settings before the library');
            preg_match_all('/\$\(([^)\s]+)/', $onDevice, $vars);
            T::eq([], array_values(array_diff(array_unique($vars[1]), array_merge(HotspotPage::SERVLET_VARS, ['if', 'elif', 'else', 'endif']))), 'only MikroTik variables after the settings are written in');
            // html-directory يتغير بعد كل التنزيلات فقط
            $cmds = array_column($st['log'], 'cmd');
            $lastFetch = max(array_keys($cmds, '/tool/fetch'));
            $set = array_keys($cmds, '/ip/hotspot/profile/set');
            T::ok($set && min($set) > $lastFetch, 'profile switched after every file arrived');
            $prof = array_column($st['profiles'], null, 'name');
            T::eq('madix-page', $prof['hsprof1']['html-directory'], 'profile in use points to the new folder');
            T::eq('hotspot', $prof['default']['html-directory'], 'profile not in use untouched');
            T::eq($customer, base64_decode($st['files']['hotspot/login.html']['contents']), 'customer page untouched');
            T::ok(in_array(parse_url($env->base, PHP_URL_HOST), array_column($st['walled'], 'dst-host'), true), 'walled garden');
            $row = $pdo->query('SELECT * FROM hotspot_page_deploys WHERE router_id = ' . (int) $r1['id'] . ' ORDER BY id DESC LIMIT 1')->fetch();
            T::eq(['deployed', 'ready', 'madix-page'], [$row['status'], $row['mode'], $row['dir']]);
            T::eq([['name' => 'hsprof1', 'dir' => 'hotspot', 'override' => '']], json_decode($row['old_dirs'], true), 'old folder stored');
            $failed = $pdo->query('SELECT * FROM hotspot_page_deploys WHERE router_id = ' . (int) $r2['id'] . ' ORDER BY id DESC LIMIT 1')->fetch();
            T::eq('failed', $failed['status']);
            T::ok($failed['message'] !== '', 'reason stored');
            // إعادة النشر لا تستبدل المجلد القديم بـ madix-page
            $h->get($t['path'] . '/hotspot/page');
            $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'ready', 'routers' => [$r1['id']]]));
            $row2 = $pdo->query('SELECT * FROM hotspot_page_deploys WHERE router_id = ' . (int) $r1['id'] . ' ORDER BY id DESC LIMIT 1')->fetch();
            T::eq(json_decode($row['old_dirs'], true), json_decode($row2['old_dirs'], true), 'redeploy keeps the original old folder');
            // الصفحة تعرض حالة كل جهاز
            $page = $h->get($t['path'] . '/hotspot/page')['body'];
            T::contains('madix-page', $page);
            T::contains('فشل النشر', $page);
            // الاسترجاع
            $h->get($t['path'] . '/hotspot/page');
            $job = $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/restore', ['routers' => [$r1['id']]]));
            T::eq('done', $job['status'] ?? null);
            $st = $read();
            T::eq('hotspot', array_column($st['profiles'], null, 'name')['hsprof1']['html-directory'], 'restore puts html-directory back');
            T::eq('restored', $pdo->query('SELECT status FROM hotspot_page_deploys WHERE router_id = ' . (int) $r1['id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn());
            foreach (['hotspot.page.save', 'hotspot.page.deploy', 'hotspot.page.deploy_failed', 'hotspot.page.restore'] as $a) {
                T::ok((int) $pdo->query("SELECT COUNT(*) FROM audit_log WHERE action = '$a'")->fetchColumn() >= 1, 'audit: ' . $a);
            }
            // ملف الجهاز لا يُعرض صفحةً في متصفح على نطاق النظام (تنزيل معزول بلا سكربتات)
            $f = $env->http()->get($t['path'] . '/hotspot/page/files/' . $r1['router_key'] . '/ready-login.html');
            T::status(200, $f);
            T::contains('attachment', $f['headers']['content-disposition'] ?? '', 'served as a download');
            T::contains('sandbox', $f['headers']['content-security-policy'] ?? '', 'sandboxed if opened');
            T::eq('nosniff', $f['headers']['x-content-type-options'] ?? '', 'no sniffing');
            T::notContains('text/html', $f['headers']['content-type'] ?? '', 'not served as a page');
            // ملفات الجهاز لا تُخدم لمفتاح غير معروف
            T::status(404, $env->http()->get($t['path'] . '/hotspot/page/files/' . str_repeat('0', 32) . '/ready-login.html'));
            T::status(404, $env->http()->get($t['path'] . '/hotspot/page/files/' . $r1['router_key'] . '/ready-nothing.html'));
        } finally {
            $stop();
        }
    },
    'flash storage, html-directory-override, fetch failure leaves the hotspot untouched' => static function (Env $env) use ($fakeRouter, $addRouter): void {
        $t = $env->tenant('hpd', 3, 10);
        $pdo = $env->db($t['db']);
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hs', 'profile' => 'p1']],
            'profiles' => [['.id' => '*1', 'name' => 'p1', 'html-directory' => 'flash/hotspot', 'html-directory-override' => 'flash/custom']],
            'files' => ['flash' => ['type' => 'disk', 'contents' => ''], 'flash/hotspot/sohaibnet.js' => ['type' => 'file', 'contents' => base64_encode('old')], 'flash/custom/login.html' => ['type' => 'file', 'contents' => base64_encode('<html></html>')]],
        ]);
        try {
            $r = $addRouter($pdo, 'hp-flash', $port);
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            try {
                $res = App\Services\HotspotPageDeploy::deploy($r, 'ready');
                T::ok($res['ok'], 'deploy on flash: ' . $res['message']);
                $p = $read()['profiles'][0];
                T::eq(['flash/madix-page', 'flash/madix-page'], [$p['html-directory'], $p['html-directory-override']], 'flash folder, override followed');
                T::ok(App\Services\HotspotPageDeploy::restore($r)['ok'], 'restore');
                $p = $read()['profiles'][0];
                T::eq(['flash/hotspot', 'flash/custom'], [$p['html-directory'], $p['html-directory-override']], 'both values back');
                // فشل تنزيل ملف: Hot Spot يبقى على صفحته
                $write(['fail_fetch' => 'ready-status.html']);
                $res = App\Services\HotspotPageDeploy::deploy($r, 'ready');
                T::eq(false, $res['ok'], 'failed fetch reported');
                T::ok($res['message'] !== '', 'with a reason: ' . $res['message']);
                $p = $read()['profiles'][0];
                T::eq(['flash/hotspot', 'flash/custom'], [$p['html-directory'], $p['html-directory-override']], 'hotspot still on its page');
            } finally {
                Tenant::leave();
            }
        } finally {
            $stop();
        }
    },
    'deploy my page into the customer folder with login.orig.html; restore; read from RouterOS 7 and refuse on 6' => static function (Env $env) use ($fakeRouter, $addRouter, $runJob): void {
        $t = $env->tenant('hpd', 3, 10);
        $pdo = $env->db($t['db']);
        $customer = "<!doctype html><html><body><form name=\"login\" action=\"$(link-login-only)\"><input name=\"username\"><button>دخول</button></form></body></html>\n";
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hs', 'profile' => 'p1']],
            'profiles' => [['.id' => '*1', 'name' => 'p1', 'html-directory' => 'hotspot', 'html-directory-override' => '']],
            'files' => ['hotspot/login.html' => ['type' => 'file', 'contents' => base64_encode($customer)], 'hotspot/sohaibnet.js' => ['type' => 'file', 'contents' => base64_encode('old sdk')]],
        ]);
        try {
            $r = $addRouter($pdo, 'hp-custom', $port);
            $h = $env->owner('hpd');
            // قراءة login.html من الجهاز (RouterOS 7)
            $h->get($t['path'] . '/hotspot/page');
            T::status(302, $h->post($t['path'] . '/hotspot/page/custom/read', ['router' => $r['id']]));
            T::eq($customer, $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'read from the device, byte for byte');
            $job = $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'custom', 'routers' => [$r['id']]]));
            T::eq('done', $job['status'] ?? null);
            T::eq(0, (int) ($job['errors'] ?? -1), implode(' | ', $job['log'] ?? []));
            $st = $read();
            $linked = base64_decode($st['files']['hotspot/login.html']['contents']);
            T::eq($customer, base64_decode($st['files']['hotspot/login.orig.html']['contents']), 'original saved as login.orig.html');
            T::eq($customer, HotspotPage::strip($linked), 'linked page minus the block = original');
            T::eq(1, substr_count($linked, HotspotPage::BEGIN), 'one block');
            T::ok(isset($st['files']['hotspot/' . $t['slug'] . '.js'], $st['files']['hotspot/sn-config.js']), 'library and config beside the page');
            T::ok(base64_decode($st['files']['hotspot/sohaibnet.js']['contents']) !== 'old sdk', 'sohaibnet.js refreshed where an old page uses it');
            T::eq('hotspot', $read()['profiles'][0]['html-directory'], 'html-directory unchanged in this mode');
            // التبديل إلى الصفحة الجاهزة يعيد الأصل أولاً، والاسترجاع بعدها يرجع الكل كما كان
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            try {
                T::ok(App\Services\HotspotPageDeploy::deploy($r, 'ready')['ok'], 'switch to ready');
                $st = $read();
                T::eq($customer, base64_decode($st['files']['hotspot/login.html']['contents']), 'original back in the customer folder');
                T::eq('madix-page', $st['profiles'][0]['html-directory']);
                T::ok(App\Services\HotspotPageDeploy::restore($r)['ok']);
                T::eq('hotspot', $read()['profiles'][0]['html-directory'], 'customer folder served again');
                T::ok(App\Services\HotspotPageDeploy::deploy($r, 'custom')['ok'], 'custom again');
                T::ok(App\Services\HotspotPageDeploy::restore($r)['ok'], 'restore custom');
                T::eq($customer, base64_decode($read()['files']['hotspot/login.html']['contents']), 'restore puts the original back');
                // RouterOS 6: لا /file/read
                $write(['ros' => 6]);
                $res = App\Services\HotspotPageDeploy::readLogin($r);
                T::eq(false, $res['ok']);
                T::contains('7.13', $res['message'], 'clear reason on RouterOS 6');
            } finally {
                Tenant::leave();
            }
            // عزل الشبكات: جهاز شبكة أخرى لا يُنشر عليه من هذه الشبكة
            $tb = $env->tenant('hpb', 5, 20);
            $other = (int) $env->db($tb['db'])->query('SELECT id FROM routers ORDER BY id LIMIT 1')->fetchColumn();
            $h->get($t['path'] . '/hotspot/page');
            $res = $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'ready', 'routers' => [$other + 100000]]);
            T::notContains('/jobs/', $res['location'], 'no job for routers outside this network');
        } finally {
            $stop();
        }
    },
    'deploy my whole folder: files in the customer folder, pages linked, login.html last, unchanged files not sent again, restore brings every original back' => static function (Env $env) use ($fakeRouter, $addRouter, $runJob, $fetches, $zipOf, $folder, $png): void {
        $t = $env->tenant('hpf', 3, 10);
        $pdo = $env->db($t['db']);
        $pdo->exec('UPDATE routers SET is_active = 0');
        $f = $folder();
        $entries = [];
        foreach ($f as $p => $c) {
            $entries['hotspot/' . $p] = $c;
        }
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hs', 'profile' => 'p1', 'interface' => 'bridge']],
            'profiles' => [['.id' => '*1', 'name' => 'p1', 'html-directory' => 'hotspot', 'html-directory-override' => '']],
            'files' => ['hotspot' => ['type' => 'directory', 'contents' => ''], 'hotspot/login.html' => ['type' => 'file', 'contents' => base64_encode('<html>old login</html>')],
                'hotspot/status.html' => ['type' => 'file', 'contents' => base64_encode('<html>old status</html>')], 'hotspot/md5.js' => ['type' => 'file', 'contents' => base64_encode('function hexMD5(){}')]],
        ]);
        try {
            $r = $addRouter($pdo, 'hp-folder', $port);
            $h = $env->owner('hpf');
            $h->get($t['path'] . '/hotspot/page');
            T::status(302, $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$zipOf($env->dir . '/deploy.zip', $entries), 'deploy.zip', 'application/zip']]));
            $h->get($t['path'] . '/hotspot/page');
            $job = $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'custom', 'routers' => [$r['id']]]));
            T::eq(['done', 0], [$job['status'] ?? null, (int) ($job['errors'] ?? -1)], implode(' | ', $job['log'] ?? []));
            $st = $read();
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            $pub = HotspotBundle::published();
            $dev = \App\Core\DB::row('SELECT * FROM routers WHERE id = ?', [$r['id']]);
            $bundle = HotspotBundle::all();
            foreach ($pub as $p => $x) {
                $pub[$p]['expect'] = $x['linked'] ? HotspotPageDeploy::pageOnDevice($x['content'], (string) $p, $dev, $bundle) : $x['content'];
            }
            Tenant::leave();
            foreach ($pub as $p => $x) {
                T::eq($x['expect'], base64_decode($st['files']['hotspot/' . $p]['contents'] ?? ''), 'on the device: ' . $p . ($x['linked'] ? ' (linked, device settings inside)' : ''));
            }
            $loginOnDevice = base64_decode($st['files']['hotspot/login.html']['contents'] ?? '');
            T::ok(str_contains($loginOnDevice, 'window.SN_CONFIG={') && str_contains($loginOnDevice, $dev['router_key']) && !str_contains($loginOnDevice, '<script src="sn-config.js">'), 'my login.html carries this device settings inside');
            // أنماط الصفحة داخلها على الجهاز: لا تُخرّبها نسخة قديمة محفوظة من ملف أنماط بالاسم نفسه من تصميم سابق
            T::ok(!preg_match('/<link[^>]*stylesheet[^>]*css\/style\.css/', $loginOnDevice) && str_contains($loginOnDevice, '<style>'), 'my login.html carries its stylesheet inside');
            T::ok(isset($st['files']['hotspot/css/style.css']), 'the stylesheet file itself still on the device');
            T::eq($f['login.html'], base64_decode($st['files']['hotspot/login.orig.html']['contents']), 'login.orig.html');
            T::ok(isset($st['files']['hotspot/' . $t['slug'] . '.js'], $st['files']['hotspot/sn-config.js']), 'library and config beside the pages');
            T::eq('function hexMD5(){}', base64_decode($st['files']['hotspot/md5.js']['contents']), 'files not in the folder stay as they were');
            $order = array_column($fetches($st), 1);
            T::eq('hotspot/login.html', end($order), 'login.html is the last file');
            T::ok(array_search('hotspot/img/logo.png', $order, true) < array_search('hotspot/' . $t['slug'] . '.js', $order, true)
                && array_search('hotspot/' . $t['slug'] . '.js', $order, true) < array_search('hotspot/status.html', $order, true), 'styles and images, then the library, then the pages');
            foreach ($fetches($st) as [$url]) {
                T::ok(preg_match('#/hotspot/page/files/' . $r['router_key'] . '/(b|l)-[a-f0-9]{40}$|/hotspot/sdk/#', $url) === 1, 'content-addressed URL: ' . $url);
            }
            T::eq('hotspot', $read()['profiles'][0]['html-directory'], 'html-directory unchanged in this mode');
            $rec = $pdo->query('SELECT * FROM hotspot_page_deploys WHERE router_id = ' . (int) $r['id'] . ' ORDER BY id DESC LIMIT 1')->fetch();
            T::eq(['deployed', 'custom'], [$rec['status'], $rec['mode']]);
            $orig = json_decode((string) $rec['originals'], true);
            T::eq(['alogin.html', 'error.html', 'status.html'], array_values(array_intersect(['alogin.html', 'error.html', 'status.html'], array_keys($orig))), 'originals kept for restore');
            T::eq($f['status.html'], $orig['status.html'] ?? null);
            T::eq(count($pub) + 1, count(json_decode((string) $rec['files'], true)), 'every file in the record (and login.orig.html)');
            // إعادة النشر: الملفات التي لم تتغير ولا تزال على الجهاز بحجمها لا تُنزَّل من جديد، والصفحات المربوطة تُنزَّل دائماً
            $write(['log' => []]);
            $h->get($t['path'] . '/hotspot/page');
            $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'custom', 'routers' => [$r['id']]]));
            $again = $fetches($read());
            T::eq([], array_values(array_filter($again, static fn ($x) => str_contains($x[0], '/b-') && $x[1] !== 'hotspot/login.orig.html')), 'unchanged files not sent again');
            T::eq(5, count(array_filter($again, static fn ($x) => str_contains($x[0], '/l-'))), 'the five linked pages sent again');
            // ملف تغيّر: هو وحده يُنزَّل
            file_put_contents($env->dir . '/style.css', 'body{color:red}');
            $h->get($t['path'] . '/hotspot/page');
            $h->upload($t['path'] . '/hotspot/page/custom', [], ['files[0]' => [$env->dir . '/style.css', 'style.css', 'text/css']]);
            $write(['log' => []]);
            $h->get($t['path'] . '/hotspot/page');
            $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'custom', 'routers' => [$r['id']]]));
            $assets = array_values(array_filter($fetches($read()), static fn ($x) => str_contains($x[0], '/b-') && $x[1] !== 'hotspot/login.orig.html'));
            T::eq([['hotspot/css/style.css']], array_map(static fn ($x) => [$x[1]], $assets), 'only the changed file sent');
            T::eq('body{color:red}', base64_decode($read()['files']['hotspot/css/style.css']['contents']), 'new style on the device');
            // الاسترجاع: كل صفحة مربوطة تعود إلى أصلها، والملفات الأخرى كما هي
            $h->get($t['path'] . '/hotspot/page');
            T::eq('done', $runJob($h, $t, $h->post($t['path'] . '/hotspot/page/restore', ['routers' => [$r['id']]]))['status'] ?? null);
            $st = $read();
            foreach (['login.html', 'status.html', 'alogin.html', 'error.html'] as $p) {
                T::eq($f[$p], base64_decode($st['files']['hotspot/' . $p]['contents']), 'restored original: ' . $p);
            }
            T::eq($f['img/logo.png'], base64_decode($st['files']['hotspot/img/logo.png']['contents']), 'images stay');
            // التبديل إلى الصفحة الجاهزة يعيد الأصول أولاً، والاسترجاع بعدها يعيد المجلد
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            try {
                T::ok(HotspotPageDeploy::deploy($r, 'custom')['ok'], 'custom again');
                T::ok(str_contains(base64_decode($read()['files']['hotspot/status.html']['contents']), HotspotPage::BEGIN), 'status.html linked again');
                T::ok(HotspotPageDeploy::deploy($r, 'ready')['ok'], 'switch to ready');
                $st = $read();
                T::eq($f['status.html'], base64_decode($st['files']['hotspot/status.html']['contents']), 'originals back before the switch');
                T::eq('madix-page', $st['profiles'][0]['html-directory']);
                T::ok(HotspotPageDeploy::restore($r)['ok']);
                T::eq('hotspot', $read()['profiles'][0]['html-directory'], 'customer folder served again');
            } finally {
                Tenant::leave();
            }
            // تبويب Hot Spot في صفحة الجهاز: الخوادم وملفات المجلد والحالة، وأزرار النشر لمن يملك hotspot.manage فقط
            $tab = $h->ajax('GET', $t['path'] . '/routers/' . $r['id'] . '?tab=hotspot&fragment=1');
            $html = (string) ($tab['json']['html'] ?? '');
            T::ok($tab['json']['ok'] ?? false, 'hotspot tab loads from the device');
            foreach (['خوادم Hot Spot', 'bridge', 'hotspot', 'css/style.css', 'img/logo.png', 'md5.js', 'login.orig.html', 'ربط النظام', $t['slug'] . '.js', '/hotspot/page/deploy', 'نشر صفحتي', 'تعديل الصفحة'] as $s) {
                T::contains($s, $html, 'hotspot tab: ' . $s);
            }
            $page = $h->get($t['path'] . '/routers/' . $r['id'] . '?tab=hotspot')['body'];
            T::contains('data-tabs-prev', $page, 'section arrows');
            T::contains('data-tabs-next', $page);
            T::contains('class="panel router-tabs is-bare"', $page, 'hotspot tab full width on phones');
            T::contains('class="panel router-tabs is-card"', $h->get($t['path'] . '/routers/' . $r['id'] . '?tab=active')['body'], 'tables in one card');
            T::ok(strpos($page, '?tab=overview') < strpos($page, '?tab=hotspot') && strpos($page, '?tab=hotspot') < strpos($page, '?tab=active'), 'hotspot is the second section');
            $env->employee('hpf', 'hpview', 'ViewPass123', ['routers.view']);
            $v = $env->owner('hpf', ['hpview', 'ViewPass123']);
            $vt = (string) ($v->ajax('GET', $t['path'] . '/routers/' . $r['id'] . '?tab=hotspot&fragment=1')['json']['html'] ?? '');
            T::contains('خوادم Hot Spot', $vt, 'viewer sees the hotspot');
            T::notContains('/hotspot/page/deploy', $vt, 'viewer has no deploy buttons');
        } finally {
            $stop();
        }
    },
    'deploy resumes across steps one file at a time; a page changed mid-way fails cleanly and the device keeps its page' => static function (Env $env) use ($fakeRouter, $addRouter, $folder, $cronFresh): void {
        $t = $env->tenant('hpr', 3, 10);
        $pdo = $env->db($t['db']);
        $cronFresh($pdo);
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hs', 'profile' => 'p1']],
            'profiles' => [['.id' => '*1', 'name' => 'p1', 'html-directory' => 'hotspot', 'html-directory-override' => '']],
            'files' => ['hotspot/login.html' => ['type' => 'file', 'contents' => base64_encode('<html>customer</html>')]],
        ]);
        try {
            $r = $addRouter($pdo, 'hp-steps', $port);
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            try {
                $f = $folder();
                HotspotPage::store('custom', ['original' => $f['login.html'], 'original_name' => 'login.html', 'original_from' => 'upload', 'settings' => json_encode(['show_ads' => true])]);
                HotspotBundle::store(array_map(static fn (string $c): array => ['bytes' => $c, 'origin' => 'zip'], array_diff_key($f, ['login.html' => 1])), true);
                // المهلة انتهت قبل البدء: ملف واحد في كل خطوة، والسياق يحمل الموضع
                $ctx = null;
                $seen = [];
                for ($i = 0; $i < 100; $i++) {
                    $res = HotspotPageDeploy::deployStep($r, 'custom', null, $ctx, microtime(true) - 1);
                    if ($res['done']) {
                        break;
                    }
                    $seen[] = $res['progress'][0];
                    $ctx = $res['ctx'];
                }
                T::ok($res['ok'], 'finished: ' . $res['message']);
                $n = count($ctx['ops']);
                T::eq(range(1, $n - 1), $seen, 'one file per step (' . $n . ' files)');
                T::eq(1, (int) $pdo->query("SELECT COUNT(*) FROM hotspot_page_deploys WHERE status = 'deployed'")->fetchColumn(), 'one record for the whole deploy');
                // صفحة تتغير بعد التخطيط: رابطها القديم لم يعد يُخدم، فيفشل النشر بسبب واضح ولا يصل login.html الجديد
                $before = $read()['files']['hotspot/login.html']['contents'];
                $res = HotspotPageDeploy::deployStep($r, 'custom', null, null, microtime(true) - 1);
                T::eq(false, $res['done'], 'first step only');
                $new = str_replace('<h1>', '<h1 class="x">', $f['status.html']);
                $pdo->prepare("UPDATE hotspot_page_files SET content = ?, sha1 = ?, size = ? WHERE path = 'status.html'")->execute([$new, sha1($new), strlen($new)]);
                $ctx = $res['ctx'];
                do {
                    $res = HotspotPageDeploy::deployStep($r, 'custom', null, $ctx, microtime(true) - 1);
                    $ctx = $res['ctx'] ?? null;
                } while (!$res['done']);
                T::eq(false, $res['ok'], 'failed: ' . $res['message']);
                T::eq($before, $read()['files']['hotspot/login.html']['contents'], 'login.html on the device not replaced');
                T::eq('failed', (string) $pdo->query('SELECT status FROM hotspot_page_deploys ORDER BY id DESC LIMIT 1')->fetchColumn());
                T::eq('deployed', HotspotPageDeploy::active((int) $r['id'])['status'] ?? null, 'a failed attempt does not hide the deploy before it');
                // النشر من جديد ينجح، والاسترجاع يعيد أصل الصفحة الأولى
                T::ok(HotspotPageDeploy::deploy($r, 'custom')['ok'], 'deploy again');
                T::ok(HotspotPageDeploy::restore($r)['ok'], 'restore');
                T::eq($new, base64_decode($read()['files']['hotspot/status.html']['contents']), 'status.html original back');
            } finally {
                Tenant::leave();
            }
            // العملية الخلفية تستأنف على الخطوات حتى تنتهي
            $h = $env->owner('hpr');
            $h->get($t['path'] . '/hotspot/page');
            $res = $h->post($t['path'] . '/hotspot/page/deploy', ['mode' => 'custom', 'routers' => [$r['id']]]);
            preg_match('#/jobs/(\d+)#', $res['location'], $m);
            $job = (int) ($m[1] ?? 0);
            Tenant::enter(Platform::tenantBySlug($t['slug']));
            try {
                $row = null;
                for ($i = 0; $i < 60; $i++) {
                    $row = App\Services\JobRunner::step($job, 0.0);
                    if (in_array($row['status'] ?? '', ['done', 'failed'], true)) {
                        break;
                    }
                }
                $state = json_decode((string) $row['state'], true);
                T::eq(['done', 0], [$row['status'], (int) $row['errors']], implode(' | ', $state['log'] ?? []));
                T::ok(count(array_filter($state['log'], static fn ($l) => str_contains($l, '… hp-steps: '))) >= 3, 'progress lines while one device takes several steps');
                T::ok($i >= 3, 'took several steps (' . $i . ')');
            } finally {
                Tenant::leave();
            }
        } finally {
            $stop();
        }
    },
    'read the whole folder from RouterOS 7: pages, styles and images checked by size, the system block removed, system files left out' => static function (Env $env) use ($fakeRouter, $addRouter, $folder, $png): void {
        $t = $env->tenant('hpx', 3, 10);
        $pdo = $env->db($t['db']);
        $f = $folder();
        $linked = HotspotPage::inject($f['login.html'], "<script>old block</script>\n");
        $files = ['hotspot' => ['type' => 'directory', 'contents' => '']];
        foreach ($f as $p => $c) {
            $files['hotspot/' . $p] = ['type' => 'file', 'contents' => base64_encode($p === 'login.html' ? $linked : $c)];
        }
        $files += [
            'hotspot/sn-config.js' => ['type' => 'file', 'contents' => base64_encode('window.SN_CONFIG={}')], 'hotspot/' . $t['slug'] . '.js' => ['type' => 'file', 'contents' => base64_encode('sdk')],
            'hotspot/login.orig.html' => ['type' => 'file', 'contents' => base64_encode($f['login.html'])], 'hotspot/huge.png' => ['type' => 'file', 'contents' => base64_encode(str_repeat('x', HotspotBundle::FILE_MAX + 5))],
            'flash/other/login.html' => ['type' => 'file', 'contents' => base64_encode('<html>other</html>')],
        ];
        [$port, $read, $write, $stop] = $fakeRouter($env, [
            'servers' => [['.id' => '*1', 'name' => 'hs', 'profile' => 'p1']],
            'profiles' => [['.id' => '*1', 'name' => 'p1', 'html-directory' => 'hotspot', 'html-directory-override' => '']],
            'files' => $files,
        ]);
        try {
            $r = $addRouter($pdo, 'hp-read', $port);
            $h = $env->owner('hpx');
            $h->get($t['path'] . '/hotspot/page');
            T::status(302, $h->post($t['path'] . '/hotspot/page/custom/read', ['router' => $r['id']]));
            T::eq($f['login.html'], $pdo->query("SELECT original FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), 'login.html read, the old block removed');
            $stored = $pdo->query('SELECT path, content FROM hotspot_page_files ORDER BY path')->fetchAll(PDO::FETCH_KEY_PAIR);
            $want = array_diff_key($f, ['login.html' => 1]);
            ksort($want);
            T::eq($want, $stored, 'the whole folder byte for byte (images too), nothing else');
            T::eq('router', (string) $pdo->query("SELECT origin FROM hotspot_page_files WHERE path = 'img/logo.png'")->fetchColumn());
            $settings = json_decode((string) $pdo->query("SELECT settings FROM hotspot_pages WHERE mode = 'custom'")->fetchColumn(), true);
            T::eq([['huge.png', 'حجم غير مقبول']], $settings['report']['skipped'] ?? null, 'the file it could not take, with the reason');
            T::eq(1, count(array_filter($read()['log'], static fn ($l) => $l['cmd'] === '/file/read' && $l['args']['file'] === 'hotspot/img/logo.png')), 'small files read in one chunk');
            // RouterOS 6: لا قراءة، والسبب واضح
            $write(['ros' => 6]);
            $h->get($t['path'] . '/hotspot/page');
            $res = $h->post($t['path'] . '/hotspot/page/custom/read', ['router' => $r['id']], ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
            T::contains('7.13', (string) ($res['json']['message'] ?? ''), 'RouterOS 6 refused with the reason');
            T::eq(count($want), (int) $pdo->query('SELECT COUNT(*) FROM hotspot_page_files')->fetchColumn(), 'nothing changed');
        } finally {
            $stop();
        }
    },

    // ---------------------------------------------------------------- الكروت على أجهزة MikroTik
    'cards on MikroTik: the router page pushes every valid card missing from it; generation with «all devices» pushes too' => static function (Env $env) use ($fakeRouter, $addRouter, $runJob, $cronFresh): void {
        $t = $env->tenant('cpush', 2, 12);
        $pdo = $env->db($t['db']);
        $cronFresh($pdo);
        $pdo->exec('UPDATE routers SET is_active = 0');
        $pdo->exec('DELETE FROM category_routers');
        $pdo->exec('DELETE FROM batch_routers');
        $pdo->exec('DELETE FROM card_routers');
        $pdo->exec("UPDATE cards SET is_disabled = 0, status = 'new', expires_at = NULL");
        [$port, $read, $write, $stop] = $fakeRouter($env, ['users' => [], 'user_profiles' => []]);
        try {
            $r = $addRouter($pdo, 'cp-ok', $port);
            $other = (int) $pdo->query('SELECT id FROM routers WHERE id <> ' . (int) $r['id'] . ' ORDER BY id LIMIT 1')->fetchColumn();
            T::ok($other > 0, 'another (inactive) device exists for the restriction cases');
            $ids = array_map('intval', $pdo->query('SELECT id FROM cards ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
            T::ok(count($ids) >= 10, 'enough cards');
            // كروت لا تُرفع: موقوف، منتهٍ، مستنفد، انتهت صلاحيته، دفعته لجهاز آخر، باقته لجهاز آخر
            $pdo->exec('UPDATE cards SET is_disabled = 1 WHERE id = ' . $ids[0]);
            $pdo->exec("UPDATE cards SET status = 'expired' WHERE id = " . $ids[1]);
            $pdo->exec("UPDATE cards SET status = 'depleted' WHERE id = " . $ids[2]);
            $pdo->exec("UPDATE cards SET status = 'active', expires_at = DATE_SUB(NOW(), INTERVAL 1 DAY) WHERE id = " . $ids[3]);
            $batch = (int) $pdo->query('SELECT batch_id FROM cards WHERE id = ' . $ids[4])->fetchColumn();
            $pdo->exec('INSERT INTO batches (name, category_id, source, quantity, created_at) SELECT \'cp-other\', category_id, \'generated\', 1, NOW() FROM cards WHERE id = ' . $ids[4]);
            $nb = (int) $pdo->lastInsertId();
            $pdo->exec('UPDATE cards SET batch_id = ' . $nb . ' WHERE id = ' . $ids[4]);
            $pdo->exec("INSERT INTO batch_routers (batch_id, router_id) VALUES ($nb, $other)");
            $pdo->exec("INSERT INTO categories (name, price, is_active, created_at) VALUES ('cp-restricted', 1, 1, NOW())");
            $rc = (int) $pdo->lastInsertId();
            $pdo->exec("INSERT INTO category_routers (category_id, router_id) VALUES ($rc, $other)");
            $pdo->exec("UPDATE cards SET category_id = $rc WHERE id = " . $ids[5]);
            // بيع وتفعيل: يُرفعان
            $pdo->exec("UPDATE cards SET status = 'sold' WHERE id = " . $ids[6]);
            $pdo->exec("UPDATE cards SET status = 'active', expires_at = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE id = " . $ids[7]);
            $want = array_slice($ids, 6);
            sort($want);

            $h = $env->owner('cpush');
            $page = $h->get($t['path'] . '/routers/' . $r['id']);
            T::status(200, $page);
            T::contains('رفع الكروت إلى الجهاز (' . count($want) . ')', $page['body'], 'the router page counts the valid cards missing from it');
            $job = $runJob($h, $t, $h->post($t['path'] . '/routers/' . $r['id'] . '/push-cards'));
            T::eq('done', $job['status'] ?? null, 'push job finished');
            T::eq(0, (int) ($job['errors'] ?? -1), 'no errors: ' . implode(' | ', $job['log'] ?? []));
            $users = $read()['users'];
            $tags = array_map(static fn ($u) => (int) substr((string) $u['comment'], 4), $users);
            sort($tags);
            T::eq($want, $tags, 'exactly the valid cards are on the device (tagged sn:c<id>)');
            $cards = $pdo->query('SELECT id, username, password FROM cards')->fetchAll(PDO::FETCH_UNIQUE);
            $profiles = array_column($read()['user_profiles'], 'name');
            foreach ($users as $u) {
                $c = $cards[(int) substr((string) $u['comment'], 4)];
                T::eq([$c['username'], $c['password']], [$u['name'], $u['password']], 'card ' . $c['username'] . ': name and password');
                T::ok(in_array($u['profile'], $profiles, true), 'card ' . $c['username'] . ': its package speed profile exists on the device (' . $u['profile'] . ')');
            }
            T::eq(count($want), (int) $pdo->query("SELECT COUNT(*) FROM card_routers WHERE router_id = " . (int) $r['id'] . " AND state = 'present'")->fetchColumn(), 'the system knows they are on the device');
            // لا شيء ناقص بعد الرفع: لا زر، والطلب لا ينشئ عملية
            $page = $h->get($t['path'] . '/routers/' . $r['id']);
            T::notContains('data-push-cards', $page['body'], 'nothing missing: no push button');
            $again = $h->post($t['path'] . '/routers/' . $r['id'] . '/push-cards');
            T::status(302, $again);
            T::ok(!str_contains((string) $again['location'], '/jobs/'), 'nothing missing: no job');
            // غير المبيعة لا تُرفع إن كان الإعداد لا يقبلها
            $pdo->exec("UPDATE cards SET is_disabled = 0 WHERE id = " . $ids[0]);
            $pdo->exec("INSERT INTO settings (`key`, `value`) VALUES ('hotspot.allow_unsold', '0') ON DUPLICATE KEY UPDATE `value` = '0'");
            $page = $h->get($t['path'] . '/routers/' . $r['id']);
            T::notContains('data-push-cards', $page['body'], 'unsold cards not pushed when the setting refuses them');
            $pdo->exec("UPDATE settings SET `value` = '1' WHERE `key` = 'hotspot.allow_unsold'");
            $pdo->exec("UPDATE cards SET is_disabled = 1 WHERE id = " . $ids[0]);

            // التوليد مع «كل الأجهزة» ورفعها الآن
            $cat = (int) $pdo->query('SELECT category_id FROM cards WHERE id = ' . $ids[6])->fetchColumn();
            $gen = ['category_id' => $cat, 'quantity' => 3, 'username_length' => 8, 'charset' => 'digits', 'password_mode' => 'same', 'router_mode' => 'all'];
            $h->get($t['path'] . '/cards/generate');
            $job = $runJob($h, $t, $h->post($t['path'] . '/cards/generate', $gen + ['push_now' => '1']));
            T::eq(['done', 0], [$job['status'] ?? null, (int) ($job['errors'] ?? -1)], 'generated cards pushed to every device');
            $newest = array_map('intval', $pdo->query('SELECT id FROM cards ORDER BY id DESC LIMIT 3')->fetchAll(PDO::FETCH_COLUMN));
            $tags = array_map(static fn ($u) => (int) substr((string) $u['comment'], 4), $read()['users']);
            T::eq([], array_values(array_diff($newest, $tags)), 'the three new cards are on the device');
            // بدون الرفع: تُضاف عند أول دخول فقط
            $h->get($t['path'] . '/cards/generate');
            $res = $h->post($t['path'] . '/cards/generate', $gen);
            T::status(302, $res);
            T::ok(!str_contains((string) $res['location'], '/jobs/'), 'without push: no job');
            T::eq(count($want) + 3, count($read()['users']), 'without push: nothing new on the device');

            // موظف بلا صلاحية إدارة الكروت
            $env->employee('cpush', 'cp-viewer', 'Viewer#2026x', ['routers.view']);
            $emp = $env->http();
            $emp->get($t['path'] . '/login');
            $emp->post($t['path'] . '/login', ['username' => 'cp-viewer', 'password' => 'Viewer#2026x']);
            $emp->get($t['path'] . '/routers/' . $r['id']);
            T::status([403, 302, 419], $emp->post($t['path'] . '/routers/' . $r['id'] . '/push-cards'), 'push without permission refused');
        } finally {
            $stop();
        }
    },
];
