<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Let the ledger tell the truth about a standalone Starlink account.
 *
 * Provider Billing was built for one model — an aggregate `bg-*` mailbox that
 * groups many accounts — and the estate has two. Thousands of INDEPENDENT
 * Starlink accounts are paid one at a time, each its own login, and LEVANT
 * frequently has no row for them because Data Entry has not reached them yet.
 *
 * Three additive changes, and one deliberate non-change:
 *
 *  - `operation_type` — which of the three operations a row represents. Null
 *    for history, because the classification did not exist when those rows were
 *    written and inventing one would be fabricating financial history.
 *  - `provider_login_snapshot` — the Starlink login the capture was made from.
 *    Audit identity, and for a direct account often the only identifier that
 *    exists anywhere.
 *  - `billing_account` becomes NULLABLE. A direct account has no mailbox, and
 *    the alternative — writing the provider login into that column — would make
 *    an audit identity masquerade as a financial grouping.
 *
 * The non-change: nothing links a direct entry to `starlink_accounts`. If Data
 * Entry creates the account next week, this row does not move. The ACC snapshot
 * was always the durable fact.
 */
return new class extends Migration
{
    private const PERMISSION = 'provider-billing.direct-capture';

    public function up(): void
    {
        if (! Schema::hasTable('provider_billing_entries')) {
            return;
        }

        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            if (! Schema::hasColumn('provider_billing_entries', 'operation_type')) {
                /*
                 * A string with application-level constants rather than a MySQL
                 * ENUM. The repository classifies this way elsewhere, and an
                 * ENUM turns adding a fourth operation into a schema migration
                 * on a table holding financial history.
                 */
                $table->string('operation_type', 32)->nullable()->after('billing_month');
                $table->index(['operation_type', 'superseded_at'], 'provider_billing_operation_idx');
            }

            if (! Schema::hasColumn('provider_billing_entries', 'provider_login_snapshot')) {
                $table->string('provider_login_snapshot', 255)->nullable()->after('billing_account');
            }
        });

        /*
         * `billing_account` was NOT NULL because every entry had a mailbox.
         * A direct entry has none and must not be given a fabricated one.
         */
        if (Schema::hasColumn('provider_billing_entries', 'billing_account')) {
            Schema::table('provider_billing_entries', function (Blueprint $table): void {
                $table->string('billing_account', 32)->nullable()->change();
            });
        }

        $this->classifyHistory();
        $this->registerPermission();
    }

    public function down(): void
    {
        if (! Schema::hasTable('provider_billing_entries')) {
            return;
        }

        DB::table('platform_user_permissions')
            ->whereIn('permission_id', DB::table('platform_permissions')
                ->where('key', self::PERMISSION)->pluck('id'))
            ->delete();
        DB::table('platform_permissions')->where('key', self::PERMISSION)->delete();

        Schema::table('provider_billing_entries', function (Blueprint $table): void {
            if (Schema::hasColumn('provider_billing_entries', 'operation_type')) {
                $table->dropIndex('provider_billing_operation_idx');
                $table->dropColumn('operation_type');
            }
            if (Schema::hasColumn('provider_billing_entries', 'provider_login_snapshot')) {
                $table->dropColumn('provider_login_snapshot');
            }
        });
    }

    /**
     * Classify only what can be PROVEN, and leave the rest null.
     *
     * A row carrying a real mailbox came through the Billing Account workflow —
     * that is the only path that could have written one — so it is safely
     * `billing_account`. Nothing else is inferable: `new_activation` and
     * `transfer_or_renewal` did not exist when those rows were captured, and
     * guessing between them would invent a classification nobody chose. Null
     * means "captured before this distinction existed", which is true and
     * legible.
     */
    private function classifyHistory(): void
    {
        DB::table('provider_billing_entries')
            ->whereNull('operation_type')
            ->whereNotNull('billing_account')
            ->where('billing_account', '<>', '')
            ->update(['operation_type' => 'billing_account']);
    }

    private function registerPermission(): void
    {
        if (! Schema::hasTable('platform_permissions')) {
            return;
        }

        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::PERMISSION,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Deliberately NO `platform_role_permissions` row. The key is
        // EXPLICIT_ONLY: an administrator grants it to a named person.
    }
};
