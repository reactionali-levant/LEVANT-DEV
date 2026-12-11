<?php

declare(strict_types=1);

namespace Tests\Feature\Concerns;

use App\Models\User;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Platform\Auth\Services\PlatformPermissionService;
use Illuminate\Support\Facades\DB;

/**
 * Makes a test user scope-limited rather than globally visible.
 *
 * The role foundation gives `employee` `starlink-accounts.view.all`, so an
 * employee now sees the whole table without a grant row — which is the point of
 * the change, and which also means an employee can no longer stand in for "a
 * user limited to what they were granted".
 *
 * The grant-union branch of AccountScopeResolver is still live and still the
 * fallback for any viewer without global visibility, so the tests that prove
 * its inheritance rules withdraw the role's global permission first and then
 * grant explicitly. That is a configuration an administrator can produce, and
 * it keeps the union logic covered without pretending a shipped role uses it.
 */
trait WithdrawsGlobalAccountVisibility
{
    protected function withdrawGlobalAccountVisibility(User $user): void
    {
        $ids = DB::table('platform_permissions')
            ->where('key', PlatformPermissionService::ACCOUNTS_VIEW_ALL)
            ->pluck('id');

        DB::table('platform_role_permissions')
            ->where('role', $user->role)
            ->whereIn('permission_id', $ids)
            ->delete();

        // The resolver memoises per user for the life of its instance.
        app(AccountScopeResolver::class)->forget($user);
    }
}
