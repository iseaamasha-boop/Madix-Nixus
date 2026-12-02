<?php
declare(strict_types=1);

const GUARD_VERSION = '1.0.0';

if (!defined('GUARD_ROOT')) {
    define('GUARD_ROOT', dirname(__DIR__));
}

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'Guard\\', 6) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 6)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require __DIR__ . '/helpers.php';
