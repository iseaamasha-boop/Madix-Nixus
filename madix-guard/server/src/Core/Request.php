<?php
declare(strict_types=1);

namespace Guard\Core;

final class Request
{
    /** @var array<string, string> */
    public array $params = [];

    /**
     * @param array<string, string> $headers lower-case names
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query = '',
        public array $headers = [],
        public string $body = '',
        public array $get = [],
        public array $post = [],
        public string $ip = '127.0.0.1',
        public bool $https = false,
    ) {
        $this->method = strtoupper($method);
        $this->path = '/' . trim($path, '/');
    }

    public static function fromGlobals(bool $trustForwarded = false): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (!is_string($v)) {
                continue;
            }
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            } elseif ($k === 'CONTENT_TYPE' || $k === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $k))] = $v;
            }
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = (string) (parse_url($uri, PHP_URL_PATH) ?? '/');
        $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = substr($path, strlen($base)) ?: '/';
        }
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') || (int) ($_SERVER['SERVER_PORT'] ?? 0) === 443;
        if ($trustForwarded) {
            $fwd = trim(explode(',', $headers['x-forwarded-for'] ?? '')[0]);
            if (filter_var($fwd, FILTER_VALIDATE_IP)) {
                $ip = $fwd;
            }
            if (strtolower($headers['x-forwarded-proto'] ?? '') === 'https') {
                $https = true;
            }
        }
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            (string) ($_SERVER['QUERY_STRING'] ?? ''),
            $headers,
            (string) file_get_contents('php://input'),
            $_GET,
            $_POST,
            $ip,
            $https,
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->get[$key] ?? $default;
    }

    public function str(string $key, string $default = ''): string
    {
        $v = $this->input($key, $default);
        return is_string($v) ? trim($v) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = $this->input($key);
        return is_numeric($v) ? (int) $v : $default;
    }

    public function param(string $key): string
    {
        return $this->params[$key] ?? '';
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $data = json_in($this->body);
        if ($data === null || array_is_list($data) && $data !== []) {
            throw new ApiError(400, 'invalid_request', 'The body must be a JSON object.');
        }
        return $data;
    }

    public function wantsJson(): bool
    {
        return str_contains($this->header('accept'), 'application/json') || $this->header('x-requested-with') === 'fetch';
    }
}
