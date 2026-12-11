<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Exceptions;

use InvalidArgumentException;

/**
 * A provider write that was refused before anything reached the row.
 *
 * The message is always a stable machine code — the one the API contract, the
 * audit trail and a later message catalogue all key on — and never a sentence
 * or a database error. `ProviderDetailsWriter` throws it with nothing written:
 * no neighbouring field, no status, no identifier.
 *
 * An `InvalidArgumentException` so that every caller already catching the
 * writer's refusals keeps catching these; the extra context is for the
 * callers that need to say WHICH value collided and where.
 */
final class ProviderWriteRefused extends InvalidArgumentException
{
    /** A serial, KIT, UT or ACC the write carries belongs to another account. */
    public const IDENTIFIER_CONFLICT = 'account_identifier_conflict';

    /** An activation job holds the account and writes these columns back itself. */
    public const ACTIVATION_IN_PROGRESS = 'activation_in_progress';

    private function __construct(
        string $code,
        /** The column that collided, when known. */
        public readonly ?string $column = null,
        /**
         * The account that already holds the value, when the pre-check found
         * it. Null after a race the database index caught, where there is
         * nothing to name. Callers decide whether the actor may be told —
         * this carries an id, never a number or a hierarchy.
         */
        public readonly ?int $conflictingAccountId = null,
    ) {
        parent::__construct($code);
    }

    public static function identifierConflict(?string $column, ?int $conflictingAccountId): self
    {
        return new self(self::IDENTIFIER_CONFLICT, $column, $conflictingAccountId);
    }

    public static function activationInProgress(): self
    {
        return new self(self::ACTIVATION_IN_PROGRESS);
    }

    /** A `ServiceStatusTransitionService` refusal, carried under its own code. */
    public static function statusRefused(string $code): self
    {
        return new self($code, 'service_status');
    }

    public function code(): string
    {
        return $this->getMessage();
    }
}
