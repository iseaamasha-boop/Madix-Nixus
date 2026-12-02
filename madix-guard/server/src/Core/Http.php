<?php
declare(strict_types=1);

namespace Guard\Core;

/** Outbound HTTP (Telegram, Firebase). Tests swap in a fake. */
interface Http
{
    /**
     * @param array<string, string> $headers
     * @param string|array<string, mixed>|null $body array = form/multipart fields (CURLFile values upload files)
     */
    public function request(string $method, string $url, array $headers = [], string|array|null $body = null, int $timeout = 15): HttpResponse;
}
