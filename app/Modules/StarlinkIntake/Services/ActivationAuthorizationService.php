<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;

final readonly class ActivationAuthorizationService
{
    public function __construct(private PlatformPermissionService $permissions) {}

    public function lockProcessor(string $telegramChatId): ?User
    {
        if (DB::transactionLevel() < 1 || preg_match('/^\d{1,32}$/', $telegramChatId) !== 1) {
            return null;
        }

        $user = User::query()->where('telegram_chat_id', $telegramChatId)->lockForUpdate()->first();

        return $this->authorised($user);
    }

    /**
     * The same check for somebody already identified by a web session.
     *
     * A chat id is how Telegram names a person; a signed-in session already
     * names them, and more strongly. So the identification step differs and the
     * authority test does not: the row is re-read under the lock, and it must
     * still be enabled and still hold the processing permission at the moment
     * the transition runs — not merely when the page was rendered.
     */
    public function lockProcessorUser(User $actor): ?User
    {
        if (DB::transactionLevel() < 1) {
            return null;
        }

        return $this->authorised(User::query()->whereKey($actor->id)->lockForUpdate()->first());
    }

    private function authorised(?User $user): ?User
    {
        if ($user === null || $user->disabled_at !== null
            || ! $this->permissions->allows($user, PlatformPermissionService::ACTIVATIONS_PROCESS)) {
            return null;
        }

        return $user;
    }
}
