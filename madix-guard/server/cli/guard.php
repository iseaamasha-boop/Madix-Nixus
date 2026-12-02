<?php
declare(strict_types=1);

/*
 * MADIX Guard command line.
 *   php cli/guard.php migrate                       create or update the database tables
 *   php cli/guard.php user:create NAME [PASSWORD]   create a panel account (prints a password when none is given)
 *   php cli/guard.php user:password NAME [PASSWORD] set a new password
 *   php cli/guard.php user:2fa-off NAME             turn off the two-step login of an account
 *   php cli/guard.php cron                          periodic work (run every minute)
 *   php cli/guard.php telegram:webhook              set the Telegram webhook and commands menu again
 *   php cli/guard.php check                         configuration and database check
 *   php cli/guard.php key                           print a new application key
 */

use Guard\App;
use Guard\Core\Crypto;

define('GUARD_ROOT', dirname(__DIR__));
require GUARD_ROOT . '/src/bootstrap.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$cmd = $argv[1] ?? 'help';
if ($cmd === 'key') {
    echo Crypto::newKey(), "\n";
    exit(0);
}

$configFile = getenv('GUARD_CONFIG') ?: GUARD_ROOT . '/config/config.php';
try {
    $app = App::fromConfigFile($configFile);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Cannot load configuration: ' . $e->getMessage() . "\n");
    exit(2);
}

$out = static function (string $line): void {
    echo $line, "\n";
};
$password = static function (?string $given): array {
    if ($given !== null && $given !== '') {
        return [$given, false];
    }
    return [Crypto::randomCode(6, 'abcdefghjkmnpqrstuvwxyz') . '-' . Crypto::randomCode(6, '23456789ABCDEFGHJKMNPQRSTUVWXYZ') . '-' . Crypto::randomCode(4, '23456789'), true];
};

try {
    switch ($cmd) {
        case 'migrate':
            $app->db->runFile(GUARD_ROOT . '/database/schema.sql');
            $app->settings()->set('schema_version', 1);
            $out('Database is ready (schema 1).');
            break;

        case 'user:create':
            $name = $argv[2] ?? '';
            [$pass, $generated] = $password($argv[3] ?? null);
            $app->auth()->createUser($name, $pass);
            $out('Account created: ' . $name);
            if ($generated) {
                $out('Password: ' . $pass);
            }
            break;

        case 'user:password':
            $user = $app->auth()->findByName($argv[2] ?? '') ?? throw new \RuntimeException('No such account.');
            [$pass, $generated] = $password($argv[3] ?? null);
            $app->auth()->setPassword((int) $user['id'], $pass);
            $out('Password changed for ' . $user['username']);
            if ($generated) {
                $out('Password: ' . $pass);
            }
            break;

        case 'user:2fa-off':
            $user = $app->auth()->findByName($argv[2] ?? '') ?? throw new \RuntimeException('No such account.');
            $app->auth()->disableTotp((int) $user['id']);
            $out('Two-step login turned off for ' . $user['username']);
            break;

        case 'cron':
            $lock = fopen($app->storage('cron.lock'), 'c');
            if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
                exit(0);
            }
            $result = $app->cron()->run();
            $app->runDeferred();
            if (in_array('-v', $argv, true)) {
                $out(json_out($result, true));
            }
            break;

        case 'telegram:webhook':
            $token = $app->telegram()->token() ?? throw new \RuntimeException('No Telegram bot is connected.');
            $res = $app->bot()->setup($token);
            $out('Webhook and commands menu set for @' . $res['username']);
            break;

        case 'check':
            $app->db->value('SELECT 1');
            $out('Database: OK');
            $out('Storage: ' . (is_writable($app->storage()) ? 'writable' : 'NOT writable') . ' (' . $app->storage() . ')');
            $out('Base URL: ' . $app->config->baseUrl());
            $out('Accounts: ' . $app->auth()->count());
            $out('Devices: ' . count($app->devices()->active()) . ' active');
            $out('Telegram: ' . ($app->telegram()->configured() ? 'connected' : 'not connected'));
            $out('Firebase: ' . ($app->fcm()->configured() ? 'ready' : 'not set'));
            $last = (int) $app->settings()->get('cron_at', 0);
            $out('Cron: ' . ($last ? 'last run ' . ($app->clock->now() - $last) . ' s ago' : 'never ran'));
            break;

        default:
            $out('Commands: migrate, user:create, user:password, user:2fa-off, cron, telegram:webhook, check, key');
            exit($cmd === 'help' ? 0 : 1);
    }
} catch (\Throwable $e) {
    fwrite(STDERR, 'Error: ' . $e->getMessage() . "\n");
    exit(1);
}
