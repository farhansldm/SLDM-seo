<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class HttpException extends RuntimeException
{
    private string $errorCode;

    /** @var array<string, mixed>|null */
    private ?array $details;

    /**
     * @param array<string, mixed>|null $details
     */
    public function __construct(int $status, string $errorCode, string $message, ?array $details = null)
    {
        parent::__construct($message, $status);
        $this->errorCode = $errorCode;
        $this->details = $details;
    }

    public function status(): int
    {
        return $this->getCode();
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function details(): ?array
    {
        return $this->details;
    }
}
