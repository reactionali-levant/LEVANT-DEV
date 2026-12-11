<?php

declare(strict_types=1);

namespace App\Platform\Support;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * The one mapping point for the refusals the FRAMEWORK raises on the API.
 *
 * Every controller answers its own refusals as `{code, message}`. The
 * framework's own did not: an expired session, a failed `validate()`, a
 * throttle, an unknown route or record, a CSRF mismatch and an unexpected
 * failure all reached the SPA as Laravel's English defaults — «Unauthenticated.»,
 * «The selected type is invalid.», «Too Many Attempts.» — and the SPA put them
 * on an Arabic screen (FE-04). A missing record also named its model class
 * («No query results for model …»). The api-contract table has promised
 * `unauthenticated`, `validation_error`, `rate_limited` and `internal_error`
 * all along; this is what finally sends them.
 *
 * Only the envelope changes: the same status, `errors` kept on a validation
 * refusal, `Retry-After` kept on a throttle. The code is the diagnostic; the
 * message is a sentence for a person. A validation message already written in
 * Arabic (a field rule's own) is kept; Laravel's English one is not.
 *
 * `/api/*` and JSON callers only — the same predicate that decides they get
 * JSON at all. An unexpected failure is described this way only when the app
 * is not in debug: locally the exception detail is the point.
 */
final class ApiErrorEnvelope
{
    /** The framework's HTTP refusals, by status. */
    private const BY_STATUS = [
        403 => ['forbidden', 'لا تملك صلاحية هذا الإجراء.'],
        404 => ['not_found', 'لم نجد ما طلبته. ربما حُذف أو لم يعد متاحاً لك.'],
        405 => ['method_not_allowed', 'هذا الطلب غير مدعوم.'],
        419 => ['csrf_token_mismatch', 'انتهت صلاحية هذه الصفحة. حدّث الصفحة ثم أعد المحاولة.'],
        429 => ['rate_limited', 'محاولات كثيرة في وقت قصير. انتظر قليلاً ثم أعد المحاولة.'],
    ];

    private const UNAUTHENTICATED = 'انتهت الجلسة. سجّل الدخول من جديد.';

    private const INVALID = 'تعذّر قبول المُدخلات. راجع الحقول المحدّدة ثم أعد الإرسال.';

    private const INTERNAL = 'حدث خطأ لدينا وتعذّر تأكيد نتيجة العملية. حدّث الحالة وتحقّق منها قبل إعادة المحاولة، وإن تكرر فأبلغ المسؤول.';

    public static function register(Exceptions $exceptions): void
    {
        $exceptions->render(static function (AuthenticationException $e, Request $request): ?JsonResponse {
            return self::applies($request)
                ? response()->json(['code' => 'unauthenticated', 'message' => self::UNAUTHENTICATED], 401)
                : null;
        });

        $exceptions->render(static function (ValidationException $e, Request $request): ?JsonResponse {
            if (! self::applies($request)) {
                return null;
            }
            $first = collect($e->errors())->flatten()->first();

            return response()->json([
                'code' => 'validation_error',
                'message' => is_string($first) && self::isArabic($first) ? $first : self::INVALID,
                'errors' => $e->errors(),
            ], $e->status);
        });

        $exceptions->render(static function (HttpExceptionInterface $e, Request $request): ?JsonResponse {
            $known = self::BY_STATUS[$e->getStatusCode()] ?? null;
            if ($known === null || ! self::applies($request)) {
                return null;
            }

            return response()->json(['code' => $known[0], 'message' => $known[1]], $e->getStatusCode(), $e->getHeaders());
        });

        $exceptions->render(static function (Throwable $e, Request $request): ?JsonResponse {
            if ($e instanceof HttpExceptionInterface || $e instanceof ValidationException || $e instanceof AuthenticationException
                || config('app.debug') || ! self::applies($request)) {
                return null;
            }

            return response()->json(['code' => 'internal_error', 'message' => self::INTERNAL], 500);
        });
    }

    private static function applies(Request $request): bool
    {
        return $request->is('api/*') || $request->expectsJson();
    }

    private static function isArabic(string $text): bool
    {
        return preg_match('/\p{Arabic}/u', $text) === 1;
    }
}
