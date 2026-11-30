<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Audit;
use App\Core\Auth;
use App\Core\DB;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;
use App\MikroTik\Gateway;
use App\MikroTik\MikroTikException;
use App\Services\HotspotAds;
use App\Services\HotspotPage;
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
        return view('hotspot/page', [
            'routers' => $routers, 'settings' => $settings, 'ready' => $ready, 'custom' => $custom, 'sizes' => HotspotPage::sizes($files),
            'customSettings' => $customSettings + ['show_ads' => true], 'detect' => $detect, 'selectors' => $selectors, 'tab' => $tab,
            'panel' => Settings::panelUrl(), 'sdkName' => HotspotSdk::sdkName(),
            'previewHtml' => HotspotPage::previewDocument($files, 'login.html', HotspotPage::logoFile($settings['logo']), $this->previewData()),
        ]);
    }

    // ---------------------------------------------------------------------
    // «صفحة جاهزة»
    // ---------------------------------------------------------------------

    /** الإعدادات من النموذج (للحفظ وللمعاينة) */
    private function readyInput(Request $request, array $current): array
    {
        $t = $request->str('template');
        return [
            'template'    => isset(HotspotPage::TEMPLATES[$t]) ? $t : $current['template'],
            'name'        => trim($request->str('name')),
            'color'       => HotspotPage::color($request->str('color') ?: ($request->str('color_any') ?: $current['color'])),
            'whatsapp'    => trim($request->str('whatsapp')),
            'show_prices' => $request->bool('show_prices'),
            'show_ads'    => $request->bool('show_ads'),
            'logo'        => $current['logo'],
            'bg'          => $current['bg'],
        ];
    }

    private function readyErrors(array $s): array
    {
        $errors = [];
        if ($s['name'] === '' || mb_strlen($s['name']) > 60) {
            $errors['name'] = 'اسم الشبكة مطلوب (حتى 60 حرفاً).';
        }
        foreach (['name' => 'الاسم', 'whatsapp' => 'الواتساب'] as $k => $label) {
            if (HotspotPage::hasServletSyntax((string) $s[$k])) {
                $errors[$k] = $label . ': لا يمكن استخدام $( لأن جهاز MikroTik يقرؤها متغيراً.';
            }
        }
        if ($s['whatsapp'] !== '' && HotspotPage::whatsappDigits($s['whatsapp']) === '') {
            $errors['whatsapp'] = 'رقم الواتساب غير صالح.';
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
        foreach (['logo' => ['logo', 512 * 1024, 192], 'bg' => ['bg', 3 * 1048576, 1280]] as $field => [$prefix, $max, $edge]) {
            if ($request->uploadError($field) !== null) {
                return $this->backWithErrors($request, [$field => $this->imageError($field)], '/hotspot/page');
            }
            $file = $request->file($field);
            if ($file) {
                $saved = HotspotPage::saveImage($file, $prefix, $max, $edge, $field === 'logo' ? HotspotPage::LOGO_MAX : 400 * 1024);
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
        return $field === 'logo'
            ? 'الشعار يجب أن يكون صورة PNG أو JPG أو WEBP بحجم لا يتجاوز 512KB.'
            : 'الخلفية يجب أن تكون صورة PNG أو JPG أو WEBP بحجم لا يتجاوز 3MB.';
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
        $bgUrl = $s['template'] === 'photo' && !$request->bool('remove_bg') ? HotspotPage::uploadUrl($s['bg']) : null;
        $bg = $request->file('bg');
        if ($s['template'] === 'photo' && $bg && ($bytes = HotspotPage::imageBytes($bg, 3 * 1048576, 1280, 400 * 1024)) !== null) {
            $bgUrl = 'data:image/' . ($bytes[1] === 'png' ? 'png' : 'jpeg') . ';base64,' . base64_encode($bytes[0]);
        }
        $files = HotspotPage::readyFiles($s, $logo, $bgUrl);
        $page = in_array($request->str('page'), ['login', 'status', 'alogin', 'logout', 'error'], true) ? $request->str('page') : 'login';
        $html = HotspotPage::previewDocument($files, $page . '.html', $logo, $this->previewData());
        return json_response([
            'ok' => true, 'html' => $html, 'sizes' => HotspotPage::sizes($files), 'errors' => $errors,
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

    public function upload(Request $request): Response
    {
        if ($request->uploadError('page') !== null) {
            return $this->backWithErrors($request, ['page' => 'تعذّر رفع الملف.'], '/hotspot/page', ['tab' => 'custom']);
        }
        $file = $request->file('page');
        if (!$file) {
            return $this->backWithErrors($request, ['page' => 'اختر ملف login.html.'], '/hotspot/page', ['tab' => 'custom']);
        }
        $bytes = (string) @file_get_contents($file['tmp_name']);
        $res = HotspotPage::acceptUpload((string) ($file['name'] ?? 'login.html'), $bytes);
        if (!$res['ok']) {
            return $this->backWithErrors($request, ['page' => $res['error']], '/hotspot/page', ['tab' => 'custom']);
        }
        return $this->storeOriginal($res['html'], mb_substr(basename((string) ($file['name'] ?? 'login.html')), 0, 160), 'upload');
    }

    /** قراءة login.html من مجلد الهوتسبوت على جهاز MikroTik (RouterOS 7.13 فأحدث) */
    public function readFromRouter(Request $request): Response
    {
        $id = $request->int('router');
        $router = $id > 0 ? DB::row('SELECT * FROM routers WHERE id = ?', [$id]) : null;
        if (!$router || !Auth::canRouter((int) $router['id'])) {
            return $this->backWithErrors($request, ['router' => 'اختر جهاز MikroTik.'], '/hotspot/page', ['tab' => 'custom']);
        }
        $res = HotspotPageDeploy::readLogin($router);
        if (!$res['ok']) {
            return $this->backWithErrors($request, ['router' => $res['message']], '/hotspot/page', ['tab' => 'custom']);
        }
        $acc = HotspotPage::acceptUpload('login.html', $res['html']);
        if (!$acc['ok']) {
            return $this->backWithErrors($request, ['router' => $acc['error']], '/hotspot/page', ['tab' => 'custom']);
        }
        return $this->storeOriginal($acc['html'], $res['path'], $router['name']);
    }

    private function storeOriginal(string $html, string $name, string $from): Response
    {
        $detect = HotspotPage::detect($html);
        $row = HotspotPage::row('custom');
        $settings = $row ? (array) json_decode((string) $row['settings'], true) : [];
        HotspotPage::store('custom', [
            'original' => $html, 'original_name' => $name, 'original_from' => mb_substr($from, 0, 160),
            // صفحة جديدة: المحدِّدات القديمة لا تخصها
            'selectors' => null, 'settings' => json_encode($settings + ['show_ads' => true], JSON_UNESCAPED_UNICODE),
            'pick_token' => null, 'pick_until' => null, 'pick_last' => null,
        ]);
        Audit::log('hotspot.page.upload', 'رفع صفحة الهوتسبوت: ' . $name, 'hotspot_page', null, ['from' => $from, 'bytes' => strlen($html), 'detect' => array_diff_key($detect, ['selectors' => 1])]);
        return $this->ok($detect['linked'] ? 'تم حفظ الصفحة. الصفحة مربوطة يدوياً بـ SNHotspot.login.' : 'تم حفظ الصفحة.', '/hotspot/page', ['tab' => 'custom']);
    }

    /** الصفحة بقيم MikroTik تجريبية لشاشة التحديد (تُعرض في إطار معزول بلا سكربتات) */
    public function source(Request $request): Response
    {
        $row = HotspotPage::row('custom');
        if (!$row || (string) $row['original'] === '') {
            return json_response(['ok' => false], 404);
        }
        $original = (string) $row['original'];
        return json_response([
            'ok' => true,
            'html' => HotspotPage::servlet($original, HotspotPage::sampleVars(['chap-id' => '\\371', 'chap-challenge' => '\\357\\015', 'username' => ''])),
            'detect' => array_diff_key(HotspotPage::detect($original), ['selectors' => 1]),
            'selectors' => (array) json_decode((string) ($row['selectors'] ?? ''), true),
        ]);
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
