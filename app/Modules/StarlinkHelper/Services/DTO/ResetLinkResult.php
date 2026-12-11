<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\DTO;

/**
 * Outcome of a single password-reset-email scan. Mirrors CodeResult's
 * shape so controllers can map both to a uniform JSON envelope.
 *
 * ## Why there is a `reason` next to the `status`
 *
 * `status` is the four-way answer the extension branches on, and it stays
 * exactly as it was. `reason` is the one for whoever has to work out why the
 * button did nothing.
 *
 * Every distinct failure in this flow used to arrive as `not_found`: the email
 * had not been sent, the email was unreadable, the link was on a host we do
 * not allow, the link had moved to a different path. One answer for four
 * causes is why the defect survived in production for months — the only
 * signal anybody had was "it timed out", which is also what a working system
 * says while it waits.
 */
final class ResetLinkResult
{
    public const STATUS_FOUND         = 'found';
    public const STATUS_NOT_FOUND     = 'not_found';   // mailbox scanned, no reset email yet
    public const STATUS_EMPTY         = 'empty';        // mailbox has 0 messages
    public const STATUS_AUTH_ERROR    = 'auth_error';
    public const STATUS_SERVICE_ERROR = 'service_error';

    /*
     * Machine reasons. Safe to log and safe to return: none of them carries a
     * token, an address or a line of anybody's mail. All are <= 32 characters,
     * the width of `code_request_logs.status`.
     */
    public const REASON_FOUND            = 'reset_link_found';
    public const REASON_EMAIL_NOT_FOUND  = 'reset_email_not_found';
    public const REASON_BODY_UNREADABLE  = 'reset_email_body_unreadable';
    public const REASON_LINK_NOT_FOUND   = 'reset_link_not_found';
    public const REASON_LINK_INVALID     = 'reset_link_invalid';
    public const REASON_HOST_NOT_ALLOWED = 'reset_link_host_not_allowed';
    public const REASON_PATH_NOT_ALLOWED = 'reset_link_path_not_allowed';
    public const REASON_TIMEOUT          = 'reset_request_timeout';

    /**
     * @param  array<int, array{from:string, subject:string}>  $scanned
     * @param  list<string>  $candidates  redacted host + first two path
     *                                    segments of links that were refused
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $link = null,
        public readonly array $scanned = [],
        public readonly ?string $internalError = null,
        public readonly ?string $reason = null,
        public readonly array $candidates = [],
        /**
         * Which trusted link shape was accepted — a `ResetLinkRoute` name.
         * Fixed vocabulary, so it is safe in a log and in a response: it says
         * `notification_wrapper`, never where the wrapper points.
         */
        public readonly ?string $route = null,
    ) {}

    public function isSuccess(): bool
    {
        return $this->status === self::STATUS_FOUND && $this->link !== null;
    }

    /**
     * @return array{status:string, link:?string, scanned_count:int, reason:?string, route:?string}
     */
    public function toPublicArray(): array
    {
        return [
            'status'        => $this->status,
            'link'          => $this->link,
            'scanned_count' => count($this->scanned),
            'route'         => $this->route,
            // Carried to the caller on purpose. It is what turns "تعذّر" in a
            // toast into a diagnosis in the network tab, and it is safe: the
            // reasons are a fixed vocabulary, not free text.
            'reason'        => $this->reason,
        ];
    }
}
