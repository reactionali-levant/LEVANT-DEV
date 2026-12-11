<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Finance sits above the supplier, so it reads the account's financial fields.
 *
 * ## The decision
 *
 * `finance` was seeded with `provider-billing.view` and
 * `provider-billing.evidence.manage` and deliberately nothing else — a narrow
 * bundle written when the role was new. The consequence, once رمز الأمين
 * reached the manager's column contract, was that the people who reconcile the
 * supplier's invoices saw that column EMPTY while an administrator saw it
 * filled.
 *
 * The owner's ruling: Finance reviews and corrects what the supplier recorded,
 * so it must see everything the supplier sees and more. `ameen_code` is the
 * account's identifier in الأمين — the external accounting program this file is
 * reconciled against — and a reconciliation column nobody can read is not a
 * column.
 *
 * ## Why the existing key rather than a new one
 *
 * `starlink-accounts.sensitive-fields.view` is the canonical permission for
 * `StarlinkAccount::SENSITIVE_FIELDS`, which is where `ameen_code` lives beside
 * `financial_status`, `financial_value` and `billing_account`. Inventing an
 * Ameen-only key to avoid granting the real one would have created a second
 * permission meaning "part of the first", and the next sensitive financial
 * field would have needed a third.
 *
 * ## Why this does not make Finance an administrator
 *
 * The key gates a FIELD, not a surface. Every account-module route also
 * requires `starlink-accounts.view`, which `finance` does not hold — so after
 * this migration a Finance session still gets 403 from the account list, the
 * account export and every master-data page, and the only place the new
 * visibility lands is the Provider Billing ledger and its XLSX.
 * `ProviderBillingManagerColumnsTest::test_finance_still_cannot_reach_the_account_module`
 * is the assertion that keeps it that way.
 *
 * The supplier is untouched, and that is the boundary that matters:
 * `sensitive-fields.view` was revoked from `billing` precisely because it
 * exposes the estate's financial columns to an EXTERNAL party. Raising Finance
 * must never raise them with it —
 * `PlatformPermissionService::deniedToBilling()` refuses the key to `billing`
 * whatever the role table says, so even a future seed that added the row by
 * accident could not open it.
 */
return new class extends Migration
{
    private const PERMISSION = 'starlink-accounts.sensitive-fields.view';

    private const ROLE = 'finance';

    public function up(): void
    {
        $now = now();

        // The key is long-established, so this is defensive rather than a
        // creation: a fresh database builds its permission rows from an earlier
        // migration and this must not depend on the order.
        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::PERMISSION,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        DB::table('platform_role_permissions')->insertOrIgnore([
            'role' => self::ROLE,
            'permission_id' => $id,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::PERMISSION)->value('id');
        if ($id === null) {
            return;
        }

        /*
         * This role's row and nothing else.
         *
         * `admin` holds the same permission and people hold it by name; a
         * rollback of THIS migration is a decision about Finance, not about
         * them. The permission row itself is never deleted — it predates this
         * migration and is not ours to remove.
         */
        DB::table('platform_role_permissions')
            ->where('role', self::ROLE)
            ->where('permission_id', $id)
            ->delete();
    }
};
