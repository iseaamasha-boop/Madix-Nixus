<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

final class Locations
{
    public const PROVIDERS = ['gps', 'network', 'fused', 'passive'];
    public const SOURCES = ['periodic', 'live', 'command', 'sms', 'event', 'screen', 'boot', 'shutdown', 'battery', 'motion'];

    public function __construct(private App $app)
    {
    }

    /**
     * Stores a batch once per (device, stream, seq).
     * @param list<mixed> $items
     * @return array{0: int, 1: array<string, mixed>|null} [ack seq, newest valid location]
     */
    public function storeBatch(int $deviceId, int $stream, array $items, int $now): array
    {
        $ack = (int) ($this->app->db->value('SELECT MAX(seq) FROM locations WHERE device_id = ? AND stream = ?', [$deviceId, $stream]) ?? 0);
        $newest = null;
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['seq']) || !is_numeric($item['seq']) || (int) $item['seq'] < 1) {
                continue;
            }
            $seq = (int) $item['seq'];
            $ack = max($ack, $seq);
            $row = self::clean($item);
            if ($row === null) {
                continue;
            }
            $this->app->db->insert('locations', [
                'device_id' => $deviceId,
                'stream' => $stream,
                'seq' => $seq,
                'received_at' => $now,
            ] + $row, true);
            if ($newest === null || $row['t'] > $newest['t']) {
                $newest = $row;
            }
        }
        return [$ack, $newest];
    }

    /** @return array<string, mixed>|null */
    public static function clean(array $i): ?array
    {
        foreach (['t', 'lat', 'lng'] as $k) {
            if (!isset($i[$k]) || !is_numeric($i[$k])) {
                return null;
            }
        }
        $lat = (float) $i['lat'];
        $lng = (float) $i['lng'];
        if ($lat < -90 || $lat > 90 || $lng < -180 || $lng > 180 || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }
        $num = static fn (string $k, float $min, float $max): ?float => isset($i[$k]) && is_numeric($i[$k]) && is_finite((float) $i[$k])
            ? max($min, min($max, (float) $i[$k])) : null;
        return [
            't' => (int) $i['t'],
            'lat' => $lat,
            'lng' => $lng,
            'acc' => $num('acc', 0, 1e6),
            'alt' => $num('alt', -1e4, 1e5),
            'spd' => $num('spd', 0, 1e4),
            'brg' => $num('brg', 0, 360),
            'prov' => in_array($i['prov'] ?? null, self::PROVIDERS, true) ? $i['prov'] : null,
            'src' => in_array($i['src'] ?? null, self::SOURCES, true) ? $i['src'] : null,
            'bat' => isset($i['bat']) && is_numeric($i['bat']) ? max(0, min(100, (int) $i['bat'])) : null,
        ];
    }

    /** @return array<string, mixed>|null */
    public function latest(int $deviceId): ?array
    {
        return $this->app->db->one('SELECT * FROM locations WHERE device_id = ? ORDER BY t DESC, id DESC LIMIT 1', [$deviceId]);
    }

    /** @return list<array<string, mixed>> */
    public function range(int $deviceId, int $fromMs, int $toMs, int $limit = 5000): array
    {
        $rows = $this->app->db->all(
            'SELECT t, lat, lng, acc, spd, prov, src, bat FROM locations WHERE device_id = :d AND t BETWEEN :f AND :t ORDER BY t DESC LIMIT ' . max(1, min(20000, $limit)),
            ['d' => $deviceId, 'f' => $fromMs, 't' => $toMs]
        );
        return array_reverse($rows);
    }

    public function count(int $deviceId): int
    {
        return (int) $this->app->db->value('SELECT COUNT(*) FROM locations WHERE device_id = ?', [$deviceId]);
    }
}
