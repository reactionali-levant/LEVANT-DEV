<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each account was on which commercial plan and price.
 *
 * `starlink_accounts` holds only the CURRENT plan, so an invoice for a month
 * that closed before a later change had nothing to price it by except today's
 * plan (team lead, 2026-11-14: a previous month keeps the plan and price in
 * effect during it). One row per stretch of time, append-only: a change closes
 * the open row and opens the next at the same instant.
 *
 * Nothing is back-filled, so the table is evidence only from when each row was
 * recorded. An account no change was ever recorded for has no row; the first
 * recorded change also records the state it replaced, with an unknown start
 * (`effective_from` null). Neither says which plan an earlier month was on, so
 * a closed month they would have to answer is refused, never guessed
 * (`AccountCommercialPlanHistory::stateAt()`). The month still running is
 * priced on the plan in force at issue and does not read this table.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_commercial_plan_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('starlink_account_id')->constrained('starlink_accounts', 'id', 'acpp_account_fk')->cascadeOnDelete();
            $table->foreignId('commercial_plan_id')->nullable()->constrained('commercial_plans', 'id', 'acpp_plan_fk')->restrictOnDelete();
            $table->foreignId('commercial_plan_price_id')->nullable()->constrained('commercial_plan_prices', 'id', 'acpp_price_fk')->restrictOnDelete();
            $table->foreignId('commercial_price_quote_id')->nullable()->constrained('commercial_price_quotes', 'id', 'acpp_quote_fk')->restrictOnDelete();
            // Null: the state the first recorded change replaced — true at that
            // change, from a start nobody recorded. Never billing evidence.
            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_to')->nullable();
            // 1 while the row is open, null once closed: the unique index below
            // allows one open row per account, so two writers that somehow both
            // record a change fail instead of leaving two "current" plans.
            $table->unsignedTinyInteger('open_slot')->nullable();
            $table->string('source', 32);
            $table->string('source_reference', 64)->nullable();
            // The state this row replaced was not the one history held: something
            // changed the account without recording it, so the stretch before
            // this row is not known and is never billed from.
            $table->boolean('after_unrecorded_change')->default(false);
            $table->unsignedBigInteger('recorded_by_user_id')->nullable();
            $table->timestamp('recorded_at');
            $table->unique(['starlink_account_id', 'open_slot'], 'acpp_one_open_per_account');
        });
    }

    public function down(): void
    {
        if (DB::table('account_commercial_plan_periods')->exists()) {
            throw new RuntimeException('Account plan history exists; refusing destructive rollback.');
        }
        Schema::dropIfExists('account_commercial_plan_periods');
    }
};
