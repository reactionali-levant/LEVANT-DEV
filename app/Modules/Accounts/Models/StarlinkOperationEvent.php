<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One row of «سجل عمليات Starlink» — append-only.
 *
 * Written only by `StarlinkOperationEventRecorder`. An update or a delete is
 * refused here, because the page is an investigation surface and a record
 * that can be rewritten after the fact is not one.
 *
 * @property int $id
 * @property string $event_uuid
 * @property string|null $client_digest
 * @property string|null $correlation_id
 * @property string $operation
 * @property string $source
 * @property string $result
 * @property int|null $starlink_account_id
 * @property string|null $account_number
 * @property string|null $account_name
 * @property string|null $serial_number
 * @property string|null $service_line_id
 * @property string|null $acc_number
 * @property int|null $performed_by_user_id
 * @property int|null $observed_by_user_id
 * @property string|null $previous_value
 * @property string|null $new_value
 * @property string|null $product_id
 * @property string|null $error_code
 * @property string|null $extension_version
 * @property array<string,mixed>|null $details
 * @property Carbon $occurred_at when it happened: see occurred_at_source
 * @property string $occurred_at_source client|server|received
 * @property string|null $client_occurred_at what the reporting client said, trusted or not: canonical UTC text, never ordered
 * @property Carbon|null $created_at when LEVANT received it
 */
final class StarlinkOperationEvent extends Model
{
    /** occurred_at is the reporting client's own operation time, which LEVANT trusted. */
    public const TIME_CLIENT = 'client';

    /** occurred_at is LEVANT's own time: an event LEVANT created itself. */
    public const TIME_SERVER = 'server';

    /**
     * occurred_at is only when LEVANT received a reported operation whose own
     * time could not be trusted — an upper bound on when it happened, never a
     * proven order against other events.
     */
    public const TIME_RECEIVED = 'received';

    public const OP_BILLING_CONTACT_CREATE = 'billing_contact_create';

    /** The employee kept the billing contact Starlink already holds. A decision, not a provider write. */
    public const OP_BILLING_CONTACT_KEEP = 'billing_contact_keep';

    public const OP_BILLING_CONTACT_REPLACE = 'billing_contact_replace';

    /**
     * The billing contact's Starlink roles were completed to Billing (1004) and
     * Technical (1002), every other role and custom role kept (owner ruling
     * 2026-11-16): `PUT …/accounts/contacts/{contactId}/access`, proven on
     * M1864. The values are role NAMES before and after, never an address.
     */
    public const OP_BILLING_CONTACT_ACCESS = 'billing_contact_access';

    public const OP_DATA_SHARING_CHANGE = 'data_sharing_change';

    public const OP_SERVICE_PAUSE = 'service_pause';

    /**
     * Starlink's own «Resume» on a line whose stop was SCHEDULED:
     * `PUT …/subscriptions/line/{ref}/resume`, proven 2026-09-27. It cancels a
     * pending stop on a line that never stopped — it is not a reactivation,
     * and the Extension offers no button for it; it is only observed.
     */
    public const OP_SERVICE_PAUSE_CANCELLED = 'service_pause_cancelled';

    public const OP_SERVICE_REACTIVATE = 'service_reactivate';

    public const OP_SERVICE_PLAN_CHANGE = 'service_plan_change';

    /**
     * A subscription update seen on Starlink's own page that could not be
     * classified: the state before it was not observed, or it was scheduled.
     * Recorded as what it provably is rather than labelled a reactivation or
     * a plan change it may not have been.
     */
    public const OP_SUBSCRIPTION_UPDATE = 'subscription_update';

    /**
     * A Priority line's data blocks changed with Starlink's own editor
     * (2026-11-11): «add to current cycle» (`PUT …/line/{ref}/recurring-data`,
     * `applyToCurrentMonth`) or the monthly amount for the next cycle
     * (`POST …/data-pool/{pool}/bulk-reserved-data-blocks`). Its details keep
     * which path, whether it applied to this cycle and the target blocks —
     * the evidence a later sync needs to tell an upgrade applied now from a
     * one-off top-up beside a scheduled change (ProviderCurrentCycleUpgradeProof).
     */
    public const OP_DATA_BLOCK_CHANGE = 'data_block_change';

    public const CHANGE_PATH_RECURRING_DATA = 'recurring_data';

    public const CHANGE_PATH_BULK_RESERVED = 'bulk_reserved';

    public const OP_EXTERNAL_SERVICE_STATE = 'external_service_state_observed';

    public const OP_EXTERNAL_PLAN_CHANGE = 'external_plan_change_observed';

    /**
     * A live sync READ the line stopped: Starlink's own state at that moment,
     * observed — not a change, and nobody's operation. Recorded the first time
     * a sync reads a line stopped since it last came back, whether or not
     * LEVANT's column moved: a stop a scheduled pause explains, or one LEVANT
     * already held, writes no external observation, and without this nothing
     * would remain to say Starlink really had the line stopped
     * (`ProviderStopReading`). It is the evidence a reactivation payment
     * needs; a pause that was only SCHEDULED to have happened is not.
     */
    public const OP_SERVICE_STOP_OBSERVED = 'service_stop_observed';

    /**
     * A live sync READ the line held back over an unpaid bill: suspended, not
     * paused, with Starlink's billing category for the account in the same
     * read. LEVANT keeps the status it held through such a hold, so this is
     * the only record of it (`ProviderSuspensionReading`) — and the
     * reason a later return is not taken for a reactivation the supplier owes
     * (`ReactivationStopEvidence`).
     */
    public const OP_SERVICE_BILLING_SUSPENSION_OBSERVED = 'service_billing_suspension_observed';

    /**
     * A live sync READ the line suspended, not paused, and could not confirm
     * why: another category, none, a failed read, or an Extension before
     * 0.22.0 that never reads them. Not a pause, and not service either: LEVANT
     * keeps its status (owner, 2026-11-15), and like a billing hold this
     * reading is the only record of it — and the reason a later return is not
     * taken for a reactivation the supplier owes (`ReactivationStopEvidence`).
     * `details.suspension_evidence` says what was missing.
     */
    public const OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED = 'service_suspension_unconfirmed_observed';

    /** A suspension LEVANT wrote no status for (`ProviderSuspensionReading`). */
    public const SUSPENSION_READINGS = [
        self::OP_SERVICE_BILLING_SUSPENSION_OBSERVED,
        self::OP_SERVICE_SUSPENSION_UNCONFIRMED_OBSERVED,
    ];

    /** Why a stop reading saw the line stopped (`details.stop_cause`). */
    public const STOP_CAUSE_PAUSED = 'paused';

    /**
     * Written only before a suspension stopped writing «إيقاف مؤقت» (between
     * #146 and the fail-safe that followed it); still read, never written.
     */
    public const STOP_CAUSE_SUSPENDED = 'suspended';

    public const STOP_CAUSE_INACTIVE = 'inactive';

    /** What an operator's client may report. The two external kinds are the server's alone. */
    public const REPORTABLE_OPERATIONS = [
        self::OP_BILLING_CONTACT_CREATE,
        self::OP_BILLING_CONTACT_KEEP,
        self::OP_BILLING_CONTACT_REPLACE,
        self::OP_BILLING_CONTACT_ACCESS,
        self::OP_DATA_SHARING_CHANGE,
        self::OP_SERVICE_PAUSE,
        self::OP_SERVICE_PAUSE_CANCELLED,
        self::OP_SERVICE_REACTIVATE,
        self::OP_SERVICE_PLAN_CHANGE,
        self::OP_SUBSCRIPTION_UPDATE,
        self::OP_DATA_BLOCK_CHANGE,
    ];

    /**
     * Changes made OUTSIDE LEVANT, directly in Starlink, that a later sync
     * found. Nobody performed them as far as LEVANT knows: they carry an
     * observer, never a performer.
     */
    public const EXTERNAL_OPERATIONS = [self::OP_EXTERNAL_SERVICE_STATE, self::OP_EXTERNAL_PLAN_CHANGE];

    /**
     * Starlink's state as a live sync READ it — the expected state, observed.
     * Never a change made outside LEVANT, and never somebody's operation: an
     * observer, no performer, and the page says so.
     */
    public const PROVIDER_READINGS = [self::OP_SERVICE_STOP_OBSERVED, ...self::SUSPENSION_READINGS];

    public const OPERATIONS = [
        ...self::REPORTABLE_OPERATIONS,
        ...self::EXTERNAL_OPERATIONS,
        ...self::PROVIDER_READINGS,
    ];

    /** A button the Extension drew. */
    public const SOURCE_EXTENSION = 'extension_action';

    /** Starlink's own page, observed by the Extension while the employee used it. */
    public const SOURCE_STARLINK_UI = 'starlink_ui';

    /** A live sync: a change nobody recorded, or the state it read. */
    public const SOURCE_PROVIDER_SYNC = 'provider_sync';

    public const REPORTABLE_SOURCES = [self::SOURCE_EXTENSION, self::SOURCE_STARLINK_UI];

    public const SOURCES = [...self::REPORTABLE_SOURCES, self::SOURCE_PROVIDER_SYNC];

    public const RESULT_SUCCESS = 'success';

    public const RESULT_FAILURE = 'failure';

    /** Starlink accepted the write and the read-back could not confirm it. Never retried blindly. */
    public const RESULT_VERIFICATION_UNKNOWN = 'verification_unknown';

    public const RESULT_OBSERVED = 'observed';

    /** Which reactivation: an ENDED line on its own product, or a line the employee put into Standby. */
    public const PATH_ENDED_LINE = 'ended_line';

    public const PATH_STANDBY = 'standby';

    public const REPORTABLE_RESULTS = [self::RESULT_SUCCESS, self::RESULT_FAILURE, self::RESULT_VERIFICATION_UNKNOWN];

    public const RESULTS = [...self::REPORTABLE_RESULTS, self::RESULT_OBSERVED];

    protected $table = 'starlink_operation_events';

    protected $guarded = ['*'];

    protected static function booted(): void
    {
        self::updating(static function (): never {
            throw new LogicException('Starlink operation events are append-only.');
        });
        self::deleting(static function (): never {
            throw new LogicException('Starlink operation events are append-only.');
        });
    }

    /** @return BelongsTo<User, $this> */
    public function performer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function observer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'observed_by_user_id');
    }

    protected function casts(): array
    {
        return [
            'details' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
