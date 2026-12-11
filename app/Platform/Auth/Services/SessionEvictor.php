<?php

declare(strict_types=1);

namespace App\Platform\Auth\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Ends a person's signed-in browser sessions when their credentials change.
 *
 * Resetting a password, resetting 2FA and changing one's own password all
 * revoked the extension's bearer tokens and left every BROWSER session
 * signed in and 2FA-verified. A stolen session therefore outlived the very
 * act meant to recover the account — and after a 2FA reset it could enrol an
 * authenticator of its own, leaving the real owner challenged for a code they
 * do not have.
 *
 * Sessions live in the `database` driver's table, which carries `user_id`, so
 * deleting a person's rows is the whole eviction: the next request with that
 * cookie finds no session and is unauthenticated. Any other driver cannot be
 * evicted this way and is reported rather than silently treated as done.
 */
final class SessionEvictor
{
    /**
     * @param  string|null  $keepSessionId  the session making the change, kept
     *                                      when a person changes their own
     *                                      password; never an attacker's
     * @return int the number of sessions ended
     */
    public function evict(User $user, ?string $keepSessionId = null): int
    {
        if (config('session.driver') !== 'database') {
            Log::warning('auth.session_eviction.unsupported_driver', [
                'driver' => config('session.driver'),
                'user_id' => $user->id,
            ]);

            return 0;
        }

        return DB::connection(config('session.connection'))
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->when($keepSessionId !== null, fn ($query) => $query->where('id', '!=', $keepSessionId))
            ->delete();
    }
}
