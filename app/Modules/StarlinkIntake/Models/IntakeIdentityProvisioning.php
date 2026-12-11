<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\Entity;
use App\Platform\Auth\Models\UserInvite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What an accepted invitation still has to finish.
 *
 * The platform's invitation carries an email, a role and an optional chat id.
 * It knows nothing about which classification or entity the invitee lands in,
 * and that intent has to survive from the moment an administrator creates the
 * invite to the moment somebody clicks the link — so it is recorded here, one
 * row per invitation, and consumed once on acceptance.
 *
 * What is deliberately NOT here: the invitation token (only its hash exists,
 * and only on `user_invites`), the password, the TOTP secret, any recovery
 * code, any bot token or webhook secret. This row holds intent, never a
 * credential.
 *
 * `completed_at` is the idempotency key. A second acceptance of the same
 * invitation finds it set and does nothing, rather than issuing a second
 * assignment.
 *
 * @property int $id
 * @property int $user_invite_id
 * @property string $role
 * @property int|null $classification_id
 * @property int|null $entity_id
 * @property int|null $intake_sender_id an existing record to adopt, not duplicate
 * @property int|null $intake_party_supervisor_id
 * @property string|null $telegram_chat_id
 * @property int|null $created_by_user_id
 * @property Carbon|null $completed_at
 * @property int|null $completed_user_id
 */
final class IntakeIdentityProvisioning extends Model
{
    protected $table = 'intake_identity_provisionings';

    protected $fillable = [
        'user_invite_id', 'role', 'classification_id', 'entity_id', 'entity_ids',
        'intake_sender_id', 'intake_party_supervisor_id',
        'telegram_chat_id', 'created_by_user_id',
    ];

    protected function casts(): array
    {
        return ['completed_at' => 'datetime', 'entity_ids' => 'array'];
    }

    public function isCompleted(): bool
    {
        return $this->completed_at !== null;
    }

    public function invite(): BelongsTo
    {
        return $this->belongsTo(UserInvite::class, 'user_invite_id');
    }

    public function classification(): BelongsTo
    {
        return $this->belongsTo(Classification::class, 'classification_id');
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class, 'entity_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(IntakeSender::class, 'intake_sender_id');
    }

    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(IntakePartySupervisor::class, 'intake_party_supervisor_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
