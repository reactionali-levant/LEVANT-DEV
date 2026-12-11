<?php

declare(strict_types=1);

namespace App\Platform\Auth\Support;

use RuntimeException;

/**
 * A refused change to roles, permissions or scope, carrying its API code and
 * HTTP status so the controllers map it without guessing.
 *
 * The codes are the contract (`.claude/rules/api-contract.md`); the message is
 * never shown — the SPA maps the code to Arabic.
 */
final class AccessChangeRefused extends RuntimeException
{
    /** @param array<string,mixed> $context */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status = 422,
        public readonly array $context = [],
    ) {
        parent::__construct($errorCode);
    }

    public static function forbidden(): self
    {
        return new self('permission_denied', 403);
    }

    public static function versionConflict(int $current): self
    {
        return new self('role_version_conflict', 409, ['current_version' => $current]);
    }
}
