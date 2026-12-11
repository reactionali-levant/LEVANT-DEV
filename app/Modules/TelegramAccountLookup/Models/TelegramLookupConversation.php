<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A pending multiple-match selection for one chat.
 *
 * Holds account ids only. The chosen account is re-read through the scoped
 * query when the user answers — see AccountSearchService::findInScope.
 *
 * @property int $id
 * @property string $chat_id
 * @property int $user_id
 * @property string $query
 * @property array<int,int> $account_ids
 * @property int $page
 * @property Carbon $expires_at
 */
final class TelegramLookupConversation extends Model
{
    protected $fillable = ['chat_id', 'user_id', 'query', 'account_ids', 'page', 'expires_at'];

    protected function casts(): array
    {
        return ['account_ids' => 'array', 'page' => 'integer', 'expires_at' => 'datetime'];
    }

    public function hasExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    /** @return array<int,int> */
    public function ids(): array
    {
        return array_values(array_map('intval', $this->account_ids));
    }
}
