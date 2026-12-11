<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Mailbox\Contracts;

use App\Modules\StarlinkHelper\Mailbox\MailboxMessageHeader;

/**
 * Read-only IMAP-style mailbox abstraction.
 *
 * The shape is deliberately narrow — the four operations
 * MailCodeService and PasswordResetMailService actually use:
 *
 *   open()        — connect + auth (per-call, ephemeral connection)
 *   numMessages() — total messages in the configured folder
 *   fetchRecent() — most-recent N message headers, decoded
 *   fetchSmartBody() — body of one message, multipart-aware
 *
 * Plus housekeeping:
 *
 *   lastError()   — last failure detail (auth / network / etc)
 *   close()       — release the connection + drain implementation
 *                   error stacks
 *
 * Auth-failure semantics: open() returns FALSE on failure and the
 * caller queries lastError(). Kept as a bool (not throw) for pass 1
 * so existing service-level error branches and Telegram retry
 * classification do not change.
 *
 * The default binding (NativeImapMailboxReader) uses PHP's native
 * ext-imap. A future second implementation will use a userland
 * library so the deployment no longer requires the extension; both
 * implementations honour this same surface.
 */
interface MailboxReaderContract
{
    /**
     * Connect to the configured server and authenticate as $username.
     * Returns true on success, false on auth/network failure.
     * Implementations MUST populate lastError() before returning false.
     */
    public function open(string $username, string $password): bool;

    /**
     * Total number of messages in the configured folder. Returns 0
     * when the connection is not open, or the folder is empty.
     */
    public function numMessages(): int;

    /**
     * Most recent $limit message headers, newest first.
     *
     * Implementations are responsible for decoding MIME-encoded
     * subject lines before returning — callers receive already-
     * decoded UTF-8 strings via MailboxMessageHeader::$subject.
     *
     * Returns an empty array when the connection is not open or the
     * folder is empty.
     *
     * @return array<int, MailboxMessageHeader>
     */
    public function fetchRecent(int $limit): array;

    /**
     * Best-effort textual body of a single message, multipart-aware.
     * Implementations transparently handle base64 / quoted-printable
     * decoding so callers receive a UTF-8 string.
     *
     * Returns an empty string when the connection is not open or the
     * body cannot be retrieved.
     */
    public function fetchSmartBody(int $msgNum): string;

    /**
     * The complete raw message — headers and body, undecoded, MIME
     * boundaries intact — for callers that need to walk the MIME tree
     * themselves.
     *
     * fetchSmartBody() guesses at a body by position and cannot see a
     * part nested inside another multipart. That guess is adequate for a
     * six-digit code and it is not adequate for a URL: for a message
     * shaped `multipart/related[ multipart/alternative[…], image/png ]`
     * it returns the logo. The password-reset flow reads the message
     * whole instead and picks a part by content type.
     *
     * Implementations MUST NOT alter message flags — no \Seen, no
     * \Deleted. A body that fails to parse has to still be there on the
     * next scan, or one bad parse turns a recoverable message into a
     * timeout that repeats forever.
     *
     * Returns an empty string when the connection is not open or the
     * message cannot be retrieved.
     */
    public function fetchRawMessage(int $msgNum): string;

    /**
     * Last error message recorded by open() / fetchRecent() /
     * fetchSmartBody(). Empty string when no error has been recorded.
     */
    public function lastError(): string;

    /**
     * Close the connection and reset internal state. Safe to call
     * multiple times. Implementations MUST drain any process-global
     * error/alert state so the next request on a long-lived PHP-FPM
     * worker starts clean.
     */
    public function close(): void;
}
