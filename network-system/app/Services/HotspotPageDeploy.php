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
 *   «صفحتي»: login.orig.html (الأصل) ثم login.html المربوط في مجلد الزبون نفسه؛ الاسترجاع يعيد الأصل إلى login.html.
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
    private static function servedDir(array $p): string
    {
        $o = trim((string) ($p['html-directory-override'] ?? ''));
        return $o !== '' ? $o : trim((string) ($p['html-directory'] ?? ''));
    }

    public static function last(int $routerId): ?array
    {
        return DB::row('SELECT * FROM hotspot_page_deploys WHERE router_id = ? ORDER BY id DESC LIMIT 1', [$routerId]);
    }

    /** آخر نشر ما زال قائماً على الجهاز (لم يُسترجع) */
    private static function active(int $routerId): ?array
    {
        $last = self::last($routerId);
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
    private static function customerDirs(array $old): array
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

    /**
     * النشر على جهاز واحد. فشل جهاز يُسجَّل بسببه ولا يوقف غيره.
     * @return array{ok:bool, message:string}
     */
    public static function deploy(array $router, string $mode, ?int $by = null): array
    {
        $mode = $mode === 'custom' ? 'custom' : 'ready';
        try {
            if ($mode === 'custom' && HotspotPage::linkedPage() === null) {
                throw new \RuntimeException('لا توجد صفحة مرفوعة.');
            }
            $gw = Gateway::for($router, 15.0);
            $profiles = self::profilesInUse($gw);
            if (!$profiles) {
                throw new \RuntimeException('لا يوجد خادم هوتسبوت على جهاز MikroTik.');
            }
            $files = array_column($gw->files(), 'name');
            $active = self::active((int) $router['id']);
            // صفحة الزبون كما كانت قبل أول نشر: لا تُستبدل بإعادة النشر ولا بالتبديل بين الوضعين
            $old = $active ? (array) json_decode((string) $active['old_dirs'], true) : [];
            if (!$old) {
                foreach ($profiles as $p) {
                    $old[] = ['name' => (string) $p['name'], 'dir' => trim((string) ($p['html-directory'] ?? '')), 'override' => trim((string) ($p['html-directory-override'] ?? ''))];
                }
            }
            // التبديل بين الوضعين: يُرجع الوضع السابق أولاً
            if ($active && $active['mode'] === 'custom' && $mode === 'ready') {
                self::putOriginalBack($gw, $router, $active, $old);
            }
            if ($active && $active['mode'] === 'ready' && $mode === 'custom') {
                self::applyDirs($gw, $old, (string) $active['dir']);
            }
            $original = null;
            if ($mode === 'ready') {
                $ready = HotspotPage::savedReadyFiles();
                $hash = substr(sha1(implode("\0", $ready)), 0, 12);
                $flash = in_array('flash', $files, true) || str_starts_with(self::servedDir($profiles[0]), 'flash/');
                $dir = ($flash ? 'flash/' : '') . self::FOLDER;
                foreach (array_keys($ready) as $name) {
                    $gw->fetch(self::url($router, 'ready-' . $name, $hash), $dir . '/' . $name);
                }
                HotspotSdk::fetchSdk($gw, $dir, $files);
                // كل الملفات وصلت: الآن فقط يتحول الهوتسبوت إلى المجلد الجديد
                $c = $gw->client();
                foreach ($profiles as $p) {
                    $props = ['html-directory' => $dir];
                    if (trim((string) ($p['html-directory-override'] ?? '')) !== '') {
                        $props['html-directory-override'] = $dir;
                    }
                    $c->set('/ip/hotspot/profile', (string) $p['.id'], $props);
                }
                $dirs = [$dir];
            } else {
                $row = HotspotPage::row('custom');
                $original = (string) $row['original'];
                $hash = substr(sha1((string) HotspotPage::linkedPage($row)), 0, 12);
                $dirs = self::customerDirs($old);
                foreach ($dirs as $d) {
                    $gw->fetch(self::url($router, 'custom-login.orig.html', $hash), rtrim($d, '/') . '/login.orig.html');
                    $gw->fetch(self::url($router, 'custom-login.html', $hash), rtrim($d, '/') . '/login.html');
                    HotspotSdk::fetchSdk($gw, $d, $files);
                }
            }
            HotspotSdk::ensureWalledGarden($gw);
            $gw->close();
            $message = 'تم النشر في: ' . implode('، ', $dirs);
            self::record($router, $mode, 'deployed', $message, $by, [
                'dir' => mb_substr(implode(',', $dirs), 0, 160), 'old_dirs' => json_encode($old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'original' => $original, 'page_hash' => $hash,
            ]);
            Audit::log('hotspot.page.deploy', ($mode === 'ready' ? 'نشر الصفحة الجاهزة' : 'نشر صفحتي') . ' على ' . $router['name'], 'router', (int) $router['id'], ['mode' => $mode, 'dirs' => $dirs, 'old' => $old]);
            return ['ok' => true, 'message' => $message];
        } catch (MikroTikException $e) {
            $msg = $e->friendly();
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
        }
        self::record($router, $mode, 'failed', $msg, $by);
        Audit::log('hotspot.page.deploy_failed', 'تعذّر نشر صفحة الهوتسبوت على ' . $router['name'] . ': ' . $msg, 'router', (int) $router['id'], ['mode' => $mode]);
        return ['ok' => false, 'message' => $msg];
    }

    /** «صفحتي»: الأصل يعود إلى login.html في مجلد الزبون */
    private static function putOriginalBack(Gateway $gw, array $router, array $active, array $old): void
    {
        foreach (self::customerDirs($old) as $d) {
            $gw->fetch(self::url($router, 'orig-' . (int) $active['id'] . '.html', (string) $active['page_hash']), rtrim($d, '/') . '/login.html');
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

    /**
     * قراءة login.html الحالي من جهاز MikroTik (لـ «اربط صفحتي»). /file/read في RouterOS 7.13 فأحدث،
     * والقراءة كاملة فقط (مطابقة للحجم) وإلا خطأ واضح.
     * @return array{ok:bool, html?:string, path?:string, message?:string}
     */
    public static function readLogin(array $router): array
    {
        try {
            $gw = Gateway::for($router, 15.0);
            $profiles = self::profilesInUse($gw);
            if (!$profiles) {
                return ['ok' => false, 'message' => 'لا يوجد خادم هوتسبوت على جهاز MikroTik.'];
            }
            $dir = self::servedDir($profiles[0]);
            $active = self::active((int) $router['id']);
            if ($active && $active['mode'] === 'ready') {
                $dir = self::customerDirs((array) json_decode((string) $active['old_dirs'], true))[0] ?? $dir;
            }
            $path = trim(rtrim($dir, '/') . '/login.html', '/');
            $c = $gw->client();
            if ($active && $active['mode'] === 'custom') {
                // login.html الآن هو المربوط: الأصل في login.orig.html
                $path = trim(rtrim($dir, '/') . '/login.orig.html', '/');
            }
            $rows = $c->print('/file', ['name' => $path], ['.id', 'name', 'size']);
            if (!$rows) {
                return ['ok' => false, 'message' => 'لا يوجد ' . $path . ' على جهاز MikroTik.'];
            }
            $size = (int) preg_replace('/\D/', '', (string) ($rows[0]['size'] ?? '0'));
            if ($size <= 0 || $size > HotspotPage::UPLOAD_MAX) {
                return ['ok' => false, 'message' => 'حجم ' . $path . ' غير مقبول.'];
            }
            $c->setReadTimeout(30);
            $data = '';
            for ($off = 0; $off < $size; $off += 32768) {
                $r = $c->command('/file/read', ['file' => $path, 'offset' => $off, 'chunk-size' => 32768]);
                $data .= (string) ($r[0]['data'] ?? '');
            }
            $gw->close();
            if (strlen($data) !== $size) {
                return ['ok' => false, 'message' => 'تعذّرت قراءة الملف كاملاً من جهاز MikroTik.'];
            }
            return ['ok' => true, 'html' => $data, 'path' => $path];
        } catch (MikroTikException $e) {
            if (stripos($e->getMessage(), 'no such command') !== false) {
                return ['ok' => false, 'message' => 'جهاز MikroTik لا يدعم قراءة الملفات (يحتاج RouterOS 7.13 فأحدث).'];
            }
            return ['ok' => false, 'message' => $e->friendly()];
        }
    }

    /** محتوى ملف يطلبه الجهاز بأمر fetch (أو null) */
    public static function fileFor(array $router, string $file): ?string
    {
        if (str_starts_with($file, 'ready-')) {
            return HotspotPage::savedReadyFiles()[substr($file, 6)] ?? null;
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
