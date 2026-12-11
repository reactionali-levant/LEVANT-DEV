<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `identifier_type` was sized for a value set that has since grown.
 *
 * It was created `varchar(8)` with the comment `ut | serial` — the two things a
 * new activation could name. The five existing-account request types name a
 * third: `account_number`, fourteen characters.
 *
 * On MySQL under `STRICT_TRANS_TABLES` that insert is rejected — SQLSTATE 22001,
 * error 1406, "Data too long for column 'identifier_type'" — and the
 * `QueryException` escaped through the intake bot's confirm handler to the
 * webhook, which logged it and answered 200. A supervisor pressing
 * «إرسال البلاغ ✅» therefore got no reply at all. Every existing-account type
 * was affected, for every kind of initiator, because they all write this value.
 *
 * SQLite ignores `VARCHAR(n)` entirely, so the whole test suite inserted the
 * fourteen-character value into the eight-character column and stayed green.
 * `MySqlIntakeFinalConfirmTest` covers it on the engine that enforces it.
 *
 * Widened to 32 — the same width as `command`, which names the request this
 * identifier belongs to — rather than to exactly what fits today. The set has
 * grown twice already, and a column resized to the current longest value is a
 * column that has to be migrated again next time.
 *
 * No data migration: not one existing-account submission was ever written, so
 * there are no rows to repair. Nothing else about the column changes — still
 * `NOT NULL`, still unindexed, still no default.
 */
return new class extends Migration
{
    private const COLUMN = 'identifier_type';

    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string(self::COLUMN, 32)->change();
        });
    }

    public function down(): void
    {
        /*
         * Refuse rather than truncate.
         *
         * Narrowing a column MySQL cannot narrow losslessly does not error — it
         * cuts the value down to fit and reports a warning nobody reads, so a
         * rollback would silently rewrite `account_number` as `account_` across
         * every existing-account request. Failing loudly leaves the operator a
         * decision to make; succeeding quietly leaves them corrupted history.
         */
        // `LENGTH` counts bytes on MySQL and characters on SQLite. Every value
        // this column holds is ASCII, so the two agree here — and where they
        // would not, bytes is the conservative side: it refuses a narrowing it
        // could have allowed, never allows one that would cut a value.
        $tooLong = (int) DB::table('intake_submissions')
            ->whereRaw('LENGTH('.self::COLUMN.') > 8')
            ->count();

        if ($tooLong > 0) {
            throw new RuntimeException(
                "Cannot narrow intake_submissions.identifier_type to varchar(8): {$tooLong} row(s) would be truncated."
            );
        }

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string(self::COLUMN, 8)->change();
        });
    }
};
