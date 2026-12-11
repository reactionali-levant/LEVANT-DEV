<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property string $telegram_id
 * @property string|null $relay_chat_id
 * @property string|null $relay_chat_title
 * @property bool $relay_enabled
 * @property bool $is_active
 * @property bool $operates_all_classifications
 * @property int|null $added_by_user_id
 */
final class IntakeOperator extends Model
{
    // `operates_all_classifications` is deliberately NOT fillable: it widens an
    // operator to the whole estate (the Hermes org-wide operator), so it is set
    // only with forceFill by the audited `intake:hermes-operator` command, never
    // by mass assignment and never by an admin endpoint. That command's
    // preconditions (a non-interactive, credential-less, Telegram-less identity)
    // are the pre-go-live gate in docs/project/OPERATIONS.md § 2, and
    // `intake:verify-identities` warns when a flagged operator breaks them.
    protected $fillable = ['user_id', 'telegram_id', 'relay_chat_id', 'relay_chat_title', 'relay_enabled', 'is_active', 'added_by_user_id'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'relay_enabled' => 'boolean', 'operates_all_classifications' => 'boolean'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function parties(): HasMany
    {
        return $this->hasMany(IntakeParty::class, 'operator_id');
    }

    /** The classifications this operator serves. */
    public function assignedClassifications(): BelongsToMany
    {
        return $this->belongsToMany(Classification::class, 'intake_operator_party', 'intake_operator_id', 'classification_id')
            ->withTimestamps();
    }
}
