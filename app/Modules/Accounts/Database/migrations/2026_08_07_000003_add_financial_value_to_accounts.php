<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The financial value, as an amount and a currency rather than a sentence.
 *
 * The provider sends one line that means three things:
 *
 *     FINANCIAL_STATUS: التجوال - غير محدود - 95 EUR
 *
 * a plan, its terms, and what it costs. `financial_status` already stores that
 * line and keeps storing it — it is the provider's own words and the operations
 * team reads it. What it cannot do is answer "how much", because the amount is
 * the tail of a free-text string in a language the column does not know it is
 * in.
 *
 * ## Two columns, one displayed field
 *
 * `95 EUR` stored as `95.00` and `EUR` rather than as the string `95 EUR`.
 * Sorting, totalling and "everything above 90" are the questions this column
 * exists to make answerable, and none of them survives being asked of text.
 * The table renders them as one column, `القيمة المالية`, because that is one
 * fact to a reader.
 *
 * `decimal(12, 2)` — money is not a float. Twelve digits is far more than any
 * plan costs and leaves no reason to widen it later.
 *
 * `char(3)` and stored uppercase. The provider writes `EUR`; the resolver
 * normalises, so `eur` and `Eur` cannot become two currencies in a group-by.
 *
 * ## Nullable, and the pair moves together
 *
 * Every account that predates this has neither. An amount without a currency is
 * not a value — `95` of what — so the writer sets both or neither, and a
 * message whose amount cannot be read is rejected whole rather than stored
 * half. The schema cannot express "both or neither" portably; the service does,
 * and a test holds it.
 *
 * ## `provider_alias`
 *
 * The provider's own handle for the account — `ahmadsyria1300`. It is what the
 * structured message uses to name the account, so keeping it makes a later
 * message auditable against the row it changed, and makes a mismatch
 * investigable rather than a mystery. Not an authorisation and not an
 * identifier we issue: the canonical operational number stays `account_number`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->decimal('financial_value_amount', 12, 2)->nullable()->after('financial_status');
            $table->char('financial_value_currency', 3)->nullable()->after('financial_value_amount');
            $table->string('provider_alias', 64)->nullable()->after('acc_number');
        });
    }

    public function down(): void
    {
        // Reversible without loss of anything that existed before: the amount
        // and currency are derived from `financial_status`, which is untouched,
        // and `provider_alias` is a copy of what the provider sent. A rollback
        // after go-live loses the parsed values and they can be re-derived by
        // re-processing, so nothing here is one-way.
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropColumn(['financial_value_amount', 'financial_value_currency', 'provider_alias']);
        });
    }
};
