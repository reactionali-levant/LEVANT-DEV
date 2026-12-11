<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\DTO;

use App\Modules\StarlinkHelper\Mailbox\MailboxMessageHeader;

/**
 * One message, as much of it as a person needs to recognise it.
 *
 * Deliberately not a {@see MailboxMessageHeader}:
 * that is the mailbox layer's shape and carries `msgNum`, a server-side
 * handle that means nothing outside an open connection and must never reach
 * a chat. This is the presentation shape — when it arrived, what it is
 * called, and how it opens.
 *
 * `from` is absent on purpose. The requester already knows whose mailbox
 * they asked about, the sender adds nothing to "which message is this", and
 * every extra field of somebody else's mail crossing Telegram is a byte that
 * stays in a chat history on a phone this company does not administer.
 */
final class MailboxMessageSummary
{
    public function __construct(
        /**
         * Arrival time as a Unix timestamp, or null when the server did not
         * report one.
         *
         * Null is displayed rather than substituted. "Now" would be a lie
         * about a message that may be weeks old, and the epoch would read as
         * 1970 — both are worse than saying we do not know.
         */
        public readonly ?int $receivedAt,
        public readonly string $subject,
        /**
         * The opening of the message as plain text: markup stripped, entities
         * decoded, whitespace collapsed, capped. Enough to tell two messages
         * with the same subject apart, and not a copy of the mail.
         */
        public readonly string $preview,
    ) {}
}
