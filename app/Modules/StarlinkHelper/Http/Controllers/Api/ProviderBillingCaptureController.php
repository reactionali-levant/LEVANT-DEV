<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingAuthorizer;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingCaptureService;
use App\Modules\Accounts\ValueObjects\ProviderBillingPeriod;
use App\Modules\StarlinkHelper\Http\Requests\CaptureProviderBillingRequest;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * The supplier's bridge into LEVANT. Two routes, both narrow.
 *
 * ## What a response may contain
 *
 * The caller's own capture, and nothing else. No account number, no
 * classification, no entity, no notes, no internal id — a matched ACC and an
 * unmatched one produce the SAME body shape, so a supplier cannot use this
 * endpoint to learn which accounts LEVANT holds. `entry_id` is the ULID.
 *
 * That symmetry is load-bearing and is asserted directly
 * (`test_matched_and_unmatched_responses_have_the_same_shape`): the natural way
 * to write this controller is to add "helpful" account context on a match, and
 * that would turn the endpoint into an ACC oracle for an external party.
 *
 * ## Three gates
 *
 * The token ability on the route says what a paired DEVICE may attempt.
 * `mayCapture()` says whether the PERSON still may, on every request rather than
 * once at pairing. `resolveMailbox()` says which mailbox — the extension's claim
 * only ever selects among assignments an administrator issued.
 */
final class ProviderBillingCaptureController extends Controller
{
    public function __construct(
        private readonly ProviderBillingAuthorizer $authorizer,
        private readonly ProviderBillingCaptureService $captures,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What the panel needs before the supplier types anything.
     *
     * Read-only, and answers only about the caller's own captures: which month
     * a due date falls in, and whether this ACC already has an entry for it.
     * It never says whether the ACC exists in LEVANT — that is the same oracle
     * the capture response refuses to be.
     */
    public function context(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCapture($user)) {
            return $this->deny($user, 'context');
        }

        $data = $request->validate([
            'acc' => ['required', 'string', 'max:64'],
            'due_date' => ['required', 'date_format:Y-m-d'],
            // Bounded like the capture route's copy. It reaches an indexed
            // lookup rather than anything interpreted, but an unbounded string
            // from an external party should not get that far on shape alone.
            'provider_billing_email' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $period = ProviderBillingPeriod::forCapture($data['due_date']);
        } catch (InvalidArgumentException $e) {
            return $this->json($e->getMessage(), 422, __('platform.validation_error'));
        }

        /*
         * The caller's own mailboxes, and only those.
         *
         * Without this the endpoint answered about ANY ACC anybody had ever
         * captured: a supplier holding `bg.6` could type another mailbox's
         * account number and be told the amount somebody else recorded, the
         * month and the match state. No guessing was required — just an account
         * number — which made a duplicate-check convenience into a
         * cross-supplier financial oracle.
         *
         * An empty set is the correct answer for a capturer with no assignment,
         * and it is the same answer they get for an ACC that was never
         * captured. The two are indistinguishable on purpose.
         */
        $mailboxes = $this->authorizer->assignedMailboxes($user)->all();

        $existing = ProviderBillingEntry::query()
            ->current()
            ->whereIn('billing_account', $mailboxes)
            ->where('acc_snapshot', trim($data['acc']))
            ->where('billing_month', $period->month)
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(static fn (ProviderBillingEntry $e): array => [
                'entry_id' => $e->public_id,
                'amount_usd' => $e->amount_usd,
                'recorded_at' => $e->recorded_at?->toIso8601String(),
                'match_state' => $e->match_state,
            ])
            ->all();

        /*
         * Which mailbox THIS capture would be recorded under.
         *
         * On a Billing login it is the login itself; on an Admin login the
         * login names no mailbox and the answer comes from the account behind
         * the ACC. The panel needs it because the supplier is entering money
         * and should see where it lands — on an admin login they otherwise have
         * no way to know.
         *
         * Not an oracle: it is null unless this person holds both the login
         * grant and the billing assignment, so it only ever states a fact about
         * their own scope. It is a CONVENIENCE — `store()` resolves it again
         * and does not trust anything echoed back here.
         */
        $contextLogin = $data['provider_billing_email'] ?? null;
        $mode = $this->authorizer->resolveCaptureMode($user, $contextLogin);

        $resolvedMailbox = $mode === ProviderBillingAuthorizer::MODE_BILLING
            ? $this->authorizer->resolveMailbox($user, $contextLogin)
            : null;

        return response()->json([
            'billing_month' => $period->month,
            'due_date' => $period->dueDate->toDateString(),
            'already_recorded' => $existing !== [],
            'existing' => $existing,
            'assigned_billing_accounts' => $mailboxes,
            'billing_account' => $resolvedMailbox,
            /*
             * Which workflow the panel should render, derived here from the
             * login the extension reported. A CONVENIENCE only — the capture
             * endpoint decides again for itself, so a panel that ignored this
             * or held it too long gains nothing.
             */
            'capture_mode' => $mode,
            // The mailbox path has one possible operation and the server
            // assigns it; the direct path needs the supplier to say.
            'operation_type_required' => $mode === ProviderBillingAuthorizer::MODE_DIRECT,
        ]);
    }

    public function store(CaptureProviderBillingRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        if (! $this->authorizer->mayCapture($user)) {
            return $this->deny($user, 'entry');
        }

        /*
         * The ACC is handed to the authorizer because the admin-login path
         * needs it to decide: an admin login names no billing account, so the
         * account behind the ACC is the only thing that can supply one. The
         * mailbox path ignores it and is unchanged.
         */
        /*
         * The server decides which workflow this is, from the login itself.
         *
         * Re-evaluated here rather than trusted from the context call the panel
         * made when it opened: a permission can be revoked between the two, and
         * a stale context response must authorise nothing.
         */
        $login = $request->validated('provider_billing_email');
        $mode = $this->authorizer->resolveCaptureMode($user, $login);

        // Null only for the mailbox path; a direct capture has no mailbox and
        // must never be given a fabricated one.
        $mailbox = $mode === ProviderBillingAuthorizer::MODE_BILLING
            ? $this->authorizer->resolveMailbox($user, $login)
            : null;

        if ($mode === null) {
            // Audited: a capture attempt naming a mailbox this person does not
            // hold is exactly the event an investigation would want, and it is
            // invisible if the refusal is only an HTTP status.
            $this->audit->denied('accounts', 'provider_billing.entry.recorded', $user, [
                'reason' => ProviderBillingAuthorizer::ERR_NOT_ASSIGNED,
            ]);

            return $this->json(ProviderBillingAuthorizer::ERR_NOT_ASSIGNED, 403, __('platform.admin.forbidden'));
        }

        try {
            $capture = $this->captures->capture(
                $user,
                $mailbox,
                $this->authorizer->assignedMailboxes($user)->all(),
                (array) $request->validated(),
            );
        } catch (InvalidArgumentException $e) {
            return match ($e->getMessage()) {
                ProviderBillingCaptureService::ERR_DUPLICATE => $this->json(
                    $e->getMessage(), 409, __('platform.validation_error'),
                ),
                // A crafted or missing operation type is a bad request, not a
                // permission problem: the caller IS authorised, they just
                // described an operation that does not belong to their mode.
                ProviderBillingCaptureService::ERR_OPERATION_TYPE => $this->json(
                    $e->getMessage(), 422, __('platform.validation_error'),
                ),
                default => $this->json($e->getMessage(), 422, __('platform.validation_error')),
            };
        }

        $entry = $capture->entry;

        return response()->json([
            'outcome' => 'recorded',
            'entry_id' => $entry->public_id,
            'billing_month' => $entry->billing_month,
            'amount_usd' => $entry->amount_usd,
            // A review flag, not an explanation. "This one needs a human" is all
            // an external party is told; which account, and why, stay inside.
            'match_state' => $entry->match_state,
            'recorded_at' => $entry->recorded_at?->toIso8601String(),
        ], $capture->replayed ? 200 : 201);
    }

    private function deny(?User $user, string $what): JsonResponse
    {
        $this->audit->denied('accounts', "provider_billing.{$what}.denied", $user, []);

        return $this->json(ProviderBillingAuthorizer::ERR_FORBIDDEN, 403, __('platform.admin.forbidden'));
    }

    private function json(string $code, int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
