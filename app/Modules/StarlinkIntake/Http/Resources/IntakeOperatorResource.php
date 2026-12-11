<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Resources;

use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Platform\Auth\Services\IntakeIdentityLinkGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin IntakeOperator */
final class IntakeOperatorResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'user_email' => $this->user?->email,
            /*
             * Read-only: the mirror of the user's chat, null for the `pending:`
             * placeholder. Changed only by relinking the user (2026-10-17).
             */
            'telegram_id' => IntakeIdentityLinkGuard::chatOf($this->telegram_id),
            /*
             * The group this Operator's Classifications' Senders' private
             * conversations are relayed into, and whether that relay is on
             * (restored 2026-10-22). Operational configuration an administrator
             * must see to verify routing; not a secret.
             */
            'relay_chat_id' => $this->relay_chat_id,
            'relay_chat_title' => $this->relay_chat_title,
            'relay_enabled' => (bool) $this->relay_enabled,
            'telegram_state' => $this->telegramState(),
            'is_active' => $this->is_active,
            /*
             * The Hermes org-wide operator serves every classification and holds
             * no pivot rows, so without this flag the admin screen would show it
             * as serving zero branches while it actually works the whole estate.
             */
            'operates_all_classifications' => (bool) $this->operates_all_classifications,
            /*
             * Every Classification this operator serves.
             *
             * Plural because the pivot always was, and the admin screen had no
             * way to see it: the set was only visible one classification page
             * at a time, which is the wrong direction for the question "which
             * branches does this person cover".
             *
             * Retired classifications are included and flagged rather than
             * hidden — an assignment that no longer authorises anything is
             * exactly what an administrator needs to see in order to clear it.
             */
            'classifications' => $this->whenLoaded(
                'assignedClassifications',
                fn () => $this->assignedClassifications
                    ->sortBy('id')
                    ->map(fn (Classification $classification): array => [
                        'id' => (int) $classification->getKey(),
                        'name' => (string) $classification->name,
                        'is_active' => (bool) $classification->is_active,
                    ])->values()->all(),
                [],
            ),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * `linked`: the row answers on its user's chat. `unlinked`: the user has
     * no chat, so the row answers to nothing until one is linked on the Users
     * page. `drifted`: the row's chat is not its user's — written before the
     * rows followed their user — so the bot does not answer it; relinking the
     * user repairs it.
     *
     * @return 'linked'|'unlinked'|'drifted'
     */
    private function telegramState(): string
    {
        $row = IntakeIdentityLinkGuard::chatOf($this->telegram_id);
        $user = IntakeIdentityLinkGuard::chatOf($this->user?->telegram_chat_id);

        return match (true) {
            $row !== $user => 'drifted',
            $row === null => 'unlinked',
            default => 'linked',
        };
    }
}
