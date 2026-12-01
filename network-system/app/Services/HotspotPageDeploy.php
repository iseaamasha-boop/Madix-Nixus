<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Audit;
use App\Core\DB;
use App\Core\Settings;
use App\MikroTik\Gateway;
use App\MikroTik\MikroTikException;

/**
 * نشر صفحة الهوتسبوت على جهاز MikroTik واسترجاع ما كان قبلها، بنفس آلية HotspotSdk::deploy():
 * الملفات تُخدم من النظام برابط فيه مفتاح الجهاز، والجهاز ينزّلها بأمر /tool/fetch.
 *
 *   «صفحة جاهزة»: مجلد جديد madix-page (أو flash/madix-page) ثم html-directory لملفات تعريف الهوتسبوت المستخدمة عليه
 *                (وhtml-directory-override إن كان مضبوطاً). القيم القديمة تُحفظ أول مرة؛ الاسترجاع يعيدها كما كانت.
 *   «صفحتي»: مجلد الزبون كاملاً في مجلده نفسه: ملفاته كما هي، وصفحات MikroTik مربوطة (login.html بالربط التلقائي
 *            وlogin.orig.html أصلها، status/alogin/logout بالوقت والرصيد المتبقي، error بالرسالة العربية)، وlogin.html آخر ملف.
 *            الاسترجاع يعيد أصل كل صفحة مربوطة.
 *
 * النشر يُستأنف: التخطيط ثم تنزيل الملفات واحداً واحداً عبر خطوات العملية الخلفية (deployStep) ثم الإنهاء،
 * فلا يطول طلب واحد مهما كثرت ملفات المجلد. روابط ملفات «صفحتي» ببصمة المحتوى: تغيّر الصفحة أثناء النشر يُفشل النشر لا يخلطه.
 */
final class HotspotPageDeploy
{
    public const FOLDER = 'madix-page';

    /** ملفات تعريف الهوتسبوت التي تستخدمها خوادم الهوتسبوت فعلاً */
    private static function profilesInUse(Gateway $gw): array
    {
        $profiles = [];
        foreach ($gw->hotspotServerProfiles() as $p) {
            $profiles[(string) ($p['name'] ?? '')] = $p;
        }
        $used = [];
        foreach ($gw->hotspotServers() as $s) {
            $name = (string) ($s['profile'] ?? 'default');
            if (isset($profiles[$name])) {
                $used[$name] = $profiles[$name];
            }
        }
        return array_values($used);
    }

    /** المجلد الذي يخدم منه الهوتسبوت فعلاً (override أولاً) */
    public static function servedDir(array $p): string
    {
        $o = trim((string) ($p['html-directory-override'] ?? ''));
        return $o !== '' ? $o : trim((string) ($p['html-directory'] ?? ''));
    }

    public static function last(int $routerId): ?array
    {
        return DB::row('SELECT * FROM hotspot_page_deploys WHERE router_id = ? ORDER BY id DESC LIMIT 1', [$routerId]);
    }

    /** آخر نشر ما زال قائماً على الجهاز (لم يُسترجع) */
    public static function active(int $routerId): ?array
    {
        $last = DB::row("SELECT * FROM hotspot_page_deploys WHERE router_id = ? AND status <> 'failed' ORDER BY id DESC LIMIT 1", [$routerId]);
        return $last && $last['status'] === 'deployed' ? $last : null;
    }

    private static function url(array $router, string $file, string $v = ''): string
    {
        return rtrim(Settings::panelUrl(), '/') . '/hotspot/page/files/' . $router['router_key'] . '/' . $file . ($v !== '' ? '?v=' . $v : '');
    }

    /** إرجاع html-directory (وoverride إن كان مضبوطاً قبلنا) لكل ملف تعريف كما كان */
    private static function applyDirs(Gateway $gw, array $old, ?string $current = null): void
    {
        $c = $gw->client();
        foreach ($old as $o) {
            $rows = $c->print('/ip/hotspot/profile', ['name' => (string) $o['name']], ['.id', 'name', 'html-directory-override']);
            if (!$rows) {
                throw new \RuntimeException('ملف تعريف الهوتسبوت «' . $o['name'] . '» لم يعد موجوداً.');
            }
            $props = ['html-directory' => (string) $o['dir']];
            if ((string) $o['override'] !== '' || ($current !== null && trim((string) ($rows[0]['html-directory-override'] ?? '')) === $current)) {
                $props['html-directory-override'] = (string) $o['override'];
            }
            $c->set('/ip/hotspot/profile', (string) $rows[0]['.id'], $props);
        }
    }

    /** مجلدات صفحة الزبون (كما كانت قبل أي نشر) */
    public static function customerDirs(array $old): array
    {
        $dirs = [];
        foreach ($old as $o) {
            $d = trim((string) $o['override']) !== '' ? (string) $o['override'] : (string) $o['dir'];
            if ($d !== '') {
                $dirs[$d] = $d;
            }
        }
        return array_values($dirs);
    }

    private static function record(array $router, string $mode, string $status, string $message, ?int $by, array $extra = []): int
    {
        return DB::insert('hotspot_page_deploys', $extra + [
            'router_id' => (int) $router['id'], 'mode' => $mode, 'status' => $status, 'message' => mb_substr($message, 0, 255),
            'created_by' => $by, 'created_at' => now(),
        ]);
    }

    private static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * النشر على جهاز واحد دفعة واحدة. فشل جهاز يُسجَّل بسببه ولا يوقف غيره.
     * @return array{ok:bool, message:string}
     */
    public static function deploy(array $router, string $mode, ?int $by = null): array
    {
        $ctx = null;
        do {
            $r = self::deployStep($router, $mode, $by, $ctx, INF);
            $ctx = $r['ctx'] ?? null;
        } while (!$r['done']);
        return ['ok' => (bool) $r['ok'], 'message' => (string) $r['message']];
    }

    /**
     * خطوة من النشر على جهاز واحد تُستأنف من حيث توقفت ($ctx = null في الأولى) حتى المهلة ($deadline):
     * التخطيط ← تنزيل الملفات ملفاً ملفاً (ملف واحد على الأقل في كل خطوة) ← الإنهاء.
     * @return array{done:bool, ok?:bool, message:string, ctx?:array, progress?:array{0:int,1:int}}
     */
    public static function deployStep(array $router, string $mode, ?int $by, ?array $ctx, float $deadline): array
    {
        $mode = $mode === 'custom' ? 'custom' : 'ready';
        $gw = null;
        try {
            $gw = Gateway::for($router, 15.0);
            $ctx ??= self::plan($gw, $router, $mode);
            $n = count($ctx['ops']);
            $from = (int) $ctx['pos'];
            while ($ctx['pos'] < $n) {
                if ($ctx['pos'] > $from && microtime(true) > $deadline) {
                    $gw->close();
                    return ['done' => false, 'message' => '', 'ctx' => $ctx, 'progress' => [(int) $ctx['pos'], $n]];
                }
                [$url, $dst] = $ctx['ops'][$ctx['pos']];
                $gw->fetch($url, $dst);
                $ctx['pos']++;
            }
            $message = self::finish($gw, $router, $mode, $ctx, $by);
            $gw->close();
            return ['done' => true, 'ok' => true, 'message' => $message];
        } catch (MikroTikException $e) {
            $msg = $e->friendly();
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
        }
        try {
            $gw?->close();
        } catch (\Throwable $e) {
        }
        self::record($router, $mode, 'failed', $msg, $by);
        Audit::log('hotspot.page.deploy_failed', 'تعذّر نشر صفحة الهوتسبوت على ' . $router['name'] . ': ' . $msg, 'router', (int) $router['id'], ['mode' => $mode]);
        return ['done' => true, 'ok' => false, 'message' => $msg];
    }

    /**
     * التخطيط: الملفات وأماكنها على الجهاز (بالترتيب)، وإرجاع الوضع السابق أولاً عند التبديل بين الوضعين.
     * «صفحتي»: الملفات التي لم تتغير منذ آخر نشر وما زالت على الجهاز بحجمها لا تُنزَّل من جديد (الصفحات المربوطة تُنزَّل دائماً).
     */
    private static function plan(Gateway $gw, array $router, string $mode): array
    {
        $profiles = self::profilesInUse($gw);
        if (!$profiles) {
            throw new \RuntimeException('لا يوجد خادم هوتسبوت على جهاز MikroTik.');
        }
        $row = $mode === 'custom' ? HotspotPage::row('custom') : null;
        if ($mode === 'custom' && (!$row || (string) $row['original'] === '')) {
            throw new \RuntimeException('لا توجد صفحة مرفوعة.');
        }
        $list = $gw->files();
        $names = array_map('strval', array_column($list, 'name'));
        $sizes = [];
        foreach ($list as $f) {
            $sizes[(string) ($f['name'] ?? '')] = (int) preg_replace('/\D/', '', (string) ($f['size'] ?? '0'));
        }
        $active = self::active((int) $router['id']);
        // صفحة الزبون كما كانت قبل أول نشر: لا تُستبدل بإعادة النشر ولا بالتبديل بين الوضعين
        $old = $active ? (array) json_decode((string) $active['old_dirs'], true) : [];
        if (!$old) {
            foreach ($profiles as $p) {
                $old[] = ['name' => (string) $p['name'], 'dir' => trim((string) ($p['html-directory'] ?? '')), 'override' => trim((string) ($p['html-directory-override'] ?? ''))];
            }
        }
        if ($mode === 'custom' && !self::customerDirs($old)) {
            throw new \RuntimeException('مجلد صفحات الهوتسبوت غير محدد على جهاز MikroTik.');
        }
        // التبديل بين الوضعين: يُرجع الوضع السابق أولاً
        if ($active && $active['mode'] === 'custom' && $mode === 'ready') {
            self::putOriginalBack($gw, $router, $active, $old);
        }
        if ($active && $active['mode'] === 'ready' && $mode === 'custom') {
            self::applyDirs($gw, $old, (string) $active['dir']);
        }
        $ops = [];
        $map = [];
        if ($mode === 'ready') {
            $ready = HotspotPage::savedReadyFiles();
            $hash = substr(sha1(implode("\0", $ready)), 0, 12);
            $flash = in_array('flash', $names, true) || str_starts_with(self::servedDir($profiles[0]), 'flash/');
            $dir = ($flash ? 'flash/' : '') . self::FOLDER;
            foreach ($ready as $name => $content) {
                $content = HotspotSdk::withConfig($content, $router);
                // ملفات المجلدات الفرعية (fonts/…): «--» في الرابط بدل «/»
                $ops[] = [self::url($router, 'ready-' . str_replace('/', '--', $name), $hash), $dir . '/' . $name];
                $map[$dir . '/' . $name] = [sha1($content), strlen($content)];
            }
            return [
                'ops' => array_merge($ops, HotspotSdk::sdkOps($router, $dir, $names)), 'pos' => 0, 'dirs' => [$dir], 'old' => $old, 'hash' => $hash, 'map' => $map,
                'profiles' => array_map(static fn (array $p): array => ['id' => (string) $p['.id'], 'override' => trim((string) ($p['html-directory-override'] ?? '')) !== ''], $profiles),
            ];
        }
        $pub = HotspotBundle::published($row);
        $all = HotspotBundle::all($row);
        $prev = $active && $active['mode'] === 'custom' ? (array) json_decode((string) ($active['files'] ?? ''), true) : [];
        $orig = ['login.html' => sha1((string) $row['original'])];
        foreach ($pub as $path => $f) {
            if ($f['linked'] && $path !== 'login.html') {
                $orig[$path] = $f['orig'];
            }
        }
        $dirs = self::customerDirs($old);
        $skipped = 0;
        foreach ($dirs as $d) {
            $base = rtrim($d, '/') . '/';
            $assets = [];
            $pages = [];
            foreach ($pub as $path => $f) {
                if ($path === 'login.html') {
                    continue;
                }
                $dst = $base . $path;
                $content = $f['linked'] ? self::pageOnDevice($f['content'], $path, $router, $all) : $f['content'];
                $sha = sha1($content);
                $size = strlen($content);
                $map[$dst] = [$sha, $size];
                if ($f['linked']) {
                    $pages[] = [self::url($router, 'l-' . $sha), $dst];
                } elseif (($prev[$dst] ?? null) === [$sha, $size] && ($sizes[$dst] ?? -1) === $size) {
                    $skipped++;
                } else {
                    $assets[] = [self::url($router, 'b-' . $sha), $dst];
                }
            }
            $login = self::pageOnDevice($pub['login.html']['content'], 'login.html', $router, $all);
            $map[$base . 'login.orig.html'] = [$orig['login.html'], strlen((string) $row['original'])];
            $map[$base . 'login.html'] = [sha1($login), strlen($login)];
            // الأنماط والصور أولاً، ثم المكتبة، ثم الصفحات، وlogin.html آخر ملف: الصفحة الجديدة لا تظهر قبل ما تحتاجه
            $ops = array_merge($ops, $assets, HotspotSdk::sdkOps($router, $d, $names), $pages, [
                [self::url($router, 'b-' . $orig['login.html']), $base . 'login.orig.html'],
                [self::url($router, 'l-' . sha1($login)), $base . 'login.html'],
            ]);
        }
        return ['ops' => $ops, 'pos' => 0, 'dirs' => $dirs, 'old' => $old, 'hash' => substr(sha1(self::json($map)), 0, 12), 'map' => $map, 'orig' => $orig, 'skipped' => $skipped];
    }

    /** الإنهاء بعد وصول كل الملفات: تحويل الهوتسبوت إلى المجلد الجديد (الجاهزة)، Walled Garden، والسجل */
    private static function finish(Gateway $gw, array $router, string $mode, array $ctx, ?int $by): string
    {
        $original = null;
        $originals = null;
        if ($mode === 'ready') {
            // كل الملفات وصلت: الآن فقط يتحول الهوتسبوت إلى المجلد الجديد
            $c = $gw->client();
            foreach ($ctx['profiles'] as $p) {
                $props = ['html-directory' => $ctx['dirs'][0]];
                if ($p['override']) {
                    $props['html-directory-override'] = $ctx['dirs'][0];
                }
                $c->set('/ip/hotspot/profile', (string) $p['id'], $props);
            }
        } else {
            // أصول الصفحات المربوطة للاسترجاع، من المجلد نفسه الذي نُشر (بالبصمة)
            $all = HotspotBundle::all(null, array_keys($ctx['orig']));
            $originals = [];
            foreach ($ctx['orig'] as $path => $sha) {
                if (!isset($all[$path]) || sha1($all[$path]) !== $sha) {
                    throw new \RuntimeException('تغيّرت الصفحة أثناء النشر، انشرها من جديد.');
                }
                $originals[$path] = $all[$path];
            }
            $original = $originals['login.html'];
            unset($originals['login.html']);
        }
        HotspotSdk::ensureWalledGarden($gw);
        $message = 'تم النشر في: ' . implode('، ', $ctx['dirs']);
        self::record($router, $mode, 'deployed', $message, $by, [
            'dir' => mb_substr(implode(',', $ctx['dirs']), 0, 160), 'old_dirs' => self::json($ctx['old']),
            'original' => $original, 'originals' => $originals ? self::json($originals) : null, 'files' => self::json($ctx['map']), 'page_hash' => $ctx['hash'],
        ]);
        Audit::log('hotspot.page.deploy', ($mode === 'ready' ? 'نشر الصفحة الجاهزة' : 'نشر صفحتي') . ' على ' . $router['name'], 'router', (int) $router['id'], [
            'mode' => $mode, 'dirs' => $ctx['dirs'], 'old' => $ctx['old'], 'files' => count($ctx['map']), 'unchanged' => (int) ($ctx['skipped'] ?? 0),
        ]);
        return $message;
    }

    /** «صفحتي»: أصل كل صفحة مربوطة يعود إلى مكانه في مجلد الزبون، وlogin.html آخرها */
    private static function putOriginalBack(Gateway $gw, array $router, array $active, array $old): void
    {
        $others = (array) json_decode((string) ($active['originals'] ?? ''), true);
        foreach (self::customerDirs($old) as $d) {
            $base = rtrim($d, '/') . '/';
            foreach ($others as $path => $content) {
                $path = HotspotBundle::cleanPath((string) $path);
                if ($path !== null) {
                    $gw->fetch(self::url($router, 'o-' . (int) $active['id'] . '-' . sha1((string) $content)), $base . $path);
                }
            }
            $gw->fetch(self::url($router, 'orig-' . (int) $active['id'] . '.html', (string) $active['page_hash']), $base . 'login.html');
        }
    }

    /**
     * استرجاع ما كان قبل النشر على جهاز واحد.
     * @return array{ok:bool, message:string}
     */
    public static function restore(array $router, ?int $by = null): array
    {
        $active = self::active((int) $router['id']);
        if (!$active) {
            return ['ok' => true, 'message' => 'لا توجد صفحة منشورة من النظام.'];
        }
        $old = (array) json_decode((string) $active['old_dirs'], true);
        try {
            $gw = Gateway::for($router, 15.0);
            if ($active['mode'] === 'ready') {
                self::applyDirs($gw, $old, (string) $active['dir']);
            } else {
                self::putOriginalBack($gw, $router, $active, $old);
            }
            $gw->close();
            DB::update('hotspot_page_deploys', ['status' => 'restored', 'restored_at' => now()], 'id = ?', [$active['id']]);
            $dirs = self::customerDirs($old);
            Audit::log('hotspot.page.restore', 'استرجاع صفحة الهوتسبوت السابقة على ' . $router['name'], 'router', (int) $router['id'], ['mode' => $active['mode'], 'old' => $old]);
            return ['ok' => true, 'message' => 'تم الاسترجاع: ' . implode('، ', $dirs)];
        } catch (MikroTikException $e) {
            $msg = $e->friendly();
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
        }
        DB::update('hotspot_page_deploys', ['message' => mb_substr('تعذّر الاسترجاع: ' . $msg, 0, 255)], 'id = ?', [$active['id']]);
        Audit::log('hotspot.page.restore_failed', 'تعذّر استرجاع صفحة الهوتسبوت على ' . $router['name'] . ': ' . $msg, 'router', (int) $router['id']);
        return ['ok' => false, 'message' => $msg];
    }

    /** مجلد صفحة الزبون على الجهاز (حين تعمل الصفحة الجاهزة: المجلد الذي كان قبلها) */
    private static function customerDir(Gateway $gw, array $router): ?string
    {
        $profiles = self::profilesInUse($gw);
        if (!$profiles) {
            return null;
        }
        $dir = self::servedDir($profiles[0]);
        $active = self::active((int) $router['id']);
        if ($active && $active['mode'] === 'ready') {
            $dir = self::customerDirs((array) json_decode((string) $active['old_dirs'], true))[0] ?? $dir;
        }
        return $dir;
    }

    /**
     * قراءة login.html الحالي من جهاز MikroTik (لـ «اربط صفحتي»). /file/read في RouterOS 7.13 فأحدث،
     * والقراءة كاملة فقط (مطابقة للحجم) وإلا خطأ واضح.
     * @return array{ok:bool, html?:string, path?:string, message?:string}
     */
    public static function readLogin(array $router): array
    {
        try {
            $gw = Gateway::for($router, 15.0);
            $dir = self::customerDir($gw, $router);
            if ($dir === null) {
                return ['ok' => false, 'message' => 'لا يوجد خادم هوتسبوت على جهاز MikroTik.'];
            }
            $path = trim(rtrim($dir, '/') . '/login.html', '/');
            $active = self::active((int) $router['id']);
            if ($active && $active['mode'] === 'custom') {
                // login.html الآن هو المربوط: الأصل في login.orig.html
                $path = trim(rtrim($dir, '/') . '/login.orig.html', '/');
            }
            $c = $gw->client();
            $rows = $c->print('/file', ['name' => $path], ['.id', 'name', 'size']);
            if (!$rows) {
                return ['ok' => false, 'message' => 'لا يوجد ' . $path . ' على جهاز MikroTik.'];
            }
            $size = (int) preg_replace('/\D/', '', (string) ($rows[0]['size'] ?? '0'));
            if ($size <= 0 || $size > HotspotPage::UPLOAD_MAX) {
                return ['ok' => false, 'message' => 'حجم ' . $path . ' غير مقبول.'];
            }
            $data = self::readFile($gw, $path, $size);
            $gw->close();
            if ($data === null) {
                return ['ok' => false, 'message' => 'تعذّرت قراءة الملف كاملاً من جهاز MikroTik.'];
            }
            return ['ok' => true, 'html' => $data, 'path' => $path];
        } catch (MikroTikException $e) {
            return ['ok' => false, 'message' => self::readError($e)];
        }
    }

    /**
     * قراءة مجلد صفحة الهوتسبوت كاملاً من جهاز MikroTik (RouterOS 7.13 فأحدث): كل ملف مقبول يُقرأ بحجمه الكامل،
     * وما لا يُقرأ كاملاً أو يتجاوز الحدود يُذكر بسببه. ملفات النظام (المكتبة وملف الإعداد وlogin.orig.html) لا تُقرأ.
     * @return array{ok:bool, items?:array<int, array{path:string, bytes:string}>, skipped?:array, dir?:string, message?:string}
     */
    public static function readFolder(array $router): array
    {
        try {
            $gw = Gateway::for($router, 15.0);
            $dir = self::customerDir($gw, $router);
            if ($dir === null) {
                return ['ok' => false, 'message' => 'لا يوجد خادم هوتسبوت على جهاز MikroTik.'];
            }
            $prefix = trim($dir, '/') . '/';
            $items = [];
            $skipped = [];
            $total = 0;
            foreach ($gw->files() as $f) {
                $name = (string) ($f['name'] ?? '');
                if (!str_starts_with($name, $prefix) || in_array((string) ($f['type'] ?? ''), ['directory', 'disk'], true)) {
                    continue;
                }
                $path = HotspotBundle::cleanPath(substr($name, strlen($prefix)));
                if ($path === null) {
                    $skipped[] = [substr($name, strlen($prefix)), 'اسم غير مقبول'];
                    continue;
                }
                if (HotspotBundle::isJunk($path) || HotspotBundle::isSystem(HotspotBundle::canonical($path))) {
                    continue;
                }
                if (HotspotBundle::role(HotspotBundle::canonical($path)) === '') {
                    $skipped[] = [$path, 'نوع غير مقبول'];
                    continue;
                }
                $size = (int) preg_replace('/\D/', '', (string) ($f['size'] ?? '0'));
                $max = in_array(HotspotBundle::ext($path), ['html', 'htm'], true) ? HotspotPage::UPLOAD_MAX : HotspotBundle::FILE_MAX;
                if ($size <= 0 || $size > $max) {
                    $skipped[] = [$path, $size <= 0 ? 'الملف فارغ.' : 'حجم غير مقبول'];
                    continue;
                }
                if (count($items) >= HotspotBundle::COUNT_MAX || $total + $size > HotspotBundle::TOTAL_MAX) {
                    $skipped[] = [$path, 'تجاوز حد المجلد'];
                    continue;
                }
                $data = self::readFile($gw, $name, $size);
                if ($data === null) {
                    $skipped[] = [$path, 'تعذّرت قراءته كاملاً'];
                    continue;
                }
                $items[] = ['path' => $path, 'bytes' => $data];
                $total += $size;
            }
            $gw->close();
            $hasLogin = false;
            foreach ($items as $it) {
                $hasLogin = $hasLogin || HotspotBundle::canonical($it['path']) === 'login.html';
            }
            if (!$hasLogin) {
                return ['ok' => false, 'message' => 'لا يوجد ' . $prefix . 'login.html على جهاز MikroTik.'];
            }
            return ['ok' => true, 'items' => $items, 'skipped' => $skipped, 'dir' => rtrim($dir, '/')];
        } catch (MikroTikException $e) {
            return ['ok' => false, 'message' => self::readError($e)];
        }
    }

    /** ملف من الجهاز بـ /file/read على أجزاء (32KB)؛ null إن لم يُقرأ بحجمه الكامل */
    private static function readFile(Gateway $gw, string $name, int $size): ?string
    {
        $c = $gw->client();
        $c->setReadTimeout(30);
        $data = '';
        for ($off = 0; $off < $size; $off += 32768) {
            $r = $c->command('/file/read', ['file' => $name, 'offset' => $off, 'chunk-size' => 32768]);
            $data .= (string) ($r[0]['data'] ?? '');
        }
        return strlen($data) === $size ? $data : null;
    }

    private static function readError(MikroTikException $e): string
    {
        return stripos($e->getMessage(), 'no such command') !== false
            ? 'جهاز MikroTik لا يدعم قراءة الملفات (يحتاج RouterOS 7.13 فأحدث).'
            : $e->friendly();
    }

    /**
     * صفحة مربوطة من «صفحتي» كما تُكتب على الجهاز: أنماطها داخلها (HotspotBundle::inlineStyles) وإعداد الجهاز داخلها
     * (HotspotSdk::withConfig)، فلا تعتمد على نسخة محفوظة قديمة من ملف أنماط أو إعداد. الخطة وتقديم الملف يستعملانها معاً.
     */
    public static function pageOnDevice(string $content, string $path, array $router, array $files): string
    {
        return HotspotSdk::withConfig(HotspotBundle::inlineStyles($content, $path, $files), $router);
    }

    /**
     * محتوى ملف يطلبه الجهاز بأمر fetch (أو null):
     *   ready-{اسم}: ملفات الصفحة الجاهزة؛ b-{بصمة}: ملف من مجلد «صفحتي» كما هو (أو أصل login.html)؛
     *   l-{بصمة}: صفحة مربوطة من «صفحتي»؛ o-{نشر}-{بصمة} وorig-{نشر}.html: أصول الصفحات المحفوظة مع النشر للاسترجاع.
     */
    public static function fileFor(array $router, string $file): ?string
    {
        if (str_starts_with($file, 'ready-')) {
            $content = HotspotPage::savedReadyFiles()[str_replace('--', '/', substr($file, 6))] ?? null;
            return $content === null ? null : HotspotSdk::withConfig($content, $router);
        }
        if (preg_match('/^b-([a-f0-9]{40})$/', $file, $m)) {
            $row = HotspotPage::row('custom');
            if ($row && (string) $row['original'] !== '' && sha1((string) $row['original']) === $m[1]) {
                return (string) $row['original'];
            }
            return HotspotBundle::bySha1($m[1]);
        }
        if (preg_match('/^l-([a-f0-9]{40})$/', $file, $m)) {
            $all = HotspotBundle::all();
            foreach (HotspotBundle::published(null, true) as $p => $f) {
                $content = $f['linked'] ? self::pageOnDevice($f['content'], (string) $p, $router, $all) : null;
                if ($content !== null && sha1($content) === $m[1]) {
                    return $content;
                }
            }
            return null;
        }
        if (preg_match('/^o-(\d{1,10})-([a-f0-9]{40})$/', $file, $m)) {
            $row = DB::row('SELECT originals FROM hotspot_page_deploys WHERE id = ? AND router_id = ? AND mode = ?', [(int) $m[1], (int) $router['id'], 'custom']);
            foreach ((array) json_decode((string) ($row['originals'] ?? ''), true) as $content) {
                if (sha1((string) $content) === $m[2]) {
                    return (string) $content;
                }
            }
            return null;
        }
        if ($file === 'custom-login.html') {
            return HotspotPage::linkedPage();
        }
        if ($file === 'custom-login.orig.html') {
            $row = HotspotPage::row('custom');
            return $row && (string) $row['original'] !== '' ? (string) $row['original'] : null;
        }
        if (preg_match('/^orig-(\d{1,10})\.html$/', $file, $m)) {
            $row = DB::row('SELECT original FROM hotspot_page_deploys WHERE id = ? AND router_id = ? AND mode = ?', [(int) $m[1], (int) $router['id'], 'custom']);
            return $row && $row['original'] !== null ? (string) $row['original'] : null;
        }
        return null;
    }
}
