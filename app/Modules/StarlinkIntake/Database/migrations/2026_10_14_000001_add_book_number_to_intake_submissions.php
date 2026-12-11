<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «رقم الكتاب» on a request, as three states and never one ambiguous null.
 *
 *     not_asked  the question was not asked: the Classification does not ask
 *                it, the request type has none, or the row predates it
 *     none       asked, and the requester chose «لا يوجد كتاب»
 *     provided   asked, and answered with `book_number`
 *
 * A nullable `book_number` alone could not tell "nobody asked" from "there is
 * no letter", and those are different facts for whoever reads the request.
 *
 * **Every existing row is `not_asked`** — the default, which is the truth for
 * all of them — and `book_number` is TEXT: a reference like `00017` or
 * `A/204-ب` is not a number and must keep its zeros and its letters.
 *
 * MySQL holds the invariant as CHECK constraints, as the supplier-task table
 * does; `BookNumber` holds it in PHP for every engine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->string('book_number_status', 16)->default('not_asked');
            $table->string('book_number', 64)->nullable();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE intake_submissions ADD CONSTRAINT intake_submission_book_status_chk CHECK (book_number_status IN ('not_asked','none','provided'))");
            DB::statement("ALTER TABLE intake_submissions ADD CONSTRAINT intake_submission_book_value_chk CHECK ((book_number_status = 'provided' AND book_number IS NOT NULL AND book_number <> '') OR (book_number_status <> 'provided' AND book_number IS NULL))");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE intake_submissions DROP CHECK intake_submission_book_value_chk');
            DB::statement('ALTER TABLE intake_submissions DROP CHECK intake_submission_book_status_chk');
        }

        Schema::table('intake_submissions', function (Blueprint $table): void {
            $table->dropColumn(['book_number_status', 'book_number']);
        });
    }
};
