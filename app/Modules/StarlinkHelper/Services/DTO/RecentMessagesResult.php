<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\DTO;

/**
 * Outcome of one recent-messages read.
 *
 * The status vocabulary is deliberately the same four words {@see CodeResult}
 * uses, minus the two that are about finding a code. Both flows open the same
 * mailbox with the same credential and fail in the same ways, and an operator
 * who has learned what «فشل الدخول» means from one bot reply should not have
 * to learn a second vocabulary for the other.
 *
 * Carries no `msgNum`, no raw body and no internal detail beyond
 * `internalError`, which exists for the log and is never rendered.
 */
final class RecentMessagesResult
{
    public const STATUS_OK = 'ok';            // read, and there is something to show

    public const STATUS_EMPTY = 'empty';         // mailbox has 0 messages

    public const STATUS_AUTH_ERROR = 'auth_error';    // open() failed (account/password)

    public const STATUS_SERVICE_ERROR = 'service_error'; // transport/timeout/unknown failure

    /**
     * @param  list<MailboxMessageSummary>  $messages  newest first
     */
    public function __construct(
        public readonly string $status,
        public readonly array $messages = [],
        public readonly ?string $internalError = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_OK;
    }
}
