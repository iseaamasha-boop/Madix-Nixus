<?php
declare(strict_types=1);

namespace Guard\Core;

/** An error answered to the device as {"ok": false, "error": code, "message": ...}. */
final class ApiError extends \RuntimeException
{
    /** @param array<string, mixed> $extra */
    public function __construct(public int $status, public string $errorCode, string $message = '', public array $extra = [])
    {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    public function toResponse(): Response
    {
        return Response::json(['ok' => false, 'error' => $this->errorCode, 'message' => $this->getMessage()] + $this->extra, $this->status);
    }
}
