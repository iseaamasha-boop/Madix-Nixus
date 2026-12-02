<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

final class Events
{
    public const TYPES = [
        'boot', 'shutdown', 'sim_changed', 'unlock_failed', 'unlock_succeeded', 'battery_low', 'battery_critical',
        'mode_changed', 'guard_motion', 'wifi_connected', 'sms_command', 'sms_auth_failed', 'tamper', 'app_started',
    ];

    public const MODE_NAMES = ['normal' => 'العادي', 'guard' => 'الحراسة', 'silent' => 'السرقة الصامت', 'lost' => 'السرقة الظاهر'];

    private const TAMPER = [
        'admin_disable_request' => 'محاولة إلغاء صلاحية مدير الجهاز',
        'permission_revoked' => 'سحب أحد أذونات التطبيق',
        'location_off' => 'إطفاء الموقع',
        'device_owner_lost' => 'فقدان صلاحية مالك الجهاز',
        'airplane_on' => 'تشغيل وضع الطيران',
    ];

    public function __construct(private App $app)
    {
    }

    /**
     * @param list<mixed> $items
     * @return array{0: int, 1: list<array<string, mixed>>} [ack seq, newly stored events]
     */
    public function storeBatch(int $deviceId, int $stream, array $items, int $now): array
    {
        $ack = (int) ($this->app->db->value('SELECT MAX(seq) FROM events WHERE device_id = ? AND stream = ?', [$deviceId, $stream]) ?? 0);
        $new = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['seq']) || !is_numeric($item['seq']) || (int) $item['seq'] < 1) {
                continue;
            }
            $seq = (int) $item['seq'];
            $ack = max($ack, $seq);
            $type = $item['type'] ?? null;
            if (!is_string($type) || !in_array($type, self::TYPES, true) || !isset($item['t']) || !is_numeric($item['t'])) {
                continue;
            }
            $data = is_array($item['data'] ?? null) ? $item['data'] : [];
            $json = json_out($data);
            if (strlen($json) > 8192) {
                $json = json_out(['truncated' => true]);
                $data = ['truncated' => true];
            }
            $id = $this->app->db->insert('events', [
                'device_id' => $deviceId,
                'stream' => $stream,
                'seq' => $seq,
                't' => (int) $item['t'],
                'type' => $type,
                'data_json' => $json,
                'received_at' => $now,
            ], true);
            if ($id > 0) {
                $new[] = ['id' => $id, 'type' => $type, 't' => (int) $item['t'], 'data' => $data];
            }
        }
        return [$ack, $new];
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $deviceId, int $limit = 50): array
    {
        $rows = $this->app->db->all('SELECT * FROM events WHERE device_id = ? ORDER BY t DESC, id DESC LIMIT ' . max(1, min(500, $limit)), [$deviceId]);
        foreach ($rows as &$r) {
            $r['data'] = json_in($r['data_json']) ?? [];
        }
        return $rows;
    }

    /** Arabic sentence for an event, or null when it is not worth a notification. */
    public function describe(array $event, ?string $mode = null, bool $forTimeline = false): ?string
    {
        $d = is_array($event['data'] ?? null) ? $event['data'] : [];
        $stolen = in_array($mode, ['silent', 'lost', 'guard'], true);
        switch ($event['type']) {
            case 'boot':
                return '🔄 تم تشغيل الجهاز' . (!empty($d['locked']) ? ' (قبل فك القفل)' : '') . '.';
            case 'shutdown':
                return '⏻ بدأ إطفاء الجهاز.';
            case 'sim_changed':
                $new = is_array($d['new'] ?? null) ? $d['new'] : [];
                if (!$new) {
                    return '⚠️ نُزعت الشريحة من الجهاز.';
                }
                $parts = [];
                foreach ($new as $sim) {
                    if (!is_array($sim)) {
                        continue;
                    }
                    $parts[] = trim(($sim['carrier'] ?? 'شريحة') . ' ' . ($sim['number'] ?? '') . ' (' . ($sim['mcc'] ?? '?') . '-' . ($sim['mnc'] ?? '?') . ')');
                }
                return '⚠️ تغيّرت الشريحة! الجديدة: ' . implode('، ', $parts) . '. إن كانت فيها رصيد فستصلك رسالة SMS منها برقمها.';
            case 'unlock_failed':
                return '🚫 محاولة فتح خاطئة لقفل الشاشة' . (isset($d['count']) ? ' (المحاولة ' . (int) $d['count'] . ')' : '') . '.';
            case 'unlock_succeeded':
                return $stolen || $forTimeline ? '🔓 فُتح قفل الشاشة بالرمز الصحيح' . ($stolen ? ' أثناء ' . $this->modeName($mode) : '') . '.' : null;
            case 'battery_low':
                return '🔋 البطارية منخفضة: ' . (int) ($d['level'] ?? 0) . '%.';
            case 'battery_critical':
                return '🪫 البطارية حرجة: ' . (int) ($d['level'] ?? 0) . '% — قد تكون هذه آخر رسالة قبل انطفائه.';
            case 'mode_changed':
                $by = ['command' => 'بأمر منك', 'sms' => 'برسالة SMS', 'auto' => 'تلقائياً', 'owner' => 'من الجوال نفسه'][$d['by'] ?? ''] ?? '';
                return '🛡️ تغيّر الوضع إلى ' . $this->modeName((string) ($d['to'] ?? '')) . ($by !== '' ? ' (' . $by . ')' : '') . '.';
            case 'guard_motion':
                return '🚨 تحرّك الجهاز وهو في وضع الحراسة!';
            case 'wifi_connected':
                $ssid = (string) ($d['ssid'] ?? '');
                return $stolen || $forTimeline ? '📶 اتصل بشبكة واي فاي' . ($ssid !== '' ? ': ' . $ssid : '') . '.' : null;
            case 'sms_command':
                return '✉️ وصل أمر SMS: ' . strtoupper((string) ($d['command'] ?? '')) . ' من ' . ($d['from'] ?? '?') . (empty($d['ok']) ? ' (لم يُنفذ)' : '') . '.';
            case 'sms_auth_failed':
                return '⛔ رسالة أوامر SMS برمز خاطئ من ' . ($d['from'] ?? '?') . '.';
            case 'tamper':
                return '⚠️ محاولة عبث: ' . (self::TAMPER[$d['what'] ?? ''] ?? (string) ($d['what'] ?? '')) . '.';
            case 'app_started':
                return $forTimeline ? 'بدأ تطبيق الحماية (الإصدار ' . ($d['version'] ?? '?') . ').' : null;
        }
        return null;
    }

    public function modeName(?string $mode): string
    {
        return 'وضع ' . (self::MODE_NAMES[$mode ?? ''] ?? (string) $mode);
    }

    /**
     * Sends a Telegram alert for each new event worth one.
     * @param list<array<string, mixed>> $events
     */
    public function alert(array $device, array $events): void
    {
        $mode = $device['reported_mode'] ?? 'normal';
        foreach ($events as $event) {
            if ($event['type'] === 'mode_changed') {
                $mode = (string) ($event['data']['to'] ?? $mode);
            }
            $text = $this->describe($event, $mode);
            if ($text === null) {
                continue;
            }
            $this->app->notifier()->alert($device, $text, $this->app->format()->ago((int) ($event['t'] / 1000)));
        }
    }
}
