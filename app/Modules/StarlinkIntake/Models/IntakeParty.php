<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Modules\Accounts\Models\Classification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int|null $operator_id
 * @property int|null $group_id
 * @property bool $is_active
 * @property int|null $added_by_user_id
 */
final class IntakeParty extends Model
{
    protected $fillable = ['name', 'operator_id', 'group_id', 'is_active', 'added_by_user_id', 'classification_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(IntakeOperator::class, 'operator_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(IntakeGroup::class, 'group_id');
    }

    public function operators(): BelongsToMany
    {
        return $this->belongsToMany(IntakeOperator::class, 'intake_operator_party', 'intake_party_id', 'intake_operator_id')
            ->withTimestamps();
    }

    public function senders(): HasMany
    {
        return $this->hasMany(IntakeSender::class, 'party_id');
    }

    public function supervisors(): HasMany
    {
        return $this->hasMany(IntakePartySupervisor::class, 'intake_party_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(IntakeSubmission::class, 'party_id');
    }

    /**
     * Optional link to a managed classification.
     *
     * An intake party is a Telegram routing party — senders, supervisors,
     * operators, a group — and remains its own concept. This link only narrows
     * which classification its senders may file under; a party with no link can
     * still use any active one.
     */
    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }
}
