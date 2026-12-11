<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Exceptions\ProviderWriteRefused;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\SmartImport\ActivationOwnedAccountFields;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Modules\Accounts\ValueObjects\ProviderServiceState;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use DateTimeInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one way to write provider-reported fields without touching allocation.
 *
 * A collaborator rather than a private method, and named for what it refuses
 * rather than for what it writes, because the refusal is the whole point.
 *
 * ## What it is for
 *
 * The provider tells us about *their* account: its identifiers, its billing
 * group, its plan value, and whether the service is on. None of that is a
 * statement about our inventory. `StarlinkAccount` carries both kinds of fact
 * in one row, and the columns that mean "what may we do with this account" are:
 *
 *   - `allocation_status`        — who holds it
 *   - `availability_status`      — whether it can be handed out
 *   - `inventory_service_status` — the machine-owned service column
 *   - `activated_at`, `activated_by_user_id` — the activation's own record
 *
 * Those belong to the activation workflow and the importer. A message from the
 * provider must never move them, however plausible its wording.
 *
 * ## Refused before anything is written
 *
 * Every refusal below happens before the first column moves, and the write
 * runs in its own transaction (a savepoint inside the caller's), so a refusal
 * — or a failure the pre-checks could not foresee — leaves no neighbouring
 * field behind. Four refusals, each a `ProviderWriteRefused` carrying a stable
 * code:
 *
 *   - **an activation owns the account** (`activation_in_progress`): a running
 *     job writes the identity and the status back itself on success, so a
 *     provider write naming any of those columns is refused whole. A write that
 *     names none of them — the billing allocator's `billing_account` — is not
 *     racing the job and passes.
 *   - **another account holds an identifier** (`account_identifier_conflict`):
 *     checked against every other row BEFORE the write, under the same
 *     equivalence the lookups use, and the unique indexes stay the last guard
 *     for the race the unlocked check cannot see.
 *   - **a status that is not a provider's to give**
 *     (`service_status_not_approved`): only `فعال` and `إيقاف مؤقت`
 *     (`ProviderServiceState::producible()`); a raw provider word is
 *     translated at the boundary, never here.
 *   - **a status the domain refuses**: the change itself goes through
 *     `ServiceStatusTransitionService::applyLocked()`, the same rules every
 *     other explicit status change obeys.
 *
 * ## Starlink is authoritative for `service_status`
 *
 * The owner's ruling (2026-09-26): when a sync happens, the provider's reading
 * IS the status — `فعال` when Starlink says active, `إيقاف مؤقت` for anything
 * else — whatever the account held before, `محجوز للنقل`, `جاهز للتفعيل`, the
 * retired `محجوز` and an empty status included. That authority covers this one
 * column. It does not reach allocation, availability, reservation, activation
 * ownership, the hierarchy, the number or the device type: the transition
 * writes `service_status` and nothing else, and those columns stay with their
 * own domains. The one thing that still stops it is a RUNNING activation,
 * which is a race to avoid rather than a status to defend.
 *
 * ## Why the save is quiet
 *
 * Historically this dodged `StarlinkAccount::booted()`'s mirror, which
 * reinterpreted a provider's `فعال`/`غير فعال` as an allocation instruction.
 * Activation V2 removed that mirror — `service_status` is the single business
 * truth and nothing listens on this model — so the quietness is no longer
 * load-bearing against it. It stays because the principle survives the shim:
 * a provider-driven write should fire no model events, and a listener added
 * to this model later must opt in here explicitly rather than run on a
 * Telegram message by default. `ProviderDetailsWriterTest` pins the mirror
 * staying dead.
 *
 * ## What it does not do
 *
 * It does not authorise, parse or match an account. The caller has decided
 * who may write and which row, and is normally inside its own transaction;
 * this decides only whether the provider's values may land on that row.
 */
final readonly class ProviderDetailsWriter
{
    public function __construct(
        private ServiceStatusTransitionService $transitions,
    ) {}

    public const ERR_FIELD_NOT_WRITABLE = 'provider_field_not_writable';

    /**
     * Everything the provider is allowed to tell us about.
     *
     * An allow-list, so a column added to this table tomorrow is not writable
     * from a Telegram message until somebody decides it should be.
     *
     * @var list<string>
     */
    public const WRITABLE = [
        'acc_number',
        'account_name',
        'kit_number',
        'serial_number',
        'ut_number',
        'financial_value_amount',
        'service_status',
        'payment_due_date',
        // Starlink's recurring billing day-of-month (owner ruling,
        // 2026-10-11): Provider Sync writes the day Starlink states
        // (`billing_day_of_month`), never the day of `payment_due_date` — day
        // 31 stays 31 in a 30-day month. Derived by the server, never accepted
        // from a client; not allocation-owned.
        'payment_date',
        'billing_account',
        'provider_alias',
    ];

    /**
     * LEVANT's own fields, which no provider reading may overwrite.
     *
     * `financial_status` was on the allow-list and every data-entry block
     * replaced it with the raw `FINANCIAL_STATUS` line. It is the business's
     * note about the account — the invoice logic reads `مجاني` from it — so a
     * provider block saying `130` made a free device billable on the next
     * invoice, with nothing recording that it had been free. The owner ruled
     * it out of provider sync entirely. Other LEVANT workflows (the account
     * form, request completion, the import) still own and write it; this is
     * a refusal on THIS path, not an immutable column.
     *
     * @var list<string>
     */
    public const LEVENT_OWNED = ['financial_status'];

    /**
     * Named separately from "not in the allow-list", and deliberately.
     *
     * Every one of these is already refused by the allow-list. Listing them
     * again states *why* the rule exists, so a future maintainer widening
     * `WRITABLE` meets the four columns this class was written to protect
     * instead of discovering them from a failing test.
     *
     * @var list<string>
     */
    public const ALLOCATION_OWNED = [
        'allocation_status',
        'availability_status',
        'inventory_service_status',
        'allocation_order',
        'activated_at',
        'activated_by_user_id',
        'reserved_at',
    ];

    /** The identifier columns, each under its own UNIQUE index. */
    private const IDENTIFIERS = ['serial_number', 'kit_number', 'ut_number', 'acc_number'];

    /**
     * Write provider-reported fields, leaving allocation exactly as it was.
     *
     * @param  array<string,mixed>  $fields  keys from `WRITABLE`, and nothing else
     *
     * @throws InvalidArgumentException when a field is not the provider's to set
     * @throws ProviderWriteRefused when the values may not land on this row;
     *                              nothing has been written
     */
    public function updateWithoutAllocationMutation(
        StarlinkAccount $account,
        array $fields,
        User $actor,
    ): StarlinkAccount {
        $this->apply($account, $fields, $actor);

        return $account;
    }

    /**
     * Write provider-reported fields and say what actually changed.
     *
     * The plan is decided on the locked row and applied in the same
     * savepoint, so the changes returned are the changes written.
     *
     * @param  array<string,mixed>  $fields  keys from `WRITABLE`, and nothing else
     *
     * @throws InvalidArgumentException when a field is not the provider's to set
     * @throws ProviderWriteRefused when the values may not land on this row;
     *                              nothing has been written
     */
    public function apply(StarlinkAccount $account, array $fields, User $actor): ProviderWritePlan
    {
        $this->assertWritable($fields);

        try {
            return DB::transaction(function () use ($account, $fields, $actor): ProviderWritePlan {
                $locked = $this->lock($account);
                $plan = $this->plan($locked, $fields);
                $this->write($plan, $locked, $account, $actor);

                return $plan;
            });
        } catch (UniqueConstraintViolationException) {
            /*
             * The race the pre-check cannot see: it reads the other rows
             * without locking them, so two writers claiming one identifier
             * for two accounts can both find it free, and the index refuses
             * the second. Same outcome as the pre-check — somebody else has it
             * — and the same code, never the database's text. The savepoint
             * has already been rolled back, so no neighbouring field survives.
             */
            throw ProviderWriteRefused::identifierConflict(null, null);
        }
    }

    /**
     * Everything `apply()` would decide, and nothing it would write.
     *
     * Every refusal is raised exactly as the live write would raise it — the
     * running activation, the status outside the provider's two, the
     * identifier another account holds — so a shadow sync reports the outcome
     * the live one would reach.
     *
     * @param  array<string,mixed>  $fields
     *
     * @throws InvalidArgumentException|ProviderWriteRefused
     */
    public function preview(StarlinkAccount $account, array $fields): ProviderWritePlan
    {
        $this->assertWritable($fields);

        return DB::transaction(fn (): ProviderWritePlan => $this->plan($this->lock($account), $fields));
    }

    /**
     * Everything `apply()` would decide, on the row as the caller read it:
     * no lock, no transaction, nothing written.
     *
     * For a read that only DESCRIBES — the Extension's «متزامن» — which must
     * not take a row lock on every panel render, yet must reach the verdict a
     * sync would reach. Same plan, same refusals; a writer racing it is a
     * read that is a moment old, which is what a panel is.
     *
     * @param  array<string,mixed>  $fields
     *
     * @throws InvalidArgumentException|ProviderWriteRefused
     */
    public function compare(StarlinkAccount $account, array $fields): ProviderWritePlan
    {
        $this->assertWritable($fields);

        return $this->plan($account, $fields);
    }

    /** @param array<string,mixed> $fields */
    private function assertWritable(array $fields): void
    {
        foreach (array_keys($fields) as $field) {
            if (! in_array($field, self::WRITABLE, true)) {
                // Before anything is written. The transaction would roll a
                // partial write back, but a refusal that never started is the
                // one that cannot depend on being inside one.
                throw new InvalidArgumentException(self::ERR_FIELD_NOT_WRITABLE.':'.$field);
            }
        }
    }

    /**
     * Decided from the row, under a lock — never from the instance the caller
     * is holding.
     *
     * The real callers already lock this row before they get here, so this
     * re-read costs nothing and returns what they already hold. What it buys
     * is the case a caller cannot rule out: a model read before somebody
     * else's transaction moved the account's status or started an activation.
     * `lockForUpdate` on a row the caller locked is re-entrant inside one
     * transaction and introduces no new lock, so there is no ordering to
     * invert against ServiceStatusTransitionService — which locks this row and
     * only this row.
     */
    private function lock(StarlinkAccount $account): StarlinkAccount
    {
        return StarlinkAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  array<string,mixed>  $fields
     *
     * @throws ProviderWriteRefused
     */
    private function plan(StarlinkAccount $locked, array $fields): ProviderWritePlan
    {
        if (ActivationOwnedAccountFields::ownedIn($fields) !== []
            && $locked->activeActivationJob()->exists()) {
            throw ProviderWriteRefused::activationInProgress();
        }

        [$fields, $transition] = $this->serviceStatusFor($locked, $fields);

        $fields = $this->identifierChanges($locked, $fields);

        $changes = [];
        foreach ($fields as $column => $value) {
            if ($this->alreadyHolds($locked, $column, $value)) {
                unset($fields[$column]);

                continue;
            }
            $changes[$column] = ['from' => $this->comparable($column, $locked->getAttribute($column)), 'to' => $this->comparable($column, $value)];
        }

        if ($transition !== null) {
            $changes['service_status'] = ['from' => $locked->service_status, 'to' => $transition->value];
        }

        return new ProviderWritePlan($fields, $transition, $changes);
    }

    private function write(ProviderWritePlan $plan, StarlinkAccount $locked, StarlinkAccount $account, User $actor): void
    {
        if ($plan->transition !== null) {
            try {
                $this->transitions->applyLocked($actor, $locked, $plan->transition->value);
            } catch (InvalidArgumentException $e) {
                throw ProviderWriteRefused::statusRefused($e->getMessage());
            }
        }

        // Nothing to write is nothing written: a re-sent reading of an account
        // that is already current must not restamp who last touched it.
        if ($plan->columns !== []) {
            $locked->forceFill($plan->columns + [
                // The canonical attribution column every other writer on this
                // table sets. `updated_at` is left to Eloquent, which still
                // maintains it on a quiet save — quiet suppresses events, not
                // timestamps.
                'updated_by_user_id' => $actor->getKey(),
            ]);
            $locked->saveQuietly();
        }

        // The caller's instance may predate the lock; hand it the row as it
        // now stands so a later save cannot write a stale value back.
        $account->setRawAttributes($locked->getAttributes(), sync: true);
    }

    /**
     * Does the row already hold this value, in the sense the column means?
     *
     * Identifiers were settled by `identifierChanges()`, which drops the ones
     * already held; a money value compares in cents so `130` is `130.00`; a
     * date compares as a calendar day.
     */
    private function alreadyHolds(StarlinkAccount $locked, string $column, mixed $value): bool
    {
        return $this->comparable($column, $locked->getAttribute($column)) === $this->comparable($column, $value);
    }

    /** The column's value in the one shape two readings of it are compared in. */
    private function comparable(string $column, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match ($column) {
            'financial_value_amount' => MoneyCents::toDecimalString(MoneyCents::fromDecimalString((string) $value)),
            'payment_due_date' => $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr(trim((string) $value), 0, 10),
            default => trim((string) $value),
        };
    }

    /**
     * The status this write moves the account to, taken out of the plain fields.
     *
     * Returns the remaining fields and the transition to run — null when the
     * write carries no status or the account already holds the reported one.
     *
     * The provider's reading wins whatever the account held before (see the
     * class note): there is no status a provider write leaves alone. What it
     * may NOT do is name a status a provider cannot produce, and the change
     * still runs through `ServiceStatusTransitionService`, which writes this
     * one column and audits it.
     *
     * @param  array<string,mixed>  $fields
     * @return array{0:array<string,mixed>, 1:?ServiceStatus}
     *
     * @throws ProviderWriteRefused `service_status_not_approved`
     */
    private function serviceStatusFor(StarlinkAccount $locked, array $fields): array
    {
        if (! array_key_exists('service_status', $fields)) {
            return [$fields, null];
        }

        $raw = $fields['service_status'];
        unset($fields['service_status']);

        $requested = $raw instanceof ServiceStatus ? $raw : ServiceStatus::match(is_string($raw) ? $raw : null);
        if ($requested === null || ! in_array($requested, ProviderServiceState::producible(), true)) {
            // Not a provider word — those are translated by
            // `ProviderServiceState` before they get here — and not one of the
            // two statuses a provider reading may produce. `جاهز للتفعيل` in
            // particular is inventory LEVANT decides, never something a
            // provider message can put an account into.
            throw ProviderWriteRefused::statusRefused(ServiceStatusTransitionService::ERR_NOT_APPROVED);
        }

        // Only an actual change is a transition; re-reporting the status the
        // row already holds writes nothing and audits nothing.
        $transition = (string) $locked->service_status === $requested->value ? null : $requested;

        return [$fields, $transition];
    }

    /**
     * The identifier columns to write, canonical, with no-ops removed.
     *
     * Two things are decided per column, both before anything is written:
     *
     *  - **the same value is not a change.** An account re-sending its own
     *    identifier — in another case, with or without the `ut` prefix — writes
     *    nothing, so a spelling the estate already holds is never churned.
     *  - **another account's value is a conflict**, named by column and by the
     *    account that holds it, and the whole write is refused.
     *
     * A cleared identifier releases the value and cannot collide.
     *
     * @param  array<string,mixed>  $fields
     * @return array<string,mixed>
     *
     * @throws ProviderWriteRefused `account_identifier_conflict`
     */
    private function identifierChanges(StarlinkAccount $locked, array $fields): array
    {
        foreach (self::IDENTIFIERS as $column) {
            if (! array_key_exists($column, $fields)) {
                continue;
            }

            $incoming = $this->canonicalIdentifier($column, $fields[$column]);
            if ($incoming === null) {
                // '' is a value to a unique index and two of them collide;
                // NULL stays distinct on every engine.
                $fields[$column] = null;

                continue;
            }

            $forms = $column === 'ut_number'
                ? UserTerminalId::lookupForms($incoming)
                : [mb_strtolower($incoming)];

            $stored = AccountIdentifier::normalize($locked->getAttribute($column));
            if ($stored !== null && in_array(mb_strtolower($stored), $forms, true)) {
                unset($fields[$column]);

                continue;
            }

            $owner = StarlinkAccount::query()
                ->whereKeyNot($locked->getKey())
                ->where(function ($query) use ($column, $forms): void {
                    foreach ($forms as $form) {
                        $query->orWhereRaw('LOWER('.$column.') = ?', [$form]);
                    }
                })
                ->value('id');

            if ($owner !== null) {
                throw ProviderWriteRefused::identifierConflict($column, (int) $owner);
            }

            $fields[$column] = $incoming;
        }

        return $fields;
    }

    /**
     * The stored form of one identifier, or null for an emptied one.
     *
     * The serial in the lookup form its unique index compares on; the UT in
     * the provider's own `ut` + lowercase-hex spelling when it is one; KIT and
     * ACC trimmed and otherwise exactly as sent — the same shapes the import,
     * the account form and the activation success write store, so the writers
     * cannot fork one column into two spellings.
     */
    private function canonicalIdentifier(string $column, mixed $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        return match ($column) {
            'serial_number' => SerialNumber::normalize((string) $raw) === '' ? null : SerialNumber::normalize((string) $raw),
            'ut_number' => UserTerminalId::canonical((string) $raw) ?? AccountIdentifier::normalize((string) $raw),
            default => AccountIdentifier::normalize((string) $raw),
        };
    }
}
