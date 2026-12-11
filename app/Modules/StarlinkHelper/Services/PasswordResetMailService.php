<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Mailbox\MimeMessage;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sibling of {@see MailCodeService}, but tuned for password-reset emails.
 *
 * Connects to the shared IMAP server as the requested mailbox, scans the most
 * recent N messages newest-first, and returns the first one that is recent
 * enough, looks like a Starlink password-reset email, and carries a URL on an
 * allow-listed host and path.
 *
 * The platform never POSTs the forgot-password form itself — captcha tokens
 * are bound to the browser session that solved them, so the employee submits
 * the form on starlink.com and this service just harvests the resulting email.
 *
 * ## Why this no longer shares the code flow's body reader
 *
 * It used to call `fetchSmartBody()`, which takes the LAST top-level MIME part
 * and calls it the body. A branded email is
 * `multipart/related[ multipart/alternative[ text/plain, text/html ], image ]`,
 * so that rule returned the inline logo — and, because ext-imap sets \Seen as
 * a side effect of reading, it marked the message read on the way past. The
 * mailbox showed a reset email our system had opened, while the operator was
 * told no reset email had arrived.
 *
 * The code flow was unaffected by the same defect for a reason worth keeping
 * in mind: a six-digit code is short and made of digits, so it survives a
 * mangled body and even survives undecoded quoted-printable. A seventy-
 * character URL survives neither. Same plumbing, different blast radius —
 * which is why the two paths were separated rather than made identical.
 *
 * So the message is read whole through `fetchRawMessage()` (which peeks, and
 * leaves flags alone) and walked by {@see MimeMessage}.
 *
 * ## Nothing is ever marked consumed
 *
 * A message that fails to parse is offered again on the next scan. The
 * alternative — remember what we have looked at — converts one bad parse into
 * a permanent, self-repeating timeout, and the message would be sitting in the
 * mailbox looking read the whole time.
 *
 * Mailbox access goes through MailboxReaderContract — the actual IMAP
 * implementation is bound in StarlinkHelper\ModuleServiceProvider.
 */
class PasswordResetMailService
{
    public function __construct(
        private readonly array $imapConfig,
        private readonly array $resetConfig,
        private readonly ResetLinkExtractor $extractor,
        private readonly Container $container,
    ) {}

    /**
     * @param  int|null  $notBefore  Unix timestamp; messages that arrived
     *                               earlier are ignored. Null disables the
     *                               check. A message with no reported date is
     *                               refused while a window is in force —
     *                               it cannot be shown to belong to this
     *                               request, and returning a previous reset
     *                               link is worse than saying nothing came.
     */
    public function fetchLatest(string $email, ?int $notBefore = null): ResetLinkResult
    {
        /** @var MailboxReaderContract $reader */
        $reader = $this->container->makeWith(MailboxReaderContract::class, [
            'host'         => (string) $this->imapConfig['host'],
            'port'         => (int) $this->imapConfig['port'],
            'encryption'   => (string) $this->imapConfig['encryption'],
            'mailbox'      => (string) $this->imapConfig['mailbox'],
            'openTimeout'  => (int) $this->imapConfig['open_timeout'],
            'readTimeout'  => (int) $this->imapConfig['read_timeout'],
        ]);

        try {
            if (!$reader->open($email, (string) $this->imapConfig['fixed_password'])) {
                Log::warning('starlink.imap.reset.auth_error', [
                    'email'  => $email,
                    'detail' => $this->maskError($reader->lastError()),
                ]);

                return new ResetLinkResult(
                    status: ResetLinkResult::STATUS_AUTH_ERROR,
                    internalError: $reader->lastError(),
                );
            }

            if ($reader->numMessages() === 0) {
                return new ResetLinkResult(status: ResetLinkResult::STATUS_EMPTY);
            }

            $count = max(1, (int) ($this->imapConfig['scan_recent_count'] ?? 5));

            $scanned = [];
            $stale   = 0;

            // The last failure seen while scanning. Newest-first ordering
            // means the first reset email examined is the most relevant one,
            // so the first reason recorded is the one worth reporting.
            $reason     = null;
            $candidates = [];

            foreach ($reader->fetchRecent($count) as $header) {
                $scanned[] = [
                    'from'    => $this->shorten($header->from),
                    'subject' => $this->shorten($header->subject),
                ];

                if (!$this->looksLikeResetEmail($header->from, $header->subject)) {
                    continue;
                }

                if ($notBefore !== null && ($header->udate === null || $header->udate < $notBefore)) {
                    $stale++;

                    continue;
                }

                $message    = MimeMessage::parse($reader->fetchRawMessage($header->msgNum));
                $extraction = $this->extractor->extract($message->html(), $message->text());

                if ($extraction->link !== null) {
                    return new ResetLinkResult(
                        status: ResetLinkResult::STATUS_FOUND,
                        link: $extraction->link,
                        scanned: $scanned,
                        reason: ResetLinkResult::REASON_FOUND,
                        route: $extraction->route,
                    );
                }

                $reason ??= $extraction->reason;
                $candidates = $candidates === [] ? $extraction->candidates : $candidates;
            }

            if ($stale > 0 && $reason === null) {
                Log::info('starlink.imap.reset.stale_only', ['email' => $email, 'stale' => $stale]);
            }

            return new ResetLinkResult(
                status: ResetLinkResult::STATUS_NOT_FOUND,
                scanned: $scanned,
                reason: $reason ?? ResetLinkResult::REASON_EMAIL_NOT_FOUND,
                candidates: $candidates,
            );
        } catch (Throwable $e) {
            Log::error('starlink.imap.reset.service_error', [
                'email'   => $email,
                'message' => $e->getMessage(),
            ]);

            return new ResetLinkResult(
                status: ResetLinkResult::STATUS_SERVICE_ERROR,
                internalError: $e->getMessage(),
            );
        } finally {
            $reader->close();
        }
    }

    private function looksLikeResetEmail(string $from, string $subject): bool
    {
        foreach ((array) ($this->resetConfig['sender_keywords'] ?? []) as $kw) {
            if ($kw !== '' && mb_stripos($from, (string) $kw) !== false) {
                // Sender matches; require at least one subject keyword too
                // so a generic Starlink invoice email isn't mistaken for
                // a reset email.
                foreach ((array) ($this->resetConfig['subject_keywords'] ?? []) as $sub) {
                    if ($sub !== '' && mb_stripos($subject, (string) $sub) !== false) {
                        return true;
                    }
                }

                return false;
            }
        }

        return false;
    }

    private function shorten(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', $value) ?? '';
        $value = trim($value);

        return mb_strlen($value) > 60 ? mb_substr($value, 0, 60).'…' : $value;
    }

    private function maskError(string $error): string
    {
        return mb_substr(preg_replace('/\s+/', ' ', $error) ?? '', 0, 200);
    }
}
