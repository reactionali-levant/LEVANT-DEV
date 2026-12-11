<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One supplier payment, as the person who made it recorded it.
 *
 * A correction EDITS this row and a delete removes it logically. That reversed
 * on the owner's ruling after they tested the append-only version against real
 * invoices: a superseding row read as a second payment to everybody looking at
 * the screen. The before-and-after lives in `audit_events`, which makes that
 * audit row the only record a number ever changed — see
 * `ProviderBillingCorrectionService` for the amount and
 * `ProviderBillingFullCorrectionService` for the business fields. Legacy
 * append-only chains still exist and still read correctly; `current()` below is
 * where both markers are honoured.
 *
 * `billing_period_month` and `billing_due_date` come from the provider's
 * PUBLISHED current cycle, not from payment history — the attempt-history
 * resolver that once decided them is withdrawn, and the reason codes it wrote
 * survive only as stored history.
 *
 * @property int $id
 * @property string $public_id
 * @property string $submission_uuid
 * @property int|null $starlink_account_id
 * @property string $acc_snapshot
 * @property string $billing_account
 * @property string|null $account_billing_account_snapshot
 * @property string $amount_usd
 * @property string $billing_month
 * @property string $match_state
 * @property string|null $supplier_note
 */
final class ProviderBillingEntry extends Model
{
    /** The ACC matched a live account, on the mailbox that was captured. */
    public const MATCHED = 'matched';

    /**
     * Which of the three provider operations this row records.
     *
     * `billing_account` is the aggregate `bg-*` mailbox workflow — the server
     * assigns it and a client cannot ask for it. The other two are the direct
     * path, where the supplier states what they were paying for because nothing
     * else in the system knows: the account may not exist in LEVANT at all.
     *
     * Nullable on history. These classifications did not exist when the earlier
     * rows were captured, and inventing one for them would be fabricating
     * financial history — null is the honest value for "captured before this
     * distinction existed".
     */
    public const OPERATION_BILLING_ACCOUNT = 'billing_account';

    public const OPERATION_NEW_ACTIVATION = 'new_activation';

    public const OPERATION_TRANSFER_OR_RENEWAL = 'transfer_or_renewal';

    /** The two a direct capture may claim. `billing_account` is server-only. */
    public const DIRECT_OPERATIONS = [
        self::OPERATION_NEW_ACTIVATION,
        self::OPERATION_TRANSFER_OR_RENEWAL,
    ];

    public const OPERATIONS = [
        self::OPERATION_BILLING_ACCOUNT,
        self::OPERATION_NEW_ACTIVATION,
        self::OPERATION_TRANSFER_OR_RENEWAL,
    ];

    /** No account carries this ACC. The money is still recorded. */
    public const UNMATCHED = 'unmatched';

    /**
     * The ACC matched, but the account sat on a different billing mailbox.
     *
     * What the capture SAW, kept as evidence — whether the row still needs a
     * person is `ProviderBillingAttention`'s answer against the account now.
     * Never a correction: the allocator owns which mailbox an account belongs
     * to, and a payment is not evidence about allocation.
     */
    public const MISMATCH = 'billing_account_mismatch';

    /** @var list<string> */
    public const MATCH_STATES = [self::MATCHED, self::UNMATCHED, self::MISMATCH];

    /*
     * How much this row knows about WHICH Starlink invoice the payment settled.
     *
     * `match_state` answers a different question — whether the ACC names an
     * account LEVANT knows. A row can be perfectly `matched` and still have no
     * idea which invoice was paid, which is exactly the state every row in
     * production is in today.
     */

    /** The provider named the payment and the invoices, and both resolved. */
    public const ATTRIBUTION_ATTRIBUTED = 'attributed';

    /**
     * The payment exists; its applied invoices had not appeared yet.
     *
     * Starlink publishes the relationship a short time after the charge, so
     * this is an ordinary, expected state and never a reason to refuse the
     * money. Losing a recorded payment because the provider was slow would be
     * a far worse defect than not yet knowing its invoice.
     */
    public const ATTRIBUTION_PENDING = 'pending';

    /** The provider offered no invoice relationship for this payment at all. */
    public const ATTRIBUTION_UNAVAILABLE = 'unavailable';

    /**
     * Exact identifiers contradict each other — an applied invoice belongs to a
     * different ACC than the one captured.
     *
     * Recorded, never resolved. Picking one of two contradicting facts is how a
     * payment gets attributed to somebody else's invoice.
     */
    public const ATTRIBUTION_CONFLICT = 'conflict';

    /**
     * Captured before attribution existed.
     *
     * The default, and the honest answer for history: those rows carry a
     * `due_date` taken from the account's NEXT due date, so it describes an
     * invoice that was not the one paid. Not repaired by migration — see
     * `2026_09_10_000001_create_provider_billing_entry_invoices`.
     */
    public const ATTRIBUTION_LEGACY = 'legacy';

    /** @var list<string> */
    public const ATTRIBUTION_STATES = [
        self::ATTRIBUTION_ATTRIBUTED,
        self::ATTRIBUTION_PENDING,
        self::ATTRIBUTION_UNAVAILABLE,
        self::ATTRIBUTION_CONFLICT,
        self::ATTRIBUTION_LEGACY,
    ];

    protected $table = 'provider_billing_entries';

    /**
     * Deliberately empty.
     *
     * Every column here is either a snapshot of provider truth or a decision the
     * server made. A financial row is never assembled from request input, so
     * there is no mass-assignment surface to get wrong — the capture service
     * sets each attribute by name.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /** @return array<string,string> */
    protected function casts(): array
    {
        return [
            // Strings, not floats. `decimal:` keeps the exact scale through
            // PHP, which is the whole reason the column is DECIMAL.
            'amount_usd' => 'decimal:2',
            'provider_amount' => 'decimal:2',
            'due_date' => 'date',
            // The day the payment was recorded. Inherited by a correction, so a
            // restatement stays on the day of the payment it restates.
            'paid_on' => 'date',
            'recorded_at' => 'datetime',
            /*
             * The billing CYCLE this payment is for, snapshotted at
             * registration — distinct from `billing_month`, which is the month
             * the money is filed under. See the 2026-09-12 migration.
             */
            'billing_due_date' => 'date',
            'billing_cycle_next_boundary_on' => 'date',
            'billing_day_of_month' => 'integer',
            'billing_period_anchor_failed_at' => 'datetime',
            'billing_period_previous_paid_at' => 'datetime',
            'provider_paid_at' => 'datetime',
            'superseded_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<StarlinkAccount,$this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    /** @return BelongsTo<User,$this> */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    /**
     * The Starlink invoices this payment settled.
     *
     * Usually one; an array by contract, because `appliedInvoiceNumbers` is one
     * and a payment clearing two overdue months is a case the provider produces.
     * Ordered by due date so every consumer — table, export, day grouping —
     * presents them the same way without each choosing an order.
     *
     * @return HasMany<ProviderBillingEntryInvoice,$this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(ProviderBillingEntryInvoice::class, 'provider_billing_entry_id')
            ->orderBy('invoice_due_at')
            ->orderBy('invoice_number');
    }

    /**
     * The rows that count.
     *
     * Every total, export and duplicate probe reads through this. A superseded
     * row keeps all its values and stops being current; a deleted one does the
     * same. Neither marker is written by a correction any more — that edits the
     * row in place — and both still have to be honoured, because production
     * holds chains from when one of them was the correction mechanism.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCurrent(Builder $query): Builder
    {
        /*
         * Two markers, one meaning: this row counts.
         *
         * `superseded_at` is the legacy append-only chain — production still
         * holds those and they still read correctly. `deleted_at` is the
         * logical removal that replaced "there is no delete".
         *
         * Both live HERE rather than at each call site because this scope is
         * the single choke point every total, export, daily breakdown, ledger
         * page and duplicate probe already reads through. A consumer that
         * forgot one of them would quietly count money twice, and there is
         * nowhere to forget it.
         */
        return $query->whereNull('superseded_at')->whereNull('deleted_at');
    }

    public function isCurrent(): bool
    {
        return $this->superseded_at === null && $this->deleted_at === null;
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /*
     * `needsReview()` used to live here as `match_state !== MATCHED`.
     *
     * It was written when an unmatched ACC was the only thing worth a person's
     * attention, and it survived as a SECOND definition after the authority
     * moved — today to `ProviderBillingAttention`, which judges a row against
     * its account as it stands rather than against this column. Two
     * definitions of "needs review" cannot both be right, and the narrower one
     * answering `false` for a row the queue lists is the failure that hides
     * work.
     *
     * It had no callers, so it is deleted rather than delegated: one authority,
     * reachable one way. `match_state` itself stays: it is what the capture or
     * the last full correction saw, kept as evidence.
     */
}
