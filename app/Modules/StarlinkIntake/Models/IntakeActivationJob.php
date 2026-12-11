<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\Concerns\HasAccountHierarchy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class IntakeActivationJob extends Model
{
    use HasAccountHierarchy;

    /**
     * «الايميل مستخدم» on an attempt whose serial is its own account's: held
     * for internal handling, still active, nothing moved (owner decision,
     * 2026-09-29). See the 2026_09_29_000003 migration.
     */
    public const HOLD_EMAIL_USED_KNOWN_SERIAL = 'email_used_known_serial';

    protected $fillable = [
        'submission_id', 'attempt_number', 'starlink_account_id', 'intake_party_id',
        'classification_name_snapshot', 'device_type', 'package', 'identifier_type',
        'commercial_plan_id', 'commercial_plan_price_id', 'commercial_plan_name_snapshot', 'commercial_price_quote_id',
        'identifier_value', 'customer_name', 'entity', 'distribution_place', 'status',
        'processed_by_user_id', 'processed_at', 'failure_reason',
        'classification_id', 'entity_id', 'distribution_place_id',
    ];

    protected static function booted(): void
    {
        self::saving(function (self $job): void {
            $status = $job->status instanceof ActivationStatus
                ? $job->status
                : ActivationStatus::from((string) $job->status);
            $job->active_slot = $status->activeSlot();
        });
    }

    protected function casts(): array
    {
        return [
            'attempt_number' => 'integer',
            'device_type' => DeviceType::class,
            'package' => ActivationPackage::class,
            'status' => ActivationStatus::class,
            'active_slot' => 'integer',
            'processed_at' => 'datetime',
            'held_at' => 'datetime',
        ];
    }

    public function submission(): BelongsTo
    {
        return $this->belongsTo(IntakeSubmission::class, 'submission_id');
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(StarlinkAccount::class, 'starlink_account_id');
    }

    public function commercialPlan(): BelongsTo
    {
        return $this->belongsTo(CommercialPlan::class, 'commercial_plan_id');
    }

    public function commercialPlanPrice(): BelongsTo
    {
        return $this->belongsTo(CommercialPlanPrice::class, 'commercial_plan_price_id');
    }

    public function commercialPriceQuote(): BelongsTo
    {
        return $this->belongsTo(CommercialPriceQuote::class, 'commercial_price_quote_id');
    }

    /**
     * The classification this job was filed under.
     *
     * One relation, one meaning: routing, supervision and the account hierarchy
     * are the same record now. `hierarchyClassification()` is kept as an alias
     * for callers written against the transitional model.
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    /** @return array{classification:?string,entity:?string,distribution_place:?string} */
    protected function legacyHierarchyText(): array
    {
        return [
            'classification' => $this->classification_name_snapshot,
            'entity' => $this->entity,
            'distribution_place' => $this->distribution_place,
        ];
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by_user_id');
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(IntakeActivationDelivery::class, 'activation_job_id');
    }

    public function actions(): HasMany
    {
        return $this->hasMany(IntakeActivationAction::class, 'activation_job_id');
    }

    public function completionDeliveries(): HasMany
    {
        return $this->hasMany(IntakeActivationCompletionDelivery::class, 'activation_job_id');
    }

    public function heldBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'held_by_user_id');
    }

    public function operatorNotices(): HasMany
    {
        return $this->hasMany(IntakeActivationOperatorNotice::class, 'activation_job_id');
    }

    public function failurePrompts(): HasMany
    {
        return $this->hasMany(IntakeActivationFailurePrompt::class, 'activation_job_id');
    }
}
