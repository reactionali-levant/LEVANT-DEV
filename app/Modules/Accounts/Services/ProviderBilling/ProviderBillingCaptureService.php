<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\ProviderBillingEntryInvoice;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\BillingDueDate;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\ProviderBillingPeriod;
use App\Modules\Accounts\ValueObjects\ProviderCycleNote;
use App\Modules\Accounts\ValueObjects\ProviderTimestamp;
use App\Modules\Accounts\ValueObjects\SupplierCycleFallback;
use App\Modules\Accounts\ValueObjects\UsdAmount;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Recording one supplier payment.
 *
 * ## Idempotency is the database's job
 *
 * `submission_uuid` is UNIQUE and the insert races against itself deliberately.
 * A read-then-insert passes whether or not it works: two retries of the same
 * timed-out request both find nothing and both commit, which is precisely the
 * double-charge this guards. So the insert is attempted, and a unique violation
 * is read back as "the first one won" — the ORIGINAL row is returned unchanged,
 * including its amount, so a retry carrying a different number cannot edit a
 * committed cost.
 *
 * ## Two kinds of duplicate
 *
 * A network retry and a second deliberate entry look identical over HTTP and
 * are opposite things. The submission uuid separates them: same uuid means the
 * same request arriving twice; a NEW uuid for an ACC and month that already has
 * an entry means a human is about to record a second cost. The first is
 * absorbed silently, the second is refused until the caller says
 * `acknowledge_duplicate` — because adjustments and re-bills are legitimate and
 * a UNIQUE(acc, month) would forbid them.
 *
 * ## Matching is exact, or it is nothing
 *
 * `WHERE acc_number = ?`. No prefix, no LIKE, no "first row", no fallback to the
 * only account in scope. An ACC that matches nothing is recorded as `unmatched`
 * rather than dropped: the supplier's money is a fact even when LEVANT cannot
 * yet say which account it belongs to.
 */
final readonly class ProviderBillingCaptureService
{
    /** The claimed operation does not belong to the mode the server derived. */
    public const ERR_OPERATION_TYPE = 'invalid_operation_type';

    public const ERR_DUPLICATE = 'provider_billing_duplicate_exists';

    public const ERR_INVALID_ACC = 'invalid_provider_account_number';

    /**
     * A manual cycle start arrived while the provider had published a cycle.
     *
     * `validation_error` rather than a new code, and rather than a conflict:
     * this is the same shape as every other field the SERVER owns and a client
     * may not assert — `server_selects_billing_account` and
     * `destination_not_client_selectable` are the established precedents, and
     * both are 422. The body is well formed; the field is not the caller's to
     * send in this state, and no retry of the same payload will help.
     */
    public const ERR_SUPPLIER_CYCLE_REFUSED = 'validation_error';

    /**
     * The stored shape of an ACC.
     *
     * Stricter than `starlink_accounts.acc_number`, which has no grammar at all
     * because it has held whatever fifteen years of spreadsheets contained. This
     * is a new financial input and a fresh column, so it gets the charset a
     * spreadsheet cell and an HTML page can both hold safely: no leading `=`,
     * `+`, `-` or `@`, no newline, no angle bracket, no unbounded length.
     */
    private const ACC_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\/-]{3,63}$/';

    public function __construct(
        private AuditLogger $audit,
        private ProviderInvoiceAttributionResolver $attribution,
        private CurrentBillingCycleResolver $billingCycles,
    ) {}

    /**
     * @param  string  $mailbox  the mailbox this capture is filed under, already authorised
     * @param  list<string>  $ownMailboxes  every mailbox this caller holds — the duplicate probe's horizon
     * @param  array<string,mixed>  $input  already validated by the Form Request
     *
     * @throws InvalidArgumentException ERR_INVALID_ACC | ERR_DUPLICATE | ProviderBillingPeriod::ERR_OUT_OF_WINDOW
     */
    /**
     * @param  string|null  $mailbox  the aggregate billing mailbox, or NULL for a
     *                                standalone account, which has none and must
     *                                never be given a fabricated one
     */
    public function capture(User $actor, ?string $mailbox, array $ownMailboxes, array $input): ProviderBillingCapture
    {
        $acc = AccountIdentifier::normalize((string) ($input['acc'] ?? ''));
        if ($acc === null || preg_match(self::ACC_PATTERN, $acc) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID_ACC);
        }

        // Throws before anything is written if the date is not believable.
        $period = ProviderBillingPeriod::forCapture((string) $input['due_date']);

        $operationType = $this->operationType($mailbox, $input);

        $existing = $this->ownSubmission($actor, (string) $input['submission_uuid']);
        if ($existing !== null) {
            /*
             * The retry path — but only for a retry of the SAME act.
             *
             * The operation type is financially meaningful, so a replay
             * claiming a different one is not the same submission. Answering
             * `200 fine` would let one idempotency key stand for two different
             * pieces of financial history, which is the opposite of what the
             * key is for.
             */
            if ($existing->operation_type !== null && $existing->operation_type !== $operationType) {
                throw new InvalidArgumentException(self::ERR_DUPLICATE);
            }

            // Nothing is written and nothing is audited: the same act, again.
            return new ProviderBillingCapture($existing, replayed: true);
        }

        return DB::transaction(function () use ($actor, $mailbox, $ownMailboxes, $input, $acc, $period, $operationType): ProviderBillingCapture {
            /*
             * Exact match, and the ONLY lookup this feature performs against the
             * estate. `acc_number` is not unique in the schema — it is a
             * provider reference that a transfer can move — so a second row
             * carrying it is a data-integrity fact, not a reason to pick one.
             * Two matches are treated as no match: recording money against a
             * guess is worse than recording it for review.
             */
            $matches = StarlinkAccount::query()->where('acc_number', $acc)->limit(2)->get();
            $account = $matches->count() === 1 ? $matches->first() : null;

            $state = match (true) {
                $account === null => ProviderBillingEntry::UNMATCHED,

                /*
                 * A DIRECT capture has no mailbox, so there is nothing for the
                 * account's own mailbox to agree or disagree with.
                 *
                 * `$mailbox` is null by contract on the direct path — the
                 * payment came from a standalone provider login rather than an
                 * aggregate `bg.*` inbox, and the server deliberately does not
                 * fabricate one. `match_state` asks whether the ACC resolved
                 * and whether it resolved on the mailbox captured; the second
                 * half is vacuous here, so a resolved ACC is MATCHED.
                 *
                 * MISMATCH would be wrong and expensive: it drives the
                 * "يحتاج مراجعة" queue, and every direct capture on a known
                 * account would land in it. The account's own mailbox is still
                 * recorded in `account_billing_account_snapshot`, so no
                 * evidence is lost by not claiming a disagreement.
                 *
                 * This arm is why `sameMailbox()` keeps its strict `string`
                 * second parameter. Widening it to `?string` would move a
                 * product decision into a comparison helper and let a null
                 * reach it from some future caller that had not thought about
                 * it — which is exactly how this crashed.
                 */
                $mailbox === null => ProviderBillingEntry::MATCHED,

                $this->sameMailbox($account->billing_account, $mailbox) => ProviderBillingEntry::MATCHED,
                default => ProviderBillingEntry::MISMATCH,
            };

            /*
             * Which Starlink invoice this payment settled, and WHEN the provider
             * took it.
             *
             * Resolved here, before the duplicate probe, because the probe asks
             * "does this ACC already have an entry in this month" — and the
             * month is about to move onto the provider's payment date. Asking
             * with the capture month would probe a period the row is not going
             * to land in.
             *
             * Derived from the provider snapshots the extension supplied, never
             * from a state it claimed — see ProviderInvoiceAttributionResolver.
             * A capture with no attribution is ordinary and is recorded exactly
             * as before; the money never waits on it.
             */
            $attribution = $this->attribution->resolve(
                is_array($input['provider_payment'] ?? null) ? $input['provider_payment'] : null,
                is_array($input['provider_invoices'] ?? null) ? array_values($input['provider_invoices']) : [],
                $acc,
                is_string($input['provider_attribution_note'] ?? null)
                    ? $input['provider_attribution_note']
                    : null,
            );

            /*
             * The day the SUPPLIER PAID is the day this row belongs to.
             *
             * The supplier sends LEVANT one invoice per day listing what they
             * actually paid that day, so that is the reconciliation unit. The
             * capture instant is only the same thing when nobody registers a
             * payment the next morning — and a payment taken at 22:10 on 30
             * September and typed in on 1 October was landing in October,
             * leaving September short by its amount.
             *
             * Only with a payment the resolver verified by public id and
             * `Captured` status. Without one the capture instant still decides,
             * which is what every historical row was filed by.
             */
            if ($attribution->paidAt !== null) {
                $period = $period->onProviderPaymentDay($attribution->paidAt);
            }

            $this->refuseUnacknowledgedDuplicate(
                $acc, $period->month, $ownMailboxes, (bool) ($input['acknowledge_duplicate'] ?? false),
            );

            $entry = new ProviderBillingEntry;
            $entry->public_id = (string) Str::ulid();
            $entry->submission_uuid = (string) $input['submission_uuid'];
            $entry->starlink_account_id = $account?->id;
            $entry->acc_snapshot = $acc;
            $entry->billing_account = $mailbox;
            $entry->account_billing_account_snapshot = $account?->billing_account;
            // Through the value object, so `115` becomes the stored `115.00` and
            // nothing but a whole-dollar amount can reach the column.
            $entry->amount_usd = UsdAmount::parse($input['amount_usd'])->forStorage();
            $entry->billing_month = $period->month;
            /*
             * The day this payment belongs to, stored beside its month — the
             * day the PROVIDER took it when a verified payment says so, and the
             * capture day otherwise.
             *
             * `Y-m` of it is always `billing_month`; the two move together and
             * a correction inherits both, so a restatement never moves money to
             * the day it was restated on. This is the column the daily
             * breakdown groups by.
             */
            $entry->paid_on = $period->paidOn;

            /*
             * WHICH CYCLE this payment is for — a different question from the
             * two lines above, which say where the money is FILED.
             *
             * The cycle is what Starlink PUBLISHES for the account, not
             * something inferred from what the account has paid. A reactivation
             * was observed resuming a cycle that had begun two weeks earlier,
             * and a terminated account was observed publishing a start date
             * that kept rolling a year past the end of real billing — so the
             * attempt history, which this used to walk, could not express the
             * answer and the provider states it outright.
             *
             * Snapshotted rather than derived on read: the account rolls into
             * its next cycle and would then answer differently about a payment
             * already recorded.
             *
             * Unresolved is an ordinary outcome and never blocks the money: a
             * supplier's payment must not be lost because the provider's
             * response was unusable.
             */
            $billingPeriod = $this->billingCycles->resolve(
                $input['provider_current_cycle'] ?? null,
                /*
                 * The ACC this capture is being recorded against, normalised a
                 * hundred lines above.
                 *
                 * `/subscriptions/query` carries no ACC in its URL — Starlink
                 * scopes it through session context — so the response's own
                 * `customerAccountId` is the only thing tying an answer to a
                 * question, and the resolver checks the two agree.
                 *
                 * That comparison is a CONSISTENCY guard against a stale or
                 * wrong-account response, not proof of authenticity: this value
                 * comes from the validated request body, so a client intent on
                 * lying controls both sides of it. What the server does not
                 * take from a client is the CONCLUSION — the month, the due
                 * date, the state and the provenance are all refused at the
                 * Form Request.
                 */
                $acc,
            );

            /*
             * The supplier's own cycle start, for the accounts the provider
             * publishes nothing for.
             *
             * Applied AFTER the resolver and never instead of it, so there is
             * one reading of the provider's answer and this can only act on
             * what that reading concluded. `SupplierCycleFallback` owns which
             * refusals qualify; the short version is that "the provider says
             * there is no cycle" qualifies and "we could not find out" does
             * not.
             */
            $billingPeriod = $this->applySupplierFallback($billingPeriod, $input);

            $entry->billing_period_month = $billingPeriod->month;
            $entry->billing_period_state = $billingPeriod->state;
            $entry->billing_cycle_next_boundary_on = $billingPeriod->nextBoundaryOn;
            /*
             * HOW this cycle was decided. `provider_cycle` when the evidence
             * resolved, null when it did not — an unresolved row has no cycle
             * and cannot claim anybody decided one. A later manual correction
             * writes `manual` here, which is what stops a subsequent automatic
             * suggestion from silently overwriting a human's answer.
             */
            $entry->billing_period_source = $billingPeriod->source;
            /*
             * The client's note, but only when the server found no evidence of
             * its own — and only from the allow-list.
             *
             * Real evidence always wins: a note beside a resolved cycle, or
             * beside any other refusal, says nothing worth keeping. The
             * allow-list is what stops a browser extension writing a resolver
             * reason, which would let a client state the conclusion instead of
             * reporting what it saw.
             */
            $entry->billing_period_reason = $billingPeriod->reason === BillingCycle::REASON_EVIDENCE_ABSENT
                ? (ProviderCycleNote::accept($input['provider_current_cycle_note'] ?? null)
                    ?? $billingPeriod->reason)
                : $billingPeriod->reason;

            /*
             * The payment-attempt anchors are no longer written.
             *
             * They describe the withdrawn rule — the oldest failure after the
             * last success — and the cycle is now read from the provider
             * directly. The COLUMNS stay for the rows that already carry them:
             * a historical row's evidence is still its evidence, and rewriting
             * or clearing it would be a mass write over financial history.
             */

            // The selected account's own billing day, as the provider stated it
            // on the same response the cycle came from. Diagnostic evidence
            // only: it composes nothing now, and it can never make an otherwise
            // valid cycle unresolved.
            $entry->billing_day_of_month = BillingDueDate::day(
                is_array($input['provider_current_cycle'] ?? null)
                    ? ($input['provider_current_cycle']['billingDayOfMonth'] ?? null)
                    : null,
            );

            /*
             * تاريخ الاستحقاق — the cycle's own start date, stored as stated.
             *
             * No longer composed from a month and a day number. The provider
             * publishes the cycle start, so there is no arithmetic to get wrong
             * and no day-ceiling to apply: a composition from `Y-m` + day is
             * what `BillingDueDate::PROVIDER_MAX_DAY` guards, and this is not
             * one. Unresolved means no due date — never the 1st, never today.
             */
            $entry->billing_due_date = $billingPeriod->startsOn;
            $entry->operation_type = $operationType;
            /*
             * The Starlink login the capture was made from — audit identity,
             * and for a standalone account often the only identifier that
             * exists anywhere. Deliberately NOT written to `billing_account`:
             * an audit identity is not a financial grouping, and conflating
             * them would make the ledger claim a mailbox that does not exist.
             */
            $entry->provider_login_snapshot = $this->providerLogin($input);
            $entry->due_date = $period->dueDate;
            $entry->provider_currency = $this->currency($input['provider_currency'] ?? null);
            $entry->provider_amount = isset($input['provider_amount']) ? (string) $input['provider_amount'] : null;
            $entry->provider_subject_id = $this->short($input['provider_subject_id'] ?? null, 64);
            $entry->provider_billing_email = $this->short($input['provider_billing_email'] ?? null, 190);
            /*
             * The VERIFIED payment identity, preferred over anything a client
             * merely asserted.
             *
             * The resolver only produces these past the public-id and
             * `Captured` gates, so this is the exact key a later enrichment
             * would join on. The loose request fields remain accepted for a
             * caller that has no attribution block at all.
             */
            $entry->provider_payment_public_id = $attribution->paymentPublicId
                ?? $this->short($input['provider_payment_public_id'] ?? null, 64);
            $entry->provider_processor_charge_id = $this->short($input['provider_processor_charge_id'] ?? null, 128);
            $entry->provider_paid_at = ProviderBillingBusinessTime::forStorage(
                $attribution->paidAt ?? ProviderTimestamp::parse($input['provider_paid_at'] ?? null),
            );
            /*
             * Trimmed, bounded, and stored as text — never interpreted.
             *
             * It reaches a spreadsheet cell, an HTML table and an audit trail,
             * so each of those neutralises it on the way out:
             * `SpreadsheetSafeCell` for the export, React's escaping for the
             * page, and the audit metadata below carries only its LENGTH.
             */
            $entry->supplier_note = $this->note($input['supplier_note'] ?? null);
            $entry->match_state = $state;
            $entry->invoice_attribution_state = $attribution->state;
            $entry->invoice_attribution_note = $attribution->note === '' ? null : $attribution->note;

            /*
             * The due date becomes the INVOICE's own.
             *
             * It arrived from the client as the account's `nextDueDate` — the
             * invoice coming NEXT, which is the one invoice a payment provably
             * did not settle. Once Starlink has said exactly which invoice was
             * paid, that guess is replaced by the fact.
             *
             * Only when the attribution is exact. A `pending`, `conflict` or
             * `unavailable` row keeps the date it was sent, because moving it on
             * anything less than certainty would replace one guess with another.
             *
             * This does NOT decide which day the payment belongs to — that is
             * `paid_on` above. An invoice due in April settled on 9 September
             * sits on the 9 September supplier invoice and still shows April as
             * its due date; the two answer different questions and the earlier
             * design conflated them.
             *
             * The window `ProviderBillingPeriod` applies to the client's date
             * deliberately does not apply here: a provider fact about a
             * genuinely old invoice is exactly what a suspended account
             * produces.
             */
            $dueDates = array_values(array_unique(array_filter(
                array_column($attribution->invoices, 'invoice_due_at'),
                fn (?string $d): bool => $d !== null,
            )));
            sort($dueDates);

            if ($dueDates !== []) {
                // The earliest when a payment settled several. The column holds
                // one date and these are all real ones; the full set is on the
                // child rows, which is where any consumer that cares reads it.
                $entry->due_date = $dueDates[0];
            }

            $entry->recorded_by_user_id = $actor->id;
            /*
             * When LEVANT accepted the record. Audit metadata, and deliberately
             * NOT what the row is filed by: a payment typed in the next morning
             * belongs to the day the provider took it, which is `paid_on`.
             */
            $entry->recorded_at = now();

            try {
                $entry->save();
            } catch (QueryException $e) {
                /*
                 * The race the read above cannot close: a concurrent retry
                 * committed between the check and here. The unique index is what
                 * actually prevents the second cost; this turns its violation
                 * back into the same answer the fast path gives.
                 */
                $won = $this->ownSubmission($actor, (string) $input['submission_uuid']);
                if ($won === null) {
                    throw $e;
                }

                return new ProviderBillingCapture($won, replayed: true);
            }

            /*
             * Inside the same transaction as the payment, and after it — the
             * child rows need the parent's id.
             *
             * A payment that committed without its attribution would read as
             * `attributed` with no invoices, a state no consumer is written to
             * expect.
             */
            foreach ($attribution->invoices as $invoice) {
                $row = new ProviderBillingEntryInvoice;
                $row->provider_billing_entry_id = $entry->id;
                foreach ($invoice as $column => $value) {
                    $row->{$column} = $value;
                }
                $row->save();
            }

            $this->audit->success('accounts', 'provider_billing.entry.recorded', $actor, [
                // Deliberately no provider session, no processor charge id, no
                // customer name/email/phone. What an investigation needs is
                // which entry, for which ACC and period, at what amount, in what
                // state — and nothing that would be a credential if it leaked.
                'entry_public_id' => $entry->public_id,
                'acc' => $acc,
                'billing_account' => $mailbox,
                'billing_month' => $period->month,
                'amount_usd' => $entry->amount_usd,
                'match_state' => $state,
                'matched_account_id' => $account?->id,
                /*
                 * Whether a note was left, and how long it was — not the note.
                 *
                 * The audit trail is read by people investigating money, and a
                 * free-text field the supplier controls does not belong in it:
                 * it is the one value on this row that could carry a newline,
                 * an escape sequence or somebody's private remark.
                 */
                'supplier_note_length' => $entry->supplier_note === null ? 0 : mb_strlen($entry->supplier_note),
                // The attribution outcome and how many invoices it attached.
                // A `conflict` is the row somebody has to look at, and this is
                // where it becomes visible without reading the table.
                'invoice_attribution_state' => $attribution->state,
                'invoice_count' => count($attribution->invoices),
                /*
                 * HOW the cycle was decided, and what it was decided to be.
                 *
                 * The row carries both, but an audit that names neither cannot
                 * answer the one question a supplier fallback raises: whether a
                 * period was verified from the provider or CHOSEN by the
                 * external party who was also being paid. The actor is already
                 * on the event; these two make the claim complete.
                 */
                'billing_period_source' => $entry->billing_period_source,
                'billing_cycle_start' => $entry->billing_due_date?->toDateString(),
            ]);

            return new ProviderBillingCapture($entry, replayed: false);
        });
    }

    /**
     * The cycle after the supplier's fallback has had its say.
     *
     * Three outcomes, and each is a decision worth stating:
     *
     * 1. The provider published a cycle and the client ALSO sent a manual
     *    start — refused. Not ignored: a client that believes it set the
     *    period while the row says otherwise has learned the wrong contract,
     *    and silence is how that happens. The provider wins, and the caller is
     *    told their assertion was not accepted.
     * 2. The evidence qualifies and a usable date was sent — the supplier's
     *    cycle stands, with its own provenance.
     * 3. The evidence does not qualify — also refused, and this was the harder
     *    one to get right. The first version IGNORED the date here and recorded
     *    the money with no month, which is the same silent divergence case 1
     *    exists to prevent: a client that sent a date and got a 201 believes it
     *    filed the payment under August while the row carries no period at all.
     *    Refusing is not "losing a payment" — the supplier retries without the
     *    assertion and the money lands exactly as it does today.
     *
     * An ABSENT date is none of these. It returns the resolver's verdict
     * untouched, which is what keeps an older client working and is why the
     * field is optional at the API rather than required.
     *
     * @param  array<string,mixed>  $input
     *
     * @throws InvalidArgumentException ERR_SUPPLIER_CYCLE_REFUSED
     */
    private function applySupplierFallback(BillingCycle $cycle, array $input): BillingCycle
    {
        $chosen = SupplierCycleFallback::chosenStart($input['supplier_cycle_start'] ?? null);

        /*
         * Nothing was asserted, so there is nothing to refuse. This is the
         * compatibility path: an older extension, or an operator who has not
         * chosen yet, still records the money and keeps the fail-closed
         * unresolved row.
         */
        if ($chosen === null) {
            return $cycle;
        }

        if ($cycle->isResolved()) {
            throw new InvalidArgumentException(self::ERR_SUPPLIER_CYCLE_REFUSED);
        }

        if (! SupplierCycleFallback::isEligible($cycle, $input['provider_current_cycle_note'] ?? null)) {
            throw new InvalidArgumentException(self::ERR_SUPPLIER_CYCLE_REFUSED);
        }

        return BillingCycle::supplierFallback($chosen);
    }

    /**
     * This caller's own entry for a submission key, or null.
     *
     * Scoped to the actor, not just the key. A submission uuid is a HANDLE, and
     * a handle must not become an oracle — the rule
     * `BillingReservationController::reservationFor()` already states for a
     * reservation public id. Unscoped, presenting somebody else's key returned
     * their entry, which meant their amount, month and match state.
     *
     * A v4 uuid is not guessable, so this was hardening rather than an open
     * door. It is also one `where`, which is the whole argument for doing it.
     *
     * Returning null for a foreign key is deliberate: the caller falls through
     * to the insert, hits the unique index, and gets the ordinary
     * `internal_error` — never a hint that the key belongs to somebody.
     */
    private function ownSubmission(User $actor, string $submissionUuid): ?ProviderBillingEntry
    {
        return ProviderBillingEntry::query()
            ->where('submission_uuid', $submissionUuid)
            ->where('recorded_by_user_id', $actor->id)
            ->first();
    }

    /**
     * A second entry for the same ACC and month must be deliberate.
     *
     * Not a unique index: adjustments, re-bills and split payments are all
     * legitimate second entries, and a constraint would forbid the business
     * rather than the mistake. The refusal is what makes it a decision.
     *
     * ## Bounded to the caller's own mailboxes
     *
     * The probe used to ask "has ANYBODY recorded this ACC this month?", which
     * turned a convenience into a cross-supplier oracle: type another mailbox's
     * account number, get a 409, learn that somebody else has already paid it.
     *
     * The horizon is the caller's whole mailbox SET rather than the single
     * mailbox being captured, because the mistake this guards against is one
     * person recording one payment twice — and a person holding two mailboxes
     * can make it across both.
     *
     * @param  list<string>  $ownMailboxes
     *
     * @throws InvalidArgumentException ERR_DUPLICATE
     */
    private function refuseUnacknowledgedDuplicate(
        string $acc,
        string $month,
        array $ownMailboxes,
        bool $acknowledged,
    ): void {
        if ($acknowledged || $ownMailboxes === []) {
            return;
        }

        $exists = ProviderBillingEntry::query()
            ->current()
            ->whereIn('billing_account', $ownMailboxes)
            ->where('acc_snapshot', $acc)
            ->where('billing_month', $month)
            ->exists();

        if ($exists) {
            throw new InvalidArgumentException(self::ERR_DUPLICATE);
        }
    }

    /**
     * Whether an account's mailbox is the one being captured.
     *
     * Compared through the parser, so `bg-6` on the account and `bg.6` from the
     * assignment are the same mailbox. The column has never had a parser and
     * holds both spellings — treating them as different would report a mismatch
     * on most of the estate.
     */
    private function sameMailbox(?string $accountMailbox, string $captured): bool
    {
        $parsed = BillingAccountKey::tryParse($accountMailbox);

        return $parsed !== null && $parsed->value === $captured;
    }

    /**
     * The supplier's note, trimmed to nothing or to a bounded string.
     *
     * A whitespace-only note is no note: storing `"   "` would put an empty row
     * in the workspace's note column and read as "they said something".
     */
    /**
     * Which operation this row records, decided by the MODE and not by the client.
     *
     * A mailbox capture is always `billing_account` — the server knows, and a
     * client that sent something else is describing a different workflow than
     * the one it is in, so it is refused rather than quietly overridden. A
     * direct capture must state one of the two direct operations: nothing else
     * in the system knows what the payment was for, and defaulting would put a
     * guess into financial history.
     */
    private function operationType(?string $mailbox, array $input): string
    {
        $claimed = $input['operation_type'] ?? null;

        if ($mailbox !== null) {
            if ($claimed !== null && $claimed !== ProviderBillingEntry::OPERATION_BILLING_ACCOUNT) {
                throw new InvalidArgumentException(self::ERR_OPERATION_TYPE);
            }

            return ProviderBillingEntry::OPERATION_BILLING_ACCOUNT;
        }

        if (! is_string($claimed) || ! in_array($claimed, ProviderBillingEntry::DIRECT_OPERATIONS, true)) {
            throw new InvalidArgumentException(self::ERR_OPERATION_TYPE);
        }

        return $claimed;
    }

    private function providerLogin(array $input): ?string
    {
        $raw = $input['provider_billing_email'] ?? null;
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 255);
    }

    private function note(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, 1000);
    }

    private function currency(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^[A-Za-z]{3}$/', $raw) !== 1) {
            return null;
        }

        return strtoupper($raw);
    }

    /** Provider metadata is evidence, so it is stored as-is — bounded, never trusted. */
    private function short(mixed $raw, int $max): ?string
    {
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return $trimmed === '' ? null : mb_substr($trimmed, 0, $max);
    }
}
