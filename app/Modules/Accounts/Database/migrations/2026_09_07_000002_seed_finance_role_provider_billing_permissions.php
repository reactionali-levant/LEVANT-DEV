<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Finance role's default bundle, and the evidence-write key it needs.
 *
 * ## Two actors, not one
 *
 * `billing` is the SUPPLIER — external, holds a Starlink Billing login, records
 * what they paid for one mailbox family. `finance` is internal staff who
 * reconcile what the supplier billed the company. They were the same word until
 * now and are opposite ends of the same transaction, so the existing role is
 * left alone and a new one is added beside it.
 *
 * ## What Finance gets, and what it deliberately does not
 *
 * `provider-billing.view` — the monthly workspace.
 * `provider-billing.evidence.manage` — adding and withdrawing the day's invoice
 * images from that workspace, so the supplier's extension is not the only way
 * a screenshot can reach the ledger.
 *
 * NOT `provider-billing.capture`. Capture is the supplier's act; it writes a
 * money row on the authority of a mailbox assignment an administrator issued,
 * and an internal reviewer who could also capture would be both sides of the
 * reconciliation. It stays EXPLICIT_ONLY and no role carries it.
 *
 * NOT `provider-billing.correct`, and that one is a judgement worth recording.
 * Correcting rewrites committed financial history. The estate already treats
 * its widest-consequence key that way — `starlink-accounts.export` is
 * EXPLICIT_ONLY precisely so the ability to extract everything is issued to a
 * person rather than held by a job title. Restating a number somebody already
 * signed off is the same shape of decision. A Finance hire therefore reconciles
 * on day one and is granted correction by name when the company decides they
 * are the person who does that:
 *
 *   php artisan platform:grant-explicit-permission <email> provider-billing.correct
 *
 * ## Why `provider-billing.view` can be role-seeded at all
 *
 * It was EXPLICIT_ONLY, whose meaning is "no role may confer this" — written
 * when the only candidate roles were `admin` and `employee`, and the point was
 * that neither should get the estate's whole supplier cost automatically. That
 * reasoning is untouched: this seeds `finance` and nothing else, so admin and
 * employee still receive nothing.
 *
 * The key moved to PER_USER_GRANTABLE rather than out of reach, so the
 * administrator holding it by name today keeps it — see
 * `PlatformPermissionService::PER_USER_GRANTABLE`.
 */
return new class extends Migration
{
    private const EVIDENCE_MANAGE = 'provider-billing.evidence.manage';

    private const VIEW = 'provider-billing.view';

    private const ROLE = 'finance';

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore([
            'key' => self::EVIDENCE_MANAGE,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $ids = DB::table('platform_permissions')
            ->whereIn('key', [self::VIEW, self::EVIDENCE_MANAGE])
            ->pluck('id', 'key');

        $rows = [];
        foreach ([self::VIEW, self::EVIDENCE_MANAGE] as $key) {
            if (isset($ids[$key])) {
                $rows[] = [
                    'role' => self::ROLE,
                    'permission_id' => $ids[$key],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if ($rows !== []) {
            DB::table('platform_role_permissions')->insertOrIgnore($rows);
        }
    }

    public function down(): void
    {
        $ids = DB::table('platform_permissions')
            ->whereIn('key', [self::VIEW, self::EVIDENCE_MANAGE])
            ->pluck('id');

        // Only this role's rows. `provider-billing.view` may be held by other
        // roles or by name, and a rollback of THIS migration is not a decision
        // about those.
        DB::table('platform_role_permissions')
            ->where('role', self::ROLE)
            ->whereIn('permission_id', $ids)
            ->delete();

        $evidenceId = DB::table('platform_permissions')
            ->where('key', self::EVIDENCE_MANAGE)->value('id');

        if ($evidenceId !== null) {
            DB::table('platform_user_permissions')->where('permission_id', $evidenceId)->delete();
            DB::table('platform_permissions')->where('id', $evidenceId)->delete();
        }
    }
};
