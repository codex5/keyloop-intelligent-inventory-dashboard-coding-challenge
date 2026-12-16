<?php

namespace App\Exceptions;

use RuntimeException;

/** A business-rule failure, rendered as RFC 9457 application/problem+json. */
class ApiProblem extends RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $title, string $detail)
    {
        parent::__construct($detail);
    }

    public static function notFound(string $detail): self
    {
        return new self(404, 'Not found', $detail);
    }

    public static function conflict(string $detail): self
    {
        return new self(409, 'Conflict', $detail);
    }

    public static function unauthorized(string $detail): self
    {
        return new self(401, 'Unauthorized', $detail);
    }

    public static function locked(string $detail): self
    {
        return new self(423, 'Account temporarily locked', $detail);
    }

    public static function idempotencyMismatch(string $detail): self
    {
        return new self(422, 'Idempotency key reused', $detail);
    }
}
