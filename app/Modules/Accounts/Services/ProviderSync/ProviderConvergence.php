<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\Services\ProviderServiceScheduleService;
use App\Modules\Accounts\Services\Plans\ProviderFixedPlanComparison;
use App\Modules\Accounts\Services\SmartImport\ActivationOwnedAccountFields;
use Carbon\CarbonImmutable;

/**
 * Does LEVANT's record of one account say what Starlink says, field by field?
 * The Extension's «متزامن», decided by Provider Sync's own code.
 *
 * ## One definition
 *
 * The panel used to decide «متزامن» in the browser from two comparisons — the
 * plan and the physical device — while Provider Sync wrote nine columns. An
 * account Starlink showed Active and LEVANT held as `إيقاف مؤقت` read as
 * synchronized because nobody had told the browser about the status. So the
 * answer is now the sync's own decision, taken without writing: the snapshot
 * read by `ProviderEvidenceInterpreter`, the account checked by
 * `ProviderReconciler`, every column compared by
 * `ProviderDetailsWriter::compare()` — the plan `apply()` executes. A column
 * the sync learns to write is compared the moment it does, and nothing in the
 * browser keeps a list of its own.
 *
 * ## Every column, classified
 *
 * `SYNCED_COLUMNS` are the provider-owned columns a live sync writes;
 * `REVIEW_COLUMNS` have a Starlink counterpart a sync may not write — the
 * account's number (immutable), its device type (Starlink's side read from
 * the physical dish serial; LEVANT's a protected inventory and activation
 * fact), its billing mailbox (`BillingAccountAllocator`'s); `UNRESOLVED`
 * would hold a column waiting for an owner decision, and holds none;
 * `LEVANT_ONLY_COLUMNS` have no Starlink fact.
 * `ProviderConvergenceTest` holds the four against the table and against
 * `ProviderDetailsWriter::WRITABLE`, so a new column cannot be forgotten.
 *
 * One fact is not a column: Starlink's scheduled end of service
 * (`service_end`, 2026-11-20), against the schedule LEVANT keeps
 * (`ProviderServiceScheduleService`). A live sync records it, so a difference
 * is a sync away: the owner's first goal is no gap between LEVANT and
 * Starlink, a scheduled stop LEVANT does not know of first of all.
 *
 * ## Field states, and the account's
 *
 *   same          Starlink's value is LEVANT's
 *   different     they differ, and a sync repairs it
 *   review        they differ, and a sync may not repair it — another account
 *                 holds the identifier, another dish, the device type, the
 *                 billing mailbox, the number
 *   unknown       Starlink's value could not be read, or the line is in
 *                 Standby — never a guess either way
 *   not_reported  Starlink holds no such value for this account (a terminal
 *                 with no KIT): nothing to compare, and nothing a sync writes
 *
 * The account is `review` if any field is; else `unknown` while an activation
 * owns the row (a sync would be refused); else `mismatch` if any field is
 * `different`; else `unknown` if any is; else `synced` — and only when
 * something was actually compared.
 *
 * It reads; it never writes, records a run, opens a case or audits.
 */
final readonly class ProviderConvergence
{
    public const SAME = 'same';

    public const DIFFERENT = 'different';

    public const REVIEW = 'review';

    public const UNKNOWN = 'unknown';

    public const NOT_REPORTED = 'not_reported';

    public const SYNCED = 'synced';

    public const MISMATCH = 'mismatch';

    /** Provider-owned: Provider Sync writes them, so a difference is a sync away. */
    public const SYNCED_COLUMNS = [
        'account_name', 'acc_number', 'serial_number', 'kit_number', 'ut_number',
        'financial_value_amount', 'service_status', 'payment_due_date', 'payment_date', 'provider_alias',
    ];

    /** Starlink has a counterpart; a sync never writes the column, so a difference is for a person. */
    public const REVIEW_COLUMNS = ['account_number', 'device_type', 'billing_account'];

    /**
     * A column whose ownership waits for an owner decision: neither synced nor
     * compared until it is made. None today — `payment_date` was the last, and
     * is Starlink's billing day (2026-10-11).
     *
     * @var list<string>
     */
    public const UNRESOLVED_COLUMNS = [];

    /** No Starlink fact behind them: workflow, hierarchy, finance, notes, provenance. */
    public const LEVANT_ONLY_COLUMNS = [
        'manual_package_confirmed_at',
        'id', 'type', 'created_at', 'updated_at',
        'intake_party_id', 'allocation_status', 'allocation_order', 'availability_status', 'inventory_service_status',
        'entity', 'distribution_place', 'package', 'reserved_at', 'activated_at', 'activated_by_user_id',
        'classification_id', 'entity_id', 'distribution_place_id',
        'commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id',
        'pending_classification_name', 'pending_classification_hash',
        'pending_entity_name', 'pending_entity_hash',
        'pending_distribution_place_name', 'pending_distribution_place_hash',
        'financial_status', 'ameen_code', 'ownership_type', 'notes', 'row_color', 'is_active',
        'origin', 'source_reference', 'created_by_user_id', 'updated_by_user_id',
    ];

    /** Which comparisons each interpreter warning leaves unproven. */
    public const UNKNOWN_WHEN = [
        ProviderEvidenceInterpreter::WARN_ACCOUNT_NAME_UNVERIFIED => ['account_name'],
        ProviderEvidenceInterpreter::WARN_ACCOUNT_NAME_UNREADABLE => ['account_name'],
        ProviderEvidenceInterpreter::WARN_ACCOUNT_REFERENCE_DISAGREES => ['acc_number'],
        ProviderEvidenceInterpreter::WARN_NO_TERMINAL => ['serial_number', 'kit_number', 'ut_number'],
        ProviderEvidenceInterpreter::WARN_PLAN_UNKNOWN => ['financial_value_amount'],
        // First: an unconfirmed suspension also carries the unreadable
        // warning (an older extension's fallback), and the reason is this.
        ProviderEvidenceInterpreter::WARN_SUSPENSION_UNCONFIRMED => ['service_status'],
        ProviderEvidenceInterpreter::WARN_SERVICE_STATE_UNREADABLE => ['service_status'],
        ProviderEvidenceInterpreter::WARN_STANDBY_TRANSITIONAL => ['financial_value_amount', 'service_status'],
        // LEVANT keeps its status through a billing hold: not compared, and
        // never "needs sync" — the panel says why instead.
        ProviderEvidenceInterpreter::WARN_BILLING_SUSPENDED => ['service_status'],
        ProviderEvidenceInterpreter::WARN_BILLING_DAY_UNREADABLE => ['payment_due_date', 'payment_date'],
        ProviderEvidenceInterpreter::WARN_BILLING_REFERENCE_MISMATCH => ['payment_due_date', 'payment_date'],
    ];

    public const REASON_ACTIVATION = 'activation_in_progress';

    public const REASON_IDENTIFIER_CONFLICT = 'identifier_conflict';

    public const REASON_ACCOUNT_DIFFERS = 'account_differs';

    public const REASON_BILLING_CONTACTS_UNREADABLE = 'billing_contacts_unreadable';

    /**
     * The names agree but the line's billing day was not read (a failed
     * billing read, none given, or another account's billing document), so
     * whether the mailbox is the right day's is unknown — never shown as
     * «متزامن» on the names alone (2026-11-17).
     */
    public const REASON_BILLING_DAY_UNKNOWN = 'billing_day_unknown';

    /**
     * Starlink's end date is there but a sync would not record it — the line
     * read failed, it names no line or another account's, or it is in
     * Standby's transition — so a "needs sync" would never be answered.
     */
    public const REASON_SCHEDULE_UNRECORDABLE = 'schedule_unrecordable';

    /** The states in which LEVANT holds a scheduled end of service. */
    private const SCHEDULE_HELD = ['scheduled', 'due_unverified', 'fulfilled'];

    private const PHYSICAL = ['serial_number', 'kit_number', 'ut_number'];

    /** Reconciliation outcomes that refuse a sync over the physical device. */
    private const DEVICE_REFUSALS = [
        ProviderSyncOutcome::DEVICE_IDENTITY_CONFLICT,
        ProviderSyncOutcome::NUMBER_COLLISION,
        ProviderSyncOutcome::PHYSICAL_DEVICE_MISMATCH,
    ];

    public function __construct(
        private ProviderEvidenceInterpreter $interpreter,
        private ProviderReconciler $reconciler,
        private ProviderDetailsWriter $writer,
        private ProviderFixedPlanComparison $fixedPlans,
        private ProviderServiceScheduleService $schedules,
    ) {}

    /**
     * @param  array<string,mixed>|null  $fixedPlan  The caller's already-resolved
     *   fixed-plan projection, reused to avoid a second resolve of the same
     *   account/snapshot (OperationsAccountContext renders it in its own section
     *   too). Null re-resolves it here.
     */
    public function evaluate(ProviderSnapshot $snapshot, StarlinkAccount $account, CarbonImmutable $now, ?array $fixedPlan = null): ProviderConvergenceResult
    {
        $facts = $this->interpreter->interpret($snapshot, $now);
        if ($facts->blockingOutcome !== null) {
            return ProviderConvergenceResult::undecided((string) ($facts->blockingReason ?? $facts->blockingOutcome));
        }

        $reconciliation = $this->reconciler->decide($facts);
        if ($reconciliation->target === null) {
            return ProviderConvergenceResult::undecided($reconciliation->outcome);
        }
        if (! $reconciliation->target->is($account)) {
            // The snapshot's login names another account than the one this
            // answer is about; nothing about this one can be claimed.
            return ProviderConvergenceResult::undecided(self::REASON_ACCOUNT_DIFFERS);
        }

        /** @var array<string,string> $review column => reason */
        $review = [];
        if (in_array($reconciliation->outcome, self::DEVICE_REFUSALS, true)) {
            foreach (self::PHYSICAL as $column) {
                if (array_key_exists($column, $facts->fields)) {
                    $review[$column] = $reconciliation->outcome;
                }
            }
        }
        // An ACC another account holds is not marked here: the writer refuses
        // it by column (`compare()`), and a second mark would be a guard the
        // first silently covers.

        // A running activation refuses the WHOLE sync (the reconciler's
        // verdict), so nothing is "a sync away" while it runs. The columns it
        // owns are not compared at all; the rest are, to be shown.
        $activationRunning = $reconciliation->outcome === ProviderSyncOutcome::ACTIVATION_IN_PROGRESS;
        $activation = $activationRunning ? ActivationOwnedAccountFields::ownedIn($facts->fields) : [];
        $fixedPlan ??= $this->fixedPlans->describe($account, $snapshot);
        // The writer preserves (stops overwriting) the legacy selling amount
        // on ProviderFixedPlanComparison::isLegacyAmountPreserved() — the mode
        // armed, or the account billed from a commercial price or quote. The
        // panel MUST hide the field on exactly that condition, not on
        // `describe() !== null`: `applicable()` is also true for a line with a
        // plan id and no price in `off` mode, which a live provider sync still
        // writes financial_value_amount for (it is WRITABLE and in
        // SYNCED_COLUMNS). Hiding it while the sync overwrites it would call
        // the money field "synced"; showing it after the sync stopped writing
        // it would offer a "sync repairs it" the sync never makes.
        $preserveFinancial = ProviderFixedPlanComparison::isLegacyAmountPreserved($account);
        $providerFields = $facts->fields;
        if ($preserveFinancial) {
            // A legacy selling amount is not a fixed subscription identity.
            unset($providerFields['financial_value_amount']);
        }

        try {
            [$changes, $compared, $review] = $this->compare(
                $account,
                array_diff_key($providerFields, $review, array_flip($activation)),
                $review,
            );
        } catch (ProviderWriteRefused $refused) {
            if ($refused->code() !== ProviderWriteRefused::ACTIVATION_IN_PROGRESS) {
                throw $refused;
            }

            // An activation that started between the reconciler's read and the
            // writer's: as the sync would say, not a sync away.
            return ProviderConvergenceResult::undecided(self::REASON_ACTIVATION);
        }

        $fields = [];
        foreach (self::SYNCED_COLUMNS as $column) {
            $fields[$column] = $this->synced($column, $facts, $account, $changes, $compared, $review, $activation);
        }
        if ($preserveFinancial) {
            unset($fields['financial_value_amount']);
        }
        if ($fixedPlan !== null) {
            $fields['commercial_plan_id'] = [
                'state' => $activationRunning ? self::UNKNOWN : match ($fixedPlan['comparison']) {
                    'same' => self::SAME,
                    // Exact identity is not proof that ownership/price guards permit a write.
                    'different' => self::REVIEW,
                    default => self::UNKNOWN,
                },
                'provider' => $fixedPlan['commercial_plan_id'],
                'levant' => $account->commercial_plan_id,
                'reason' => $activationRunning ? self::REASON_ACTIVATION : $fixedPlan['reason'],
            ];
        }
        $fields['account_number'] = $this->accountNumber($facts, $account);
        $fields['device_type'] = $this->deviceType($facts, $account);
        $fields['billing_account'] = $this->billing($snapshot, $account);
        $fields['service_end'] = $this->serviceEnd($snapshot, $facts, $account);

        return ProviderConvergenceResult::of($fields, $activationRunning);
    }

    /**
     * The writer's own plan over the columns still in question. An identifier
     * another account holds is refused by its column: that column is marked
     * for review and the rest compared again, so every other difference is
     * still shown.
     *
     * @param  array<string,mixed>  $fields
     * @param  array<string,string>  $review
     * @return array{0: array<string,array{from:mixed,to:mixed}>, 1: array<string,mixed>, 2: array<string,string>}
     */
    private function compare(StarlinkAccount $account, array $fields, array $review): array
    {
        // Bounded: each refusal removes a column.
        for ($attempt = 0; $attempt <= count(ProviderDetailsWriter::WRITABLE); $attempt++) {
            try {
                return [$this->writer->compare($account, $fields)->changes, $fields, $review];
            } catch (ProviderWriteRefused $refused) {
                if ($refused->code() !== ProviderWriteRefused::IDENTIFIER_CONFLICT || $refused->column === null || ! array_key_exists($refused->column, $fields)) {
                    // An activation the reconciler did not see (the caller's
                    // to say), or a status the provider's two words cannot
                    // produce — an invariant broken upstream.
                    throw $refused;
                }
                $review[$refused->column] = self::REASON_IDENTIFIER_CONFLICT;
                unset($fields[$refused->column]);
            }
        }

        return [[], $fields, $review];
    }

    /**
     * @param  array<string,array{from:mixed,to:mixed}>  $changes
     * @param  array<string,mixed>  $compared
     * @param  array<string,string>  $review
     * @param  list<string>  $activation
     * @return array{state:string,provider:mixed,levant:mixed,reason:?string}
     */
    private function synced(string $column, ProviderSyncFacts $facts, StarlinkAccount $account, array $changes, array $compared, array $review, array $activation): array
    {
        $provider = $facts->fields[$column] ?? null;
        $levant = $account->getAttribute($column);

        if (array_key_exists($column, $review)) {
            return ['state' => self::REVIEW, 'provider' => $provider, 'levant' => $levant, 'reason' => $review[$column]];
        }
        if (in_array($column, $activation, true)) {
            return ['state' => self::UNKNOWN, 'provider' => $provider, 'levant' => $levant, 'reason' => self::REASON_ACTIVATION];
        }
        if (array_key_exists($column, $compared)) {
            return ['state' => array_key_exists($column, $changes) ? self::DIFFERENT : self::SAME, 'provider' => $provider, 'levant' => $levant, 'reason' => null];
        }

        foreach (self::UNKNOWN_WHEN as $warning => $columns) {
            if (in_array($column, $columns, true) && in_array($warning, $facts->warnings, true)) {
                return ['state' => self::UNKNOWN, 'provider' => null, 'levant' => $levant, 'reason' => $warning];
            }
        }

        return ['state' => self::NOT_REPORTED, 'provider' => null, 'levant' => $levant, 'reason' => null];
    }

    /**
     * The number the company login names, against the account's. Never
     * written: a device pointing at another number is a reconciliation
     * refusal, and the account this answer is about was found by this number.
     *
     * @return array{state:string,provider:mixed,levant:mixed,reason:?string}
     */
    private function accountNumber(ProviderSyncFacts $facts, StarlinkAccount $account): array
    {
        $provider = $facts->alias->accountNumber();

        return [
            'state' => $provider === (string) $account->account_number ? self::SAME : self::REVIEW,
            'provider' => $provider,
            'levant' => (string) $account->account_number,
            'reason' => null,
        ];
    }

    /**
     * Starlink's side is the type the PHYSICAL DISH SERIAL's family says
     * (`ProviderDeviceType::fromDishSerial`) — never the account number, the
     * alias, the ACC, the KIT or the UT. LEVANT's stored type is a protected
     * inventory and activation fact, which is why no sync writes it: a
     * conflict, or a type LEVANT lacks where the serial names one (owner
     * ruling, 2026-10-11), is for review.
     *
     * @return array{state:string,provider:mixed,levant:mixed,reason:?string}
     */
    private function deviceType(ProviderSyncFacts $facts, StarlinkAccount $account): array
    {
        $stored = $account->device_type instanceof DeviceType ? $account->device_type : DeviceType::tryFrom((string) $account->device_type);
        $detected = $facts->detectedDeviceType;

        return [
            'state' => match (true) {
                $detected === null => self::NOT_REPORTED,
                $detected === $stored => self::SAME,
                default => self::REVIEW,
            },
            'provider' => $detected?->value,
            'levant' => $stored?->value,
            'reason' => null,
        ];
    }

    /**
     * Starlink's scheduled end of service against LEVANT's. The same rules a
     * live sync records it by (`ProviderServiceScheduleService::observe()`):
     * an end date Starlink reads is a schedule; an explicit none cancels one
     * still pending, while a completed one (`fulfilled`) cleared after a stop
     * is history, not a difference; an end date Starlink does not report (an
     * older Extension) is not compared. Agreement is decided first: the two
     * sides saying the same is `same` whatever the read could record (an
     * account with no ACC read and no end date on either side stays synced).
     * Only a difference a sync would not record is `unknown`, never a "needs
     * sync" nobody can answer. One case is not mirrored: a fixed-plan reading
     * the sync refuses to record (`ProviderSyncService`'s preserved reading)
     * leaves the schedule as it was, so that press does not close it.
     *
     * The two instants agree within a second: Starlink's date can carry
     * milliseconds the stored column rounds away.
     *
     * @return array{state:string,provider:mixed,levant:mixed,reason:?string}
     */
    private function serviceEnd(ProviderSnapshot $snapshot, ProviderSyncFacts $facts, StarlinkAccount $account): array
    {
        $schedule = $this->schedules->forAccount($account->loadMissing('providerServiceSchedule'));
        $held = $schedule !== null && in_array($schedule['state'], self::SCHEDULE_HELD, true);
        $levant = $held ? CarbonImmutable::parse($schedule['effective_at'])->utc() : null;
        $subscription = $snapshot->subscription;
        if ($subscription === null || ! array_key_exists('end_date', $subscription)) {
            return ['state' => self::NOT_REPORTED, 'provider' => null, 'levant' => $levant, 'reason' => null];
        }
        $provider = $subscription['end_date'] === null ? null : CarbonImmutable::parse($subscription['end_date'])->utc();
        $same = $provider === null
            ? ! $held || $schedule['state'] === 'fulfilled'
            : $levant !== null && abs($provider->getTimestampMs() - $levant->getTimestampMs()) < 1000;
        if ($same) {
            return ['state' => self::SAME, 'provider' => $provider, 'levant' => $levant, 'reason' => null];
        }
        // A failed or missing line read never reaches here: it leaves the whole
        // answer undecided (`evaluate()`), as it refuses the sync.
        if (! $snapshot->providerAccountReference
            || $snapshot->serviceLineAccountReference !== $snapshot->providerAccountReference
            || in_array(ProviderEvidenceInterpreter::WARN_STANDBY_TRANSITIONAL, $facts->warnings, true)) {
            return ['state' => self::UNKNOWN, 'provider' => null, 'levant' => $levant, 'reason' => self::REASON_SCHEDULE_UNRECORDABLE];
        }

        return ['state' => self::DIFFERENT, 'provider' => $provider, 'levant' => $levant, 'reason' => null];
    }

    /**
     * The mailbox, by `BillingMailboxComparison` — the definition Provider
     * Sync's warning and review case read too. A read that proved Starlink
     * lists no mailbox is evidence; a read that failed is not.
     *
     * @return array{state:string,provider:mixed,levant:mixed,reason:?string}
     */
    private function billing(ProviderSnapshot $snapshot, StarlinkAccount $account): array
    {
        $comparison = BillingMailboxComparison::of($snapshot, $account);
        $provider = $comparison->starlink === [] ? null : implode(', ', $comparison->starlink);

        return match ($comparison->state) {
            BillingMailboxComparison::UNREADABLE => ['state' => self::UNKNOWN, 'provider' => null, 'levant' => $comparison->levent, 'reason' => self::REASON_BILLING_CONTACTS_UNREADABLE],
            BillingMailboxComparison::NOT_READ => ['state' => self::NOT_REPORTED, 'provider' => null, 'levant' => $comparison->levent, 'reason' => null],
            BillingMailboxComparison::AGREES => $comparison->starlink !== [] && $comparison->day === BillingMailboxComparison::DAY_UNKNOWN
                ? ['state' => self::UNKNOWN, 'provider' => $provider, 'levant' => $comparison->levent, 'reason' => self::REASON_BILLING_DAY_UNKNOWN]
                : ['state' => self::SAME, 'provider' => $provider, 'levant' => $comparison->levent, 'reason' => null],
            default => ['state' => self::REVIEW, 'provider' => $provider, 'levant' => $comparison->levent, 'reason' => $comparison->warning],
        };
    }
}
