<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Modules\StarlinkHelper\Mailbox\Contracts\MailboxReaderContract;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connects to the shared IMAP server as a given mailbox user (using the
 * fixed shared password) and returns a {@see CodeResult} describing what was
 * found.
 *
 * The service is intentionally narrow: it does not know about authorization,
 * audit logs, or transports. Callers (CodeRequestService) layer those on top.
 *
 * Mailbox access goes through MailboxReaderContract — the actual IMAP
 * implementation (native ext-imap / future userland library) is bound
 * in StarlinkHelper\ModuleServiceProvider. This service never imports
 * any ext-imap-shaped types or calls `imap_*` functions directly.
 */
class MailCodeService
{
    public function __construct(
        private readonly array $imapConfig,
        private readonly VerificationCodeExtractor $extractor,
        private readonly Container $container,
    ) {}

    /**
     * @param  int|null  $notBefore  Unix timestamp; verification emails that
     *                               arrived earlier are skipped. Null disables
     *                               the check. While a window is in force a
     *                               message with no reported date is skipped
     *                               too — it cannot be shown to belong to this
     *                               sign-in, and a previous attempt's code typed
     *                               into Starlink is worse than no code (the
     *                               same rule as PasswordResetMailService).
     */
    public function fetchLatest(string $email, ?int $notBefore = null): CodeResult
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
                Log::warning('starlink.imap.auth_error', [
                    'email'  => $email,
                    'detail' => $this->maskError($reader->lastError()),
                ]);

                return new CodeResult(
                    status: CodeResult::STATUS_AUTH_ERROR,
                    internalError: $reader->lastError(),
                );
            }

            if ($reader->numMessages() === 0) {
                return new CodeResult(status: CodeResult::STATUS_EMPTY);
            }

            $count = max(1, (int) ($this->imapConfig['scan_recent_count'] ?? 5));

            $scanned = [];
            $stale   = 0;
            foreach ($reader->fetchRecent($count) as $header) {
                $scanned[] = [
                    'from'    => $this->shorten($header->from),
                    'subject' => $this->shorten($header->subject),
                ];

                if (!$this->extractor->isVerificationEmail($header->from, $header->subject)) {
                    continue;
                }

                if ($notBefore !== null && ($header->udate === null || $header->udate < $notBefore)) {
                    $stale++;

                    continue;
                }

                $code = $this->extractor->extract($reader->fetchSmartBody($header->msgNum));
                if ($code !== null) {
                    return new CodeResult(
                        status: CodeResult::STATUS_FOUND,
                        code: $code,
                        scanned: $scanned,
                    );
                }
            }

            if ($stale > 0) {
                Log::info('starlink.imap.code.stale_only', ['email' => $email, 'stale' => $stale]);
            }

            return new CodeResult(
                status: CodeResult::STATUS_NOT_FOUND,
                scanned: $scanned,
            );
        } catch (Throwable $e) {
            Log::error('starlink.imap.service_error', [
                'email'   => $email,
                'message' => $e->getMessage(),
            ]);

            return new CodeResult(
                status: CodeResult::STATUS_SERVICE_ERROR,
                internalError: $e->getMessage(),
            );
        } finally {
            $reader->close();
        }
    }

    /**
     * Shorten a header for safe display in logs / debug output. Strips
     * extra whitespace and caps at 60 characters. Never returns email body
     * content — only header lines.
     */
    private function shorten(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', $value) ?? '';
        $value = trim($value);

        return mb_strlen($value) > 60 ? mb_substr($value, 0, 60) . '…' : $value;
    }

    private function maskError(string $error): string
    {
        // Auth errors from imap_open echo the username back. Strip it so the
        // log does not contain '... user@domain ...' twice (already logged
        // structurally above the message).
        return mb_substr(preg_replace('/\s+/', ' ', $error) ?? '', 0, 200);
    }
}
