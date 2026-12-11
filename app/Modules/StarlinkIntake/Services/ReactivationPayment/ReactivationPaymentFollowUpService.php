<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\ReactivationPayment;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\Services\OperationEvents\StarlinkOperationEventRecorder;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\ReactivationPaymentFollowUp as FollowUp;
use App\Modules\StarlinkIntake\Services\ActivationAuthorizationService;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * «مطلوب دفع بعد إعادة تفعيل»: proof that Starlink reactivated a line after its
 * payment date in, a durable payment follow-up for the supplier out.
 *
 * ## What counts as proof — and what never does
 *
 * A customer's reactivation REQUEST proves nothing: it may be refused,
 * converted, cancelled, or never reach Starlink. Only these do:
 *
 *  1. **The Extension's own reactivation, read back.** `service_reactivate`,
 *     `extension_action`, `success` with `verification: verified` — the
 *     Extension wrote once and read the line back active
 *     (`considerRecordedReactivation()`).
 *  2. **A later live sync of the same operation.** A reactivation that
 *     could not be read back (`verification_unknown`), or one seen on
 *     Starlink's own page (accepted, never read back), proves nothing on its
 *     own. The Extension then re-reads the line and syncs it under the
 *     operation's correlation; a LIVE sync by the same person, of the same
 *     account, that reads the line active (not in Standby) is the proof
 *     (`considerLiveSync()`).
 *  3. **A sync observing the line come back.** `external_service_state_observed`
 *     from «إيقاف مؤقت» to «فعال», which `ExternalChangeObserver` records for a
 *     change nobody explained. When the account's latest state event before it
 *     is a LEVANT reactivation of the last few days, it is THAT reactivation
 *     landing and confirms it — the follow-up keeps its performer. Otherwise
 *     somebody reactivated the line outside LEVANT: the follow-up has no
 *     performer, and the person whose sync found it is its observer, never
 *     credited with doing it. An outside return owes only after a PROVEN
 *     stop (`ReactivationStopEvidence`, the one rule): LEVANT's own record of
 *     the stop stands unless a scheduled pause or a cancellation of one says
 *     it may not have happened, and then only a live sync that READ the line
 *     stopped after it (`service_stop_observed`, or an unexplained observed
 *     stop) proves it, in an order LEVANT can prove — never a pause whose date
 *     merely passed. A line read «فعال» while Starlink's pause still waited,
 *     or after it was cancelled, used to owe a payment for a stop that never
 *     happened (ACC-01); the observation still stands, and the audit says why
 *     nothing was owed.
 *
 * Nothing here writes to Starlink or asks anything to: it reacts to provider
 * truth and never retries a provider write.
 *
 * ## One follow-up per reactivation
 *
 * `UNIQUE (starlink_operation_event_id)` makes the same evidence one row
 * whatever retries, re-syncs or concurrent workers do. One reactivation can
 * still leave TWO pieces of evidence — the Extension's event and, when its own
 * sync never arrived, another person's sync observing the same return, in
 * either order (the outbox can deliver days late). Every creation takes the
 * account's row lock first — a live sync already holds it — so the check that
 * pairs them (`sameReactivationFollowUp()`) cannot race. A reactivation
 * recorded weeks later, or after a recorded stop, is a new one and owes again:
 * the account is never the key.
 *
 * ## The customer request
 *
 * Never reopened, never waited on, never told. A follow-up names the request
 * it served when exactly one reactivation request for that exact account
 * number was still open when the line came back — the same exact number the
 * request's own completion matches its account by — so that its owning
 * Operator, and only they, hear when the supplier has paid. None or several:
 * no request, and the supplier's completion still stands.
 */
final readonly class ReactivationPaymentFollowUpService
{
    /**
     * How far apart a reactivation LEVANT recorded and a sync's observation of
     * the same return may be: the Extension's outbox keeps an event for seven
     * days, so either can arrive that long after the other.
     */
    public const SAME_REACTIVATION_DAYS = 7;

    private const EFFECTIVE = [Event::RESULT_SUCCESS, Event::RESULT_VERIFICATION_UNKNOWN];

    private const REACTIVATION_REQUEST = 'stopped_device_reactivation';

    public function __construct(
        private ReactivationPaymentDeliveryService $deliveries,
        private ActivationAuthorizationService $processors,
        private AuditLogger $audit,
        private ReactivationStopEvidence $stops,
    ) {}

    // ---- evidence in ----------------------------------------------------------------

    /** Proof 1: the Extension reactivated the line and read it back active. */
    public function considerRecordedReactivation(Event $event): ?FollowUp
    {
        if (! $this->readBack($event)) {
            return null;
        }

        return $this->consider($event, FollowUp::CONFIRMED_BY_READ_BACK, null, null, null);
    }

    /**
     * Proofs 2 and 3, from a LIVE sync of `$account` whose write is about to
     * commit. Called inside the sync's transaction, which already holds the
     * account's row lock, so whatever is created commits — or rolls back — with
     * the sync that proved it.
     *
     * @param  list<Event>  $observations  what `ExternalChangeObserver` recorded in this sync
     */
    public function considerLiveSync(
        StarlinkAccount $account,
        bool $lineActive,
        ?string $correlationId,
        User $actor,
        string $syncOperationId,
        array $observations,
    ): void {
        if ($lineActive && $correlationId !== null) {
            $reactivation = Event::query()
                ->where('correlation_id', strtolower($correlationId))
                ->where('operation', Event::OP_SERVICE_REACTIVATE)
                ->whereIn('result', self::EFFECTIVE)
                ->where('performed_by_user_id', $actor->getKey())
                ->where('starlink_account_id', $account->getKey())
                ->orderByDesc('id')
                ->first();
            if ($reactivation !== null && $this->isLatestReactivation($reactivation)) {
                $this->consider(
                    $reactivation,
                    $this->readBack($reactivation) ? FollowUp::CONFIRMED_BY_READ_BACK : FollowUp::CONFIRMED_BY_SYNC,
                    null,
                    $syncOperationId,
                    $actor,
                );
            }
        }

        foreach ($observations as $observation) {
            // A return: the observer records only فعال ↔ إيقاف مؤقت, so a line
            // seen ACTIVE was seen coming back from a stop.
            if ($observation->operation !== Event::OP_EXTERNAL_SERVICE_STATE
                || (int) $observation->starlink_account_id !== (int) $account->getKey()
                || ServiceStatus::canonical($observation->new_value) !== ServiceStatus::Active->value) {
                continue;
            }
            $reactivation = $this->reactivationObservedBy($observation);
            if ($reactivation !== null) {
                $this->consider(
                    $reactivation,
                    $this->readBack($reactivation) ? FollowUp::CONFIRMED_BY_READ_BACK : FollowUp::CONFIRMED_BY_OBSERVATION,
                    $observation,
                    $syncOperationId,
                    $actor,
                );

                continue;
            }
            // Nobody in LEVANT brought it back: a return only from a proven stop.
            $doubt = $this->stops->doubtFor($observation);
            if ($doubt !== null) {
                $this->audit->success('starlink-intake', 'intake.reactivation_payment.not_created', null, [
                    'evidence_event_id' => $observation->id,
                    'operation' => $observation->operation,
                    'starlink_account_id' => (int) $account->getKey(),
                    // A return after a suspension is most likely Starlink
                    // lifting it — a bill paid, a check passed; whether that
                    // owes anything is undecided (2026-11-14, 2026-11-15).
                    'reason' => match ($doubt->operation) {
                        Event::OP_SERVICE_BILLING_SUSPENSION_OBSERVED => 'billing_suspension',
                        Event::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED => 'suspension_unconfirmed',
                        default => 'stop_unproven',
                    },
                    'doubt_event_id' => $doubt->id,
                ]);

                continue;
            }
            // LEVANT stopped it by date and nobody read it stopped (2026-11-20).
            if ($this->stops->appliedByDateUnread($observation)) {
                $this->audit->success('starlink-intake', 'intake.reactivation_payment.not_created', null, [
                    'evidence_event_id' => $observation->id,
                    'operation' => $observation->operation,
                    'starlink_account_id' => (int) $account->getKey(),
                    'reason' => 'stop_applied_by_date_unread',
                    'doubt_event_id' => null,
                ]);

                continue;
            }
            $this->consider($observation, FollowUp::CONFIRMED_BY_OBSERVATION, null, $syncOperationId, $actor);
        }
    }

    // ---- the supplier answers ---------------------------------------------------------

    /**
     * «✅ تم الدفع» on the supplier's card.
     *
     * The token is the card's own and is checked against the stored hash under
     * the follow-up's row lock; the presser must be an enabled platform user
     * holding `activations.process`, identified by the Telegram chat that
     * pressed (`ActivationAuthorizationService`, the authority behind every
     * supplier button). A repeat, a replay or a second supplier finds it
     * completed and changes nothing.
     *
     * @return string completed, completed_already, unauthorized, invalid
     */
    public function complete(string $token, string $telegramActor): string
    {
        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/', $token) !== 1 || preg_match('/^\d{1,32}$/', $telegramActor) !== 1) {
            return 'invalid';
        }
        $hash = hash('sha256', $token);

        [$code, $followUpId] = DB::transaction(function () use ($hash, $telegramActor): array {
            // Found and locked by the token in ONE statement: a card re-sent
            // between a lookup and a lock would have replaced the hash, and an
            // old button must not complete what only the new card names.
            $followUp = FollowUp::query()->where('action_token_hash', $hash)->lockForUpdate()->first();
            if ($followUp === null) {
                return ['invalid', null];
            }
            if (! $followUp->isOpen()) {
                $this->audit->denied('starlink-intake', 'intake.reactivation_payment.callback_stale', null, ['followup_id' => $followUp->id]);

                return ['completed_already', null];
            }
            $actor = $this->processors->lockProcessor($telegramActor);
            if ($actor === null) {
                $this->audit->denied('starlink-intake', 'intake.reactivation_payment.completion_denied', null, ['followup_id' => $followUp->id]);

                return ['unauthorized', null];
            }

            $followUp->forceFill([
                'status' => FollowUp::STATUS_COMPLETED,
                'completed_at' => now(),
                'completed_by_user_id' => $actor->id,
            ])->save();
            $operatorId = $this->owningOperator($followUp);
            if ($operatorId !== null) {
                $this->deliveries->planOperatorLocked($followUp, $operatorId);
            }
            $this->audit->success('starlink-intake', 'intake.reactivation_payment.completed', $actor, [
                'followup_id' => $followUp->id,
                'starlink_account_id' => $followUp->starlink_account_id,
                'submission_id' => $followUp->submission_id,
                'operator_notified' => $operatorId !== null,
            ]);

            return ['completed', $followUp->id];
        }, 3);

        if ($code === 'completed' && $followUpId !== null) {
            $this->deliveries->retireSupplierCard($followUpId);
            $this->deliveries->deliverFor($followUpId);
        }

        return $code;
    }

    // ---- the decision ------------------------------------------------------------------

    /**
     * Evaluate one piece of evidence, under the account's row lock, and create
     * the follow-up it calls for — or say, in the audit log, why not.
     */
    private function consider(Event $evidence, string $confirmation, ?Event $confirming, ?string $syncOperationId, ?User $observer): ?FollowUp
    {
        return DB::transaction(function () use ($evidence, $confirmation, $confirming, $syncOperationId, $observer): ?FollowUp {
            $facts = ['evidence_event_id' => $evidence->id, 'operation' => $evidence->operation];
            $account = $evidence->starlink_account_id === null ? null
                : StarlinkAccount::query()->lockForUpdate()->find($evidence->starlink_account_id);
            if ($account === null) {
                // Never against an account the evidence did not name exactly.
                $this->audit->success('starlink-intake', 'intake.reactivation_payment.not_created', null, $facts + ['reason' => 'account_unresolved']);

                return null;
            }
            // Already followed up: asked again by a retry or a re-sync, and
            // decided on whatever the account says NOW it would be audited as
            // "not owed" beside the follow-up that stands. The unique index is
            // still the guarantee; this keeps the record honest.
            if (FollowUp::query()->where('starlink_operation_event_id', $evidence->id)->exists()) {
                return null;
            }

            // The stored value, raw: the `date` cast would throw on one that is
            // not a date — inside a provider sync, rolling the whole sync back
            // — where the rule refuses it as unreadable.
            $rule = ReactivationPaymentRule::decide($evidence->occurred_at, (string) $evidence->occurred_at_source, $account->getRawOriginal('payment_due_date'));
            $facts += [
                'starlink_account_id' => $account->id,
                'payment_due_date' => $rule['payment_due_date'],
                'reactivated_on' => $rule['reactivated_on'],
                'business_timezone' => $rule['business_timezone'],
            ];
            if ($rule['decision'] !== ReactivationPaymentRule::REQUIRED) {
                $this->audit->success('starlink-intake', 'intake.reactivation_payment.not_created', null, $facts + ['reason' => $rule['decision']]);

                return null;
            }

            $existing = $this->sameReactivationFollowUp($account, $evidence);
            if ($existing !== null) {
                $this->audit->success('starlink-intake', 'intake.reactivation_payment.not_created', null, $facts + [
                    'reason' => 'same_reactivation_followed_up',
                    'followup_id' => $existing->id,
                ]);

                return null;
            }

            [$origin, $submission] = $this->origin($account, $evidence->occurred_at);
            $observed = $evidence->operation === Event::OP_EXTERNAL_SERVICE_STATE;
            $followUp = new FollowUp;
            $followUp->forceFill([
                'starlink_account_id' => $account->id,
                'account_number' => (string) $account->account_number,
                'starlink_operation_event_id' => $evidence->id,
                'evidence' => $observed ? FollowUp::EVIDENCE_OBSERVED : FollowUp::EVIDENCE_PERFORMED,
                'confirmation' => $confirmation,
                'confirming_event_id' => $confirming?->id,
                'confirming_sync_operation_id' => $syncOperationId,
                // The performer only for what LEVANT did; the observer only for
                // a sync that supplied the proof — never the one for the other.
                'performed_by_user_id' => $observed ? null : $evidence->performed_by_user_id,
                'observed_by_user_id' => $observed ? $evidence->observed_by_user_id : $observer?->id,
                'reactivated_at' => $evidence->occurred_at,
                'reactivated_on' => $rule['reactivated_on'],
                'payment_due_date' => $rule['payment_due_date'],
                'business_timezone' => $rule['business_timezone'],
                'submission_id' => $submission?->id,
                'origin' => $origin,
                'status' => FollowUp::STATUS_OPEN,
                // Unusable until the card is claimed: the claim mints the token
                // its button carries and replaces this hash.
                'action_token_hash' => hash('sha256', 'unissued:'.bin2hex(random_bytes(16))),
            ]);
            try {
                $followUp->save();
            } catch (UniqueConstraintViolationException) {
                // The same evidence, created a moment ago: the index decided.
                return null;
            }
            $this->deliveries->planSupplierLocked($followUp);

            $this->audit->success('starlink-intake', 'intake.reactivation_payment.created', null, $facts + [
                'followup_id' => $followUp->id,
                'evidence' => $followUp->evidence,
                'confirmation' => $confirmation,
                'confirming_event_id' => $confirming?->id,
                'confirming_sync_operation_id' => $syncOperationId,
                'performed_by_user_id' => $followUp->performed_by_user_id,
                'observed_by_user_id' => $followUp->observed_by_user_id,
                'origin' => $origin,
                'submission_id' => $submission?->id,
            ]);

            $id = $followUp->id;
            // After the OUTERMOST commit — the sync's, when a sync proved it.
            DB::afterCommit(fn () => $this->deliveries->deliverFor($id));

            return $followUp;
        }, 3);
    }

    /** `success` with the Extension's own read-back: proof on its own. */
    private function readBack(Event $event): bool
    {
        return $event->operation === Event::OP_SERVICE_REACTIVATE
            && $event->source === Event::SOURCE_EXTENSION
            && $event->result === Event::RESULT_SUCCESS
            && (is_array($event->details) ? ($event->details['verification'] ?? null) : null) === StarlinkOperationEventRecorder::VERIFICATION_VERIFIED;
    }

    /**
     * A sync reading the line active confirms only the LATEST reactivation
     * attempted on it: an earlier one that never landed must not be confirmed
     * by a later one that did.
     */
    private function isLatestReactivation(Event $reactivation): bool
    {
        return ! Event::query()
            ->where('starlink_account_id', $reactivation->starlink_account_id)
            ->where('operation', Event::OP_SERVICE_REACTIVATE)
            ->whereIn('result', self::EFFECTIVE)
            ->whereKeyNot($reactivation->getKey())
            ->where(fn ($q) => $q->where('occurred_at', '>', $reactivation->occurred_at)
                ->orWhere(fn ($same) => $same->where('occurred_at', $reactivation->occurred_at)->where('id', '>', $reactivation->id)))
            ->exists();
    }

    /**
     * The LEVANT reactivation an observed return is the landing of: the
     * account's latest state event before the observation, when that is a
     * reactivation of the last few days.
     */
    private function reactivationObservedBy(Event $observation): ?Event
    {
        $latest = Event::query()
            ->where('starlink_account_id', $observation->starlink_account_id)
            ->whereKeyNot($observation->getKey())
            ->where('occurred_at', '<=', $observation->occurred_at)
            ->where(fn ($q) => $q
                ->where(fn ($r) => $r->where('operation', Event::OP_SERVICE_REACTIVATE)->whereIn('result', self::EFFECTIVE))
                ->orWhere(fn ($p) => $p->where('operation', Event::OP_SERVICE_PAUSE)->whereIn('result', self::EFFECTIVE))
                ->orWhereIn('operation', [Event::OP_EXTERNAL_SERVICE_STATE, Event::OP_SERVICE_STOP_OBSERVED]))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->first();

        return $latest !== null
            && $latest->operation === Event::OP_SERVICE_REACTIVATE
            && $latest->occurred_at->gte($observation->occurred_at->copy()->subDays(self::SAME_REACTIVATION_DAYS))
            ? $latest
            : null;
    }

    /**
     * A follow-up already standing for this same return, through its OTHER
     * piece of evidence: an observation up to a week after a LEVANT
     * reactivation, or a LEVANT reactivation up to a week before an
     * observation, with no recorded stop between them.
     */
    private function sameReactivationFollowUp(StarlinkAccount $account, Event $evidence): ?FollowUp
    {
        $observation = $evidence->operation === Event::OP_EXTERNAL_SERVICE_STATE;
        $at = $evidence->occurred_at;
        $candidates = FollowUp::query()
            ->where('starlink_account_id', $account->id)
            ->where('evidence', $observation ? FollowUp::EVIDENCE_PERFORMED : FollowUp::EVIDENCE_OBSERVED)
            ->whereBetween('reactivated_at', $observation
                ? [$at->copy()->subDays(self::SAME_REACTIVATION_DAYS), $at]
                : [$at, $at->copy()->addDays(self::SAME_REACTIVATION_DAYS)])
            ->orderBy('reactivated_at')
            ->get();

        foreach ($candidates as $candidate) {
            [$earlier, $later] = $observation ? [$candidate->reactivated_at, $at] : [$at, $candidate->reactivated_at];
            if (! $this->stoppedBetween($account, $earlier, $later)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * A recorded stop strictly between two moments: a sync seeing the line
     * stop (an observed change or `service_stop_observed`), or a pause Starlink
     * accepted — read back or not. An unverified
     * pause may well have landed, and counting it means a return after it is
     * owed again rather than folded into an earlier follow-up and missed
     * (security review, 2026-10-01). A refused pause changed nothing.
     */
    private function stoppedBetween(StarlinkAccount $account, CarbonInterface $from, CarbonInterface $to): bool
    {
        return Event::query()
            ->where('starlink_account_id', $account->id)
            ->where('occurred_at', '>', $from)
            ->where('occurred_at', '<', $to)
            ->where(fn ($q) => $q
                ->where(fn ($p) => $p->where('operation', Event::OP_SERVICE_PAUSE)->whereIn('result', self::EFFECTIVE))
                ->orWhere(fn ($o) => $o->where('operation', Event::OP_EXTERNAL_SERVICE_STATE)
                    ->where('new_value', ServiceStatus::Suspended->value))
                ->orWhere('operation', Event::OP_SERVICE_STOP_OBSERVED))
            ->exists();
    }

    /**
     * The customer request this reactivation served: a reactivation request
     * naming exactly this account number, filed before the line came back and
     * still open then — pending, or finished as done only afterwards. Exactly
     * one, or none is named.
     *
     * @return array{0:string,1:?IntakeSubmission}
     */
    private function origin(StarlinkAccount $account, CarbonInterface $reactivatedAt): array
    {
        $candidates = IntakeSubmission::query()
            ->where('command', self::REACTIVATION_REQUEST)
            ->where('identifier_type', 'account_number')
            ->where('identifier_value', (string) $account->account_number)
            ->where('created_at', '<=', $reactivatedAt)
            ->where(fn ($q) => $q->where('status', IntakeSubmission::STATUS_PENDING)
                ->orWhere(fn ($done) => $done->where('status', IntakeSubmission::STATUS_DONE)
                    ->where('status_updated_at', '>=', $reactivatedAt)))
            ->limit(2)
            ->get();

        return match ($candidates->count()) {
            0 => [FollowUp::ORIGIN_NONE, null],
            1 => [FollowUp::ORIGIN_LINKED, $candidates->first()],
            default => [FollowUp::ORIGIN_AMBIGUOUS, null],
        };
    }

    /**
     * The Operator to tell once the supplier has paid: the CURRENT owner of
     * the request the follow-up served, or nobody — and the audit says why.
     * Never the Classification's other Operators, never the requester.
     */
    private function owningOperator(FollowUp $followUp): ?int
    {
        $submission = $followUp->submission_id === null ? null : IntakeSubmission::query()->find($followUp->submission_id);
        $ownerId = $submission?->owner_operator_id;
        if ($ownerId !== null) {
            return (int) $ownerId;
        }

        $this->audit->success('starlink-intake', 'intake.reactivation_payment.operator_notice_skipped', null, [
            'followup_id' => $followUp->id,
            'reason' => match (true) {
                $followUp->submission_id === null => $followUp->origin === FollowUp::ORIGIN_AMBIGUOUS ? 'request_ambiguous' : 'no_originating_request',
                $submission === null => 'request_missing',
                default => 'request_has_no_owner',
            },
        ]);

        return null;
    }
}
