<?php
declare(strict_types=1);

/*
 * Server test runner (needs a local MariaDB/MySQL; uses the database "guard_test").
 *   php tests/run.php              all tests
 *   php tests/run.php Sync         only test classes whose name contains "Sync"
 * Connection: GUARD_TEST_SOCKET / GUARD_TEST_HOST / GUARD_TEST_PORT / GUARD_TEST_USER / GUARD_TEST_PASS.
 */

use Guard\Tests\Env;
use Guard\Tests\TestCase;

define('GUARD_ROOT', dirname(__DIR__));
require GUARD_ROOT . '/src/bootstrap.php';
require __DIR__ . '/lib/TestCase.php';
require __DIR__ . '/lib/FakeHttp.php';
require __DIR__ . '/lib/Env.php';

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $str, string $file, int $line): bool {
    throw new \ErrorException($str, 0, $no, $file, $line);
});

$filter = $argv[1] ?? '';
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require_once $file;
}

Env::prepare();
$passed = $failed = $assertions = 0;
$failures = [];
$started = microtime(true);
foreach (get_declared_classes() as $class) {
    if (!is_subclass_of($class, TestCase::class) || ($filter !== '' && !str_contains($class, $filter))) {
        continue;
    }
    foreach (get_class_methods($class) as $method) {
        if (!str_starts_with($method, 'test')) {
            continue;
        }
        /** @var TestCase $t */
        $t = new $class();
        $name = substr($class, strrpos($class, '\\') + 1) . '::' . $method;
        try {
            $t->setUp();
            $t->$method();
            $t->tearDown();
            $passed++;
            echo '.';
        } catch (\Throwable $e) {
            $failed++;
            $failures[] = $name . "\n    " . get_class($e) . ': ' . $e->getMessage() . "\n    at " . $e->getFile() . ':' . $e->getLine();
            echo 'F';
        }
        $assertions += $t->assertions;
    }
}
Env::cleanup();
echo "\n\n";
foreach ($failures as $f) {
    echo 'FAIL ', $f, "\n\n";
}
printf("%d passed, %d failed, %d assertions (%.1f s)\n", $passed, $failed, $assertions, microtime(true) - $started);
exit($failed > 0 || $passed === 0 ? 1 : 0);
