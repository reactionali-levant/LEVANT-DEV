<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The status enum moved from activation-specific values to a command-agnostic
 * lifecycle so the three commands (activation / fault / password) can each
 * render their own label over the same neutral storage:
 *   activated     → done
 *   not_activated → not_done
 * `pending` is unchanged. Data-only migration; fresh DBs have no rows.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('intake_submissions')->where('status', 'activated')->update(['status' => 'done']);
        DB::table('intake_submissions')->where('status', 'not_activated')->update(['status' => 'not_done']);
    }

    public function down(): void
    {
        DB::table('intake_submissions')->where('status', 'done')->update(['status' => 'activated']);
        DB::table('intake_submissions')->where('status', 'not_done')->update(['status' => 'not_activated']);
    }
};
