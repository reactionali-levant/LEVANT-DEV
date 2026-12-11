<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\StarlinkHelper\Models\CodeRequestLog;
use App\Modules\StarlinkHelper\Services\AccountAliasResolver;
use App\Modules\StarlinkHelper\Services\DTO\ResetLinkResult;
use App\Modules\StarlinkHelper\Services\PasswordResetMailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Throwable;

/**
 * POST /api/starlink/fetch-reset-link
 *
 * Polls the company mailbox for the most recent Starlink password-reset
 * email matching the requested mailbox, extracts the
 * `https://starlink.com/auth/set-password?code=…` URL, and returns it.
 *
 * Authentication is enforced by the same Sanctum + token-ability middleware
 * the code endpoint uses. Authorization (which mailboxes a user may query)
 * goes through `User::canAccessAccount` — same gate as the code path.
 *
 * Why we don't fire the forgot-password POST server-side: Starlink's API
 * requires a captcha token bound to the browser session that solved it.
 * The platform can't mint one. So the user submits the form themselves on
 * starlink.com; this controller just harvests the resulting email.
 *
 * Retries: the reset email can take 10–30s to arrive. The controller
 * polls IMAP up to N times (configurable) so a single client call covers
 * the typical wait window.
 */
class ResetLinkController extends Controller
{
    public function __construct(
        private readonly AccountAliasResolver $resolver,
        private readonly PasswordResetMailService $mail,
    ) {}

    public function fetch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'alias_or_email' => [
                'required', 'string', 'min:1', 'max:120',
                'regex:/^[A-Za-z0-9._\-+@]+$/',
            ],
            'source' => ['nullable', Rule::in(['extension', 'web', 'api'])],
        ]);

        $user  = $request->user();
        $input = (string) $data['alias_or_email'];

        // Resolve the alias to a full email.
        try {
            $email = $this->resolver->resolveAny($input);
        } catch (InvalidArgumentException) {
            return response()->json([
                'status'  => 'invalid_input',
                'success' => false,
                'message' => 'تعذّر تحويل المُدخل إلى بريد صالح.',
            ], 422);
        }

        // Same access gate as the code endpoint. We reply with a stable
        // `forbidden_account` status (HTTP 403) — matching the code path's
        // shape so the extension can show one consistent message.
        // Fail closed, as the code endpoint does: no user is no access.
        if ($user === null || ! $user->canAccessAccount($email)) {
            $this->log($user, $email, $input, $data['source'] ?? 'extension', $request->ip(), false, 'forbidden_account');
            return response()->json([
                'status'  => 'forbidden_account',
                'success' => false,
                'message' => __('platform.starlink.forbidden_account'),
            ], 403);
        }

        // Poll IMAP. The retry config lives in starlink_helper.password_reset.
        $maxAttempts = (int) config('starlink_helper.password_reset.retry_attempts', 5);
        $delayMs     = (int) config('starlink_helper.password_reset.retry_delay_ms', 3000);
        $maxAttempts = max(1, $maxAttempts);
        $delayMs     = max(0, $delayMs);

        $retryable = [
            ResetLinkResult::STATUS_NOT_FOUND,
            ResetLinkResult::STATUS_EMPTY,
        ];

        /*
         * The freshness anchor, computed ONCE for the whole request.
         *
         * The scan had no notion of "recent" at all: it returned the newest
         * reset email among the last five messages, whenever it arrived. A
         * reset link from a previous attempt — or from last week — was a
         * perfectly ordinary answer, and there was no way to tell.
         *
         * It looks backwards from the start of the request because the user
         * presses Submit on starlink.com before pressing our button, so the
         * email is already in flight by the time we are called. Computing it
         * inside the retry loop would let the window creep forward while we
         * wait and reject the very email we are waiting for.
         */
        $window    = max(0, (int) config('starlink_helper.password_reset.freshness_window_seconds', 900));
        $notBefore = $window > 0 ? time() - $window : null;

        try {
            $result = $this->mail->fetchLatest($email, $notBefore);
            for ($attempt = 2; $attempt <= $maxAttempts; $attempt++) {
                if (!in_array($result->status, $retryable, true)) {
                    break;
                }
                if ($delayMs > 0) usleep($delayMs * 1000);
                $result = $this->mail->fetchLatest($email, $notBefore);
            }
        } catch (Throwable $e) {
            Log::error('api.reset-link.controller_error', [
                'user_id' => $user?->id,
                'message' => $e->getMessage(),
            ]);
            return response()->json([
                'status'  => 'service_error',
                'success' => false,
                'message' => 'خدمة مؤقتاً غير متاحة. حاول مجدداً.',
            ], 500);
        }

        // The reset flow gets logged onto the same code_request_logs table
        // for a unified admin archive — the action is recorded with a
        // distinct `alias_input` prefix so the archive page can filter.
        $this->log(
            $user,
            $email,
            $input,
            (string) ($data['source'] ?? 'extension'),
            $request->ip(),
            $result->isSuccess(),
            $this->logStatus($result, in_array($result->status, $retryable, true)),
        );

        /*
         * Which trusted shape answered — `direct_reset` or
         * `notification_wrapper`, and nothing else. A fixed vocabulary, so
         * this line says which family Starlink is currently sending without
         * saying where it points; the wrapper's opaque path segment is the
         * secret and never appears anywhere.
         */
        if ($result->isSuccess()) {
            Log::info('api.reset-link.found', [
                'user_id' => $user?->id,
                'route'   => $result->route,
            ]);
        }

        /*
         * The refused links, host and first two path segments only, never a
         * query string. This is the line that answers "did Starlink move the
         * reset page?" — which is the question nobody could ask while every
         * distinct failure arrived as the same timeout.
         */
        if (!$result->isSuccess() && $result->candidates !== []) {
            Log::info('api.reset-link.no_allowed_link', [
                'user_id'    => $user?->id,
                'reason'     => $result->reason,
                'candidates' => $result->candidates,
            ]);
        }

        $payload            = $result->toPublicArray();
        $payload['success'] = $result->isSuccess();
        $payload['message'] = $this->publicMessage($result->status);

        return response()->json($payload, 200);
    }

    /**
     * What goes into `code_request_logs.status` (32 chars).
     *
     * The precise reason wins, because collapsing every failure into one
     * generic timeout is what let this feature stay broken: "no email
     * arrived" reads identically to "the email arrived and its link is on a
     * host we refuse". `reset_request_timeout` is reserved for the case that
     * genuinely is one — attempts spent, no matching email ever seen.
     */
    private function logStatus(ResetLinkResult $result, bool $attemptsSpent): string
    {
        if ($result->isSuccess()) {
            return ResetLinkResult::REASON_FOUND;
        }

        $reason = $result->reason ?? ('reset_'.$result->status);

        if ($attemptsSpent && $reason === ResetLinkResult::REASON_EMAIL_NOT_FOUND) {
            return ResetLinkResult::REASON_TIMEOUT;
        }

        return mb_substr($reason, 0, 32);
    }

    private function publicMessage(string $status): string
    {
        return match ($status) {
            ResetLinkResult::STATUS_FOUND      => 'تم العثور على رابط تعيين كلمة المرور.',
            ResetLinkResult::STATUS_NOT_FOUND  => 'لم يصل بريد إعادة التعيين بعد. تأكد من إرسال الطلب من صفحة Starlink ثم حاول مجدداً.',
            ResetLinkResult::STATUS_EMPTY      => 'صندوق البريد فارغ.',
            ResetLinkResult::STATUS_AUTH_ERROR => 'تعذّر الوصول لصندوق البريد. تأكد من صحة الحساب.',
            default                            => 'الخدمة غير متاحة مؤقتاً.',
        };
    }

    /** Mirrors CodeRequestService::log() for a unified admin archive. */
    private function log(?\App\Models\User $user, string $email, string $input, string $source, ?string $sourceIdentifier, bool $success, string $status): void
    {
        CodeRequestLog::create([
            'user_id'           => $user?->id,
            'email'             => $email,
            'alias_input'       => mb_substr('reset:' . $input, 0, 120),
            'source'            => $source,
            'source_identifier' => $sourceIdentifier === null ? null : mb_substr($sourceIdentifier, 0, 120),
            'success'           => $success,
            'status'            => $status,
        ]);
    }
}
