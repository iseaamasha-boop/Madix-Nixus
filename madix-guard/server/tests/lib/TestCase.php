<?php
declare(strict_types=1);

namespace Guard\Tests;

use Guard\App;

final class AssertionFailed extends \RuntimeException
{
}

abstract class TestCase
{
    protected App $app;
    protected FakeHttp $http;
    public int $assertions = 0;

    public function setUp(): void
    {
        [$this->app, $this->http] = Env::app();
    }

    public function tearDown(): void
    {
    }

    protected function assertTrue(mixed $v, string $msg = ''): void
    {
        $this->assertions++;
        if ($v !== true) {
            throw new AssertionFailed($msg ?: 'Expected true, got ' . var_export($v, true));
        }
    }

    protected function assertFalse(mixed $v, string $msg = ''): void
    {
        $this->assertions++;
        if ($v !== false) {
            throw new AssertionFailed($msg ?: 'Expected false, got ' . var_export($v, true));
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'Expected ' . self::show($expected) . ', got ' . self::show($actual));
        }
    }

    protected function assertNull(mixed $v, string $msg = ''): void
    {
        $this->assertSame(null, $v, $msg);
    }

    protected function assertNotNull(mixed $v, string $msg = ''): void
    {
        $this->assertions++;
        if ($v === null) {
            throw new AssertionFailed($msg ?: 'Expected a value, got null');
        }
    }

    protected function assertCount(int $n, array $list, string $msg = ''): void
    {
        $this->assertSame($n, count($list), $msg ?: 'Count');
    }

    protected function assertContains(string $needle, string $haystack, string $msg = ''): void
    {
        $this->assertions++;
        if (!str_contains($haystack, $needle)) {
            throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'Expected to find ' . self::show($needle) . ' in ' . self::show(mb_substr($haystack, 0, 600)));
        }
    }

    protected function assertNotContains(string $needle, string $haystack, string $msg = ''): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            throw new AssertionFailed(($msg ? $msg . ': ' : '') . 'Did not expect ' . self::show($needle) . ' in ' . self::show(mb_substr($haystack, 0, 600)));
        }
    }

    /** @param class-string<\Throwable> $class */
    protected function assertThrows(string $class, callable $fn, string $messagePart = ''): \Throwable
    {
        $this->assertions++;
        try {
            $fn();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new AssertionFailed('Expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
            }
            if ($messagePart !== '' && !str_contains($e->getMessage(), $messagePart)) {
                throw new AssertionFailed('Expected message containing ' . self::show($messagePart) . ', got ' . self::show($e->getMessage()));
            }
            return $e;
        }
        throw new AssertionFailed('Expected ' . $class . ' to be thrown');
    }

    private static function show(mixed $v): string
    {
        if (is_string($v)) {
            return '"' . $v . '"';
        }
        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: var_export($v, true);
    }
}
