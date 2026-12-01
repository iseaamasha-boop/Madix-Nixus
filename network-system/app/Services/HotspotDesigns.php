<?php

declare(strict_types=1);

namespace App\Services;

/**
 * الأنماط الثمانية بعد «ماديكس» و«الماسة»: لكل نمط هيكل مختلف لصفحاته الخمس (الرأس، ترتيب العناصر، شكل النموذج،
 * عرض الباقات، طريقة التنقل، وصفحات ما بعد الدخول)، لا ألوان فقط:
 *  - ocean    بطاقة عائمة فوق بحر متدرّج، والتبويبات داخل البطاقة
 *  - midnight ليل ونيون: الشعار في حلقات متوهجة، وساعة رقمية، ولوحات داكنة، وإحصاءات مربعات
 *  - royal    التاج الملكي: لافتة منحنية، والشعار في إطار ذهبي، والباقات عمودان، وشريط تنقل عائم
 *  - sunset   تذكرة الغروب: سماء وجبال، والنموذج تذكرة مثقّبة، والباقات قسائم، وختم في صفحات الحالة
 *  - glass    زجاج الشفق: ألوان شفق خلف لوحات زجاجية، وشريط تنقل زجاجي عائم
 *  - minimal  ورق بسيط: طباعة كبيرة وخطوط رفيعة، وحقول بسطر سفلي، والباقات قائمة أسعار
 *  - carbon   لوحة تقنية: شبكة وكربون، وإطار بزوايا، وزر مائل، ومؤشر إشارة
 *  - mint     تطبيق منعش: تحية، وبطاقة ملوّنة، واختصارات سريعة، وشريط سفلي
 *
 * القيود نفسها في كل الأنماط: سكربتات ES5، وأنماط لمتصفحات أندرويد القديمة (بلا متغيرات CSS ولا gap ولا calc،
 * وبادئات -webkit تولّدها self::expand())، وكل نص من صاحب الشبكة يمر بـ HotspotPage::h()، والمعرّفات التي تربطها
 * مكتبة النظام ثابتة (#sn-form و#sn-code و#sn-pass و#sn-go و#sn-error و#sn-cards و#sn-nav...).
 */
final class HotspotDesigns
{
    public const KEYS = ['ocean', 'midnight', 'royal', 'sunset', 'glass', 'minimal', 'carbon', 'mint'];

    /** لون شريط المتصفح لكل نمط */
    private const THEME_COLOR = [
        'ocean' => '{CD}', 'midnight' => '#070b1a', 'royal' => '#1b0a38', 'sunset' => '{CD}',
        'glass' => '#eef0fb', 'minimal' => '#ffffff', 'carbon' => '#09090b', 'mint' => '#eef8f4',
    ];

    /** صورة الخلفية التي يرفعها صاحب الشبكة: أين تظهر في كل نمط ({URL}) */
    private const BG = [
        'ocean'    => '.sea{background-image:linear-gradient(160deg,rgba(0,0,0,.5),rgba(0,0,0,.18)),url("{URL}");background-size:cover;background-position:center}',
        'midnight' => '.night{background-image:linear-gradient(180deg,rgba(7,11,26,.55) 0,#070b1a 460px),url("{URL}");background-size:100% auto;background-repeat:no-repeat;background-position:top center}',
        'royal'    => '.banner{background-image:linear-gradient(150deg,rgba(27,10,56,.8),rgba(27,10,56,.35)),url("{URL}");background-size:cover;background-position:center}',
        'sunset'   => '.sky{background-image:linear-gradient(180deg,rgba(67,20,7,.55),rgba(67,20,7,.12)),url("{URL}");background-size:cover;background-position:center}',
        'glass'    => '.aurora{background-image:url("{URL}");background-size:cover;background-position:center}',
        'minimal'  => '.mast{margin:0 -22px;padding:20px 22px 30px;background-image:linear-gradient(180deg,rgba(0,0,0,.62),rgba(0,0,0,.36)),url("{URL}");background-size:cover;background-position:center}.mast h1,.mast .brand,.mast .tag,.mast .over,.mast #sn-clock,.mast #sn-date{color:#fff}.mast .logo{background:#fff;color:#111}@media (max-width:359px){.mast{margin:0 -16px;padding:20px 16px 26px}}',
        'carbon'   => '.grid{background-image:linear-gradient(180deg,rgba(9,9,11,.55),#09090b 440px),url("{URL}");background-size:cover;background-position:center}',
        'mint'     => '.hero{background-image:linear-gradient(135deg,rgba(0,0,0,.45),rgba(0,0,0,.12)),url("{URL}");background-size:cover;background-position:center}',
    ];

    /** صفحات النمط: [اسم الملف => HTML] */
    public static function pages(array $c): array
    {
        return [
            'login.html'  => self::login($c),
            'alogin.html' => self::info($c, 'alogin'),
            'status.html' => self::info($c, 'status'),
            'logout.html' => self::info($c, 'logout'),
            'error.html'  => self::info($c, 'error'),
        ];
    }

    // ---------------------------------------------------------------------
    // الصفحات
    // ---------------------------------------------------------------------

    private static function login(array $c): string
    {
        $body = match ($c['t']) {
            'ocean'    => self::oceanLogin($c),
            'midnight' => self::midnightLogin($c),
            'royal'    => self::royalLogin($c),
            'sunset'   => self::sunsetLogin($c),
            'glass'    => self::glassLogin($c),
            'minimal'  => self::minimalLogin($c),
            'carbon'   => self::carbonLogin($c),
            default    => self::mintLogin($c),
        };
        return self::head($c, 'login') . $body
            . HotspotThemes::mtScript(['linkLogin', 'linkOrig', 'chapId', 'chapChallenge', 'mac', 'ip', 'error'])
            . HotspotThemes::sdkTags($c)
            . "<script>\n" . HotspotPage::translateJs() . HotspotThemes::clockJs()
            . 'var SN_CARDS=' . HotspotPage::js(['t' => (object) $c['cardTexts']]) . ";\n"
            . HotspotThemes::loginJs($c['cards'], true)
            . "</script>\n</body>\n</html>\n";
    }

    /** بعد الدخول، والحالة، والخروج، والخطأ: المحتوى واحد والإطار من النمط */
    private static function info(array $c, string $page): string
    {
        $p = self::parts($c, $page);
        $body = match ($c['t']) {
            'ocean'    => self::oceanFrame($c, $p),
            'midnight' => self::midnightFrame($c, $p),
            'royal'    => self::royalFrame($c, $p),
            'sunset'   => self::sunsetFrame($c, $p),
            'glass'    => self::glassFrame($c, $p),
            'minimal'  => self::minimalFrame($c, $p),
            'carbon'   => self::carbonFrame($c, $p),
            default    => self::mintFrame($c, $p),
        };
        return self::head($c, $page, $p['meta']) . $body . $p['js'] . "</body>\n</html>\n";
    }

    /** أجزاء صفحات ما بعد الدخول (المتغيرات والمعرّفات كما في التصميمين الأصليين) */
    private static function parts(array $c, string $page): array
    {
        $T = HotspotThemes::class;
        $plan = $T::row('card', 'الباقة', '<span id="sn-plan"></span>', true);
        $data = $T::row('download', 'الرصيد المتبقي', '<span id="sn-data"></span>', true);
        $p = ['tone' => '', 'sub' => '', 'rows' => '', 'after' => '', 'ads' => '', 'meta' => ''];
        switch ($page) {
            case 'alogin':
                return [
                    'icon' => 'check', 'tone' => 'ok', 'title' => 'تم الدخول بنجاح',
                    'sub' => '<p class="sub">أهلاً بك! تم تفعيل حسابك وجاري تحضير جلستك.</p>',
                    'rows' => $T::row('user', 'اسم المستخدم / البطاقة', '$(username)')
                        . $T::row('clock', 'وقت الدخول', '<span id="sn-now">—</span>')
                        . $plan . $T::row('timer', 'الوقت المتبقي', '<span id="sn-time"></span>', true) . $data,
                    'after' => '<div class="count"><div class="ct"><span>جاري توجيهك لصفحة الخدمة...</span><b id="sn-left">متبقي 5 ثوانٍ</b></div><div class="bar"><i id="sn-bar"></i></div></div>' . "\n",
                    'go' => '<a class="go" href="$(link-redirect)" id="sn-now-go"><span>متابعة التصفح الآن</span>' . $T::icon('chevron') . "</a>\n",
                    'ads' => '',
                    'meta' => "<meta http-equiv=\"refresh\" content=\"6; url=$(link-redirect)\">\n",
                    'js' => $T::mtScript(['username', 'mac']) . $T::sdkTags($c)
                        . "<script>\n" . $T::clockJs() . $T::systemJs() . self::countdownJs() . "</script>\n",
                ];
            case 'status':
                return [
                    'icon' => 'trend', 'title' => 'تفاصيل اتصالك',
                    'sub' => '<p class="sub">إحصائيات جلستك الحالية والبيانات المستهلكة.</p>',
                    'rows' => $T::row('user', 'اسم المستخدم', '$(username)') . $plan
                        . $T::row('timer', 'الوقت المتبقي', '<span id="sn-time">$(if session-time-left)$(session-time-left)$(else)—$(endif)</span>')
                        . $data
                        . $T::row('clock', 'مدة الاتصال', '<span data-secs="$(uptime-secs)">$(uptime)</span>')
                        . $T::row('download', 'التحميل', '<span data-bytes="$(bytes-out)">$(bytes-out-nice)</span>')
                        . $T::row('upload', 'الرفع', '<span data-bytes="$(bytes-in)">$(bytes-in-nice)</span>')
                        . $T::row('globe', 'عنوان IP', '$(ip)')
                        . $T::row('mac', 'عنوان MAC', '$(mac)'),
                    'go' => '<a class="go" href="$(link-logout)?erase-cookie=on"><span>تسجيل الخروج وقطع الاتصال</span>' . $T::icon('power') . "</a>\n",
                    'ads' => $c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '',
                    'meta' => "$(if refresh-timeout)<meta http-equiv=\"refresh\" content=\"$(refresh-timeout-secs)\">$(endif)\n",
                    'js' => $T::mtScript(['username', 'mac']) . $T::sdkTags($c)
                        . "<script>\n" . $T::clockJs() . $T::numbersJs() . $T::systemJs() . "</script>\n",
                ] + $p;
            case 'logout':
                return [
                    'icon' => 'logout', 'tone' => 'bye', 'title' => 'تم تسجيل الخروج',
                    'sub' => '<p class="sub">ملخص استهلاك جلستك السابقة، ورصيدك محفوظ.</p>',
                    'rows' => $T::row('user', 'اسم المستخدم / البطاقة', '$(username)')
                        . $T::row('clock', 'مدة الجلسة', '<span data-secs="$(uptime-secs)">$(uptime)</span>')
                        . $T::row('download', 'التحميل', '<span data-bytes="$(bytes-out)">$(bytes-out-nice)</span>')
                        . $T::row('upload', 'الرفع', '<span data-bytes="$(bytes-in)">$(bytes-in-nice)</span>'),
                    'go' => '<a class="go" href="$(link-login)"><span>تسجيل الدخول مجدداً</span>' . $T::icon('login') . "</a>\n",
                    'js' => $T::sdkTags($c) . "<script>\n" . $T::clockJs() . $T::numbersJs() . "</script>\n",
                ] + $p;
            default:
                return [
                    'icon' => 'alert', 'tone' => 'warn', 'title' => 'تعذّر الاتصال',
                    'sub' => '<p class="sub msg" id="sn-msg">$(error)</p>',
                    'go' => '<a class="go" href="$(link-login-only)"><span>رجوع لصفحة الدخول</span>' . $T::icon('chevron') . "</a>\n",
                    'js' => $T::mtScript(['error']) . "<script>\n" . HotspotPage::translateJs() . $T::clockJs()
                        . "(function(){var m=document.getElementById('sn-msg');if(m&&window.SN_MT&&SN_MT.error){m.textContent=snTr(SN_MT.error);}})();\n"
                        . "</script>\n",
                ] + $p;
        }
    }

    /** عدّاد التحويل بعد الدخول (5 ثوانٍ) ووقت الدخول */
    private static function countdownJs(): string
    {
        return "(function(){var d=document,n=new Date(),h=n.getHours(),m=n.getMinutes(),el=d.getElementById('sn-now');\n"
            . "if(el){el.textContent=(h%12||12)+':'+(m<10?'0':'')+m+' '+(h>=12?'PM':'AM');}\n"
            . "var left=5,lt=d.getElementById('sn-left'),go=d.getElementById('sn-now-go');\n"
            . "var t=setInterval(function(){left--;if(lt){lt.textContent=left>2?'متبقي '+left+' ثوانٍ':(left===2?'متبقي ثانيتان':(left===1?'متبقي ثانية واحدة':'لحظة...'));}if(left<=0){clearInterval(t);if(go&&go.href){location.href=go.href;}}},1000);\n"
            . "})();\n";
    }

    private static function head(array $c, string $page, string $extra = ''): string
    {
        return "<!DOCTYPE html>\n<html lang=\"ar\" dir=\"rtl\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">\n"
            . "<meta http-equiv=\"pragma\" content=\"no-cache\">\n<meta http-equiv=\"expires\" content=\"-1\">\n"
            . '<meta name="theme-color" content="' . HotspotPage::h(strtr(self::THEME_COLOR[$c['t']], $c['p'])) . "\">\n" . $extra
            . '<title>' . HotspotPage::h($c['name']) . "</title>\n<style>" . self::css($c) . "</style>\n</head>\n"
            . '<body class="t-' . $c['t'] . ' p-' . $page . "\">\n";
    }

    // ---------------------------------------------------------------------
    // أجزاء مشتركة
    // ---------------------------------------------------------------------

    private static function h(string $s): string
    {
        return HotspotPage::h($s);
    }

    private static function ic(string $name, string $cls = ''): string
    {
        return HotspotThemes::icon($name, $cls);
    }

    private static function name(array $c): string
    {
        return self::h($c['name']);
    }

    private static function short(array $c): string
    {
        return self::h(HotspotThemes::short($c['name']));
    }

    private static function tag(array $c, string $fallback = ''): string
    {
        $t = $c['tagline'] !== '' ? $c['tagline'] : $fallback;
        return $t !== '' ? '<p class="tag">' . self::h($t) . '</p>' : '';
    }

    private static function clock(): string
    {
        return '<span class="clk"><b id="sn-clock" dir="ltr">--:--</b><small id="sn-date"></small></span>';
    }

    private static function tick(array $c): string
    {
        $msg = $c['ticker'] !== ''
            ? '<div class="tk-msg"><span>' . self::ic('bolt') . self::h($c['ticker']) . '</span></div>'
            : '<div class="tk-msg tk-hi"><span>' . self::ic('bolt') . 'أهلاً بك في ' . self::name($c) . '</span></div>';
        return '<div class="tick">' . $msg . "</div>\n";
    }

    /** شريط التنقل بين الدخول والباقات (#sn-nav)، بشكل يحدده كل نمط */
    private static function nav(array $c, string $cls, array $labels, array $icons): string
    {
        if (!$c['cards']) {
            return '';
        }
        return '<nav class="' . $cls . '" id="sn-nav"><a href="#" class="on" data-v="home">' . self::ic($icons[0]) . '<span>' . $labels[0] . '</span></a>'
            . '<a href="#" data-v="cards">' . self::ic($icons[1]) . '<span>' . $labels[1] . "</span></a></nav>\n";
    }

    /** نموذج الدخول بالمعرّفات التي تربطها مكتبة النظام؛ labels: عنوان فوق كل حقل */
    private static function form(array $c, array $o): string
    {
        $lbl = !empty($o['labels']);
        return "<form name=\"login\" id=\"sn-form\" action=\"$(link-login-only)\" method=\"post\" autocomplete=\"off\" novalidate>\n"
            . "<input type=\"hidden\" name=\"dst\" value=\"$(link-orig)\"><input type=\"hidden\" name=\"popup\" value=\"true\">\n"
            . '<div class="err" id="sn-error" role="alert" hidden></div>' . "\n"
            . '<label class="fld">' . ($lbl ? '<span class="lbl">اسم المستخدم / رقم البطاقة</span>' : '') . '<span class="box">' . self::ic('user', 'ic')
            . '<input id="sn-code" name="username" type="text" dir="auto" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="' . ($o['ph1'] ?? 'اسم المستخدم أو رقم البطاقة') . '"></span></label>' . "\n"
            . '<label class="fld" id="sn-pass-row">' . ($lbl ? '<span class="lbl">كلمة المرور</span>' : '') . '<span class="box">' . self::ic('lock', 'ic')
            . '<input id="sn-pass" name="password" type="password" dir="auto" autocomplete="off" placeholder="' . ($o['ph2'] ?? 'كلمة المرور') . '">'
            . '<button type="button" class="eye" id="sn-eye" aria-label="إظهار كلمة المرور">' . self::ic('eye-off', 'e1') . self::ic('eye', 'e2') . '</button></span></label>' . "\n"
            . '<div class="row"><label class="chk"><input type="checkbox" id="sn-remember"><i></i><span>حفظ بيانات الدخول</span></label>'
            . '<span class="safe">' . self::ic('shield') . 'اتصال آمن</span></div>' . "\n"
            . '<button class="go" id="sn-go" type="submit"><span>' . $o['go'] . '</span>' . self::ic($o['icon']) . '<i class="spin" aria-hidden="true"></i></button>' . "\n"
            . "$(if trial == 'yes')<a class=\"btn2\" href=\"$(link-login-only)?dst=$(link-orig-esc)&amp;username=T-$(mac-esc)\">تجربة مجانية</a>$(endif)\n"
            . HotspotThemes::payButton($c)
            . "</form>\n";
    }

    private static function cards(array $c, string $head): string
    {
        if (!$c['cards']) {
            return '';
        }
        return '<section id="v-cards">' . $head . '<div id="sn-cards"></div><p class="empty" id="sn-cards-empty">لا توجد بطاقات معروضة حالياً.</p></section>' . "\n";
    }

    private static function ads(array $c): string
    {
        return $c['ads'] ? "<div id=\"sn-ads\"></div>\n" : '';
    }

    /** العنوان والوصف والصفوف وما بعدها (العدّاد والأزرار والإعلانات) */
    private static function content(array $p, string $list): string
    {
        return '<h2>' . $p['title'] . "</h2>\n" . $p['sub'] . "\n"
            . ($p['rows'] !== '' ? '<div class="' . $list . '">' . "\n" . $p['rows'] . "</div>\n" : '')
            . $p['after'] . $p['go'] . $p['ads'];
    }

    // ---------------------------------------------------------------------
    // 1) بحري: بطاقة عائمة
    // ---------------------------------------------------------------------

    private static function oceanSea(): string
    {
        return '<div class="sea" aria-hidden="true"><i class="o1"></i><i class="o2"></i><i class="w1"></i><i class="w2"></i><i class="w3"></i></div>' . "\n";
    }

    private static function oceanTop(array $c): string
    {
        return '<header class="top"><div class="who">' . HotspotThemes::logo($c, 'logo') . '<div class="nm"><h1>' . self::name($c) . '</h1>' . self::tag($c) . '</div></div>'
            . self::clock() . "</header>\n";
    }

    private static function oceanLogin(array $c): string
    {
        return '<div class="app">' . "\n" . self::oceanSea() . self::oceanTop($c) . self::tick($c)
            . '<main class="sheet">' . "\n" . self::nav($c, 'seg', ['تسجيل الدخول', 'البطاقات'], ['login', 'card'])
            . '<section id="v-home"><h2 class="st">أهلاً بك</h2><p class="ss">أدخل بيانات بطاقتك وابدأ التصفح فوراً</p>' . "\n"
            . self::form($c, ['go' => 'اتصل الآن', 'icon' => 'login']) . self::ads($c) . "</section>\n"
            . self::cards($c, '<h2 class="st">البطاقات المتاحة</h2><p class="ss">اختر الباقة المناسبة لاستخدامك</p>')
            . "</main>\n" . HotspotThemes::foot($c, true) . "</div>\n";
    }

    private static function oceanFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::oceanSea() . self::oceanTop($c)
            . '<main class="sheet info">' . "\n" . '<div class="badge ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . self::content($p, 'list') . "</main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 2) ليلي: نيون وحلقات متوهجة
    // ---------------------------------------------------------------------

    private static function night(): string
    {
        return '<div class="night" aria-hidden="true"><i class="g1"></i><i class="s1"></i><i class="s2"></i></div>' . "\n";
    }

    private static function midnightLogin(array $c): string
    {
        return '<div class="app">' . "\n" . self::night()
            . '<header class="orbit"><div class="halo"><i class="r1"></i><i class="r2"></i><i class="r3"></i>' . HotspotThemes::logo($c, 'logo') . '</div>'
            . '<h1>' . self::name($c) . '</h1>' . self::tag($c) . '<div class="dig">' . self::clock() . "</div></header>\n"
            . self::nav($c, 'tabs', ['الدخول', 'الباقات'], ['login', 'card'])
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="panel"><div class="ph"><i class="led"></i>بوابة الدخول الآمن</div>' . "\n"
            . self::form($c, ['labels' => true, 'go' => 'اتصال', 'icon' => 'bolt']) . "</div>\n" . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<div class="vh"><b>باقات الإنترنت</b><small>اختر سرعتك وابدأ التصفح</small></div>')
            . "</main>\n" . HotspotThemes::foot($c, true) . "</div>\n";
    }

    private static function midnightFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::night()
            . '<header class="orbit mini"><div class="halo"><i class="r1"></i><i class="r2"></i>' . HotspotThemes::logo($c, 'logo') . '</div><b class="nm">' . self::name($c) . "</b></header>\n"
            . '<main class="body"><div class="panel info">' . "\n" . '<div class="badge ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . self::content($p, 'tiles') . "</div></main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 3) ملكي: لافتة وتاج وإطار ذهبي
    // ---------------------------------------------------------------------

    private static function banner(string $cls = ''): string
    {
        return '<header class="banner' . $cls . '"><i class="pat"></i><div class="bt"><span class="crown">' . self::ic('crown') . '</span>' . self::clock() . '</div>';
    }

    private static function ornament(): string
    {
        return '<div class="orn"><i></i><b></b><i></i></div>';
    }

    private static function royalLogin(array $c): string
    {
        return '<div class="app">' . "\n" . self::banner() . '<p class="wel">مرحباً بك في</p></header>' . "\n"
            . HotspotThemes::logo($c, 'crest') . "\n"
            . '<div class="title"><h1>' . self::name($c) . '</h1>' . self::ornament() . self::tag($c) . "</div>\n"
            . self::tick($c)
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="card"><div class="ch">' . self::ic('shield') . '<b>تسجيل الدخول</b></div>' . "\n"
            . self::form($c, ['go' => 'دخول', 'icon' => 'login']) . "</div>\n" . self::ads($c) . "</section>\n"
            . self::cards($c, '<div class="vh"><b>باقاتنا المميزة</b>' . self::ornament() . '</div>')
            . "</main>\n" . HotspotThemes::foot($c, true)
            . self::nav($c, 'dock', ['الرئيسية', 'الباقات'], ['home', 'crown'])
            . "</div>\n";
    }

    private static function royalFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::banner(' sm') . "</header>\n"
            . '<div class="crest ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . '<div class="title"><h1 class="h1s">' . self::name($c) . '</h1>' . self::ornament() . "</div>\n"
            . '<main class="body"><div class="card info">' . "\n" . self::content($p, 'list') . "</div></main>\n"
            . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 4) غروب: سماء وجبال وتذكرة مثقّبة
    // ---------------------------------------------------------------------

    private static function sky(): string
    {
        return '<div class="sky" aria-hidden="true"><i class="sun"></i><i class="cl"></i><i class="m1"></i><i class="m2"></i><i class="m3"></i></div>' . "\n";
    }

    private static function sunsetLogin(array $c): string
    {
        return '<div class="app">' . "\n" . self::sky()
            . '<header class="hello">' . HotspotThemes::logo($c, 'logo') . '<h1>' . self::name($c) . '</h1>' . self::tag($c) . "</header>\n"
            . self::nav($c, 'chips', ['تذكرة الدخول', 'الباقات'], ['ticket', 'card'])
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="ticket">'
            . '<div class="th"><div><small>تذكرة دخول</small><b>' . self::short($c) . '</b></div><div class="tl"><small>الوقت الآن</small>' . self::clock() . '</div></div>'
            . '<div class="perf"><i></i></div>' . "\n" . '<div class="tb">' . self::form($c, ['go' => 'انطلق الآن', 'icon' => 'arrow']) . "</div></div>\n"
            . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<div class="vh"><b>اختر تذكرتك</b><small>باقات بأسعار تناسب الجميع</small></div>')
            . "</main>\n" . HotspotThemes::foot($c, true) . "</div>\n";
    }

    private static function sunsetFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::sky()
            . '<header class="hello sm">' . HotspotThemes::logo($c, 'logo') . '<h1>' . self::name($c) . "</h1></header>\n"
            . '<main class="body"><div class="ticket info">' . "\n" . '<div class="stamp ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . self::content($p, 'pass') . "</div></main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 5) زجاجي: شفق ولوحات زجاجية
    // ---------------------------------------------------------------------

    private static function aurora(): string
    {
        return '<div class="aurora" aria-hidden="true"><i class="a1"></i><i class="a2"></i><i class="a3"></i><i class="a4"></i></div>' . "\n";
    }

    private static function capsule(array $c): string
    {
        return '<header class="cap">' . HotspotThemes::logo($c, 'logo') . '<div class="nm"><b>' . self::name($c) . '</b><small><i class="led"></i>الشبكة متصلة الآن</small></div>'
            . self::clock() . "</header>\n";
    }

    private static function glassLogin(array $c): string
    {
        return '<div class="app">' . "\n" . self::aurora() . self::capsule($c)
            . '<div class="hero"><h1>' . self::h($c['tagline'] !== '' ? $c['tagline'] : 'أهلاً بك في عالم الإنترنت السريع') . '</h1><p class="tag">سجّل دخولك بخطوة واحدة واستمتع بالتصفح</p></div>' . "\n"
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="glass">' . self::form($c, ['go' => 'تسجيل الدخول', 'icon' => 'login']) . "</div>\n"
            . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<div class="vh"><b>الباقات</b><small>اختر الباقة التي تناسبك</small></div>')
            . "</main>\n" . HotspotThemes::foot($c, true)
            . self::nav($c, 'float', ['الدخول', 'الباقات'], ['login', 'card'])
            . "</div>\n";
    }

    private static function glassFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::aurora() . self::capsule($c)
            . '<main class="body"><div class="glass info">' . "\n" . '<div class="badge ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . self::content($p, 'tiles') . "</div></main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 6) بسيط: ورق وطباعة كبيرة
    // ---------------------------------------------------------------------

    private static function mastRow(array $c): string
    {
        return '<div class="mrow"><span class="brand">' . HotspotThemes::logo($c, 'logo') . '<b>' . self::short($c) . '</b></span>' . self::clock() . '</div>';
    }

    private static function minimalLogin(array $c): string
    {
        return '<div class="app">' . "\n"
            . '<header class="mast">' . self::mastRow($c) . '<p class="over">مرحباً بك في</p><h1>' . self::name($c) . '</h1>' . self::tag($c) . '<i class="rule"></i></header>' . "\n"
            . self::nav($c, 'tabs', ['الدخول', 'الأسعار'], ['login', 'card'])
            . '<main class="body">' . "\n" . '<section id="v-home"><p class="step"><b>01</b>أدخل بيانات بطاقتك</p>' . "\n"
            . self::form($c, ['labels' => true, 'go' => 'متابعة', 'icon' => 'arrow', 'ph1' => 'اكتب رقم البطاقة هنا', 'ph2' => 'اكتب كلمة المرور'])
            . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<p class="step"><b>02</b>قائمة الأسعار</p>')
            . "</main>\n" . HotspotThemes::foot($c, true) . "</div>\n";
    }

    private static function minimalFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . '<header class="mast sm">' . self::mastRow($c) . "</header>\n"
            . '<main class="body info">' . "\n" . '<div class="badge ' . $p['tone'] . '">' . self::ic($p['icon']) . "</div>\n"
            . self::content($p, 'ledger') . "</main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 7) كربوني: لوحة تقنية
    // ---------------------------------------------------------------------

    private static function hudBar(array $c): string
    {
        return '<div class="hb"><span class="st"><i class="dot"></i>متصل</span><b>' . self::short($c) . '</b>' . self::clock() . '</div>';
    }

    private static function carbonLogin(array $c): string
    {
        return '<div class="app">' . "\n" . '<div class="grid" aria-hidden="true"><i></i></div>' . "\n"
            . '<header class="hud">' . self::hudBar($c)
            . '<div class="hm"><div class="hex">' . HotspotThemes::logo($c, 'logo') . '</div><div class="ht"><small>// بوابة الشبكة</small><h1>' . self::name($c) . '</h1>' . self::tag($c) . '</div></div>'
            . '<div class="meter"><span>قوة الإشارة</span><i><b></b></i><em dir="ltr">100%</em></div></header>' . "\n"
            . self::nav($c, 'hudtabs', ['الدخول', 'الباقات'], ['login', 'card'])
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="frame"><span class="ft">// تسجيل الدخول</span>' . "\n"
            . self::form($c, ['labels' => true, 'go' => 'دخول', 'icon' => 'bolt']) . "</div>\n" . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<span class="ft">// الباقات المتاحة</span>')
            . "</main>\n" . HotspotThemes::foot($c, true) . "</div>\n";
    }

    private static function carbonFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . '<div class="grid" aria-hidden="true"><i></i></div>' . "\n"
            . '<header class="hud">' . self::hudBar($c) . "</header>\n"
            . '<main class="body"><div class="frame info">' . "\n" . '<div class="hex big ' . $p['tone'] . '"><span class="logo">' . self::ic($p['icon']) . "</span></div>\n"
            . self::content($p, 'hudl') . "</div></main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // 8) نعناعي: تطبيق منعش
    // ---------------------------------------------------------------------

    private static function mintBar(array $c, string $hello): string
    {
        return '<header class="appbar"><div class="hi"><small>' . $hello . '</small><h1>' . self::name($c) . '</h1></div>' . HotspotThemes::logo($c, 'ava') . "</header>\n";
    }

    private static function mintLogin(array $c): string
    {
        $q = '<a href="#sn-form" class="qa on"' . ($c['cards'] ? ' data-v="home"' : '') . '><span>' . self::ic('login') . '</span><b>الدخول</b></a>'
            . ($c['cards'] ? '<a href="#" class="qa" data-v="cards"><span>' . self::ic('card') . '</span><b>الباقات</b></a>' : '')
            . ($c['whatsapp'] !== '' ? '<a class="qa" href="https://wa.me/' . $c['whatsapp'] . '"><span>' . self::ic('whatsapp') . '</span><b>واتساب</b></a>' : '')
            . ($c['phone'] !== '' ? '<a class="qa" href="tel:' . self::h($c['phone']) . '"><span>' . self::ic('phone') . '</span><b>اتصال</b></a>' : '');
        return '<div class="app">' . "\n" . self::mintBar($c, 'أهلاً وسهلاً بك في')
            . '<div class="hero"><i class="b1"></i><i class="b2"></i><div class="hc"><b>' . self::h($c['tagline'] !== '' ? $c['tagline'] : 'إنترنت سريع ومستقر طوال اليوم') . '</b>' . self::clock() . '</div>'
            . '<p class="live"><i class="dot"></i>الشبكة تعمل الآن بكفاءة</p></div>' . "\n"
            . '<div class="quick">' . $q . "</div>\n"
            . '<main class="body">' . "\n" . '<section id="v-home"><div class="sheet"><div class="sh"><b>سجّل دخولك</b><small>أدخل بيانات بطاقتك للاتصال بالإنترنت</small></div>' . "\n"
            . self::form($c, ['go' => 'دخول', 'icon' => 'login']) . "</div>\n" . self::tick($c) . self::ads($c) . "</section>\n"
            . self::cards($c, '<div class="vh"><b>الباقات المتاحة</b><small>اختر الباقة المناسبة لك</small></div>')
            . "</main>\n" . HotspotThemes::foot($c, true)
            . self::nav($c, 'tabbar', ['الرئيسية', 'الباقات'], ['home', 'card'])
            . "</div>\n";
    }

    private static function mintFrame(array $c, array $p): string
    {
        return '<div class="app">' . "\n" . self::mintBar($c, 'شبكة')
            . '<div class="hero info"><i class="b1"></i><i class="b2"></i><div class="badge ' . $p['tone'] . '">' . self::ic($p['icon']) . '</div>'
            . '<h2>' . $p['title'] . "</h2>\n" . $p['sub'] . "</div>\n"
            . '<main class="body">' . "\n"
            . ($p['rows'] !== '' ? '<div class="tiles">' . "\n" . $p['rows'] . "</div>\n" : '')
            . $p['after'] . $p['go'] . $p['ads'] . "</main>\n" . HotspotThemes::foot($c, false) . "</div>\n";
    }

    // ---------------------------------------------------------------------
    // الأنماط
    // ---------------------------------------------------------------------

    private static function css(array $c): string
    {
        $tokens = ['{FONT}' => HotspotThemes::fontStack($c['font'])] + $c['p'];
        $css = strtr(self::expand(self::coreCss() . self::designCss($c['t'])), $tokens);
        if ($c['bg']) {
            $url = str_replace(['"', '\\', "\n", '$'], ['%22', '%5C', '', '%24'], $c['bg']);
            $css .= str_replace('{URL}', $url, strtr(self::BG[$c['t']], $tokens));
        }
        return HotspotThemes::fontFaces($c['font']) . HotspotThemes::min($css);
    }

    /** اختصارات تُكتب بها الأنماط وتُوسَّع ببادئات متصفحات أندرويد القديمة */
    private static function expand(string $css): string
    {
        $css = strtr($css, [
            '@flex;'    => 'display:-webkit-box;display:-webkit-flex;display:flex;',
            '@center;'  => '-webkit-box-align:center;-webkit-align-items:center;align-items:center;-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;',
            '@acenter;' => '-webkit-box-align:center;-webkit-align-items:center;align-items:center;',
            '@astart;'  => '-webkit-box-align:start;-webkit-align-items:flex-start;align-items:flex-start;',
            '@between;' => '-webkit-box-pack:justify;-webkit-justify-content:space-between;justify-content:space-between;',
            '@jcenter;' => '-webkit-box-pack:center;-webkit-justify-content:center;justify-content:center;',
            '@col;'     => '-webkit-box-orient:vertical;-webkit-box-direction:normal;-webkit-flex-direction:column;flex-direction:column;',
            '@grow;'    => '-webkit-box-flex:1;-webkit-flex:1;flex:1;',
            '@none;'    => '-webkit-box-flex:0;-webkit-flex:none;flex:none;',
            '@wrap;'    => '-webkit-flex-wrap:wrap;flex-wrap:wrap;',
        ]);
        $css = (string) preg_replace('/@tr\(([^;]*)\);/', '-webkit-transform:$1;transform:$1;', $css);
        $css = (string) preg_replace('/@anim\(([^;]*)\);/', '-webkit-animation:$1;animation:$1;', $css);
        $css = (string) preg_replace('/@trans\(([^;]*)\);/', '-webkit-transition:$1;transition:$1;', $css);
        $css = (string) preg_replace('/@blur\(([^;]*)\);/', '-webkit-backdrop-filter:blur($1);backdrop-filter:blur($1);', $css);
        return (string) preg_replace_callback('/@kf ([\w-]+)\{((?:[^{}]*\{[^{}]*\})*)\}/', static function (array $m): string {
            return '@-webkit-keyframes ' . $m[1] . '{' . str_replace('transform:', '-webkit-transform:', $m[2]) . '}@keyframes ' . $m[1] . '{' . $m[2] . '}';
        }, $css);
    }

    /** ما تشترك فيه الأنماط الثمانية: الإعادة، وآلية الحقول والأزرار والعرضين، والحركات */
    private static function coreCss(): string
    {
        return <<<'CSS'
*{box-sizing:border-box;margin:0;padding:0;-webkit-tap-highlight-color:transparent}
html{-webkit-text-size-adjust:100%;text-size-adjust:100%}
body{min-height:100vh;font:15px/1.6 {FONT};direction:rtl;text-align:right;-webkit-font-smoothing:antialiased}
a{color:inherit;text-decoration:none}
button,input{font:inherit;color:inherit}
img{border:0}
svg{display:inline-block;vertical-align:middle;@none;}
[hidden]{display:none!important}
.app{position:relative;max-width:480px;margin:0 auto;min-height:100vh;overflow:hidden}
#v-cards{display:none}
.vc #v-cards{display:block}
.vc #v-home{display:none!important}
.fld{position:relative;display:block;margin-bottom:14px}
.lbl{display:block;margin-bottom:7px;font-size:13px;font-weight:700}
.box{position:relative;display:block}
.box .ic{position:absolute;right:16px;top:50%;margin-top:-11px;width:22px;height:22px;pointer-events:none}
.box input{display:block;width:100%;height:56px;padding:0 50px;outline:0;font-size:15px;-webkit-appearance:none;appearance:none;@trans(border-color .2s,box-shadow .2s,background-color .2s);}
.eye{position:absolute;left:6px;top:50%;margin-top:-22px;width:44px;height:44px;border:0;background:none;cursor:pointer}
.eye svg{width:22px;height:22px}
.eye .e2,.eye.on .e1{display:none}
.eye.on .e2{display:inline-block}
.row{@flex;@between;@acenter;margin:2px 2px 16px;font-size:13.5px}
.chk{@flex;@acenter;cursor:pointer}
.chk input{position:absolute;opacity:0;width:1px;height:1px}
.chk i{position:relative;display:inline-block;width:22px;height:22px;margin-left:9px;border:2px solid;border-radius:7px;@trans(background-color .15s,border-color .15s);}
.chk input:checked+i:after{content:"";position:absolute;left:6px;top:2px;width:6px;height:11px;border:solid #fff;border-width:0 2.5px 2.5px 0;@tr(rotate(45deg));}
.safe{@flex;@acenter;}
.safe svg{width:18px;height:18px;margin-left:5px}
.err{position:relative;margin:0 0 16px;padding:12px 14px;border-radius:14px;background:#fff1f2;border:1px solid #fecdd3;border-right:4px solid #e11d48;color:#be123c;font-size:14px;font-weight:700;line-height:1.6;text-align:right;box-shadow:0 12px 26px -18px rgba(225,29,72,.6);@anim(snShake .6s ease-in-out both);}
.err:empty{display:none}
.err:before{content:"!";display:inline-block;width:21px;height:21px;margin-left:9px;border-radius:50%;background:#e11d48;color:#fff;font-size:13px;font-weight:800;line-height:21px;text-align:center;vertical-align:1px}
.go,.pay,.btn2{position:relative;@flex;@center;width:100%;min-height:56px;padding:0 18px;border:0;font-size:16.5px;font-weight:800;cursor:pointer;text-align:center}
.go svg,.pay svg{width:22px;height:22px;margin-right:10px}
.go .spin{display:none;width:20px;height:20px;margin-right:10px;border:2.5px solid currentColor;border-right-color:transparent;border-radius:50%;@anim(snSpin .7s linear infinite);}
.go.sn-busy .spin,.go[aria-busy] .spin{display:inline-block}
.go.sn-busy svg,.go[aria-busy] svg{display:none}
.go:active,.pay:active,.btn2:active{@tr(scale(.985));}
.pay{margin-top:12px}
.pay img{width:28px;height:28px;margin-right:10px;border-radius:8px;-o-object-fit:contain;object-fit:contain}
.btn2{margin-top:12px;min-height:50px;font-size:15px;background:transparent}
#sn-ads{margin-top:16px}
.tk-msg{@grow;min-width:0;overflow:hidden;white-space:nowrap}
.tk-msg span{display:inline-block;padding-left:100%;@anim(snTk 22s linear -9s infinite);}
.tk-hi span{padding-left:0;-webkit-animation:none;animation:none}
.tk-msg svg{width:16px;height:16px;margin-left:5px;margin-top:-2px}
.clk{display:block}
#sn-clock{display:block;font-weight:800;line-height:1.1;white-space:nowrap}
#sn-clock small{font-size:.5em;margin-left:3px}
#sn-date{display:block;white-space:nowrap}
.li{@flex;@between;@acenter;}
.li>span{@flex;@acenter;}
.li>b{text-align:left;word-break:break-all}
.ct{@flex;@wrap;@between;font-size:14px;font-weight:800}
.ct span{margin-left:10px}
.ct b{white-space:nowrap}
.bar{height:8px;margin-top:10px;border-radius:99px;overflow:hidden}
.bar i{display:block;height:100%;border-radius:99px;-webkit-transform-origin:100% 50%;transform-origin:100% 50%;@anim(snBar 5s linear forwards);}
.pc{@flex;overflow:hidden}
.pc-tile{@flex;@col;@jcenter;@none;text-align:center;color:#fff}
.pc-tile b{display:block;font-weight:800;line-height:1}
.pc-tile small{display:block;font-weight:800}
.pc-tile i{display:block}
.pc-body{@grow;min-width:0}
.pc-top{@flex;@between;@astart;}
.pc-name{font-weight:800;line-height:1.35}
.pc-badge{@none;margin-right:6px;padding:2px 10px;border:1px solid;border-radius:999px;font-size:11.5px;font-weight:800;white-space:nowrap}
.pc-price,.pc-speed{display:none}
.pc-sub{font-weight:800}
.empty{padding:28px 10px;text-align:center}
.rights span{display:inline-block}
.rights a{display:inline-block;margin:0 7px;font-weight:700;white-space:nowrap}
.rights a svg{width:17px;height:17px;margin-left:5px}
.about{@flex;@acenter;}
.logo-s{@flex;@center;@none;}
.logo-s img{display:block;max-width:34px;max-height:34px}
.logo-s svg{width:24px;height:24px}
.about p{font-size:12.5px;line-height:1.85}
.rights{margin-top:14px;text-align:center;font-size:12.5px;line-height:2.1}
.mt{margin-top:6px;text-align:center;font-size:11.5px}
@kf snSpin{to{transform:rotate(360deg)}}
@kf snTk{from{transform:translateX(-100%)}to{transform:translateX(100%)}}
@kf snBar{from{transform:scaleX(1)}to{transform:scaleX(0)}}
@kf snShake{0%{opacity:0;transform:translateX(0)}12%{opacity:1;transform:translateX(-9px)}26%{transform:translateX(8px)}40%{transform:translateX(-6px)}54%{transform:translateX(5px)}68%{transform:translateX(-3px)}82%{transform:translateX(2px)}100%{opacity:1;transform:translateX(0)}}
@media (prefers-reduced-motion:reduce){.tk-msg span,.bar i,.err{-webkit-animation:none;animation:none}}

CSS;
    }

    private static function designCss(string $t): string
    {
        return match ($t) {
            'ocean' => <<<'CSS'
body{background:{CD};color:#0f172a}
.app{padding-bottom:28px}
.sea{position:absolute;top:0;right:0;left:0;height:600px;overflow:hidden;background-color:{C};background-image:linear-gradient(160deg,{CD} 0%,{C} 55%,{C3} 100%)}
.sea i{position:absolute;display:block;border-radius:50%}
.sea .o1{top:-80px;left:-70px;width:230px;height:230px;border:30px solid rgba(255,255,255,.07)}
.sea .o2{top:150px;right:-36px;width:100px;height:100px;background:rgba(255,255,255,.07)}
.sea .w1{right:-50%;left:-30%;bottom:-260px;height:380px;background:rgba(255,255,255,.07)}
.sea .w2{right:-30%;left:-60%;bottom:-300px;height:380px;background:rgba(255,255,255,.06)}
.sea .w3{right:-40%;left:-40%;bottom:-330px;height:380px;background:{CD}}
.top{position:relative;@flex;@between;@acenter;padding:22px 20px 0;color:#fff}
.who{@flex;@acenter;min-width:0}
.logo{@flex;@center;@none;width:56px;height:56px;margin-left:12px;border-radius:18px;background:rgba(255,255,255,.16);border:1px solid rgba(255,255,255,.3);color:#fff;box-shadow:0 12px 26px -16px rgba(0,0,0,.6)}
.logo img{display:block;max-width:42px;max-height:42px}
.logo svg{width:30px;height:30px}
.logo.plain{width:auto;min-width:56px;padding:0 4px;background:none;border:0;box-shadow:none}
.logo.plain img{max-width:96px;max-height:56px}
.nm{min-width:0}
h1{font-size:20px;font-weight:800;line-height:1.35;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
.tag{font-size:12.5px;line-height:1.5;opacity:.85}
.top .clk{@none;margin-right:10px;text-align:left}
.top #sn-clock{font-size:22px}
.top #sn-date{font-size:11px;opacity:.85}
.tick{position:relative;@flex;@acenter;margin:18px 16px 0;padding:8px 16px;border-radius:999px;background:rgba(255,255,255,.14);border:1px solid rgba(255,255,255,.24);color:#fff;font-size:13px;font-weight:700}
.tick svg{color:#fde047}
.sheet{position:relative;margin:18px 12px 0;padding:20px 18px 24px;background:#fff;border-radius:28px;box-shadow:0 34px 60px -30px rgba(2,6,23,.65)}
.seg{@flex;margin-bottom:20px;padding:4px;border-radius:16px;background:{CL}}
.seg a{@grow;@flex;@center;height:44px;border-radius:12px;font-size:14px;font-weight:800;color:#64748b}
.seg a svg{width:19px;height:19px;margin-left:7px}
.seg a.on{background:#fff;color:{C};box-shadow:0 8px 18px -10px rgba(15,23,42,.45)}
.st{font-size:22px;font-weight:800;line-height:1.35;color:#0f172a}
.ss{margin:2px 0 18px;font-size:13.5px;color:#64748b}
.box .ic{color:{C}}
.box input{border:1.5px solid #e2e8f0;border-radius:16px;background:#f8fafc;color:#0f172a}
.box input:focus{border-color:{C};background:#fff;box-shadow:0 0 0 4px {CF}}
.box input::-webkit-input-placeholder{color:#94a3b8}
.box input::placeholder{color:#94a3b8}
.eye{color:#94a3b8}
.row{color:#64748b}
.chk{color:#0f172a}
.chk i{border-color:#cbd5e1;background:#fff}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:{C}}
.go{border-radius:16px;color:#fff;background-color:{C};background-image:linear-gradient(to left,{CD},{C});box-shadow:0 16px 28px -16px {CG}}
.pay{border-radius:16px;color:{CD};background:{CL};border:1.5px solid {CL2}}
.btn2{border-radius:16px;color:{C};border:1.5px dashed {CL2}}
.pc{margin-bottom:12px;padding:8px;border:1.5px solid #e2e8f0;border-radius:20px;background:#fff}
.pc-tile{width:94px;padding:12px 4px;border-radius:14px;background-image:linear-gradient(160deg,rgba(255,255,255,.22),rgba(255,255,255,0))}
.pc-tile b{font-size:25px}
.pc-tile small{margin-top:2px;font-size:12px}
.pc-tile i{width:46%;height:1px;margin:9px auto;background:rgba(255,255,255,.5)}
.pc-body{padding:6px 12px 4px 4px}
.pc-name{font-size:16.5px;color:#0f172a}
.pc-sub{margin-top:2px;font-size:13px}
.pc-desc{margin-top:6px;font-size:12.5px;line-height:1.7;color:#64748b}
.empty{color:#94a3b8}
.foot{position:relative;margin:24px 20px 0;color:#fff}
.logo-s{width:50px;height:50px;margin-left:14px;border-radius:16px;background:rgba(255,255,255,.12);color:#fff}
.about p{opacity:.85}
.rights{padding-top:14px;border-top:1px solid rgba(255,255,255,.16);opacity:.92}
.mt{opacity:.7}
.info{margin-top:58px;padding-top:0;text-align:center}
.badge{@flex;@center;width:88px;height:88px;margin:-44px auto 14px;border-radius:28px;background:#fff;color:{C};box-shadow:0 18px 34px -16px rgba(2,6,23,.5),inset 0 0 0 6px {CL}}
.badge svg{width:42px;height:42px}
.badge.ok{color:#16a34a;box-shadow:0 18px 34px -16px rgba(2,6,23,.5),inset 0 0 0 6px #dcfce7}
.badge.bye{color:#d97706;box-shadow:0 18px 34px -16px rgba(2,6,23,.5),inset 0 0 0 6px #fef3c7}
.badge.warn{color:#dc2626;box-shadow:0 18px 34px -16px rgba(2,6,23,.5),inset 0 0 0 6px #fee2e2}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#0f172a}
.sub{margin-top:4px;font-size:13.5px;color:#64748b}
.msg{font-size:15.5px;font-weight:700;color:#0f172a}
.list{margin-top:18px;text-align:right;border:1px solid #eef2f7;border-radius:18px;background:#f8fafc}
.li{padding:13px 16px}
.li+.li{border-top:1px solid #eef2f7}
.li>span{font-size:13.5px;font-weight:700;color:#64748b}
.li>span svg{width:20px;height:20px;margin-left:9px;color:{C}}
.li>b{margin-right:10px;font-size:14.5px;font-weight:800;color:#0f172a}
.count{margin-top:14px;padding:14px 16px;border-radius:18px;background:{CL};text-align:right}
.ct{color:#0f172a}
.ct b{color:{C}}
.bar{background:#fff}
.bar i{background:{C}}
.info .go{margin-top:18px}
@media (max-width:359px){h1{font-size:18px}.top #sn-clock{font-size:19px}.sheet{padding:18px 14px 20px}.st{font-size:20px}.pc-tile{width:84px}}

CSS,
            'midnight' => <<<'CSS'
body{background:#070b1a;color:#e6e9ff}
.night{position:absolute;top:0;right:0;bottom:0;left:0;overflow:hidden;background-color:#070b1a;background-image:radial-gradient(ellipse at 50% 0,{CA} 0,rgba(7,11,26,0) 62%),linear-gradient(180deg,#0c1233 0,#070b1a 520px)}
.night i{position:absolute;display:block;border-radius:50%}
.night .g1{top:-150px;left:50%;width:420px;height:420px;margin-left:-210px;background:radial-gradient(circle,{CG} 0,rgba(7,11,26,0) 62%);opacity:.45}
.night .s1{top:36px;left:24px;width:2px;height:2px;background:#fff;box-shadow:64px 40px 0 #c7d2fe,150px 14px 0 #fff,236px 66px 0 #a5f3fc,310px 28px 0 #fff,96px 128px 0 #e0e7ff,280px 156px 0 #fff,24px 214px 0 #a5f3fc,190px 236px 0 #fff,340px 262px 0 #c7d2fe,120px 330px 0 #fff,260px 390px 0 #a5f3fc;opacity:.75}
.night .s2{top:70px;left:60px;width:3px;height:3px;background:#fff;box-shadow:200px 30px 0 #e0e7ff,40px 170px 0 #fff,300px 120px 0 #fff,150px 290px 0 #c7d2fe;@anim(snTw 4s ease-in-out infinite alternate);}
.orbit{position:relative;padding:30px 20px 6px;text-align:center}
.halo{position:relative;width:136px;height:136px;margin:0 auto 16px}
.halo i{position:absolute;display:block;border-radius:50%}
.halo .r1,.halo .r2{top:0;right:0;bottom:0;left:0;border:1px solid {CA};@anim(snPulse 3.6s ease-out infinite);}
.halo .r2{-webkit-animation-delay:1.8s;animation-delay:1.8s}
.halo .r3{top:14px;right:14px;bottom:14px;left:14px;border:1px dashed rgba(165,243,252,.35);@anim(snSpin 26s linear infinite);}
.logo{position:absolute;top:30px;left:30px;@flex;@center;width:76px;height:76px;border-radius:50%;background-color:{C};background-image:radial-gradient(circle at 30% 28%,rgba(255,255,255,.35) 0,rgba(255,255,255,0) 55%),linear-gradient(150deg,{C},{CD});color:#fff;box-shadow:0 0 0 6px rgba(255,255,255,.04),0 0 44px {CG}}
.logo img{display:block;max-width:48px;max-height:48px}
.logo svg{width:38px;height:38px}
.logo.plain{top:18px;left:18px;width:100px;height:100px;background:none;box-shadow:none}
.logo.plain img{max-width:100px;max-height:100px}
h1{font-size:27px;font-weight:800;line-height:1.3;color:#fff;text-shadow:0 0 26px {CG}}
.tag{margin-top:4px;font-size:14px;color:#a3acd4}
.dig{display:inline-block;margin-top:16px;padding:8px 20px;border-radius:16px;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1)}
.dig #sn-clock{font-size:26px;color:#fff;text-shadow:0 0 16px rgba(103,232,249,.55)}
.dig #sn-clock small{color:#67e8f9}
.dig #sn-date{margin-top:2px;font-size:11.5px;color:#8f9bc7}
.tabs{position:relative;@flex;margin:20px 18px 0;padding:5px;border-radius:999px;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.08)}
.tabs a{@grow;@flex;@center;height:44px;border-radius:999px;font-size:14.5px;font-weight:800;color:#8f9bc7}
.tabs a svg{width:19px;height:19px;margin-left:7px}
.tabs a.on{color:#fff;background-color:{C};background-image:linear-gradient(to left,{C},#06b6d4);box-shadow:0 0 24px {CA}}
.body{position:relative;padding:18px 16px 6px}
.panel{position:relative;padding:18px 16px;border-radius:24px;background:rgba(15,21,52,.78);border:1px solid rgba(255,255,255,.08);box-shadow:0 30px 60px -30px rgba(0,0,0,.85)}
.ph{@flex;@acenter;margin-bottom:16px;font-size:14px;font-weight:800;color:#c7d2fe}
.led{display:inline-block;width:9px;height:9px;margin-left:9px;border-radius:50%;background:#22d3ee;box-shadow:0 0 0 3px rgba(34,211,238,.18),0 0 12px #22d3ee}
.lbl{color:#a3acd4}
.box .ic{color:#8b9cff}
.box input{height:54px;border:1px solid rgba(255,255,255,.12);border-radius:14px;background:rgba(7,11,26,.6);color:#fff}
.box input:focus{border-color:{C};box-shadow:0 0 0 4px {CF},0 0 24px {CA}}
.box input::-webkit-input-placeholder{color:#5f6b95}
.box input::placeholder{color:#5f6b95}
.eye{color:#8b9cff}
.row{color:#8f9bc7}
.chk{color:#dfe4ff}
.chk i{border-color:rgba(255,255,255,.22);background:rgba(255,255,255,.04)}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:#22d3ee}
.err{background:rgba(239,68,68,.13);border-color:rgba(248,113,113,.35);border-right-color:#ef4444;color:#fecaca;box-shadow:0 0 26px -8px rgba(239,68,68,.45)}
.go{border-radius:14px;color:#fff;background-color:{C};background-image:linear-gradient(to left,{C},#06b6d4);box-shadow:0 18px 36px -16px rgba(6,182,212,.55)}
.pay{border-radius:14px;color:#052e16;background-color:#84cc16;background-image:linear-gradient(to left,#22c55e,#a3e635)}
.btn2{border-radius:14px;color:#c7d2fe;border:1px dashed rgba(255,255,255,.22)}
.tick{@flex;@acenter;margin-top:14px;padding:11px 14px;border-radius:14px;background:rgba(255,255,255,.04);border:1px solid rgba(255,255,255,.07);color:#a3acd4;font-size:13px;font-weight:700}
.tick svg{color:#facc15}
.vh{margin:2px 4px 14px}
.vh b{display:block;font-size:21px;font-weight:800;color:#fff}
.vh small{font-size:13px;color:#8f9bc7}
.pc{margin-bottom:12px;border-radius:18px;background:rgba(15,21,52,.8);border:1px solid rgba(255,255,255,.08)!important}
.pc-tile{width:92px;padding:14px 4px;background-image:linear-gradient(180deg,rgba(255,255,255,.2),rgba(255,255,255,0))}
.pc-tile b{font-size:26px}
.pc-tile small{margin-top:3px;font-size:12px}
.pc-tile i{width:46%;height:1px;margin:10px auto;background:rgba(255,255,255,.45)}
.pc-body{padding:14px 14px 12px}
.pc-name{font-size:16.5px;color:#fff}
.pc-sub{margin-top:2px;font-size:13px}
.pc-desc{margin-top:6px;font-size:12.5px;line-height:1.75;color:#8f9bc7}
.empty{color:#8f9bc7}
.foot{position:relative;margin:26px 18px 0;padding-top:18px;border-top:1px solid rgba(255,255,255,.07);color:#8f9bc7}
.logo-s{width:48px;height:48px;margin-left:14px;border-radius:50%;background:rgba(255,255,255,.06);border:1px solid {CA};color:#c7d2fe}
.rights a{color:#e6e9ff}
.rights a svg{color:#67e8f9}
.rights .wa svg{color:#4ade80}
.mt{opacity:.7}
.mini{padding-top:26px}
.mini .halo{width:96px;height:96px;margin-bottom:10px}
.mini .logo{top:18px;left:18px;width:60px;height:60px}
.mini .logo svg{width:30px;height:30px}
.mini .logo img{max-width:38px;max-height:38px}
.mini .logo.plain{top:8px;left:8px;width:80px;height:80px}
.mini .nm{display:block;font-size:19px;font-weight:800;color:#fff}
.info{text-align:center;padding-top:24px}
.badge{@flex;@center;width:92px;height:92px;margin:0 auto 16px;border-radius:50%;background:rgba(255,255,255,.05);border:1px solid {CA};color:#a5b4fc;box-shadow:0 0 0 10px rgba(255,255,255,.02),0 0 44px {CA}}
.badge svg{width:42px;height:42px}
.badge.ok{color:#4ade80;border-color:rgba(74,222,128,.4);box-shadow:0 0 0 10px rgba(74,222,128,.04),0 0 44px rgba(74,222,128,.25)}
.badge.bye{color:#fbbf24;border-color:rgba(251,191,36,.4);box-shadow:0 0 0 10px rgba(251,191,36,.04),0 0 44px rgba(251,191,36,.2)}
.badge.warn{color:#f87171;border-color:rgba(248,113,113,.45);box-shadow:0 0 0 10px rgba(248,113,113,.04),0 0 44px rgba(248,113,113,.22)}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#fff}
.sub{margin-top:4px;font-size:13.5px;color:#8f9bc7}
.msg{font-size:15.5px;font-weight:700;color:#e6e9ff}
.tiles{margin:18px -4px 0;text-align:right;font-size:0}
.tiles .li{display:inline-block;vertical-align:top;width:50%;min-height:84px;padding:12px;border:4px solid transparent;border-radius:20px;-webkit-background-clip:padding-box;background-clip:padding-box;background-color:rgba(255,255,255,.05);font-size:15px}
.p-alogin .tiles .li:first-child,.p-status .tiles .li:first-child,.p-status .tiles .li:nth-last-child(-n+2){width:100%;min-height:0}
.tiles .li>span{font-size:12.5px;font-weight:700;color:#8f9bc7}
.tiles .li>span svg{width:18px;height:18px;margin-left:6px;color:#67e8f9}
.tiles .li>b{display:block;margin-top:6px;font-size:15.5px;font-weight:800;color:#fff;text-align:right}
.count{margin-top:14px;padding:14px 16px;border-radius:18px;background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.08);text-align:right}
.ct{color:#e6e9ff}
.ct b{color:#67e8f9}
.bar{background:rgba(255,255,255,.08)}
.bar i{background-color:{C};background-image:linear-gradient(to left,{C},#06b6d4)}
.info .go{margin-top:18px}
@kf snPulse{0%{transform:scale(.8);opacity:.9}100%{transform:scale(1.15);opacity:0}}
@kf snTw{from{opacity:.2}to{opacity:.8}}
@media (max-width:359px){h1{font-size:23px}.tiles .li{width:100%;min-height:0}}

CSS,
            'royal' => <<<'CSS'
body{background:#f6f2fb;color:#1f1235}
.app{padding-bottom:28px}
.p-login .app{padding-bottom:104px}
.banner{position:relative;height:188px;padding:18px 20px 0;overflow:hidden;color:#fff;background-color:{CD};background-image:linear-gradient(150deg,#1b0a38 0%,{CD} 45%,{C} 100%);border-radius:0 0 50% 50%/0 0 44px 44px}
.banner.sm{height:150px}
.pat{position:absolute;top:0;right:0;bottom:0;left:0;background-image:repeating-linear-gradient(135deg,rgba(255,255,255,.06) 0,rgba(255,255,255,.06) 1px,rgba(255,255,255,0) 1px,rgba(255,255,255,0) 18px),repeating-linear-gradient(45deg,rgba(255,255,255,.05) 0,rgba(255,255,255,.05) 1px,rgba(255,255,255,0) 1px,rgba(255,255,255,0) 18px)}
.bt{position:relative;@flex;@between;@acenter;}
.crown{@flex;@center;width:42px;height:42px;border-radius:14px;background:rgba(246,196,83,.14);border:1px solid rgba(246,196,83,.45);color:#f6c453}
.crown svg{width:22px;height:22px}
.bt .clk{text-align:left}
.bt #sn-clock{font-size:20px}
.bt #sn-clock small{color:#f6c453}
.bt #sn-date{font-size:11px;opacity:.8}
.wel{position:relative;margin-top:22px;text-align:center;font-size:14.5px;color:#ede4ff}
.crest{position:relative;z-index:2;@flex;@center;width:112px;height:112px;margin:-62px auto 0;border-radius:50%;background:#fff;border:3px solid #e0a93a;color:{C};box-shadow:0 0 0 7px #f6f2fb,0 24px 40px -18px rgba(76,29,149,.55)}
.crest img{display:block;max-width:70px;max-height:70px}
.crest svg{width:50px;height:50px}
.crest.plain{width:auto;min-width:112px;padding:0 16px;border-radius:30px}
.crest.plain img{max-width:150px}
.crest.ok{color:#15803d}
.crest.bye{color:#b45309}
.crest.warn{color:#dc2626}
.title{padding:12px 20px 0;text-align:center}
h1{font-size:28px;font-weight:800;line-height:1.3;color:{CD}}
h1.h1s{font-size:21px}
.orn{@flex;@center;margin:8px 0 6px}
.orn i{display:block;width:56px;height:1px;background:#e0a93a;opacity:.7}
.orn b{display:block;width:8px;height:8px;margin:0 10px;background:#e0a93a;@tr(rotate(45deg));}
.tag{font-size:14px;color:#7a6797}
.tick{@flex;@acenter;margin:16px 16px 0;padding:10px 14px;border-radius:14px;background:#fff;border:1px solid #efe7fa;border-right:3px solid #e0a93a;color:#6b5a88;font-size:13px;font-weight:700}
.tick svg{color:#e0a93a}
.body{padding:18px 16px 0}
.card{padding:18px 16px;border-radius:24px;background:#fff;border-top:3px solid #e0a93a;box-shadow:0 26px 50px -32px rgba(76,29,149,.5)}
.ch{@flex;@acenter;margin-bottom:16px;font-size:18px;font-weight:800;color:#1f1235}
.ch svg{width:22px;height:22px;margin-left:8px;color:#e0a93a}
.box .ic{color:{C}}
.box input{border:1.5px solid #ece4f6;border-radius:16px;background:#faf7fd;color:#1f1235}
.box input:focus{border-color:{C};background:#fff;box-shadow:0 0 0 4px {CF}}
.box input::-webkit-input-placeholder{color:#a497b8}
.box input::placeholder{color:#a497b8}
.eye{color:#a497b8}
.row{color:#7a6797}
.chk{color:#1f1235}
.chk i{border-color:#d8cbe8;background:#fff}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:#e0a93a}
.go{border-radius:16px;color:#fff;background-color:{C};background-image:linear-gradient(to left,{CD},{C});box-shadow:0 16px 30px -16px {CG}}
.go svg{color:#f6c453}
.pay{border-radius:16px;color:#2a0a55;background-color:#e0a93a;background-image:linear-gradient(to left,#c48a1f,#f6c453);box-shadow:0 14px 26px -16px rgba(196,138,31,.7)}
.btn2{border-radius:16px;color:{C};border:1.5px solid #ece4f6}
.vh{margin:0 0 12px;text-align:center}
.vh b{display:block;font-size:22px;font-weight:800;color:{CD}}
#sn-cards{margin:0 -5px;font-size:0}
.pc{display:inline-block;width:50%;padding:5px;vertical-align:top;font-size:15px;border:0!important;background:none}
.pc-tile{width:auto;padding:16px 6px 14px;border-radius:20px 20px 0 0;background-image:radial-gradient(rgba(255,255,255,.22) 1px,rgba(255,255,255,0) 1.6px);background-size:10px 10px}
.pc-tile b{font-size:28px}
.pc-tile small{margin-top:3px;font-size:12.5px}
.pc-tile i{width:40%;height:1px;margin:10px auto;background:rgba(255,255,255,.5)}
.pc-body{padding:12px 12px 14px;border-radius:0 0 20px 20px;background:#fff;box-shadow:0 16px 30px -24px rgba(76,29,149,.6)}
.pc-top{display:block}
.pc-name{display:block;font-size:15.5px;color:#1f1235}
.pc-badge{display:inline-block;margin:6px 0 0}
.pc-sub{margin-top:4px;font-size:12.5px}
.pc-desc{margin-top:6px;font-size:12px;line-height:1.7;color:#7a6797}
.empty{color:#a497b8;font-size:15px}
.dock{position:fixed;z-index:9;bottom:14px;left:50%;width:260px;margin-left:-130px;@flex;padding:6px;border-radius:999px;background:#1b0a38;box-shadow:0 18px 40px -14px rgba(27,10,56,.75)}
.dock a{@grow;@flex;@center;height:48px;border-radius:999px;font-size:14px;font-weight:800;color:#c4b5fd}
.dock a svg{width:20px;height:20px;margin-left:7px}
.dock a.on{color:#1b0a38;background-color:#e0a93a;background-image:linear-gradient(to left,#c48a1f,#f6c453)}
.foot{margin:26px 18px 0;color:#7a6797}
.about{padding:16px;border-radius:20px;background:#fff;border:1px solid #efe7fa}
.logo-s{width:50px;height:50px;margin-left:14px;border-radius:50%;border:2px solid #e0a93a;color:{C}}
.rights a{color:#1f1235}
.rights a svg{color:#e0a93a}
.rights .wa svg{color:#16a34a}
.mt{opacity:.75}
.info{text-align:center}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#1f1235}
.sub{margin-top:4px;font-size:13.5px;color:#7a6797}
.msg{font-size:15.5px;font-weight:700;color:#1f1235}
.list{margin-top:14px;text-align:right}
.li{padding:12px 4px}
.li+.li{border-top:1px dashed #e9dcf6}
.li>span{font-size:13.5px;font-weight:700;color:#7a6797}
.li>span svg{width:20px;height:20px;margin-left:9px;color:#e0a93a}
.li>b{margin-right:10px;font-size:14.5px;font-weight:800;color:#1f1235}
.count{margin-top:12px;padding:14px 16px;border-radius:18px;background:#faf7fd;border:1px solid #efe7fa;text-align:right}
.ct{color:#1f1235}
.ct b{color:{C}}
.bar{background:#efe7fa}
.bar i{background-color:#e0a93a;background-image:linear-gradient(to left,#c48a1f,#f6c453)}
.info .go{margin-top:18px}
@media (max-width:359px){h1{font-size:24px}.pc{width:100%}.crest{width:96px;height:96px;margin-top:-54px}}

CSS,
            'sunset' => <<<'CSS'
body{background:#fff5ee;color:#3a1a0c}
.sky{position:absolute;top:0;right:0;left:0;height:330px;overflow:hidden;background-color:{C};background-image:linear-gradient(180deg,{CD} 0%,{C} 55%,{C2} 100%)}
.sky i{position:absolute;display:block}
.sky .sun{left:50%;bottom:40px;width:170px;height:170px;margin-left:-85px;border-radius:50%;background:radial-gradient(circle,#fffbeb 0,#fde68a 34%,rgba(253,230,138,0) 70%)}
.sky .cl{top:18px;right:-56px;width:120px;height:24px;border-radius:999px;background:rgba(255,255,255,.16);box-shadow:-330px 40px 0 -4px rgba(255,255,255,.12)}
.sky .m1{bottom:-204px;right:-60px;width:260px;height:260px;background:rgba(124,45,18,.42);@tr(rotate(45deg));}
.sky .m2{bottom:-272px;left:-80px;width:300px;height:300px;background:rgba(67,20,7,.5);@tr(rotate(45deg));}
.sky .m3{bottom:-220px;right:34%;width:240px;height:240px;background:rgba(67,20,7,.62);@tr(rotate(45deg));}
.hello{position:relative;padding:26px 20px 0;text-align:center;color:#fff}
.logo{@flex;@center;width:66px;height:66px;margin:0 auto 10px;border-radius:22px;background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.35);color:#fff;box-shadow:0 14px 30px -18px rgba(67,20,7,.7)}
.logo img{display:block;max-width:48px;max-height:48px}
.logo svg{width:34px;height:34px}
.logo.plain{width:auto;height:auto;min-height:60px;background:none;border:0;box-shadow:none}
.logo.plain img{max-width:140px;max-height:70px}
h1{font-size:27px;font-weight:800;line-height:1.3;text-shadow:0 2px 16px rgba(67,20,7,.35)}
.tag{margin-top:3px;font-size:14px;opacity:.94}
.chips{position:relative;@flex;@jcenter;margin-top:16px}
.chips a{@flex;@acenter;height:40px;margin:0 5px;padding:0 16px;border-radius:999px;background:rgba(255,255,255,.18);border:1px solid rgba(255,255,255,.35);color:#fff;font-size:14px;font-weight:800}
.chips a svg{width:18px;height:18px;margin-left:6px}
.chips a.on{background:#fff;border-color:#fff;color:{CD}}
.body{position:relative;padding:20px 14px 0}
.ticket{position:relative;border-radius:24px;background:#fff;box-shadow:0 28px 50px -28px rgba(124,45,18,.6)}
.th{@flex;@between;@acenter;padding:18px 20px 12px}
.th>div>small{display:block;font-size:11.5px;font-weight:700;color:#c2410c}
.th>div>b{display:block;font-size:18px;font-weight:800;color:#3a1a0c}
.tl{text-align:left}
.tl #sn-clock{font-size:20px;color:#3a1a0c}
.tl #sn-clock small{color:#c2410c}
.tl #sn-date{display:block;font-size:11px;color:#9a6a52}
.perf{position:relative;height:24px}
.perf:before,.perf:after{content:"";position:absolute;top:0;width:24px;height:24px;border-radius:50%;background:#fff5ee}
.perf:before{right:-12px}
.perf:after{left:-12px}
.perf i{position:absolute;top:11px;right:20px;left:20px;border-top:2px dashed #fbd5bd}
.tb{padding:8px 18px 20px}
.box .ic{color:{C}}
.box input{border:0;border-bottom:2px solid #fde0cc;border-radius:14px 14px 6px 6px;background:#fff7f1;color:#3a1a0c}
.box input:focus{border-bottom-color:{C};background:#fff1e6}
.box input::-webkit-input-placeholder{color:#c4a08e}
.box input::placeholder{color:#c4a08e}
.eye{color:#c49a85}
.row{color:#9a6a52}
.chk{color:#3a1a0c}
.chk i{border-color:#f3c9ae;background:#fff}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:{C}}
.go{border-radius:16px;color:#fff;background-color:{C};background-image:linear-gradient(to left,{CD},{C},#f43f5e);box-shadow:0 16px 30px -16px {CG}}
.pay{border-radius:16px;color:#7c2d12;background:#fff1e6;border:1.5px dashed #fdba74}
.btn2{border-radius:16px;color:#c2410c;border:1.5px solid #fde0cc}
.tick{@flex;@acenter;margin-top:14px;padding:10px 16px;border-radius:999px;background:#fff;border:1px solid #fde4d3;color:#9a6a52;font-size:13px;font-weight:700}
.tick svg{color:#f59e0b}
.vh{margin:0 4px 16px;color:#fff;text-shadow:0 2px 12px rgba(67,20,7,.45)}
.vh b{display:block;font-size:22px;font-weight:800}
.vh small{font-size:13.5px;opacity:.95}
.pc{position:relative;margin-bottom:14px;border-radius:18px;background:#fff;border:0!important;overflow:visible;box-shadow:0 16px 30px -24px rgba(124,45,18,.65)}
.pc:before,.pc:after{content:"";position:absolute;z-index:1;right:86px;width:20px;height:20px;border-radius:50%;background:#fff5ee}
.pc:before{top:-10px}
.pc:after{bottom:-10px}
.pc-tile{width:96px;padding:14px 4px;border-radius:0 18px 18px 0;border-left:2px dashed rgba(255,255,255,.7)}
.pc-tile b{font-size:26px}
.pc-tile small{margin-top:2px;font-size:12px}
.pc-tile i{width:44%;height:1px;margin:9px auto;background:rgba(255,255,255,.55)}
.pc-body{padding:14px 16px 12px}
.pc-name{font-size:16.5px;color:#3a1a0c}
.pc-sub{margin-top:2px;font-size:13px}
.pc-desc{margin-top:6px;font-size:12.5px;line-height:1.7;color:#9a6a52}
.empty{color:#c4a08e}
.foot{position:relative;margin:26px 18px 0;color:#9a6a52}
.logo-s{width:50px;height:50px;margin-left:14px;border-radius:16px;background:#fff;border:1px dashed #fbd5bd;color:{C}}
.rights{padding-top:12px;border-top:2px dashed #fde4d3}
.rights a{color:#3a1a0c}
.rights a svg{color:{C}}
.rights .wa svg{color:#16a34a}
.mt{opacity:.75}
.hello.sm{padding-top:22px}
.hello.sm .logo{width:54px;height:54px;border-radius:18px}
.hello.sm .logo svg{width:28px;height:28px}
.hello.sm h1{font-size:22px}
.info{margin-top:52px;padding:0 18px 22px;text-align:center}
.stamp{@flex;@center;width:100px;height:100px;margin:0 auto 12px;border-radius:50%;background:#fff;border:3px double {C};color:{C};@tr(translateY(-50px) rotate(-10deg));margin-bottom:-36px;box-shadow:0 14px 30px -18px rgba(124,45,18,.6)}
.stamp svg{width:46px;height:46px}
.stamp.ok{border-color:#16a34a;color:#16a34a}
.stamp.bye{border-color:#d97706;color:#d97706}
.stamp.warn{border-color:#dc2626;color:#dc2626}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#3a1a0c}
.sub{margin-top:4px;font-size:13.5px;color:#9a6a52}
.msg{font-size:15.5px;font-weight:700;color:#3a1a0c}
.pass{margin:16px -2px 0;padding-top:12px;border-top:2px dashed #fde4d3;text-align:right;font-size:0}
.pass .li{display:inline-block;vertical-align:top;width:50%;padding:8px 6px 10px;font-size:15px}
.pass .li>span{font-size:11.5px;font-weight:700;color:#c2410c}
.pass .li>span svg{width:15px;height:15px;margin-left:5px}
.pass .li>b{display:block;margin-top:2px;font-size:15px;font-weight:800;color:#3a1a0c;text-align:right}
.count{margin-top:12px;padding:14px 16px;border-radius:16px;background:#fff7f1;text-align:right}
.ct{color:#3a1a0c}
.ct b{color:{C}}
.bar{background:#fde4d3}
.bar i{background-color:{C};background-image:linear-gradient(to left,{CD},{C},#f43f5e)}
.info .go{margin-top:18px}
@media (max-width:359px){h1{font-size:23px}.th b{font-size:16px}.pc:before,.pc:after{right:76px}.pc-tile{width:86px}.chips a{padding:0 12px}}

CSS,
            'glass' => <<<'CSS'
body{background:#eef0fb;color:#1e1b4b}
.aurora{position:fixed;top:0;right:0;bottom:0;left:0;overflow:hidden;background:#eef0fb}
.aurora i{position:absolute;display:block;border-radius:50%}
.aurora .a1{top:-140px;right:-90px;width:380px;height:380px;background:radial-gradient(circle,{C} 0,rgba(238,240,251,0) 66%);opacity:.6}
.aurora .a2{top:170px;left:-160px;width:400px;height:400px;background:radial-gradient(circle,#f472b6 0,rgba(238,240,251,0) 66%);opacity:.42}
.aurora .a3{bottom:-180px;right:-80px;width:440px;height:440px;background:radial-gradient(circle,#38bdf8 0,rgba(238,240,251,0) 66%);opacity:.45}
.aurora .a4{top:42%;left:30%;width:240px;height:240px;background:radial-gradient(circle,{C2} 0,rgba(238,240,251,0) 66%);opacity:.38}
.app{padding:14px 14px 28px}
.p-login .app{padding-bottom:110px}
.cap{position:relative;@flex;@acenter;padding:10px 12px;border-radius:22px;background:rgba(255,255,255,.62);border:1px solid rgba(255,255,255,.85);@blur(16px);box-shadow:0 14px 34px -24px rgba(30,27,75,.5)}
.logo{@flex;@center;@none;width:44px;height:44px;border-radius:14px;color:#fff;background-color:{C};background-image:linear-gradient(135deg,{C},{C2});box-shadow:0 8px 18px -10px {CG}}
.logo img{display:block;max-width:32px;max-height:32px}
.logo svg{width:24px;height:24px}
.logo.plain{width:auto;min-width:44px;background:none;box-shadow:none}
.logo.plain img{max-width:80px;max-height:44px}
.nm{@grow;min-width:0;margin-right:10px}
.nm b{display:block;font-size:15.5px;font-weight:800;line-height:1.35;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.nm small{display:block;font-size:11.5px;color:#5b5a8c}
.led{display:inline-block;width:7px;height:7px;margin-left:5px;border-radius:50%;background:#22c55e;vertical-align:1px}
.cap .clk{@none;margin-right:8px;text-align:left}
.cap #sn-clock{font-size:17px}
.cap #sn-clock small{color:{C}}
.cap #sn-date{font-size:10.5px;color:#5b5a8c}
.hero{position:relative;padding:28px 10px 18px;text-align:center}
h1{font-size:28px;font-weight:800;line-height:1.3;color:#1e1b4b}
.tag{margin-top:8px;font-size:14px;color:#4c4a7d}
.body{position:relative}
.glass{position:relative;padding:20px 16px;border-radius:28px;background:rgba(255,255,255,.6);border:1px solid rgba(255,255,255,.88);@blur(18px);box-shadow:0 30px 60px -36px rgba(30,27,75,.55)}
.box .ic{color:{C}}
.box input{border:1px solid rgba(255,255,255,.95);border-radius:18px;background:rgba(255,255,255,.72);color:#1e1b4b}
.box input:focus{border-color:{C};background:#fff;box-shadow:0 0 0 4px {CF}}
.box input::-webkit-input-placeholder{color:#8a88b5}
.box input::placeholder{color:#8a88b5}
.eye{color:#8a88b5}
.row{color:#5b5a8c}
.chk{color:#1e1b4b}
.chk i{border-color:#c7c5ea;background:rgba(255,255,255,.8)}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:{C}}
.go{border-radius:18px;color:#fff;background-color:{C};background-image:linear-gradient(120deg,{C} 0%,{C2} 100%);box-shadow:0 18px 34px -16px {CG}}
.pay{border-radius:18px;color:#1e1b4b;background:rgba(255,255,255,.82);border:1px solid #fff;box-shadow:0 12px 24px -18px rgba(30,27,75,.5)}
.pay svg{color:{C}}
.btn2{border-radius:18px;color:{C};border:1px dashed rgba(79,70,229,.35)}
.tick{@flex;@acenter;margin-top:14px;padding:10px 16px;border-radius:18px;background:rgba(255,255,255,.55);border:1px solid rgba(255,255,255,.85);@blur(12px);color:#4c4a7d;font-size:13px;font-weight:700}
.tick svg{color:#f59e0b}
.vh{padding:6px 6px 14px;text-align:center}
.vh b{display:block;font-size:24px;font-weight:800}
.vh small{font-size:13px;color:#5b5a8c}
.pc{@acenter;margin-bottom:12px;padding:12px;border-radius:24px;background:rgba(255,255,255,.62);border:1px solid rgba(255,255,255,.9)!important;@blur(14px);box-shadow:0 18px 34px -28px rgba(30,27,75,.6)}
.pc-tile{width:88px;height:88px;padding:0;border-radius:50%;box-shadow:0 12px 24px -14px rgba(30,27,75,.65);background-image:linear-gradient(150deg,rgba(255,255,255,.35),rgba(255,255,255,0) 60%)}
.pc-tile b{font-size:20px}
.pc-tile small{font-size:10.5px}
.pc-tile i{width:36%;height:1px;margin:5px auto;background:rgba(255,255,255,.6)}
.pc-tile i+b{font-size:16px}
.pc-body{padding:2px 14px 2px 4px}
.pc-name{font-size:16.5px;color:#1e1b4b}
.pc-sub{margin-top:2px;font-size:13px}
.pc-desc{margin-top:4px;font-size:12.5px;line-height:1.7;color:#5b5a8c}
.empty{color:#8a88b5}
.float{position:fixed;z-index:9;bottom:16px;left:50%;width:236px;margin-left:-118px;@flex;padding:6px;border-radius:999px;background:rgba(255,255,255,.72);border:1px solid rgba(255,255,255,.95);@blur(18px);box-shadow:0 20px 40px -18px rgba(30,27,75,.55)}
.float a{@grow;@flex;@center;height:50px;border-radius:999px;font-size:13.5px;font-weight:800;color:#5b5a8c}
.float a svg{width:20px;height:20px;margin-left:6px}
.float a.on{color:#fff;background-color:{C};background-image:linear-gradient(120deg,{C},{C2})}
.foot{position:relative;margin:24px 4px 0;color:#5b5a8c}
.about{padding:14px;border-radius:22px;background:rgba(255,255,255,.5);border:1px solid rgba(255,255,255,.8)}
.logo-s{width:46px;height:46px;margin-left:12px;border-radius:14px;color:#fff;background-color:{C};background-image:linear-gradient(135deg,{C},{C2})}
.rights a{color:#1e1b4b}
.rights a svg{color:{C}}
.rights .wa svg{color:#16a34a}
.mt{opacity:.75}
.info{margin-top:18px;text-align:center}
.badge{@flex;@center;width:86px;height:86px;margin:4px auto 14px;border-radius:28px;color:#fff;background-color:{C};background-image:linear-gradient(135deg,{C},{C2});box-shadow:0 18px 34px -16px {CG}}
.badge svg{width:42px;height:42px}
.badge.ok{background-color:#16a34a;background-image:linear-gradient(135deg,#22c55e,#14b8a6);box-shadow:0 18px 34px -16px rgba(34,197,94,.55)}
.badge.bye{background-color:#f59e0b;background-image:linear-gradient(135deg,#f59e0b,#f472b6);box-shadow:0 18px 34px -16px rgba(245,158,11,.5)}
.badge.warn{background-color:#ef4444;background-image:linear-gradient(135deg,#ef4444,#f472b6);box-shadow:0 18px 34px -16px rgba(239,68,68,.5)}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#1e1b4b}
.sub{margin-top:4px;font-size:13.5px;color:#5b5a8c}
.msg{font-size:15.5px;font-weight:700;color:#1e1b4b}
.tiles{margin:16px -4px 0;text-align:right;font-size:0}
.tiles .li{display:inline-block;vertical-align:top;width:50%;min-height:80px;padding:12px;border:4px solid transparent;border-radius:22px;-webkit-background-clip:padding-box;background-clip:padding-box;background-color:rgba(255,255,255,.7);font-size:15px}
.p-alogin .tiles .li:first-child,.p-status .tiles .li:first-child,.p-status .tiles .li:nth-last-child(-n+2){width:100%;min-height:0}
.tiles .li>span{font-size:12.5px;font-weight:700;color:#5b5a8c}
.tiles .li>span svg{width:18px;height:18px;margin-left:6px;color:{C}}
.tiles .li>b{display:block;margin-top:6px;font-size:15px;font-weight:800;color:#1e1b4b;text-align:right}
.count{margin-top:12px;padding:14px 16px;border-radius:20px;background:rgba(255,255,255,.7);text-align:right}
.ct{color:#1e1b4b}
.ct b{color:{C}}
.bar{background:rgba(79,70,229,.12)}
.bar i{background-color:{C};background-image:linear-gradient(120deg,{C},{C2})}
.info .go{margin-top:16px}
@media (max-width:359px){h1{font-size:24px}.tiles .li{width:100%;min-height:0}.pc-tile{width:78px;height:78px}}

CSS,
            'minimal' => <<<'CSS'
body{background:#fff;color:#111}
.app{padding:0 22px 28px}
.mast{position:relative;padding-top:20px}
.mrow{@flex;@between;@acenter;}
.brand{@flex;@acenter;min-width:0;font-size:13.5px;font-weight:800;color:#111}
.brand b{overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.logo{@flex;@center;@none;width:30px;height:30px;margin-left:9px;border-radius:9px;background:#111;color:#fff}
.logo img{display:block;max-width:24px;max-height:24px}
.logo svg{width:17px;height:17px}
.logo.plain{width:auto;height:auto;background:none}
.logo.plain img{max-width:70px;max-height:30px}
.mrow .clk{@none;margin-right:10px;text-align:left}
.mrow #sn-clock{font-size:14px;color:#111}
.mrow #sn-date{font-size:10.5px;color:#9ca3af}
.over{margin-top:40px;font-size:13.5px;font-weight:700;color:{C}}
h1{margin-top:4px;font-size:38px;font-weight:800;line-height:1.15;color:#111}
.tag{margin-top:12px;font-size:15px;line-height:1.7;color:#6b7280}
.rule{display:block;width:48px;height:3px;margin-top:22px;background:{C}}
.tabs{@flex;margin-top:30px;border-bottom:1px solid #e5e7eb}
.tabs a{position:relative;margin-left:28px;padding:10px 0 12px;font-size:15px;font-weight:700;color:#9ca3af}
.tabs a svg{display:none}
.tabs a.on{color:#111}
.tabs a.on:after{content:"";position:absolute;right:0;left:0;bottom:-1px;height:2px;background:#111}
.body{padding-top:26px}
.step{@flex;@acenter;margin-bottom:18px;font-size:14px;font-weight:700;color:#111}
.step b{margin-left:10px;padding:1px 9px;border:1px solid #111;border-radius:999px;font-size:11.5px;line-height:1.6}
.lbl{margin-bottom:2px;font-size:12.5px;color:#6b7280}
.fld{margin-bottom:20px}
.box .ic{display:none}
.box input{height:50px;padding:0 0 0 46px;border:0;border-bottom:1.5px solid #d1d5db;border-radius:0;background:transparent;font-size:17px;color:#111}
.box input:focus{border-bottom-color:#111}
.box input::-webkit-input-placeholder{color:#c4c8cf}
.box input::placeholder{color:#c4c8cf}
.eye{left:-8px;color:#6b7280}
.row{margin:0 0 20px;color:#6b7280}
.chk{color:#111}
.chk i{border-color:#9ca3af;border-radius:4px;background:#fff}
.chk input:checked+i{background:#111;border-color:#111}
.safe svg{color:#111}
.err{border-radius:6px}
.go{@between;padding:0 20px;border-radius:6px;color:#fff;background:#111}
.go svg{margin-right:0}
.go .spin{margin-right:0}
.pay{@between;padding:0 20px;border-radius:6px;color:#111;background:#fff;border:1.5px solid #111}
.pay svg,.pay img{margin-right:0}
.btn2{border-radius:6px;color:#111;border:1px solid #e5e7eb}
.tick{@flex;@acenter;margin-top:24px;padding:12px 0;border-top:1px solid #f3f4f6;border-bottom:1px solid #f3f4f6;color:#6b7280;font-size:13px}
.tick svg{color:{C}}
#sn-cards{border-top:2px solid #111}
.pc{display:block;padding:16px 0;border:0!important;border-bottom:1px solid #e5e7eb!important;background:none;border-radius:0}
.pc-tile{display:none}
.pc-top{@acenter;}
.pc-name{@grow;font-size:17px;color:#111}
.pc-badge{margin:0 8px}
.pc-price{display:block;@none;font-size:18px;font-weight:800;color:#111!important}
.pc-speed{display:inline-block;margin-top:5px;padding:1px 10px;border-radius:999px;background:#f3f4f6;font-size:12px;font-weight:700;color:#374151}
.pc-sub{display:inline-block;margin:5px 8px 0 0;font-size:12.5px}
.pc-desc{margin-top:6px;font-size:13px;line-height:1.7;color:#6b7280}
.empty{color:#9ca3af}
.foot{margin-top:36px;padding-top:20px;border-top:1px solid #e5e7eb;color:#6b7280}
.logo-s{width:42px;height:42px;margin-left:14px;border-radius:12px;background:#111;color:#fff}
.about p{font-size:13px}
.rights a{color:#111;border-bottom:1px solid #d1d5db}
.mt{color:#9ca3af}
.mast.sm{padding-bottom:4px}
.info{padding-top:34px}
.badge{@flex;@center;width:56px;height:56px;border-radius:16px;background:#111;color:#fff}
.badge svg{width:28px;height:28px}
.badge.ok{background:#16a34a}
.badge.bye{background:#d97706}
.badge.warn{background:#dc2626}
h2{margin-top:22px;font-size:32px;font-weight:800;line-height:1.2;color:#111}
.sub{margin-top:10px;font-size:15px;line-height:1.7;color:#6b7280}
.msg{font-size:17px;font-weight:700;color:#111}
.ledger{margin-top:24px;border-top:2px solid #111}
.ledger .li{padding:14px 0;border-bottom:1px solid #e5e7eb}
.ledger .li>span{@grow;min-width:0;font-size:14px;font-weight:600;color:#6b7280}
.ledger .li>span svg{display:none}
.ledger .li>span:after{content:"";@grow;height:0;margin:0 12px;border-bottom:1.5px dotted #d1d5db}
.ledger .li>b{@none;font-size:15.5px;font-weight:800;color:#111}
.count{margin-top:18px}
.ct{color:#111;font-weight:700}
.ct b{color:#6b7280}
.bar{height:3px;border-radius:0;background:#e5e7eb}
.bar i{border-radius:0;background:#111}
.info .go{margin-top:24px}
@media (max-width:359px){.app{padding:0 16px 24px}h1{font-size:31px}h2{font-size:27px}}

CSS,
            'carbon' => <<<'CSS'
body{background:#09090b;color:#e4e4e7}
.grid{position:absolute;top:0;right:0;left:0;height:460px;overflow:hidden;background-image:linear-gradient(rgba(255,255,255,.045) 1px,rgba(0,0,0,0) 1px),linear-gradient(90deg,rgba(255,255,255,.045) 1px,rgba(0,0,0,0) 1px);background-size:24px 24px}
.grid i{position:absolute;top:-120px;left:-80px;width:360px;height:360px;border-radius:50%;background:radial-gradient(circle,{CA} 0,rgba(9,9,11,0) 66%)}
.grid:after{content:"";position:absolute;right:0;bottom:0;left:0;height:200px;background:linear-gradient(180deg,rgba(9,9,11,0),#09090b)}
.hud{position:relative;padding:14px 14px 0}
.hb{position:relative;@flex;@between;@acenter;padding:9px 12px;background:rgba(20,20,23,.92);border:1px solid #27272a;font-size:12.5px;font-weight:700;color:#a1a1aa}
.hb:before{content:"";position:absolute;top:-1px;right:-1px;border-top:12px solid #09090b;border-left:12px solid transparent}
.hb:after{content:"";position:absolute;bottom:-1px;left:-1px;border-bottom:12px solid #09090b;border-right:12px solid transparent}
.hb>b{@grow;min-width:0;margin:0 12px;color:#fafafa;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;text-align:center}
.st{@flex;@acenter;color:{C}}
.dot{display:inline-block;width:8px;height:8px;margin-left:7px;border-radius:50%;background:{C};box-shadow:0 0 10px {C};@anim(snBlink 1.6s ease-in-out infinite);}
.hb .clk{@none;text-align:left}
.hb #sn-clock{font-family:"Courier New",Courier,monospace;font-size:15px;color:#fafafa}
.hb #sn-clock small{color:{C}}
.hb #sn-date{display:none}
.hm{@flex;@acenter;margin-top:22px;padding:0 4px}
.hex{position:relative;@none;width:86px;height:86px;margin-left:16px}
.hex:before{content:"";position:absolute;top:12px;right:12px;bottom:12px;left:12px;border:2px solid {C};background:rgba(20,20,23,.92);@tr(rotate(45deg));box-shadow:0 0 22px {CA}}
.logo{position:absolute;top:0;right:0;bottom:0;left:0;@flex;@center;color:{C}}
.logo img{display:block;max-width:42px;max-height:42px}
.logo svg{width:32px;height:32px}
.logo.plain img{max-width:70px;max-height:60px}
.ht{min-width:0}
.ht small{display:block;font-size:12.5px;font-weight:700;color:{C}}
h1{font-size:25px;font-weight:800;line-height:1.3;color:#fafafa}
.tag{font-size:13px;color:#a1a1aa}
.meter{@flex;@acenter;margin:20px 4px 0;font-size:11.5px;color:#a1a1aa}
.meter i{@grow;display:block;height:8px;margin:0 10px;padding:1px;background:#121214;border:1px solid #27272a}
.meter i b{display:block;width:92%;height:100%;background:repeating-linear-gradient(90deg,{C} 0,{C} 5px,rgba(0,0,0,0) 5px,rgba(0,0,0,0) 7px)}
.meter em{font-style:normal;font-family:"Courier New",Courier,monospace;color:{C}}
.hudtabs{position:relative;@flex;margin:18px 14px 0}
.hudtabs a{@grow;@flex;@center;height:46px;margin-left:8px;border:1px solid #27272a;background:#121214;font-size:14px;font-weight:800;color:#a1a1aa}
.hudtabs a:last-child{margin-left:0}
.hudtabs a svg{width:18px;height:18px;margin-left:7px}
.hudtabs a.on{color:#09090b;background:{C};border-color:{C};box-shadow:0 0 20px {CA}}
.body{position:relative;padding:16px 14px 0}
.frame{position:relative;padding:20px 16px 18px;background:#111113;border:1px solid #27272a}
.frame:before,.frame:after{content:"";position:absolute;width:20px;height:20px;border:2px solid {C}}
.frame:before{top:-2px;right:-2px;border-left:0;border-bottom:0}
.frame:after{bottom:-2px;left:-2px;border-right:0;border-top:0}
.ft{display:block;margin-bottom:14px;font-size:13.5px;font-weight:800;color:{C}}
.lbl{font-size:12px;color:#a1a1aa}
.box .ic{color:{C}}
.box input{height:54px;border:1px solid #2c2c31;border-radius:0;background:#09090b;color:#fafafa}
.box input:focus{border-color:{C};box-shadow:0 0 0 1px {C},0 0 18px {CA}}
.box input::-webkit-input-placeholder{color:#52525b}
.box input::placeholder{color:#52525b}
.eye{color:#71717a}
.row{color:#a1a1aa}
.chk{color:#e4e4e7}
.chk i{border-color:#3f3f46;border-radius:2px;background:#09090b}
.chk input:checked+i{background:{C};border-color:{C}}
.chk input:checked+i:after{border-color:#09090b}
.safe svg{color:{C}}
.err{border-radius:0;background:rgba(239,68,68,.1);border-color:rgba(239,68,68,.4);border-right-color:#ef4444;color:#fca5a5;box-shadow:none}
.err:before{border-radius:0}
.go{z-index:0;color:#09090b;background:none}
.go:before{content:"";position:absolute;z-index:-1;top:0;right:8px;bottom:0;left:8px;background:{C};@tr(skewX(-14deg));box-shadow:0 0 24px {CA}}
.pay{z-index:0;color:#09090b;background:none}
.pay:before{content:"";position:absolute;z-index:-1;top:0;right:8px;bottom:0;left:8px;background:#facc15;@tr(skewX(-14deg));}
.btn2{border-radius:0;color:{C};border:1px dashed #3f3f46}
.tick{@flex;@acenter;margin-top:14px;padding:10px 14px;background:#111113;border:1px solid #27272a;border-right:3px solid {C};color:#a1a1aa;font-size:13px;font-weight:700}
.tick svg{color:#facc15}
.pc{position:relative;margin-bottom:12px;background:#111113;border:1px solid #27272a!important;border-radius:0}
.pc-tile{width:92px;padding:14px 4px;background-image:repeating-linear-gradient(135deg,rgba(0,0,0,.14) 0,rgba(0,0,0,.14) 4px,rgba(0,0,0,0) 4px,rgba(0,0,0,0) 8px)}
.pc-tile b{font-family:"Courier New",Courier,monospace;font-size:26px}
.pc-tile small{margin-top:3px;font-size:12px}
.pc-tile i{width:46%;height:2px;margin:9px auto;background:rgba(0,0,0,.25)}
.pc-body{padding:13px 14px 12px}
.pc-name{font-size:16px;color:#fafafa}
.pc-sub{margin-top:2px;font-size:12.5px}
.pc-desc{margin-top:6px;font-size:12.5px;line-height:1.7;color:#a1a1aa}
.empty{color:#71717a}
.foot{position:relative;margin:26px 14px 0;color:#a1a1aa}
.about{padding:14px;border:1px solid #27272a;background:#111113}
.logo-s{width:46px;height:46px;margin-left:12px;border:1px solid {C};color:{C}}
.rights a{color:#fafafa}
.rights a svg{color:{C}}
.mt{font-family:"Courier New",Courier,monospace;color:#71717a}
.info{text-align:center;padding-top:26px}
.hex.big{width:110px;height:110px;margin:0 auto 14px}
.hex.big:before{top:16px;right:16px;bottom:16px;left:16px}
.hex.big .logo svg{width:40px;height:40px}
.hex.ok .logo{color:#4ade80}
.hex.ok:before{border-color:#4ade80;box-shadow:0 0 22px rgba(74,222,128,.3)}
.hex.bye .logo{color:#fbbf24}
.hex.bye:before{border-color:#fbbf24;box-shadow:0 0 22px rgba(251,191,36,.3)}
.hex.warn .logo{color:#f87171}
.hex.warn:before{border-color:#f87171;box-shadow:0 0 22px rgba(248,113,113,.3)}
h2{font-size:22px;font-weight:800;line-height:1.35;color:#fafafa}
.sub{margin-top:4px;font-size:13.5px;color:#a1a1aa}
.msg{font-size:15.5px;font-weight:700;color:#fafafa}
.hudl{margin-top:16px;text-align:right}
.hudl .li{margin-bottom:6px;padding:11px 12px;background:#09090b;border:1px solid #1f1f23;border-right:2px solid {C}}
.hudl .li>span{font-size:13px;font-weight:700;color:#a1a1aa}
.hudl .li>span svg{width:18px;height:18px;margin-left:8px;color:{C}}
.hudl .li>b{margin-right:10px;font-size:14.5px;font-weight:800;color:#fafafa}
.count{margin-top:12px;padding:12px 14px;background:#09090b;border:1px solid #27272a;text-align:right}
.ct{color:#e4e4e7}
.ct b{color:{C}}
.bar{border-radius:0;background:#18181b}
.bar i{border-radius:0;background:repeating-linear-gradient(90deg,{C} 0,{C} 6px,rgba(0,0,0,0) 6px,rgba(0,0,0,0) 8px)}
.info .go{margin-top:18px}
@kf snBlink{50%{opacity:.35}}
@media (max-width:359px){h1{font-size:21px}.hex{width:72px;height:72px}.hex:before{top:10px;right:10px;bottom:10px;left:10px}.hb>b{display:none}}

CSS,
            default => <<<'CSS'
body{background:#eef8f4;color:#0f2e26}
.app{padding:18px 16px 28px}
.p-login .app{padding-bottom:106px}
.appbar{@flex;@between;@acenter;}
.hi{min-width:0}
.hi small{display:block;font-size:13px;color:#5f7d74}
h1{font-size:24px;font-weight:800;line-height:1.3;color:#0f2e26;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}
.ava{@flex;@center;@none;width:54px;height:54px;margin-right:12px;border-radius:18px;background:#fff;color:{C};box-shadow:0 12px 26px -16px rgba(15,46,38,.5)}
.ava img{display:block;max-width:40px;max-height:40px}
.ava svg{width:28px;height:28px}
.ava.plain{width:auto;min-width:54px;padding:0 6px;background:none;box-shadow:none}
.ava.plain img{max-width:90px;max-height:54px}
.hero{position:relative;margin-top:18px;padding:18px;border-radius:26px;overflow:hidden;color:#fff;background-color:{C};background-image:linear-gradient(135deg,{CD} 0%,{C} 50%,{C2} 100%);box-shadow:0 24px 44px -26px {CG}}
.hero .b1,.hero .b2{position:absolute;display:block;border-radius:50%;background:rgba(255,255,255,.12)}
.hero .b1{top:-46px;left:-34px;width:140px;height:140px}
.hero .b2{bottom:-56px;left:84px;width:100px;height:100px}
.hc{position:relative;@flex;@between;@astart;}
.hc>b{font-size:17px;font-weight:800;line-height:1.55}
.hc .clk{@none;margin-right:12px;text-align:left}
.hc #sn-clock{font-size:22px}
.hc #sn-date{font-size:11px;opacity:.85}
.live{position:relative;@flex;@acenter;margin-top:14px;font-size:13px;font-weight:700;opacity:.95}
.live .dot{display:inline-block;width:9px;height:9px;margin-left:8px;border-radius:50%;background:#fff;box-shadow:0 0 0 4px rgba(255,255,255,.25)}
.quick{@flex;margin-top:18px}
.qa{@grow;display:block;text-align:center;font-size:12.5px;font-weight:800;color:#3d5f55}
.qa span{@flex;@center;width:58px;height:58px;margin:0 auto 7px;border-radius:20px;background:#fff;color:{C};box-shadow:0 12px 24px -18px rgba(15,46,38,.55)}
.qa span svg{width:26px;height:26px}
.qa.on span{color:#fff;background-color:{C};background-image:linear-gradient(135deg,{C},{C2})}
.body{padding-top:18px}
.sheet{padding:18px 16px;border-radius:26px;background:#fff;box-shadow:0 22px 44px -32px rgba(15,46,38,.5)}
.sh b{display:block;font-size:19px;font-weight:800}
.sh small{display:block;margin-bottom:16px;font-size:13px;color:#5f7d74}
.box .ic{color:{C}}
.box input{border:0;border-radius:18px;background:#f0f7f4;color:#0f2e26}
.box input:focus{background:#fff;box-shadow:0 0 0 2px {C},0 0 0 6px {CF}}
.box input::-webkit-input-placeholder{color:#93aaa2}
.box input::placeholder{color:#93aaa2}
.eye{color:#93aaa2}
.row{color:#5f7d74}
.chk{color:#0f2e26}
.chk i{border-color:#c5dbd3;background:#fff}
.chk input:checked+i{background:{C};border-color:{C}}
.safe svg{color:{C}}
.go{border-radius:18px;color:#fff;background-color:{C};background-image:linear-gradient(to left,{CD},{C});box-shadow:0 16px 28px -16px {CG}}
.pay{border-radius:18px;color:{CD};background:{CL};border:1.5px solid {CL2}}
.btn2{border-radius:18px;color:{C};border:1.5px dashed {CL2}}
.tick{@flex;@acenter;margin-top:14px;padding:11px 16px;border-radius:18px;background:#fff;color:#5f7d74;font-size:13px;font-weight:700;box-shadow:0 14px 30px -28px rgba(15,46,38,.6)}
.tick svg{color:#f59e0b}
.vh{margin:2px 4px 14px}
.vh b{display:block;font-size:21px;font-weight:800}
.vh small{font-size:13px;color:#5f7d74}
.pc{@acenter;margin-bottom:12px;padding:12px;border-radius:22px;background:#fff;border:0!important;box-shadow:0 16px 32px -28px rgba(15,46,38,.6)}
.pc-tile{width:62px;height:62px;padding:0;border-radius:20px}
.pc-tile b{font-size:20px}
.pc-tile small{margin-top:1px;font-size:10.5px}
.pc-tile i,.pc-tile i+b,.pc-tile i+b+small{display:none}
.pc-body{padding:0 12px 0 0}
.pc-top{display:block}
.pc-top:after{content:"";display:block;clear:both}
.pc-name{display:block;font-size:16px;color:#0f2e26}
.pc-badge{display:inline-block;margin:6px 0 0}
.pc-price{display:block;float:left;margin-top:4px;padding:3px 12px;border-radius:999px;background:#f0f7f4;font-size:14px;font-weight:800}
.pc-sub{margin-top:2px;font-size:12.5px}
.pc-desc{margin-top:4px;font-size:12.5px;line-height:1.65;color:#5f7d74}
.empty{color:#93aaa2}
.tabbar{position:fixed;z-index:9;bottom:0;right:0;left:0;max-width:480px;margin:0 auto;@flex;padding:10px 30px 14px;background:#fff;border-radius:26px 26px 0 0;box-shadow:0 -14px 34px -18px rgba(15,46,38,.35)}
.tabbar a{@grow;@flex;@center;@col;font-size:12.5px;font-weight:800;color:#93aaa2}
.tabbar a svg{width:26px;height:26px;margin-bottom:2px}
.tabbar a.on{color:{C}}
.foot{margin:26px 4px 0;color:#5f7d74}
.about{padding:14px;border-radius:22px;background:#fff}
.logo-s{width:46px;height:46px;margin-left:12px;border-radius:16px;background:{CL};color:{C}}
.rights a{color:#0f2e26}
.rights a svg{color:{C}}
.rights .wa svg{color:#16a34a}
.mt{opacity:.75}
.hero.info{padding:22px 18px 24px;text-align:center}
.badge{position:relative;@flex;@center;width:76px;height:76px;margin:0 auto 12px;border-radius:24px;background:rgba(255,255,255,.2);border:1px solid rgba(255,255,255,.4);color:#fff}
.badge svg{width:38px;height:38px}
.badge.ok{background:#22c55e;border-color:rgba(255,255,255,.6)}
.badge.bye{background:#f59e0b;border-color:rgba(255,255,255,.6)}
.badge.warn{background:#ef4444;border-color:rgba(255,255,255,.6)}
h2{position:relative;font-size:22px;font-weight:800;line-height:1.35}
.sub{position:relative;margin-top:4px;font-size:13.5px;opacity:.92}
.msg{font-size:15.5px;font-weight:700;opacity:1}
.tiles{margin:0 -4px;text-align:right;font-size:0}
.tiles .li{display:inline-block;vertical-align:top;width:50%;min-height:84px;padding:12px 14px;border:4px solid transparent;border-radius:22px;-webkit-background-clip:padding-box;background-clip:padding-box;background-color:#fff;font-size:15px}
.p-alogin .tiles .li:first-child,.p-status .tiles .li:first-child,.p-status .tiles .li:nth-last-child(-n+2){width:100%;min-height:0}
.tiles .li>span{font-size:12.5px;font-weight:700;color:#5f7d74}
.tiles .li>span svg{width:22px;height:22px;margin-left:7px;padding:3px;border-radius:8px;background:{CL};color:{C}}
.tiles .li>b{display:block;margin-top:6px;font-size:15.5px;font-weight:800;color:#0f2e26;text-align:right}
.count{margin-top:10px;padding:14px 16px;border-radius:20px;background:#fff}
.ct{color:#0f2e26}
.ct b{color:{C}}
.count .bar{background:#e3f1eb}
.count .bar i{background-color:{C};background-image:linear-gradient(to left,{C},{C2})}
.body>.go{margin-top:14px}
@media (max-width:359px){h1{font-size:21px}.qa span{width:50px;height:50px}.tiles .li{width:100%;min-height:0}}

CSS,
        };
    }
}
