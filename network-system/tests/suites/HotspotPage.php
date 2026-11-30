<?php
declare(strict_types=1);

/*
 * ربط صفحة الهوتسبوت على أجهزة MikroTik: الربط التلقائي في المكتبة، «صفحة جاهزة»، «اربط صفحتي»، والنشر والاسترجاع.
 * التوافق: الصفحات القديمة بـ SNHotspot.login اليدوي وواجهات /api/hotspot/* تبقى كما هي.
 */

use App\Core\Platform;
use App\Core\Tenant;
use App\Services\HotspotPage;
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

    // ---------------------------------------------------------------- «صفحة جاهزة»
    'ready page: five templates, escaping of HTML, JavaScript and $( , ES5, size budget' => static function (Env $env): void {
        $t = $env->tenant('a');
        Tenant::enter(Platform::tenantBySlug($t['slug']));
        try {
            T::eq(['simple', 'photo', 'glass', 'dark', 'elegant'], array_keys(HotspotPage::TEMPLATES));
            $evil = 'شبكة <script>alert(1)</script> "\' $(ip) $(if error)x$(endif) </script><b>';
            foreach (array_keys(HotspotPage::TEMPLATES) as $tpl) {
                $files = HotspotPage::readyFiles(['template' => $tpl, 'name' => $evil, 'color' => '#7c3aed', 'whatsapp' => '970599000111', 'show_prices' => true, 'show_ads' => true, 'logo' => '', 'bg' => '']);
                T::eq(HotspotPage::READY_PAGES, array_keys($files), $tpl . ': pages');
                foreach ($files as $n => $html) {
                    // لا «$(» إلا متغيرات MikroTik التي يكتبها القالب نفسه
                    preg_match_all('/\$\(([^)\s]+)/', $html, $m);
                    T::eq([], array_values(array_diff(array_unique($m[1]), array_merge(HotspotPage::SERVLET_VARS, ['if', 'elif', 'else', 'endif']))), $tpl . '/' . $n . ': only MikroTik variables');
                    T::notContains('<script>alert(1)', $html, $tpl . '/' . $n . ': HTML escaped');
                    T::notContains('$(ip) $(if error)', $html, $tpl . '/' . $n . ': owner $( neutralised');
                    foreach (Es5::inlineScripts($html) as $js) {
                        T::eq([], Es5::problems($js), $tpl . '/' . $n . ': inline script is ES5');
                    }
                }
                T::contains('&#36;(ip)', $files['login.html'], $tpl . ': $ written as &#36;');
                T::contains('href="https://wa.me/970599000111"', $files['login.html'], $tpl . ': WhatsApp link');
                T::contains('id="sn-ads"', $files['login.html'], $tpl . ': ads place');
                T::contains('id="sn-pass"', $files['login.html'], $tpl . ': password field');
                T::notContains('لدي كلمة مرور', $files['login.html'], $tpl . ': password field always shown');
                T::notContains(' hidden><span class="lbl">كلمة المرور', $files['login.html'], $tpl . ': password field not hidden');
                T::contains('<script src="' . HotspotSdk::sdkName() . '">', $files['login.html'], $tpl . ': network-named library');
                T::contains("SNHotspot.auto({form:'#sn-form'", $files['login.html'], $tpl . ': auto mode asked by the page');
                // لا ملفات خارجية: لا http(s) في src أو link أو @import أو url()
                foreach ($files as $n => $html) {
                    T::ok(preg_match('/(src|href)="https?:\/\/(?!wa\.me\/)|@import|<link\b/i', $html) === 0, $tpl . '/' . $n . ': no external files');
                }
                $sz = HotspotPage::sizes($files);
                T::ok($sz['login'] < HotspotPage::LOGIN_BUDGET, $tpl . ': login.html ' . $sz['login'] . ' < 30KB');
                T::ok($sz['folder'] < HotspotPage::FOLDER_BUDGET, $tpl . ': folder ' . $sz['folder'] . ' < 120KB');
                T::contains('dir="rtl"', $files['login.html'], $tpl . ': RTL');
            }
            // JavaScript: نص صاحب الشبكة داخل <script> بلا كسر ولا $
            $j = HotspotPage::js("</script> $(x) '");
            T::ok(!str_contains($j, '</') && !str_contains($j, '$') && !str_contains(substr($j, 1, -1), "'") && !str_contains(substr($j, 1, -1), '"'), 'JavaScript escaping: no </, $, quotes');
            T::eq("</script> $(x) '", json_decode($j), 'JavaScript value round-trips');
            T::eq('&lt;b&gt; &#36;(x) &quot;&#039;', HotspotPage::h('<b> $(x) "\''));
            // الشعار في المجلد (خارج ميزانية login.html) والمجموع ضمن 120KB
            $logo = ['logo.png', str_repeat('x', HotspotPage::LOGO_MAX)];
            $files = HotspotPage::readyFiles(['template' => 'glass', 'name' => 'x', 'color' => '#0e7490', 'whatsapp' => '', 'show_prices' => true, 'show_ads' => true, 'logo' => '', 'bg' => ''], $logo);
            T::ok(isset($files['logo.png']) && str_contains($files['login.html'], 'src="logo.png"'), 'logo shipped with the page');
            T::ok(HotspotPage::sizes($files)['folder'] < HotspotPage::FOLDER_BUDGET, 'folder with the largest logo < 120KB');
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
        $ok = $h->post($t['path'] . '/hotspot/page/ready', ['template' => 'dark', 'name' => 'شبكة جالاكسي', 'color' => '#be123c', 'whatsapp' => '٠٥٩٩١٢٣٤٥٦', 'show_prices' => '1', 'show_ads' => '1']);
        T::status(302, $ok);
        $row = $env->db($t['db'])->query("SELECT * FROM hotspot_pages WHERE mode = 'ready'")->fetch();
        T::eq('dark', $row['template']);
        $s = json_decode($row['settings'], true);
        T::eq(['شبكة جالاكسي', '#be123c', '0599123456', true, true], [$s['name'], $s['color'], $s['whatsapp'], $s['show_prices'], $s['show_ads']]);
        T::ok((int) $env->db($t['db'])->query("SELECT COUNT(*) FROM audit_log WHERE action = 'hotspot.page.save'")->fetchColumn() >= 1, 'audit on save');
        // المعاينة الحية: JSON بصفحة كاملة وأحجام
        $h->get($t['path'] . '/hotspot/page');
        $p = $h->request('POST', $t['path'] . '/hotspot/page/preview', http_build_query(['_token' => $h->csrf, 'template' => 'elegant', 'name' => 'معاينة', 'color' => '#0f766e', 'show_prices' => '1', 'page' => 'status']), ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']);
        T::status(200, $p);
        T::ok(($p['json']['ok'] ?? false) && str_contains($p['json']['html'], 'معاينة') && str_contains($p['json']['html'], 'متصل'), 'status page preview');
        T::notContains('$(', $p['json']['html'], 'preview has MikroTik values filled');
        T::notContains('<script src=', $p['json']['html'], 'preview loads nothing from outside the frame');
        T::ok($p['json']['sizes']['login'] < $p['json']['budget']['login'], 'sizes reported');
        T::eq('dark', $env->db($t['db'])->query("SELECT template FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), 'preview saves nothing');
        // الصلاحيات: موظف بلا hotspot.manage لا يصل
        $env->employee('a', 'nopage', 'NoPage12345', ['hotspot.log']);
        $emp = $env->owner('a', ['nopage', 'NoPage12345']);
        T::status([403, 302], $emp->get($t['path'] . '/hotspot/page'), 'no hotspot.manage');
        T::status([403, 302, 419], $emp->post($t['path'] . '/hotspot/page/ready', ['template' => 'simple', 'name' => 'x']), 'save without permission');
        T::eq('dark', $env->db($t['db'])->query("SELECT template FROM hotspot_pages WHERE mode = 'ready'")->fetchColumn(), 'nothing changed by the employee');
    },
    'migration 24 adds the two tables only, twice safely' => static function (Env $env): void {
        $t = $env->tenant('hpm', 3, 10);
        $pdo = $env->db($t['db']);
        $before = $pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
        T::ok(in_array('hotspot_pages', $before, true) && in_array('hotspot_page_deploys', $before, true), 'new network has the tables');
        $cards = (int) $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn();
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
        T::eq([], array_values(array_diff($after, $before)), 'only the two tables re-added');
        T::eq((string) App\Core\Migrator::VERSION, (string) $pdo->query("SELECT `value` FROM settings WHERE `key` = 'app.schema_version'")->fetchColumn());
        T::eq($cards, (int) $pdo->query('SELECT COUNT(*) FROM cards')->fetchColumn(), 'no data lost');
        T::eq('24', (string) App\Core\Migrator::VERSION);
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
            Tenant::leave();
            T::eq($ready['login.html'], base64_decode($st['files']['madix-page/login.html']['contents']), 'login.html on the device');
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
                // فشل تنزيل ملف: الهوتسبوت يبقى على صفحته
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
];