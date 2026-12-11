<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Mailbox;

/**
 * Value object exposed by MailboxReaderContract::fetchRecent().
 *
 * Replaces the bare `\stdClass` shape that imap_fetch_overview()
 * returns, so consumer services (MailCodeService,
 * PasswordResetMailService) can typehint a header without leaking
 * any ext-imap shape into their public API.
 *
 * MIME-encoded subjects are decoded by the implementation BEFORE the
 * header lands here — `subject` is always already-decoded UTF-8. The
 * native ext-imap implementation uses `imap_utf8()`; future userland
 * implementations are expected to call `mb_decode_mimeheader()` or
 * equivalent. Either way the contract surface is the same: callers
 * never need to know the wire encoding.
 *
 * Audit safety reminder: subject and from values come from untrusted
 * inbound mail and may carry sensitive identifiers. Never log or
 * audit them directly — the existing services apply `shorten()` /
 * structured-key logging, and that pattern continues unchanged.
 */
final class MailboxMessageHeader
{
    public function __construct(
        public readonly int $msgNum,
        public readonly string $subject,
        public readonly string $from,
        /**
         * Arrival time as a Unix timestamp, or null when the server did not
         * report one.
         *
         * The password-reset flow needs it to tell this request's email from
         * the one the same operator triggered last week — without it, a scan
         * of the last five messages will happily hand back a stale reset link
         * and look completely normal doing it. Nullable and last so the code
         * flow, which does not care when a message arrived, is untouched.
         */
        public readonly ?int $udate = null,
    ) {}
}
