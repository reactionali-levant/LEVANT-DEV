<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string|null $telegram_chat_id
 * @property string $telegram_user_id
 * @property int $topic_id
 * @property int|null $operator_id
 * @property int|null $party_id
 */
final class IntakeRelayThread extends Model
{
    protected $fillable = ['telegram_chat_id', 'telegram_user_id', 'topic_id', 'operator_id', 'classification_id', 'party_id'];

    protected function casts(): array
    {
        return ['topic_id' => 'integer'];
    }
}
