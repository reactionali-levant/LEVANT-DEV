<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Intake identity management, split into named permissions so it can be
 * delegated without making anybody an administrator.
 *
 *   starlink-intake.operators.manage                   an Operator's record           (all Classifications)
 *   starlink-intake.operator-classifications.manage    the Classifications they serve (all Classifications)
 *   starlink-intake.operators.telegram.manage          an Operator's Telegram chats   (all Classifications)
 *   starlink-intake.supervisors.manage                 a Supervisor's identity        (all Classifications)
 *   starlink-intake.supervisor-classifications.manage  the one Classification they approve for
 *   starlink-intake.supervisors.telegram.manage        a Supervisor's Telegram chat   (all Classifications)
 *   senders.entities.manage                            a Sender's branches
 *   senders.telegram.manage                            a Sender's Telegram chat
 *
 * Each type has its OWN chat key. A single chat key across all three would
 * have reached Operator and Supervisor chats the day a Sender manager it had
 * been carried onto was given an Operator or Supervisor record key.
 *
 * ## Who holds them on deploy
 *
 * `admin` holds all eight, because every one of these acts was admin-only (or,
 * for Senders, already admin's) the day before.
 *
 * Nobody else is given an Operator or Supervisor key. Those were admin-only
 * and stay that way until an administrator names somebody.
 *
 * ## The carry-over, and why it is the smallest safe one
 *
 * `senders.manage` used to cover a Sender's lifecycle, branches AND Telegram
 * chat; it now covers the lifecycle alone. Every holder of it yesterday must
 * still be able to assign branches and link chats today, or the deploy takes
 * work away from people mid-shift — the employee role and the classification
 * supervisor role (bounded to its own branch) hold it by default.
 *
 * So each statement about `senders.manage` is copied onto the two SENDER keys
 * it used to imply — and onto nothing of the Operator's or the Supervisor's —
 * exactly as it was made:
 *
 *  - every ROLE row (`admin`, `employee`, `classification_supervisor`, and any
 *    custom role an administrator gave it);
 *  - every PERSON row, with its effect — an ALLOW stays an allow, and a DENY
 *    stays a deny, because a person withheld `senders.manage` must not regain
 *    branch or chat management through their role holding the new keys.
 */
return new class extends Migration
{
    private const SENDERS_MANAGE = 'senders.manage';

    /** @var list<string> the keys `senders.manage` used to imply — Sender keys only */
    private const CARRIED_FROM_SENDERS_MANAGE = ['senders.entities.manage', 'senders.telegram.manage'];

    /** @var list<string> */
    private const KEYS = [
        'starlink-intake.operators.manage',
        'starlink-intake.operator-classifications.manage',
        'starlink-intake.operators.telegram.manage',
        'starlink-intake.supervisors.manage',
        'starlink-intake.supervisor-classifications.manage',
        'starlink-intake.supervisors.telegram.manage',
        ...self::CARRIED_FROM_SENDERS_MANAGE,
    ];

    public function up(): void
    {
        $now = now();

        DB::table('platform_permissions')->insertOrIgnore(array_map(
            static fn (string $key): array => ['key' => $key, 'created_at' => $now, 'updated_at' => $now],
            self::KEYS,
        ));
        $ids = DB::table('platform_permissions')->whereIn('key', self::KEYS)->pluck('id', 'key');

        DB::table('platform_role_permissions')->insertOrIgnore(array_values(array_map(
            static fn (int $id): array => ['role' => 'admin', 'permission_id' => $id, 'created_at' => $now, 'updated_at' => $now],
            $ids->map(static fn ($id): int => (int) $id)->all(),
        )));

        $source = DB::table('platform_permissions')->where('key', self::SENDERS_MANAGE)->value('id');
        if ($source === null) {
            return;
        }

        $roles = DB::table('platform_role_permissions')->where('permission_id', $source)->pluck('role')->all();
        $people = DB::table('platform_user_permissions')->where('permission_id', $source)
            ->get(['user_id', 'effect', 'granted_by_user_id', 'granted_at']);

        foreach (self::CARRIED_FROM_SENDERS_MANAGE as $key) {
            $target = (int) $ids[$key];

            DB::table('platform_role_permissions')->insertOrIgnore(array_map(
                static fn (string $role): array => ['role' => $role, 'permission_id' => $target, 'created_at' => $now, 'updated_at' => $now],
                $roles,
            ));

            // insertOrIgnore against `platform_user_permission_unique`: a row
            // somebody already wrote for the new key is a newer statement and
            // is kept.
            DB::table('platform_user_permissions')->insertOrIgnore($people->map(static fn (object $row): array => [
                'user_id' => $row->user_id,
                'permission_id' => $target,
                'effect' => $row->effect ?? 'allow',
                'granted_by_user_id' => $row->granted_by_user_id,
                'granted_at' => $row->granted_at ?? $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        }
    }

    public function down(): void
    {
        $ids = DB::table('platform_permissions')->whereIn('key', self::KEYS)->pluck('id')->all();
        if ($ids === []) {
            return;
        }

        DB::table('platform_role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_user_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_permissions')->whereIn('id', $ids)->delete();
    }
};
