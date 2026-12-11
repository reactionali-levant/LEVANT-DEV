<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\StarlinkHelper\Http\Requests\ReserveBillingAccountRequest;
use App\Modules\StarlinkHelper\Http\Responses\UnresolvedOperationsTarget;
use App\Modules\StarlinkHelper\Services\Operations\BillingTargetResolver;
use App\Modules\StarlinkHelper\Services\Operations\OperationsAuthorizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use InvalidArgumentException;

/**
 * Task 1's allocator, exposed to the unified extension.
 *
 * ## The hard boundary
 *
 * **The server picks the mailbox.** A caller says which account and which
 * billing day; there is no `billing_account` parameter on any route here, and
 * the Form Request refuses unknown keys rather than ignoring them, so a client
 * cannot ask for `bg.28.04` and cannot smuggle it past validation either. This
 * is the whole reason the allocator moved server-side: a browser can see one
 * Starlink account, never the seventy-five sharing its mailbox, so it was never
 * in a position to make this choice — the old extension approximated it with a
 * hand-maintained deny-list that production proved stale in both directions.
 *
 * ## What a response may contain
 *
 * The caller's own reservation and nothing else. No occupancy totals, no counts
 * for other families, no other account's identity. `public_id` is the ULID Task
 * 1 mints; internal ids never leave the server.
 *
 * ## Two gates
 *
 * `token.ability:module.starlink.operations,strict` on the route, and
 * `OperationsAuthorizer` on the person and the account — see that class for why
 * one is not enough. Which account is `BillingTargetResolver`'s answer: the
 * company login first, the device as validation.
 */
final class BillingReservationController extends Controller
{
    private const RELEASE_DEFAULT = 'extension_release';

    /** @var list<string> */
    private const RELEASE_REASONS = [
        self::RELEASE_DEFAULT,
        // The employee chose to leave Starlink's existing billing contact.
        'keep_starlink_mailbox',
        // The Starlink contact write failed; nothing was created there.
        'provider_write_failed',
    ];

    public function store(
        ReserveBillingAccountRequest $request,
        OperationsAuthorizer $authorizer,
        BillingTargetResolver $targets,
        BillingAccountAllocator $allocator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return $this->deny();
        }

        /*
         * The company login names the account; the device validates it — see
         * `BillingTargetResolver`. A contradiction is refused rather than
         * resolved by rank: this endpoint writes a billing mailbox, and a
         * disputed account is the one thing it must not act on.
         */
        $account = $targets->resolve(
            $user,
            $request->aliasEmails(),
            ProviderDeviceIdentity::fromRequest((array) $request->validated()),
        );
        if (is_string($account)) {
            return UnresolvedOperationsTarget::for($account);
        }

        try {
            $allocation = $allocator->reserve($user, $account, $request->validated('billing_day'));
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage());
        }

        return response()->json([
            'outcome' => $allocation->outcome,
            'reservation_id' => $allocation->reservation?->public_id,
            'billing_account' => $allocation->billingAccount,
            'billing_email' => $allocation->billingEmail,
            'expires_at' => $allocation->expiresAt?->toIso8601String(),
            'capacity' => $allocation->capacity,
        ], $allocation->reservation === null ? 200 : 201);
    }

    /**
     * The Starlink contact exists; make the assignment permanent.
     *
     * The person is re-authorised here rather than trusted from the
     * reservation: they may have lost `starlink-operations.use` between
     * reserving and committing, and a commit is the write.
     */
    public function commit(
        Request $request,
        string $reservation,
        OperationsAuthorizer $authorizer,
        BillingAccountAllocator $allocator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return $this->deny();
        }

        $held = $this->reservationFor($user, $reservation, $authorizer);
        if ($held === null) {
            return $this->json('reservation_not_found', 404, __('platform.tokens.token_legacy'));
        }

        try {
            $account = $allocator->commit($user, $held, $held->account);
        } catch (InvalidArgumentException $e) {
            return $this->failure($e->getMessage());
        }

        return response()->json([
            'outcome' => 'committed',
            'billing_account' => $account->billing_account,
        ]);
    }

    /** Give the slot back. Idempotent, so a retrying client is never punished. */
    public function destroy(
        Request $request,
        string $reservation,
        OperationsAuthorizer $authorizer,
        BillingAccountAllocator $allocator,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();
        if (! $authorizer->mayOperate($user)) {
            return $this->deny();
        }

        // Why the slot is given back, for the audit trail: the employee
        // choosing to keep the mailbox Starlink already has is a different
        // fact from a provider write that failed. A closed list, never text.
        $reason = $request->query('reason', self::RELEASE_DEFAULT);
        if (! is_string($reason) || ! in_array($reason, self::RELEASE_REASONS, true)) {
            return response()->json([
                'code' => 'validation_error',
                'message' => __('platform.validation_error'),
                'errors' => ['reason' => ['Not a recognised release reason.']],
            ], 422);
        }

        $held = $this->reservationFor($user, $reservation, $authorizer);
        if ($held === null) {
            return $this->json('reservation_not_found', 404, 'Reservation not found.');
        }

        $allocator->release($user, $held, $reason);

        return response()->json(['outcome' => 'released']);
    }

    /**
     * A reservation this caller is allowed to act on.
     *
     * Not "a reservation with this id". It must be the caller's OWN — the
     * handle is personal, and somebody else's answers exactly like one that
     * never existed, so it cannot become an oracle — and the account behind
     * it must still be one the caller may operate, so a handle cannot outlive
     * the authority that took it.
     *
     * Ownership used to be implied by the scope check alone, which stopped a
     * colleague only when the account sat outside their website scope. Under
     * the Extension rule every operator reaches every account, so it is stated
     * here instead.
     */
    private function reservationFor(
        User $user,
        string $publicId,
        OperationsAuthorizer $authorizer,
    ): ?BillingAccountReservation {
        $held = BillingAccountReservation::query()
            ->where('public_id', $publicId)
            ->with('account')
            ->first();

        if ($held === null || $held->account === null || (int) $held->user_id !== (int) $user->getKey()) {
            return null;
        }

        // An authority re-check on a KNOWN account, not an identity lookup:
        // the row is already in hand, and the only question is whether this
        // person may still operate it now that they are redeeming it.
        return $authorizer->mayOperateAccount($user, $held->account) ? $held : null;
    }

    private function failure(string $code): JsonResponse
    {
        // Mapped explicitly rather than echoed: the set of codes a client may
        // see is a contract, and an unrecognised exception must not become one
        // by accident.
        $status = match ($code) {
            'billing_family_exhausted' => 409,
            'reservation_expired', 'reservation_not_active',
            'reservation_account_mismatch', 'billing_account_conflict' => 409,
            'invalid_billing_day' => 422,
            default => 500,
        };

        return $this->json(
            $status === 500 ? 'internal_error' : $code,
            $status,
            __('platform.tokens.token_legacy'),
        );
    }

    private function deny(): JsonResponse
    {
        return $this->json(OperationsAuthorizer::ERR_FORBIDDEN, 403, __('platform.admin.forbidden'));
    }

    private function json(string $code, int $status, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
