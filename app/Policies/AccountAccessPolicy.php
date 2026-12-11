<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;

/**
 * Lightweight policy wrapper around User::canAccessAccount().
 *
 * Useful in controllers / Blade where Gate::authorize('access-account', $email)
 * reads more naturally than calling the method directly. The single source of
 * truth for the rule still lives on the User model.
 */
class AccountAccessPolicy
{
    public function access(User $user, string $email): bool
    {
        return $user->canAccessAccount($email);
    }
}
