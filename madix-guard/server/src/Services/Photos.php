<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\ApiError;

final class Photos
{
    public const MAX_BYTES = 4 * 1024 * 1024;
    public const REASONS = ['command' => '📸 الصورة التي طلبتها', 'intruder' => '📸 صورة من حاول فتح قفل الجوال', 'unlock' => '📸 صورة من فتح قفل الجوال أثناء وضع السرقة'];

    public function __construct(private App $app)
    {
    }

    /** @param array<string, mixed> $meta cmd, cam, t, reason (query of the upload) */
    public function store(array $device, string $bytes, array $meta, int $now): int
    {
        $size = strlen($bytes);
        if ($size < 100 || $size > self::MAX_BYTES) {
            throw new ApiError(413, 'invalid_photo', 'Photo size must be between 100 bytes and 4 MB.');
        }
        if (substr($bytes, 0, 3) !== "\xFF\xD8\xFF") {
            throw new ApiError(415, 'invalid_photo', 'Only JPEG photos are accepted.');
        }
        $cam = in_array($meta['cam'] ?? '', ['front', 'back'], true) ? $meta['cam'] : 'front';
        $reason = isset(self::REASONS[$meta['reason'] ?? '']) ? $meta['reason'] : 'command';
        $t = isset($meta['t']) && is_numeric($meta['t']) ? (int) $meta['t'] : $now * 1000;
        $cmd = isset($meta['cmd']) && is_numeric($meta['cmd']) && (int) $meta['cmd'] > 0 ? (int) $meta['cmd'] : null;
        if ($cmd !== null && !$this->app->db->value('SELECT 1 FROM commands WHERE id = ? AND device_id = ?', [$cmd, (int) $device['id']])) {
            $cmd = null;
        }
        $rel = sprintf('photos/%d/%s/%s.jpg', (int) $device['id'], gmdate('Y-m', intdiv($t, 1000) ?: $now), bin2hex(random_bytes(12)));
        $abs = $this->app->storage($rel);
        if (!is_dir(dirname($abs)) && !@mkdir(dirname($abs), 0750, true) && !is_dir(dirname($abs))) {
            throw new ApiError(500, 'storage', 'Cannot store the photo.');
        }
        if (file_put_contents($abs, $bytes, LOCK_EX) !== $size) {
            throw new ApiError(500, 'storage', 'Cannot store the photo.');
        }
        @chmod($abs, 0640);
        $id = $this->app->db->insert('photos', [
            'device_id' => (int) $device['id'],
            'command_id' => $cmd,
            'camera' => $cam,
            'reason' => $reason,
            'path' => $rel,
            'size' => $size,
            'sha256' => hash('sha256', $bytes),
            't' => $t,
            'received_at' => $now,
        ]);
        $caption = self::REASONS[$reason] . ' (' . ($cam === 'front' ? 'الكاميرا الأمامية' : 'الكاميرا الخلفية') . ') · ' . $this->app->format()->timeMs($t, 'Y-m-d H:i');
        $chat = null;
        if ($cmd !== null) {
            $src = $this->app->db->one('SELECT source, source_ref FROM commands WHERE id = ?', [$cmd]);
            if ($src && $src['source'] === 'telegram' && is_numeric($src['source_ref'])) {
                $chat = (int) $src['source_ref'];
            } elseif ($src && $src['source'] === 'panel') {
                return $id;
            }
        }
        $this->app->defer(fn () => $this->app->notifier()->photo($device, $abs, $caption, $chat));
        return $id;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->app->db->one('SELECT * FROM photos WHERE id = ?', [$id]);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $deviceId, int $limit = 24): array
    {
        return $this->app->db->all('SELECT * FROM photos WHERE device_id = ? ORDER BY t DESC, id DESC LIMIT ' . max(1, min(200, $limit)), [$deviceId]);
    }

    public function file(array $row): string
    {
        return $this->app->storage((string) $row['path']);
    }

    public function cleanup(int $before): int
    {
        $rows = $this->app->db->all('SELECT id, path FROM photos WHERE received_at < ?', [$before]);
        foreach ($rows as $r) {
            @unlink($this->app->storage((string) $r['path']));
            $this->app->db->exec('DELETE FROM photos WHERE id = ?', [(int) $r['id']]);
        }
        return count($rows);
    }
}
