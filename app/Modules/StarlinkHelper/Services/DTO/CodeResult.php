<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\DTO;

/**
 * Outcome of a single code-retrieval attempt. Immutable, safe to return to
 * controllers, and never carries raw email content or credentials.
 */
final class CodeResult
{
    public const STATUS_FOUND          = 'found';
    public const STATUS_NOT_FOUND      = 'not_found';   // mailbox accessed, scanned, no code
    public const STATUS_EMPTY          = 'empty';        // mailbox has 0 messages
    public const STATUS_AUTH_ERROR     = 'auth_error';   // imap_open failed (account/password)
    public const STATUS_SERVICE_ERROR  = 'service_error';// transport/timeout/unknown failure

    /**
     * @param  array<int, array{from:string, subject:string}>  $scanned
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $code = null,
        public readonly array $scanned = [],
        public readonly ?string $internalError = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_FOUND && $this->code !== null;
    }

    /**
     * Public-safe representation (no internal error strings, no email content).
     *
     * @return array{status:string, code:?string, scanned_count:int}
     */
    public function toPublicArray(): array
    {
        return [
            'status'        => $this->status,
            'code'          => $this->code,
            'scanned_count' => count($this->scanned),
        ];
    }
}
