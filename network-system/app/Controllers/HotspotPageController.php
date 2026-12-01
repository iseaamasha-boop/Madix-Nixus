<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\I18n;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\MikroTik\Gateway;
use App\MikroTik\MikroTikException;
use App\Services\HotspotAds;
use App\Services\HotspotBundle;
use App\Services\HotspotPage;
use App\Services\HotspotThemes;
use App\Services\HotspotPageDeploy;
use App\Services\HotspotSdk;
use App\Services\JobRunner;
use App\Services\PortalService;

/**
 * صفحة الهوتسبوت على أجهزة MikroTik: «صفحة جاهزة» و«اربط صفحتي»، والنشر والاسترجاع على كل الأجهزة.
 */
final class HotspotPageController extends Controller
{
    public function index(Request $request): Response
    {
        [$scope, $params] = Auth::routerScope('r.id');
        $routers = DB::rows(
            "SELECT r.id, r.name, r.status, r.is_active, r.version,
                    d.mode AS d_mode, d.dir AS d_dir, d.status AS d_status, d.message AS d_message, d.created_at AS d_at, d.restored_at AS d_restored
             FROM routers r
             LEFT JOIN hotspot_page_deploys d ON d.id = (SELECT MAX(x.id) FROM hotspot_page_deploys x WHERE x.router_id = r.id)
             WHERE 1 = 1$scope ORDER BY r.name",
            $params
        );
        $ready = HotspotPage::row('ready');
        $custom = HotspotPage::row('custom');
        $settings = HotspotPage::readySettings($ready);
        $files = HotspotPage::savedReadyFiles();
        $customSettings = $custom ? (array) json_decode((string) $custom['settings'], true) : [];
        $detect = $custom && (string) $custom['original'] !== '' ? HotspotPage::detect((string) $custom['original']) : null;
        $selectors = $custom ? (array) json_decode((string) ($custom['selectors'] ?? ''), true) : [];
        $tab = $request->str('tab') === 'custom' || ($request->str('tab') === '' && $custom && !$ready) ? 'custom' : 'ready';
        $bundle = HotspotBundle::rows();
        return view('hotspot/page', [
            'routers' => $routers, 'settings' => $settings, 'ready' => $ready, 'custom' => $custom, 'sizes' => HotspotPage::sizes($files),
            'customSettings' => $customSettings + ['show_ads' => true], 'detect' => $detect, 'selectors' => $selectors, 'tab' => $tab,
            'panel' => Settings::panelUrl(), 'sdkName' => HotspotSdk::sdkName(),
            'previewHtml' => HotspotPage::previewDocument($files, 'login.html', HotspotPage::logoFile($settings['logo']), $this->previewData(), $this->stayUrl()),
            'bundle' => $bundle, 'missing' => $custom || $bundle ? HotspotBundle::missingNow($custom) : [],
            'linkedPages' => $this->linkedPages($custom, $bundle), 'report' => (array) ($customSettings['report'] ?? []),
            'uploadLimits' => ['files' => max(1, (int) ini_get('max_file_uploads')), 'bytes' => $this->postMax()],
            'cats' => DB::rows('SELECT id, name, price FROM categories WHERE is_active = 1 AND show_on_hotspot = 1 AND is_custom = 0 ORDER BY sort, price'),
        ]);
    }

    /** صفحات MikroTik في المجلد وهل يربطها النظام: [مسار => true|false (مربوطة يدوياً)] */
    private function linkedPages(?array $custom, array $bundle): array
    {
        $out = [];
        if ($custom && (string) $custom['original'] !== '') {
            $out['login.html'] = !HotspotBundle::manual('login', (string) $custom['original']);
        }
        $pages = array_keys(array_intersect(HotspotBundle::PAGES, HotspotBundle::LINKED));
        $here = array_values(array_intersect(array_column($bundle, 'path'), $pages));
        foreach (HotspotBundle::all($custom, $here) as $path => $content) {
            $out[$path] = !HotspotBundle::manual(HotspotBundle::role($path), $content);
        }
        return $out;
    }

    /** أكبر طلب يقبله الخادم (post_max_size) بالبايت */
    private function postMax(): int
    {
        $v = trim((string) ini_get('post_max_size'));
        $n = (int) $v;
        $u = strtolower(substr($v, -1));
        $n *= match ($u) { 'g' => 1073741824, 'm' => 1048576, 'k' => 1024, default => 1 };
        return $n > 0 ? $n : 8 * 1048576;
    }

    // ---------------------------------------------------------------------
    // «صفحة جاهزة»
    // ---------------------------------------------------------------------

    /** الإعدادات من النموذج (للحفظ وللمعاينة) */
    private function readyInput(Request $request, array $current): array
    {
        $t = $request->str('template');
        $color = $request->str('color');
        $font = $request->str('font');
        $cards = [];
        foreach ((array) $request->input('cards', []) as $id => $x) {
            if (is_array($x) && preg_match('/^\d{1,9}$/', (string) $id)) {
                $cards[(string) $id] = ['on' => !empty($x['on']), 'badge' => trim((string) ($x['badge'] ?? '')), 'desc' => trim((string) ($x['desc'] ?? ''))];
            }
        }
        return [
            'template'    => isset(HotspotPage::TEMPLATES[$t]) ? $t : $current['template'],
            'name'        => trim($request->str('name')),
            'tagline'     => trim($request->str('tagline')),
            // «تلقائي»: لون التصميم نفسه
            'color'       => $color === 'auto' ? '' : HotspotPage::color($color !== '' ? $color : ($request->str('color_any') ?: ($current['color'] ?: HotspotPage::COLORS[0]))),
            'font'        => isset(HotspotThemes::FONTS[$font]) ? $font : '',
            'whatsapp'    => trim($request->str('whatsapp')),
            'phone'       => trim($request->str('phone')),
            'footer'      => trim(str_replace("\r", '', $request->str('footer'))),
            'ticker'      => trim($request->str('ticker')),
            'show_prices' => $request->bool('show_prices'),
            'show_ads'    => $request->bool('show_ads'),
            'logo'        => $current['logo'],
            'logo_plain'  => $request->bool('logo_plain'),
            'bg'          => $current['bg'],
            'pay_on'      => $request->bool('pay_on'),
            'pay_label'   => trim($request->str('pay_label')),
            'pay_link'    => trim($request->str('pay_link')),
            'pay_icon'    => $current['pay_icon'],
            'cards'       => $cards,
        ];
    }

    private function readyErrors(array $s): array
    {
        $errors = [];
        if ($s['name'] === '' || mb_strlen($s['name']) > 60) {
            $errors['name'] = 'اسم الشبكة مطلوب (حتى 60 حرفاً).';
        }
        foreach (['tagline' => [80, 'الوصف'], 'ticker' => [160, 'نص الشريط'], 'footer' => [300, 'نص التذييل'], 'pay_label' => [40, 'نص زر الدفع']] as $k => [$max, $label]) {
            if (mb_strlen($s[$k]) > $max) {
                $errors[$k] = $label . ': حتى ' . $max . ' حرفاً.';
            }
        }
        $texts = ['name' => 'الاسم', 'tagline' => 'الوصف', 'whatsapp' => 'الواتساب', 'phone' => 'الهاتف', 'footer' => 'نص التذييل', 'ticker' => 'نص الشريط', 'pay_label' => 'نص زر الدفع', 'pay_link' => 'رابط زر الدفع'];
        foreach ($texts as $k => $label) {
            if (HotspotPage::hasServletSyntax((string) $s[$k])) {
                $errors[$k] = $label . ': لا يمكن استخدام $( لأن جهاز MikroTik يقرؤها متغيراً.';
            }
        }
        foreach ($s['cards'] as $x) {
            if (HotspotPage::hasServletSyntax($x['badge'] . $x['desc'])) {
                $errors['cards'] = 'البطاقات: لا يمكن استخدام $( لأن جهاز MikroTik يقرؤها متغيراً.';
            } elseif (mb_strlen($x['badge']) > 24 || mb_strlen($x['desc']) > 160) {
                $errors['cards'] = 'البطاقات: الشارة حتى 24 حرفاً والوصف حتى 160 حرفاً.';
            }
        }
        if ($s['whatsapp'] !== '' && HotspotPage::whatsappDigits($s['whatsapp']) === '') {
            $errors['whatsapp'] = 'رقم الواتساب غير صالح.';
        }
        if ($s['phone'] !== '' && HotspotPage::phoneDigits($s['phone']) === '') {
            $errors['phone'] = 'رقم الهاتف غير صالح.';
        }
        if (($s['pay_on'] || $s['pay_link'] !== '') && !isset($errors['pay_link']) && !HotspotThemes::safeLink($s['pay_link'])) {
            $errors['pay_link'] = 'رابط زر الدفع: رابط يبدأ بـ https:// أو http:// أو رقم هاتف tel:.';
        }
        return $errors;
    }

    public function saveReady(Request $request): Response
    {
        $current = HotspotPage::readySettings();
        $s = $this->readyInput($request, $current);
        $errors = $this->readyErrors($s);
        if ($errors) {
            return $this->backWithErrors($request, $errors, '/hotspot/page');
        }
        $s['whatsapp'] = HotspotPage::whatsappDigits($s['whatsapp']);
        $s['phone'] = HotspotPage::phoneDigits($s['phone']);
        foreach (['logo' => ['logo', 512 * 1024, 192], 'bg' => ['bg', 3 * 1048576, 1280], 'pay_icon' => ['pay', 256 * 1024, 96]] as $field => [$prefix, $max, $edge]) {
            if ($request->uploadError($field) !== null) {
                return $this->backWithErrors($request, [$field => $this->imageError($field)], '/hotspot/page');
            }
            $file = $request->file($field);
            if ($file) {
                $saved = HotspotPage::saveImage($file, $prefix, $max, $edge, match ($field) { 'logo' => HotspotPage::LOGO_MAX, 'pay_icon' => HotspotPage::ICON_MAX, default => 400 * 1024 });
                if ($saved === null) {
                    return $this->backWithErrors($request, [$field => $this->imageError($field)], '/hotspot/page');
                }
                HotspotAds::deleteImage($s[$field]);
                $s[$field] = $saved;
            } elseif ($request->bool('remove_' . $field)) {
                HotspotAds::deleteImage($s[$field]);
                $s[$field] = '';
            }
        }
        $template = $s['template'];
        unset($s['template']);
        HotspotPage::store('ready', ['template' => $template, 'settings' => json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        Audit::log('hotspot.page.save', 'حفظ صفحة الهوتسبوت الجاهزة: ' . HotspotPage::TEMPLATES[$template], 'hotspot_page', null, ['template' => $template] + $s);
        return $this->ok('تم حفظ الصفحة.', '/hotspot/page');
    }

    private function imageError(string $field): string
    {
        return match ($field) {
            'logo' => 'الشعار يجب أن يكون صورة PNG أو JPG أو WEBP بحجم لا يتجاوز 512KB.',
            'pay_icon' => 'أيقونة زر الدفع يجب أن تكون صورة PNG أو JPG أو WEBP بحجم لا يتجاوز 256KB.',
            default => 'الخلفية يجب أن تكون صورة PNG أو JPG أو WEBP بحجم لا يتجاوز 3MB.',
        };
    }

    /** معاينة حيّة: الصفحة بقيم MikroTik تجريبية وبيانات الشبكة (الأسعار والإعلانات)، بلا اتصال بأي جهاز */
    public function preview(Request $request): Response
    {
        $current = HotspotPage::readySettings();
        $s = $this->readyInput($request, $current);
        $errors = $this->readyErrors($s);
        if ($s['name'] === '') {
            $s['name'] = $current['name'];
            unset($errors['name']);
        }
        $logo = HotspotPage::logoFile($s['logo']);
        $file = $request->file('logo');
        if ($file && ($bytes = HotspotPage::imageBytes($file, 512 * 1024, 192, HotspotPage::LOGO_MAX)) !== null) {
            $logo = ['logo.' . $bytes[1], $bytes[0]];
        } elseif ($request->bool('remove_logo')) {
            $logo = null;
        }
        $bgUrl = !$request->bool('remove_bg') ? HotspotPage::uploadUrl($s['bg']) : null;
        $bg = $request->file('bg');
        if ($bg && ($bytes = HotspotPage::imageBytes($bg, 3 * 1048576, 1280, 400 * 1024)) !== null) {
            $bgUrl = 'data:image/' . ($bytes[1] === 'png' ? 'png' : 'jpeg') . ';base64,' . base64_encode($bytes[0]);
        }
        $icon = !$request->bool('remove_pay_icon') ? HotspotPage::payIconFile($s['pay_icon']) : null;
        $file = $request->file('pay_icon');
        if ($file && ($bytes = HotspotPage::imageBytes($file, 256 * 1024, 96, HotspotPage::ICON_MAX)) !== null) {
            $icon = ['pay.' . $bytes[1], $bytes[0]];
        }
        // معاينة زر الدفع قبل اكتمال رابطه
        if ($s['pay_on'] && !HotspotThemes::safeLink($s['pay_link'])) {
            $s['pay_link'] = 'https://example.com/';
        }
        $files = HotspotPage::readyFiles($s, $logo, $bgUrl, $icon);
        $page = in_array($request->str('page'), ['login', 'status', 'alogin', 'logout', 'error'], true) ? $request->str('page') : 'login';
        $html = HotspotPage::previewDocument($files, $page . '.html', $logo, $this->previewData(), $this->stayUrl());
        // الصفحة كما يراها المشترك (لا تُترجم في الوضع الإنجليزي)، ورسائل الأخطاء بلغة اللوحة
        return $this->customerJson([
            'ok' => true, 'html' => $html, 'sizes' => HotspotPage::sizes($files), 'errors' => array_map([I18n::class, 't'], $errors),
            'budget' => ['login' => HotspotPage::LOGIN_BUDGET, 'folder' => HotspotPage::FOLDER_BUDGET],
        ]);
    }

    /** بيانات الشبكة الحقيقية للمعاينة (الباقات والإعلانات) */
    private function previewData(): array
    {
        $key = (string) DB::value('SELECT router_key FROM routers WHERE is_active = 1 ORDER BY id LIMIT 1');
        $info = $key !== '' ? PortalService::info($key) : ['ok' => true, 'categories' => []];
        $router = $key !== '' ? PortalService::routerByKey($key) : null;
        $ads = $router ? array_map([HotspotAds::class, 'payload'], HotspotAds::forRouter($router)) : [];
        return [
            'info' => $info,
            'ads' => ['ok' => true, 'interval' => HotspotAds::interval(), 'ads' => $ads],
            'status' => ['ok' => true, 'type' => 'card', 'info' => ['category' => (string) ($info['categories'][0]['name'] ?? ''), 'remaining_time' => 5400, 'remaining_data' => 3221225472]],
        ];
    }

    // ---------------------------------------------------------------------
    // «اربط صفحتي»
    // ---------------------------------------------------------------------

    /**
     * رفع «صفحتي»: login.html وحده (الحقل page كما كان)، أو ملفات المجلد (files[]): صفحات MikroTik والأنماط والصور والخطوط،
     * وملف مضغوط zip يستبدل المجلد كله. paths[] مسارات الملفات داخل مجلد مختار (اختياري).
     * المتصفح يرسل الاختيار الكبير على دفعات (batch من batches): التقرير يُجمع، والملف المضغوط الأول وحده يستبدل المجلد.
     */
    public function upload(Request $request): Response
    {
        $back = ['tab' => 'custom'];
        if (!$request->files('files')) {
            if ($request->uploadError('page') !== null) {
                return $this->backWithErrors($request, ['page' => 'تعذّر رفع الملف.'], '/hotspot/page', $back);
            }
            $file = $request->file('page');
            if (!$file) {
                return $this->backWithErrors($request, ['page' => 'اختر ملف login.html.'], '/hotspot/page', $back);
            }
            $bytes = (string) @file_get_contents($file['tmp_name']);
            $res = HotspotPage::acceptUpload((string) ($file['name'] ?? 'login.html'), $bytes);
            if (!$res['ok']) {
                return $this->backWithErrors($request, ['page' => $res['error']], '/hotspot/page', $back);
            }
            $detect = $this->storeOriginal($res['html'], mb_substr(basename((string) ($file['name'] ?? 'login.html')), 0, 160), 'upload');
            return $this->ok($detect['linked'] ? 'تم حفظ الصفحة. الصفحة مربوطة يدوياً بـ SNHotspot.login.' : 'تم حفظ الصفحة.', '/hotspot/page', $back);
        }
        @set_time_limit(120);
        $paths = $request->arr('paths');
        $items = [];
        $skipped = [];
        $zipName = '';
        foreach ($request->files('files') as $i => $f) {
            $name = basename(str_replace('\\', '/', $f['name']));
            if (!$f['ok']) {
                $skipped[] = [$name !== '' ? $name : '?', $f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE ? 'أكبر من حد الخادم' : 'تعذّر رفعه'];
                continue;
            }
            if (strtolower((string) pathinfo($name, PATHINFO_EXTENSION)) === 'zip') {
                $z = HotspotBundle::unzip($f['tmp_name']);
                if (!$z['ok']) {
                    return $this->backWithErrors($request, ['files' => $name . ': ' . $z['error']], '/hotspot/page', $back);
                }
                foreach ($z['items'] as $it) {
                    $items[] = ['path' => $it['path'], 'name' => basename($it['path']), 'bytes' => $it['bytes'], 'origin' => 'zip'];
                }
                $skipped = array_merge($skipped, $z['skipped']);
                $zipName = $zipName !== '' ? $zipName : $name;
                continue;
            }
            $rel = trim((string) ($paths[$i] ?? ''));
            $items[] = ['path' => $rel !== '' ? $rel : null, 'name' => $name, 'bytes' => (string) file_get_contents($f['tmp_name']), 'origin' => $rel !== '' ? 'folder' : 'file'];
        }
        $label = $zipName !== '' ? $zipName : ($items ? (string) ($items[0]['name'] ?? 'login.html') : '');
        return $this->storeBundle($request, $items, $skipped, $zipName !== '', mb_substr($label, 0, 160), 'upload');
    }

    /**
     * حفظ ملفات المجلد بعد فحصها وترتيب أماكنها: login.html في hotspot_pages (والمحدِّدات تُصفَّر لصفحة جديدة)، والباقي في hotspot_page_files.
     * $replace: يستبدل المجلد كله (الملف المضغوط والقراءة من جهاز MikroTik)، مرة واحدة في الرفع الواحد.
     */
    private function storeBundle(Request $request, array $items, array $skipped, bool $replace, string $label, string $from): Response
    {
        $back = ['tab' => 'custom'];
        $batch = max(1, $request->int('batch', 1));
        $batches = max($batch, $request->int('batches', 1));
        $in = HotspotBundle::intake($items);
        $skipped = array_merge($skipped, $in['skipped']);
        $row = HotspotPage::row('custom');
        $settings = $row ? (array) json_decode((string) ($row['settings'] ?? ''), true) : [];
        $prev = $batch > 1 ? (array) ($settings['report'] ?? []) : [];
        $replace = $replace && empty($prev['replaced']);
        // صفحة الدخول باسم آخر (index.html أو اسم من صاحب الشبكة): حين لا يكون في المجلد login.html،
        // والرفع فيه صفحة واحدة في الجذر بلا اسم صفحة MikroTik، فهي صفحة الدخول
        $loginFrom = '';
        if (!isset($in['files']['login.html']) && !($row && (string) $row['original'] !== '')) {
            $loose = array_values(array_filter(array_keys($in['files']), static fn ($p): bool => !str_contains((string) $p, '/')
                && in_array(HotspotBundle::ext((string) $p), ['html', 'htm'], true) && !isset(HotspotBundle::PAGES[(string) $p])));
            if (count($loose) === 1) {
                $loginFrom = (string) $loose[0];
                $in['files'] = ['login.html' => $in['files'][$loginFrom]] + array_diff_key($in['files'], [$loginFrom => 1]);
            }
        }
        // الملف المضغوط يستبدل المجلد كله، وlogin.html الحالي يبقى إن لم يكن فيه
        $existing = $replace ? HotspotBundle::all($row, ['login.html']) : HotspotBundle::all($row);
        if (isset($in['files']['login.html'])) {
            unset($existing['login.html']);
        }
        $arranged = HotspotBundle::arrange($in['files'], $existing);
        $result = $existing;
        foreach ($arranged as $p => $f) {
            $result[$p] = $f['bytes'];
        }
        $error = match (true) {
            !$arranged => 'لم يُحفظ أي ملف.',
            count($result) > HotspotBundle::COUNT_MAX => 'عدد ملفات المجلد أكثر من ' . HotspotBundle::COUNT_MAX . '.',
            array_sum(array_map('strlen', $result)) > HotspotBundle::TOTAL_MAX => 'حجم المجلد أكبر من 8MB.',
            default => '',
        };
        if ($error !== '') {
            $why = array_slice(array_map(static fn (array $x): string => $x[0] . ' (' . $x[1] . ')', $skipped), 0, 3);
            return $this->backWithErrors($request, ['files' => $error . ($why ? ' ' . implode('، ', $why) : '')], '/hotspot/page', $back);
        }
        $detect = null;
        if (isset($arranged['login.html'])) {
            $detect = $this->storeOriginal($arranged['login.html']['bytes'], $label !== '' ? $label : 'login.html', $from);
            unset($arranged['login.html']);
        }
        HotspotBundle::store($arranged, $replace);
        $moved = HotspotBundle::relocate();
        $saved = count($arranged) + ($detect !== null ? 1 : 0);
        $report = [
            'saved' => (int) ($prev['saved'] ?? 0) + $saved, 'replaced' => !empty($prev['replaced']) || $replace,
            'skipped' => array_slice(array_merge((array) ($prev['skipped'] ?? []), $skipped), 0, 60),
            'converted' => array_values(array_unique(array_merge((array) ($prev['converted'] ?? []), $in['converted']))), 'at' => now(),
            'login_from' => $loginFrom !== '' ? $loginFrom : (string) ($prev['login_from'] ?? ''),
        ];
        $row = HotspotPage::row('custom');
        $settings = $row ? (array) json_decode((string) ($row['settings'] ?? ''), true) : [];
        HotspotPage::store('custom', ['settings' => json_encode(['report' => $report] + $settings + ['show_ads' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        Audit::log('hotspot.page.upload', 'رفع ملفات صفحة الهوتسبوت: ' . $label, 'hotspot_page', null, [
            'from' => $from, 'files' => array_keys($arranged) + ($detect !== null ? ['login.html'] : []), 'replace' => $replace,
            'skipped' => $skipped, 'converted' => $in['converted'], 'moved' => $moved,
        ]);
        $message = 'تم حفظ ' . num($report['saved']) . ' ملف.' . ($report['skipped'] ? ' تم تجاهل ' . num(count($report['skipped'])) . '.' : '');
        if ($batch < $batches) {
            return json_response(['ok' => true, 'saved' => $saved, 'skipped' => count($skipped)]);
        }
        if ($detect !== null && $detect['linked']) {
            $message .= ' الصفحة مربوطة يدوياً بـ SNHotspot.login.';
        }
        if ($request->wantsJson()) {
            flash('success', $message);
            return json_response(['ok' => true, 'message' => $message, 'saved' => $saved, 'skipped' => count($skipped)]);
        }
        // بعد الرفع تُفتح معاينة الصفحة
        return $this->ok($message, '/hotspot/page', $back + ['preview' => '1']);
    }

    /** قراءة مجلد صفحة الهوتسبوت كاملاً من جهاز MikroTik (RouterOS 7.13 فأحدث): يستبدل مجلد «صفحتي» */
    public function readFromRouter(Request $request): Response
    {
        $id = $request->int('router');
        $router = $id > 0 ? DB::row('SELECT * FROM routers WHERE id = ?', [$id]) : null;
        if (!$router || !Auth::canRouter((int) $router['id'])) {
            return $this->backWithErrors($request, ['router' => 'اختر جهاز MikroTik.'], '/hotspot/page', ['tab' => 'custom']);
        }
        @set_time_limit(180);
        $res = HotspotPageDeploy::readFolder($router);
        if (!$res['ok']) {
            return $this->backWithErrors($request, ['router' => $res['message']], '/hotspot/page', ['tab' => 'custom']);
        }
        $items = array_map(static fn (array $it): array => ['path' => $it['path'], 'name' => basename($it['path']), 'bytes' => $it['bytes'], 'origin' => 'router'], $res['items']);
        return $this->storeBundle($request, $items, $res['skipped'], true, $res['dir'] . '/login.html', $router['name']);
    }

    /** login.html الأصل في hotspot_pages (المحدِّدات وشاشة التحديد تخص الصفحة السابقة فتُصفَّر) @return array التعرّف على النموذج */
    private function storeOriginal(string $html, string $name, string $from): array
    {
        $detect = HotspotPage::detect($html);
        $row = HotspotPage::row('custom');
        $settings = $row ? (array) json_decode((string) $row['settings'], true) : [];
        HotspotPage::store('custom', [
            'original' => $html, 'original_name' => $name, 'original_from' => mb_substr($from, 0, 160),
            // صفحة جديدة: المحدِّدات القديمة لا تخصها
            'selectors' => null, 'settings' => json_encode($settings + ['show_ads' => true], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'pick_token' => null, 'pick_until' => null, 'pick_last' => null,
        ]);
        Audit::log('hotspot.page.upload', 'رفع صفحة الهوتسبوت: ' . $name, 'hotspot_page', null, ['from' => $from, 'bytes' => strlen($html), 'detect' => array_diff_key($detect, ['selectors' => 1])]);
        return $detect;
    }

    /** ملف من مجلد «صفحتي» كما رُفع (تنزيل معزول) */
    public function fileDownload(Request $request, int $id): Response
    {
        $f = HotspotBundle::find($id);
        if (!$f) {
            throw new HttpException(404);
        }
        return Response::download((string) $f['content'], basename((string) $f['path']))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'");
    }

    public function fileDelete(Request $request, int $id): Response
    {
        $f = HotspotBundle::find($id);
        if (!$f) {
            throw new HttpException(404);
        }
        HotspotBundle::remove($id);
        Audit::log('hotspot.page.file_delete', 'حذف ملف من صفحة الهوتسبوت: ' . $f['path'], 'hotspot_page', null, ['path' => $f['path'], 'size' => (int) $f['size']]);
        return $this->ok('تم حذف ' . $f['path'] . '.', '/hotspot/page', ['tab' => 'custom']);
    }

    /** المجلد كله ملفاً مضغوطاً: الأصل كما رُفع، أو المربوط كما يُنشر (مع المكتبة باسم الشبكة) */
    public function zip(Request $request, string $which): Response
    {
        $row = HotspotPage::row('custom');
        if ($which === 'orig') {
            $files = HotspotBundle::all($row);
        } else {
            $files = array_map(static fn (array $f): string => $f['content'], HotspotBundle::published($row));
            if ($files) {
                $files[HotspotSdk::sdkName()] = HotspotSdk::served();
            }
        }
        if (!$files) {
            throw new HttpException(404);
        }
        return Response::download(HotspotBundle::zip($files), $which === 'orig' ? 'hotspot.zip' : 'hotspot-' . pathinfo(HotspotSdk::sdkName(), PATHINFO_FILENAME) . '.zip', 'application/zip');
    }

    /** حذف «صفحتي» كلها (login.html وملفات المجلد). الأجهزة المنشورة عليها تبقى، واسترجاعها يعمل من سجل النشر */
    public function deleteCustom(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        $count = count(HotspotBundle::rows()) + ($row && (string) $row['original'] !== '' ? 1 : 0);
        HotspotBundle::clear();
        DB::query("DELETE FROM hotspot_pages WHERE mode = 'custom'");
        Audit::log('hotspot.page.delete', 'حذف صفحتي من النظام', 'hotspot_page', null, ['files' => $count]);
        return $this->ok('تم حذف صفحتي.', '/hotspot/page', ['tab' => 'custom']);
    }

    /**
     * صفحة من المجلد بقيم MikroTik تجريبية وأنماطها وصورها مضمّنة: شاشة التحديد (login) ومعاينة الصفحات الأخرى،
     * وتُعرض في إطار معزول بلا سكربتات.
     */
    public function source(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        $page = $request->str('page', 'login');
        $page = isset(HotspotBundle::PAGES[$page . '.html']) ? $page : 'login';
        $texts = HotspotBundle::all($row);
        if (!isset($texts[$page . '.html']) || ($page === 'login' && (!$row || (string) $row['original'] === ''))) {
            return json_response(['ok' => false], 404);
        }
        $html = HotspotBundle::inline(HotspotPage::servlet($texts[$page . '.html'], $this->sampleFor($page . '.html')), $page . '.html', $texts);
        if ($page !== 'login') {
            return $this->customerJson(['ok' => true, 'html' => $html]);
        }
        $original = (string) $row['original'];
        return $this->customerJson([
            'ok' => true,
            'html' => $html,
            'detect' => array_diff_key(HotspotPage::detect($original), ['selectors' => 1]),
            'selectors' => (array) json_decode((string) ($row['selectors'] ?? ''), true),
        ]);
    }

    /**
     * معاينة ملف من مجلد «صفحتي»: الصفحة كاملة كما يراها الزبون (HotspotBundle::previewPage: المربوطة بسكربتاتها وأنماطها وصورها،
     * والمكتبة مع واجهة وهمية ببيانات الشبكة؛ تُعرض في إطار sandbox="allow-scripts" بلا نفس الأصل وبلا اتصال بالشبكة)،
     * والصور والخطوط والوسائط بصيغة data: (تُعرض في img وvideo وaudio وخط، فلا يعمل فيها سكربت)، والأنماط والسكربتات والنصوص نصاً.
     */
    public function filePreview(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        $path = HotspotBundle::cleanPath($request->str('path'));
        $files = HotspotBundle::all($row);
        if ($path === null || !isset($files[$path])) {
            return json_response(['ok' => false, 'message' => 'الملف غير موجود.'], 404);
        }
        $content = $files[$path];
        $ext = HotspotBundle::ext($path);
        $role = HotspotBundle::role($path);
        $out = ['ok' => true, 'path' => $path, 'size' => strlen($content), 'role' => $role];
        if ($ext === 'html' || $ext === 'htm') {
            // الصفحة كاملة كما يراها الزبون: النسخة المربوطة بسكربتاتها والمكتبة مع واجهة وهمية ببيانات الشبكة
            $pub = HotspotBundle::published($row, false, $files);
            $out['kind'] = 'page';
            $out['complete'] = true;
            $out['linked'] = (bool) $pub[$path]['linked'];
            $out['html'] = HotspotBundle::previewPage($pub[$path]['content'], $path, $files, $this->sampleFor($path), $this->previewData(), $this->stayUrl());
        } elseif (in_array($role, ['image', 'font', 'media'], true)) {
            $out['kind'] = $role;
            $out['mime'] = HotspotBundle::MIME[$ext] ?? 'application/octet-stream';
            $out['data'] = 'data:' . $out['mime'] . ';base64,' . base64_encode($content);
        } else {
            $out['kind'] = 'text';
            $text = mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'UTF-8');
            $out['cut'] = strlen($text) > 200 * 1024;
            $out['text'] = $out['cut'] ? mb_strcut($text, 0, 200 * 1024, 'UTF-8') : $text;
        }
        return $this->customerJson($out);
    }

    /** رابط البقاء للمعاينة (ينتهي بـ /): روابط الصفحة وتحويلاتها إليه */
    private function stayUrl(): string
    {
        return url('/hotspot/page/stay') . '/';
    }

    /**
     * المعاينة الكاملة: كل رابط أو تحويل في صفحة المعاينة يصل إلى هنا، والرد 204 يُلغي الانتقال فيبقى الإطار على الصفحة.
     * بلا جلسة (الإطار المعزول بلا أصل لا يرسلها) وبلا أي أثر.
     */
    public function stay(Request $request, string $rest = ''): Response
    {
        return (new Response('', 204))->withHeader('Cache-Control', 'no-store');
    }

    /** قيم MikroTik التجريبية لصفحة من المجلد (صفحة الدخول بتحدّي CHAP، وصفحة الخطأ برسالة) */
    private function sampleFor(string $path): array
    {
        return match ($path) {
            'login.html' => HotspotPage::sampleVars(['chap-id' => '\\371', 'chap-challenge' => '\\357\\015', 'username' => '']),
            'error.html' => HotspotPage::sampleVars(['error' => 'invalid username or password']),
            default => HotspotPage::sampleVars(),
        };
    }

    /**
     * رد JSON بمحتوى صفحة الزبون: الحروف غير اللاتينية مرمّزة (\u…) فلا يترجمها النظام في الوضع الإنجليزي،
     * والمتصفح يقرؤها كما هي.
     */
    private function customerJson(array $data): Response
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        return new Response($body === false ? '{}' : $body, 200, ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    public function saveSelectors(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        if (!$row || (string) $row['original'] === '') {
            return $this->backWithErrors($request, ['page' => 'ارفع صفحتك أولاً.'], '/hotspot/page', ['tab' => 'custom']);
        }
        $sel = [];
        foreach (['form', 'code', 'password', 'submit', 'adsAfter'] as $k) {
            $v = trim($request->str($k));
            if ($v === '') {
                continue;
            }
            if (!HotspotPage::validSelector($v)) {
                return $this->backWithErrors($request, [$k => 'المحدِّد غير صالح.'], '/hotspot/page', ['tab' => 'custom']);
            }
            $sel[$k] = $v;
        }
        $settings = (array) json_decode((string) $row['settings'], true);
        $settings['show_ads'] = $request->bool('show_ads');
        HotspotPage::store('custom', ['selectors' => $sel ? json_encode($sel, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null, 'settings' => json_encode($settings, JSON_UNESCAPED_UNICODE)]);
        Audit::log('hotspot.page.selectors', 'حفظ حقول صفحة الهوتسبوت', 'hotspot_page', null, ['selectors' => $sel, 'show_ads' => $settings['show_ads']]);
        return $this->ok('تم الحفظ.', '/hotspot/page', ['tab' => 'custom']);
    }

    /** تنزيل الأصل أو الصفحة المربوطة */
    public function download(Request $request, string $which): Response
    {
        $row = HotspotPage::row('custom');
        if (!$row || (string) $row['original'] === '') {
            throw new HttpException(404);
        }
        $html = $which === 'orig' ? (string) $row['original'] : (string) HotspotPage::linkedPage($row);
        return Response::download($html, $which === 'orig' ? 'login.orig.html' : 'login.html', 'text/html; charset=UTF-8');
    }

    /** رمز تحديد جديد صالح 15 دقيقة (لكل شبكة صف واحد) */
    public function pickStart(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        if (!$row || (string) $row['original'] === '') {
            return json_response(['ok' => false], 404);
        }
        $token = bin2hex(random_bytes(16));
        HotspotPage::store('custom', ['pick_token' => $token, 'pick_until' => date('Y-m-d H:i:s', time() + 900), 'pick_last' => null]);
        return json_response(['ok' => true, 'token' => $token, 'url' => url('/hotspot/page/pick/' . $token)]);
    }

    /** آخر نقرة في شاشة التحديد */
    public function pickState(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        $ok = $row && $row['pick_token'] !== null && hash_equals((string) $row['pick_token'], $request->str('t')) && (string) $row['pick_until'] > now();
        return json_response(['ok' => (bool) $ok, 'last' => $ok ? $row['pick_last'] : null])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * نقرة من داخل الإطار المعزول (بلا جلسة، بالرمز السري فقط): يُحفظ رقم العنصر وتُرد 204 فلا تتغير الصفحة.
     */
    public function pick(Request $request, string $token): Response
    {
        $row = DB::row('SELECT id, pick_until FROM hotspot_pages WHERE mode = ? AND pick_token = ?', ['custom', $token]);
        $i = $request->str('i');
        if ($row && (string) $row['pick_until'] > now() && preg_match('/^\d{1,5}$/', $i)) {
            DB::update('hotspot_pages', ['pick_last' => $i . ':' . substr(bin2hex(random_bytes(4)), 0, 8)], 'id = ?', [$row['id']]);
        }
        return (new Response('', 204))->withHeader('Cache-Control', 'no-store');
    }

    // ---------------------------------------------------------------------
    // النشر والاسترجاع
    // ---------------------------------------------------------------------

    private function targets(Request $request): array
    {
        $ids = $request->ids('routers');
        [$scope, $params] = Auth::routerScope('id');
        $sql = "SELECT id FROM routers WHERE is_active = 1$scope";
        if ($ids) {
            $sql .= ' AND id IN (' . DB::in($ids) . ')';
            $params = array_merge($params, $ids);
        }
        return array_map('intval', DB::column($sql . ' ORDER BY name', $params));
    }

    public function deploy(Request $request): Response
    {
        $mode = $request->str('mode') === 'custom' ? 'custom' : 'ready';
        $back = ['tab' => $mode];
        $panel = Settings::panelUrl();
        if ($panel === '' || !preg_match('#^https?://#', $panel)) {
            return $this->backWithErrors($request, ['panel' => 'اضبط الرابط العام للنظام في الإعدادات أولاً.'], '/hotspot/page', $back);
        }
        if ($mode === 'custom' && HotspotPage::linkedPage() === null) {
            return $this->backWithErrors($request, ['page' => 'ارفع صفحتك أولاً.'], '/hotspot/page', $back);
        }
        if ($mode === 'custom' && HotspotPage::detect((string) HotspotPage::row('custom')['original'])['linked']) {
            return $this->backWithErrors($request, ['page' => 'الصفحة مربوطة يدوياً بـ SNHotspot.login.'], '/hotspot/page', $back);
        }
        if ($mode === 'ready') {
            $sizes = HotspotPage::sizes(HotspotPage::savedReadyFiles());
            if ($sizes['login'] > HotspotPage::LOGIN_BUDGET || $sizes['folder'] > HotspotPage::FOLDER_BUDGET) {
                return $this->backWithErrors($request, ['page' => 'حجم الصفحة أكبر من المسموح.'], '/hotspot/page', $back);
            }
        }
        $targets = $this->targets($request);
        if (!$targets) {
            return $this->backWithErrors($request, ['routers' => 'لا توجد أجهزة MikroTik فعّالة ضمن التحديد.'], '/hotspot/page', $back);
        }
        $label = $mode === 'ready' ? 'نشر الصفحة الجاهزة' : 'نشر صفحتي';
        $job = JobRunner::create('page_deploy', $label . ' على ' . count($targets) . ' جهاز MikroTik', ['router_ids' => $targets, 'mode' => $mode, 'by' => Auth::id()], count($targets), Auth::id());
        return redirect('/jobs/' . $job);
    }

    public function restore(Request $request): Response
    {
        $targets = $this->targets($request);
        if (!$targets) {
            return $this->backWithErrors($request, ['routers' => 'لا توجد أجهزة MikroTik فعّالة ضمن التحديد.'], '/hotspot/page');
        }
        $job = JobRunner::create('page_restore', 'استرجاع صفحة الهوتسبوت السابقة على ' . count($targets) . ' جهاز MikroTik', ['router_ids' => $targets, 'by' => Auth::id()], count($targets), Auth::id());
        return redirect('/jobs/' . $job);
    }

    /**
     * الملفات التي ينزّلها جهاز MikroTik بأمر fetch (عام بمفتاح الجهاز السري؛ لا جلسة على الجهاز).
     */
    public function file(Request $request, string $key, string $file): Response
    {
        $router = PortalService::routerByKey($key);
        if (!$router) {
            return Response::text('unknown', 404);
        }
        $content = HotspotPageDeploy::fileFor($router, $file);
        if ($content === null) {
            return Response::text('not found', 404);
        }
        // الملف لجهاز MikroTik فقط (fetch يحفظ البايتات كما هي): لا يُعرض في متصفح على نطاق النظام أبداً،
        // فصفحة رفعها صاحب شبكة لا تشغّل سكربتاتها على النطاق المشترك بين الشبكات
        return Response::download($content, $file)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'");
    }
}
