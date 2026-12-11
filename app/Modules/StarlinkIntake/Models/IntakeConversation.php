<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $telegram_id
 * @property string $command
 * @property string $step
 * @property int|null $telegram_wizard_message_id
 * @property array<string,mixed> $collected
 * @property bool $relay_suppressed
 * @property Carbon $expires_at
 */
final class IntakeConversation extends Model
{
    protected $fillable = [
        'telegram_id', 'command', 'step', 'collected', 'expires_at',
        // Presentation only: which bot message the wizard is drawn on. Kept out
        // of `collected`, which is the sender's answers and becomes the request.
        'telegram_wizard_message_id',
        // Routing state. Written through `forceFill` by the state machine, but
        // listed so a legitimate `create()` at the start of a conversation can
        // set the actor without a second write.
        'acting_user_id', 'selected_classification_id', 'selected_entity_id', 'selected_distribution_place_id', 'state_version',
        // Privacy only: may this draft reach the requester's support relay?
        // Decided by the server when the draft opens (`IntakeRelayPolicy`), never
        // read as authority, and kept out of `collected` for the reason above.
        'relay_suppressed',
    ];

    protected function casts(): array
    {
        return ['collected' => 'array', 'expires_at' => 'datetime', 'relay_suppressed' => 'boolean'];
    }
}
