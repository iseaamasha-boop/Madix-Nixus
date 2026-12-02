<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\ApiError;
use Guard\Core\Crypto;

final class Devices
{
    public const PAIRING_TTL = 1800;
    public const MODES = ['normal', 'guard', 'silent', 'lost'];

    /** Per-device settings sent to the phone (plus stale_hours used by the server). */
    public const DEFAULTS = [
        'interval_normal' => 900,
        'interval_live' => 30,
        'auto_silent_on_sim_change' => true,
        'intruder_photo_after' => 2,
        'hardening' => true,
        'block_adb' => true,
        'sms_alerts' => true,
        'sms_interval_stolen' => 30,
        'sms_daily_cap' => 20,
        'stale_hours' => 6,
        'wipe_packages' => [
            'com.whatsapp', 'com.whatsapp.w4b', 'org.telegram.messenger', 'com.facebook.katana', 'com.facebook.orca',
            'com.instagram.android', 'com.android.chrome', 'com.google.android.gm', 'com.snapchat.android', 'com.zhiliaoapp.musically',
        ],
        'frp_accounts' => [],
    ];

    public function __construct(private App $app)
    {
    }

    public function create(string $name): int
    {
        $name = self::cleanName($name);
        $id = $this->app->db->insert('devices', [
            'name' => $name,
            'state' => 'pending',
            'created_at' => $this->app->clock->now(),
        ]);
        return $id;
    }

    public static function cleanName(string $name): string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 80) {
            throw new \InvalidArgumentException('اسم الجهاز مطلوب (حتى 80 حرفاً).');
        }
        return $name;
    }

    /** New one-time pairing code; older unused codes of the device stop working. */
    public function newPairingCode(int $deviceId): string
    {
        $device = $this->find($deviceId);
        if ($device === null || $device['state'] === 'revoked') {
            throw new \InvalidArgumentException('الجهاز غير موجود أو ملغى.');
        }
        $now = $this->app->clock->now();
        $this->app->db->exec('UPDATE pairing_codes SET used_at = :now WHERE device_id = :d AND used_at IS NULL', ['now' => $now, 'd' => $deviceId]);
        $code = Crypto::randomCode(8);
        $this->app->db->insert('pairing_codes', [
            'device_id' => $deviceId,
            'code_hash' => hash('sha256', $code),
            'expires_at' => $now + self::PAIRING_TTL,
            'created_at' => $now,
        ]);
        return $code;
    }

    /** Deep link for the QR in the panel. */
    public function pairingLink(string $code): string
    {
        return 'madixguard://pair?u=' . rawurlencode($this->app->config->baseUrl()) . '&c=' . rawurlencode($code);
    }

    /**
     * @param array<string, mixed> $info manufacturer, model, android, sdk, app_version, app_build
     * @return array{device: array<string, mixed>, secret: string}
     */
    public function pair(string $code, array $info, string $ip): array
    {
        $code = Crypto::normalizeCode($code);
        if (!preg_match('/^[' . Crypto::CODE_ALPHABET . ']{8}$/', $code)) {
            throw new ApiError(404, 'invalid_code', 'Pairing code is not valid.');
        }
        $now = $this->app->clock->now();
        return $this->app->db->tx(function () use ($code, $info, $ip, $now) {
            $row = $this->app->db->one('SELECT * FROM pairing_codes WHERE code_hash = ? FOR UPDATE', [hash('sha256', $code)]);
            if ($row === null) {
                throw new ApiError(404, 'invalid_code', 'Pairing code is not valid.');
            }
            if ($row['used_at'] !== null || (int) $row['expires_at'] < $now) {
                throw new ApiError(410, 'expired_code', 'Pairing code expired or already used.');
            }
            $device = $this->find((int) $row['device_id']);
            if ($device === null || $device['state'] === 'revoked') {
                throw new ApiError(410, 'expired_code', 'The device was removed.');
            }
            $secret = random_bytes(32);
            $this->app->db->update('pairing_codes', ['used_at' => $now], 'id = :id', ['id' => (int) $row['id']]);
            $this->app->db->update('devices', [
                'state' => 'active',
                'secret' => $this->app->crypto->encrypt($secret),
                'stream' => null,
                'fcm_token' => null,
                'paired_at' => $now,
                'last_seen_at' => $now,
                'last_ip' => $ip,
                'stale_alerted_at' => null,
                'manufacturer' => self::short($info['manufacturer'] ?? null, 64),
                'model' => self::short($info['model'] ?? null, 64),
                'android' => self::short($info['android'] ?? null, 16),
                'sdk' => isset($info['sdk']) && is_numeric($info['sdk']) ? max(0, min(1000, (int) $info['sdk'])) : null,
                'app_version' => self::short($info['app_version'] ?? null, 32),
                'app_build' => isset($info['app_build']) && is_numeric($info['app_build']) ? max(0, (int) $info['app_build']) : null,
            ], 'id = :id', ['id' => (int) $device['id']]);
            $this->app->audit()->log('device', 'device.paired', (int) $device['id'], ['model' => $info['model'] ?? null], $ip);
            return ['device' => $this->find((int) $device['id']), 'secret' => $secret];
        });
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->app->db->one('SELECT * FROM devices WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function all(bool $includeRevoked = false): array
    {
        return $this->app->db->all('SELECT * FROM devices ' . ($includeRevoked ? '' : "WHERE state <> 'revoked' ") . 'ORDER BY id');
    }

    /** @return list<array<string, mixed>> */
    public function active(): array
    {
        return $this->app->db->all("SELECT * FROM devices WHERE state = 'active' ORDER BY id");
    }

    public function secret(array $device): string
    {
        $sealed = (string) ($device['secret'] ?? '');
        if ($sealed === '') {
            throw new ApiError(401, 'unknown_device', 'Device is not paired.');
        }
        return $this->app->crypto->decrypt($sealed);
    }

    public function rename(int $id, string $name): void
    {
        $this->app->db->update('devices', ['name' => self::cleanName($name)], 'id = :id', ['id' => $id]);
    }

    public function revoke(int $id): void
    {
        $now = $this->app->clock->now();
        $this->app->db->update('devices', ['state' => 'revoked', 'secret' => null, 'fcm_token' => null, 'revoked_at' => $now], 'id = :id', ['id' => $id]);
        $this->app->db->exec("UPDATE commands SET status = 'cancelled' WHERE device_id = ? AND status IN ('pending','sent','received')", [$id]);
        $this->app->db->exec('UPDATE pairing_codes SET used_at = :now WHERE device_id = :d AND used_at IS NULL', ['now' => $now, 'd' => $id]);
    }

    /** Deletes a revoked device with all of its data and photo files. */
    public function purge(int $id): void
    {
        foreach ($this->app->db->all('SELECT path FROM photos WHERE device_id = ?', [$id]) as $p) {
            @unlink($this->app->storage((string) $p['path']));
        }
        foreach (['locations', 'events', 'commands', 'photos', 'pairing_codes', 'device_nonces'] as $table) {
            $this->app->db->exec("DELETE FROM $table WHERE device_id = ?", [$id]);
        }
        $this->app->db->exec('UPDATE telegram_chats SET device_id = NULL WHERE device_id = ?', [$id]);
        $this->app->db->exec('DELETE FROM devices WHERE id = ?', [$id]);
    }

    /** @return array<string, mixed> */
    public function settingsFor(array $device): array
    {
        $saved = json_in($device['settings_json'] ?? null) ?? [];
        return array_replace(self::DEFAULTS, array_intersect_key($saved, self::DEFAULTS));
    }

    /**
     * Validates and stores per-device settings (only the keys given).
     * @param array<string, mixed> $changes
     */
    public function updateSettings(int $id, array $changes): void
    {
        $device = $this->find($id) ?? throw new \InvalidArgumentException('الجهاز غير موجود.');
        $s = $this->settingsFor($device);
        foreach ($changes as $k => $v) {
            switch ($k) {
                case 'interval_normal':
                    $s[$k] = self::range($v, 300, 3600, 'فترة الإرسال العادية بين 5 و60 دقيقة.');
                    break;
                case 'interval_live':
                    $s[$k] = self::range($v, 10, 300, 'فترة التتبع المباشر بين 10 و300 ثانية.');
                    break;
                case 'intruder_photo_after':
                    $s[$k] = self::range($v, 0, 10, 'عدد المحاولات قبل التصوير بين 0 و10.');
                    break;
                case 'sms_interval_stolen':
                    $s[$k] = (int) $v === 0 ? 0 : self::range($v, 5, 240, 'فترة رسائل الموقع بين 5 و240 دقيقة (أو 0 للإيقاف).');
                    break;
                case 'sms_daily_cap':
                    $s[$k] = self::range($v, 0, 100, 'الحد اليومي للرسائل بين 0 و100.');
                    break;
                case 'stale_hours':
                    $s[$k] = self::range($v, 1, 168, 'مدة الغياب قبل التنبيه بين 1 و168 ساعة.');
                    break;
                case 'auto_silent_on_sim_change':
                case 'hardening':
                case 'block_adb':
                case 'sms_alerts':
                    $s[$k] = (bool) $v;
                    break;
                case 'wipe_packages':
                    $s[$k] = self::packageList($v);
                    break;
                case 'frp_accounts':
                    $list = is_array($v) ? $v : preg_split('/[\s,]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY);
                    $list = array_values(array_unique(array_map('trim', $list ?: [])));
                    foreach ($list as $acc) {
                        if (!preg_match('/^\d{5,30}$/', $acc)) {
                            throw new \InvalidArgumentException('معرّف حساب Google لحماية FRP يجب أن يكون أرقاماً.');
                        }
                    }
                    $s[$k] = $list;
                    break;
                default:
                    throw new \InvalidArgumentException('إعداد غير معروف: ' . $k);
            }
        }
        $this->app->db->update('devices', ['settings_json' => json_out($s)], 'id = :id', ['id' => $id]);
    }

    /**
     * The configuration the phone applies (PROTOCOL.md section 6).
     * @return array<string, mixed>
     */
    public function config(array $device): array
    {
        $s = $this->settingsFor($device);
        $settings = $this->app->settings();
        $cfg = [
            'interval_normal' => (int) $s['interval_normal'],
            'interval_live' => (int) $s['interval_live'],
            'trusted_numbers' => array_values((array) $settings->get('trusted_numbers', [])),
            'sms_prefix' => (string) $settings->get('sms_prefix', 'MX'),
            'sms_code' => $this->app->pins()->deviceRecord(Pins::SMS),
            'owner_pin' => $this->app->pins()->deviceRecord(Pins::OWNER),
            'lock_message' => (string) $settings->get('lock_message', ''),
            'contact_number' => (string) $settings->get('contact_number', ''),
            'auto_silent_on_sim_change' => (bool) $s['auto_silent_on_sim_change'],
            'intruder_photo_after' => (int) $s['intruder_photo_after'],
            'sms_alerts' => (bool) $s['sms_alerts'],
            'sms_interval_stolen' => (int) $s['sms_interval_stolen'],
            'sms_daily_cap' => (int) $s['sms_daily_cap'],
            'hardening' => (bool) $s['hardening'],
            'block_adb' => (bool) $s['block_adb'],
            'wipe_packages' => array_values($s['wipe_packages']),
            'frp_accounts' => array_values($s['frp_accounts']),
            'firebase' => $this->app->fcm()->clientConfig(),
        ];
        return ['version' => crc32(json_out($cfg))] + $cfg;
    }

    /**
     * Stores what the phone reported in a sync.
     * @param array<string, mixed> $status
     * @param array<string, mixed>|null $newest newest location of this sync
     */
    public function applyStatus(array $device, array $status, string $ip, int $now, ?array $newest): void
    {
        $clean = self::cleanStatus($status);
        $data = [
            'last_seen_at' => $now,
            'last_ip' => $ip,
        ];
        if ($clean) {
            // A sync may carry only part of the status: keep what the phone reported before.
            $data['status_json'] = json_out(array_replace(json_in($device['status_json'] ?? null) ?? [], $clean));
        }
        foreach (['manufacturer' => 64, 'model' => 64, 'android' => 16, 'app_version' => 32] as $k => $len) {
            if (isset($clean[$k])) {
                $data[$k] = self::short($clean[$k], $len);
            }
        }
        if (isset($clean['sdk'])) {
            $data['sdk'] = (int) $clean['sdk'];
        }
        if (isset($clean['app_build'])) {
            $data['app_build'] = (int) $clean['app_build'];
        }
        if (isset($clean['battery'])) {
            $data['battery'] = (int) $clean['battery'];
        }
        if (array_key_exists('charging', $clean)) {
            $data['charging'] = (int) (bool) $clean['charging'];
        }
        if (isset($clean['network'])) {
            $data['network'] = $clean['network'];
        }
        if (isset($clean['mode'])) {
            $data['reported_mode'] = $clean['mode'];
        }
        if (array_key_exists('fcm_token', $clean)) {
            $data['fcm_token'] = $clean['fcm_token'] !== null ? self::short($clean['fcm_token'], 4096) : null;
        }
        if ($newest !== null && (int) $newest['t'] > (int) ($device['last_loc_t'] ?? 0)) {
            $data['last_lat'] = (float) $newest['lat'];
            $data['last_lng'] = (float) $newest['lng'];
            $data['last_acc'] = isset($newest['acc']) ? (float) $newest['acc'] : null;
            $data['last_loc_t'] = (int) $newest['t'];
        }
        $this->app->db->update('devices', $data, 'id = :id', ['id' => (int) $device['id']]);
    }

    /**
     * Keeps only known status fields with sane types.
     * @param array<string, mixed> $s
     * @return array<string, mixed>
     */
    public static function cleanStatus(array $s): array
    {
        $out = [];
        $bools = ['charging', 'power_save', 'device_owner', 'admin', 'hardening', 'location_enabled', 'airplane', 'screen_secure', 'reset_token', 'battery_exempt', 'files_access', 'alarm'];
        foreach ($bools as $k) {
            if (array_key_exists($k, $s)) {
                $out[$k] = (bool) $s[$k];
            }
        }
        foreach (['battery' => [0, 100], 'sdk' => [0, 1000], 'app_build' => [0, PHP_INT_MAX], 'tracking' => [0, 3600], 'outbox' => [0, PHP_INT_MAX]] as $k => [$min, $max]) {
            if (isset($s[$k]) && is_numeric($s[$k])) {
                $out[$k] = max($min, min($max, (int) $s[$k]));
            }
        }
        if (isset($s['boot_t']) && is_numeric($s['boot_t'])) {
            $out['boot_t'] = (int) $s['boot_t'];
        }
        foreach (['network' => 12, 'wifi_ssid' => 64, 'mobile_operator' => 64, 'app_version' => 32, 'android' => 16, 'manufacturer' => 64, 'model' => 64] as $k => $len) {
            if (isset($s[$k]) && is_scalar($s[$k])) {
                $out[$k] = self::short((string) $s[$k], $len);
            }
        }
        if (isset($s['mode']) && in_array($s['mode'], self::MODES, true)) {
            $out['mode'] = $s['mode'];
        }
        if (array_key_exists('fcm_token', $s)) {
            $out['fcm_token'] = is_string($s['fcm_token']) && $s['fcm_token'] !== '' ? $s['fcm_token'] : null;
        }
        if (isset($s['permissions']) && is_array($s['permissions'])) {
            foreach (['location', 'background_location', 'camera', 'sms', 'phone', 'notifications'] as $p) {
                if (array_key_exists($p, $s['permissions'])) {
                    $out['permissions'][$p] = (bool) $s['permissions'][$p];
                }
            }
        }
        if (isset($s['sims']) && is_array($s['sims'])) {
            $out['sims'] = array_values(array_map([self::class, 'cleanSim'], array_slice(array_filter($s['sims'], 'is_array'), 0, 4)));
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public static function cleanSim(array $sim): array
    {
        return [
            'slot' => isset($sim['slot']) && is_numeric($sim['slot']) ? (int) $sim['slot'] : null,
            'carrier' => self::short($sim['carrier'] ?? null, 64),
            'mcc' => self::short($sim['mcc'] ?? null, 4),
            'mnc' => self::short($sim['mnc'] ?? null, 4),
            'sub_id' => isset($sim['sub_id']) && is_numeric($sim['sub_id']) ? (int) $sim['sub_id'] : null,
            'number' => self::short($sim['number'] ?? null, 32),
        ];
    }

    /** @return list<string> */
    public static function packageList(mixed $v): array
    {
        $list = is_array($v) ? $v : preg_split('/[\s,]+/', (string) $v, -1, PREG_SPLIT_NO_EMPTY);
        $out = [];
        foreach ($list ?: [] as $p) {
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*(\.[a-zA-Z0-9_]+)+$/', $p) || strlen($p) > 128) {
                throw new \InvalidArgumentException('اسم حزمة غير صالح: ' . $p);
            }
            if ($p === 'org.madix.guard') {
                continue;
            }
            $out[] = $p;
        }
        return array_values(array_unique($out));
    }

    private static function range(mixed $v, int $min, int $max, string $message): int
    {
        if (!is_numeric($v) || (int) $v < $min || (int) $v > $max) {
            throw new \InvalidArgumentException($message);
        }
        return (int) $v;
    }

    private static function short(mixed $v, int $len): ?string
    {
        if ($v === null || !is_scalar($v)) {
            return null;
        }
        $v = trim((string) $v);
        return $v === '' ? null : mb_substr($v, 0, $len);
    }
}
