<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Concerns\NormalizesName;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * @property int $id
 * @property string $name
 * @property string $name_normalized
 * @property bool $is_active
 * @property bool $telegram_show_entity_names
 * @property bool $new_activation_book_number_enabled
 */
final class Classification extends Model
{
    use NormalizesName;

    /**
     * `telegram_show_entity_names` is deliberately absent.
     *
     * It decides whether this branch's names are allowed to cross a third
     * party's servers, so it is set through `MasterDataService::update()` —
     * which authorises the actor, takes the row lock and writes the audit entry
     * — and never by mass assignment from a request payload. So is
     * `new_activation_book_number_enabled`, for the same reasons: it changes
     * what every sender of this Classification is asked.
     */
    protected $fillable = ['name', 'short_name', 'code'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'telegram_show_entity_names' => 'boolean',
            'new_activation_book_number_enabled' => 'boolean',
        ];
    }

    public function entities(): HasMany
    {
        return $this->hasMany(Entity::class);
    }

    public function distributionPlaces(): HasManyThrough
    {
        return $this->hasManyThrough(DistributionPlace::class, Entity::class);
    }

    public function accounts(): HasMany
    {
        return $this->hasMany(StarlinkAccount::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    // ---- Telegram intake configuration this classification owns -------------
    //
    // These four relations were the intake party's. They live here now, which is
    // why there is no separate Intake Parties page: one record, one owner.

    /** The Telegram group requests for this classification route to. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(IntakeGroup::class, 'intake_group_id');
    }

    /** Telegram accounts allowed to file requests under this classification. */
    public function senders(): HasMany
    {
        return $this->hasMany(IntakeSender::class);
    }

    /** Telegram users who may approve activations for this classification. */
    public function supervisors(): HasMany
    {
        return $this->hasMany(IntakePartySupervisor::class);
    }

    /** Internal operators who serve this classification. */
    public function operators(): BelongsToMany
    {
        return $this->belongsToMany(
            IntakeOperator::class,
            'intake_operator_party',
            'classification_id',
            'intake_operator_id',
        )->withTimestamps();
    }
}
