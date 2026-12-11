<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `admin` stops receiving `provider-billing.view` by role.
 *
 * The ledger is what the company pays its supplier, across every classification
 * at once and unscoped by branch. Being an administrator is not the same as
 * being the person who reconciles it, and the key was EXPLICIT_ONLY for exactly
 * that reason before `2026_09_09_000001` seeded it to the role.
 *
 * Removing the default strands nobody: `allows()` reads a per-user grant BEFORE
 * the role table, so a named administrator keeps the workspace and keeps the
 * scope `.correct` and `.delete` resolve inside. An administrator WITHOUT that
 * grant now holds those two inertly — they reach no rows — which is coherent and
 * is the state this migration creates.
 *
 * ## This migration REFUSES rather than trusting a written procedure
 *
 * It used to delete the role row unconditionally and rely on a comment saying
 * "grant first". That procedure is not actually available under an ordinary
 * deployment: `php artisan migrate` runs `_000002`, which CREATES
 * `provider-billing.correct-full`, and then this one immediately — so there is
 * no moment in between at which anybody could have issued the grants. The
 * documented sequence required somebody to interrupt migrations at exactly the
 * right file, and a financially sensitive contraction should not depend on that.
 *
 * So it checks, and fails closed. On an installation that has real users, at
 * least one ACTIVE named person must already hold each of
 * `provider-billing.view` and `provider-billing.correct-full` explicitly. If
 * not, it throws BEFORE deleting anything: the role row survives, the migration
 * stays unapplied, and nobody loses the ledger.
 *
 * The deployment sequence that produces is the right one, and it falls out of
 * running the ordinary command twice:
 *
 *   1. `php artisan migrate` — the expand migrations apply, this one refuses
 *   2. the owner chooses who reconciles supplier cost
 *   3. `php artisan platform:grant-explicit-permission <email> provider-billing.view`
 *      and the same for `provider-billing.correct-full`
 *   4. verify each can open the workspace
 *   5. `php artisan migrate` again — this one now passes and contracts
 *
 * `provider-billing.invoice-settings` belongs to the same rollout but is NOT
 * gated here, and the difference is deliberate. The two keys above replace an
 * access being taken away, so contracting without them strands people. That one
 * grants a capability nobody has ever held: until somebody is given it the split
 * stays at its working default of 15 and nothing is broken, so refusing the
 * migration over it would block a deployment to protect nothing. Grant it to
 * whoever sets billing policy, when there is somebody to grant it to:
 *
 *   php artisan platform:grant-explicit-permission <email> provider-billing.invoice-settings
 *
 * ## A fresh installation must still migrate
 *
 * A new database has no users at all, so there is nobody to lock out and
 * nothing to prepare. Refusing there would make the product uninstallable to
 * prove a point about an estate that does not exist. The guard therefore only
 * binds where there is somebody to protect: an installation holding at least one
 * active administrator.
 *
 * It does NOT guess who should be granted. It cannot know, and inventing a
 * production grant would be a worse failure than the one it prevents.
 */
return new class extends Migration
{
    private const KEY = 'provider-billing.view';

    private const CORRECT_FULL = 'provider-billing.correct-full';

    private const ROLE = 'admin';

    public function up(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        $this->guardPreparedRollout();

        /*
         * The ROLE row only. Per-user grants are untouched on purpose — they
         * are exactly what the expand step above creates, and deleting them
         * here would undo the preparation that makes this safe.
         */
        DB::table('platform_role_permissions')
            ->where('permission_id', $id)
            ->where('role', self::ROLE)
            ->delete();
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        $now = now();

        DB::table('platform_role_permissions')->insertOrIgnore([
            [
                'role' => self::ROLE,
                'permission_id' => $id,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Refuse to contract an installation that has not been prepared.
     *
     * @throws RuntimeException before anything is deleted
     */
    private function guardPreparedRollout(): void
    {
        // Nobody to lock out — a fresh install, and there is nothing to protect.
        if (! $this->hasActiveAdministrators()) {
            return;
        }

        $missing = [];
        foreach ([self::KEY, self::CORRECT_FULL] as $key) {
            if (! $this->someActiveUserHoldsExplicitly($key)) {
                $missing[] = $key;
            }
        }

        if ($missing === []) {
            return;
        }

        throw new RuntimeException(
            'Refusing to remove the admin role default for `'.self::KEY."`.\n\n"
            ."This installation has active administrators, and no named person holds:\n"
            .'  - '.implode("\n  - ", $missing)."\n\n"
            ."Contracting now would leave nobody able to reconcile supplier cost, and\n"
            ."would leave `provider-billing.correct` and `.delete` reaching no rows.\n\n"
            ."Grant the owner-selected people first, then run migrate again:\n"
            .'  php artisan platform:grant-explicit-permission <email> '.self::KEY."\n"
            .'  php artisan platform:grant-explicit-permission <email> '.self::CORRECT_FULL."\n\n"
            .'Nothing has been changed; the admin role default is still in place.',
        );
    }

    private function hasActiveAdministrators(): bool
    {
        return DB::table('users')
            ->where('role', self::ROLE)
            ->whereNull('disabled_at')
            ->exists();
    }

    /**
     * An ACTIVE person holding the key by name.
     *
     * Disabled accounts do not count: a grant on somebody who cannot sign in is
     * not preparation, and counting it would let the guard pass while the estate
     * is exactly as stranded as before.
     */
    private function someActiveUserHoldsExplicitly(string $key): bool
    {
        $permissionId = DB::table('platform_permissions')->where('key', $key)->value('id');
        if ($permissionId === null) {
            return false;
        }

        return DB::table('platform_user_permissions as up')
            ->join('users as u', 'u.id', '=', 'up.user_id')
            ->where('up.permission_id', $permissionId)
            ->whereNull('u.disabled_at')
            ->exists();
    }
};
