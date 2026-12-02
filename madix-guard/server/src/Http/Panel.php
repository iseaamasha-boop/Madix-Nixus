<?php
declare(strict_types=1);

namespace Guard\Http;

use Guard\App;
use Guard\Core\NotFound;
use Guard\Core\Request;
use Guard\Core\Response;
use Guard\Core\Session;
use Guard\Services\Commands;
use Guard\Services\Devices;
use Guard\Services\Fcm;
use Guard\Services\Format;
use Guard\Services\Pins;
use Guard\Services\Totp;

/** The owner's web panel (Arabic, right-to-left). */
final class Panel
{
    private ?array $user = null;

    public function __construct(private App $app, private Session $session)
    {
    }

    // ------------------------------------------------------------------ login

    public function loginForm(Request $r): Response
    {
        $this->session->start($r);
        if ($this->currentUser() !== null) {
            return Response::redirect('/');
        }
        $expired = (bool) $this->session->get('expired');
        $this->session->remove('expired');
        return $this->page('login', ['title' => 'الدخول', 'expired' => $expired, 'noUsers' => $this->app->auth()->count() === 0], 'bare');
    }

    public function login(Request $r): Response
    {
        $this->session->start($r);
        if (!$this->validPost($r)) {
            return $this->back('/login', 'error', 'انتهت صلاحية الصفحة، حاول مرة أخرى.');
        }
        try {
            $user = $this->app->auth()->attempt($r->str('username'), (string) $r->input('password', ''), $r->ip);
        } catch (\RuntimeException $e) {
            return $this->back('/login', 'error', $e->getMessage());
        }
        if ($user === null) {
            return $this->back('/login', 'error', 'اسم المستخدم أو كلمة المرور غير صحيحة.');
        }
        if ((int) $user['totp_enabled'] === 1) {
            $this->session->set('pending_uid', (int) $user['id']);
            $this->session->set('pending_at', $this->app->clock->now());
            return Response::redirect('/login/2fa');
        }
        $this->session->login((int) $user['id']);
        $this->app->auth()->recordLogin($user, $r->ip);
        return Response::redirect('/');
    }

    public function twoFactorForm(Request $r): Response
    {
        $this->session->start($r);
        if (!$this->pendingUser()) {
            return Response::redirect('/login');
        }
        return $this->page('two_factor', ['title' => 'التحقق بخطوتين'], 'bare');
    }

    public function twoFactor(Request $r): Response
    {
        $this->session->start($r);
        $user = $this->pendingUser();
        if ($user === null || !$this->validPost($r)) {
            return Response::redirect('/login');
        }
        try {
            $ok = $this->app->auth()->verifyTotp($user, $r->str('code'), $r->ip);
        } catch (\RuntimeException $e) {
            return $this->back('/login/2fa', 'error', $e->getMessage());
        }
        if (!$ok) {
            return $this->back('/login/2fa', 'error', 'الرمز غير صحيح أو مستخدم من قبل.');
        }
        $this->session->login((int) $user['id']);
        $this->app->auth()->recordLogin($user, $r->ip);
        return Response::redirect('/');
    }

    public function logout(Request $r): Response
    {
        $this->session->start($r);
        if ($this->validPost($r)) {
            $this->session->logout();
        }
        return Response::redirect('/login');
    }

    // -------------------------------------------------------------- dashboard

    public function dashboard(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        $devices = $this->app->devices()->all();
        return $this->page('dashboard', [
            'title' => 'الأجهزة',
            'devices' => $devices,
            'setup' => $this->setupSteps(),
        ]);
    }

    /** @return list<array{string, bool, string}> */
    private function setupSteps(): array
    {
        $pins = $this->app->pins();
        $user = $this->user ?? [];
        return [
            ['حدّد رمز المالك (لأوامر الخطر والخروج من وضع السرقة)', $pins->isSet(Pins::OWNER), '/settings#pins'],
            ['حدّد رمز رسائل SMS (للتحكم بلا إنترنت)', $pins->isSet(Pins::SMS), '/settings#pins'],
            ['أضف أرقام التنبيه الموثوقة (تصلها رسالة عند تغيير الشريحة)', (bool) $this->app->settings()->get('trusted_numbers'), '/settings#alerts'],
            ['اربط بوت تيليجرام لتصلك التنبيهات', (bool) $this->app->db->value('SELECT 1 FROM telegram_chats LIMIT 1'), '/settings#telegram'],
            ['فعّل التحقق بخطوتين لحسابك', (int) ($user['totp_enabled'] ?? 0) === 1, '/settings#account'],
            ['أضف الجوال واربطه بالتطبيق', (bool) $this->app->devices()->active(), '/#add'],
            ['اختياري: Firebase لوصول الأوامر فوراً', $this->app->fcm()->configured(), '/settings#firebase'],
        ];
    }

    public function createDevice(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        try {
            $id = $this->app->devices()->create($r->str('name'));
            $code = $this->app->devices()->newPairingCode($id);
        } catch (\InvalidArgumentException $e) {
            return $this->back('/', 'error', $e->getMessage());
        }
        $this->app->audit()->log($this->actor(), 'device.created', $id, [], $r->ip);
        $this->session->set('pair', ['device' => $id, 'code' => $code, 'exp' => $this->app->clock->now() + Devices::PAIRING_TTL]);
        return $this->back('/devices/' . $id . '#pair', 'ok', 'أُضيف الجهاز. اربطه الآن بالرمز الظاهر.');
    }

    // ----------------------------------------------------------------- device

    public function device(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        $id = (int) $device['id'];
        $pair = $this->session->get('pair');
        $showPair = is_array($pair) && (int) $pair['device'] === $id && (int) $pair['exp'] > $this->app->clock->now()
            && $this->app->db->value('SELECT used_at FROM pairing_codes WHERE code_hash = ?', [hash('sha256', (string) $pair['code'])]) === null;
        if (is_array($pair) && (int) $pair['device'] === $id && !$showPair) {
            $this->session->remove('pair');
        }
        return $this->page('device', [
            'title' => $device['name'],
            'device' => $device,
            'status' => json_in($device['status_json'] ?? null) ?? [],
            'settings' => $this->app->devices()->settingsFor($device),
            'events' => $this->app->events()->recent($id, 40),
            'photos' => $this->app->photos()->recent($id, 12),
            'history' => $this->app->commands()->history($id, 25),
            'pair' => $showPair ? $pair : null,
            'pairLink' => $showPair ? $this->app->devices()->pairingLink((string) $pair['code']) : null,
            'apk' => is_file($this->app->storage('app/MadixGuard.apk')),
            'ownerPinSet' => $this->app->pins()->isSet(Pins::OWNER),
            'eta' => $device['state'] === 'active' ? $this->app->bot()->eta($device) : '',
            'map' => $device['state'] !== 'pending',
            'qr' => $showPair,
        ]);
    }

    /** JSON for the live map: points of the chosen window and the current status. */
    public function track(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        $hours = max(1, min(24 * 30, $r->int('hours', 24)));
        $now = $this->app->clock->now();
        $points = $this->app->locations()->range((int) $device['id'], ($now - $hours * 3600) * 1000, ($now + 600) * 1000, 5000);
        $f = $this->app->format();
        $status = json_in($device['status_json'] ?? null) ?? [];
        return Response::json([
            'ok' => true,
            'points' => array_map(static fn ($p) => [
                round((float) $p['lng'], 6), round((float) $p['lat'], 6), (int) $p['t'],
                $p['acc'] !== null ? (int) round((float) $p['acc']) : null, $p['src'], $p['bat'] !== null ? (int) $p['bat'] : null,
            ], $points),
            'last' => $device['last_lat'] !== null ? [
                'lng' => (float) $device['last_lng'], 'lat' => (float) $device['last_lat'],
                'acc' => $device['last_acc'] !== null ? (int) round((float) $device['last_acc']) : null,
                't' => (int) $device['last_loc_t'], 'ago' => $f->ago(intdiv((int) $device['last_loc_t'], 1000)),
            ] : null,
            'status' => [
                'seen' => $f->ago((int) $device['last_seen_at']),
                'battery' => Format::battery($device['battery'], $device['charging']),
                'network' => Format::network($device['network']) . (!empty($status['wifi_ssid']) ? ' · ' . $status['wifi_ssid'] : ''),
                'mode' => $device['reported_mode'] ?? 'normal',
                'mode_name' => $this->app->events()->modeName($device['reported_mode'] ?? 'normal'),
                'tracking' => (int) ($status['tracking'] ?? 0),
            ],
            'tz' => $this->app->tz()->getName(),
        ]);
    }

    public function pairDevice(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        try {
            $code = $this->app->devices()->newPairingCode((int) $device['id']);
        } catch (\InvalidArgumentException $e) {
            return $this->back('/devices/' . $device['id'], 'error', $e->getMessage());
        }
        $this->app->audit()->log($this->actor(), 'device.pair_code', (int) $device['id'], [], $r->ip);
        $this->session->set('pair', ['device' => (int) $device['id'], 'code' => $code, 'exp' => $this->app->clock->now() + Devices::PAIRING_TTL]);
        return $this->back('/devices/' . $device['id'] . '#pair', 'ok', 'رمز ربط جديد صالح 30 دقيقة.');
    }

    public function command(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        $type = $r->str('type');
        $args = [];
        foreach (['interval', 'seconds', 'text', 'number', 'mode', 'camera', 'new'] as $k) {
            if ($r->input($k) !== null && $r->input($k) !== '') {
                $args[$k] = $r->str($k);
            }
        }
        if ($r->input('stop')) {
            $args['stop'] = true;
        }
        if ($r->input('clear')) {
            $args['clear'] = true;
        }
        try {
            $this->app->commands()->enqueue($device, $type, $args, 'panel', (string) ($this->user['id'] ?? ''), $r->input('pin') !== null ? $r->str('pin') : null);
            $msg = 'أُرسل أمر «' . Commands::label($type) . '». ' . $this->app->bot()->eta($this->app->devices()->find((int) $device['id']) ?? $device);
            $ok = true;
        } catch (\InvalidArgumentException $e) {
            $msg = $e->getMessage();
            $ok = false;
        }
        if ($r->wantsJson()) {
            // Refusals are a normal answer for the page (not an HTTP error), so the browser console stays clean.
            return Response::json(['ok' => $ok, 'message' => $msg]);
        }
        return $this->back('/devices/' . $device['id'], $ok ? 'ok' : 'error', $msg);
    }

    public function deviceSettings(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        $id = (int) $device['id'];
        try {
            if ($r->str('name') !== '') {
                $this->app->devices()->rename($id, $r->str('name'));
            }
            $this->app->devices()->updateSettings($id, [
                'interval_normal' => $r->int('interval_normal_min', 15) * 60,
                'interval_live' => $r->int('interval_live', 30),
                'intruder_photo_after' => $r->int('intruder_photo_after', 2),
                'sms_interval_stolen' => $r->int('sms_interval_stolen', 30),
                'sms_daily_cap' => $r->int('sms_daily_cap', 20),
                'stale_hours' => $r->int('stale_hours', 6),
                'auto_silent_on_sim_change' => (bool) $r->input('auto_silent_on_sim_change'),
                'hardening' => (bool) $r->input('hardening'),
                'block_adb' => (bool) $r->input('block_adb'),
                'sms_alerts' => (bool) $r->input('sms_alerts'),
                'wipe_packages' => (string) $r->input('wipe_packages', ''),
                'frp_accounts' => (string) $r->input('frp_accounts', ''),
            ]);
        } catch (\InvalidArgumentException $e) {
            return $this->back('/devices/' . $id . '#settings', 'error', $e->getMessage());
        }
        $this->app->audit()->log($this->actor(), 'device.settings', $id, [], $r->ip);
        return $this->back('/devices/' . $id . '#settings', 'ok', 'حُفظت إعدادات الجهاز، وتصله في المزامنة القادمة.');
    }

    public function revokeDevice(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        if ($r->str('confirm') !== $device['name']) {
            return $this->back('/devices/' . $device['id'] . '#danger', 'error', 'اكتب اسم الجهاز كما هو لتأكيد الإلغاء.');
        }
        $this->app->devices()->revoke((int) $device['id']);
        $this->app->audit()->log($this->actor(), 'device.revoked', (int) $device['id'], [], $r->ip);
        return $this->back('/devices/' . $device['id'], 'ok', 'أُلغي ربط الجهاز. لن يقبل الخادم طلباته بعد الآن.');
    }

    public function deleteDevice(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $device = $this->deviceOr404($r);
        if ($device['state'] !== 'revoked' && $device['state'] !== 'pending') {
            return $this->back('/devices/' . $device['id'] . '#danger', 'error', 'ألغِ ربط الجهاز أولاً.');
        }
        if ($r->str('confirm') !== $device['name']) {
            return $this->back('/devices/' . $device['id'] . '#danger', 'error', 'اكتب اسم الجهاز كما هو لتأكيد الحذف.');
        }
        $this->app->devices()->purge((int) $device['id']);
        $this->app->audit()->log($this->actor(), 'device.deleted', (int) $device['id'], [], $r->ip);
        return $this->back('/', 'ok', 'حُذف الجهاز وكل بياناته.');
    }

    public function photo(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        $row = ctype_digit($r->param('id')) ? $this->app->photos()->find((int) $r->param('id')) : null;
        $file = $row !== null ? $this->app->photos()->file($row) : '';
        if ($row === null || !is_file($file)) {
            throw new NotFound();
        }
        return new Response((string) file_get_contents($file), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=86400']);
    }

    // --------------------------------------------------------- commands list

    public function commandsList(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        return $this->page('commands', [
            'title' => 'قائمة الأوامر',
            'prefix' => (string) $this->app->settings()->get('sms_prefix', 'MX'),
            'bot' => $this->app->settings()->get('telegram_bot'),
        ]);
    }

    // --------------------------------------------------------------- settings

    public function settings(Request $r): Response
    {
        if (($deny = $this->guard($r)) !== null) {
            return $deny;
        }
        $s = $this->app->settings();
        $totpSecret = $this->session->get('totp_setup');
        if ((int) $this->user['totp_enabled'] === 0 && !is_string($totpSecret)) {
            $totpSecret = Totp::newSecret();
            $this->session->set('totp_setup', $totpSecret);
        }
        $link = $this->session->get('tg_link');
        $showLink = is_array($link) && (int) $link['exp'] > $this->app->clock->now();
        return $this->page('settings', [
            'title' => 'الإعدادات',
            'user' => $this->user,
            'totpSecret' => (int) $this->user['totp_enabled'] === 0 ? $totpSecret : null,
            'totpUri' => (int) $this->user['totp_enabled'] === 0 ? Totp::uri((string) $totpSecret, (string) $this->user['username']) : null,
            'ownerPinSet' => $this->app->pins()->isSet(Pins::OWNER),
            'smsCodeSet' => $this->app->pins()->isSet(Pins::SMS),
            'trusted' => implode("\n", (array) $s->get('trusted_numbers', [])),
            'lockMessage' => (string) $s->get('lock_message', ''),
            'contactNumber' => (string) $s->get('contact_number', ''),
            'smsPrefix' => (string) $s->get('sms_prefix', 'MX'),
            'timezone' => $this->app->tz()->getName(),
            'retention' => (int) $s->get('retention_days', 90),
            'telegram' => $this->app->telegram()->configured(),
            'bot' => $s->get('telegram_bot'),
            'chats' => $this->app->db->all('SELECT * FROM telegram_chats ORDER BY id'),
            'link' => $showLink ? $link : null,
            'firebase' => $s->get(Fcm::CLIENT_KEY) ?: [],
            'firebaseReady' => $this->app->fcm()->configured(),
            'audit' => $this->app->audit()->recent(40),
            'cronAt' => (int) $s->get('cron_at', 0),
            'qr' => true,
        ]);
    }

    public function saveSettings(Request $r): Response
    {
        if (($deny = $this->guard($r, true)) !== null) {
            return $deny;
        }
        $section = $r->param('section');
        $s = $this->app->settings();
        try {
            switch ($section) {
                case 'password':
                    if (!password_verify((string) $r->input('current', ''), (string) $this->user['password_hash'])) {
                        throw new \InvalidArgumentException('كلمة المرور الحالية غير صحيحة.');
                    }
                    if ((string) $r->input('new', '') !== (string) $r->input('confirm', '')) {
                        throw new \InvalidArgumentException('كلمتا المرور الجديدتان غير متطابقتين.');
                    }
                    $this->app->auth()->setPassword((int) $this->user['id'], (string) $r->input('new', ''));
                    $msg = 'تغيّرت كلمة المرور.';
                    $anchor = 'account';
                    break;
                case 'totp':
                    $secret = (string) $this->session->get('totp_setup', '');
                    if ($secret === '' || !$this->app->auth()->enableTotp($this->user, $secret, $r->str('code'))) {
                        throw new \InvalidArgumentException('الرمز غير صحيح. تأكد من وقت الجوال وأعد المحاولة.');
                    }
                    $this->session->remove('totp_setup');
                    $msg = 'فُعّل التحقق بخطوتين.';
                    $anchor = 'account';
                    break;
                case 'totp-off':
                    if (!password_verify((string) $r->input('current', ''), (string) $this->user['password_hash'])) {
                        throw new \InvalidArgumentException('كلمة المرور غير صحيحة.');
                    }
                    $this->app->auth()->disableTotp((int) $this->user['id']);
                    $msg = 'أُوقف التحقق بخطوتين.';
                    $anchor = 'account';
                    break;
                case 'pins':
                    $owner = $r->str('owner_pin');
                    $sms = $r->str('sms_code');
                    if ($owner === '' && $sms === '') {
                        throw new \InvalidArgumentException('اكتب الرمز الذي تريد تعيينه.');
                    }
                    if ($owner !== '') {
                        if ($this->app->pins()->isSet(Pins::OWNER) && !$this->app->pins()->verify(Pins::OWNER, $r->str('owner_pin_current'))) {
                            throw new \InvalidArgumentException('رمز المالك الحالي غير صحيح.');
                        }
                        if ($owner !== $r->str('owner_pin_confirm')) {
                            throw new \InvalidArgumentException('تأكيد رمز المالك غير مطابق.');
                        }
                        $this->app->pins()->set(Pins::OWNER, $owner);
                    }
                    if ($sms !== '') {
                        $this->app->pins()->set(Pins::SMS, $sms);
                    }
                    $msg = 'حُفظت الرموز، وتصل الجوال في المزامنة القادمة.';
                    $anchor = 'pins';
                    break;
                case 'alerts':
                    $numbers = [];
                    foreach (preg_split('/[\r\n,]+/', ascii_digits((string) $r->input('trusted_numbers', ''))) ?: [] as $n) {
                        $n = preg_replace('/[\s\-()]/', '', trim($n)) ?? '';
                        if ($n === '') {
                            continue;
                        }
                        if (!preg_match('/^\+?\d{6,15}$/', $n)) {
                            throw new \InvalidArgumentException('رقم غير صالح: ' . $n);
                        }
                        $numbers[] = $n;
                    }
                    if (count($numbers) > 5) {
                        throw new \InvalidArgumentException('حتى 5 أرقام فقط.');
                    }
                    $prefix = strtoupper($r->str('sms_prefix') ?: 'MX');
                    if (!preg_match('/^[A-Z]{2,6}$/', $prefix)) {
                        throw new \InvalidArgumentException('بادئة الرسائل من 2 إلى 6 أحرف إنجليزية.');
                    }
                    $lock = $r->str('lock_message');
                    if (mb_strlen($lock) > 200) {
                        throw new \InvalidArgumentException('رسالة شاشة القفل حتى 200 حرف.');
                    }
                    $contact = preg_replace('/[\s\-()]/', '', ascii_digits($r->str('contact_number'))) ?? '';
                    if ($contact !== '' && !preg_match('/^\+?\d{6,15}$/', $contact)) {
                        throw new \InvalidArgumentException('رقم التواصل غير صالح.');
                    }
                    $s->set('trusted_numbers', array_values(array_unique($numbers)));
                    $s->set('sms_prefix', $prefix);
                    $s->set('lock_message', $lock);
                    $s->set('contact_number', $contact);
                    $msg = 'حُفظت إعدادات التنبيه.';
                    $anchor = 'alerts';
                    break;
                case 'general':
                    $tz = $r->str('timezone');
                    if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
                        throw new \InvalidArgumentException('المنطقة الزمنية غير معروفة.');
                    }
                    $days = $r->int('retention_days', 90);
                    if ($days < 7 || $days > 3650) {
                        throw new \InvalidArgumentException('مدة الاحتفاظ بين 7 و3650 يوماً.');
                    }
                    $s->set('timezone', $tz);
                    $s->set('retention_days', $days);
                    $msg = 'حُفظت الإعدادات العامة.';
                    $anchor = 'general';
                    break;
                case 'telegram':
                    $res = $this->app->bot()->setup($r->str('token'));
                    $msg = 'تم ربط البوت @' . $res['username'] . '. أنشئ رمز ربط المحادثة الآن.';
                    $anchor = 'telegram';
                    break;
                case 'telegram-link':
                    if (!$this->app->telegram()->configured()) {
                        throw new \InvalidArgumentException('اربط البوت أولاً.');
                    }
                    $code = $this->app->bot()->newLinkCode();
                    $this->session->set('tg_link', ['code' => $code, 'url' => $this->app->bot()->linkUrl($code), 'exp' => $this->app->clock->now() + 900]);
                    $msg = 'رمز ربط المحادثة جاهز (15 دقيقة).';
                    $anchor = 'telegram';
                    break;
                case 'telegram-unlink':
                    $this->app->db->exec('DELETE FROM telegram_chats WHERE id = ?', [$r->int('chat')]);
                    $msg = 'أُلغي ربط المحادثة.';
                    $anchor = 'telegram';
                    break;
                case 'telegram-off':
                    $this->app->bot()->disconnect();
                    $msg = 'فُصل البوت.';
                    $anchor = 'telegram';
                    break;
                case 'telegram-test':
                    $chats = $this->app->notifier()->chats();
                    if (!$chats) {
                        throw new \InvalidArgumentException('لا توجد محادثة مربوطة.');
                    }
                    foreach ($chats as $c) {
                        $this->app->telegram()->sendMessage($c, '✅ رسالة تجربة من لوحة تحكم MADIX Guard.');
                    }
                    $msg = 'أُرسلت رسالة تجربة.';
                    $anchor = 'telegram';
                    break;
                case 'firebase':
                    $this->app->fcm()->save([
                        'api_key' => $r->str('api_key'), 'app_id' => $r->str('app_id'),
                        'project_id' => $r->str('project_id'), 'sender_id' => $r->str('sender_id'),
                    ], (string) $r->input('service_account', ''));
                    $msg = $this->app->fcm()->accessToken() !== null
                        ? 'حُفظ Firebase وتم التحقق من حساب الخدمة.'
                        : 'حُفظ Firebase، لكن تعذّر الحصول على رمز الدخول من Google الآن (راجع سجل الخادم).';
                    $anchor = 'firebase';
                    break;
                case 'firebase-off':
                    $this->app->fcm()->clear();
                    $msg = 'أُزيلت إعدادات Firebase.';
                    $anchor = 'firebase';
                    break;
                default:
                    throw new NotFound();
            }
        } catch (\InvalidArgumentException $e) {
            return $this->back('/settings#' . ($section === 'totp-off' || $section === 'password' || $section === 'totp' ? 'account' : explode('-', $section)[0]), 'error', $e->getMessage());
        }
        $this->app->audit()->log($this->actor(), 'settings.' . $section, null, [], $r->ip);
        return $this->back('/settings#' . $anchor, 'ok', $msg);
    }

    // ---------------------------------------------------------------- helpers

    /** Null when the request may continue; otherwise the redirect or error to answer. */
    private function guard(Request $r, bool $post = false): ?Response
    {
        $this->session->start($r);
        $this->user = $this->currentUser();
        if ($this->user === null) {
            return $r->wantsJson() ? Response::json(['ok' => false, 'error' => 'login'], 401) : Response::redirect('/login');
        }
        if ($post && !$this->validPost($r)) {
            $msg = 'انتهت صلاحية الصفحة. حدّث الصفحة وأعد المحاولة.';
            return $r->wantsJson() ? Response::json(['ok' => false, 'message' => $msg], 419) : $this->back('/', 'error', $msg);
        }
        $this->app->view()->shared['csrf'] = $this->session->csrf();
        return null;
    }

    private function validPost(Request $r): bool
    {
        $origin = $r->header('origin');
        if ($origin !== '' && $origin !== 'null') {
            $host = parse_url($origin, PHP_URL_HOST);
            if ($host !== $r->header('host') && $host !== parse_url($this->app->config->baseUrl(), PHP_URL_HOST) && $host !== explode(':', $r->header('host'))[0]) {
                return false;
            }
        }
        return $this->session->checkCsrf((string) ($r->post['_csrf'] ?? $r->header('x-csrf-token')));
    }

    /** @return array<string, mixed>|null */
    private function currentUser(): ?array
    {
        $id = $this->session->userId();
        return $id === null ? null : $this->app->auth()->find($id);
    }

    /** @return array<string, mixed>|null */
    private function pendingUser(): ?array
    {
        $id = $this->session->get('pending_uid');
        if (!$id || (int) $this->session->get('pending_at', 0) < $this->app->clock->now() - 300) {
            return null;
        }
        return $this->app->auth()->find((int) $id);
    }

    /** @return array<string, mixed> */
    private function deviceOr404(Request $r): array
    {
        $id = $r->param('id');
        $device = ctype_digit($id) ? $this->app->devices()->find((int) $id) : null;
        if ($device === null) {
            throw new NotFound();
        }
        return $device;
    }

    private function actor(): string
    {
        return 'panel:' . ($this->user['username'] ?? '?');
    }

    private function back(string $to, string $type, string $message): Response
    {
        $this->session->flash($type, $message);
        return Response::redirect($to);
    }

    private function page(string $view, array $vars, string $layout = 'layout'): Response
    {
        $vars += [
            'user' => $this->user,
            'flashes' => $this->session->flashes(),
            'csrf' => $this->session->csrf(),
            'format' => $this->app->format(),
            'app' => $this->app,
        ];
        return Response::html($this->app->view()->render($view, $vars, $layout));
    }
}

