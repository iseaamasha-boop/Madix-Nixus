<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * تصاميم «صفحة جاهزة» العشرة: كل تصميم يولّد صفحات الهوتسبوت كلها (الدخول مع قسم البطاقات، بعد الدخول، الحالة،
 * الخروج، الخطأ) ببنية واحدة وأنماط مختلفة، والخط المختار ملفات على الجهاز (الصفحة تُعرض قبل وصول الزبون للإنترنت).
 *
 * لمتصفحات أندرويد القديمة: أنماط بقيم ثابتة (بلا متغيرات CSS ولا gap ولا inset، وبادئات -webkit)، وسكربتات ES5.
 * كل نص من صاحب الشبكة يمر بـ HotspotPage::h() أو HotspotPage::js() فلا يصل «$(» إلى جهاز MikroTik.
 */
final class HotspotThemes
{
    /** المفتاح => [الاسم، اللون الافتراضي، الخط الافتراضي، التخطيط: hero (رأس ملوّن) أو band (صفحة مفتوحة)] */
    public const THEMES = [
        'madix'    => ['ماديكس', '#012140', 'tajawal', 'band'],
        'emerald'  => ['زمرّدي', '#0b7a55', 'tajawal', 'hero'],
        'ocean'    => ['محيطي', '#0b63ce', 'readex', 'hero'],
        'midnight' => ['ليلي', '#6366f1', 'ibm-plex', 'hero'],
        'royal'    => ['ملكي', '#6d28d9', 'cairo', 'hero'],
        'sunset'   => ['غروب', '#ea580c', 'cairo', 'hero'],
        'glass'    => ['زجاجي', '#4f46e5', 'readex', 'band'],
        'minimal'  => ['بسيط', '#111827', 'ibm-plex', 'band'],
        'carbon'   => ['كربوني', '#84cc16', 'noto-kufi', 'hero'],
        'mint'     => ['نعناعي', '#0d9488', 'almarai', 'hero'],
    ];

    /** المفتاح => [الاسم الظاهر، اسم العائلة في CSS، بادئة الملفات في public/assets/fonts] (system: خط الجهاز بلا ملفات) */
    public const FONTS = [
        'tajawal'   => ['Tajawal', 'Tajawal', 'tajawal'],
        'cairo'     => ['Cairo', 'Cairo', 'cairo'],
        'almarai'   => ['Almarai', 'Almarai', 'almarai'],
        'ibm-plex'  => ['IBM Plex Sans Arabic', 'IBM Plex Sans Arabic', 'ibm-plex-sans-arabic'],
        'readex'    => ['Readex Pro', 'Readex Pro', 'readex-pro'],
        'noto-kufi' => ['Noto Kufi Arabic', 'Noto Kufi Arabic', 'noto-kufi-arabic'],
        'system'    => ['خط الجهاز', '', ''],
    ];

    public const DEFAULT = 'madix';

    /** قوالب ما قبل 2026-12 إلى أقرب تصميم جديد */
    public const LEGACY = ['simple' => 'minimal', 'photo' => 'ocean', 'glass' => 'glass', 'dark' => 'midnight', 'elegant' => 'madix'];

    private const STACK = 'Tahoma,"Segoe UI","Noto Sans Arabic","Geeza Pro",Arial,sans-serif';
    private const AR_RANGE = 'U+0600-06FF,U+0750-077F,U+0870-088E,U+0890-0891,U+0898-08E1,U+08E3-08FF,U+200C-200E,U+2010-2011,U+204F,U+2E41,U+FB50-FDFF,U+FE70-FE74,U+FE76-FEFC';
    private const LAT_RANGE = 'U+0000-00FF,U+0131,U+0152-0153,U+02BB-02BC,U+02C6,U+02DA,U+02DC,U+0304,U+0308,U+0329,U+2000-206F,U+20AC,U+2122,U+2191,U+2193,U+2212,U+2215,U+FEFF,U+FFFD';

    public static function key(string $t): string
    {
        if (isset(self::THEMES[$t])) {
            return $t;
        }
        return self::LEGACY[$t] ?? self::DEFAULT;
    }

    public static function labels(): array
    {
        return array_map(static fn (array $t): string => $t[0], self::THEMES);
    }

    /** الخط الفعلي: المختار، أو خط التصميم الافتراضي */
    public static function fontKey(string $font, string $theme): string
    {
        return isset(self::FONTS[$font]) ? $font : self::THEMES[self::key($theme)][2];
    }

    /** ملفات الخط على الجهاز: [fonts/اسم.woff2 => المسار على الخادم] (عربي ولاتيني، 400 و700) */
    public static function fontFiles(string $font): array
    {
        $prefix = self::FONTS[$font][2] ?? '';
        if ($prefix === '') {
            return [];
        }
        $out = [];
        foreach (['arabic', 'latin'] as $subset) {
            foreach ([400, 700] as $w) {
                $src = PUBLIC_PATH . '/assets/fonts/' . $prefix . '-' . $subset . '-' . $w . '-normal.woff2';
                if (is_file($src)) {
                    $out['fonts/' . $prefix . '-' . $subset . '-' . $w . '.woff2'] = $src;
                }
            }
        }
        return $out;
    }

    /**
     * ملفات المجلد كلها: الصفحات، والخط، والشعار وأيقونة زر الدفع إن وُجدا.
     * $logo و$payIcon: [اسم الملف، البايتات] أو null؛ $bgUrl: صورة خلفية الرأس (رابط في النظام أو data:)
     */
    public static function files(array $s, ?array $logo = null, ?string $bgUrl = null, ?array $payIcon = null): array
    {
        $c = self::ctx($s, $logo, $bgUrl, $payIcon);
        $files = [
            'login.html'  => self::login($c),
            'alogin.html' => self::alogin($c),
            'status.html' => self::status($c),
            'logout.html' => self::logout($c),
            'error.html'  => self::error($c),
        ];
        foreach (self::fontFiles($c['font']) as $name => $src) {
            $files[$name] = (string) file_get_contents($src);
        }
        if ($logo) {
            $files[$logo[0]] = $logo[1];
        }
        if ($payIcon) {
            $files[$payIcon[0]] = $payIcon[1];
        }
        return $files;
    }

    // ---------------------------------------------------------------------
    // السياق
    // ---------------------------------------------------------------------

    private static function ctx(array $s, ?array $logo, ?string $bgUrl, ?array $payIcon): array
    {
        $t = self::key((string) ($s['template'] ?? ''));
        $color = trim((string) ($s['color'] ?? '')) !== '' ? HotspotPage::color((string) $s['color']) : self::THEMES[$t][1];
        $name = trim((string) ($s['name'] ?? '')) !== '' ? trim((string) $s['name']) : Settings::networkName();
        $font = self::fontKey((string) ($s['font'] ?? ''), $t);
        $cards = [];
        foreach ((array) ($s['cards'] ?? []) as $id => $x) {
            if (!is_array($x) || !preg_match('/^\d{1,9}$/', (string) $id)) {
                continue;
            }
            $one = [];
            if (empty($x['on'])) {
                $one['h'] = 1;
            }
            if (trim((string) ($x['badge'] ?? '')) !== '') {
                $one['b'] = trim((string) $x['badge']);
            }
            if (trim((string) ($x['desc'] ?? '')) !== '') {
                $one['d'] = trim((string) $x['desc']);
            }
            if ($one) {
                $cards[(string) $id] = $one;
            }
        }
        $phone = preg_replace('/[^\d+]/', '', latin_digits((string) ($s['phone'] ?? ''))) ?? '';
        $link = trim((string) ($s['pay_link'] ?? ''));
        return [
            't' => $t, 'layout' => self::THEMES[$t][3], 'p' => HotspotPage::palette($color), 'font' => $font,
            'name' => $name, 'tagline' => trim((string) ($s['tagline'] ?? '')),
            'ticker' => trim((string) ($s['ticker'] ?? '')), 'footer' => trim((string) ($s['footer'] ?? '')),
            'phone' => strlen($phone) >= 6 ? $phone : '', 'whatsapp' => HotspotPage::whatsappDigits((string) ($s['whatsapp'] ?? '')),
            'logo' => $logo ? $logo[0] : null, 'logoPlain' => !empty($s['logo_plain']), 'bg' => $bgUrl,
            'pay' => !empty($s['pay_on']) && self::safeLink($link) ? ['label' => trim((string) ($s['pay_label'] ?? '')) ?: 'شراء البطاقات', 'link' => $link, 'icon' => $payIcon ? $payIcon[0] : null] : null,
            'cards' => !empty($s['show_prices']), 'cardTexts' => $cards, 'ads' => !empty($s['show_ads']), 'sdk' => HotspotSdk::sdkName(),
        ];
    }

    /** رابط زر الدفع المقبول: http أو https أو tel، بلا «$(» */
    public static function safeLink(string $link): bool
    {
        return $link !== '' && strlen($link) <= 300 && !str_contains($link, '$(') && preg_match('#^(https?://[^\s"\'<>]+|tel:\+?[\d\-\s]{5,20})$#i', $link) === 1;
    }

    // ---------------------------------------------------------------------
    // الصفحات
    // ---------------------------------------------------------------------

    private static function login(array $c): string
    {
        $out = self::head($c, $c['name'], 'login')
            . '<div class="app">' . "\n" . self::hero($c, 'login') . self::ticker($c)
            . '<main class="body">' . "\n"
            . '<section id="v-home">' . "\n"
            . '<div class="sec-title">' . self::icon('shield', 'ic') . '<b>بوابة الدخول</b><small>سجل بيانات الحساب للإتصال</small></div>' . "\n"
            . "<form name=\"login\" id=\"sn-form\" action=\"$(link-login-only)\" method=\"post\" autocomplete=\"off\" novalidate>\n"
            . "<input type=\"hidden\" name=\"dst\" value=\"$(link-orig)\"><input type=\"hidden\" name=\"popup\" value=\"true\">\n"
            . '<label class="fld">' . self::icon('user', 'ic') . '<input id="sn-code" name="username" type="text" dir="auto" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="أدخل إسم المستخدم / رقم البطاقة"></label>' . "\n"
            . '<label class="fld" id="sn-pass-row">' . self::icon('lock', 'ic') . '<input id="sn-pass" name="password" type="password" dir="auto" autocomplete="off" placeholder="أدخل كلمة المرور">'
            . '<button type="button" class="eye" id="sn-eye" aria-label="إظهار كلمة المرور">' . self::icon('eye-off', 'e1') . self::icon('eye', 'e2') . '</button></label>' . "\n"
            . '<div class="row"><label class="chk"><input type="checkbox" id="sn-remember"><i></i><span>حفظ بيانات الدخول</span></label>'
            . '<span class="safe">' . self::icon('shield') . 'اتصال آمن</span></div>' . "\n"
            . '<div class="err" id="sn-error" role="alert" hidden></div>' . "\n"
            . '<button class="go" id="sn-go" type="submit"><span>تسجيل الدخول للإتصال</span>' . self::icon('login') . '<i class="spin" aria-hidden="true"></i></button>' . "\n"
            . "$(if trial == 'yes')<a class=\"btn2\" href=\"$(link-login-only)?dst=$(link-orig-esc)&amp;username=T-$(mac-esc)\">تجربة مجانية</a>$(endif)\n"
            . self::payButton($c)
            . "</form>\n"
            . ($c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '')
            . "</section>\n";
        if ($c['cards']) {
            $out .= '<section id="v-cards"><div id="sn-cards"></div><p class="empty" id="sn-cards-empty">لا توجد بطاقات معروضة حالياً.</p></section>' . "\n";
        }
        $out .= self::foot($c, true) . "</main>\n";
        if ($c['cards']) {
            $out .= '<nav class="bnav" id="sn-nav"><a href="#" class="on" data-v="home">' . self::icon('home') . '<span>الرئيسية</span></a>'
                . '<a href="#" data-v="cards">' . self::icon('card') . '<span>البطاقات</span></a></nav>' . "\n";
        }
        $out .= "</div>\n"
            . self::mtScript(['linkLogin', 'linkOrig', 'chapId', 'chapChallenge', 'mac', 'ip', 'error'])
            . self::sdkTags($c)
            . "<script>\n" . HotspotPage::translateJs() . self::clockJs()
            . 'var SN_CARDS=' . HotspotPage::js(['t' => (object) $c['cardTexts']]) . ";\n"
            . self::loginJs($c['cards'])
            . "</script>\n</body>\n</html>\n";
        return $out;
    }

    private static function alogin(array $c): string
    {
        return self::head($c, $c['name'], 'alogin', "<meta http-equiv=\"refresh\" content=\"6; url=$(link-redirect)\">\n")
            . '<div class="app">' . "\n" . self::hero($c, 'alogin') . '<main class="body page">' . "\n"
            . '<div class="ring ok">' . self::icon('check') . "</div>\n"
            . "<h2>أهلاً بك، تم الدخول بنجاح!</h2>\n<p class=\"sub\">تم تفعيل حسابك بنجاح، جاري تحضير جلستك.</p>\n"
            . '<div class="list">' . "\n"
            . self::row('user', 'اسم المستخدم / البطاقة', "$(username)")
            . self::row('clock', 'وقت تسجيل الدخول', '<span id="sn-now">—</span>')
            . self::row('card', 'الباقة', '<span id="sn-plan"></span>', true)
            . self::row('timer', 'الوقت المتبقي', '<span id="sn-time"></span>', true)
            . self::row('download', 'الرصيد المتبقي', '<span id="sn-data"></span>', true)
            . "</div>\n"
            . '<div class="count"><div class="ct"><span>جاري توجيهك لصفحة الخدمة...</span><b id="sn-left">متبقي 5 ثوانٍ</b></div><div class="bar"><i id="sn-bar"></i></div></div>' . "\n"
            . "<a class=\"go\" href=\"$(link-redirect)\" id=\"sn-now-go\"><span>انتقال الآن (يدوياً)</span>" . self::icon('chevron') . "</a>\n"
            . self::foot($c, false) . "</main>\n</div>\n"
            . self::mtScript(['username', 'mac']) . self::sdkTags($c)
            . "<script>\n" . self::clockJs() . self::systemJs()
            . "(function(){var d=document,n=new Date(),h=n.getHours(),m=n.getMinutes(),el=d.getElementById('sn-now');\n"
            . "if(el){el.textContent=(h%12||12)+':'+(m<10?'0':'')+m+' '+(h>=12?'PM':'AM');}\n"
            . "var left=5,lt=d.getElementById('sn-left'),go=d.getElementById('sn-now-go');\n"
            . "var t=setInterval(function(){left--;if(lt){lt.textContent=left>0?'متبقي '+left+(left>2?' ثوانٍ':' ثانية'):'لحظة...';}if(left<=0){clearInterval(t);if(go&&go.href){location.href=go.href;}}},1000);\n"
            . "})();\n</script>\n</body>\n</html>\n";
    }

    private static function status(array $c): string
    {
        $head = "$(if refresh-timeout)<meta http-equiv=\"refresh\" content=\"$(refresh-timeout-secs)\">$(endif)\n";
        return self::head($c, $c['name'], 'status', $head)
            . '<div class="app">' . "\n" . self::hero($c, 'status') . '<main class="body page">' . "\n"
            . '<div class="ring">' . self::icon('trend') . "</div>\n"
            . "<h2>تفاصيل اتصالك الحالي</h2>\n<p class=\"sub\">إليك إحصائيات جلستك الحالية والبيانات المستهلكة.</p>\n"
            . '<div class="list">' . "\n"
            . self::row('user', 'اسم المستخدم', "$(username)")
            . self::row('card', 'الباقة', '<span id="sn-plan"></span>', true)
            . self::row('timer', 'الوقت المتبقي', "<span id=\"sn-time\">$(if session-time-left)$(session-time-left)$(else)—$(endif)</span>")
            . self::row('download', 'الرصيد المتبقي', '<span id="sn-data"></span>', true)
            . self::row('clock', 'مدة الاتصال الحالية', "<span data-secs=\"$(uptime-secs)\">$(uptime)</span>")
            . self::row('download', 'التحميل (Download)', "<span data-bytes=\"$(bytes-out)\">$(bytes-out-nice)</span>")
            . self::row('upload', 'الرفع (Upload)', "<span data-bytes=\"$(bytes-in)\">$(bytes-in-nice)</span>")
            . self::row('globe', 'عنوان الـ IP', "$(ip)")
            . self::row('mac', 'عنوان الـ MAC', "$(mac)")
            . "</div>\n"
            . "<a class=\"go\" href=\"$(link-logout)?erase-cookie=on\"><span>تسجيل الخروج وقطع الإتصال</span>" . self::icon('power') . "</a>\n"
            . ($c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '')
            . self::foot($c, false) . "</main>\n</div>\n"
            . self::mtScript(['username', 'mac']) . self::sdkTags($c)
            . "<script>\n" . self::clockJs() . self::numbersJs() . self::systemJs() . "</script>\n</body>\n</html>\n";
    }

    private static function logout(array $c): string
    {
        return self::head($c, $c['name'], 'logout')
            . '<div class="app">' . "\n" . self::hero($c, 'logout') . '<main class="body page">' . "\n"
            . '<div class="ring bye">' . self::icon('logout') . "</div>\n"
            . "<h2>تم تسجيل الخروج بنجاح!</h2>\n<p class=\"sub\">ملخص استهلاك الجلسة السابقة الخاصة بحسابك.</p>\n"
            . '<div class="list">' . "\n"
            . self::row('user', 'اسم المستخدم / البطاقة', "$(username)")
            . self::row('clock', 'مدة الجلسة', "<span data-secs=\"$(uptime-secs)\">$(uptime)</span>")
            . self::row('download', 'التحميل (Download)', "<span data-bytes=\"$(bytes-out)\">$(bytes-out-nice)</span>")
            . self::row('upload', 'الرفع (Upload)', "<span data-bytes=\"$(bytes-in)\">$(bytes-in-nice)</span>")
            . "</div>\n"
            . "<a class=\"go\" href=\"$(link-login)\"><span>تسجيل الدخول مجدداً</span>" . self::icon('login') . "</a>\n"
            . self::foot($c, false) . "</main>\n</div>\n"
            . self::sdkTags($c) . "<script>\n" . self::clockJs() . self::numbersJs() . "</script>\n</body>\n</html>\n";
    }

    private static function error(array $c): string
    {
        return self::head($c, $c['name'], 'error')
            . '<div class="app">' . "\n" . self::hero($c, 'error') . '<main class="body page">' . "\n"
            . '<div class="ring warn">' . self::icon('alert') . "</div>\n"
            . "<h2>تعذّر الاتصال</h2>\n<p class=\"sub msg\" id=\"sn-msg\">$(error)</p>\n"
            . "<a class=\"go\" href=\"$(link-login-only)\"><span>رجوع لصفحة الدخول</span>" . self::icon('chevron') . "</a>\n"
            . self::foot($c, false) . "</main>\n</div>\n"
            . self::mtScript(['error']) . "<script>\n" . HotspotPage::translateJs() . self::clockJs()
            . "(function(){var m=document.getElementById('sn-msg');if(m&&window.SN_MT&&SN_MT.error){m.textContent=snTr(SN_MT.error);}})();\n"
            . "</script>\n</body>\n</html>\n";
    }

    // ---------------------------------------------------------------------
    // أجزاء الصفحات
    // ---------------------------------------------------------------------

    private static function head(array $c, string $title, string $page, string $extra = ''): string
    {
        return "<!DOCTYPE html>\n<html lang=\"ar\" dir=\"rtl\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">\n"
            . "<meta http-equiv=\"pragma\" content=\"no-cache\">\n<meta http-equiv=\"expires\" content=\"-1\">\n"
            . '<meta name="theme-color" content="' . HotspotPage::h($c['p']['{CD}']) . "\">\n" . $extra
            . '<title>' . HotspotPage::h($title) . "</title>\n<style>" . self::css($c) . "</style>\n</head>\n"
            . '<body class="t-' . $c['t'] . ' l-' . $c['layout'] . ' p-' . $page . "\">\n";
    }

    /** الرأس: الشريط العلوي، والشعار والاسم في صفحة الدخول (وعنوان قسم البطاقات)، وكبسولة الحالة */
    private static function hero(array $c, string $page): string
    {
        $h = static fn (string $s): string => HotspotPage::h($s);
        $titles = [
            'login'  => ['home', 'الرئيسية'],
            'alogin' => ['check-circle', 'تم الاتصال بنجاح'],
            'status' => ['info', 'حالة الاتصال'],
            'logout' => ['logout', 'تسجيل الخروج'],
            'error'  => ['alert', 'تنبيه'],
        ];
        $pills = [
            'login'  => '<span class="dot"></span>جميع الأنظمة تعمل بكفاءة<i class="sep"></i>' . self::icon('shield') . 'اتصال آمن',
            'alogin' => '<span class="dot"></span>أنت الآن متصل بالإنترنت<i class="sep"></i>' . self::icon('shield') . 'اتصال آمن',
            'status' => '<span class="dot"></span>أنت متصل بشبكة ' . $h($c['name']),
            'logout' => '<span class="dot off"></span>تم قطع الاتصال وحفظ الرصيد بنجاح',
            'error'  => '<span class="dot bad"></span>تعذّر إتمام الدخول',
        ];
        [$ic, $title] = $titles[$page];
        $top = '<div class="topbar"><span class="tb-r">' . self::icon($ic) . '<b class="tt-home">' . $title . '</b>'
            . ($page === 'login' && $c['cards'] ? '<b class="tt-cards">البطاقات</b>' : '') . '</span>'
            . '<span class="tb-l">' . self::icon('globe') . '<b>' . $h(self::short($c['name'])) . '</b></span></div>' . "\n";
        $brand = '';
        if ($page === 'login') {
            $brand = '<div class="brand hb-home">' . self::logo($c, 'logo') . '<h1>' . $h($c['name']) . '</h1>'
                . ($c['tagline'] !== '' ? '<p class="tag">' . $h($c['tagline']) . '</p>' : '') . "</div>\n";
            if ($c['cards']) {
                $brand .= '<div class="brand hb-cards"><span class="bigic">' . self::icon('card') . '</span><h1>قسم البطاقات</h1><p class="tag">تصفح قائمة البطاقات المتاحة لخدمتك</p></div>' . "\n";
            }
        }
        $deco = '<div class="deco" aria-hidden="true"><i class="d1"></i><i class="d2"></i><i class="d3"></i></div>';
        return '<header class="hero' . ($page === 'login' ? ' big' : '') . '">' . $deco . "\n" . $top . $brand
            . '<div class="pill hb-home">' . $pills[$page] . "</div>\n</header>\n";
    }

    private static function ticker(array $c): string
    {
        return '<div class="ticker hb-home">'
            . ($c['ticker'] !== '' ? '<div class="tk-msg"><span>' . self::icon('bolt') . HotspotPage::h($c['ticker']) . '</span></div>' : '<div class="tk-msg tk-hi"><span>' . self::icon('bolt') . 'أهلاً بك في ' . HotspotPage::h($c['name']) . '</span></div>')
            . '<div class="tk-clock"><b id="sn-clock" dir="ltr">--:--</b><small id="sn-date"></small></div></div>' . "\n";
    }

    private static function payButton(array $c): string
    {
        if (!$c['pay']) {
            return '';
        }
        $icon = $c['pay']['icon'] ? '<img src="' . HotspotPage::h($c['pay']['icon']) . '" alt="" width="30" height="30">' : self::icon('wallet');
        return '<a class="pay" href="' . HotspotPage::h($c['pay']['link']) . '"><span>' . HotspotPage::h($c['pay']['label']) . '</span>' . $icon . "</a>\n";
    }

    private static function foot(array $c, bool $full): string
    {
        $h = static fn (string $s): string => HotspotPage::h($s);
        $text = $c['footer'] !== '' ? $c['footer'] : $c['name'] . ' خيارك الأمثل لإنترنت أسرع واتصال أقوى، مع تغطية واسعة ودعم متواصل لتجربة تصفح مميزة.';
        $contact = '';
        if ($c['phone'] !== '') {
            $contact .= '<a class="ph" href="tel:' . $h($c['phone']) . '">' . self::icon('phone') . '<b dir="ltr">' . $h($c['phone']) . '</b></a>';
        }
        if ($c['whatsapp'] !== '') {
            $contact .= '<a class="wa" href="https://wa.me/' . $c['whatsapp'] . '">' . self::icon('whatsapp') . '<b>واتساب</b></a>';
        }
        return '<footer class="foot">' . "\n"
            . ($full ? '<div class="about">' . self::logo($c, 'logo-s') . '<p>' . nl2br($h($text), false) . "</p></div>\n" : '')
            . '<div class="rights"><span>جميع الحقوق محفوظة - ' . $h($c['name']) . '</span>' . $contact . "</div>\n"
            . ($full ? "<div class=\"mt\" dir=\"ltr\">IP: $(ip) &nbsp;•&nbsp; MAC: $(mac)</div>\n" : '')
            . "</footer>\n";
    }

    private static function logo(array $c, string $cls): string
    {
        $inner = $c['logo']
            ? '<img src="' . HotspotPage::h($c['logo']) . '" alt="">'
            : self::icon('wifi');
        return '<span class="' . $cls . ($c['logoPlain'] && $c['logo'] ? ' plain' : '') . '">' . $inner . '</span>';
    }

    private static function row(string $icon, string $label, string $value, bool $hidden = false): string
    {
        return '<div class="li"' . ($hidden ? ' hidden' : '') . '><span>' . self::icon($icon) . $label . '</span><b dir="ltr">' . $value . "</b></div>\n";
    }

    /** اسم قصير لأعلى الصفحة: بلا «شبكة» في البداية، حتى 18 حرفاً */
    private static function short(string $name): string
    {
        $s = trim((string) preg_replace('/^(شبكة|شبكه)\s+/u', '', $name));
        return mb_strlen($s) > 18 ? mb_substr($s, 0, 17) . '…' : $s;
    }

    private static function mtScript(array $fields): string
    {
        return HotspotPage::mtScript($fields);
    }

    private static function sdkTags(array $c): string
    {
        return "<script src=\"sn-config.js\"></script>\n<script src=\"" . HotspotPage::h($c['sdk']) . "\"></script>\n";
    }

    /** أيقونات (24×24) بلون النص */
    private static function icon(string $name, string $cls = ''): string
    {
        static $p = [
            'home' => 'M10 20v-6h4v6h5v-8h3L12 3 2 12h3v8z',
            'globe' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm6.9 6h-2.9a15.7 15.7 0 0 0-1.4-3.6A8 8 0 0 1 18.9 8zM12 4c.8 1.2 1.5 2.5 1.9 4h-3.8c.4-1.5 1.1-2.8 1.9-4zM4.3 14a8.2 8.2 0 0 1 0-4h3.4a16.5 16.5 0 0 0 0 4zm.8 2h2.9c.3 1.3.8 2.5 1.4 3.6A8 8 0 0 1 5.1 16zM8 8H5.1a8 8 0 0 1 4.3-3.6C8.8 5.5 8.3 6.7 8 8zm4 12c-.8-1.2-1.5-2.5-1.9-4h3.8c-.4 1.5-1.1 2.8-1.9 4zm2.3-6H9.7a14.7 14.7 0 0 1 0-4h4.6a14.7 14.7 0 0 1 0 4zm.3 5.6c.6-1.1 1.1-2.3 1.4-3.6h2.9a8 8 0 0 1-4.3 3.6zm1.7-5.6a16.5 16.5 0 0 0 0-4h3.4a8.2 8.2 0 0 1 0 4z',
            'shield' => 'M12 2 4 5v6c0 5 3.4 9.7 8 11 4.6-1.3 8-6 8-11V5zm0 2.2 6 2.3V11c0 4-2.6 7.7-6 8.9z',
            'user' => 'M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9zm0 2c-4.4 0-8 2.2-8 5v2h16v-2c0-2.8-3.6-5-8-5z',
            'lock' => 'M17 9h-1V7a4 4 0 0 0-8 0v2H7a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-9a2 2 0 0 0-2-2zm-3 0h-4V7a2 2 0 1 1 4 0z',
            'eye' => 'M12 5C7 5 2.7 8.1 1 12.5 2.7 16.9 7 20 12 20s9.3-3.1 11-7.5C21.3 8.1 17 5 12 5zm0 12.5a5 5 0 1 1 0-10 5 5 0 0 1 0 10zm0-8a3 3 0 1 0 0 6 3 3 0 0 0 0-6z',
            'eye-off' => 'M2.8 2.1 1.4 3.5l3.2 3.2A11.8 11.8 0 0 0 1 12.5C2.7 16.9 7 20 12 20c1.9 0 3.7-.4 5.3-1.2l3.2 3.2 1.4-1.4zM12 17.5a5 5 0 0 1-5-5c0-.8.2-1.5.5-2.2l1.6 1.6a3 3 0 0 0 3.5 3.5l1.6 1.6c-.7.3-1.4.5-2.2.5zm11-5C21.3 8.1 17 5 12 5c-1.3 0-2.5.2-3.7.6l2.3 2.3c.5-.2.9-.4 1.4-.4a5 5 0 0 1 5 5c0 .5-.1 1-.3 1.4l3.2 3.2a11.6 11.6 0 0 0 3.1-4.6z',
            'login' => 'M10 17l1.4 1.4L17.8 12l-6.4-6.4L10 7l4 4H2v2h12zM20 3h-8v2h8v14h-8v2h8a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2z',
            'card' => 'M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2zm0 14H4v-6h16zm0-10H4V6h16z',
            'phone' => 'M6.6 10.8a15.1 15.1 0 0 0 6.6 6.6l2.2-2.2c.3-.3.7-.4 1-.2 1.1.4 2.3.6 3.6.6.6 0 1 .4 1 1V20c0 .6-.4 1-1 1A17 17 0 0 1 3 4c0-.6.4-1 1-1h3.5c.6 0 1 .4 1 1 0 1.3.2 2.5.6 3.6.1.3 0 .7-.2 1z',
            'check' => 'M9 16.2 4.8 12l-1.4 1.4L9 19 21 7l-1.4-1.4z',
            'check-circle' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm-2 15-5-5 1.4-1.4L10 14.2l7.6-7.6L19 8z',
            'clock' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm0 18a8 8 0 1 1 0-16 8 8 0 0 1 0 16zm.5-13H11v6l5.2 3.2.8-1.3-4.5-2.7z',
            'timer' => 'M15 1H9v2h6zm-4 13h2V8h-2zm8-6.6 1.4-1.4c-.4-.5-.9-1-1.4-1.4L17.6 6A9 9 0 1 0 19 7.4zM12 20a7 7 0 1 1 0-14 7 7 0 0 1 0 14z',
            'download' => 'M19 9h-4V3H9v6H5l7 7zM5 18v2h14v-2z',
            'upload' => 'M9 16h6v-6h4l-7-7-7 7h4zm-4 2h14v2H5z',
            'mac' => 'M20 4H4a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V6a2 2 0 0 0-2-2zm0 14H4V6h16zM6 8h5v2H6zm0 3h12v2H6zm0 3h9v2H6z',
            'power' => 'M13 3h-2v10h2zm4.8 2.2-1.4 1.4A7 7 0 1 1 7.6 6.6L6.2 5.2A9 9 0 1 0 17.8 5.2z',
            'trend' => 'M16 6l2.3 2.3-4.9 4.9-4-4L2 16.6 3.4 18l6-6 4 4 6.3-6.3L22 12V6z',
            'alert' => 'M1 21h22L12 2zm12-3h-2v-2h2zm0-4h-2v-4h2z',
            'wallet' => 'M21 7.3V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-2.3A2 2 0 0 0 22 15V9a2 2 0 0 0-1-1.7zM20 9v6h-7V9zM5 19V5h14v2h-6a2 2 0 0 0-2 2v6a2 2 0 0 0 2 2h6v2zm11-5.5a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z',
            'bolt' => 'M7 2v11h3v9l7-12h-4l4-8z',
            'chevron' => 'M15.4 7.4 14 6l-6 6 6 6 1.4-1.4L10.8 12z',
            'info' => 'M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20zm1 15h-2v-6h2zm0-8h-2V7h2z',
            'logout' => 'M17 7l-1.4 1.4 2.6 2.6H8v2h10.2l-2.6 2.6L17 17l5-5zM4 5h8V3H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h8v-2H4z',
            'wifi' => 'M12 21l3.6-4.8a6 6 0 0 0-7.2 0zM12 3C7.9 3 4.1 4.4 1 6.8L3 9.4a13 13 0 0 1 18 0l2-2.6A16.9 16.9 0 0 0 12 3zm0 6a11 11 0 0 0-6.6 2.2l2 2.6a7.7 7.7 0 0 1 9.2 0l2-2.6A11 11 0 0 0 12 9z',
            'whatsapp' => 'M12 2a10 10 0 0 0-8.6 15.1L2 22l5-1.3A10 10 0 1 0 12 2zm0 18.2c-1.5 0-3-.4-4.3-1.2l-.3-.2-3 .8.8-2.9-.2-.3A8.2 8.2 0 1 1 12 20.2zm4.5-6.1c-.2-.1-1.5-.7-1.7-.8-.2-.1-.4-.1-.6.1l-.8 1c-.1.2-.3.2-.5.1-.2-.1-1-.4-2-1.2-.7-.7-1.2-1.5-1.4-1.7-.1-.2 0-.4.1-.5l.4-.4.2-.4v-.4l-.8-1.9c-.2-.5-.4-.4-.6-.4h-.5c-.2 0-.4.1-.6.3-.2.2-.8.8-.8 1.9s.8 2.2.9 2.4c.1.1 1.6 2.5 4 3.5 2 .8 2.4.6 2.8.6.4 0 1.5-.6 1.7-1.2.2-.6.2-1.1.1-1.2-.1-.1-.2-.1-.4-.2z',
        ];
        return '<svg' . ($cls !== '' ? ' class="' . $cls . '"' : '') . ' viewBox="0 0 24 24" width="24" height="24" aria-hidden="true"><path fill="currentColor" d="' . ($p[$name] ?? '') . '"/></svg>';
    }

    // ---------------------------------------------------------------------
    // السكربتات (ES5)
    // ---------------------------------------------------------------------

    /** الساعة والتاريخ (وقت جهاز الزبون) */
    private static function clockJs(): string
    {
        return "(function(){var d=document,M=['يناير','فبراير','مارس','أبريل','مايو','يونيو','يوليو','أغسطس','سبتمبر','أكتوبر','نوفمبر','ديسمبر'],W=['الأحد','الإثنين','الثلاثاء','الأربعاء','الخميس','الجمعة','السبت'];\n"
            . "function t(){var n=new Date(),h=n.getHours(),m=n.getMinutes(),c=d.getElementById('sn-clock'),x=d.getElementById('sn-date');\n"
            . "if(c){c.innerHTML='';c.appendChild(d.createTextNode((h%12||12)+':'+(m<10?'0':'')+m));var s=d.createElement('small');s.appendChild(d.createTextNode(h>=12?'PM':'AM'));c.appendChild(s);}\n"
            . "if(x){x.textContent=W[n.getDay()]+'، '+n.getDate()+' '+M[n.getMonth()];}}\n"
            . "t();setInterval(t,20000);})();\n";
    }

    /** أرقام MikroTik (ثوانٍ وبايتات) بصيغة عربية مقروءة */
    private static function numbersJs(): string
    {
        return "(function(){if(!window.SNHotspot){return;}var a=document.getElementsByTagName('span');\n"
            . "for(var i=0;i<a.length;i++){var s=a[i].getAttribute('data-secs'),y=a[i].getAttribute('data-bytes');\n"
            . "if(s&&/^\\d+$/.test(s)){a[i].textContent=SNHotspot.formatDuration(+s);}\n"
            . "if(y&&/^\\d+$/.test(y)){a[i].textContent=SNHotspot.formatBytes(+y);}}})();\n";
    }

    /** الباقة والوقت والرصيد المتبقي من النظام */
    private static function systemJs(): string
    {
        return "(function(){if(!window.SNHotspot||!SNHotspot.status){return;}var d=document;\n"
            . "function put(id,v){var el=d.getElementById(id);if(!el||v===''||v==null){return;}el.textContent=v;var r=el.parentNode;while(r&&r.className!=='li'){r=r.parentNode;}if(r){r.removeAttribute('hidden');}}\n"
            . "SNHotspot.status({onResult:function(r){if(!r||!r.ok||!r.info){return;}var i=r.info;\n"
            . "put('sn-plan',i.category||i.plan||'');if(i.remaining_time!=null){put('sn-time',SNHotspot.formatDuration(i.remaining_time));}if(i.remaining_data!=null){put('sn-data',SNHotspot.formatBytes(i.remaining_data));}}});})();\n";
    }

    private static function loginJs(bool $cards): string
    {
        $js = "(function(){var d=document,code=d.getElementById('sn-code'),pass=d.getElementById('sn-pass'),err=d.getElementById('sn-error'),rem=d.getElementById('sn-remember'),eye=d.getElementById('sn-eye'),K='sn-login';\n"
            . "if(window.SN_MT&&SN_MT.error&&err){err.textContent=snTr(SN_MT.error);err.removeAttribute('hidden');}\n"
            . "if(eye){eye.onclick=function(){var show=pass.type==='password';pass.type=show?'text':'password';eye.className='eye'+(show?' on':'');return false;};}\n"
            . "try{var v=JSON.parse(localStorage.getItem(K)||'null');if(v&&v.u&&!code.value){code.value=v.u;pass.value=v.p||'';if(rem){rem.checked=true;}}}catch(e){}\n"
            . "function save(){try{if(rem&&rem.checked){localStorage.setItem(K,JSON.stringify({u:code.value,p:pass.value}));}else{localStorage.removeItem(K);}}catch(e){}}\n"
            . "if(rem){rem.onchange=function(){if(!rem.checked){try{localStorage.removeItem(K);}catch(e){}}};}\n"
            . "if(window.SNHotspot&&SNHotspot.auto){SNHotspot.auto({form:'#sn-form',code:'#sn-code',password:'#sn-pass',submit:'#sn-go',error:'#sn-error',onSuccess:save});}\n";
        if ($cards) {
            $js .= "var nav=d.getElementById('sn-nav'),links=nav?nav.getElementsByTagName('a'):[];\n"
                . "function view(v){d.body.className=d.body.className.replace(/ ?vc/g,'')+(v==='cards'?' vc':'');for(var i=0;i<links.length;i++){links[i].className=links[i].getAttribute('data-v')===v?'on':'';}try{window.scrollTo(0,0);}catch(e){}}\n"
                . "for(var i=0;i<links.length;i++){links[i].onclick=function(){view(this.getAttribute('data-v'));return false;};}\n"
                . "var U={'Mbps':'ميجا','Kbps':'كيلو','Gbps':'جيجا','bps':'بت'},CUR={'₪':'شيكل','$':'دولار','JD':'دينار','د.أ':'دينار'},P=['#1d8cf8','#e11d48','#10b981','#8b5cf6','#f59e0b','#0ea5e9'];\n"
                . "function clean(s){return String(s==null?'':s).replace(/[\\u2066-\\u2069\\u200e\\u200f]/g,'').replace(/^\\s+|\\s+$/g,'');}\n"
                . "function split(s){var m=/^([\\d.,]+)\\s*(.*)$/.exec(clean(s));return m?[m[1],m[2]]:null;}\n"
                . "function rgba(h,a){var n=parseInt(h.slice(1),16);return 'rgba('+(n>>16&255)+','+(n>>8&255)+','+(n&255)+','+a+')';}\n"
                . "function el(t,c,x){var e=d.createElement(t);if(c){e.className=c;}if(x!=null){e.appendChild(d.createTextNode(x));}return e;}\n"
                . "if(window.SNHotspot&&SNHotspot.info){SNHotspot.info(function(r){var box=d.getElementById('sn-cards'),T=(window.SN_CARDS&&SN_CARDS.t)||{},n=0,NO='غير محدود';\n"
                . "if(!box||!r||!r.ok||!r.categories){return;}\n"
                . "for(var i=0;i<r.categories.length&&n<12;i++){var c=r.categories[i],x=T[c.id]||{};if(x.h){continue;}\n"
                . "var col=/^#[0-9a-f]{6}$/i.test(c.color||'')?c.color:P[n%P.length],card=el('div','pc'),tile=el('div','pc-tile'),body=el('div','pc-body'),top=el('div','pc-top');\n"
                . "var sp=split(clean(c.speed).split(' / ')[0]),pr=split(c.price_text);\n"
                . "tile.style.backgroundColor=col;card.style.borderColor=rgba(col,.45);\n"
                . "if(sp){tile.appendChild(el('b','',sp[0]));tile.appendChild(el('small','',U[sp[1]]||sp[1]));}else{tile.appendChild(el('b','','∞'));tile.appendChild(el('small','','سرعة'));}\n"
                . "tile.appendChild(el('i'));\n"
                . "if(pr){tile.appendChild(el('b','',pr[0]));tile.appendChild(el('small','',CUR[pr[1]]||pr[1]));}\n"
                . "top.appendChild(el('b','pc-name',c.name));if(x.b){var bd=el('span','pc-badge',x.b);bd.style.color=col;bd.style.borderColor=rgba(col,.45);bd.style.backgroundColor=rgba(col,.08);top.appendChild(bd);}\n"
                . "body.appendChild(top);var sub=c.validity&&c.validity!==NO?'صلاحية '+c.validity:(c.time&&c.time!==NO?'مدة '+c.time:'');if(sub){var sb=el('div','pc-sub',sub);sb.style.color=col;body.appendChild(sb);}\n"
                . "var bits=[];if(c.time&&c.time!==NO){bits.push('الوقت '+c.time);}if(c.data&&c.data!==NO){bits.push('الرصيد '+c.data);}\n"
                . "body.appendChild(el('p','pc-desc',x.d||(bits.length?bits.join(' · '):'تصفح بلا حدود')));\n"
                . "card.appendChild(tile);card.appendChild(body);box.appendChild(card);n++;}\n"
                . "var em=d.getElementById('sn-cards-empty');if(em&&n){em.setAttribute('hidden','');}});}\n";
        }
        return $js . "})();\n";
    }

    // ---------------------------------------------------------------------
    // الأنماط
    // ---------------------------------------------------------------------

    private static function css(array $c): string
    {
        $f = self::FONTS[$c['font']];
        $stack = $f[1] !== '' ? '"' . $f[1] . '",' . self::STACK : '-apple-system,' . self::STACK;
        $faces = '';
        if ($f[2] !== '') {
            foreach (['arabic' => self::AR_RANGE, 'latin' => self::LAT_RANGE] as $subset => $range) {
                foreach ([400, 700] as $w) {
                    $faces .= '@font-face{font-family:"' . $f[1] . '";font-style:normal;font-weight:' . $w . ';font-display:swap;src:url("fonts/' . $f[2] . '-' . $subset . '-' . $w . '.woff2") format("woff2");unicode-range:' . $range . '}';
                }
            }
        }
        $theme = self::tokens($c['t']) + ['{FONT}' => $stack];
        $css = strtr(strtr(self::baseCss() . self::themeCss($c['t']), $theme), $c['p']);
        if ($c['bg']) {
            $url = str_replace(['"', '\\', "\n", '$'], ['%22', '%5C', '', '%24'], $c['bg']);
            $css .= '.hero{background-image:' . strtr($theme['{SHADE}'], $c['p']) . ',url("' . $url . '");background-size:cover;background-position:center}';
        }
        return $faces . self::min($css);
    }

    private static function min(string $css): string
    {
        $css = (string) preg_replace('#/\*.*?\*/#s', '', $css);
        $css = (string) preg_replace('/\s+/', ' ', $css);
        $css = (string) preg_replace('/\s*([{};:,>])\s*/', '$1', $css);
        return trim(str_replace(';}', '}', $css));
    }

    /** ألوان كل تصميم (تُكتب قيماً ثابتة في الأنماط) */
    private static function tokens(string $t): array
    {
        $light = [
            '{BG}' => '#f4f7fb', '{INK}' => '#0f172a', '{MUTED}' => '#64748b', '{LINE}' => '#e3e8ef', '{FIELD}' => '#f8fafc', '{FLINE}' => '#e2e8f0',
            '{CARD}' => '#ffffff', '{NAV}' => '#ffffff', '{HINK}' => '#ffffff', '{PILL}' => '#ffffff', '{PINK}' => '#0f172a',
            '{BTN}' => 'linear-gradient(to left,{CD},{C})', '{BTNC}' => '{C}', '{BINK}' => '{CT}', '{ACC}' => '{C}',
            '{PAY}' => 'linear-gradient(to left,#0f9f6e,#8cc63f)', '{PAYC}' => '#2fae5b', '{PAYINK}' => '#ffffff',
            '{R}' => '18px', '{SHADE}' => 'linear-gradient(180deg,rgba(0,0,0,.35),rgba(0,0,0,.15))',
            '{HERO}' => 'linear-gradient(170deg,{CD} 0%,{C} 60%,{C2} 100%)', '{HEROC}' => '{C}',
        ];
        $dark = [
            '{BG}' => '#0a0f24', '{INK}' => '#e8ecff', '{MUTED}' => '#98a1c4', '{LINE}' => 'rgba(255,255,255,.1)', '{FIELD}' => 'rgba(255,255,255,.05)', '{FLINE}' => 'rgba(255,255,255,.12)',
            '{CARD}' => 'rgba(255,255,255,.05)', '{NAV}' => '#111733', '{PILL}' => 'rgba(255,255,255,.1)', '{PINK}' => '#e8ecff',
        ];
        $themes = [
            'madix' => ['{BG}' => '#f9f8f4', '{INK}' => '#012140', '{LINE}' => '#efe6d6', '{FIELD}' => '#fdfaf3', '{FLINE}' => '#f0e2c9', '{HINK}' => '{C}',
                '{BTN}' => 'linear-gradient(180deg,#eccb91,#e2b46b)', '{BTNC}' => '#e5ba75', '{BINK}' => '#012140', '{ACC}' => '#d9a34a', '{PILL}' => 'transparent', '{PINK}' => '{C}',
                '{PAY}' => 'linear-gradient(to left,{CD},{C})', '{PAYC}' => '{C}', '{HERO}' => 'none', '{HEROC}' => 'transparent'],
            'emerald' => ['{BG}' => '#f3f7f5', '{HERO}' => 'linear-gradient(185deg,{CD} 0%,{C} 58%,#e9f4ef 100%)', '{BTN}' => 'linear-gradient(to left,{CD},#12b886)', '{ACC}' => '{C}'],
            'ocean' => ['{BG}' => '#f3f8ff', '{HERO}' => 'linear-gradient(160deg,{CD} 0%,{C} 55%,#2bb6f0 100%)', '{BTN}' => 'linear-gradient(to left,{CD},#1fa2ff)',
                '{PAY}' => 'linear-gradient(to left,#0284c7,#22d3ee)', '{PAYC}' => '#0ea5e9'],
            'midnight' => $dark + ['{HERO}' => 'radial-gradient(circle at 15% 0%,{CG} 0,rgba(10,15,36,0) 55%),radial-gradient(circle at 95% 25%,rgba(34,211,238,.3) 0,rgba(10,15,36,0) 50%),linear-gradient(180deg,#121a3a,#0a0f24)', '{HEROC}' => '#0a0f24',
                '{BTN}' => 'linear-gradient(to left,{C},#22d3ee)', '{BINK}' => '#ffffff', '{PAY}' => 'linear-gradient(to left,#16a34a,#84cc16)', '{ACC}' => '#8b9cff'],
            'royal' => ['{BG}' => '#f7f5fb', '{HERO}' => 'linear-gradient(155deg,#2a0a55 0%,{CD} 40%,{C} 75%,{C2} 100%)', '{BTN}' => 'linear-gradient(to left,{CD},{C})',
                '{PAY}' => 'linear-gradient(to left,#b7791f,#f6c453)', '{PAYC}' => '#e0a93a', '{PAYINK}' => '#2a0a55', '{ACC}' => '{C}'],
            'sunset' => ['{BG}' => '#fff7f2', '{HERO}' => 'linear-gradient(160deg,#9a3412 0%,{C} 45%,#f43f5e 100%)', '{BTN}' => 'linear-gradient(to left,#c2410c,{C},#f43f5e)', '{R}' => '20px'],
            'glass' => ['{BG}' => '#f1efff', '{CARD}' => 'rgba(255,255,255,.72)', '{FIELD}' => 'rgba(255,255,255,.85)', '{FLINE}' => 'rgba(255,255,255,.9)', '{LINE}' => 'rgba(15,23,42,.08)',
                '{NAV}' => 'rgba(255,255,255,.88)', '{HINK}' => '#1e1b4b', '{PILL}' => 'rgba(255,255,255,.7)', '{PINK}' => '#1e1b4b', '{HERO}' => 'none', '{HEROC}' => 'transparent', '{R}' => '20px'],
            'minimal' => ['{BG}' => '#ffffff', '{LINE}' => '#e5e7eb', '{FIELD}' => '#ffffff', '{FLINE}' => '#d1d5db', '{HINK}' => '#111827', '{PILL}' => '#f3f4f6', '{PINK}' => '#111827',
                '{BTN}' => '{C}', '{HERO}' => 'none', '{HEROC}' => 'transparent', '{R}' => '12px', '{PAY}' => '#111827', '{PAYC}' => '#111827'],
            'carbon' => $dark + ['{BG}' => '#0c0c0e', '{INK}' => '#f4f4f5', '{MUTED}' => '#a1a1aa', '{LINE}' => '#27272a', '{FIELD}' => '#151518', '{FLINE}' => '#2c2c31', '{CARD}' => '#141417', '{NAV}' => '#111114',
                '{PILL}' => '#1b1b1f', '{PINK}' => '#f4f4f5', '{HERO}' => 'linear-gradient(135deg,#1c1c21 0%,#0c0c0e 100%)', '{HEROC}' => '#141417', '{BTN}' => '{C}', '{BINK}' => '#0c0c0e',
                '{PAY}' => 'linear-gradient(to left,#d97706,#facc15)', '{PAYC}' => '#f59e0b', '{PAYINK}' => '#0c0c0e', '{R}' => '14px'],
            'mint' => ['{BG}' => '#eefaf6', '{HERO}' => 'linear-gradient(160deg,{C} 0%,{C2} 100%)', '{BTN}' => 'linear-gradient(to left,{CD},{C})', '{R}' => '24px'],
        ];
        return $themes[$t] + $light;
    }

    private static function baseCss(): string
    {
        return <<<'CSS'
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
html{-webkit-text-size-adjust:100%;text-size-adjust:100%}
body{min-height:100vh;font:15px/1.6 {FONT};direction:rtl;text-align:right;color:{INK};background:{BG};-webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
button,input{font:inherit;color:inherit}
img{border:0}
svg{display:inline-block;vertical-align:middle;flex:none}
[hidden]{display:none!important}
.app{position:relative;max-width:480px;margin:0 auto;min-height:100vh;overflow:hidden}
.p-login .app{padding-bottom:100px}
.hero{position:relative;overflow:hidden;padding:18px 20px 24px;color:{HINK};text-align:center;background-color:{HEROC};background-image:{HERO}}
.hero.big{padding-bottom:40px}
.deco{position:absolute;top:0;right:0;bottom:0;left:0;pointer-events:none}
.deco i{position:absolute;display:block}
.topbar{position:relative;display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;-webkit-box-align:center;-webkit-align-items:center;align-items:center;font-size:15px}
.topbar span{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center}
.topbar svg{width:20px;height:20px;margin-left:7px}
.topbar b{font-weight:800}
.tt-cards{display:none}
.brand{position:relative;margin-top:18px}
.logo{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;width:96px;height:96px;margin:0 auto 12px;border-radius:28px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.28);box-shadow:0 16px 34px -18px rgba(0,0,0,.45)}
.logo img{display:block;max-width:76px;max-height:76px}
.logo svg{width:54px;height:54px}
.logo.plain{width:auto;height:auto;min-height:72px;background:none;border:0;box-shadow:none;border-radius:0}
.logo.plain img{max-width:150px;max-height:96px}
h1{font-size:28px;font-weight:800;line-height:1.25;letter-spacing:-.2px}
.tag{font-size:14.5px;margin-top:6px;opacity:.92}
.bigic{display:block;color:inherit}
.bigic svg{width:64px;height:64px;margin-bottom:8px}
.hb-cards,#v-cards{display:none}
.vc #v-cards{display:block}
.vc .hb-home,.vc #v-home{display:none!important}
.vc .hb-cards{display:block}
.vc .tt-home{display:none}
.vc .tt-cards{display:inline}
.vc .hero.big{padding-bottom:30px}
.pill{position:relative;display:inline-block;margin-top:18px;padding:9px 18px;border-radius:999px;background:{PILL};color:{PINK};font-size:13.5px;font-weight:700;box-shadow:0 10px 24px -14px rgba(0,0,0,.35);white-space:nowrap;max-width:100%;overflow:hidden;text-overflow:ellipsis}
.pill svg{width:17px;height:17px;margin-left:5px;margin-top:-2px}
.pill .dot{display:inline-block;width:9px;height:9px;border-radius:50%;background:#22c55e;margin-left:8px;box-shadow:0 0 0 3px rgba(34,197,94,.2);vertical-align:1px}
.pill .dot.off{background:#94a3b8;box-shadow:0 0 0 3px rgba(148,163,184,.25)}
.pill .dot.bad{background:#ef4444;box-shadow:0 0 0 3px rgba(239,68,68,.22)}
.pill .sep{display:inline-block;width:1px;height:16px;background:currentColor;opacity:.2;margin:0 12px;vertical-align:-3px}
.ticker{position:relative;z-index:2;display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;margin:-22px 14px 0;padding:10px 14px;background:{CARD};border:1px solid {LINE};border-right:4px solid {ACC};border-radius:16px;box-shadow:0 14px 30px -20px rgba(15,23,42,.45)}
.tk-msg{-webkit-box-flex:1;-webkit-flex:1;flex:1;min-width:0;overflow:hidden;white-space:nowrap;font-size:13px;font-weight:700;color:{MUTED}}
.tk-msg span{display:inline-block;padding-left:100%;-webkit-animation:snTk 22s linear -9s infinite;animation:snTk 22s linear -9s infinite}
.tk-hi span{padding-left:0;-webkit-animation:none;animation:none}
.tk-msg svg{width:16px;height:16px;color:#f59e0b;margin-left:4px;margin-top:-2px}
@-webkit-keyframes snTk{from{-webkit-transform:translateX(-100%)}to{-webkit-transform:translateX(100%)}}
@keyframes snTk{from{transform:translateX(-100%)}to{transform:translateX(100%)}}
.tk-clock{-webkit-box-flex:0;-webkit-flex:none;flex:none;border-right:1px solid {LINE};padding-right:12px;margin-right:12px;text-align:left}
.tk-clock b{display:block;font-size:21px;font-weight:800;line-height:1.1;color:{INK}}
.tk-clock b small{font-size:12px;margin-left:4px;color:{ACC}}
.tk-clock small{display:block;font-size:11px;color:{MUTED};white-space:nowrap}
.body{position:relative;padding:24px 18px 10px}
.sec-title{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-flex-wrap:wrap;flex-wrap:wrap;-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;margin:4px 0 18px;font-size:21px;font-weight:800;color:{INK};white-space:nowrap}
.sec-title .ic{width:26px;height:26px;color:{ACC};margin-left:8px}
.sec-title small{font-size:13px;font-weight:500;color:{MUTED};border-right:1px solid {LINE};margin-right:12px;padding-right:12px}
.fld{position:relative;display:block;margin-bottom:14px}
.fld .ic{position:absolute;right:18px;top:50%;margin-top:-11px;width:22px;height:22px;color:{ACC};pointer-events:none}
.fld input{display:block;width:100%;height:60px;padding:0 52px;border:1.5px solid {FLINE};border-radius:{R};background:{FIELD};font-size:15px;color:{INK};outline:0;-webkit-appearance:none;appearance:none;-webkit-transition:border-color .2s,box-shadow .2s;transition:border-color .2s,box-shadow .2s}
.fld input::-webkit-input-placeholder{color:{MUTED};opacity:.85}
.fld input::placeholder{color:{MUTED};opacity:.85}
.fld input:focus{border-color:{ACC};box-shadow:0 0 0 4px {CF}}
.eye{position:absolute;left:8px;top:50%;margin-top:-22px;width:44px;height:44px;border:0;background:none;color:{ACC};cursor:pointer}
.eye svg{width:24px;height:24px}
.eye .e2,.eye.on .e1{display:none}
.eye.on .e2{display:inline-block}
.row{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;-webkit-box-align:center;-webkit-align-items:center;align-items:center;margin:4px 4px 18px;font-size:14px;color:{MUTED}}
.chk{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;cursor:pointer;color:{INK}}
.chk input{position:absolute;opacity:0;width:1px;height:1px}
.chk i{position:relative;display:inline-block;width:24px;height:24px;margin-left:9px;border:2px solid {FLINE};border-radius:7px;background:{FIELD};-webkit-transition:background .15s,border-color .15s;transition:background .15s,border-color .15s}
.chk input:checked+i{background:{ACC};border-color:{ACC}}
.chk input:checked+i:after{content:"";position:absolute;left:7px;top:3px;width:6px;height:11px;border:solid #fff;border-width:0 2.5px 2.5px 0;-webkit-transform:rotate(45deg);transform:rotate(45deg)}
.safe{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center}
.safe svg{width:20px;height:20px;color:{ACC};margin-left:6px}
.err{margin:-4px 0 14px;padding:11px 14px;border-radius:14px;background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;font-size:14px;font-weight:700;text-align:center}
.go,.pay,.btn2{position:relative;display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;width:100%;min-height:58px;padding:0 18px;border:0;border-radius:{R};font-size:17px;font-weight:800;cursor:pointer;text-align:center}
.go{color:{BINK};background-color:{BTNC};background-image:{BTN};box-shadow:0 16px 30px -18px {CG}}
.go svg,.pay svg{width:24px;height:24px;margin-right:10px}
.go .spin{display:none;width:20px;height:20px;margin-right:10px;border:2.5px solid currentColor;border-right-color:transparent;border-radius:50%;-webkit-animation:snSpin .7s linear infinite;animation:snSpin .7s linear infinite}
.go.sn-busy .spin,.go[aria-busy] .spin{display:inline-block}
.go.sn-busy svg,.go[aria-busy] svg{display:none}
@-webkit-keyframes snSpin{to{-webkit-transform:rotate(360deg)}}
@keyframes snSpin{to{transform:rotate(360deg)}}
.go:active,.pay:active,.btn2:active{-webkit-transform:scale(.985);transform:scale(.985)}
.pay{margin-top:14px;color:{PAYINK};background-color:{PAYC};background-image:{PAY};box-shadow:0 14px 26px -18px rgba(0,0,0,.45)}
.pay img{width:30px;height:30px;margin-right:10px;border-radius:8px;-o-object-fit:contain;object-fit:contain}
.btn2{margin-top:12px;min-height:52px;font-size:15px;color:{ACC};background:transparent;border:1.5px solid {FLINE}}
#sn-ads{margin-top:18px}
.foot{margin-top:30px;padding-top:22px;border-top:1.5px dashed {LINE}}
.about{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;padding:0 4px}
.logo-s{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;-webkit-box-flex:0;-webkit-flex:none;flex:none;width:72px;height:60px;margin-left:16px;padding-left:16px;border-left:1px solid {LINE};color:{ACC}}
.logo-s img{display:block;max-width:56px;max-height:56px}
.logo-s svg{width:44px;height:44px}
.about p{font-size:13px;line-height:1.8;color:{MUTED}}
.rights{margin-top:20px;text-align:center;font-size:13px;color:{MUTED};line-height:2}
.rights a{display:inline-block;margin:0 8px;color:{INK};white-space:nowrap}
.rights a svg{width:18px;height:18px;margin-left:5px;color:{ACC}}
.rights .wa svg{color:#16a34a}
.rights span{display:inline-block}
.mt{margin-top:8px;text-align:center;font-size:12px;color:{MUTED};opacity:.8}
.bnav{position:fixed;z-index:9;bottom:0;right:0;left:0;max-width:480px;margin:0 auto;display:-webkit-box;display:-webkit-flex;display:flex;padding:12px 0 14px;background:{NAV};border-radius:28px 28px 0 0;box-shadow:0 -10px 30px -12px rgba(15,23,42,.25)}
.bnav a{-webkit-box-flex:1;-webkit-flex:1;flex:1;display:block;text-align:center;font-size:14px;font-weight:800;color:{MUTED}}
.bnav a svg{display:block;width:30px;height:30px;margin:0 auto 3px}
.bnav a.on{color:{ACC}}
#sn-cards{margin-top:4px}
.pc{display:-webkit-box;display:-webkit-flex;display:flex;margin-bottom:16px;border:1.5px solid {LINE};border-radius:22px;overflow:hidden;background:{CARD};box-shadow:0 14px 28px -22px rgba(15,23,42,.5)}
.pc-tile{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-orient:vertical;-webkit-flex-direction:column;flex-direction:column;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;-webkit-box-flex:0;-webkit-flex:none;flex:none;width:31%;padding:16px 6px;text-align:center;color:#fff;background-image:radial-gradient(rgba(255,255,255,.22) 1px,rgba(255,255,255,0) 1.6px);background-size:11px 11px}
.pc-tile b{display:block;font-size:32px;font-weight:800;line-height:1}
.pc-tile small{display:block;font-size:13.5px;font-weight:800;margin-top:2px}
.pc-tile i{display:block;width:56%;height:1.5px;margin:12px auto;background:rgba(255,255,255,.45)}
.pc-body{-webkit-box-flex:1;-webkit-flex:1;flex:1;min-width:0;padding:16px}
.pc-top{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;-webkit-box-align:start;-webkit-align-items:flex-start;align-items:flex-start}
.pc-name{font-size:17.5px;font-weight:800;color:{INK};line-height:1.35}
.pc-badge{-webkit-box-flex:0;-webkit-flex:none;flex:none;margin-right:6px;padding:2px 10px;border:1px solid;border-radius:999px;font-size:11.5px;font-weight:800;white-space:nowrap}
.pc-sub{margin-top:3px;font-size:13.5px;font-weight:800}
.pc-desc{margin-top:8px;font-size:13px;line-height:1.75;color:{MUTED}}
.empty{padding:30px 10px;text-align:center;color:{MUTED}}
.page{padding-top:30px}
.ring{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;width:112px;height:112px;margin:0 auto 18px;border:2px dashed {CL2};border-radius:50%;background:{CARD};color:{ACC};box-shadow:0 0 0 12px {CS}}
.ring svg{width:46px;height:46px}
.ring.bye{color:#f59e0b;border-color:#fcd9a8;box-shadow:0 0 0 12px rgba(245,158,11,.08)}
.ring.warn{color:#ef4444;border-color:#fecaca;box-shadow:0 0 0 12px rgba(239,68,68,.07)}
h2{font-size:24px;font-weight:800;text-align:center;color:{INK};line-height:1.35}
.sub{margin-top:6px;text-align:center;font-size:14.5px;color:{MUTED}}
.msg{font-size:16px;font-weight:700;color:{INK}}
.list{margin-top:22px;border:1px solid {LINE};border-radius:22px;background:{CARD};overflow:hidden}
.li{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;-webkit-box-align:center;-webkit-align-items:center;align-items:center;padding:15px 18px;border-bottom:1px solid {LINE}}
.li:last-child{border-bottom:0}
.li>span{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-box-align:center;-webkit-align-items:center;align-items:center;font-size:14.5px;font-weight:700;color:{MUTED}}
.li>span svg{width:22px;height:22px;margin-left:10px;color:{ACC}}
.li>b{font-size:15.5px;font-weight:800;color:{INK};text-align:left;margin-right:12px;word-break:break-all}
.count{margin-top:16px;padding:16px 18px;border:1px solid {LINE};border-radius:20px;background:{CARD}}
.ct{display:-webkit-box;display:-webkit-flex;display:flex;-webkit-flex-wrap:wrap;flex-wrap:wrap;-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;font-size:14px;font-weight:800;color:{INK}}
.ct span{margin-left:10px}
.ct b{font-weight:700;color:{MUTED};white-space:nowrap}
.bar{height:10px;margin-top:12px;border-radius:99px;background:{LINE};overflow:hidden}
.bar i{display:block;height:100%;border-radius:99px;background-color:{BTNC};background-image:{BTN};-webkit-transform-origin:100% 50%;transform-origin:100% 50%;-webkit-animation:snBar 5s linear forwards;animation:snBar 5s linear forwards}
@-webkit-keyframes snBar{from{-webkit-transform:scaleX(1)}to{-webkit-transform:scaleX(0)}}
@keyframes snBar{from{transform:scaleX(1)}to{transform:scaleX(0)}}
.page .go{margin-top:22px}
.page .foot{border-top:0;padding-top:0;margin-top:34px}
@media (max-width:359px){h1{font-size:24px}.sec-title{font-size:18px}.sec-title small{display:none}.pill{font-size:12px;padding:8px 12px}.pc-tile b{font-size:26px}.li{padding:13px 14px}}
@media (prefers-reduced-motion:reduce){.tk-msg span,.bar i{-webkit-animation:none;animation:none}}
CSS;
    }

    /** زخرفة كل تصميم وما يختلف به عن البنية المشتركة */
    private static function themeCss(string $t): string
    {
        $tri = "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='220' height='220' viewBox='0 0 220 220'%3E%3Cg fill='none' stroke='%23fff' stroke-opacity='.28'%3E%3Cpath d='M20 200 110 30l90 170z'/%3E%3Cpath d='M70 200 140 70l60 130z'/%3E%3Cpath d='M150 40l40 70h-80z'/%3E%3C/g%3E%3Cg fill='%23fff' fill-opacity='.08'%3E%3Cpath d='M110 30l60 110H50z'/%3E%3Cpath d='M180 120l30 55h-60z'/%3E%3C/g%3E%3C/svg%3E\")";
        $wave = "url(\"data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 480 40' preserveAspectRatio='none'%3E%3Cpath fill='%23f3f8ff' d='M0 24c60-20 120-20 180 0s120 20 180 0 90-14 120-6v22H0z'/%3E%3C/svg%3E\")";
        $dots = 'radial-gradient(rgba(255,255,255,.18) 1px,rgba(255,255,255,0) 1.6px)';
        $css = [
            'madix' => <<<CSS
.hero{padding-top:14px}
.deco .d1{top:-60px;left:-70px;width:200px;height:200px;border-radius:50%;background:radial-gradient(circle at 35% 35%,#ffffff 0,#f6ecd9 45%,#ead9b8 100%);opacity:.85}
.deco .d2{top:70px;right:-50px;width:120px;height:120px;border-radius:50%;background:radial-gradient(circle at 35% 35%,#ffffff 0,#f4e9d4 55%,#e7d4af 100%);opacity:.8}
.topbar{font-size:13.5px;color:{MUTED}}
.topbar b{font-weight:700}
.logo{background:#fff;border:1px solid #f0e2c9;color:{C};box-shadow:0 18px 36px -22px rgba(1,33,64,.45)}
h1{color:{C};font-size:30px}
.tag{color:#b98a3e;font-weight:700;letter-spacing:.3px}
.pill{margin-top:12px;padding:6px 14px;background:#fff;border:1px solid #f0e2c9;color:{C};box-shadow:none}
.ticker{margin-top:16px;border-right-color:#e5ba75}
.sec-title .ic,.safe svg{color:#e0ad5a}
.fld input:focus{border-color:#e0ad5a;box-shadow:0 0 0 4px rgba(229,186,117,.22)}
.chk input:checked+i{background:#e5ba75;border-color:#e5ba75}
.chk input:checked+i:after{border-color:#012140}
.go{box-shadow:0 16px 30px -16px rgba(212,160,72,.7)}
.bnav a.on{color:{C}}
.ring{border-color:#ecd8b2;color:#d9a34a;box-shadow:0 0 0 12px rgba(229,186,117,.1)}
CSS,
            'emerald' => <<<CSS
.hero{background-position:0 0}
.deco .d1{top:0;left:-20px;width:240px;height:240px;background:{$tri} no-repeat;opacity:.95}
.deco .d2{top:-40px;right:-60px;width:260px;height:180px;border-radius:50%;background:radial-gradient(ellipse at center,rgba(255,255,255,.22) 0,rgba(255,255,255,0) 70%)}
.deco .d3{top:60px;left:30%;width:8px;height:8px;background:#6ee7b7;-webkit-transform:rotate(45deg);transform:rotate(45deg);opacity:.8}
.logo{background:rgba(255,255,255,.14)}
.p-login .pill{color:{CD}}
.pill .dot{background:#22c55e}
CSS,
            'ocean' => <<<CSS
.hero{padding-bottom:46px}
.hero.big{padding-bottom:58px}
.hero:after{content:"";position:absolute;left:0;right:0;bottom:-1px;height:34px;background:{$wave} no-repeat;background-size:100% 100%}
.deco .d1{top:-30px;left:-30px;width:180px;height:180px;background-image:{$dots};background-size:14px 14px;border-radius:50%;opacity:.9}
.deco .d2{bottom:40px;right:-40px;width:150px;height:150px;border-radius:50%;border:22px solid rgba(255,255,255,.08)}
.ticker{margin-top:-30px}
CSS,
            'midnight' => <<<CSS
.hero{border-bottom:1px solid rgba(255,255,255,.06)}
.deco .d1{top:24px;left:28px;width:4px;height:4px;border-radius:50%;background:#fff;box-shadow:40px 30px 0 #c7d2fe,120px 10px 0 #a5f3fc,220px 50px 0 #fff,300px 18px 0 #c7d2fe,80px 90px 0 #fff,260px 110px 0 #a5f3fc;opacity:.7}
.logo{background:rgba(255,255,255,.06);border-color:rgba(255,255,255,.14);color:#c7d2fe;box-shadow:0 0 0 6px rgba(99,102,241,.12),0 20px 40px -20px rgba(0,0,0,.8)}
.ticker,.list,.count,.pc{box-shadow:none}
.fld input:focus{box-shadow:0 0 0 4px rgba(99,102,241,.25)}
.go{box-shadow:0 14px 34px -14px rgba(34,211,238,.55)}
.ring{background:rgba(255,255,255,.04);border-color:rgba(139,156,255,.45);box-shadow:0 0 0 12px rgba(99,102,241,.08)}
.err{background:rgba(239,68,68,.12);border-color:rgba(239,68,68,.3);color:#fecaca}
.bnav{box-shadow:0 -10px 30px -10px rgba(0,0,0,.6)}
.pc-tile{opacity:.92}
CSS,
            'royal' => <<<CSS
.deco .d1{top:-80px;right:-40px;width:340px;height:340px;background:repeating-linear-gradient(115deg,rgba(255,255,255,.07) 0,rgba(255,255,255,.07) 2px,rgba(255,255,255,0) 2px,rgba(255,255,255,0) 26px);border-radius:50%}
.deco .d2{top:40px;left:24px;width:10px;height:10px;background:#f6c453;-webkit-transform:rotate(45deg);transform:rotate(45deg);box-shadow:250px 70px 0 -2px #f6c453,90px 120px 0 -3px #fde68a}
.logo{border-color:rgba(246,196,83,.55);box-shadow:0 0 0 5px rgba(246,196,83,.12),0 20px 40px -22px rgba(0,0,0,.6)}
.tag{color:#fde68a}
.ticker{border-right-color:#e0a93a}
.pc-badge{font-weight:800}
CSS,
            'sunset' => <<<CSS
.hero{border-radius:0 0 34px 34px;padding-bottom:30px}
.hero.big{padding-bottom:46px}
.deco .d1{top:-70px;left:-50px;width:220px;height:220px;border-radius:50%;background:rgba(255,255,255,.1)}
.deco .d2{bottom:-90px;right:-40px;width:240px;height:240px;border-radius:50%;background:rgba(255,255,255,.08)}
.deco .d3{top:30px;right:38%;width:90px;height:90px;border-radius:50%;background:radial-gradient(circle,#fde68a 0,rgba(253,230,138,0) 70%);opacity:.7}
.ticker{border-right-color:#fb923c}
.go{box-shadow:0 16px 30px -16px rgba(234,88,12,.6)}
CSS,
            'glass' => <<<CSS
.sec-title{font-size:19px}
.sec-title small{font-size:12px;margin-right:10px;padding-right:10px}
body{background-color:#f1efff;background-image:radial-gradient(circle at 10% 8%,#fbcfe8 0,rgba(251,207,232,0) 42%),radial-gradient(circle at 92% 18%,#bfdbfe 0,rgba(191,219,254,0) 45%),radial-gradient(circle at 50% 100%,#ddd6fe 0,rgba(221,214,254,0) 55%);background-attachment:fixed}
.hero{padding-bottom:20px}
.logo{background:rgba(255,255,255,.7);border-color:#fff;color:{C};box-shadow:0 16px 34px -20px rgba(79,70,229,.5)}
h1{color:#1e1b4b}
.tag{color:#6b6aa8}
.pill{border:1px solid rgba(255,255,255,.9);box-shadow:none}
.body{margin:14px 12px 0;padding:22px 16px 12px;background:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.85);border-radius:28px;-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px);box-shadow:0 24px 50px -34px rgba(30,27,75,.5)}
.ticker{margin-top:8px;-webkit-backdrop-filter:blur(10px);backdrop-filter:blur(10px)}
.bnav{-webkit-backdrop-filter:blur(14px);backdrop-filter:blur(14px)}
.foot{border-top-color:rgba(79,70,229,.15)}
CSS,
            'minimal' => <<<CSS
.hero{border-bottom:1px solid #f1f5f9}
.topbar{font-size:14px;color:#6b7280}
.logo{background:#f9fafb;border:1px solid #e5e7eb;color:{C};box-shadow:none;border-radius:22px}
h1{color:#111827}
.tag{color:#6b7280}
.pill{margin-top:14px;box-shadow:none;font-weight:600}
.ticker{margin-top:16px;box-shadow:none;border-right-width:3px}
.go{box-shadow:none}
.list,.count,.pc{box-shadow:none}
.bnav{border-top:1px solid #e5e7eb;box-shadow:none;border-radius:0}
.pc{border-radius:14px}
.ring{box-shadow:none;border-style:solid;border-color:#e5e7eb}
CSS,
            'carbon' => <<<CSS
body{background-image:repeating-linear-gradient(135deg,rgba(255,255,255,.018) 0,rgba(255,255,255,.018) 2px,rgba(255,255,255,0) 2px,rgba(255,255,255,0) 14px)}
.hero{border-bottom:2px solid {C}}
.deco .d1{top:-60px;left:-60px;width:220px;height:220px;border-radius:50%;background:radial-gradient(circle,{CA} 0,rgba(0,0,0,0) 70%)}
.deco .d2{bottom:16px;right:-30px;width:180px;height:4px;background:{C};-webkit-transform:rotate(-12deg);transform:rotate(-12deg);opacity:.5;box-shadow:0 14px 0 rgba(255,255,255,.08)}
.logo{background:#141417;border-color:#2c2c31;color:{C};box-shadow:0 0 0 1px {CA},0 20px 40px -20px rgba(0,0,0,.9)}
h1{letter-spacing:.2px}
.pill{border:1px solid #2c2c31;box-shadow:none}
.ticker,.list,.count,.pc{box-shadow:none}
.go{box-shadow:0 12px 30px -14px {CG}}
.ring{background:#141417;border-color:{CA};box-shadow:0 0 0 12px rgba(255,255,255,.02)}
.err{background:rgba(239,68,68,.12);border-color:rgba(239,68,68,.3);color:#fecaca}
.chk input:checked+i:after{border-color:#0c0c0e}
CSS,
            'mint' => <<<CSS
.hero{border-radius:0 0 40px 40px}
.hero.big{padding-bottom:46px}
.deco .d1{top:22px;left:18px;width:58px;height:58px;border-radius:50%;background:rgba(255,255,255,.16);box-shadow:260px 50px 0 -14px rgba(255,255,255,.14),70px 140px 0 -20px rgba(255,255,255,.12)}
.deco .d2{bottom:-40px;left:30%;width:160px;height:160px;border-radius:50%;background:rgba(255,255,255,.08)}
.logo{border-radius:32px}
.pill{color:{CD}}
.ticker{border-right-color:{C2}}
CSS,
        ];
        return $css[$t] ?? '';
    }
}
