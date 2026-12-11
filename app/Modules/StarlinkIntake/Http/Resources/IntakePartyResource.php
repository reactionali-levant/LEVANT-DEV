<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Resources;

use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IntakeParty */
final class IntakePartyResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'group_id' => $this->group_id,
            'group_name' => $this->group?->name,
            'operator_id' => $this->operator_id,
            'operator_name' => $this->operator?->user?->name,
            'operator_ids' => $this->whenLoaded('operators', fn () => $this->operators->pluck('id')->values()->all(), []),
            'operators' => $this->whenLoaded('operators', fn () => $this->operators->map(fn ($operator): array => [
                'id' => $operator->id,
                'name' => $operator->user?->name,
                'telegram_id' => $operator->telegram_id,
                'is_active' => $operator->is_active,
            ])->values()->all(), []),
            // Optional link narrowing which classification this party's senders
            // may file under. Null means "any active classification".
            'classification_id' => $this->classification_id,
            'classification_name' => $this->classification?->name,
            'is_active' => $this->is_active,
            'senders_count' => $this->whenCounted('senders'),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
