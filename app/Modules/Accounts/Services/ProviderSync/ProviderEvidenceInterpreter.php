<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\StarlinkOperationEvent as Event;
use App\Modules\Accounts\ValueObjects\CurrentMonthDueDate;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\Accounts\ValueObjects\ProviderDeviceType;
use App\Modules\Accounts\ValueObjects\ProviderPlanValue;
use App\Modules\Accounts\ValueObjects\ProviderServiceState;
use App\Modules\Accounts\ValueObjects\ProviderSuspension;
use Carbon\CarbonImmutable;

/**
 * Raw Starlink evidence in, the values LEVANT would write out.
 *
 * Every derivation the extension used to make for its report is made here
 * instead, so the browser is never the authority for a LEVANT meaning:
 *
 *   - the operational number, from the company login (`CompanyAliasResolver`);
 *   - the device type, from the dish serial and nothing else;
 *   - the plan's LEVANT amount, from the product id or description;
 *   - the service status: active -> فعال, paused or ended -> إيقاف مؤقت, and
 *     nothing at all for a suspension (below);
 *   - the due date: the billing day in the current month;
 *   - the billing day itself (`payment_date`): Starlink's day of the month,
 *     as Starlink states it — never the day of the due date. Day 31 stays 31
 *     in September, whose due date is the 30th (owner ruling, 2026-10-11).
 *
 * ## Unknown is never written as a value
 *
 * A failed read, an unrecognised plan or an unreadable status leaves its field
 * out and records a warning. Nothing here turns "we could not tell" into a
 * value — a failed status read is not a stopped device, and an unknown plan
 * does not keep, clear or guess the amount.
 *
 * ## Standby is a bridge, not a state
 *
 * An employee puts a stopped line into Standby for a few minutes, only to
 * reach a plan the stopped line was not offered, and reactivates it straight
 * away. Starlink reports that line `active`, on product `cy-standby-mode` —
 * and reading it like any other line wrote `فعال` for a device that was not
 * in service, and would have priced a plan nobody sells. So while the line is
 * in Standby, or on its way into it, neither the status nor the plan value is
 * written: LEVANT keeps what it held, the warning
 * `provider_standby_transitional` says why, and every other field reconciles
 * as usual. There is no Standby status in LEVANT and none is invented. The
 * fresh sync after the reactivation writes the real plan and state.
 *
 * A client that REPORTS the Standby flags and sent one unreadable fails
 * closed on the status: `active` alone cannot say whether the line is in
 * service. An older extension that does not report them keeps today's reading,
 * with the Standby product id as its evidence.
 *
 * ## A suspension is not a pause, and not service either
 *
 * Starlink suspends a line on its own — an unpaid bill, an identity check, its
 * own staff — and reported only as `isSuspended` that read like any other
 * stop and was written «إيقاف مؤقت»: a pause nobody made (M176, 2026-11-06),
 * whose return then read as a reactivation the supplier owes for. Employees
 * stop a line through the Extension, which Starlink reports as paused or
 * ended, never as a suspension alone (owner, 2026-11-15). So a line suspended
 * without being paused writes NO status: LEVANT keeps what it held, and the
 * read says why (`ProviderSuspension`):
 *
 *   - with Starlink's billing category for the account in the same snapshot
 *     (`ProviderSnapshot::reportsBillingSuspension()`, extension 0.22.0), a
 *     billing hold — `provider_billing_suspended` (team lead, 2026-11-14);
 *   - with anything less — another category, none, a failed read, an older
 *     extension that never reads them — `provider_suspension_unconfirmed`,
 *     beside `service_state_unreadable`, the one an older extension can show
 *     (an unknown code it drops in silence). The suspension is unknown, and
 *     unknown is neither a pause nor service (owner, 2026-11-15).
 *
 * A stopped line whose suspension flag could not be read is treated as one of
 * those: it may be a suspension, and an ended line is the one stop that must
 * be read as not suspended. A real pause is still «إيقاف مؤقت», whatever else
 * Starlink holds against the account, from any extension.
 */
final readonly class ProviderEvidenceInterpreter
{
    public const WARN_ACCOUNT_NAME_UNVERIFIED = 'account_name_unverified';

    public const WARN_ACCOUNT_NAME_UNREADABLE = 'account_name_unreadable';

    public const WARN_ACCOUNT_REFERENCE_DISAGREES = 'account_reference_disagrees';

    public const WARN_NO_TERMINAL = 'no_terminal';

    public const WARN_PLAN_UNKNOWN = 'plan_unknown';

    public const WARN_SERVICE_STATE_UNREADABLE = 'service_state_unreadable';

    public const WARN_BILLING_DAY_UNREADABLE = 'billing_day_unreadable';

    public const WARN_BILLING_REFERENCE_MISMATCH = 'billing_reference_mismatch';

    public const WARN_STANDBY_TRANSITIONAL = 'provider_standby_transitional';

    public const WARN_BILLING_SUSPENDED = 'provider_billing_suspended';

    public const WARN_SUSPENSION_UNCONFIRMED = 'provider_suspension_unconfirmed';

    public function __construct(private CompanyAliasResolver $aliases) {}

    public function interpret(ProviderSnapshot $snapshot, CarbonImmutable $now): ProviderSyncFacts
    {
        $alias = $this->aliases->resolve($snapshot->aliasEmails());
        $warnings = [];
        $fields = [];

        [$blockingOutcome, $blockingReason] = $this->blocking($snapshot, $alias);

        $accountReference = $this->accountReference($snapshot, $warnings);
        if ($accountReference !== null) {
            $fields['acc_number'] = $accountReference;
        }

        // The account name only from the account's own contact row. The
        // signed-in user's name is a login, not the customer's account name,
        // and writing it would put an employee's alias where a customer's
        // name belongs.
        if ($snapshot->accountName !== null && $snapshot->accountNameSource === ProviderSnapshot::NAME_FROM_ACCOUNT) {
            $fields['account_name'] = $snapshot->accountName;
        } elseif ($snapshot->accountName !== null) {
            $warnings[] = self::WARN_ACCOUNT_NAME_UNVERIFIED;
        } elseif ($snapshot->readFailed('account_contact')) {
            $warnings[] = self::WARN_ACCOUNT_NAME_UNREADABLE;
        }

        $device = $snapshot->terminalStatus === ProviderSnapshot::TERMINAL_SELECTED && $snapshot->terminal !== null
            ? $snapshot->terminal
            : new ProviderDeviceIdentity(accountReferenceId: $accountReference);
        foreach ([
            'serial_number' => $device->dishSerialNumber,
            'kit_number' => $device->kitNumber,
            'ut_number' => $device->userTerminalId,
        ] as $column => $value) {
            // Absent stays absent: a terminal that does not report its KIT
            // must not clear the KIT LEVANT already holds.
            if ($value !== null) {
                $fields[$column] = $value;
            }
        }
        if ($snapshot->terminalStatus === ProviderSnapshot::TERMINAL_NONE) {
            $warnings[] = self::WARN_NO_TERMINAL;
        }

        $subscription = $snapshot->subscription;
        $stopCause = null;
        $suspension = null;
        if ($this->inStandby($subscription)) {
            // Neither the status nor the plan value: LEVANT keeps both.
            $warnings[] = self::WARN_STANDBY_TRANSITIONAL;
        } else {
            $plan = $subscription === null ? null : ProviderPlanValue::fromSubscription(
                $subscription['product_id'],
                $subscription['product_description'],
            );
            if ($plan !== null) {
                $fields['financial_value_amount'] = $plan;
            } else {
                $warnings[] = self::WARN_PLAN_UNKNOWN;
            }

            [$status, $cause, $suspension] = $this->serviceState($snapshot, $subscription);
            if ($suspension !== null) {
                // LEVANT keeps its status; the warnings say why.
                $warnings[] = $suspension->isBilling() ? self::WARN_BILLING_SUSPENDED : self::WARN_SUSPENSION_UNCONFIRMED;
                if (! $suspension->isBilling()) {
                    $warnings[] = self::WARN_SERVICE_STATE_UNREADABLE;
                }
            } elseif ($status !== null && ! $this->standbyUnreadable($subscription)) {
                $fields['service_status'] = $status;
                $stopCause = $cause;
            } else {
                $warnings[] = self::WARN_SERVICE_STATE_UNREADABLE;
            }
        }

        $this->billingDay($snapshot, $accountReference, $now, $fields, $warnings);

        if ($alias->isResolved()) {
            $fields['provider_alias'] = $alias->alias?->localPart;
        }

        return new ProviderSyncFacts(
            alias: $alias,
            blockingOutcome: $blockingOutcome,
            blockingReason: $blockingReason,
            device: $device,
            accountReference: $accountReference,
            detectedDeviceType: ProviderDeviceType::fromDishSerial($device->dishSerialNumber),
            fields: $fields,
            warnings: array_values(array_unique($warnings)),
            stopCause: $stopCause,
            suspension: $suspension,
        );
    }

    /**
     * A read the decision cannot be taken without.
     *
     * The login emails, because they name the account; the service line,
     * because it holds the device that account must be checked against. A
     * failure of either stops the sync as a failure — it is never read as "no
     * login" or "no device".
     *
     * @return array{0:?string,1:?string}
     */
    private function blocking(ProviderSnapshot $snapshot, CompanyAliasResolution $alias): array
    {
        if (! $alias->isResolved() && $snapshot->readFailed('signed_in_user')) {
            return [ProviderSyncOutcome::PROVIDER_READ_FAILED, 'signed_in_user'];
        }
        if ($snapshot->readFailed('service_line')) {
            return [ProviderSyncOutcome::PROVIDER_READ_FAILED, 'service_line'];
        }
        if ($snapshot->serviceLineId === null || $snapshot->terminalStatus === null) {
            // A snapshot that neither carries the service line nor says why is
            // not evidence of "no device".
            return [ProviderSyncOutcome::PROVIDER_READ_FAILED, 'service_line_missing'];
        }
        if ($snapshot->terminalStatus === ProviderSnapshot::TERMINAL_AMBIGUOUS) {
            return [ProviderSyncOutcome::TERMINAL_AMBIGUOUS, 'terminal_ambiguous'];
        }

        return [null, null];
    }

    /**
     * The provider account reference, when the two places that report it agree.
     *
     * @param  list<string>  $warnings
     */
    private function accountReference(ProviderSnapshot $snapshot, array &$warnings): ?string
    {
        $fromAccount = $snapshot->providerAccountReference;
        $fromLine = $snapshot->serviceLineAccountReference;

        if ($fromAccount !== null && $fromLine !== null && strcasecmp($fromAccount, $fromLine) !== 0) {
            $warnings[] = self::WARN_ACCOUNT_REFERENCE_DISAGREES;

            return null;
        }

        return $fromLine ?? $fromAccount;
    }

    /**
     * In Standby, or heading into it: the Standby product, or either flag set.
     *
     * @param  array<string,mixed>|null  $subscription
     */
    private function inStandby(?array $subscription): bool
    {
        return $subscription !== null && (
            $subscription['product_id'] === ProviderPlanValue::STANDBY_PRODUCT_ID
            || ($subscription['is_standby'] ?? null) === true
            || ($subscription['is_standby_pending'] ?? null) === true
        );
    }

    /**
     * The client reported the Standby flags and could not read one of them.
     *
     * @param  array<string,mixed>|null  $subscription
     */
    private function standbyUnreadable(?array $subscription): bool
    {
        return $subscription !== null
            && ($subscription['standby_reported'] ?? false) === true
            && (($subscription['is_standby'] ?? null) === null || ($subscription['is_standby_pending'] ?? null) === null);
    }

    /**
     * The status this read writes, what a stop was read as, and the suspension
     * it writes no status for — one decision, from Starlink's flags:
     *
     *     paused                          إيقاف مؤقت, paused
     *     suspended, not paused           nothing: a suspension
     *     suspension flag unreadable on
     *       a line not active, not paused nothing: it may be one
     *     not suspended, not active       إيقاف مؤقت, ended (a company «إيقاف»)
     *     active                          فعال
     *
     * Paused is read first, as the ops report always has, because a paused
     * line can still report `active` — and a pause is a pause whatever else
     * Starlink holds against the account. Flags that are all unreadable decide
     * nothing.
     *
     * @param  array{active:?bool,is_suspended:?bool,is_paused:?bool}|null  $subscription
     * @return array{0:?ServiceStatus,1:?string,2:?ProviderSuspension}
     */
    private function serviceState(ProviderSnapshot $snapshot, ?array $subscription): array
    {
        if ($subscription === null) {
            return [null, null, null];
        }
        if ($subscription['is_paused'] === true) {
            return [ProviderServiceState::fromActive(false), Event::STOP_CAUSE_PAUSED, null];
        }
        $suspended = $subscription['is_suspended'];
        if ($suspended === true || ($suspended === null && $subscription['active'] === false)) {
            return [null, null, $this->suspension($snapshot, $suspended === true)];
        }
        if (! is_bool($subscription['active'])) {
            return [null, null, null];
        }

        return $subscription['active']
            ? [ProviderServiceState::fromActive(true), null, null]
            : [ProviderServiceState::fromActive(false), Event::STOP_CAUSE_INACTIVE, null];
    }

    /**
     * Which suspension: a billing hold only on Starlink's own billing number,
     * read whole in the same snapshot, for a line read suspended. Anything
     * less is unconfirmed, and says what was missing.
     */
    private function suspension(ProviderSnapshot $snapshot, bool $flagRead): ProviderSuspension
    {
        $categories = $snapshot->suspensionCategories;

        return match (true) {
            ! $flagRead => ProviderSuspension::unconfirmed(ProviderSuspension::EVIDENCE_FLAG_UNREADABLE, $categories),
            $snapshot->reportsBillingSuspension() => ProviderSuspension::billing($categories ?? []),
            ! $snapshot->suspensionsReported => ProviderSuspension::unconfirmed(ProviderSuspension::EVIDENCE_NOT_REPORTED, null),
            $categories === null => ProviderSuspension::unconfirmed(ProviderSuspension::EVIDENCE_READ_FAILED, null),
            $categories === [] => ProviderSuspension::unconfirmed(ProviderSuspension::EVIDENCE_NO_CATEGORY, []),
            default => ProviderSuspension::unconfirmed(ProviderSuspension::EVIDENCE_OTHER_CATEGORY, $categories),
        };
    }

    /**
     * The due date and the billing day, from one billing read, under one set
     * of refusals: a read that failed, a billing document about another
     * account, or a day that is not one writes neither.
     *
     * @param  array<string,mixed>  $fields
     * @param  list<string>  $warnings
     */
    private function billingDay(ProviderSnapshot $snapshot, ?string $accountReference, CarbonImmutable $now, array &$fields, array &$warnings): void
    {
        if ($snapshot->readFailed('billing')) {
            $warnings[] = self::WARN_BILLING_DAY_UNREADABLE;

            return;
        }

        // The day must be THIS account's. A billing document about another
        // account — a login holding several — would set the wrong date.
        if ($snapshot->billingAccountReference !== null && $accountReference !== null
            && strcasecmp($snapshot->billingAccountReference, $accountReference) !== 0) {
            $warnings[] = self::WARN_BILLING_REFERENCE_MISMATCH;

            return;
        }

        $due = CurrentMonthDueDate::for($snapshot->billingDay, $now);
        if ($due === null) {
            $warnings[] = self::WARN_BILLING_DAY_UNREADABLE;

            return;
        }

        $fields['payment_due_date'] = $due;
        // The day Starlink states, as the text the column has always held
        // (`18`) — NOT the day of `$due`, which is clamped to the month's end.
        $fields['payment_date'] = (string) $snapshot->billingDay;
    }
}
