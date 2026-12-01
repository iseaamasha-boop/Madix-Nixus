<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;

/**
 * «صفحتي» مجلداً كاملاً كما على جهاز MikroTik: login.html (في hotspot_pages.original كما كان) وباقي ملفات المجلد في hotspot_page_files:
 * صفحات MikroTik الأخرى (status/alogin/logout/error/redirect/rlogin/radvert)، الأنماط والصور والخطوط والسكربتات ومجلد xml.
 *
 * الرفع: ملفات منفردة (تُضاف أو تستبدل بمسارها) أو ملف مضغوط zip أو مجلد (يُستبدل المجلد كله بالمضغوط). النظام:
 *   - يجد جذر المجلد في الملف المضغوط (حيث login.html) ويتجاهل ما خارجه وملفات أنظمة التشغيل والملفات المخفية،
 *   - يرفض المسارات الخطرة (.. ورموز التحكم) والملفات المشفّرة والروابط الرمزية، ويتحقق من الصور والصفحات،
 *   - يوحّد أسماء صفحات MikroTik (Login.HTM ← login.html)، ويحذف BOM وكتلة الربط القديمة، ويحوّل صفحات windows-1256 المعلنة إلى UTF-8،
 *   - يضع الملف المرفوع بلا مجلد حيث تشير إليه الصفحات والأنماط (img/logo.png)، وإلا في الجذر،
 *   - ملفات النظام (sn-config.js والمكتبة وlogin.orig.html) لا تُحفظ: النظام ينشر نسختها الحالية.
 */
final class HotspotBundle
{
    /** لكل ملف غير الصفحات، والمجلد كله، وعدد الملفات، والملف المضغوط المرفوع، ومدخلات الملف المضغوط التي تُفحص */
    public const FILE_MAX = 2 * 1048576;
    public const TOTAL_MAX = 8 * 1048576;
    public const COUNT_MAX = 150;
    public const ZIP_MAX = 24 * 1048576;
    public const ZIP_ENTRIES_MAX = 3000;

    /** صفحات MikroTik في جذر المجلد: الاسم => الدور */
    public const PAGES = [
        'login.html' => 'login', 'alogin.html' => 'alogin', 'status.html' => 'status', 'logout.html' => 'logout', 'error.html' => 'error',
        'redirect.html' => 'redirect', 'rlogin.html' => 'rlogin', 'radvert.html' => 'radvert', 'flogout.html' => 'flogout',
    ];

    /** الصفحات التي يربطها النظام بكتلته (الباقي يُنشر كما هو) */
    public const LINKED = ['login', 'alogin', 'status', 'logout', 'error'];

    /** الامتدادات المقبولة => النوع */
    public const TYPES = [
        'html' => 'page', 'htm' => 'page', 'css' => 'style', 'js' => 'script', 'json' => 'text', 'txt' => 'text', 'xml' => 'text', 'xsd' => 'text',
        'svg' => 'image', 'png' => 'image', 'jpg' => 'image', 'jpeg' => 'image', 'gif' => 'image', 'webp' => 'image', 'ico' => 'image', 'bmp' => 'image',
        'woff' => 'font', 'woff2' => 'font', 'ttf' => 'font', 'otf' => 'font', 'eot' => 'font',
        'mp3' => 'media', 'ogg' => 'media', 'mp4' => 'media', 'webm' => 'media',
    ];

    public const MIME = [
        'html' => 'text/html', 'htm' => 'text/html', 'css' => 'text/css', 'js' => 'text/javascript', 'json' => 'application/json', 'txt' => 'text/plain',
        'xml' => 'application/xml', 'xsd' => 'application/xml', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon', 'bmp' => 'image/bmp', 'woff' => 'font/woff', 'woff2' => 'font/woff2',
        'ttf' => 'font/ttf', 'otf' => 'font/otf', 'eot' => 'application/vnd.ms-fontobject', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
    ];

    // ---------------------------------------------------------------------
    // التعرّف على الملفات
    // ---------------------------------------------------------------------

    /** مسار نسبي آمن داخل مجلد الهوتسبوت (شرطة أمامية، بلا .. ولا رموز تحكم ولا محارف تكسر الروابط)، أو null */
    public static function cleanPath(string $p): ?string
    {
        $p = str_replace('\\', '/', trim($p));
        if ($p === '' || strlen($p) > 180 || !mb_check_encoding($p, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $p)) {
            return null;
        }
        $parts = [];
        foreach (explode('/', $p) as $seg) {
            $seg = trim($seg);
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..' || mb_strlen($seg) > 100 || !preg_match('/^[\p{L}\p{N}\p{M} ._\-+@()~,\[\]!=]+$/u', $seg)) {
                return null;
            }
            $parts[] = $seg;
        }
        if (!$parts || count($parts) > 8) {
            return null;
        }
        return implode('/', $parts);
    }

    public static function ext(string $path): string
    {
        $dot = strrpos($path, '.');
        return $dot === false || str_contains(substr($path, $dot), '/') ? '' : strtolower(substr($path, $dot + 1));
    }

    /** ملفات أنظمة التشغيل والمجلدات المخفية (لا تُحفظ ولا تُعدّ) */
    public static function isJunk(string $path): bool
    {
        $base = basename($path);
        if (str_starts_with($path, '__MACOSX/') || in_array(strtolower($base), ['.ds_store', 'thumbs.db', 'desktop.ini'], true) || str_starts_with($base, '._')) {
            return true;
        }
        foreach (explode('/', $path) as $seg) {
            if (str_starts_with($seg, '.')) {
                return true;
            }
        }
        return false;
    }

    /**
     * اسم صفحة MikroTik الموحّد في الجذر، والباقي كما هو:
     * Login.HTM ← login.html، ونسخ المتصفح وأنظمة التشغيل: «login (1).html» و«status-2.html» و«error - Copy.html».
     */
    public static function canonical(string $path): string
    {
        if (!str_contains($path, '/') && preg_match('/^([a-z]+)(?:\s*\(\d{1,3}\)|[-_]\d{1,3}|\s*[-_]?\s*copy(?:\s*\(\d{1,3}\))?)?\.html?$/i', $path, $m)
            && isset(self::PAGES[strtolower($m[1]) . '.html'])) {
            return strtolower($m[1]) . '.html';
        }
        return $path;
    }

    /** ملفات ينشرها النظام بنفسه في الجذر (المكتبة وملف الإعداد ونسخة login الأصلية) */
    public static function isSystem(string $path): bool
    {
        return in_array(strtolower($path), ['sn-config.js', HotspotSdk::SDK_FILE, strtolower(HotspotSdk::sdkName()), 'login.orig.html'], true);
    }

    /** دور الملف: صفحات MikroTik في الجذر بأسمائها، ثم النوع من الامتداد، أو '' لما لا يُقبل */
    public static function role(string $path): string
    {
        return self::PAGES[$path] ?? (self::TYPES[self::ext($path)] ?? '');
    }

    public static function isText(string $path): bool
    {
        return in_array(self::ext($path), ['html', 'htm', 'css', 'js', 'json', 'txt', 'xml', 'xsd', 'svg'], true);
    }

    // ---------------------------------------------------------------------
    // المراجع داخل الصفحات والأنماط، ومكان الملف المرفوع بلا مجلد
    // ---------------------------------------------------------------------

    /** المسارات النسبية التي تشير إليها صفحة HTML أو ملف CSS (بلا الروابط الخارجية ولا متغيرات MikroTik) */
    public static function references(string $path, string $content): array
    {
        $ext = self::ext($path);
        if (!in_array($ext, ['html', 'htm', 'css', 'svg'], true)) {
            return [];
        }
        $raw = [];
        if ($ext !== 'css') {
            preg_match_all('/\s(?:src|href|data-src|poster|background|data)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))/i', $content, $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                $raw[] = ($x[1] ?? '') . ($x[2] ?? '') . ($x[3] ?? '');
            }
            preg_match_all('/\ssrcset\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $content, $m, PREG_SET_ORDER);
            foreach ($m as $x) {
                foreach (explode(',', ($x[1] ?? '') . ($x[2] ?? '')) as $cand) {
                    $raw[] = (string) strtok(trim($cand), " \t");
                }
            }
        }
        preg_match_all('/url\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^)\s"\']+))\s*\)/i', $content, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $raw[] = ($x[1] ?? '') . ($x[2] ?? '') . ($x[3] ?? '');
        }
        preg_match_all('/@import\s+(?:"([^"]+)"|\'([^\']+)\')/i', $content, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $raw[] = ($x[1] ?? '') . ($x[2] ?? '');
        }
        $dir = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
        $out = [];
        foreach ($raw as $u) {
            $u = html_entity_decode(trim($u), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($u === '' || str_contains($u, '$(') || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#|\{)#i', $u)) {
                continue;
            }
            $u = (string) preg_replace('/[?#].*$/s', '', $u);
            $u = rawurldecode($u);
            if ($u === '' || str_ends_with($u, '/')) {
                continue;
            }
            $full = str_starts_with($u, '/') ? ltrim($u, '/') : ($dir !== '' ? $dir . '/' : '') . $u;
            $norm = self::resolve($full);
            if ($norm !== null && self::ext($norm) !== '') {
                $out[$norm] = $norm;
            }
        }
        return array_values($out);
    }

    /** مسار بعد حل ./ و../ (لا يخرج من المجلد) */
    private static function resolve(string $p): ?string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', $p)) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (!$parts) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $seg;
        }
        return $parts ? self::cleanPath(implode('/', $parts)) : null;
    }

    /** كل المراجع في ملفات المجلد: [مسار مشار إليه => [الملفات التي تشير إليه]] */
    public static function allReferences(array $files): array
    {
        $refs = [];
        foreach ($files as $path => $content) {
            foreach (self::references((string) $path, (string) $content) as $r) {
                $refs[$r][] = (string) $path;
            }
        }
        return $refs;
    }

    /** مكان ملف بلا مجلد: حيث تشير إليه الصفحات والأنماط بالاسم نفسه (الحالة كما هي أولاً)، وإلا الجذر */
    public static function place(string $name, array $refs): array
    {
        $exact = [];
        $loose = [];
        foreach (array_keys($refs) as $r) {
            $r = (string) $r;
            $b = basename($r);
            if ($b === $name) {
                $exact[] = $r;
            } elseif (strtolower($b) === strtolower($name)) {
                $loose[] = $r;
            }
        }
        $hit = $exact ?: $loose;
        sort($hit);
        return $hit ?: [$name];
    }

    // ---------------------------------------------------------------------
    // استلام الملفات (الرفع، الملف المضغوط، القراءة من جهاز MikroTik)
    // ---------------------------------------------------------------------

    /**
     * فك الملف المضغوط بأمان: لا تُكتب أي بايتات على القرص، والحدود تُفحص قبل القراءة وبعدها.
     * جذر المجلد: مجلد أقرب login.html، وإلا مجلد أقرب صفحة MikroTik، وإلا كما هو.
     * @return array{ok:bool, items?:array<int, array{path:string, bytes:string}>, skipped?:array<int, array{0:string,1:string}>, error?:string}
     */
    public static function unzip(string $file): array
    {
        if (!class_exists(\ZipArchive::class)) {
            return ['ok' => false, 'error' => 'الخادم لا يدعم الملفات المضغوطة.'];
        }
        if (!is_file($file) || filesize($file) > self::ZIP_MAX) {
            return ['ok' => false, 'error' => 'حجم الملف المضغوط أكبر من 24MB.'];
        }
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            return ['ok' => false, 'error' => 'الملف المضغوط تالف أو ليس بصيغة zip.'];
        }
        $entries = [];
        $skipped = [];
        $total = 0;
        try {
            $n = min($zip->numFiles, self::ZIP_ENTRIES_MAX);
            for ($i = 0; $i < $n; $i++) {
                $st = $zip->statIndex($i);
                if (!$st) {
                    continue;
                }
                $name = (string) $st['name'];
                if (str_ends_with(str_replace('\\', '/', $name), '/')) {
                    continue;
                }
                if (($st['encryption_method'] ?? 0) !== 0) {
                    return ['ok' => false, 'error' => 'الملف المضغوط محمي بكلمة مرور.'];
                }
                $attr = 0;
                $os = 0;
                if ($zip->getExternalAttributesIndex($i, $os, $attr) && $os === \ZipArchive::OPSYS_UNIX && (($attr >> 16) & 0xF000) === 0xA000) {
                    $skipped[] = [$name, 'رابط رمزي'];
                    continue;
                }
                $path = self::cleanPath($name);
                if ($path === null) {
                    $skipped[] = [$name, 'مسار غير مقبول'];
                    continue;
                }
                if (self::isJunk($path)) {
                    continue;
                }
                $size = (int) $st['size'];
                if ($size > self::FILE_MAX) {
                    $skipped[] = [$path, 'أكبر من 2MB'];
                    continue;
                }
                $total += $size;
                if ($total > self::TOTAL_MAX) {
                    return ['ok' => false, 'error' => 'محتوى الملف المضغوط أكبر من 8MB.'];
                }
                $entries[$path] = $i;
            }
            if ($zip->numFiles > self::ZIP_ENTRIES_MAX) {
                $skipped[] = ['…', 'الملف المضغوط فيه أكثر من ' . self::ZIP_ENTRIES_MAX . ' ملف'];
            }
            $root = self::root(array_keys($entries));
            $items = [];
            foreach ($entries as $path => $i) {
                if ($root !== '' && !str_starts_with($path, $root . '/')) {
                    $skipped[] = [$path, 'خارج مجلد الصفحة'];
                    continue;
                }
                $bytes = $zip->getFromIndex($i, self::FILE_MAX + 1);
                $declared = (int) ($zip->statIndex($i)['size'] ?? -1);
                if ($bytes === false || strlen($bytes) !== $declared) {
                    $skipped[] = [$path, 'تعذّر فكّه'];
                    continue;
                }
                $items[] = ['path' => $root !== '' ? substr($path, strlen($root) + 1) : $path, 'bytes' => $bytes];
            }
        } finally {
            $zip->close();
        }
        if (!$items) {
            return ['ok' => false, 'error' => 'الملف المضغوط لا يحتوي ملفات صفحة.', 'skipped' => $skipped];
        }
        return ['ok' => true, 'items' => $items, 'skipped' => $skipped];
    }

    /**
     * جذر المجلد في مسارات معطاة: مجلد أقرب login.html، وإلا أقرب صفحة MikroTik، وإلا المجلد الوحيد في الأعلى
     * إن كانت فيه صفحات (ملف مضغوط لمجلد قالب)، وإلا ''.
     */
    public static function root(array $paths): string
    {
        foreach ([['login.html'], array_keys(self::PAGES)] as $names) {
            $best = null;
            foreach ($paths as $p) {
                $p = (string) $p;
                if (in_array(self::canonical(basename($p)), $names, true) && ($best === null || substr_count($p, '/') < substr_count($best, '/'))) {
                    $best = $p;
                }
            }
            if ($best !== null) {
                return str_contains($best, '/') ? substr($best, 0, strrpos($best, '/')) : '';
            }
        }
        $root = '';
        while (true) {
            $top = null;
            $html = false;
            foreach ($paths as $p) {
                $rest = $root === '' ? (string) $p : substr((string) $p, strlen($root) + 1);
                if (!str_contains($rest, '/')) {
                    return $root;
                }
                $seg = substr($rest, 0, (int) strpos($rest, '/'));
                if ($top !== null && $seg !== $top) {
                    return $root;
                }
                $top = $seg;
                $html = $html || in_array(self::ext($rest), ['html', 'htm'], true);
            }
            if ($top === null || !$html) {
                return $root;
            }
            $root = $root === '' ? $top : $root . '/' . $top;
        }
    }

    /**
     * فحص ملفات مرفوعة أو مفكوكة أو مقروءة وتجهيزها للحفظ.
     * $items: [['path' => مسار نسبي معروف أو null للملف بلا مجلد, 'name' => اسم الملف, 'bytes' => المحتوى, 'origin' => zip|folder|file|router], ...]
     * @return array{files: array<string, array{bytes:string, flat:bool, origin:string}>, skipped: array<int, array{0:string,1:string}>, converted: string[]}
     */
    public static function intake(array $items): array
    {
        $files = [];
        $skipped = [];
        $converted = [];
        // الاسم الصحيح قبل نسخه («login.html» قبل «login (1).html») حين يأتيان معاً
        $copy = static fn (array $it): bool => ($n = basename(str_replace('\\', '/', (string) ($it['path'] ?? $it['name'] ?? '')))) !== self::canonical($n) && strtolower($n) !== self::canonical($n);
        usort($items, static fn (array $a, array $b): int => $copy($a) <=> $copy($b));
        foreach ($items as $it) {
            $given = isset($it['path']) && $it['path'] !== null && $it['path'] !== '';
            $label = (string) ($given ? $it['path'] : ($it['name'] ?? ''));
            $path = self::cleanPath($given ? (string) $it['path'] : basename(str_replace('\\', '/', (string) ($it['name'] ?? ''))));
            if ($path === null) {
                $skipped[] = [$label, 'اسم غير مقبول'];
                continue;
            }
            if (self::isJunk($path)) {
                continue;
            }
            $path = self::canonical($path);
            if (self::isSystem($path)) {
                $skipped[] = [$path, 'ينشره النظام'];
                continue;
            }
            $role = self::role($path);
            if ($role === '') {
                $skipped[] = [$path, 'نوع غير مقبول'];
                continue;
            }
            $bytes = (string) $it['bytes'];
            $check = self::check($path, $role, $bytes);
            if (!$check['ok']) {
                $skipped[] = [$path, $check['error']];
                continue;
            }
            if (!empty($check['converted'])) {
                $converted[] = $path;
            }
            if (isset($files[$path])) {
                $skipped[] = [$label, 'اسم مكرر'];
                continue;
            }
            $files[$path] = ['bytes' => $check['bytes'], 'flat' => !$given, 'origin' => (string) ($it['origin'] ?? ($given ? 'folder' : 'file'))];
        }
        return ['files' => $files, 'skipped' => $skipped, 'converted' => $converted];
    }

    /**
     * فحص ملف واحد: الصفحات بـ HotspotPage::acceptUpload (حتى 300KB، UTF-8 أو windows-1256 معلن، بلا BOM ولا كتلة ربط قديمة)،
     * الصور بقراءة رأسها، والنصوص بلا بايت صفري، والباقي حتى 2MB.
     * @return array{ok:bool, bytes?:string, error?:string, converted?:bool}
     */
    public static function check(string $path, string $role, string $bytes): array
    {
        if ($bytes === '') {
            return ['ok' => false, 'error' => 'الملف فارغ.'];
        }
        $ext = self::ext($path);
        if (in_array($ext, ['html', 'htm'], true)) {
            $res = HotspotPage::acceptUpload(basename($path), $bytes);
            return $res['ok'] ? ['ok' => true, 'bytes' => $res['html'], 'converted' => !empty($res['converted'])] : $res;
        }
        if (strlen($bytes) > self::FILE_MAX) {
            return ['ok' => false, 'error' => 'أكبر من 2MB'];
        }
        if ($ext === 'svg') {
            return stripos($bytes, '<svg') !== false && !str_contains($bytes, "\0") ? ['ok' => true, 'bytes' => $bytes] : ['ok' => false, 'error' => 'صورة غير صالحة'];
        }
        if ($role === 'image') {
            return @getimagesizefromstring($bytes) !== false ? ['ok' => true, 'bytes' => $bytes] : ['ok' => false, 'error' => 'صورة غير صالحة'];
        }
        if (self::isText($path) && str_contains($bytes, "\0")) {
            return ['ok' => false, 'error' => 'ليس ملفاً نصياً'];
        }
        return ['ok' => true, 'bytes' => $bytes];
    }

    /**
     * أماكن الملفات بلا مجلد بعد معرفة كل ملفات المجلد: حيث تشير إليها الصفحات والأنماط، وإلا الجذر.
     * $files: [مسار => ['bytes' => ..., 'flat' => bool, 'origin' => ...]] ، $existing: [مسار => محتوى] للملفات المحفوظة قبل الرفع.
     * الملف المعروف المسار الذي لا يشير إليه شيء ويشار إلى اسمه في مكان آخر يُنسخ إلى ذلك المكان أيضاً (يُصلح الروابط).
     * @return array<string, array{bytes:string, origin:string}> [مسار نهائي => الملف]
     */
    public static function arrange(array $files, array $existing): array
    {
        $all = $existing;
        $out = [];
        $flat = [];
        foreach ($files as $path => $f) {
            if ($f['flat'] && !in_array(self::ext((string) $path), ['html', 'htm'], true)) {
                $flat[(string) $path] = $f['bytes'];
                continue;
            }
            $out[(string) $path] = ['bytes' => $f['bytes'], 'origin' => (string) ($f['origin'] ?? 'file')];
            $all[(string) $path] = $f['bytes'];
        }
        // الأنماط أولاً: مراجعها (الصور والخطوط) تُحسب من مكانها النهائي
        uksort($flat, static fn ($a, $b): int => ((self::ext((string) $b) === 'css') <=> (self::ext((string) $a) === 'css')) ?: strcmp((string) $a, (string) $b));
        foreach ($flat as $name => $bytes) {
            foreach (self::place((string) $name, self::allReferences($all)) as $p) {
                $out[$p] = ['bytes' => $bytes, 'origin' => 'file'];
                $all[$p] = $bytes;
            }
        }
        $refs = self::allReferences($all);
        foreach ($files as $path => $f) {
            $path = (string) $path;
            if ($f['flat'] || isset($refs[$path]) || !in_array(self::role($path), ['image', 'style', 'script', 'font', 'media'], true)) {
                continue;
            }
            foreach (self::place(basename($path), $refs) as $p) {
                if ($p !== basename($path) && !isset($all[$p])) {
                    $out[$p] = ['bytes' => $f['bytes'], 'origin' => (string) ($f['origin'] ?? 'file')];
                    $all[$p] = $f['bytes'];
                }
            }
        }
        return $out;
    }

    /**
     * ملفات رُفعت سابقاً بلا مجلد ولا يشير إليها شيء: تنتقل إلى حيث تشير الصفحات والأنماط باسمها
     * (رفع صفحة جديدة بعد صورها). @return int عدد الملفات المنقولة
     */
    public static function relocate(): int
    {
        $all = self::all();
        $refs = self::allReferences($all);
        $moved = 0;
        foreach (DB::rows("SELECT id, path FROM hotspot_page_files WHERE origin = 'file'") as $r) {
            $path = (string) $r['path'];
            if (isset($refs[$path]) || str_contains($path, '/')) {
                continue;
            }
            $targets = array_values(array_filter(self::place(basename($path), $refs), static fn ($p) => $p !== $path && !isset($all[$p])));
            if (!$targets) {
                continue;
            }
            $bytes = $all[$path];
            self::remove((int) $r['id']);
            unset($all[$path]);
            self::store(array_fill_keys($targets, ['bytes' => $bytes, 'origin' => 'file']), false);
            foreach ($targets as $p) {
                $all[$p] = $bytes;
            }
            $moved++;
        }
        return $moved;
    }

    // ---------------------------------------------------------------------
    // التخزين
    // ---------------------------------------------------------------------

    /** ملفات المجلد بلا المحتوى (للعرض)، مرتبة: صفحات MikroTik ثم الباقي بالمسار */
    public static function rows(): array
    {
        $rows = DB::rows('SELECT id, path, role, origin, size, sha1, created_at, updated_at FROM hotspot_page_files ORDER BY path');
        $order = array_flip(array_keys(self::PAGES));
        usort($rows, static function (array $a, array $b) use ($order): int {
            $x = $order[$a['path']] ?? 100;
            $y = $order[$b['path']] ?? 100;
            return $x === $y ? strcmp((string) $a['path'], (string) $b['path']) : $x <=> $y;
        });
        return $rows;
    }

    public static function find(int $id): ?array
    {
        return DB::row('SELECT * FROM hotspot_page_files WHERE id = ?', [$id]);
    }

    /** محتوى ملف بالبصمة (للتنزيل إلى جهاز MikroTik) */
    public static function bySha1(string $sha1): ?string
    {
        $v = DB::value('SELECT content FROM hotspot_page_files WHERE sha1 = ? LIMIT 1', [$sha1]);
        return $v === null || $v === false ? null : (string) $v;
    }

    /** المجلد كله (أو المسارات $only فقط): [مسار => محتوى]، login.html من hotspot_pages */
    public static function all(?array $row = null, ?array $only = null): array
    {
        $out = [];
        $row ??= HotspotPage::row('custom');
        if ($row && (string) $row['original'] !== '' && ($only === null || in_array('login.html', $only, true))) {
            $out['login.html'] = (string) $row['original'];
        }
        $sql = 'SELECT path, content FROM hotspot_page_files';
        $params = [];
        if ($only !== null) {
            $params = array_values(array_diff(array_map('strval', $only), ['login.html']));
            if (!$params) {
                return $out;
            }
            $sql .= ' WHERE path IN (' . DB::in($params) . ')';
        }
        foreach (DB::rows($sql . ' ORDER BY path', $params) as $f) {
            $out[(string) $f['path']] = (string) $f['content'];
        }
        return $out;
    }

    /**
     * حفظ ملفات (غير login.html): الاستبدال يحذف كل ملفات المجلد الأخرى أولاً، والإضافة تستبدل الملف بمساره.
     * @param array<string, array{bytes:string, origin:string}> $files
     */
    public static function store(array $files, bool $replace): void
    {
        DB::pdo()->beginTransaction();
        try {
            if ($replace) {
                DB::query('DELETE FROM hotspot_page_files');
            }
            foreach ($files as $path => $f) {
                $path = (string) $path;
                if ($path === 'login.html') {
                    continue;
                }
                $bytes = (string) $f['bytes'];
                $data = ['role' => self::role($path), 'origin' => substr((string) ($f['origin'] ?? 'file'), 0, 10), 'content' => $bytes, 'size' => strlen($bytes), 'sha1' => sha1($bytes), 'updated_at' => now()];
                if (DB::value('SELECT id FROM hotspot_page_files WHERE path = ?', [$path])) {
                    DB::update('hotspot_page_files', $data, 'path = ?', [$path]);
                } else {
                    DB::insert('hotspot_page_files', $data + ['path' => $path, 'created_at' => now()]);
                }
            }
            DB::pdo()->commit();
        } catch (\Throwable $e) {
            DB::pdo()->rollBack();
            throw $e;
        }
    }

    public static function remove(int $id): void
    {
        DB::query('DELETE FROM hotspot_page_files WHERE id = ?', [$id]);
    }

    public static function clear(): void
    {
        DB::query('DELETE FROM hotspot_page_files');
    }

    // ---------------------------------------------------------------------
    // المجلد كما يُنشر
    // ---------------------------------------------------------------------

    /** هل في الصفحة ربط يدوي بالمكتبة (لا تُحقن): SNHotspot.login في صفحة الدخول، وSNHotspot.status في صفحات الحالة */
    public static function manual(string $role, string $html): bool
    {
        $body = HotspotPage::strip($html);
        return match ($role) {
            'login' => (bool) preg_match('/SNHotspot\s*\.\s*login\s*\(/', $body),
            'alogin', 'status', 'logout' => (bool) preg_match('/SNHotspot\s*\.\s*status(?:Box)?\s*\(/', $body),
            default => false,
        };
    }

    /**
     * الملفات كما تُنشر على جهاز MikroTik: [مسار => ['content' => ..., 'linked' => bool, 'orig' => sha1 الأصل]].
     * login.html بكتلة الربط التلقائي، status/alogin/logout بكتلة الحالة، error بترجمة الرسالة، والباقي كما هو.
     * $pagesOnly: صفحات MikroTik المربوطة فقط (لطلبات الجهاز، بلا تحميل الصور والملفات الكبيرة)؛ $files: المجلد إن كان محمّلاً.
     */
    public static function published(?array $row = null, bool $pagesOnly = false, ?array $files = null): array
    {
        $row ??= HotspotPage::row('custom');
        $settings = $row ? (array) json_decode((string) ($row['settings'] ?? ''), true) : [];
        $ads = (bool) ($settings['show_ads'] ?? true);
        $out = [];
        $only = $pagesOnly ? array_keys(array_intersect(self::PAGES, self::LINKED)) : null;
        foreach ($files ?? self::all($row, $only) as $path => $content) {
            $role = self::role($path);
            $linked = $content;
            if ($path === 'login.html') {
                $linked = (string) HotspotPage::linkedPage($row);
            } elseif (isset(self::PAGES[$path]) && in_array($role, self::LINKED, true) && !self::manual($role, $content)) {
                $linked = $role === 'error'
                    ? HotspotPage::inject($content, HotspotPage::errorBlock())
                    : HotspotPage::inject($content, HotspotPage::statusBlock($ads && $role === 'status', HotspotPage::detect($content)['ads']));
            }
            $out[$path] = ['content' => $linked, 'linked' => $linked !== $content, 'orig' => sha1($content)];
        }
        return $out;
    }

    /** المسارات التي تشير إليها الصفحات والأنماط وليست في المجلد: [مسار => [من يشير إليه]] */
    public static function missing(array $files): array
    {
        $out = [];
        foreach (self::allReferences($files) as $ref => $from) {
            if (!isset($files[$ref]) && !self::isSystem($ref)) {
                $out[$ref] = array_values(array_unique($from));
            }
        }
        ksort($out);
        return $out;
    }

    /** المراجع الناقصة في المجلد المحفوظ (بقراءة الصفحات والأنماط فقط) */
    public static function missingNow(?array $row = null): array
    {
        $row ??= HotspotPage::row('custom');
        $paths = array_map('strval', DB::column('SELECT path FROM hotspot_page_files'));
        if ($row && (string) $row['original'] !== '') {
            $paths[] = 'login.html';
        }
        $texts = self::all($row, array_values(array_filter($paths, static fn (string $p): bool => in_array(self::ext($p), ['html', 'htm', 'css', 'svg'], true))));
        $files = array_fill_keys($paths, '');
        foreach ($texts as $p => $c) {
            $files[$p] = $c;
        }
        return self::missing($files);
    }

    /**
     * الصفحة كما تُنشر على الجهاز: كل ملف أنماط محلي من المجلد (<link rel="stylesheet">) يصير <style> داخل الصفحة،
     * ومسارات url() و@import فيه تُكتب من مكان الصفحة، والخطوط والصور تبقى ملفات على الجهاز. فلا تُخرّب الصفحةَ نسخةٌ
     * قديمة محفوظة (في متصفح الزبون أو في جهاز MikroTik) من ملف أنماط بالاسم نفسه من تصميم سابق، وتطابق المعاينة.
     * الأنماط التي فيها «$(» تبقى ملفاً (جهاز MikroTik يقرؤه متغيراً داخل الصفحة).
     */
    public static function inlineStyles(string $html, string $pagePath, array $files): string
    {
        $dir = str_contains($pagePath, '/') ? substr($pagePath, 0, strrpos($pagePath, '/')) : '';
        $up = $dir === '' ? '' : str_repeat('../', substr_count($dir, '/') + 1);
        return (string) preg_replace_callback('/<link\b[^>]*>/i', static function (array $m) use ($files, $dir, $up): string {
            if (!preg_match('/\brel\s*=\s*["\']?[^"\'>]*stylesheet/i', $m[0]) || !preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $m[0], $h)) {
                return $m[0];
            }
            $ref = html_entity_decode(($h[1] ?? '') . ($h[2] ?? '') . ($h[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($ref === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $ref) || str_contains($ref, '$(')) {
                return $m[0];
            }
            $clean = rawurldecode((string) preg_replace('/[?#].*$/s', '', $ref));
            $path = self::resolve(str_starts_with($clean, '/') ? ltrim($clean, '/') : ($dir !== '' ? $dir . '/' : '') . $clean);
            if ($path === null || !isset($files[$path]) || self::ext($path) !== 'css' || str_contains($files[$path], '$(')) {
                return $m[0];
            }
            $base = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
            $rebase = static function (string $u) use ($base, $up): ?string {
                $u = trim($u);
                if ($u === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|/|\#)#i', $u)) {
                    return null;
                }
                preg_match('/^([^?#]*)(.*)$/s', $u, $p);
                $full = self::resolve(($base !== '' ? $base . '/' : '') . rawurldecode($p[1]));
                return $full === null ? null : $up . $full . $p[2];
            };
            $css = (string) preg_replace_callback('/url\(\s*(["\']?)([^"\')]*)\1\s*\)/i', static function (array $u) use ($rebase): string {
                $r = $rebase($u[2]);
                return $r !== null ? 'url("' . str_replace('"', '%22', $r) . '")' : $u[0];
            }, $files[$path]);
            $css = (string) preg_replace_callback('/@import\s+(["\'])([^"\']+)\1/i', static function (array $u) use ($rebase): string {
                $r = $rebase($u[2]);
                return $r !== null ? '@import "' . str_replace('"', '%22', $r) . '"' : $u[0];
            }, $css);
            $media = preg_match('/\bmedia\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $m[0], $md) ? ' media="' . htmlspecialchars(($md[1] ?? '') . ($md[2] ?? ''), ENT_QUOTES) . '"' : '';
            return '<style' . $media . '>' . str_ireplace('</style', '<\/style', $css) . '</style>';
        }, $html);
    }

    /**
     * صفحة للمعاينة في اللوحة: الأنماط والصور والخطوط من المجلد نفسه مضمّنة (data:) فتظهر الصفحة كما هي
     * داخل إطار معزول بلا نفس الأصل. حد للتضمين حتى لا تكبر المعاينة.
     */
    public static function inline(string $html, string $pagePath, array $files): string
    {
        $budget = 2 * 1048576;
        $dir = str_contains($pagePath, '/') ? substr($pagePath, 0, strrpos($pagePath, '/')) : '';
        $uri = static function (string $ref, string $base) use ($files, &$budget): ?string {
            $ref = html_entity_decode(trim($ref), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($ref === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//|\#)#i', $ref) || str_contains($ref, '$(')) {
                return null;
            }
            $clean = rawurldecode((string) preg_replace('/[?#].*$/s', '', $ref));
            $full = str_starts_with($clean, '/') ? ltrim($clean, '/') : ($base !== '' ? $base . '/' : '') . $clean;
            $path = self::resolve($full);
            if ($path === null || !isset($files[$path])) {
                return null;
            }
            $mime = self::MIME[self::ext($path)] ?? '';
            $len = (int) ceil(strlen($files[$path]) / 3) * 4;
            if ($mime === '' || str_starts_with($mime, 'text/html') || $len > 600 * 1024 || $len > $budget) {
                return null;
            }
            $budget -= $len;
            return 'data:' . $mime . ';base64,' . base64_encode($files[$path]);
        };
        $css = static function (string $text, string $base) use ($uri): string {
            return (string) preg_replace_callback('/url\(\s*(["\']?)([^"\')]+)\1\s*\)/i', static function (array $m) use ($uri, $base): string {
                $d = $uri($m[2], $base);
                return $d !== null ? 'url("' . $d . '")' : $m[0];
            }, $text);
        };
        // <link rel="stylesheet" href="css/x.css"> ← <style> بمحتوى الملف وصوره
        $html = (string) preg_replace_callback('/<link\b[^>]*>/i', static function (array $m) use ($files, $dir, $css): string {
            if (!preg_match('/\brel\s*=\s*["\']?[^"\'>]*stylesheet/i', $m[0]) || !preg_match('/\bhref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $m[0], $h)) {
                return $m[0];
            }
            $ref = html_entity_decode(($h[1] ?? '') . ($h[2] ?? '') . ($h[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($ref === '' || preg_match('#^(?:[a-z][a-z0-9+.-]*:|//)#i', $ref)) {
                return $m[0];
            }
            $clean = rawurldecode((string) preg_replace('/[?#].*$/s', '', $ref));
            $path = self::resolve(str_starts_with($clean, '/') ? ltrim($clean, '/') : ($dir !== '' ? $dir . '/' : '') . $clean);
            if ($path === null || !isset($files[$path])) {
                return $m[0];
            }
            $base = str_contains($path, '/') ? substr($path, 0, strrpos($path, '/')) : '';
            return '<style>' . str_ireplace('</style', '<\/style', $css($files[$path], $base)) . '</style>';
        }, $html);
        // الصور ومصادر الوسائط
        $html = (string) preg_replace_callback('/(\s(?:src|poster|background)\s*=\s*)(?:"([^"]*)"|\'([^\']*)\')/i', static function (array $m) use ($uri, $dir): string {
            $d = $uri(($m[2] ?? '') . ($m[3] ?? ''), $dir);
            return $d !== null ? $m[1] . '"' . $d . '"' : $m[0];
        }, $html);
        // url() في style وفي <style>
        return $css($html, $dir);
    }

    /**
     * الصفحة كاملة كما يراها الزبون على هاتفه، للمعاينة في اللوحة: النسخة المربوطة بقيم MikroTik تجريبية، وأنماطها وصورها
     * وخطوطها وسكربتاتها من المجلد مضمّنة، والمكتبة نفسها مع واجهة وهمية (HotspotPage::previewShim) مكان ملف الإعداد والمكتبة،
     * فتظهر بطاقة الوقت والرصيد والإعلانات ورسالة الخطأ بالعربية كما على الجهاز.
     * الإطار يبقى على الصفحة: روابط MikroTik والروابط النسبية إلى `$stay` (رابط يرد 204، فيُلغى التحويل بعد الدخول وغيره)،
     * وبلا تحويل تلقائي (meta refresh) ولا base من الصفحة، وسياسة أمان تمنع اتصالها بالشبكة وإرسال النماذج والإطارات،
     * والنقر على الروابط لا ينقل (HotspotPage::previewGuard). تُعرض في إطار sandbox="allow-scripts" بلا نفس الأصل.
     */
    public static function previewPage(string $html, string $path, array $files, array $vars, array $data, string $stay = ''): string
    {
        $html = HotspotPage::servlet($html, HotspotPage::stayVars($vars, $stay));
        $html = (string) preg_replace('/<meta\b[^>]*http-equiv\s*=\s*["\']?\s*refresh[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<base\b[^>]*>/i', '', $html);
        $names = array_map(static fn (string $n): string => preg_quote($n, '#'), array_unique(['sn-config.js', HotspotSdk::SDK_FILE, HotspotSdk::sdkName()]));
        $shim = HotspotPage::previewShim($data);
        $done = false;
        $html = (string) preg_replace_callback(
            '#<script\b[^>]*\bsrc\s*=\s*["\']?(?:\./|/)?(?:' . implode('|', $names) . ')(?:\?[^"\'\s>]*)?["\']?[^>]*>\s*</script>\s*#i',
            static function () use (&$done, $shim): string {
                if ($done) {
                    return '';
                }
                $done = true;
                return $shim;
            },
            $html
        );
        return HotspotPage::previewGuard(self::inline($html, $path, $files), $stay);
    }

    /** صفحات المعاينة معاً: صفحات الجذر (الدخول والحالة وبعد الدخول والخروج والخطأ وغيرها)، بلا صفحات التحويل وبلا مجلد xml */
    public static function galleryPage(string $path): bool
    {
        return !str_contains($path, '/') && in_array(self::ext($path), ['html', 'htm'], true)
            && !in_array(self::PAGES[$path] ?? '', ['redirect', 'rlogin', 'radvert', 'flogout'], true);
    }

    /** ملف zip من ملفات: [مسار => محتوى] */
    public static function zip(array $files): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mnxhs');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $path => $content) {
            $zip->addFromString((string) $path, (string) $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);
        return $bytes;
    }
}
