<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Lean global provider.
 *
 * Module-owned services (Starlink helper, future tools) are registered by
 * each module's own ServiceProvider — see app/Modules/<Tool>/ModuleServiceProvider.
 * Adding a new module never requires touching this file.
 */
class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Account-access gate is still defined here because the User model and
        // the AccountAccessPolicy live in the platform layer; the modules
        // *use* this gate but don't own it.
        Gate::define('access-account', [\App\Policies\AccountAccessPolicy::class, 'access']);
    }
}
