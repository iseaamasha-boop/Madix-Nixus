<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;

final class Audit
{
    public function __construct(private App $app)
    {
    }

    /** @param array<string, mixed> $details */
    public function log(string $actor, string $action, ?int $deviceId = null, array $details = [], ?string $ip = null): void
    {
        $this->app->db->insert('audit_log', [
            'at' => $this->app->clock->now(),
            'actor' => mb_substr($actor, 0, 64),
            'action' => mb_substr($action, 0, 64),
            'device_id' => $deviceId,
            'details' => $details ? json_out($details) : null,
            'ip' => $ip,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit = 50): array
    {
        return $this->app->db->all('SELECT * FROM audit_log ORDER BY id DESC LIMIT ' . max(1, min(500, $limit)));
    }
}
