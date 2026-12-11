<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Resources;

use App\Modules\StarlinkIntake\Models\IntakeGroup;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IntakeGroup */
final class IntakeGroupResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'telegram_chat_id' => $this->telegram_chat_id,
            'thread_new_activation' => $this->thread_new_activation,
            'thread_fault' => $this->thread_fault,
            'thread_password_change' => $this->thread_password_change,
            'thread_violations' => $this->thread_violations,
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
