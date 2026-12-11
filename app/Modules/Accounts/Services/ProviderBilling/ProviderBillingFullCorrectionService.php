<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\ProviderCycleDate;
use App\Modules\Accounts\ValueObjects\UsdAmount;
use App\Platform\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Correcting a Provider Billing row's BUSINESS fields by hand.
 *
 * ## Why this exists beside the amount correction
 *
 * `ProviderBillingCorrectionService` restates an amount. Its docblock used to
 * say "the amount and the reason, nothing else, ever", and that was the right
 * boundary for what it did — but the owner's requirement is that a wrong
 * business record be fully correctable, and a design that permanently declines
 * the hard half does not deliver it. That boundary is superseded here, not
 * quietly widened there: the amount path keeps its shape, its callers and its
 * settlement behaviour untouched.
 *
 * ## Who may use it
 *
 * `provider-billing.correct-full` AND an unrestricted view scope AND fresh 2FA.
 * Typing an ACC or a payment day by hand restates which payment a row IS, and
 * that belongs to the people who review the supplier rather than to the
 * supplier.
 *
 * The key is EXPLICIT_ONLY and held by name. This said "no new permission key"
 * while the rule was `.correct` plus the scope — a shorthand that made "may see
 * every mailbox" confer "may rewrite which payment this row is". See
 * `ProviderBillingAuthorizer::mayCorrectFully()`.
 *
 * ## What it will not touch
 *
 * Values owned by another bounded context are read-only here. `ameen_code` and
 * the resolved business number live on `starlink_accounts`, and editing them
 * through a billing row would turn a financial correction into a silent
 * master-data mutation. Ids, `recorded_by_user_id`, `submission_uuid`, audit
 * timestamps and the supersession markers are not business fields at all.
 *
 * Every writable field is named explicitly and written through `forceFill` with
 * an explicit set. There is no mass assignment, and nothing becomes writable by
 * being absent from a deny-list.
 *
 * ## Coupled facts move together or not at all
 *
 * Three pairs are single facts spread over two columns, and the API never
 * exposes either half alone:
 *
 *     paid_on            ->  billing_month is always its `Y-m`
 *     cycle start        ->  billing_period_month is always its `Y-m`
 *     a manual cycle     ->  source becomes `manual`, boundary becomes null
 *
 * The last one matters: a boundary is the provider's proof that a cycle was
 * CURRENT. A human typing a cycle start has proved no such thing, so keeping a
 * stale boundary beside it would leave the row claiming evidence nobody has.
 */
final readonly class ProviderBillingFullCorrectionService
{
    /** The row is superseded or removed. */
    public const ERR_NOT_CURRENT = 'state_conflict';

    /** The row's identity moved while this correction was being prepared. */
    public const ERR_IDENTITY_MOVED = 'state_conflict';

    /** A day this correction would move money onto or off is already settled. */
    public const ERR_DAY_SETTLED = 'settlement_conflict';

    /** Nothing was actually different. */
    public const ERR_NO_CHANGES = 'validation_error';

    /**
     * A submitted value is not a usable one.
     *
     * This exists because the first version of this service SILENTLY DROPPED
     * anything it could not parse, and that is the worst possible behaviour on
     * a financial edit: `banana` in the mailbox field parsed to null and was
     * then written as "the operator deliberately cleared the mailbox", while an
     * unparseable date simply vanished from the request and let every other
     * edit in the same submission succeed. A typo became a different, confident
     * instruction. The whole correction is refused instead.
     */
    public const ERR_INVALID_VALUE = 'validation_error';

    /**
     * A mailbox row and a direct row are different workflows, not two spellings.
     *
     * The capture path decides the operation from the MODE and refuses a client
     * that claims otherwise — a mailbox capture is always `billing_account`, a
     * direct capture must name one of the two direct operations. Full
     * correction edits the two columns independently, so it can compose a row
     * the capture path could never produce.
     *
     * That is not merely untidy: `ProviderBillingAccountNumberResolver` reads
     * `operation_type` to decide whether the provider login may name a device
     * at all, so `bg.9` beside `new_activation` changes what الرقم shows on the
     * screen people reconcile invoices on.
     */
    public const ERR_OPERATION_MISMATCH = 'validation_error';

    /** The one spelling of a day this form can produce, and the only one accepted. */
    private const CALENDAR_DAY = '/^\d{4}-\d{2}-\d{2}$/';

    /** A complete instant, and the offset it is stated in. No bare timestamps. */
    private const ISO_INSTANT = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    /**
     * The business fields a correction may write.
     *
     * `billing_month` and `billing_period_month` are absent on purpose: they are
     * derived from `paid_on` and the cycle start, never sent.
     *
     * @var list<string>
     */
    public const CORRECTABLE = [
        'acc',
        'billing_account',
        'operation_type',
        'amount_usd',
        'supplier_note',
        'recorded_at',
        'paid_on',
        'due_date',
        'billing_cycle_start',
    ];

    public function __construct(
        private AuditLogger $audit,
        private ProviderBillingDaySettlementService $settlements,
    ) {}

    /**
     * Apply a correction to one row's business fields.
     *
     * @param  array<string,mixed>  $changes  a subset of CORRECTABLE, already shape-validated
     *
     * @throws InvalidArgumentException ERR_NOT_CURRENT | ERR_IDENTITY_MOVED | ERR_DAY_SETTLED | ERR_NO_CHANGES
     */
    public function correct(
        User $actor,
        ProviderBillingEntry $entry,
        array $changes,
        string $reason,
    ): ProviderBillingEntry {
        /*
         * The identity this correction was PREPARED against.
         *
         * Captured before the lock so it can be compared with what the lock
         * finds. A correction is composed against a specific row on somebody's
         * screen; if the ACC or the mailbox moved in between, the operator was
         * looking at a different payment than the one about to be written.
         */
        $preparedAcc = $entry->acc_snapshot;
        $preparedMailbox = $entry->billing_account;

        return DB::transaction(function () use ($actor, $entry, $changes, $reason, $preparedAcc, $preparedMailbox): ProviderBillingEntry {
            $locked = ProviderBillingEntry::query()
                ->whereKey($entry->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->isCurrent()) {
                throw new InvalidArgumentException(self::ERR_NOT_CURRENT);
            }

            /*
             * The concurrency case that became real once these fields became
             * writable: two corrections in flight, the first moving the ACC or
             * the mailbox, the second composed against the old one. No version
             * column — comparing the identity the operator saw is enough.
             */
            if ($locked->acc_snapshot !== $preparedAcc || $locked->billing_account !== $preparedMailbox) {
                throw new InvalidArgumentException(self::ERR_IDENTITY_MOVED);
            }

            $before = self::businessState($locked);
            $writes = $this->writesFor($locked, $changes);
            $writes = self::withRederivedIdentity($locked, $writes);
            $writes = self::withEvidenceInvalidated($locked, $writes, $changes);

            if ($writes === []) {
                throw new InvalidArgumentException(self::ERR_NO_CHANGES);
            }

            self::refuseImpossibleOperation($locked, $writes);

            /*
             * The settled-day guard. No accounting is invented: a move onto or
             * off a day an administrator has declared paid to the supplier is
             * REFUSED, and the operator reverts the settlement, corrects, and
             * settles again. Checked against both days, because either side
             * being settled makes the move a restatement of a declared total.
             */
            if (array_key_exists('paid_on', $writes)) {
                $this->refuseIfSettled($locked->paid_on?->toDateString());
                $this->refuseIfSettled($writes['paid_on']);
            }

            $locked->forceFill($writes)->save();

            $after = self::businessState($locked);

            $this->audit->success('accounts', 'provider_billing.entry.fully_corrected', $actor, [
                'entry_public_id' => $locked->public_id,
                // Both sides carry the same keys, so every field named below can
                // be reconstructed from this one entry. Updating in place means
                // it is the only record the values ever moved.
                'before' => $before,
                'after' => $after,
                'changed_fields' => array_keys(array_diff_assoc(
                    array_map(self::scalar(...), $after),
                    array_map(self::scalar(...), $before),
                )),
                'reason' => $reason,
            ]);

            return $locked;
        });
    }

    /**
     * Turn a validated change set into the columns to write.
     *
     * Only fields that genuinely differ are written, so a form that posts every
     * field does not record eight "changes" when the operator edited one.
     *
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    private function writesFor(ProviderBillingEntry $entry, array $changes): array
    {
        $writes = [];

        if (array_key_exists('acc', $changes)) {
            $acc = AccountIdentifier::normalize((string) $changes['acc']);
            if ($acc === null) {
                throw new InvalidArgumentException(self::ERR_INVALID_VALUE);
            }
            if ($acc !== $entry->acc_snapshot) {
                $writes['acc_snapshot'] = $acc;
            }
        }

        if (array_key_exists('billing_account', $changes)) {
            $raw = $changes['billing_account'];
            $blank = $raw === null || (is_string($raw) && trim($raw) === '');

            if ($blank) {
                // A deliberate clear. A direct capture legitimately has no
                // mailbox, so this is a real value rather than an omission.
                $mailbox = null;
            } else {
                /*
                 * Parsed rather than taken as text, so `bg-6` and `bg.6` are one
                 * mailbox exactly as on the capture path — and REFUSED when it
                 * does not parse. Reading an unparseable mailbox as null would
                 * turn a typo into "clear the mailbox", which is a different
                 * instruction and a financial one.
                 */
                $mailbox = BillingAccountKey::tryParse((string) $raw)?->value;
                if ($mailbox === null) {
                    throw new InvalidArgumentException(self::ERR_INVALID_VALUE);
                }
            }

            if ($mailbox !== $entry->billing_account) {
                $writes['billing_account'] = $mailbox;
            }
        }

        foreach (['operation_type', 'supplier_note'] as $plain) {
            if (array_key_exists($plain, $changes)) {
                $value = $changes[$plain];
                // Blank means null DELIBERATELY for both: an operation nobody
                // has classified, and a note nobody typed. A whitespace-only
                // note would otherwise render as a note somebody cleared.
                $value = $value === null || (is_string($value) && trim($value) === '')
                    ? null
                    : $value;
                if ($value !== $entry->{$plain}) {
                    $writes[$plain] = $value;
                }
            }
        }

        if (array_key_exists('amount_usd', $changes)) {
            // The whole-dollar contract, stated once in the value object and
            // applied here exactly as the capture path applies it.
            $amount = UsdAmount::parse((string) $changes['amount_usd'])->forStorage();
            if ($amount !== $entry->amount_usd) {
                $writes['amount_usd'] = $amount;
            }
        }

        if (array_key_exists('recorded_at', $changes)) {
            /*
             * Parsed at the boundary rather than handed to the datetime cast
             * raw. An unparseable string would otherwise reach Carbon and
             * either throw deep inside the save or land as something nobody
             * typed, on a column that is one of the manager's eleven.
             */
            $recordedAt = self::instant($changes['recorded_at']);
            if ($recordedAt === null) {
                throw new InvalidArgumentException(self::ERR_INVALID_VALUE);
            }
            // The same INSTANT is no change, whatever offset it was written
            // in: the ledger presents it on the business calendar (+03:00)
            // and the column stores it in the application's zone.
            if ($entry->recorded_at === null || ! $recordedAt->equalTo($entry->recorded_at)) {
                $writes['recorded_at'] = ProviderBillingBusinessTime::forStorage($recordedAt);
            }
        }

        if (array_key_exists('due_date', $changes)) {
            $due = self::calendarDate($changes['due_date']);
            if ($due->toDateString() !== $entry->due_date?->toDateString()) {
                $writes['due_date'] = $due;
            }
        }

        /*
         * `paid_on` and `billing_month` are ONE fact. The month is always `Y-m`
         * of the day, so it is derived here and never accepted — the invariant
         * the 2026-09-08 refile migration established cannot be broken by a
         * form that posts them separately.
         */
        if (array_key_exists('paid_on', $changes)) {
            $paidOn = self::calendarDate($changes['paid_on']);
            if ($paidOn->toDateString() !== $entry->paid_on?->toDateString()) {
                $writes['paid_on'] = $paidOn->toDateString();
                $writes['billing_month'] = $paidOn->format('Y-m');
            }
        }

        /*
         * A MANUAL cycle. The month is derived from the start date, the
         * provenance becomes `manual` — which is what stops a later provider
         * observation overwriting it — and the boundary is cleared, because a
         * boundary is the provider's proof that a cycle was current and a human
         * typing a date has proved nothing of the kind.
         */
        if (array_key_exists('billing_cycle_start', $changes)) {
            $start = self::calendarDate($changes['billing_cycle_start']);
            if ($start->toDateString() !== $entry->billing_due_date?->toDateString()) {
                $writes['billing_due_date'] = $start;
                $writes['billing_period_month'] = $start->format('Y-m');
                $writes['billing_period_state'] = BillingCycle::RESOLVED;
                $writes['billing_period_reason'] = null;
                $writes['billing_period_source'] = BillingCycle::SOURCE_MANUAL;
                $writes['billing_cycle_next_boundary_on'] = null;
            }
        }

        return $writes;
    }

    /**
     * Moving the ACC retires the evidence that was proved against the old one.
     *
     * ## The cycle
     *
     * A current cycle is resolved against a SPECIFIC account: the resolver
     * matches the provider's echoed `customerAccountId` to the row's ACC, and
     * refuses when they differ. So `Aug 28 -> Sep 28, proven for ACC-A` says
     * nothing whatever about ACC-B. Re-deriving the account link while leaving
     * the cycle in place would produce a row that names one device and states
     * another device's billing period as fact.
     *
     * It is retired rather than recomputed, because this server cannot read
     * Starlink: only a logged-in supplier session can. The row falls back into
     * Needs Review with `cycle_evidence_absent`, which is the state the capture
     * path itself produces when no cycle is available, and the extension's
     * recheck resolves it exactly as it resolves any other unresolved row.
     * `billing_day_of_month` goes with it — that is the OLD account's own
     * billing day, snapshotted from its provider document.
     *
     * A cycle start typed in the SAME correction wins: the operator moved the
     * ACC and stated the cycle in one act, so there is nothing stale to retire.
     *
     * This retires a MANUAL cycle too. Decision 8 protects a human's answer
     * from a later machine observation, and this is neither — it is the same
     * human, in the same request, changing which device the row is about.
     * Keeping their old date would be the silent write Decision 8 forbids, and
     * unresolved is a refusal to guess rather than a rival answer.
     *
     * ## The invoices
     *
     * `account_number_snapshot` is what Starlink said the invoice belonged to,
     * and the capture path already treats a mismatch against the captured ACC
     * as `conflict` — attaching nothing, because presenting the half that
     * agreed would make a disputed attribution look partial. An ACC correction
     * creates that same contradiction after the fact, so it reaches the same
     * state through the same vocabulary.
     *
     * The invoice rows are KEPT. They are provider evidence, and a conflict is
     * a reason to show them beside the disagreement rather than to delete them.
     *
     * Only an invoice that NAMES an account can contradict one. A child with a
     * null snapshot is silent, and silence is not a contradiction.
     *
     * @param  array<string,mixed>  $writes
     * @param  array<string,mixed>  $changes
     * @return array<string,mixed>
     */
    private static function withEvidenceInvalidated(
        ProviderBillingEntry $entry,
        array $writes,
        array $changes,
    ): array {
        if (! array_key_exists('acc_snapshot', $writes)) {
            return $writes;
        }

        $acc = (string) $writes['acc_snapshot'];

        if (! array_key_exists('billing_cycle_start', $changes)) {
            $writes['billing_period_month'] = null;
            $writes['billing_due_date'] = null;
            $writes['billing_cycle_next_boundary_on'] = null;
            $writes['billing_period_state'] = BillingCycle::UNRESOLVED;
            $writes['billing_period_reason'] = BillingCycle::REASON_EVIDENCE_ABSENT;
            $writes['billing_period_source'] = null;
            $writes['billing_day_of_month'] = null;
        }

        $contradicted = $entry->invoices()
            ->whereNotNull('account_number_snapshot')
            ->where('account_number_snapshot', '!=', $acc)
            ->exists();

        if ($contradicted) {
            $writes['invoice_attribution_state'] = ProviderBillingEntry::ATTRIBUTION_CONFLICT;
            $writes['invoice_attribution_note'] = InvoiceAttribution::NOTE_FOREIGN_INVOICE;

            return $writes;
        }

        /*
         * The correction of a correction.
         *
         * An ACC typed wrongly and then fixed would otherwise leave the row
         * with a right ACC, right invoices, and a `conflict` nothing
         * contradicts — stuck in Needs Review with no readable reason, which is
         * the exact failure the queue exists to prevent.
         *
         * Reversed narrowly, and only for conflicts THIS path created: the
         * state and the note must both match what it writes. A conflict the
         * resolver raised means the provider's own payment and invoice
         * documents disagreed, and no amount of ACC editing makes that untrue —
         * clearing it here would launder a provider contradiction into a clean
         * row. The attribution resolver is not re-run and no attribution is
         * invented; this only withdraws a claim made from this side.
         *
         * The restored note follows the resolver's own vocabulary: a stored
         * invoice that never stated an account is a caveat worth keeping, and
         * it is the same sentence a fresh capture would have written.
         */
        $selfInflicted = $entry->invoice_attribution_state === ProviderBillingEntry::ATTRIBUTION_CONFLICT
            && $entry->invoice_attribution_note === InvoiceAttribution::NOTE_FOREIGN_INVOICE
            && $entry->invoices()->exists();

        if ($selfInflicted) {
            $silent = $entry->invoices()->whereNull('account_number_snapshot')->exists();

            $writes['invoice_attribution_state'] = ProviderBillingEntry::ATTRIBUTION_ATTRIBUTED;
            $writes['invoice_attribution_note'] = $silent ? InvoiceAttribution::NOTE_ACC_NOT_STATED : null;
        }

        return $writes;
    }

    /**
     * A row may not claim a workflow its own columns contradict.
     *
     * Checked on the FINAL values rather than on the submitted ones, so it
     * cannot be walked around by correcting one column now and the other in a
     * second request — the row after this write is what has to make sense.
     *
     * `null` is allowed and is not a loophole: rows captured before the
     * classification existed carry it, and forcing a guess onto them would put
     * invented history into the column the reconciliation reads.
     *
     * @param  array<string,mixed>  $writes
     *
     * @throws InvalidArgumentException ERR_OPERATION_MISMATCH
     */
    private static function refuseImpossibleOperation(ProviderBillingEntry $entry, array $writes): void
    {
        $mailbox = array_key_exists('billing_account', $writes)
            ? $writes['billing_account']
            : $entry->billing_account;

        $operation = array_key_exists('operation_type', $writes)
            ? $writes['operation_type']
            : $entry->operation_type;

        if ($operation === null) {
            return;
        }

        $isMailboxOperation = $operation === ProviderBillingEntry::OPERATION_BILLING_ACCOUNT;

        if (($mailbox !== null) !== $isMailboxOperation) {
            throw new InvalidArgumentException(self::ERR_OPERATION_MISMATCH);
        }
    }

    /**
     * A calendar day a person typed, in exactly one spelling.
     *
     * ## Why this is NOT `ProviderCycleDate`
     *
     * That reader is correct for Starlink and stays as it is: the provider
     * sends `2026-08-28T00:00:00`, so it accepts a suffix after the day. This
     * field is a text box on an internal form, and a boundary that accepts
     * more spellings than the form can produce is a boundary that accepts
     * something nobody meant to type.
     *
     * The SPA prefills these from `toDateString()`, so `YYYY-MM-DD` is the
     * ONLY shape a legitimate round trip produces.
     *
     * ## The round trip is the calendar check
     *
     * `createFromFormat('Y-m-d', '2026-02-31')` silently returns 3 March — a
     * date the operator did not type, on a financial row. Re-rendering and
     * comparing is what refuses it.
     *
     * @throws InvalidArgumentException ERR_INVALID_VALUE
     */
    private static function calendarDate(mixed $raw): CarbonImmutable
    {
        if (! is_string($raw) || preg_match(self::CALENDAR_DAY, $raw) !== 1) {
            throw new InvalidArgumentException(self::ERR_INVALID_VALUE);
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $raw, 'UTC');

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $raw) {
            throw new InvalidArgumentException(self::ERR_INVALID_VALUE);
        }

        return $date;
    }

    /**
     * An instant, stated completely — including which offset it is stated in.
     *
     * ## `Carbon::parse` is the opposite of strict
     *
     * It is built to be forgiving: `tomorrow`, `next friday` and `+3 days` all
     * parse, and a bare `2026-08-30 21:10:45` parses against whatever timezone
     * the PHP process happens to run in. Both are wrong here. A relative
     * expression makes the stored instant depend on when the request was
     * handled, and an offset-less timestamp makes it depend on where the server
     * is — on the column a manager reconciles the supplier invoice against.
     *
     * So the SHAPE is decided by the pattern, not by the parser, and an
     * explicit `Z` or `±HH:MM` is required. The SPA already sends one: the wire
     * is `toIso8601String()`.
     *
     * The re-render then catches what a pattern cannot — `2026-02-31T00:00:00Z`
     * and `2026-08-30T25:00:00Z` both match the shape and both roll over into a
     * different instant.
     */
    private static function instant(mixed $raw): ?CarbonImmutable
    {
        if (! is_string($raw) || preg_match(self::ISO_INSTANT, $raw, $parts) !== 1) {
            return null;
        }

        try {
            $at = CarbonImmutable::parse($raw);
        } catch (Throwable) {
            return null;
        }

        // Rendered back in the offset the CALLER stated, so a rollover shows up
        // as a different day or hour than the one they typed.
        $stated = $at->setTimezone($parts[4] === 'Z' ? 'UTC' : $parts[4])->format('Y-m-d\TH:i:s');

        return $stated === $parts[1].'T'.$parts[2] ? $at : null;
    }

    /**
     * Re-derive the row's link to the estate after its identity changed.
     *
     * ## Why this is not master-data editing
     *
     * All three are SNAPSHOTS on the Provider Billing row, written by the
     * capture path from one exact-match decision. Nothing in
     * `starlink_accounts` is touched; what is recomputed is this row's own
     * answer to "which account does this ACC name, and does that account agree
     * about the mailbox".
     *
     * ## Why it has to happen
     *
     * `ProviderBillingAccountNumberResolver` prefers the STORED
     * `starlink_account_id` over a live match. Correct an ACC from device A to
     * device B and, without this, الرقم keeps showing A's business number
     * against B's payment — a stale link that reads as a confident answer. The
     * same decision, from the same inputs, as the capture path.
     *
     * @param  array<string,mixed>  $writes
     * @return array<string,mixed>
     */
    private static function withRederivedIdentity(ProviderBillingEntry $entry, array $writes): array
    {
        if (! array_key_exists('acc_snapshot', $writes) && ! array_key_exists('billing_account', $writes)) {
            return $writes;
        }

        $acc = $writes['acc_snapshot'] ?? $entry->acc_snapshot;
        $mailbox = array_key_exists('billing_account', $writes)
            ? $writes['billing_account']
            : $entry->billing_account;

        /*
         * Exact, and two matches count as none — the capture path's rule, for
         * the capture path's reason: `acc_number` is a provider reference a
         * transfer can move, so a second row carrying it is a data-integrity
         * fact rather than a reason to pick one.
         */
        $matches = StarlinkAccount::query()->where('acc_number', $acc)->limit(2)->get();
        $account = $matches->count() === 1 ? $matches->first() : null;

        $writes['starlink_account_id'] = $account?->id;
        $writes['account_billing_account_snapshot'] = $account?->billing_account;

        $accountMailbox = BillingAccountKey::tryParse($account?->billing_account)?->value;

        $writes['match_state'] = match (true) {
            $account === null => ProviderBillingEntry::UNMATCHED,
            // A direct capture has no mailbox for the account to disagree with.
            $mailbox === null => ProviderBillingEntry::MATCHED,
            $accountMailbox === $mailbox => ProviderBillingEntry::MATCHED,
            default => ProviderBillingEntry::MISMATCH,
        };

        return $writes;
    }

    /**
     * Refuse when a day carries a standing settlement.
     *
     * @throws InvalidArgumentException ERR_DAY_SETTLED
     */
    private function refuseIfSettled(?string $day): void
    {
        $date = $day === null ? null : ProviderCycleDate::read($day);
        if ($date === null) {
            return;
        }

        $settlement = $this->settlements->forDay($date);

        /*
         * A REVERTED settlement does not block. The row is kept rather than
         * deleted precisely so "never settled" and "settled, then corrected"
         * stay distinguishable, and only a STANDING declaration is a statement
         * about money that a date move would restate.
         */
        if ($settlement !== null && $settlement->reverted_at === null) {
            throw new InvalidArgumentException(self::ERR_DAY_SETTLED);
        }
    }

    /**
     * The business state of a row, as one shape for both audit sides.
     *
     * @return array<string,mixed>
     */
    private static function businessState(ProviderBillingEntry $entry): array
    {
        return [
            'acc' => $entry->acc_snapshot,
            'billing_account' => $entry->billing_account,
            'operation_type' => $entry->operation_type,
            'amount_usd' => $entry->amount_usd,
            'supplier_note' => $entry->supplier_note,
            'recorded_at' => $entry->recorded_at?->toIso8601String(),
            'paid_on' => $entry->paid_on?->toDateString(),
            'billing_month' => $entry->billing_month,
            'due_date' => $entry->due_date?->toDateString(),
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_month' => $entry->billing_period_month,
            'billing_period_state' => $entry->billing_period_state,
            /*
             * Both of these MOVE on a manual cycle correction — the reason is
             * cleared and the provider's boundary is dropped — so leaving them
             * out made `changed_fields` blind to two fields that really
             * changed, on the very edit that changes them.
             */
            'billing_period_reason' => $entry->billing_period_reason,
            'billing_cycle_next_boundary_on' => $entry->billing_cycle_next_boundary_on?->toDateString(),
            'billing_period_source' => $entry->billing_period_source,
            // The derived link, so an ACC correction's effect on it is visible.
            'match_state' => $entry->match_state,
            /*
             * Both move when the ACC moves: the old account's billing day is
             * retired with its cycle, and stored invoices naming a different
             * account turn the attribution into a conflict. A `changed_fields`
             * blind to them would name six moves and be able to reconstruct
             * four — the exact gap that was closed once already.
             */
            'billing_day_of_month' => $entry->billing_day_of_month,
            'invoice_attribution_state' => $entry->invoice_attribution_state,
            /*
             * The note moves with the state, in both directions, and it is the
             * only place the DIAGNOSTIC survives: a `changed_fields` naming the
             * state while dropping the sentence would record that attribution
             * changed and lose what it said before and after.
             */
            'invoice_attribution_note' => $entry->invoice_attribution_note,
        ];
    }

    /** Comparable for a diff: everything here is already a scalar or null. */
    private static function scalar(mixed $value): string
    {
        return $value === null ? "\0null" : (string) $value;
    }
}
