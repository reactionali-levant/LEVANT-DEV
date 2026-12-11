<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The three provider-billing keys. All EXPLICIT_ONLY, all granted to nobody.
 *
 * `provider-billing.capture` is held by the SUPPLIER — an external party with a
 * Starlink Billing login and no other business on this platform. A role can
 * never confer it, because there is no role whose members are all suppliers.
 *
 * `provider-billing.view` opens a workspace showing what the company pays its
 * supplier, month by month, across every classification at once. That is not
 * information an `employee` needs to do their job, and `admin` conferring it
 * automatically would put it in front of every administrator on day one. It is
 * a decision about a named person in Finance.
 *
 * `provider-billing.correct` writes a correction against committed financial
 * history. Deliberately separate from `.view`: reading the ledger and rewriting
 * it are different acts, and the supplier holds neither.
 *
 *   php artisan platform:grant-explicit-permission <email> provider-billing.view
 */
return new class extends Migration
{
    private const KEYS = [
        'provider-billing.capture',
        'provider-billing.view',
        'provider-billing.correct',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            DB::table('platform_permissions')->insertOrIgnore([
                'key' => $key,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $ids = DB::table('platform_permissions')->whereIn('key', self::KEYS)->pluck('id');

        DB::table('platform_user_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_permissions')->whereIn('id', $ids)->delete();
    }
};
