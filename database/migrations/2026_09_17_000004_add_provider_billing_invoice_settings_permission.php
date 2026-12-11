<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `provider-billing.invoice-settings` — changing where a billing period ends.
 *
 * The split day is the boundary between the two halves of a month, and the
 * owner's requirement was that management can move it — 15 to 10 — WITHOUT a
 * deploy. `InvoicePeriodPolicy::changeSplitDay()` could already do it; nothing
 * in the product could call it, which is not the same as configurable.
 *
 * ## Its own key, and not folded into a neighbour
 *
 * `provider-billing.view` is a READ. Letting it carry this would mean everybody
 * who may look at the ledger may also redefine what a billing period IS, which
 * is the kind of widening nobody notices until it matters.
 *
 * `provider-billing.correct-full` restates ONE payment. This decides where the
 * boundary falls for every payment in a month. They are unrelated authorities
 * that happen to appear on the same page, and reusing one for the other would
 * make a page layout into an access-control decision.
 *
 * ## Seeded to nobody
 *
 * EXPLICIT_ONLY: no role confers it, `admin` included. The write additionally
 * requires an unrestricted Provider Billing scope and fresh 2FA — the policy
 * governs every classification at once, so somebody who can see one mailbox has
 * no business setting it.
 *
 * Granted during rollout by name:
 *   php artisan platform:grant-explicit-permission <email> provider-billing.invoice-settings
 *
 * No grants are issued here. This migration cannot know who sets company policy,
 * and inventing one would be worse than leaving the capability unheld — the
 * split has a working default of 15 and nothing breaks while nobody holds it.
 */
return new class extends Migration
{
    private const KEY = 'provider-billing.invoice-settings';

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            ['key' => self::KEY, 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        $id = DB::table('platform_permissions')->where('key', self::KEY)->value('id');
        if ($id === null) {
            return;
        }

        // The per-person grants first: they are the whole point of an
        // EXPLICIT_ONLY key, and naming them says what is being withdrawn
        // rather than leaving it to the foreign key.
        DB::table('platform_user_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_role_permissions')->where('permission_id', $id)->delete();
        DB::table('platform_permissions')->where('id', $id)->delete();
    }
};
