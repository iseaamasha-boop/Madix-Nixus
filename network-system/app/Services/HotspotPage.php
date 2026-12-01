<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\DB;
use App\Core\Settings;

/**
 * صفحة الهوتسبوت على أجهزة MikroTik:
 *   «صفحة جاهزة»: صفحات login/status/logout/error… من قوالب النظام بإعدادات كل شبكة.
 *   «اربط صفحتي»: صفحة الزبون كما هي مع كتلة ربط واحدة بين <!-- madix:begin --> و<!-- madix:end --> قبل </body>.
 *
 * كل نص من صاحب الشبكة يُهرَّب لـ HTML ولـ JavaScript، ولا يصل «$» منه إلى الملفات أبداً (&#36; أو \u0024)،
 * لأن جهاز MikroTik يقرأ «$(» متغيراً ولا توجد في توثيقه طريقة لكتابته حرفياً.
 */
final class HotspotPage
{
    public const TEMPLATES = [
        'simple'  => 'بسيط',
        'photo'   => 'صورة خلفية',
        'glass'   => 'زجاجي',
        'dark'    => 'داكن',
        'elegant' => 'أنيق',
    ];

    public const COLORS = ['#2453d6', '#0e7490', '#0f766e', '#7c3aed', '#be123c', '#c2410c', '#b45309', '#1e293b'];

    /** الحدود: login.html بلا الشعار، والمجلد كله، والشعار بعد التصغير، وصفحة الزبون المرفوعة */
    public const LOGIN_BUDGET = 30 * 1024;
    public const FOLDER_BUDGET = 120 * 1024;
    public const LOGO_MAX = 24 * 1024;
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
        'uptime', 'uptime-secs', 'bytes-in', 'bytes-out', 'bytes-in-nice', 'bytes-out-nice', 'remain-bytes-total', 'refresh-timeout', 'refresh-timeout-secs', 'link-redirect'];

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
        return [
            'template'    => isset(self::TEMPLATES[$row['template'] ?? '']) ? (string) $row['template'] : 'simple',
            'name'        => trim((string) ($s['name'] ?? '')) !== '' ? (string) $s['name'] : Settings::networkName(),
            'color'       => self::color((string) ($s['color'] ?? self::COLORS[0])),
            'whatsapp'    => (string) ($s['whatsapp'] ?? self::whatsappDigits((string) Settings::get('general.whatsapp', ''))),
            'show_prices' => (bool) ($s['show_prices'] ?? true),
            'show_ads'    => (bool) ($s['show_ads'] ?? true),
            'logo'        => (string) ($s['logo'] ?? ''),
            'bg'          => (string) ($s['bg'] ?? ''),
        ];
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
        $rgbStr = $rgb[0] . ',' . $rgb[1] . ',' . $rgb[2];
        return [
            '{C}'   => $hex,
            '{CD}'  => $mix($rgb, [0, 0, 0], 0.24),
            '{CL}'  => $mix($rgb, [255, 255, 255], 0.93),
            '{CL2}' => $mix($rgb, [255, 255, 255], 0.82),
            '{CT}'  => $onWhite >= $onDark ? '#ffffff' : '#111827',
            '{C2}'  => $c2,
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
     * ملفات المجلد: [اسم الملف => المحتوى] للصفحات، والشعار إن وُجد.
     * $logo: [اسم الملف, البايتات] أو null
     */
    public static function readyFiles(array $s, ?array $logo = null, ?string $bgUrl = null): array
    {
        $t = isset(self::TEMPLATES[$s['template'] ?? '']) ? $s['template'] : 'simple';
        $p = self::palette((string) $s['color']);
        $css = strtr(self::baseCss() . self::templateCss($t, $bgUrl), $p);
        $name = trim((string) $s['name']) !== '' ? (string) $s['name'] : Settings::networkName();
        $ctx = [
            'name' => $name, 'template' => $t, 'css' => self::minCss($css), 'theme' => $p['{CD}'],
            'logo' => $logo ? $logo[0] : null, 'whatsapp' => self::whatsappDigits((string) ($s['whatsapp'] ?? '')),
            'prices' => !empty($s['show_prices']), 'ads' => !empty($s['show_ads']), 'sdk' => HotspotSdk::sdkName(),
        ];
        $files = [
            'login.html'    => self::loginPage($ctx),
            'alogin.html'   => self::aloginPage($ctx),
            'status.html'   => self::statusPage($ctx),
            'logout.html'   => self::logoutPage($ctx),
            'error.html'    => self::errorPage($ctx),
            'rlogin.html'   => self::redirectPage('Hotspot login required'),
            'redirect.html' => self::redirectPage('Hotspot redirect'),
        ];
        if ($logo) {
            $files[$logo[0]] = $logo[1];
        }
        return $files;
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
        if ($logo) {
            $uri = 'data:image/' . (str_ends_with($logo[0], '.png') ? 'png' : 'jpeg') . ';base64,' . base64_encode($logo[1]);
            $html = str_replace('src="' . self::h($logo[0]) . '"', 'src="' . $uri . '"', $html);
        }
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
        return self::readyFiles($s, self::logoFile($s['logo']), $s['template'] === 'photo' ? self::uploadUrl($s['bg']) : null);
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

    private static function minCss(string $css): string
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $css = (string) preg_replace('/\s+/', ' ', $css);
        $css = (string) preg_replace('/\s*([{};:,>])\s*/', '$1', $css);
        return trim(str_replace(';}', '}', $css));
    }

    /** بداية كل صفحة */
    private static function head(array $c, string $title, string $extra = ''): string
    {
        return "<!DOCTYPE html>\n<html lang=\"ar\" dir=\"rtl\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">\n"
            . "<meta http-equiv=\"pragma\" content=\"no-cache\">\n<meta http-equiv=\"expires\" content=\"-1\">\n"
            . '<meta name="theme-color" content="' . self::h($c['theme']) . "\">\n" . $extra
            . '<title>' . self::h($title) . "</title>\n<style>" . $c['css'] . "</style>\n</head>\n"
            . '<body class="t-' . $c['template'] . "\">\n"
            . "<div class=\"bg\" aria-hidden=\"true\"><i class=\"b1\"></i><i class=\"b2\"></i><i class=\"b3\"></i></div>\n<main class=\"wrap\">\n";
    }

    private static function brand(array $c, string $sub = ''): string
    {
        $mark = $c['logo']
            ? '<img class="logo" src="' . self::h($c['logo']) . '" alt="" width="80" height="80">'
            : '<span class="mark" aria-hidden="true">' . self::h(mb_substr(trim(preg_replace('/^(شبكة|شبكه)\s+/u', '', $c['name']) ?? $c['name']), 0, 1)) . '</span>';
        return '<header class="brand">' . $mark . '<h1>' . self::h($c['name']) . '</h1>' . ($sub !== '' ? '<p class="sub">' . $sub . '</p>' : '') . "</header>\n";
    }

    private static function whatsapp(array $c): string
    {
        if ($c['whatsapp'] === '') {
            return '';
        }
        return '<a class="wa" href="https://wa.me/' . $c['whatsapp'] . '"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1-.2-.1-1-.4-2-1.2-.7-.7-1.2-1.5-1.4-1.7-.1-.2 0-.4.1-.5l.4-.4.2-.4v-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.4.1-.6.3-.2.2-.8.8-.8 1.9s.8 2.2.9 2.4c.1.1 1.6 2.5 4 3.5 2 .8 2.4.6 2.8.6.4 0 1.5-.6 1.7-1.2.2-.6.2-1.1.1-1.2-.1-.1-.2-.1-.4-.2z"/></svg><span>واتساب</span></a>' . "\n";
    }

    /** المتغيرات للمكتبة (صيغ -esc للنصوص الحرة؛ CHAP كما يكتبه الجهاز داخل نص JavaScript) */
    private static function mtScript(array $fields): string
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

    private static function sdkTags(array $c): string
    {
        return "<script src=\"sn-config.js\"></script>\n<script src=\"" . self::h($c['sdk']) . "\"></script>\n";
    }

    /** ترجمة رسائل جهاز MikroTik الإنجليزية الشائعة (errors.txt الافتراضي) */
    private static function translateJs(): string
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

    private static function loginPage(array $c): string
    {
        $html = self::head($c, $c['name']) . '<section class="card">' . "\n" . self::brand($c)
            . "<form name=\"login\" id=\"sn-form\" action=\"$(link-login-only)\" method=\"post\" autocomplete=\"off\" novalidate>\n"
            . "<input type=\"hidden\" name=\"dst\" value=\"$(link-orig)\"><input type=\"hidden\" name=\"popup\" value=\"true\">\n"
            . "<label class=\"field\"><span class=\"lbl\">رقم الكرت</span>"
            . "<input class=\"in\" id=\"sn-code\" name=\"username\" type=\"text\" dir=\"ltr\" autocomplete=\"off\" autocorrect=\"off\" autocapitalize=\"off\" spellcheck=\"false\" placeholder=\"••••••\"></label>\n"
            . "<label class=\"field\" id=\"sn-pass-row\"><span class=\"lbl\">كلمة المرور</span>"
            . "<input class=\"in\" id=\"sn-pass\" name=\"password\" type=\"password\" dir=\"ltr\" autocomplete=\"off\" placeholder=\"••••\"></label>\n"
            . "<div class=\"err\" id=\"sn-error\" role=\"alert\" hidden></div>\n"
            . "<button class=\"go\" id=\"sn-go\" type=\"submit\"><span>دخول</span><i class=\"spin\" aria-hidden=\"true\"></i></button>\n"
            . "</form>\n" . self::whatsapp($c) . "</section>\n"
            . ($c['prices'] ? "<section class=\"prices\" id=\"sn-prices\" hidden><h2>الباقات</h2><div id=\"sn-plist\"></div></section>\n" : '')
            . ($c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '')
            . "<footer class=\"foot\">$(ip) · $(mac)</footer>\n</main>\n"
            . self::mtScript(['linkLogin', 'linkOrig', 'chapId', 'chapChallenge', 'mac', 'ip', 'error']) . self::sdkTags($c)
            . "<script>\n" . self::translateJs()
            . "(function(){\n"
            . "var d=document,err=d.getElementById('sn-error');\n"
            . "if(window.SN_MT&&SN_MT.error){err.textContent=snTr(SN_MT.error);err.removeAttribute('hidden');}\n"
            . "if(!window.SNHotspot||!SNHotspot.auto){return;}\n"
            . "SNHotspot.auto({form:'#sn-form',code:'#sn-code',password:'#sn-pass',submit:'#sn-go',error:'#sn-error'});\n"
            . ($c['prices'] ? self::pricesJs() : '')
            . "})();\n</script>\n</body>\n</html>\n";
        return $html;
    }

    private static function pricesJs(): string
    {
        return "SNHotspot.info(function(r){\n"
            . "if(!r||!r.ok||!r.categories||!r.categories.length){return;}\n"
            . "var list=d.getElementById('sn-plist');\n"
            . "for(var i=0;i<r.categories.length&&i<12;i++){\n"
            . "var c=r.categories[i],el=d.createElement('div'),top=d.createElement('div'),n=d.createElement('b'),p=d.createElement('span'),m=d.createElement('div'),bits=[];\n"
            . "el.className='pc';top.className='pt';p.className='pp';m.className='pm';\n"
            . "if(c.color&&/^#[0-9a-f]{6}$/i.test(c.color)){el.style.borderRightColor=c.color;}\n"
            . "n.appendChild(d.createTextNode(c.name));p.appendChild(d.createTextNode(c.price_text||''));\n"
            . "var U='غير محدود';if(c.time&&c.time!==U){bits.push(c.time);}if(c.data&&c.data!==U){bits.push(c.data);}if(!bits.length){bits.push(U);}if(c.validity&&c.validity!==U){bits.push('الصلاحية '+c.validity);}\n"
            . "m.appendChild(d.createTextNode(bits.join(' · ')));\n"
            . "top.appendChild(n);top.appendChild(p);el.appendChild(top);if(bits.length){el.appendChild(m);}list.appendChild(el);\n"
            . "}\n"
            . "d.getElementById('sn-prices').removeAttribute('hidden');\n"
            . "});\n";
    }

    private static function aloginPage(array $c): string
    {
        return self::head($c, $c['name'], "<meta http-equiv=\"refresh\" content=\"5; url=$(link-redirect)\">\n")
            . '<section class="card done">' . "\n" . self::brand($c)
            . "<div class=\"ok\" aria-hidden=\"true\"><svg viewBox=\"0 0 52 52\" width=\"64\" height=\"64\"><circle cx=\"26\" cy=\"26\" r=\"24\"/><path d=\"M15 27l7 7 15-15\"/></svg></div>\n"
            . "<h2 class=\"title\">تم الاتصال</h2>\n"
            . "<div class=\"stats\" id=\"sn-stats\" hidden><div class=\"st\"><span>الوقت المتبقي</span><b id=\"sn-time\">—</b></div><div class=\"st\"><span>الرصيد المتبقي</span><b id=\"sn-data\">—</b></div></div>\n"
            . "<div class=\"bar\" aria-hidden=\"true\"><i></i></div>\n"
            . "<a class=\"go\" href=\"$(link-redirect)\">متابعة التصفح</a>\n"
            . "<a class=\"alt\" href=\"$(link-status)\">حالة الاتصال</a>\n"
            . "</section>\n</main>\n"
            . self::mtScript(['username', 'mac']) . self::sdkTags($c) . self::statusJs() . "</body>\n</html>\n";
    }

    /** الوقت والرصيد المتبقي من النظام (SNHotspot.status) */
    private static function statusJs(): string
    {
        return "<script>\n(function(){\n"
            . "if(!window.SNHotspot||!SNHotspot.status){return;}\n"
            . "var d=document;\n"
            . "SNHotspot.status({onResult:function(r){\n"
            . "if(!r||!r.ok||!r.info){return;}\n"
            . "var i=r.info,t=d.getElementById('sn-time'),b=d.getElementById('sn-data'),box=d.getElementById('sn-stats'),pl=d.getElementById('sn-plan');\n"
            . "if(i.remaining_time!=null&&t){t.textContent=SNHotspot.formatDuration(i.remaining_time);}\n"
            . "if(i.remaining_data!=null&&b){b.textContent=SNHotspot.formatBytes(i.remaining_data);}\n"
            . "if(pl&&(i.category||i.plan)){pl.textContent=i.category||i.plan;pl.parentNode.removeAttribute('hidden');}\n"
            . "if(box){box.removeAttribute('hidden');}\n"
            . "}});\n})();\n</script>\n";
    }

    private static function statusPage(array $c): string
    {
        $head = "$(if refresh-timeout)<meta http-equiv=\"refresh\" content=\"$(refresh-timeout-secs)\">$(endif)\n";
        return self::head($c, $c['name'], $head) . '<section class="card">' . "\n" . self::brand($c)
            . "<div class=\"badge\"><i></i>متصل</div>\n"
            . "<div class=\"who\" dir=\"ltr\">$(username)</div>\n"
            . "<p class=\"plan\" hidden><span id=\"sn-plan\"></span></p>\n"
            . "<div class=\"stats\" id=\"sn-stats\">\n"
            . "<div class=\"st\"><span>الوقت المتبقي</span><b id=\"sn-time\" dir=\"ltr\">$(if session-time-left)$(session-time-left)$(else)—$(endif)</b></div>\n"
            . "<div class=\"st\"><span>الرصيد المتبقي</span><b id=\"sn-data\" dir=\"ltr\">—</b></div>\n"
            . "<div class=\"st\"><span>مدة الجلسة</span><b dir=\"ltr\" data-secs=\"$(uptime-secs)\">$(uptime)</b></div>\n"
            . "<div class=\"st\"><span>التحميل</span><b dir=\"ltr\" data-bytes=\"$(bytes-out)\">$(bytes-out-nice)</b></div>\n"
            . "</div>\n"
            . "<a class=\"go\" href=\"$(link-logout)?erase-cookie=on\">تسجيل الخروج</a>\n"
            . "</section>\n" . self::whatsapp($c) . ($c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '') . "</main>\n"
            . self::mtScript(['username', 'mac']) . self::sdkTags($c) . self::numbersJs() . self::statusJs() . "</body>\n</html>\n";
    }

    /** أرقام MikroTik (ثوانٍ وبايتات) بصيغة عربية مقروءة */
    private static function numbersJs(): string
    {
        return "<script>\n(function(){\n"
            . "if(!window.SNHotspot){return;}\n"
            . "var all=document.getElementsByTagName('b');\n"
            . "for(var i=0;i<all.length;i++){var s=all[i].getAttribute('data-secs'),y=all[i].getAttribute('data-bytes');\n"
            . "if(s&&/^\\d+$/.test(s)){all[i].textContent=SNHotspot.formatDuration(+s);all[i].removeAttribute('dir');}\n"
            . "if(y&&/^\\d+$/.test(y)){all[i].textContent=SNHotspot.formatBytes(+y);}}\n"
            . "})();\n</script>\n";
    }

    private static function logoutPage(array $c): string
    {
        return self::head($c, $c['name']) . '<section class="card">' . "\n" . self::brand($c)
            . "<div class=\"ok bye\" aria-hidden=\"true\"><svg viewBox=\"0 0 52 52\" width=\"64\" height=\"64\"><circle cx=\"26\" cy=\"26\" r=\"24\"/><path d=\"M21 18l-8 8 8 8M13 26h19\"/></svg></div>\n"
            . "<h2 class=\"title\">تم تسجيل الخروج</h2>\n"
            . "<div class=\"stats\">\n"
            . "<div class=\"st\"><span>مدة الجلسة</span><b dir=\"ltr\" data-secs=\"$(uptime-secs)\">$(uptime)</b></div>\n"
            . "<div class=\"st\"><span>التحميل</span><b dir=\"ltr\" data-bytes=\"$(bytes-out)\">$(bytes-out-nice)</b></div>\n"
            . "</div>\n"
            . "<a class=\"go\" href=\"$(link-login)\">دخول من جديد</a>\n"
            . "</section>\n</main>\n"
            . self::sdkTags($c) . self::numbersJs() . "</body>\n</html>\n";
    }

    private static function errorPage(array $c): string
    {
        return self::head($c, $c['name']) . '<section class="card">' . "\n" . self::brand($c)
            . "<div class=\"ok warn\" aria-hidden=\"true\"><svg viewBox=\"0 0 52 52\" width=\"64\" height=\"64\"><circle cx=\"26\" cy=\"26\" r=\"24\"/><path d=\"M26 15v14M26 36v1\"/></svg></div>\n"
            . "<h2 class=\"title\">تعذّر الاتصال</h2>\n"
            . "<p class=\"msg\" id=\"sn-msg\">$(error)</p>\n"
            . "<a class=\"go\" href=\"$(link-login-only)\">رجوع</a>\n"
            . "</section>\n" . self::whatsapp($c) . "</main>\n"
            . self::mtScript(['error']) . "<script>\n" . self::translateJs()
            . "(function(){var m=document.getElementById('sn-msg');if(window.SN_MT&&SN_MT.error){m.textContent=snTr(SN_MT.error);}})();\n</script>\n</body>\n</html>\n";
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

    private static function baseCss(): string
    {
        return <<<'CSS'
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html{-webkit-text-size-adjust:100%;text-size-adjust:100%}
body{margin:0;min-height:100vh;font:15px/1.6 -apple-system,"Segoe UI",Tahoma,"Noto Sans Arabic","Geeza Pro",Arial,sans-serif;direction:rtl;text-align:right;color:#1e2638;background:#f4f6fb}
main,section,header,footer{display:block}
[hidden]{display:none!important}
.bg{position:fixed;top:0;right:0;bottom:0;left:0;z-index:0;overflow:hidden;pointer-events:none}
.bg i{position:absolute;display:block;border-radius:50%}
.wrap{position:relative;z-index:1;max-width:420px;margin:0 auto;padding:34px 18px 26px}
.card{position:relative;background:#fff;border-radius:26px;padding:30px 22px 22px;box-shadow:0 26px 60px -26px {CA},0 2px 10px rgba(15,23,42,.05);-webkit-animation:snIn .55s cubic-bezier(.2,.8,.2,1) both;animation:snIn .55s cubic-bezier(.2,.8,.2,1) both}
.brand{text-align:center;margin:0 0 22px}
.logo{display:block;width:80px;height:80px;margin:0 auto 12px;border-radius:24px;background:#fff;box-shadow:0 12px 28px -12px {CA}}
.mark{display:block;width:76px;height:76px;margin:0 auto 12px;border-radius:24px;background:{C};background:-webkit-linear-gradient(top left,{C},{CD});background:linear-gradient(135deg,{C},{CD});color:{CT};font-size:34px;font-weight:800;line-height:76px;text-align:center;box-shadow:0 14px 30px -12px {CG}}
h1{margin:0;font-size:22px;line-height:1.35;font-weight:800;color:#121a2e}
h2{margin:0;font-weight:800}
.sub{margin:4px 0 0;font-size:13px;color:#6b7489}
.field{display:block;margin:0 0 12px}
.lbl{display:block;margin:0 0 7px;font-size:13px;font-weight:700;color:#4a5469}
.in{display:block;width:100%;height:56px;padding:0 16px;border:1.5px solid #e2e6ef;border-radius:16px;background:#f8fafc;font:inherit;font-size:21px;font-weight:800;letter-spacing:2px;text-align:center;color:#121a2e;-webkit-appearance:none;appearance:none;-webkit-transition:border-color .2s,box-shadow .2s,background-color .2s;transition:border-color .2s,box-shadow .2s,background-color .2s}
.in:focus{outline:0;border-color:{C};background:#fff;box-shadow:0 0 0 4px {CF}}
.in::-webkit-input-placeholder{color:#b8c0ce;letter-spacing:5px}
.in::placeholder{color:#b8c0ce;letter-spacing:5px}
#sn-pass{font-size:18px;letter-spacing:1px}
.go{position:relative;display:block;width:100%;height:56px;margin:16px 0 0;padding:0 48px;border:0;border-radius:16px;background:{C};background:-webkit-linear-gradient(top left,{C},{CD});background:linear-gradient(135deg,{C},{CD});color:{CT};font:inherit;font-size:17px;font-weight:800;line-height:56px;text-align:center;text-decoration:none;cursor:pointer;box-shadow:0 16px 30px -14px {CG};-webkit-transition:-webkit-transform .15s,opacity .2s;transition:transform .15s,opacity .2s}
.go:active{-webkit-transform:scale(.98);transform:scale(.98)}
.go:focus{outline:0;box-shadow:0 0 0 4px {CF},0 16px 30px -14px {CG}}
.go .spin{position:absolute;top:50%;left:18px;width:20px;height:20px;margin-top:-10px;border:2.5px solid currentColor;border-top-color:transparent;border-radius:50%;opacity:0;-webkit-transition:opacity .2s;transition:opacity .2s}
.go.sn-busy{opacity:.9;cursor:progress}
.go.sn-busy .spin{opacity:1;-webkit-animation:snSpin .7s linear infinite;animation:snSpin .7s linear infinite}
.err{margin:12px 0 0;padding:11px 14px;border-radius:14px;background:#fef3f2;border:1px solid #fecdca;color:#b42318;font-size:14px;font-weight:700;line-height:1.6;text-align:center;-webkit-animation:snShake .4s ease;animation:snShake .4s ease}
.alt{display:block;margin:14px auto 0;font-size:13.5px;font-weight:700;color:{C};text-align:center;text-decoration:none}
.wa{display:block;margin:14px 0 0;height:50px;line-height:50px;border-radius:15px;text-align:center;text-decoration:none;font-weight:800;color:#0b6b3a;background:#eafaf0;border:1px solid #c9eed8}
.wa svg{vertical-align:middle;margin-left:8px}
.prices{margin:18px 0 0;-webkit-animation:snIn .6s .1s cubic-bezier(.2,.8,.2,1) both;animation:snIn .6s .1s cubic-bezier(.2,.8,.2,1) both}
.prices h2{margin:0 6px 10px;font-size:15px;color:#121a2e}
.pc{margin:0 0 10px;padding:13px 16px;border-radius:18px;background:#fff;border-right:4px solid {C};box-shadow:0 10px 26px -18px rgba(15,23,42,.35)}
.pt{overflow:hidden}
.pt b{float:right;font-size:15px;color:#121a2e}
.pp{float:left;padding:1px 10px;border-radius:999px;background:{CS};color:{CD};font-weight:800;font-size:14px}
.pm{clear:both;margin-top:4px;font-size:12.5px;color:#6b7489}
#sn-ads{margin:16px 0 0}
.foot{margin:18px 0 0;text-align:center;font-size:11.5px;color:#8a93a6;direction:ltr;opacity:.85}
.ok{width:72px;height:72px;margin:0 auto 10px;text-align:center}
.ok svg{display:block;margin:4px auto;fill:none;stroke:{C};stroke-width:3.5;stroke-linecap:round;stroke-linejoin:round}
.ok circle{stroke:{CL2};stroke-width:3}
.ok path{stroke-dasharray:48;stroke-dashoffset:48;-webkit-animation:snDraw .6s .25s ease forwards;animation:snDraw .6s .25s ease forwards}
.warn svg{stroke:#d92d20}
.warn circle{stroke:#fecdca}
.title{text-align:center;font-size:20px;color:#121a2e;margin:0 0 14px}
.msg{margin:0 0 6px;text-align:center;color:#4a5469;font-weight:600}
.badge{display:table;margin:0 auto 8px;padding:4px 14px;border-radius:999px;background:#ecfdf3;color:#067647;font-size:13px;font-weight:800}
.badge i{display:inline-block;width:8px;height:8px;margin-left:7px;border-radius:50%;background:#12b76a;vertical-align:middle;-webkit-animation:snPulse 1.8s ease-in-out infinite;animation:snPulse 1.8s ease-in-out infinite}
.who{text-align:center;font-size:19px;font-weight:800;letter-spacing:1px;color:#121a2e}
.plan{margin:2px 0 0;text-align:center;font-size:13px;color:#6b7489}
.stats{margin:16px -5px 0;overflow:hidden}
.st{float:right;width:50%;padding:0 5px 10px}
.st span{display:block;padding:12px 12px 0;border-radius:16px 16px 0 0;background:#f6f8fc;font-size:12px;font-weight:700;color:#6b7489}
.st b{display:block;padding:2px 12px 12px;border-radius:0 0 16px 16px;background:#f6f8fc;font-size:17px;font-weight:800;color:#121a2e;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.bar{height:4px;margin:16px 0 0;border-radius:4px;background:{CS};overflow:hidden}
.bar i{display:block;height:4px;background:{C};-webkit-transform-origin:100% 50%;transform-origin:100% 50%;-webkit-animation:snBar 5s linear both;animation:snBar 5s linear both}
@-webkit-keyframes snIn{from{opacity:0;-webkit-transform:translateY(12px)}to{opacity:1;-webkit-transform:none}}
@keyframes snIn{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
@-webkit-keyframes snSpin{to{-webkit-transform:rotate(360deg)}}
@keyframes snSpin{to{transform:rotate(360deg)}}
@-webkit-keyframes snShake{20%,60%{-webkit-transform:translateX(-5px)}40%,80%{-webkit-transform:translateX(5px)}}
@keyframes snShake{20%,60%{transform:translateX(-5px)}40%,80%{transform:translateX(5px)}}
@-webkit-keyframes snDraw{to{stroke-dashoffset:0}}
@keyframes snDraw{to{stroke-dashoffset:0}}
@-webkit-keyframes snPulse{50%{opacity:.35}}
@keyframes snPulse{50%{opacity:.35}}
@-webkit-keyframes snBar{from{-webkit-transform:scaleX(0)}to{-webkit-transform:scaleX(1)}}
@keyframes snBar{from{transform:scaleX(0)}to{transform:scaleX(1)}}
@-webkit-keyframes snFloat{50%{-webkit-transform:translate(18px,-22px) scale(1.06)}}
@keyframes snFloat{50%{transform:translate(18px,-22px) scale(1.06)}}
@media (min-height:720px){.wrap{padding-top:52px}}
@media (prefers-reduced-motion:reduce){*,*:before,*:after{-webkit-animation:none!important;animation:none!important;-webkit-transition:none!important;transition:none!important}.ok path{stroke-dashoffset:0}}
CSS;
    }

    private static function templateCss(string $t, ?string $bgUrl): string
    {
        switch ($t) {
            case 'photo':
                $img = $bgUrl ? 'url("' . str_replace(['"', '\\', "\n", '$'], ['%22', '%5C', '', '%24'], $bgUrl) . '") center/cover no-repeat,' : '';
                return <<<CSS
body{background:#151a2c}
.bg{background:{$img}#151a2c;background:{$img}-webkit-radial-gradient(20% 10%,circle,{C} 0%,transparent 55%),-webkit-radial-gradient(85% 35%,circle,{C2} 0%,transparent 50%),-webkit-linear-gradient(top,{CD},#0f1422);background:{$img}radial-gradient(circle at 20% 10%,{C} 0%,transparent 55%),radial-gradient(circle at 85% 35%,{C2} 0%,transparent 50%),linear-gradient(180deg,{CD},#0f1422)}
.bg:after{content:"";position:absolute;top:0;right:0;bottom:0;left:0;background:-webkit-linear-gradient(top,rgba(8,11,24,.18),rgba(8,11,24,.62));background:linear-gradient(180deg,rgba(8,11,24,.18),rgba(8,11,24,.62))}
.card{background:rgba(255,255,255,.96);box-shadow:0 30px 70px -24px rgba(0,0,0,.55)}
.prices h2{color:#fff}
.foot{color:rgba(255,255,255,.75)}
CSS;
            case 'glass':
                return <<<'CSS'
body{color:#fff;background:{CD}}
.bg{background:{C};background:-webkit-linear-gradient(top left,{CD} 0%,{C} 48%,{C2} 100%);background:linear-gradient(135deg,{CD} 0%,{C} 48%,{C2} 100%)}
.bg .b1{width:300px;height:300px;top:-80px;right:-90px;background:rgba(255,255,255,.22);-webkit-animation:snFloat 14s ease-in-out infinite;animation:snFloat 14s ease-in-out infinite}
.bg .b2{width:240px;height:240px;bottom:-60px;left:-70px;background:{C2};opacity:.65;-webkit-animation:snFloat 18s ease-in-out infinite reverse;animation:snFloat 18s ease-in-out infinite reverse}
.bg .b3{width:160px;height:160px;top:42%;left:58%;background:rgba(255,255,255,.12);-webkit-animation:snFloat 11s ease-in-out infinite;animation:snFloat 11s ease-in-out infinite}
.card{background:rgba(15,23,42,.28);border:1px solid rgba(255,255,255,.3);box-shadow:0 30px 70px -24px rgba(0,0,0,.45)}
@supports ((-webkit-backdrop-filter:blur(2px)) or (backdrop-filter:blur(2px))){.card{background:rgba(255,255,255,.14);-webkit-backdrop-filter:blur(20px) saturate(150%);backdrop-filter:blur(20px) saturate(150%)}}
h1,.title,.who,.pt b,.prices h2{color:#fff}
.sub,.lbl,.msg,.plan,.pm,.foot{color:rgba(255,255,255,.82)}
.logo{box-shadow:0 12px 28px -12px rgba(0,0,0,.4)}
.mark{background:rgba(255,255,255,.95);color:{CD};box-shadow:0 14px 30px -12px rgba(0,0,0,.35)}
.in{background:rgba(255,255,255,.14);border-color:rgba(255,255,255,.38);color:#fff}
.in:focus{background:rgba(255,255,255,.2);border-color:#fff;box-shadow:0 0 0 4px rgba(255,255,255,.22)}
.in::-webkit-input-placeholder{color:rgba(255,255,255,.6)}
.in::placeholder{color:rgba(255,255,255,.6)}
.go{background:#fff;color:{CD};box-shadow:0 16px 30px -14px rgba(0,0,0,.4)}
.go:focus{box-shadow:0 0 0 4px rgba(255,255,255,.35)}
.alt{color:#fff}
.wa{background:rgba(255,255,255,.16);border-color:rgba(255,255,255,.34);color:#fff}
.pc{background:rgba(255,255,255,.14);border-right-color:#fff;box-shadow:none}
.pp{background:rgba(255,255,255,.92);color:{CD}}
.st span,.st b{background:rgba(255,255,255,.13);color:#fff}
.st span{color:rgba(255,255,255,.8)}
.ok svg{stroke:#fff}
.ok circle{stroke:rgba(255,255,255,.35)}
.badge{background:rgba(255,255,255,.92)}
.bar{background:rgba(255,255,255,.22)}
.bar i{background:#fff}
CSS;
            case 'dark':
                return <<<'CSS'
body{background:#070b16;color:#e7ebf5}
.bg{background:#070b16;background:-webkit-radial-gradient(50% -8%,circle,{CG} 0%,rgba(7,11,22,0) 58%),#070b16;background:radial-gradient(circle at 50% -8%,{CG} 0%,rgba(7,11,22,0) 58%),#070b16}
.card{background:#0f1628;border:1px solid rgba(255,255,255,.07);box-shadow:0 34px 80px -34px {CG}}
.card:before{content:"";position:absolute;top:0;right:28px;left:28px;height:2px;background:-webkit-linear-gradient(left,rgba(0,0,0,0),{C},rgba(0,0,0,0));background:linear-gradient(90deg,rgba(0,0,0,0),{C},rgba(0,0,0,0))}
h1,.title,.who,.pt b,.prices h2{color:#fff}
.sub,.lbl,.plan,.pm,.msg{color:#9aa6c2}
.foot{color:#66728d}
.logo{background:#0f1628;box-shadow:0 0 0 1px rgba(255,255,255,.08),0 14px 30px -14px {CG}}
.in{background:#0a1020;border-color:#1f2a44;color:#fff}
.in:focus{background:#0a1020;border-color:{C};box-shadow:0 0 0 4px {CA}}
.in::-webkit-input-placeholder{color:#3c4a6b}
.in::placeholder{color:#3c4a6b}
.go{box-shadow:0 14px 34px -10px {CG}}
.alt{color:#c7d0e6}
.wa{background:rgba(18,183,106,.12);border-color:rgba(18,183,106,.3);color:#5ee39d}
.pc{background:#0f1628;box-shadow:0 0 0 1px rgba(255,255,255,.06)}
.pp{background:{CA};color:#fff}
.st span,.st b{background:#0a1020;color:#fff}
.st span{color:#9aa6c2}
.err{background:rgba(217,45,32,.12);border-color:rgba(217,45,32,.4);color:#fda29b}
.ok circle{stroke:#1f2a44}
.badge{background:rgba(18,183,106,.14);color:#5ee39d}
.bar{background:#1f2a44}
CSS;
            case 'elegant':
                return <<<'CSS'
body{background:#f3f5fa}
.bg:before{content:"";position:absolute;top:0;right:0;left:0;height:250px;background:{C};background:-webkit-linear-gradient(top left,{C},{CD});background:linear-gradient(160deg,{C},{CD});border-radius:0 0 44px 44px}
.bg .b1{width:220px;height:220px;top:-90px;left:-60px;background:rgba(255,255,255,.1)}
.bg .b2{width:120px;height:120px;top:120px;right:-40px;background:rgba(255,255,255,.08)}
.wrap{padding-top:96px}
.card{padding-top:58px;border-radius:28px}
.logo,.mark{position:absolute;top:-42px;left:50%;margin:0 0 0 -42px;width:84px;height:84px;border:4px solid #fff}
.mark{line-height:76px}
.brand{margin-bottom:20px}
CSS;
            default:
                return <<<'CSS'
body{background:{CL}}
.bg{background:{CL};background:-webkit-linear-gradient(top,{CL2} 0%,{CL} 42%,#f7f8fc 100%);background:linear-gradient(180deg,{CL2} 0%,{CL} 42%,#f7f8fc 100%)}
.bg .b1{width:340px;height:340px;top:-170px;right:-120px;background:{CS}}
.bg .b2{width:220px;height:220px;bottom:-110px;left:-80px;background:{CS}}
CSS;
        }
    }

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
