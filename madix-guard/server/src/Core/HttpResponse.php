<?php
declare(strict_types=1);

namespace Guard\Core;

final class HttpResponse
{
    public function __construct(public int $status, public string $body, public string $error = '')
    {
    }

    public function ok(): bool
    {
        return $this->error === '' && $this->status >= 200 && $this->status < 300;
    }

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        return json_in($this->body);
    }
}
