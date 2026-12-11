<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Resources;

use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IntakePartySupervisor */
final class IntakePartySupervisorResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'party_id' => $this->intake_party_id,
            'party_name' => $this->party?->name,
            'name' => $this->name,
            'telegram_id' => $this->telegram_id,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
