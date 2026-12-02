<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

final class Commands
{
    /** type => [Arabic label, lifetime in seconds, needs the owner PIN] */
    public const CATALOG = [
        'locate' => ['طلب الموقع الآن', 3600, false],
        'track' => ['التتبع المباشر', 3600, false],
        'alarm' => ['الصفارة', 900, false],
        'lock' => ['قفل الشاشة', 3600, false],
        'message' => ['رسالة شاشة القفل', 86400, false],
        'mode' => ['تغيير الوضع', 259200, false],
        'photo' => ['التقاط صورة', 3600, false],
        'info' => ['معلومات الشبكة والشريحة', 3600, false],
        'sync' => ['مزامنة فورية', 3600, false],
        'passcode' => ['تغيير رمز قفل الشاشة', 3600, true],
        'wipe_data' => ['حذف البيانات الحساسة', 86400, true],
        'wipe' => ['المسح الكامل للجهاز', 259200, true],
        'release' => ['إلغاء صلاحية مالك الجهاز', 3600, true],
    ];

    public const STATUS_NAMES = [
        'pending' => 'بالانتظار', 'sent' => 'أُرسل للجهاز', 'received' => 'وصل للجهاز', 'done' => 'تم',
        'failed' => 'فشل', 'expired' => 'انتهت مهلته', 'cancelled' => 'أُلغي',
    ];

    /** A command is resent when the phone did not confirm it within this many seconds. */
    public const RESEND_AFTER = 45;

    public function __construct(private App $app)
    {
    }

    public static function label(string $type): string
    {
        return self::CATALOG[$type][0] ?? $type;
    }

    public static function isDanger(string $type): bool
    {
        return (bool) (self::CATALOG[$type][2] ?? false);
    }

    /**
     * Normalizes the arguments of a command (without the PIN).
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function validate(string $type, array $args): array
    {
        $int = static function (mixed $v, int $min, int $max, string $msg): int {
            $v = is_string($v) ? ascii_digits(trim($v)) : $v;
            if (!is_numeric($v) || (int) $v < $min || (int) $v > $max) {
                throw new \InvalidArgumentException($msg);
            }
            return (int) $v;
        };
        switch ($type) {
            case 'locate':
            case 'lock':
            case 'info':
            case 'sync':
            case 'wipe_data':
            case 'wipe':
            case 'release':
                return [];
            case 'track':
                $iv = $args['interval'] ?? 30;
                if ($iv === 'off' || (is_numeric($iv) && (int) $iv === 0)) {
                    return ['interval' => 0];
                }
                return ['interval' => $int($iv, 10, 600, 'فترة التتبع بين 10 و600 ثانية.')];
            case 'alarm':
                if (!empty($args['stop'])) {
                    return ['stop' => true];
                }
                return ['seconds' => $int($args['seconds'] ?? 60, 5, 600, 'مدة الصفارة بين 5 و600 ثانية.')];
            case 'message':
                $text = trim((string) ($args['text'] ?? ''));
                $number = trim(ascii_digits((string) ($args['number'] ?? '')));
                if ($text === '' && empty($args['clear'])) {
                    throw new \InvalidArgumentException('اكتب نص الرسالة.');
                }
                if (mb_strlen($text) > 200) {
                    throw new \InvalidArgumentException('الرسالة حتى 200 حرف.');
                }
                if ($number !== '' && !preg_match('/^\+?[0-9 ]{3,20}$/', $number)) {
                    throw new \InvalidArgumentException('رقم التواصل غير صالح.');
                }
                return array_filter(['text' => $text, 'number' => $number, 'clear' => $text === '' ? true : null], static fn ($v) => $v !== null && $v !== '');
            case 'mode':
                $mode = (string) ($args['mode'] ?? '');
                if (!in_array($mode, Devices::MODES, true)) {
                    throw new \InvalidArgumentException('وضع غير معروف.');
                }
                return ['mode' => $mode];
            case 'photo':
                $cam = (string) ($args['camera'] ?? 'front');
                if (!in_array($cam, ['front', 'back'], true)) {
                    throw new \InvalidArgumentException('اختر الكاميرا الأمامية أو الخلفية.');
                }
                return ['camera' => $cam];
            case 'passcode':
                $new = ascii_digits(trim((string) ($args['new'] ?? '')));
                if (!preg_match('/^\d{4,16}$/', $new)) {
                    throw new \InvalidArgumentException('رمز القفل الجديد من 4 إلى 16 رقماً.');
                }
                return ['new' => $new];
        }
        throw new \InvalidArgumentException('أمر غير معروف: ' . $type);
    }

    /**
     * Queues a command. Dangerous commands need the owner PIN, checked here and again on the phone.
     * @param array<string, mixed> $args
     */
    public function enqueue(array $device, string $type, array $args, string $source, ?string $ref = null, ?string $pin = null): int
    {
        if (!isset(self::CATALOG[$type])) {
            throw new \InvalidArgumentException('أمر غير معروف: ' . $type);
        }
        if (($device['state'] ?? '') !== 'active') {
            throw new \InvalidArgumentException('الجهاز غير مربوط بعد.');
        }
        $clean = self::validate($type, $args);
        if (self::isDanger($type)) {
            $pins = $this->app->pins();
            if (!$pins->isSet(Pins::OWNER)) {
                throw new \InvalidArgumentException('حدّد رمز المالك أولاً من الإعدادات في لوحة التحكم.');
            }
            $key = 'pin:' . $source . ':' . ($ref ?? '-');
            if ($this->app->rateLimit()->blocked($key, 5, 900)) {
                throw new \InvalidArgumentException('محاولات كثيرة برمز خاطئ. انتظر 15 دقيقة.');
            }
            if ($pin === null || !$pins->verify(Pins::OWNER, $pin)) {
                $this->app->rateLimit()->hit($key, 5, 900);
                $this->app->audit()->log($source, 'command.pin_failed', (int) $device['id'], ['type' => $type]);
                throw new \InvalidArgumentException('رمز المالك غير صحيح.');
            }
            $this->app->rateLimit()->clear($key);
            $clean['pin'] = ascii_digits(trim($pin));
        }
        $now = $this->app->clock->now();
        $id = $this->app->db->insert('commands', [
            'device_id' => (int) $device['id'],
            'type' => $type,
            'args_enc' => $this->app->crypto->encrypt(json_out((object) $clean)),
            'status' => 'pending',
            'source' => $source,
            'source_ref' => $ref,
            'created_at' => $now,
            'expires_at' => $now + self::CATALOG[$type][1],
        ]);
        unset($clean['pin']);
        $this->app->audit()->log($source . ($ref ? ':' . $ref : ''), 'command.' . $type, (int) $device['id'], $clean);
        $this->app->defer(fn () => $this->app->fcm()->push($device));
        return $id;
    }

    /**
     * Commands to hand to the phone now; marks them sent.
     * @return list<array<string, mixed>>
     */
    public function deliver(array $device): array
    {
        $now = $this->app->clock->now();
        $id = (int) $device['id'];
        $this->app->db->exec(
            "UPDATE commands SET status = 'expired' WHERE device_id = :d AND status IN ('pending','sent') AND expires_at <= :now",
            ['d' => $id, 'now' => $now]
        );
        $rows = $this->app->db->all(
            "SELECT * FROM commands WHERE device_id = :d AND status IN ('pending','sent') AND (sent_at IS NULL OR sent_at <= :cut) ORDER BY id LIMIT 20",
            ['d' => $id, 'cut' => $now - self::RESEND_AFTER]
        );
        $out = [];
        foreach ($rows as $row) {
            $this->app->db->exec(
                "UPDATE commands SET status = 'sent', sent_at = :now, sent_count = sent_count + 1 WHERE id = :id AND status IN ('pending','sent')",
                ['now' => $now, 'id' => (int) $row['id']]
            );
            $out[] = [
                'id' => (int) $row['id'],
                'type' => $row['type'],
                'args' => (object) $this->args($row),
                'created' => (int) $row['created_at'],
                'expires' => (int) $row['expires_at'],
            ];
        }
        return $out;
    }

    public function hasPending(int $deviceId): bool
    {
        return (bool) $this->app->db->value(
            "SELECT 1 FROM commands WHERE device_id = :d AND status IN ('pending','sent') AND expires_at > :now AND (sent_at IS NULL OR sent_at <= :cut) LIMIT 1",
            ['d' => $deviceId, 'now' => $this->app->clock->now(), 'cut' => $this->app->clock->now() - self::RESEND_AFTER]
        );
    }

    /**
     * Applies the phone's confirmations.
     * @param list<mixed> $acks
     * @return list<array<string, mixed>> commands that just finished (done or failed)
     */
    public function applyAcks(array $device, array $acks, int $now): array
    {
        $finished = [];
        foreach ($acks as $ack) {
            if (!is_array($ack) || !isset($ack['id']) || !is_numeric($ack['id'])) {
                continue;
            }
            $status = $ack['status'] ?? '';
            if (!in_array($status, ['received', 'done', 'failed'], true)) {
                continue;
            }
            $row = $this->app->db->one('SELECT * FROM commands WHERE id = ? AND device_id = ?', [(int) $ack['id'], (int) $device['id']]);
            if ($row === null || in_array($row['status'], ['done', 'failed', 'cancelled'], true)) {
                continue;
            }
            if ($status === 'received') {
                if (in_array($row['status'], ['pending', 'sent'], true)) {
                    $this->app->db->update('commands', ['status' => 'received', 'acked_at' => $now], 'id = :id', ['id' => (int) $row['id']]);
                }
                continue;
            }
            $result = is_array($ack['result'] ?? null) ? $ack['result'] : [];
            $json = json_out((object) $result);
            if (strlen($json) > 16384) {
                $json = json_out(['truncated' => true]);
                $result = ['truncated' => true];
            }
            $this->app->db->update('commands', ['status' => $status, 'acked_at' => $now, 'result_json' => $json], 'id = :id', ['id' => (int) $row['id']]);
            $row['status'] = $status;
            $row['result'] = $result;
            $finished[] = $row;
        }
        return $finished;
    }

    /** Tells the owner how finished commands went (only where it adds something). */
    public function notifyResults(array $device, array $finished): void
    {
        $n = $this->app->notifier();
        $f = $this->app->format();
        foreach ($finished as $c) {
            $chat = $c['source'] === 'telegram' && is_numeric($c['source_ref']) ? (int) $c['source_ref'] : null;
            $label = self::label((string) $c['type']);
            $r = $c['result'] ?? [];
            if ($c['status'] === 'failed') {
                $msg = '❌ تعذّر تنفيذ «' . $label . '»: ' . $f->commandError($r);
                if ($chat !== null) {
                    $n->text($device, $msg, $chat);
                } elseif (self::isDanger((string) $c['type'])) {
                    $n->alert($device, $msg);
                }
                continue;
            }
            if ($chat === null) {
                continue;
            }
            switch ($c['type']) {
                case 'locate':
                    if (isset($r['lat'], $r['lng']) && is_numeric($r['lat']) && is_numeric($r['lng'])) {
                        $n->location($device, (float) $r['lat'], (float) $r['lng'], $f->locationCaption($r), $chat);
                    } else {
                        $n->text($device, '📍 لم يحصل الجهاز على موقع جديد. ' . $f->commandError($r), $chat);
                    }
                    break;
                case 'info':
                    $n->text($device, $f->info($r), $chat);
                    break;
                case 'photo':
                    break;
                default:
                    $n->text($device, '✅ تم: ' . $label . '.', $chat);
            }
        }
    }

    public function cancelPending(int $deviceId): int
    {
        return $this->app->db->exec("UPDATE commands SET status = 'cancelled' WHERE device_id = ? AND status IN ('pending','sent')", [$deviceId]);
    }

    public function expire(): int
    {
        return $this->app->db->exec(
            "UPDATE commands SET status = 'expired' WHERE status IN ('pending','sent','received') AND expires_at <= ?",
            [$this->app->clock->now()]
        );
    }

    /** @return list<array<string, mixed>> */
    public function history(int $deviceId, int $limit = 30): array
    {
        $rows = $this->app->db->all('SELECT * FROM commands WHERE device_id = ? ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)), [$deviceId]);
        foreach ($rows as &$row) {
            $args = $this->args($row);
            unset($args['pin'], $args['new']);
            $row['args'] = $args;
            $row['result'] = json_in($row['result_json']) ?? [];
        }
        return $rows;
    }

    /** @return array<string, mixed> */
    private function args(array $row): array
    {
        if (empty($row['args_enc'])) {
            return [];
        }
        try {
            return json_in($this->app->crypto->decrypt((string) $row['args_enc'])) ?? [];
        } catch (\Throwable) {
            return [];
        }
    }
}
