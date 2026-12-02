<?php
declare(strict_types=1);

namespace Guard;

use Guard\Core\Clock;
use Guard\Core\Config;
use Guard\Core\CurlHttp;
use Guard\Core\Crypto;
use Guard\Core\Db;
use Guard\Core\Http;
use Guard\Core\Log;
use Guard\Core\RateLimit;
use Guard\Core\View;
use Guard\Services\Audit;
use Guard\Services\Auth;
use Guard\Services\Commands;
use Guard\Services\Cron;
use Guard\Services\DeviceAuth;
use Guard\Services\Devices;
use Guard\Services\Events;
use Guard\Services\Fcm;
use Guard\Services\Format;
use Guard\Services\Locations;
use Guard\Services\Notifier;
use Guard\Services\Photos;
use Guard\Services\Pins;
use Guard\Services\Settings;
use Guard\Services\Sync;
use Guard\Services\Telegram;
use Guard\Services\TelegramBot;

/** Service container: one per request (or per test). */
final class App
{
    public Db $db;
    public Crypto $crypto;
    public Clock $clock;
    public Http $http;

    /** @var array<class-string, object> */
    private array $services = [];
    /** @var list<callable> */
    private array $deferred = [];
    private ?Log $log = null;
    private ?View $view = null;
    private ?RateLimit $rateLimit = null;

    public function __construct(public Config $config, ?Db $db = null, ?Http $http = null, ?Clock $clock = null)
    {
        date_default_timezone_set('UTC');
        $this->db = $db ?? new Db((array) $config->get('db', []));
        $this->crypto = new Crypto(Crypto::keyFromConfig((string) $config->get('app_key', '')));
        $this->clock = $clock ?? new Clock();
        $this->http = $http ?? new CurlHttp();
    }

    public static function fromConfigFile(string $file): self
    {
        return new self(Config::load($file));
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function get(string $class): object
    {
        return $this->services[$class] ??= new $class($this);
    }

    public function settings(): Settings { return $this->get(Settings::class); }
    public function pins(): Pins { return $this->get(Pins::class); }
    public function devices(): Devices { return $this->get(Devices::class); }
    public function deviceAuth(): DeviceAuth { return $this->get(DeviceAuth::class); }
    public function commands(): Commands { return $this->get(Commands::class); }
    public function locations(): Locations { return $this->get(Locations::class); }
    public function events(): Events { return $this->get(Events::class); }
    public function photos(): Photos { return $this->get(Photos::class); }
    public function sync(): Sync { return $this->get(Sync::class); }
    public function notifier(): Notifier { return $this->get(Notifier::class); }
    public function telegram(): Telegram { return $this->get(Telegram::class); }
    public function bot(): TelegramBot { return $this->get(TelegramBot::class); }
    public function fcm(): Fcm { return $this->get(Fcm::class); }
    public function cron(): Cron { return $this->get(Cron::class); }
    public function auth(): Auth { return $this->get(Auth::class); }
    public function audit(): Audit { return $this->get(Audit::class); }
    public function format(): Format { return $this->get(Format::class); }

    public function rateLimit(): RateLimit
    {
        return $this->rateLimit ??= new RateLimit($this->db, $this->clock);
    }

    public function log(): Log
    {
        return $this->log ??= new Log($this->storage('logs/guard.log'));
    }

    public function view(): View
    {
        return $this->view ??= new View(GUARD_ROOT . '/views');
    }

    public function storage(string $sub = ''): string
    {
        return $this->config->storage() . ($sub !== '' ? '/' . ltrim($sub, '/') : '');
    }

    public function url(string $path = ''): string
    {
        return $this->config->baseUrl() . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }

    public function tz(): \DateTimeZone
    {
        $name = (string) ($this->settings()->get('timezone') ?: $this->config->get('timezone', 'Asia/Gaza'));
        try {
            return new \DateTimeZone($name);
        } catch (\Throwable) {
            return new \DateTimeZone('Asia/Gaza');
        }
    }

    /** Work that may wait until the response is on its way (Telegram, Firebase). */
    public function defer(callable $fn): void
    {
        $this->deferred[] = $fn;
    }

    public function runDeferred(): void
    {
        while ($fn = array_shift($this->deferred)) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $this->log()->error('Deferred task failed: ' . $e->getMessage(), ['at' => $e->getFile() . ':' . $e->getLine()]);
            }
        }
    }
}
