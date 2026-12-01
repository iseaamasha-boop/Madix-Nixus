<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * صفحة Hot Spot على أجهزة MikroTik:
 *   «صفحة جاهزة»: صفحات login/status/logout/error… من قوالب النظام بإعدادات كل شبكة.
 *   «اربط صفحتي»: صفحة الزبون كما هي مع كتلة ربط واحدة بين <!-- madix:begin --> و<!-- madix:end --> قبل </body>.
 *
 * كل نص من صاحب الشبكة يُهرَّب لـ HTML ولـ JavaScript، ولا يصل «$» منه إلى الملفات أبداً (&#36; أو \u0024)،
 * لأن جهاز MikroTik يقرأ «$(» متغيراً ولا توجد في توثيقه طريقة لكتابته حرفياً.
 */
final class HotspotPage
{
    /** تصاميم «صفحة جاهزة» (HotspotThemes::THEMES) */
    public const TEMPLATES = [
        'madix'    => 'ماديكس',
        'emerald'  => 'زمرّدي',
        'ocean'    => 'محيطي',
        'midnight' => 'ليلي',
        'royal'    => 'ملكي',
        'sunset'   => 'غروب',
        'glass'    => 'زجاجي',
        'minimal'  => 'بسيط',
        'carbon'   => 'كربوني',
        'mint'     => 'نعناعي',
    ];

    public const COLORS = ['#2453d6', '#0e7490', '#0f766e', '#7c3aed', '#be123c', '#c2410c', '#b45309', '#1e293b'];

    /** الحدود: login.html بلا الشعار، والمجلد كله (مع الخط والمكتبة)، والشعار وأيقونة زر الدفع بعد التصغير، وصفحة الزبون المرفوعة */
    public const LOGIN_BUDGET = 40 * 1024;
    public const FOLDER_BUDGET = 400 * 1024;
    public const LOGO_MAX = 24 * 1024;
    public const ICON_MAX = 12 * 1024;
    public const UPLOAD_MAX = 300 * 1024;

    /** رسائل جهاز MikroTik الإنجليزية الشائعة (errors.txt الافتراضي) وترجمتها: نمط => نص */
    public const ERRORS = [
        'invalid username or password' => 'رقم الكرت أو كلمة المرور غير صحيحة.',
        'no more sessions are allowed' => 'الكرت مستخدم الآن على جهاز آخر.',
        'uptime limit' => 'انتهى وقت الكرت.',
        'traffic limit' => 'انتهى رصيد الكرت.',
        'not allowed to log in from this mac' => 'الكرت مرتبط بجهاز آخر.',
        'radius server is not responding' => 'الخدمة لا تستجيب الآن، حاول بعد قليل.',
        'already authorizing' => 'جارٍ الدخول، انتظر لحظة.',
        'challenge response' => 'أعد المحاولة.',
        'no more free addresses|ip pool' => 'لا توجد عناوين متاحة الآن، حاول بعد قليل.',
        'not logged in' => 'لم يتم تسجيل الدخول.',
    ];

    public const BEGIN = '<!-- madix:begin -->';
    public const END = '<!-- madix:end -->';

    /** صفحات المجلد الجاهز (الملفات التي ينزّلها جهاز MikroTik) */
    public const READY_PAGES = ['login.html', 'alogin.html', 'status.html', 'logout.html', 'error.html', 'rlogin.html', 'redirect.html'];

    /** متغيرات MikroTik التي تكتبها القوالب وكتلة الربط (أي «$(» غيرها في ملف مولّد خطأ) */
    public const SERVLET_VARS = ['link-login-only', 'link-login', 'link-orig', 'link-orig-esc', 'link-logout', 'link-status', 'link-redirect', 'link-redirect-esc',
        'chap-id', 'chap-challenge', 'mac', 'ip', 'username', 'username-esc', 'error', 'error-esc', 'identity', 'session-time-left', 'session-time-left-secs',
        'uptime', 'uptime-secs', 'bytes-in', 'bytes-out', 'bytes-in-nice', 'bytes-out-nice', 'remain-bytes-total', 'refresh-timeout', 'refresh-timeout-secs', 'link-redirect', 'mac-esc'];

    // ---------------------------------------------------------------------
    // التخزين
    // ---------------------------------------------------------------------

    public static function row(string $mode): ?array
    {
        return DB::row('SELECT * FROM hotspot_pages WHERE mode = ?', [$mode]);
    }

    /** حفظ صف الوضع (إنشاء أو تحديث) */
    public static function store(string $mode, array $data): void
    {
        $data['updated_by'] = \App\Core\Auth::id();
        $data['updated_at'] = now();
        if (self::row($mode)) {
            DB::update('hotspot_pages', $data, 'mode = ?', [$mode]);
        } else {
            DB::insert('hotspot_pages', $data + ['mode' => $mode, 'created_at' => now()]);
        }
    }

    /** إعدادات «صفحة جاهزة» بقيمها الافتراضية */
    public static function readySettings(?array $row = null): array
    {
        $row ??= self::row('ready');
        $s = $row ? (array) json_decode((string) $row['settings'], true) : [];
        $saved = (string) ($row['template'] ?? '');
        $color = strtolower(trim((string) ($s['color'] ?? '')));
        // لون القوالب السابقة الافتراضي: التصميم الجديد يأخذ لونه هو
        if ($saved !== '' && !isset(HotspotThemes::THEMES[$saved]) && $color === self::COLORS[0]) {
            $color = '';
        }
        $cards = [];
        foreach ((array) ($s['cards'] ?? []) as $id => $x) {
            if (is_array($x) && preg_match('/^\d{1,9}$/', (string) $id)) {
                $cards[(string) $id] = ['on' => !empty($x['on']), 'badge' => (string) ($x['badge'] ?? ''), 'desc' => (string) ($x['desc'] ?? '')];
            }
        }
        return [
            'template'    => HotspotThemes::key($saved),
            'name'        => trim((string) ($s['name'] ?? '')) !== '' ? (string) $s['name'] : Settings::networkName(),
            'tagline'     => (string) ($s['tagline'] ?? 'إنترنت أسرع، اتصال أقوى، تجربة بلا توقف'),
            'color'       => $color === '' ? '' : self::color($color),
            'font'        => isset(HotspotThemes::FONTS[(string) ($s['font'] ?? '')]) ? (string) $s['font'] : '',
            'whatsapp'    => (string) ($s['whatsapp'] ?? self::whatsappDigits((string) Settings::get('general.whatsapp', ''))),
            'phone'       => (string) ($s['phone'] ?? self::phoneDigits((string) Settings::get('general.phone', ''))),
            'footer'      => (string) ($s['footer'] ?? ''),
            'ticker'      => (string) ($s['ticker'] ?? 'يسعدنا تقديم أفضل سرعات التصفح طوال اليوم'),
            'show_prices' => (bool) ($s['show_prices'] ?? true),
            'show_ads'    => (bool) ($s['show_ads'] ?? true),
            'logo'        => (string) ($s['logo'] ?? ''),
            'logo_plain'  => (bool) ($s['logo_plain'] ?? false),
            'bg'          => (string) ($s['bg'] ?? ''),
            'pay_on'      => (bool) ($s['pay_on'] ?? false),
            'pay_label'   => (string) ($s['pay_label'] ?? 'شراء البطاقات'),
            'pay_link'    => (string) ($s['pay_link'] ?? ''),
            'pay_icon'    => (string) ($s['pay_icon'] ?? ''),
            'cards'       => $cards,
        ];
    }

    /** رقم هاتف للعرض والاتصال: أرقام لاتينية و+ في البداية فقط، أو فارغ */
    public static function phoneDigits(string $s): string
    {
        $d = (string) preg_replace('/[^\d+]/', '', latin_digits($s));
        $d = ($d !== '' && $d[0] === '+' ? '+' : '') . str_replace('+', '', $d);
        return strlen(ltrim($d, '+')) >= 6 && strlen(ltrim($d, '+')) <= 15 ? $d : '';
    }

    // ---------------------------------------------------------------------
    // الهروب والألوان
    // ---------------------------------------------------------------------

    /** نص لـ HTML (محتوى أو قيمة خاصية)، بلا «$» */
    public static function h(string $s): string
    {
        return str_replace('$', '&#36;', htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
    }

    /** قيمة لـ JavaScript (داخل <script>)، بلا «$» ولا </script> */
    public static function js(mixed $v): string
    {
        $j = (string) json_encode($v, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return str_replace('$', '\u0024', $j);
    }

    /** هل في النص «$(» (يقرؤه جهاز MikroTik متغيراً) */
    public static function hasServletSyntax(string $s): bool
    {
        return str_contains($s, '$(');
    }

    public static function color(string $hex): string
    {
        $hex = strtolower(trim($hex));
        if (preg_match('/^#?([0-9a-f])([0-9a-f])([0-9a-f])$/', $hex, $m)) {
            $hex = '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
        }
        return preg_match('/^#?[0-9a-f]{6}$/', $hex) ? '#' . ltrim($hex, '#') : self::COLORS[0];
    }

    public static function whatsappDigits(string $s): string
    {
        $d = (string) preg_replace('/\D+/', '', latin_digits($s));
        return strlen($d) >= 7 && strlen($d) <= 15 ? $d : '';
    }

    /** ألوان القالب من لون الشبكة (قيم ثابتة: متصفحات أندرويد القديمة لا تعرف متغيرات CSS) */
    public static function palette(string $hex): array
    {
        $hex = self::color($hex);
        $rgb = [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
        $mix = static function (array $a, array $b, float $t): string {
            return sprintf('#%02x%02x%02x', (int) round($a[0] + ($b[0] - $a[0]) * $t), (int) round($a[1] + ($b[1] - $a[1]) * $t), (int) round($a[2] + ($b[2] - $a[2]) * $t));
        };
        $lin = static function (int $c): float {
            $c /= 255;
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        };
        $lum = 0.2126 * $lin($rgb[0]) + 0.7152 * $lin($rgb[1]) + 0.0722 * $lin($rgb[2]);
        $onWhite = 1.05 / ($lum + 0.05);
        $onDark = ($lum + 0.05) / 0.0638;
        // اللون الثاني للتدرج: نفس اللون بزاوية أخرى على دائرة الألوان
        [$h, $s, $l] = self::toHsl($rgb);
        $c2 = self::fromHsl(fmod($h + 38, 360), min(1, $s * 1.05), min(0.62, max(0.36, $l)));
        // اللون المجاور من الجهة الأخرى (لتدرج «بحري» نحو الفيروزي)
        $c3 = self::fromHsl(fmod($h + 328, 360), min(1, $s * 1.05), min(0.6, max(0.4, $l + 0.06)));
        $rgbStr = $rgb[0] . ',' . $rgb[1] . ',' . $rgb[2];
        return [
            '{C}'   => $hex,
            '{CD}'  => $mix($rgb, [0, 0, 0], 0.24),
            '{CL}'  => $mix($rgb, [255, 255, 255], 0.93),
            '{CL2}' => $mix($rgb, [255, 255, 255], 0.82),
            '{CT}'  => $onWhite >= $onDark ? '#ffffff' : '#111827',
            '{C2}'  => $c2,
            '{C3}'  => $c3,
            '{CA}'  => 'rgba(' . $rgbStr . ',.28)',
            '{CG}'  => 'rgba(' . $rgbStr . ',.5)',
            '{CF}'  => 'rgba(' . $rgbStr . ',.16)',
            '{CS}'  => 'rgba(' . $rgbStr . ',.1)',
        ];
    }

    private static function toHsl(array $rgb): array
    {
        [$r, $g, $b] = [$rgb[0] / 255, $rgb[1] / 255, $rgb[2] / 255];
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        if ($max === $min) {
            return [0.0, 0.0, $l];
        }
        $d = $max - $min;
        $s = $l > 0.5 ? $d / (2 - $max - $min) : $d / ($max + $min);
        $h = match (true) {
            $max === $r => fmod(($g - $b) / $d + ($g < $b ? 6 : 0), 6),
            $max === $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        };
        return [$h * 60, $s, $l];
    }

    private static function fromHsl(float $h, float $s, float $l): string
    {
        $c = (1 - abs(2 * $l - 1)) * $s;
        $x = $c * (1 - abs(fmod($h / 60, 2) - 1));
        $m = $l - $c / 2;
        [$r, $g, $b] = match (true) {
            $h < 60 => [$c, $x, 0],
            $h < 120 => [$x, $c, 0],
            $h < 180 => [0, $c, $x],
            $h < 240 => [0, $x, $c],
            $h < 300 => [$x, 0, $c],
            default => [$c, 0, $x],
        };
        return sprintf('#%02x%02x%02x', (int) round(($r + $m) * 255), (int) round(($g + $m) * 255), (int) round(($b + $m) * 255));
    }

    // ---------------------------------------------------------------------
    // «صفحة جاهزة»
    // ---------------------------------------------------------------------

    /**
     * ملفات المجلد: [اسم الملف => المحتوى]: الصفحات بترتيب READY_PAGES، ثم الخط (fonts/…)، والشعار وأيقونة زر الدفع إن وُجدا.
     * $logo و$payIcon: [اسم الملف, البايتات] أو null؛ $bgUrl: صورة خلفية الرأس
     */
    public static function readyFiles(array $s, ?array $logo = null, ?string $bgUrl = null, ?array $payIcon = null): array
    {
        $all = HotspotThemes::files($s, $logo, $bgUrl, $payIcon) + [
            'rlogin.html'   => self::redirectPage('Hotspot login required'),
            'redirect.html' => self::redirectPage('Hotspot redirect'),
        ];
        $files = [];
        foreach (self::READY_PAGES as $page) {
            $files[$page] = $all[$page];
        }
        return $files + $all;
    }

    /** أيقونة زر الدفع المحفوظة كما تُنشر مع الصفحة: [pay.png|pay.jpg, البايتات] */
    public static function payIconFile(string $rel): ?array
    {
        $f = self::logoFile($rel);
        return $f ? ['pay.' . substr($f[0], 5), $f[1]] : null;
    }

    /** الشعار المحفوظ كما يُنشر مع الصفحة: [logo.png|logo.jpg, البايتات] */
    public static function logoFile(string $rel): ?array
    {
        if ($rel === '' || !str_starts_with($rel, 'uploads/') || str_contains($rel, '..')) {
            return null;
        }
        $path = PUBLIC_PATH . '/' . $rel;
        if (!is_file($path)) {
            return null;
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpg';
        return ['logo.' . $ext, (string) file_get_contents($path)];
    }

    /**
     * صورة مرفوعة بعد التصغير (الشعار والخلفية): [البايتات, png|jpg] أو null.
     * PNG وWEBP بشفافية تبقى PNG، وJPG يبقى JPG؛ يُصغَّر حتى لا يزيد على $maxOut.
     */
    public static function imageBytes(array $file, int $maxUpload, int $edge, int $maxOut): ?array
    {
        $tmp = (string) ($file['tmp_name'] ?? '');
        if (($file['size'] ?? 0) <= 0 || $file['size'] > $maxUpload || $tmp === '' || !is_file($tmp)) {
            return null;
        }
        $info = @getimagesize($tmp);
        if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || !function_exists('imagecreatetruecolor')) {
            return null;
        }
        $src = match ($info[2]) {
            IMAGETYPE_PNG => @imagecreatefrompng($tmp),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($tmp),
            default => @imagecreatefromwebp($tmp),
        };
        if (!$src) {
            return null;
        }
        $png = $info[2] !== IMAGETYPE_JPEG;
        $w = imagesx($src);
        $h = imagesy($src);
        $bytes = null;
        for ($try = 0; $try < 5; $try++) {
            $scale = min(1, $edge / max($w, $h)) * (0.8 ** $try);
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            if ($png) {
                imagealphablending($dst, false);
                imagesavealpha($dst, true);
                imagefill($dst, 0, 0, (int) imagecolorallocatealpha($dst, 0, 0, 0, 127));
            }
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            ob_start();
            $png ? imagepng($dst, null, 9) : imagejpeg($dst, null, 80 - $try * 8);
            $bytes = (string) ob_get_clean();
            imagedestroy($dst);
            if (strlen($bytes) <= $maxOut) {
                break;
            }
        }
        imagedestroy($src);
        return $bytes !== null && strlen($bytes) <= $maxOut ? [$bytes, $png ? 'png' : 'jpg'] : null;
    }

    /** حفظ صورة الصفحة (الشعار أو الخلفية) مصغّرة في مجلد الرفع؛ المسار النسبي أو null */
    public static function saveImage(array $file, string $prefix, int $maxUpload, int $edge, int $maxOut): ?string
    {
        $img = self::imageBytes($file, $maxUpload, $edge, $maxOut);
        if (!$img) {
            return null;
        }
        [$dir, $rel] = upload_dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $name = 'hs-' . $prefix . '-' . bin2hex(random_bytes(8)) . '.' . $img[1];
        if (@file_put_contents($dir . '/' . $name, $img[0]) === false) {
            return null;
        }
        @chmod($dir . '/' . $name, 0644);
        return $rel . '/' . $name;
    }

    /**
     * صفحة المعاينة في اللوحة: الصفحة بقيم MikroTik تجريبية، والمكتبة نفسها مضمّنة مع واجهة وهمية
     * ترد ببيانات الشبكة (الباقات والإعلانات) فلا يتصل الإطار المعزول بالنظام ولا يُحسب ظهور للإعلانات.
     */
    public static function previewDocument(array $files, string $page, ?array $logo, array $data, string $stay = ''): string
    {
        $vars = self::stayVars(self::sampleVars($page === 'error.html' ? ['error' => 'invalid username or password'] : []), $stay);
        $html = self::servlet((string) ($files[$page] ?? $files['login.html']), $vars);
        $html = str_replace("<script src=\"sn-config.js\"></script>\n<script src=\"" . self::h(HotspotSdk::sdkName()) . "\"></script>\n", self::previewShim($data), $html);
        // الشعار وأيقونة زر الدفع والخط من ملفات المجلد نفسه (data:) فتظهر المعاينة كما على الجهاز
        $html = (string) preg_replace_callback('/src="((?:logo|pay)\.(?:png|jpg))"/', static function (array $m) use ($files): string {
            return isset($files[$m[1]]) ? 'src="data:image/' . (str_ends_with($m[1], '.png') ? 'png' : 'jpeg') . ';base64,' . base64_encode($files[$m[1]]) . '"' : $m[0];
        }, $html);
        $html = (string) preg_replace_callback('#url\("(fonts/[a-z0-9-]+\.woff2)"\)#', static function (array $m) use ($files): string {
            return isset($files[$m[1]]) ? 'url("data:font/woff2;base64,' . base64_encode($files[$m[1]]) . '")' : $m[0];
        }, $html);
        // الإطار يبقى على الصفحة: بلا تحديث تلقائي (صفحة بعد الدخول)، والروابط لا تنقل
        return self::previewGuard($html, $stay);
    }

    /**
     * روابط MikroTik في المعاينة: كلها إلى رابط في النظام يرد 204 (`$stay`)، فيُلغي المتصفح أي انتقال إليها ويبقى الإطار
     * على الصفحة (كالتحويل بعد الدخول في alogin.html الافتراضية: location.href = unescape('$(link-redirect-esc)'))
     */
    public static function stayVars(array $vars, string $stay): array
    {
        if ($stay === '') {
            return $vars;
        }
        foreach (['link-login-only' => 'login', 'link-login' => 'login', 'link-orig' => 'orig', 'link-redirect' => 'orig',
            'link-status' => 'status', 'link-logout' => 'logout', 'link-advert' => 'advert'] as $k => $to) {
            $vars[$k] = $stay . $to;
        }
        return $vars;
    }

    /**
     * أول ما في وثيقة المعاينة، بعد DOCTYPE حتى لا يتغير وضع العرض وقبل أي سكربت: الأساس إلى رابط البقاء (فالروابط
     * النسبية مثل status.html لا تفتح اللوحة داخل الإطار)، وسياسة تمنع الاتصال بالشبكة وإرسال النماذج والإطارات،
     * والنقر على الروابط لا ينقل، والنوافذ المنبثقة والتنبيهات تُرد كما يردها مانع النوافذ (بلا رسائل خطأ).
     * التحديث التلقائي (meta refresh) و<base> الصفحة يُزالان.
     */
    public static function previewGuard(string $html, string $stay): string
    {
        $html = (string) preg_replace('/<meta\b[^>]*http-equiv\s*=\s*["\']?\s*refresh[^>]*>/i', '', $html);
        $html = (string) preg_replace('/<base\b[^>]*>/i', '', $html);
        // تلميحات التحميل المسبق (الخطوط والأنماط مضمّنة في المعاينة): كانت تطلب رابط البقاء وتُرفض في الإطار المعزول
        $html = (string) preg_replace('/<link\b[^>]*\brel\s*=\s*["\']?\s*(?:preload|prefetch|modulepreload|preconnect|dns-prefetch)\b[^>]*>/i', '', $html);
        $guard = '<base' . ($stay !== '' ? ' href="' . self::h($stay) . '"' : '') . " target=\"_self\">\n"
            . '<meta http-equiv="Content-Security-Policy" content="default-src data: blob: https: http: \'unsafe-inline\' \'unsafe-eval\'; connect-src \'none\'; form-action \'none\'; frame-src \'none\'; object-src \'none\'">' . "\n"
            . "<script>(function(){window.open=function(){return null;};window.alert=function(){};window.confirm=function(){return false;};window.prompt=function(){return null;};"
            . "document.addEventListener('click',function(e){var a=e.target&&e.target.closest?e.target.closest('a[href],area[href]'):null;if(a){e.preventDefault();}},true);})();</script>\n";
        if (preg_match('/^\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*)*<!doctype[^>]*>/is', $html, $m)) {
            return $m[0] . "\n" . $guard . substr($html, strlen($m[0]));
        }
        return $guard . $html;
    }

    /**
     * المكتبة كما في الصفحة مع واجهة وهمية بدل النظام: ترد ببيانات الشبكة (الباقات والإعلانات والوقت والرصيد)
     * ورسالة «الكرت غير موجود» للدخول، فلا يتصل إطار المعاينة المعزول بالنظام ولا يُحسب ظهور للإعلانات.
     */
    public static function previewShim(array $data): string
    {
        $mock = [
            'info' => $data['info'] ?? ['ok' => false], 'ads' => $data['ads'] ?? ['ok' => true, 'ads' => []],
            'status' => $data['status'] ?? ['ok' => false], 'msg' => CardRules::message('not_found'),
        ];
        return "<script>\n(function(){var D=" . self::js($mock) . ";\n"
            . "function X(){this.readyState=0;this.status=0;this.responseText='';}\n"
            . "X.prototype.open=function(m,u){this.u=String(u);};X.prototype.setRequestHeader=function(){};X.prototype.abort=function(){};\n"
            . "X.prototype.send=function(){var s=this,u=s.u,r={ok:false};\n"
            . "if(u.indexOf('/api/hotspot/info')>-1){r=D.info;}else if(/\\/api\\/hotspot\\/ads\\/\\d+\\/click/.test(u)){r={ok:true};}else if(u.indexOf('/api/hotspot/ads')>-1){r=D.ads;}"
            . "else if(u.indexOf('/api/hotspot/status')>-1){r=D.status;}else if(u.indexOf('/api/hotspot/login')>-1){r={ok:false,error:'not_found',message:D.msg};}\n"
            . "setTimeout(function(){s.readyState=4;s.status=200;s.responseText=JSON.stringify(r);if(s.onreadystatechange){s.onreadystatechange();}},u.indexOf('/login')>-1?650:120);};\n"
            . "window.XMLHttpRequest=X;window.SN_CONFIG={panel:'https://preview.invalid',key:'00000000000000000000000000000000',timeout:8,fallback:false,codeCase:'none',router:''};})();\n"
            . "</script>\n<script>\n" . str_replace('</', '<\\/', HotspotSdk::served()) . "</script>\n";
    }

    /** رابط صورة مرفوعة من نطاق النظام (المسموح في Walled Garden) */
    public static function uploadUrl(string $rel): ?string
    {
        if ($rel === '' || !str_starts_with($rel, 'uploads/') || str_contains($rel, '..') || !is_file(PUBLIC_PATH . '/' . $rel)) {
            return null;
        }
        return HotspotAds::imageUrl($rel);
    }

    /** ملفات «صفحة جاهزة» المحفوظة */
    public static function savedReadyFiles(): array
    {
        $s = self::readySettings();
        return self::readyFiles($s, self::logoFile($s['logo']), self::uploadUrl($s['bg']), self::payIconFile($s['pay_icon']));
    }

    /** الحجم: login.html بلا الشعار، والمجلد كله مع المكتبة وملف الإعداد */
    public static function sizes(array $files): array
    {
        $folder = 0;
        foreach ($files as $content) {
            $folder += strlen($content);
        }
        // المكتبة كما تُنشر على الجهاز (بلا أسطر التعليقات)
        $folder += is_file(HotspotSdk::sdkPath()) ? strlen(HotspotSdk::served()) : 0;
        $folder += 400; // sn-config.js
        return ['login' => strlen($files['login.html'] ?? ''), 'folder' => $folder];
    }

    /** المتغيرات للمكتبة (صيغ -esc للنصوص الحرة؛ CHAP كما يكتبه الجهاز داخل نص JavaScript) */
    public static function mtScript(array $fields): string
    {
        $map = [
            'linkLogin' => "'$(link-login-only)'", 'linkOrig' => "snD('$(link-orig-esc)')", 'chapId' => "'$(chap-id)'",
            'chapChallenge' => "'$(chap-challenge)'", 'mac' => "'$(mac)'", 'ip' => "'$(ip)'", 'error' => "snD('$(error-esc)')",
            'username' => "snD('$(username-esc)')",
        ];
        $parts = [];
        foreach ($fields as $f) {
            $parts[] = $f . ':' . $map[$f];
        }
        // بلا 'use strict': سلاسل CHAP فيها \371 (ترميز ثماني) يرفضه الوضع الصارم
        return "<script>\nfunction snD(s){try{return decodeURIComponent(String(s).replace(/\\+/g,' '))}catch(e){return s}}\nwindow.SN_MT={" . implode(',', $parts) . "};\n</script>\n";
    }


    /** ترجمة رسائل جهاز MikroTik الإنجليزية الشائعة (errors.txt الافتراضي) */
    public static function translateJs(): string
    {
        $pairs = [];
        foreach (self::ERRORS as $pattern => $ar) {
            $pairs[] = '[/' . $pattern . "/i,'" . $ar . "']";
        }
        return 'var SN_TR=[' . implode(',', $pairs) . "];\n"
            . "function snTr(s){for(var i=0;i<SN_TR.length;i++){if(SN_TR[i][0].test(s)){return SN_TR[i][1];}}return s;}\n";
    }

    /**
     * رسالة جهاز MikroTik ($(error)) كما تظهر في صفحة الزبون تُستبدل بترجمتها حيث وُجدت في نص الصفحة
     * (لا تمس السكربتات ولا الأنماط ولا الحقول). تحتاج SN_MT.error وsnTr.
     */
    private static function fixErrorJs(): string
    {
        return "(function(){var raw=window.SN_MT&&SN_MT.error;if(!raw){return;}var tr=snTr(raw);if(tr===raw){return;}\n"
            . "function walk(n){for(var c=n.firstChild;c;c=c.nextSibling){if(c.nodeType===3){if(c.nodeValue.indexOf(raw)>-1){c.nodeValue=c.nodeValue.split(raw).join(tr);}}"
            . "else if(c.nodeType===1&&!/^(SCRIPT|STYLE|TEXTAREA|NOSCRIPT|TEMPLATE)$/.test(c.nodeName)){walk(c);}}}\n"
            . "if(document.body){walk(document.body);}})();\n";
    }

    /** rlogin.html وredirect.html كما في صفحات RouterOS الافتراضية (توجيه 302 إلى $(link-redirect)) */
    private static function redirectPage(string $status): string
    {
        return '$(if http-status == 302)' . $status . "$(endif)\n"
            . "$(if http-header == \"Location\")$(link-redirect)$(endif)\n"
            . "<html>\n<head>\n<title>...</title>\n<meta http-equiv=\"refresh\" content=\"0; url=$(link-redirect)\">\n"
            . "<meta http-equiv=\"pragma\" content=\"no-cache\">\n<meta http-equiv=\"expires\" content=\"-1\">\n</head>\n<body>\n</body>\n</html>\n";
    }

    // ---------------------------------------------------------------------
    // أنماط القوالب (بلا متغيرات CSS ولا gap ولا inset: متصفحات أندرويد القديمة)
    // ---------------------------------------------------------------------

    // ---------------------------------------------------------------------
    // معاينة متغيرات MikroTik (قيم تجريبية في اللوحة وشاشة التحديد)
    // ---------------------------------------------------------------------

    public static function sampleVars(array $over = []): array
    {
        return $over + [
            'link-login-only' => 'http://10.5.50.1/login', 'link-login' => 'http://10.5.50.1/login?dst=http%3A%2F%2Fexample.com%2F',
            'link-orig' => 'http://example.com/', 'link-logout' => 'http://10.5.50.1/logout', 'link-status' => 'http://10.5.50.1/status',
            'link-redirect' => 'http://example.com/', 'chap-id' => '', 'chap-challenge' => '', 'mac' => '02:AA:BB:CC:DD:01', 'ip' => '10.5.50.77',
            'username' => 'd0012345', 'error' => '', 'identity' => 'MikroTik', 'session-time-left' => '1h30m', 'session-time-left-secs' => '5400',
            'uptime' => '21m4s', 'uptime-secs' => '1264', 'bytes-in' => '3145728', 'bytes-out' => '52428800', 'bytes-in-nice' => '3 MiB',
            'bytes-out-nice' => '50 MiB', 'remain-bytes-total' => '', 'refresh-timeout' => '', 'refresh-timeout-secs' => '0', 'popup' => 'true',
            'trial' => 'no', 'logged-in' => 'yes', 'http-status' => '', 'http-header' => '',
        ];
    }

    /**
     * ما يفعله جهاز MikroTik بالصفحة قبل إرسالها: $(var) و$(var-esc) والشروط $(if)/$(elif)/$(else)/$(endif).
     * للمعاينة فقط (القيم نصوص تجريبية؛ النتيجة تُعرض في إطار معزول).
     */
    public static function servlet(string $html, array $vars): string
    {
        $val = static function (string $name) use ($vars): string {
            if (str_ends_with($name, '-esc')) {
                return str_replace('%20', '+', rawurlencode((string) ($vars[substr($name, 0, -4)] ?? '')));
            }
            return (string) ($vars[$name] ?? '');
        };
        $test = static function (string $expr) use ($val): bool {
            if (!preg_match('/^\s*([\w-]+)\s*(?:(==|!=)\s*["\']?([^"\']*?)["\']?\s*)?$/', $expr, $m)) {
                return false;
            }
            if (($m[2] ?? '') === '') {
                return $val($m[1]) !== '';
            }
            return $m[2] === '==' ? $val($m[1]) === $m[3] : $val($m[1]) !== $m[3];
        };
        $out = '';
        $stack = [];
        $live = static function () use (&$stack): bool {
            foreach ($stack as $s) {
                if (!$s['on']) {
                    return false;
                }
            }
            return true;
        };
        $last = 0;
        preg_match_all('/\$\((if|elif|else|endif)(?:\s+([^)]*))?\)|\$\(([\w-]+)\)/', $html, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($all as $m) {
            $pos = $m[0][1];
            if ($live()) {
                $out .= substr($html, $last, $pos - $last);
            }
            $last = $pos + strlen($m[0][0]);
            $kw = $m[1][0] ?? '';
            if ($kw === 'if') {
                $on = $live() && $test($m[2][0] ?? '');
                $stack[] = ['on' => $on, 'done' => $on];
            } elseif ($kw === 'elif' && $stack) {
                $s = &$stack[count($stack) - 1];
                $s['on'] = !$s['done'] && $test($m[2][0] ?? '');
                $s['done'] = $s['done'] || $s['on'];
                unset($s);
            } elseif ($kw === 'else' && $stack) {
                $s = &$stack[count($stack) - 1];
                $s['on'] = !$s['done'];
                $s['done'] = true;
                unset($s);
            } elseif ($kw === 'endif') {
                array_pop($stack);
            } elseif ($kw === '' && $live()) {
                $out .= $val($m[3][0]);
            }
        }
        return $out . substr($html, $last);
    }

    // ---------------------------------------------------------------------
    // «اربط صفحتي»
    // ---------------------------------------------------------------------

    /**
     * فحص الصفحة المرفوعة: HTML فقط، UTF-8، بلا BOM، بحد أقصى 300KB.
     * @return array{ok:bool, html?:string, error?:string}
     */
    public static function acceptUpload(string $name, string $bytes): array
    {
        if (strlen($bytes) === 0) {
            return ['ok' => false, 'error' => 'الملف فارغ.'];
        }
        if (strlen($bytes) > self::UPLOAD_MAX) {
            return ['ok' => false, 'error' => 'حجم الصفحة أكبر من 300KB.'];
        }
        if (!preg_match('/\.html?$/i', $name)) {
            return ['ok' => false, 'error' => 'الملف يجب أن يكون صفحة HTML (login.html).'];
        }
        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }
        $converted = false;
        if (!mb_check_encoding($bytes, 'UTF-8')) {
            $utf8 = self::fromArabicCharset($bytes);
            if ($utf8 === null) {
                return ['ok' => false, 'error' => 'ترميز الصفحة ليس UTF-8.'];
            }
            [$bytes, $converted] = [$utf8, true];
        }
        if (str_contains($bytes, "\0") || !preg_match('/<(html|body|form|input|head)\b/i', $bytes)) {
            return ['ok' => false, 'error' => 'الملف لا يبدو صفحة HTML.'];
        }
        // صفحة رُبطت سابقاً: الأصل هو ما بلا الكتلة
        return ['ok' => true, 'html' => self::strip($bytes), 'converted' => $converted];
    }

    /**
     * صفحة بترميز عربي قديم معلن في رأسها (windows-1256 أو ISO-8859-6): تُحوَّل إلى UTF-8 ويُصحَّح الترميز المعلن.
     * بلا إعلان لا تخمين: null.
     */
    public static function fromArabicCharset(string $bytes): ?string
    {
        $re = '/(<meta\b[^>]*?charset\s*=\s*["\']?\s*)(windows-1256|cp-?1256|iso-8859-6|arabic)\b/i';
        if (!preg_match($re, $bytes, $m) || !function_exists('iconv')) {
            return null;
        }
        $from = stripos($m[2], '8859') !== false || strtolower($m[2]) === 'arabic' ? 'ISO-8859-6' : 'WINDOWS-1256';
        $utf8 = @iconv($from, 'UTF-8', $bytes);
        if ($utf8 === false || !mb_check_encoding($utf8, 'UTF-8')) {
            return null;
        }
        return (string) preg_replace($re, '${1}utf-8', $utf8);
    }

    /** الصفحة بلا كتلة الربط (الأصل بايتاً ببايت) */
    public static function strip(string $html): string
    {
        $b = strpos($html, self::BEGIN);
        if ($b === false) {
            return $html;
        }
        $e = strpos($html, self::END, $b);
        if ($e === false) {
            return $html;
        }
        $e += strlen(self::END);
        if (substr($html, $e, 1) === "\n") {
            $e++;
        }
        return substr($html, 0, $b) . substr($html, $e);
    }

    /** إدراج كتلة الربط قبل </body> (أو في آخر الصفحة)؛ إعادة الحقن تستبدل الكتلة ولا تكررها */
    public static function inject(string $html, string $block): string
    {
        $html = self::strip($html);
        $block = self::BEGIN . "\n" . $block . self::END . "\n";
        $pos = strripos($html, '</body>');
        if ($pos === false) {
            $pos = strripos($html, '</html>');
        }
        if ($pos === false) {
            return $html . $block;
        }
        return substr($html, 0, $pos) . $block . substr($html, $pos);
    }

    /**
     * كتلة الربط: المتغيرات، ملف الإعداد، المكتبة باسم الشبكة، ومكان الإعلانات، ثم SNHotspot.auto بالمحدِّدات المحفوظة.
     * $sel: form, code, password, submit, error, adsAfter (محدِّدات CSS من شاشة التحديد أو فارغة للتعرّف التلقائي)
     */
    public static function block(array $sel, bool $ads, bool $hasAds): string
    {
        $opts = [];
        foreach (['form', 'code', 'password', 'submit', 'error', 'adsAfter'] as $k) {
            $v = trim((string) ($sel[$k] ?? ''));
            if ($v !== '' && self::validSelector($v)) {
                $opts[$k] = $v;
            }
        }
        return ($ads && !$hasAds ? "<div id=\"sn-ads\" data-sn-move></div>\n" : '')
            . self::mtScript(['linkLogin', 'linkOrig', 'chapId', 'chapChallenge', 'mac', 'ip', 'error'])
            . "<script src=\"sn-config.js\"></script>\n<script src=\"" . self::h(HotspotSdk::sdkName()) . "\"></script>\n"
            . '<script>if(window.SNHotspot&&SNHotspot.auto){SNHotspot.auto(' . ($opts ? self::js($opts) : '') . ");}</script>\n"
            . "<script>\n" . self::translateJs() . self::fixErrorJs() . "</script>\n";
    }

    /**
     * كتلة صفحات الحالة (status.html وalogin.html وlogout.html): الوقت والرصيد المتبقي والباقة من النظام (SNHotspot.statusBox)،
     * ومكان الإعلانات في صفحة الحالة إن لم يكن فيها.
     */
    public static function statusBlock(bool $ads, bool $hasAds): string
    {
        return ($ads && !$hasAds ? "<div id=\"sn-ads\" data-sn-move></div>\n" : '')
            . self::mtScript(['username', 'mac'])
            . "<script src=\"sn-config.js\"></script>\n<script src=\"" . self::h(HotspotSdk::sdkName()) . "\"></script>\n"
            . "<script>if(window.SNHotspot&&SNHotspot.statusBox){SNHotspot.statusBox();}</script>\n";
    }

    /** كتلة error.html: رسالة جهاز MikroTik بالعربية في مكانها من الصفحة (بلا المكتبة) */
    public static function errorBlock(): string
    {
        return self::mtScript(['error']) . "<script>\n" . self::translateJs() . self::fixErrorJs() . "</script>\n";
    }

    /** محدِّد CSS مقبول للحفظ (قصير، بلا رموز تكسر النص أو الصفحة) */
    public static function validSelector(string $s): bool
    {
        return strlen($s) <= 300 && !self::hasServletSyntax($s) && preg_match('/^[\w\s#.\-\[\]="\'>:()+~*,^|]+$/u', $s) === 1 && !preg_match('/<|\\\\|\/\*|`/', $s);
    }

    /**
     * التعرّف على نموذج الدخول في صفحة MikroTik (قياسية أو معدّلة):
     *   النموذج الذي action فيه $(link-login-only) أو $(link-login) أو name="login" أو فيه حقل username ظاهر.
     * @return array{form:bool, code:bool, password:bool, submit:bool, linked:bool, ads:bool, selectors:array}
     */
    public static function detect(string $html): array
    {
        $out = ['form' => false, 'code' => false, 'password' => false, 'submit' => false, 'linked' => false, 'ads' => false, 'selectors' => []];
        $body = self::strip($html);
        $out['linked'] = (bool) preg_match('/SNHotspot\s*\.\s*login\s*\(/', $body);
        $out['ads'] = (bool) preg_match('/\bid\s*=\s*["\']?sn-ads\b/i', $body);
        $doc = self::dom($body);
        if (!$doc) {
            return $out;
        }
        $xp = new \DOMXPath($doc);
        $best = null;
        $bestScore = 0;
        foreach ($xp->query('//form') as $f) {
            /** @var \DOMElement $f */
            $typing = self::typingInputs($xp, $f);
            if (!$typing) {
                continue;
            }
            $score = 1;
            $action = strtolower($f->getAttribute('action'));
            if (str_contains($action, '$(link-login-only)') || str_contains($action, '$(link-login)')) {
                $score += 3;
            }
            if (strtolower($f->getAttribute('name')) === 'login') {
                $score += 2;
            }
            foreach ($typing as $in) {
                if (strtolower($in->getAttribute('name')) === 'username') {
                    $score += 3;
                    break;
                }
            }
            if ($score > $bestScore) {
                $best = $f;
                $bestScore = $score;
            }
        }
        $scope = $best ?? $doc->documentElement;
        $typing = $scope ? self::typingInputs($xp, $scope) : [];
        $code = null;
        $pass = null;
        foreach ($typing as $in) {
            $type = strtolower($in->getAttribute('type') ?: 'text');
            if ($type === 'password') {
                $pass ??= $in;
            } elseif (strtolower($in->getAttribute('name')) === 'username') {
                $code = $in;
            }
        }
        if (!$code) {
            foreach ($typing as $in) {
                if (strtolower($in->getAttribute('type') ?: 'text') !== 'password') {
                    $code = $in;
                    break;
                }
            }
        }
        $out['form'] = $best !== null;
        $out['code'] = $code !== null && $best !== null;
        $out['password'] = $pass !== null;
        if ($best) {
            $submit = $xp->query('.//button[@type="submit" or not(@type)] | .//input[@type="submit" or @type="image"]', $best)->item(0);
            $out['submit'] = $submit !== null;
        }
        return $out;
    }

    /** @return \DOMElement[] الحقول التي يكتب فيها الزبون */
    private static function typingInputs(\DOMXPath $xp, \DOMNode $root): array
    {
        $out = [];
        foreach ($xp->query('.//input | .//textarea', $root) as $in) {
            /** @var \DOMElement $in */
            $type = strtolower($in->getAttribute('type') ?: 'text');
            if ($in->nodeName === 'textarea' || in_array($type, ['text', 'tel', 'number', 'email', 'search', 'password'], true)) {
                $out[] = $in;
            }
        }
        return $out;
    }

    private static function dom(string $html): ?\DOMDocument
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $ok ? $doc : null;
    }

    /** الصفحة المربوطة كما تُنشر (من الأصل المحفوظ والمحدِّدات والإعدادات) */
    public static function linkedPage(?array $row = null): ?string
    {
        $row ??= self::row('custom');
        if (!$row || (string) $row['original'] === '') {
            return null;
        }
        $sel = (array) json_decode((string) ($row['selectors'] ?? ''), true);
        $settings = (array) json_decode((string) ($row['settings'] ?? ''), true);
        $original = (string) $row['original'];
        return self::inject($original, self::block($sel, (bool) ($settings['show_ads'] ?? true), self::detect($original)['ads']));
    }
}
