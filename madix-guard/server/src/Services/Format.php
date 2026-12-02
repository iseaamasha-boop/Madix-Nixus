<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Arabic text formatting for the panel and Telegram. */
final class Format
{
    private const NETWORKS = ['wifi' => 'واي فاي', 'mobile' => 'بيانات الجوال', 'none' => 'بلا اتصال', 'other' => 'اتصال آخر'];

    public function __construct(private App $app)
    {
    }

    public function ago(?int $ts): string
    {
        if (!$ts) {
            return 'أبداً';
        }
        $d = $this->app->clock->now() - $ts;
        if ($d < 45) {
            return 'الآن';
        }
        if ($d < 3600) {
            return 'منذ ' . self::count((int) round($d / 60), 'دقيقة', 'دقيقتين', 'دقائق');
        }
        if ($d < 86400) {
            return 'منذ ' . self::count((int) round($d / 3600), 'ساعة', 'ساعتين', 'ساعات');
        }
        return 'منذ ' . self::count((int) round($d / 86400), 'يوم', 'يومين', 'أيام', 'يوماً');
    }

    /** A length of time: "3 ساعات"، "دقيقتين"، "5 أيام". */
    public function duration(int $seconds): string
    {
        if ($seconds < 90) {
            return 'دقيقة';
        }
        if ($seconds < 5400) {
            return self::count((int) round($seconds / 60), 'دقيقة', 'دقيقتين', 'دقائق');
        }
        if ($seconds < 129600) {
            return self::count((int) round($seconds / 3600), 'ساعة', 'ساعتين', 'ساعات');
        }
        return self::count((int) round($seconds / 86400), 'يوم', 'يومين', 'أيام', 'يوماً');
    }

    /** Arabic counted noun: 1 دقيقة، 2 دقيقتين، 3-10 دقائق، 11+ دقيقة. */
    public static function count(int $n, string $one, string $two, string $few, ?string $many = null): string
    {
        return match (true) {
            $n <= 1 => $one,
            $n === 2 => $two,
            $n <= 10 => $n . ' ' . $few,
            default => $n . ' ' . ($many ?? $one),
        };
    }

    public function time(?int $ts, string $format = 'Y-m-d H:i'): string
    {
        if (!$ts) {
            return '—';
        }
        return (new \DateTimeImmutable('@' . $ts))->setTimezone($this->app->tz())->format($format);
    }

    public function timeMs(?int $ms, string $format = 'Y-m-d H:i:s'): string
    {
        return $ms ? $this->time(intdiv($ms, 1000), $format) : '—';
    }

    public static function mapLink(float $lat, float $lng): string
    {
        return sprintf('https://maps.google.com/?q=%.6F,%.6F', $lat, $lng);
    }

    public static function accuracy(mixed $acc): string
    {
        return is_numeric($acc) ? '±' . (int) round((float) $acc) . ' م' : '';
    }

    public static function battery(mixed $level, mixed $charging = null): string
    {
        if (!is_numeric($level)) {
            return '—';
        }
        return ($charging ? '⚡' : '🔋') . ' ' . (int) $level . '%';
    }

    public static function network(?string $net): string
    {
        return self::NETWORKS[$net ?? ''] ?? '—';
    }

    /** @param array<string, mixed> $r result of a locate command */
    public function locationCaption(array $r): string
    {
        $parts = ['📍 الموقع الآن'];
        if (isset($r['acc'])) {
            $parts[] = self::accuracy($r['acc']);
        }
        if (isset($r['prov'])) {
            $parts[] = strtoupper((string) $r['prov']);
        }
        if (isset($r['t']) && is_numeric($r['t'])) {
            $parts[] = $this->time(intdiv((int) $r['t'], 1000), 'H:i');
        }
        return implode(' · ', $parts);
    }

    /** @param array<string, mixed> $r */
    public function commandError(array $r): string
    {
        $codes = [
            'not_device_owner' => 'التطبيق لا يملك صلاحية مالك الجهاز.',
            'wrong_pin' => 'رمز المالك غير مطابق على الجوال.',
            'no_fix' => 'لم يتوفر موقع (GPS ضعيف أو الموقع مطفأ).',
            'camera_failed' => 'تعذّر فتح الكاميرا.',
            'no_secure_lock' => 'لا يوجد رمز قفل على الجوال.',
            'reset_token_inactive' => 'خاصية تغيير الرمز عن بُعد غير مفعّلة بعد (افتح قفل الجوال مرة واحدة بعد التثبيت).',
            'unsupported' => 'غير مدعوم على هذا الجهاز.',
            'expired' => 'انتهت مهلة الأمر.',
        ];
        $code = (string) ($r['error'] ?? '');
        $msg = trim((string) ($r['message'] ?? ''));
        return $codes[$code] ?? ($msg !== '' ? $msg : ($code !== '' ? $code : 'سبب غير معروف.'));
    }

    /** @param array<string, mixed> $r result of an info command */
    public function info(array $r): string
    {
        $lines = ['📡 <b>معلومات الجهاز</b>'];
        $net = is_array($r['network'] ?? null) ? $r['network'] : [];
        if ($net) {
            $lines[] = 'الاتصال: ' . e(self::network($net['type'] ?? null)) . (!empty($net['ssid']) ? ' — ' . e($net['ssid']) : '') . (!empty($net['ip']) ? ' — IP ' . e($net['ip']) : '');
        }
        foreach (array_slice((array) ($r['sims'] ?? []), 0, 2) as $sim) {
            if (is_array($sim)) {
                $lines[] = 'شريحة: ' . e(trim(($sim['carrier'] ?? '?') . ' ' . ($sim['number'] ?? ''))) . ' (' . e(($sim['mcc'] ?? '?') . '-' . ($sim['mnc'] ?? '?')) . ')';
            }
        }
        $cells = array_slice(array_filter((array) ($r['cells'] ?? []), 'is_array'), 0, 4);
        if ($cells) {
            $lines[] = 'الأبراج القريبة:';
            foreach ($cells as $c) {
                $lines[] = '• ' . e(strtoupper((string) ($c['type'] ?? '?'))) . ' ' . e(($c['mcc'] ?? '?') . '-' . ($c['mnc'] ?? '?'))
                    . ' LAC/TAC ' . e((string) ($c['lac'] ?? '?')) . ' CID ' . e((string) ($c['cid'] ?? '?'))
                    . (isset($c['dbm']) ? ' (' . (int) $c['dbm'] . ' dBm)' : '');
            }
        }
        $wifi = array_slice(array_filter((array) ($r['wifi'] ?? []), 'is_array'), 0, 6);
        if ($wifi) {
            $lines[] = 'شبكات واي فاي قريبة:';
            foreach ($wifi as $w) {
                $lines[] = '• ' . e((string) ($w['ssid'] ?? '(مخفية)')) . ' ' . e((string) ($w['bssid'] ?? '')) . (isset($w['level']) ? ' (' . (int) $w['level'] . ' dBm)' : '');
            }
        }
        if (count($lines) === 1) {
            $lines[] = 'لا توجد معلومات.';
        }
        return implode("\n", $lines);
    }
}
