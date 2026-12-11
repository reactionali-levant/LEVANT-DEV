<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\AvailabilityStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * The single unified account record. One row carries four responsibilities,
 * and every column belongs to exactly one of the CATEGORY_* lists below.
 * Workflows must only write the categories they own; that separation is what
 * stops an activation failure from erasing operational data.
 *
 * @property int $id
 * @property string $account_number
 * @property string|null $type
 * @property string|null $account_name
 * @property string|null $serial_number
 * @property string|null $kit_number
 * @property string|null $ut_number
 * @property string|null $acc_number
 * @property string|null $service_status broad operational condition
 * @property string|null $inventory_service_status machine-critical allocation value
 * @property DeviceType|null $device_type
 * @property AllocationStatus $allocation_status
 * @property AvailabilityStatus $availability_status
 * @property string|null $pending_classification_name
 * @property string|null $pending_classification_hash
 * @property int|null $classification_id
 * @property int|null $entity_id
 * @property int|null $distribution_place_id
 * @property string|null $notes
 * @property int|null $commercial_plan_id
 * @property int|null $commercial_plan_price_id
 * @property int|null $commercial_price_quote_id
 * @property string|null $row_color
 * @property bool $is_active
 */
final class StarlinkAccount extends Model
{
    /** Serialize review invalidation with every Eloquent account update, including saveQuietly. */
    protected function performUpdate(Builder $query)
    {
        return DB::transaction(function () use ($query) {
            // Account-first order, identical to provider binding and event recording.
            static::query()->whereKey($this->getKey())->lockForUpdate()->first();
            $changed = $this->isDirty();
            $saved = parent::performUpdate($query);
            if ($saved && $changed) {
                DB::table('provider_upgrade_review_states')
                    ->where('starlink_account_id', $this->getKey())->increment('generation');
            }

            return $saved;
        });
    }

    protected $table = 'starlink_accounts';

    /**
     * Column ownership. A workflow may only write the categories it owns:
     * activation touches INVENTORY + RESERVATION_SNAPSHOT and writes COMMERCIAL
     * only when activation succeeds. It never owns OPERATIONAL, FINANCIAL or
     * MANUAL. Asserted by
     * tests/Feature/Accounts/ActivationFailurePreservesOperationalDataTest.php.
     */
    public const CATEGORY_IDENTITY = [
        'account_number', 'account_name', 'device_type', 'type',
        'serial_number', 'kit_number', 'ut_number', 'acc_number',
    ];

    public const CATEGORY_INVENTORY = [
        'intake_party_id', 'allocation_status', 'allocation_order',
        'inventory_service_status', 'pending_classification_name', 'pending_classification_hash',
        'activated_at', 'activated_by_user_id',
    ];

    public const CATEGORY_RESERVATION_SNAPSHOT = [
        'entity', 'distribution_place', 'package', 'reserved_at', 'manual_package_confirmed_at',
    ];

    public const CATEGORY_OPERATIONAL = [
        'classification_id', 'entity_id', 'distribution_place_id',
        'pending_entity_name', 'pending_entity_hash',
        'pending_distribution_place_name', 'pending_distribution_place_hash',
        'availability_status', 'service_status', 'ownership_type', 'is_active',
    ];

    /*
     * `financial_value_amount` belongs here and was missing.
     *
     * Every column belongs to exactly one category, and the price belonged to
     * none — so the one rule these constants exist to state ("a workflow may
     * only write the categories it owns") said nothing about the account's
     * price. It is listed by its DATABASE column name, like every other entry
     * here; `SENSITIVE_FIELDS` below uses the SPA's `financial_value` key
     * instead, because that gate is written against the table-column key.
     *
     * Pre-existing, not a consequence of the currency drop: the currency
     * column was never listed here either.
     */
    public const CATEGORY_FINANCIAL = [
        'financial_status', 'billing_account', 'payment_due_date', 'payment_date', 'ameen_code',
        'financial_value_amount',
    ];

    /** The current customer-facing commercial plan and its frozen selling price. */
    public const CATEGORY_COMMERCIAL = ['commercial_plan_id', 'commercial_plan_price_id', 'commercial_price_quote_id'];

    public const CATEGORY_MANUAL = ['notes', 'row_color'];

    public const CATEGORY_PROVENANCE = [
        'origin', 'source_reference', 'created_by_user_id', 'updated_by_user_id',
    ];

    /** Fields omitted from responses without starlink-accounts.sensitive-fields.view. */
    /**
     * `financial_value` is the table-column key, not a database column: it names
     * the cell the SPA renders `financial_value_amount` into. It belongs here
     * for the same reason `financial_status` does — it is the price, parsed out
     * of that same line — and being here is what removes it from a
     * non-sensitive viewer's column list, sort keys and payload together.
     *
     * It used to say "the amount and the currency are two columns rendered as
     * one cell". There is one column now; the key survives because it is what
     * the sensitive-field gate is written against, not because there is still a
     * pair to combine.
     */
    public const SENSITIVE_FIELDS = ['financial_status', 'financial_value', 'billing_account', 'ameen_code'];

    /** The one `SENSITIVE_FIELDS` key that is not itself a database column. */
    private const SENSITIVE_FIELD_COLUMNS = ['financial_value' => 'financial_value_amount'];

    /**
     * The database columns behind `SENSITIVE_FIELDS` — what a WRITE is gated on.
     *
     * Derived, not listed a second time. `SENSITIVE_FIELDS` is written against
     * the table's keys, and a writer comparing its columns against those keys
     * would find the price "not sensitive": Smart Import wrote all four of
     * these for an importer the account page refuses them to. A field added to
     * `SENSITIVE_FIELDS` is gated on every write path that asks this.
     *
     * @return list<string>
     */
    public static function sensitiveColumns(): array
    {
        return array_map(
            static fn (string $field): string => self::SENSITIVE_FIELD_COLUMNS[$field] ?? $field,
            self::SENSITIVE_FIELDS,
        );
    }

    /**
     * Trust-bearing and workflow-owned columns stay out of $fillable; they are
     * written through services with forceFill. See .claude/rules/laravel-api.md §7.
     *
     * `account_number` is one of them. It is the immutable business key — the
     * update request refuses it, and every account screen, request and report
     * is filed under it — yet it sat on this list, so any `fill()` or
     * `update()` handed an array could renumber an account silently. A new row
     * gets its number through `createWithNumber()`; an existing row keeps its
     * number, and a correction will be its own audited admin action.
     */
    protected $fillable = [
        'type',
        'account_name',
        'serial_number',
        'kit_number',
        'ut_number',
        'acc_number',
        'service_status',
    ];

    /**
     * Insert a NEW account, business number included.
     *
     * The one mass-assignment path that may set `account_number`, and it can
     * only ever insert: there is no row for it to renumber. Everything else in
     * `$attributes` is filled under the ordinary `$fillable` rules, exactly as
     * `create()` would. The services that open accounts for real
     * (`UnifiedAccountService`, the import) build theirs with `forceFill()`
     * after their own validation; this is for seeders and tests.
     *
     * @param  array<string,mixed>  $attributes
     */
    public static function createWithNumber(array $attributes): self
    {
        $account = new self;
        if (array_key_exists('account_number', $attributes)) {
            $account->forceFill(['account_number' => $attributes['account_number']]);
        }
        $account->fill(array_diff_key($attributes, ['account_number' => true]));
        $account->save();

        return $account;
    }

    protected function casts(): array
    {
        return [
            'device_type' => DeviceType::class,
            'allocation_status' => AllocationStatus::class,
            'availability_status' => AvailabilityStatus::class,
            'allocation_order' => 'integer',
            'reserved_at' => 'datetime',
            'activated_at' => 'datetime',
            'manual_package_confirmed_at' => 'datetime',
            'payment_due_date' => 'date',
            // Two places, always. SQLite hands back `95` and MySQL `95.00` for
            // the same stored value, and a column that renders differently per
            // engine is one the table sorts and compares differently per
            // engine too.
            'financial_value_amount' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    // The service_status -> inventory_service_status mirror that lived here
    // was removed with Activation V2: `service_status` is the single business
    // source of truth for activation eligibility, nothing reads the machine
    // column for new decisions, and the shim was the reason every careful
    // writer needed saveQuietly(). The column itself is dropped in the
    // contract phase.

    public function classificationRecord(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    public function commercialPlan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    public function commercialPlanPrice(): BelongsTo
    {
        return $this->belongsTo(CommercialPlanPrice::class, 'commercial_plan_price_id');
    }

    /** The frozen configuration price, for an account sold a data-block configuration. */
    public function commercialPriceQuote(): BelongsTo
    {
        return $this->belongsTo(CommercialPriceQuote::class, 'commercial_price_quote_id');
    }

    public function entityRecord(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'entity_id');
    }

    public function distributionPlaceRecord(): BelongsTo
    {
        return $this->belongsTo(DistributionPlace::class, 'distribution_place_id');
    }

    public function hasUnresolvedHierarchy(): bool
    {
        return $this->pending_classification_hash !== null
            || $this->pending_entity_hash !== null
            || $this->pending_distribution_place_hash !== null;
    }

    /**
     * The classification that owns this account's allocation bucket.
     *
     * Identical to `classificationRecord()`; both are kept because callers exist
     * for each name, and they can only agree now that there is one owner.
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    public function activationJobs(): HasMany
    {
        return $this->hasMany(IntakeActivationJob::class, 'starlink_account_id');
    }

    public function activeActivationJob(): HasOne
    {
        return $this->hasOne(IntakeActivationJob::class, 'starlink_account_id')->where('active_slot', 1);
    }

    public function activatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by_user_id');
    }

    /** @param Builder<StarlinkAccount> $query */
    public function scopeSearch(Builder $query, ?string $term, bool $withPendingNames = true): void
    {
        $term = trim((string) $term);
        if ($term === '') {
            return;
        }

        // The pending import name only for a reader whose projection carries
        // it: a match on a field the row never shows discloses it.
        $columns = ['account_number', 'account_name', 'serial_number', 'kit_number', 'ut_number', 'acc_number', 'service_status', 'type'];
        if ($withPendingNames) {
            $columns[] = 'pending_classification_name';
        }

        $query->where(function (Builder $q) use ($term, $columns): void {
            foreach ($columns as $column) {
                $q->orWhere($column, 'like', '%'.$term.'%');
            }
            $q->orWhereHas('commercialPlan', fn (Builder $plan) => $plan
                ->where('name_ar', 'like', '%'.$term.'%')->orWhere('key', 'like', '%'.$term.'%'));
            // Configuration labels are frozen: a catalog rename must not make
            // the name displayed on the row unsearchable. Match only a quote
            // belonging to the account's linked plan, as presentation does.
            $q->orWhereHas('commercialPriceQuote', fn (Builder $quote) => $quote
                ->whereColumn('commercial_price_quotes.commercial_plan_id', 'starlink_accounts.commercial_plan_id')
                ->where('name_snapshot', 'like', '%'.$term.'%'));
        });
    }

    public function providerServiceSchedule(): HasOne
    {
        return $this->hasOne(ProviderServiceSchedule::class);
    }
}
