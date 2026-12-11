<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Correction stops adding rows, and a record can be removed.
 *
 * The ledger shipped strictly append-only: «تصحيح» inserted a superseding row
 * and left the original on screen. The owner tested it against real invoices
 * and the second row reads as a second payment to everybody looking at it. So
 * a correction now updates the row in place, and accountability moves to
 * `audit_events` — which is where the rest of this platform keeps it.
 *
 * That trade is deliberate and it is a real one. The ledger table no longer
 * holds its own history; the audit log does. `ProviderBillingCorrectionService`
 * writes the old value, the new value, the actor and the reason before it
 * commits, and a correction that could not be audited is refused.
 *
 * ## Three columns, not a new table
 *
 * `deleted_at` / `deleted_by_user_id` / `deletion_reason`. A financial row that
 * disappeared entirely would take its own audit trail with it, so "deleted"
 * means "no longer counts anywhere" rather than "gone". Every total, export and
 * duplicate probe reads `ProviderBillingEntry::current()`, which is the single
 * choke point this hangs off — one clause there, and every consumer follows.
 *
 * Deliberately NOT Laravel's `SoftDeletes` trait: its global scope would also
 * hide rows from the correction-chain reads and the audit lookups that must
 * still see them, and a global scope is exactly the kind of invisible filter
 * this table should not acquire.
 *
 * ## The permission change, stated plainly
 *
 * `provider-billing.correct` LEAVES `EXPLICIT_ONLY` and becomes a default for
 * `billing`, `finance` and `admin`, and `provider-billing.delete` arrives the
 * same way. That widens who may restate committed money, which the platform's
 * own rules warn against — and it is the owner's decision, taken knowingly:
 * these are now ordinary workspace actions.
 *
 * What makes it safe is not the permission tier. It is that the endpoints now
 * resolve an entry INSIDE the caller's `ProviderBillingViewScope` instead of by
 * bare `public_id`. Before this change a holder could correct any row in the
 * table by pasting an id; that was survivable only while the key was held by
 * two named internal people. See `ProviderBillingAuthorizer::entryInScopeFor()`.
 */
return new class extends Migration
{
    private const CORRECT = 'provider-billing.correct';

    private const DELETE = 'provider-billing.delete';

    /**
     * The global workspace, for `admin` only.
     *
     * `finance` was seeded with it when that role shipped. `admin` never was,
     * which meant an administrator holding `provider-billing.correct` still
     * resolved to NO view scope — and since correction and deletion now look an
     * entry up inside the caller's scope, an admin would have been refused
     * every row in the table.
     *
     * Deliberately NOT given to `billing`. That key is what Finance's global
     * ledger rests on, and a supplier holding it would read every other
     * supplier's payments. The supplier's own scope comes from
     * `provider_billing_capturers` and stays exactly as narrow as it was.
     */
    private const VIEW = 'provider-billing.view';

    /** @var list<string> */
    private const ROLES = ['billing', 'finance', 'admin'];

    public function up(): void
    {
        if (Schema::hasTable('provider_billing_entries')) {
            Schema::table('provider_billing_entries', function (Blueprint $table): void {
                if (! Schema::hasColumn('provider_billing_entries', 'deleted_at')) {
                    $table->timestamp('deleted_at')->nullable()->after('superseded_by_entry_id');
                    // Every read filters on it, so it is indexed with the
                    // supersession marker it sits beside in `current()`.
                    $table->index(['deleted_at', 'superseded_at'], 'provider_billing_effective_idx');
                }
                if (! Schema::hasColumn('provider_billing_entries', 'deleted_by_user_id')) {
                    $table->foreignId('deleted_by_user_id')->nullable()->after('deleted_at')
                        ->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('provider_billing_entries', 'deletion_reason')) {
                    $table->string('deletion_reason', 500)->nullable()->after('deleted_by_user_id');
                }
            });
        }

        $this->registerPermissions();
    }

    public function down(): void
    {
        DB::table('platform_role_permissions')
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->whereIn('key', [self::CORRECT, self::DELETE])->pluck('id'))
            ->whereIn('role', self::ROLES)
            ->delete();

        // Only the admin row this migration added; finance's predates it.
        DB::table('platform_role_permissions')
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', self::VIEW)->pluck('id'))
            ->where('role', 'admin')
            ->delete();

        DB::table('platform_user_permissions')
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', self::DELETE)->pluck('id'))
            ->delete();
        DB::table('platform_permissions')->where('key', self::DELETE)->delete();

        if (! Schema::hasTable('provider_billing_entries')) {
            return;
        }

        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            if (Schema::hasColumn('provider_billing_entries', 'deleted_at')) {
                $table->dropIndex('provider_billing_effective_idx');
            }
            if (Schema::hasColumn('provider_billing_entries', 'deleted_by_user_id')) {
                $table->dropConstrainedForeignId('deleted_by_user_id');
            }
            foreach (['deletion_reason', 'deleted_at'] as $column) {
                if (Schema::hasColumn('provider_billing_entries', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }

    /**
     * Both keys, on all three roles.
     *
     * `insertOrIgnore` throughout, so re-running adds nothing and an
     * administrator who granted either key to a named person keeps that grant —
     * a per-user row and a role row are read independently by
     * `PlatformPermissionService::allows()`.
     */
    private function registerPermissions(): void
    {
        if (! Schema::hasTable('platform_permissions') || ! Schema::hasTable('platform_role_permissions')) {
            return;
        }

        $now = now();

        foreach ([self::CORRECT, self::DELETE] as $key) {
            DB::table('platform_permissions')->insertOrIgnore([
                'key' => $key, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::VIEW, 'created_at' => $now, 'updated_at' => $now,
        ]);

        $ids = DB::table('platform_permissions')
            ->whereIn('key', [self::CORRECT, self::DELETE, self::VIEW])
            ->pluck('id', 'key');

        $rows = [];
        foreach (self::ROLES as $role) {
            $keys = [self::CORRECT, self::DELETE];
            // The global read is `admin` only — see the constant's note.
            if ($role === 'admin') {
                $keys[] = self::VIEW;
            }

            foreach ($keys as $key) {
                if (isset($ids[$key])) {
                    $rows[] = [
                        'role' => $role,
                        'permission_id' => $ids[$key],
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }
        }

        if ($rows !== []) {
            DB::table('platform_role_permissions')->insertOrIgnore($rows);
        }
    }
};
