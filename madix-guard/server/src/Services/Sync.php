<?php
declare(strict_types=1);

namespace Guard\Services;

use Guard\App;
use Guard\Core\ApiError;

/** POST /api/v1/sync (docs/PROTOCOL.md section 3). */
final class Sync
{
    public const MAX_LOCATIONS = 500;
    public const MAX_EVENTS = 200;
    public const MAX_ACKS = 50;
    public const MAX_WAIT = 25;
    private const MAX_STREAM = 9007199254740991;

    public function __construct(private App $app)
    {
    }

    /**
     * @param array<string, mixed> $p request body
     * @return array<string, mixed> response body
     */
    public function handle(array $device, array $p, int $wait, string $ip): array
    {
        $stream = $p['stream'] ?? null;
        if (!(is_int($stream) || (is_string($stream) && ctype_digit($stream))) || (int) $stream < 1 || (int) $stream > self::MAX_STREAM) {
            throw new ApiError(400, 'invalid_request', 'stream must be a positive integer.');
        }
        $stream = (int) $stream;
        $locations = self::list($p, 'locations', self::MAX_LOCATIONS);
        $events = self::list($p, 'events', self::MAX_EVENTS);
        $acks = self::list($p, 'acks', self::MAX_ACKS);
        $status = is_array($p['status'] ?? null) && !array_is_list($p['status']) ? $p['status'] : [];

        $id = (int) $device['id'];
        $now = $this->app->clock->now();
        $wasStale = $device['stale_alerted_at'] !== null;
        $lastSeen = (int) ($device['last_seen_at'] ?? 0);

        [$locAck, $evtAck, $newEvents, $finished] = $this->app->db->tx(function () use ($device, $id, $stream, $locations, $events, $acks, $status, $ip, $now) {
            if ((string) ($device['stream'] ?? '') !== (string) $stream) {
                $this->app->db->update('devices', ['stream' => $stream], 'id = :id', ['id' => $id]);
            }
            [$locAck, $newest] = $this->app->locations()->storeBatch($id, $stream, $locations, $now);
            [$evtAck, $newEvents] = $this->app->events()->storeBatch($id, $stream, $events, $now);
            $this->app->devices()->applyStatus($device, $status, $ip, $now, $newest);
            $finished = $this->app->commands()->applyAcks($device, $acks, $now);
            return [$locAck, $evtAck, $newEvents, $finished];
        });

        $fresh = $this->app->devices()->find($id) ?? $device;
        if ($wasStale) {
            $this->app->db->update('devices', ['stale_alerted_at' => null], 'id = :id', ['id' => $id]);
            $away = $this->app->format()->duration(max(0, $now - $lastSeen));
            $this->app->defer(fn () => $this->app->notifier()->alert($fresh, '✅ عاد الجهاز للاتصال بعد غياب ' . $away . '.'));
        }
        if ($newEvents) {
            $this->app->defer(fn () => $this->app->events()->alert($fresh, $newEvents));
        }
        if ($finished) {
            $this->app->defer(fn () => $this->app->commands()->notifyResults($fresh, $finished));
        }

        $commands = $this->app->commands()->deliver($fresh);
        $wait = max(0, min(self::MAX_WAIT, $wait));
        if (!$commands && $wait > 0) {
            // Alerts must not wait for the long poll.
            $this->app->runDeferred();
            $end = $this->app->clock->now() + $wait;
            while (!$commands && $this->app->clock->now() < $end && !connection_aborted()) {
                $this->app->clock->sleep(1);
                if ($this->app->commands()->hasPending($id)) {
                    $commands = $this->app->commands()->deliver($fresh);
                }
            }
        }

        return [
            'ok' => true,
            'server_time' => $this->app->clock->now(),
            'ack' => ['locations' => $locAck, 'events' => $evtAck],
            'commands' => $commands,
            'config' => $this->app->devices()->config($fresh),
        ];
    }

    /** @return list<mixed> */
    private static function list(array $p, string $key, int $max): array
    {
        $v = $p[$key] ?? [];
        if (!is_array($v) || !array_is_list($v)) {
            throw new ApiError(400, 'invalid_request', $key . ' must be a list.');
        }
        if (count($v) > $max) {
            throw new ApiError(413, 'too_large', sprintf('At most %d %s per request.', $max, $key));
        }
        return $v;
    }
}
