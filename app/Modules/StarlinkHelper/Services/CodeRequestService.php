<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services;

use App\Models\User;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Services\DTO\CodeResult;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Orchestrates a code request:
 *
 *   1. Resolves the alias / email.
 *   2. Authorizes the calling user.
 *   3. Asks MailCodeService to fetch the latest code.
 *   4. Writes an audit log row.
 *
 * This is the single, transport-agnostic entry point used by the API
 * controller, the Telegram webhook, and (later) the web dashboard.
 */
class CodeRequestService
{
    public const SOURCE_API       = 'api';
    public const SOURCE_TELEGRAM  = 'telegram';
    public const SOURCE_EXTENSION = 'extension';
    public const SOURCE_WEB       = 'web';

    public function __construct(
        private readonly AccountAliasResolver $resolver,
        private readonly MailCodeService $mail,
    ) {}

    /**
     * Same as handle(), but retries up to $maxAttempts total attempts,
     * sleeping $delayMs between tries. Used by the Telegram bot to absorb the
     * typical 1–3 second arrival delay of a Starlink email — the user often
     * requests the code immediately after clicking "send code", so the
     * mailbox may not have it yet (or may still be empty altogether).
     *
     * Retry-eligible statuses (transient — the email may simply not have
     * arrived yet):
     *   - NOT_FOUND   → mailbox accessible, scanned, no Starlink email yet
     *   - EMPTY       → mailbox accessible, 0 messages so far
     *
     * Non-retryable statuses (deterministic — retrying just delays the user):
     *   - FOUND       → return immediately
     *   - AUTH_ERROR  → wrong password / account not provisioned
     *   - SERVICE_ERR → upstream broken; fail fast and log
     *   - AuthorizationException from handle() bubbles up unretried
     *
     * Audit logs are written by handle() on every attempt, so retries are
     * traceable.
     *
     * @param  positive-int  $maxAttempts
     */
    public function handleWithRetry(
        ?User $user,
        string $aliasOrEmail,
        string $source,
        ?string $sourceIdentifier = null,
        int $maxAttempts = 1,
        int $delayMs = 1500,
    ): CodeResult {
        $maxAttempts = max(1, $maxAttempts);
        $delayMs     = max(0, $delayMs);

        $retryable = [
            CodeResult::STATUS_NOT_FOUND,
            CodeResult::STATUS_EMPTY,
        ];

        $result = $this->handle($user, $aliasOrEmail, $source, $sourceIdentifier);

        for ($attempt = 2; $attempt <= $maxAttempts; $attempt++) {
            if (!in_array($result->status, $retryable, true)) {
                return $result;
            }
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
            $result = $this->handle($user, $aliasOrEmail, $source, $sourceIdentifier);
        }

        return $result;
    }

    /**
     * @param  int|null  $notBefore  Unix timestamp; a code that arrived earlier
     *                               is not this request's (MailCodeService).
     *                               Null keeps the scan as it always was.
     *
     * @throws AuthorizationException  when the user may not access the resolved account.
     * @throws InvalidArgumentException when the input cannot be turned into a valid email.
     */
    public function handle(?User $user, string $aliasOrEmail, string $source, ?string $sourceIdentifier = null, ?int $notBefore = null): CodeResult
    {
        $email = $this->resolver->resolveAny($aliasOrEmail);

        // Fail closed: no user is no access. This used to skip the check when
        // the user was null, which a token whose owner had gone produced.
        if ($user === null || ! $user->canAccessAccount($email)) {
            // Log with a clearer status so it's distinguishable from a true
            // IMAP auth failure ("auth_error"). MailCodeService::fetchLatest
            // is NOT called — no IMAP login attempt happens for forbidden
            // accounts.
            $this->log($user, $email, $aliasOrEmail, $source, $sourceIdentifier, false, 'forbidden_account');

            throw new AuthorizationException('forbidden_account');
        }

        $result = $this->mail->fetchLatest($email, $notBefore);

        $this->log(
            user: $user,
            email: $email,
            input: $aliasOrEmail,
            source: $source,
            sourceIdentifier: $sourceIdentifier,
            success: $result->isSuccess(),
            status: $result->status,
        );

        return $result;
    }

    private function log(?User $user, string $email, string $input, string $source, ?string $sourceIdentifier, bool $success, string $status): void
    {
        CodeRequestLog::create([
            'user_id'           => $user?->id,
            'email'             => $email,
            'alias_input'       => mb_substr($input, 0, 120),
            'source'            => $source,
            'source_identifier' => $sourceIdentifier === null ? null : mb_substr($sourceIdentifier, 0, 120),
            'success'           => $success,
            'status'            => $status,
        ]);
    }
}
