<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

/** Periodic work (cli/guard.php cron, every minute). */
final class Cron
{
    public function __construct(private App $app)
    {
    }

    /** @return array<string, mixed> */
    public function run(): array
    {
        $now = $this->app->clock->now();
        $db = $this->app->db;
        $out = [
            'expired' => $this->app->commands()->expire(),
            'nonces' => $this->app->deviceAuth()->cleanup(),
            'limits' => $this->app->rateLimit()->cleanup(),
            'codes' => $db->exec('DELETE FROM pairing_codes WHERE expires_at < ?', [$now - 86400]),
            'stale' => [],
        ];

        foreach ($this->app->devices()->active() as $d) {
            $seen = (int) ($d['last_seen_at'] ?? 0);
            if ($seen === 0 || $d['stale_alerted_at'] !== null) {
                continue;
            }
            $stolen = in_array($d['reported_mode'], ['silent', 'lost'], true);
            $limit = $stolen ? 900 : (int) $this->app->devices()->settingsFor($d)['stale_hours'] * 3600;
            if ($now - $seen <= $limit) {
                continue;
            }
            $db->update('devices', ['stale_alerted_at' => $now], 'id = :id', ['id' => (int) $d['id']]);
            $this->app->notifier()->alert($d, '⚠️ الجهاز لم يتصل بالخادم منذ ' . $this->app->format()->duration($now - $seen)
                . '. قد يكون مطفأً أو بلا إنترنت. أوامر SMS تعمل إن كانت فيه شريحة، وسيصلك تنبيه عند عودته.');
            $out['stale'][] = (int) $d['id'];
        }

        if ((int) $this->app->settings()->get('retention_at', 0) < $now - 3600) {
            $days = max(7, min(3650, (int) $this->app->settings()->get('retention_days', 90)));
            $cut = $now - $days * 86400;
            $out['retention'] = [
                'locations' => $db->exec('DELETE FROM locations WHERE t < ? LIMIT 50000', [$cut * 1000]),
                'events' => $db->exec('DELETE FROM events WHERE t < ? LIMIT 50000', [$cut * 1000]),
                'photos' => $this->app->photos()->cleanup($cut),
                'commands' => $db->exec("DELETE FROM commands WHERE created_at < ? AND status IN ('done','failed','expired','cancelled')", [$cut]),
                'audit' => $db->exec('DELETE FROM audit_log WHERE at < ?', [$now - 365 * 86400]),
            ];
            $this->app->settings()->set('retention_at', $now);
        }
        $this->app->settings()->set('cron_at', $now);
        return $out;
    }
}
