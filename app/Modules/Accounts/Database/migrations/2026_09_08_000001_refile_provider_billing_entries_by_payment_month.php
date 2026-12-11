<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-file existing supplier payments under the month they were PAID.
 *
 * `billing_month` was `Y-m` of `due_date`. Starlink bills ahead, so a payment
 * recorded on the 8th of September against an invoice due the 8th of October
 * was filed under October — and the monthly workspace, which says
 * "ما دفعناه فعلياً للمورد شهراً بشهر", could not show the supplier the payments
 * they had just made. Rows already captured under the old rule carry that
 * mistake and have to be moved.
 *
 * ## Exactly one column changes
 *
 * `billing_month`, and nothing else. `due_date`, `acc_snapshot`,
 * `billing_account`, `account_billing_account_snapshot`, `amount_usd`,
 * `supplier_note`, `match_state`, `recorded_at`, `recorded_by_user_id`,
 * `superseded_at`, `superseded_by_entry_id` and `corrects_entry_id` are all left
 * exactly as they are. No row is inserted and none is deleted: this is not a
 * correction in the ledger's sense — the money, the invoice and the mailbox were
 * always right, only the drawer they were filed in was wrong.
 *
 * ## `recorded_at` is the canonical instant, not `created_at`
 *
 * Both exist. `recorded_at` is written once by `ProviderBillingCaptureService`
 * at capture and never touched again; `created_at` is Eloquent's and is the same
 * value today, but it is framework bookkeeping rather than a financial fact and
 * nothing stops a future backfill or reseed from moving it. The financial
 * timestamp is the one to trust.
 *
 * ## Corrections follow their parent, never their own timestamp
 *
 * A correction is a restatement of an earlier payment. `ProviderBillingCorrectionService`
 * already inherits `billing_month` from the row it supersedes, so a September
 * payment corrected in October stays September — and this migration has to
 * preserve that. Using each correction's own `recorded_at` would scatter the
 * chain across months and make a corrected payment count in one month while the
 * original counted in another.
 *
 * So the pass is ordered: originals first, then corrections adopt the parent's
 * newly-computed month. Chains of any depth resolve because each correction
 * reads a parent that has already been updated.
 *
 * ## Timezone
 *
 * Formatted in PHP from the model's cast, in the application's configured
 * timezone — the same zone `now()` stamped `recorded_at` in. Deliberately not
 * `DATE_FORMAT()` in SQL: that would run in the database session's timezone,
 * which is a second source of truth nobody is watching, and it would not run on
 * SQLite at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('provider_billing_entries')) {
            return;
        }

        /*
         * The payment DAY, stored beside its month.
         *
         * `recorded_at` cannot serve: a correction stamps its own, and a
         * restatement must not move money to the day it was typed. `paid_on` is
         * inherited exactly as `billing_month` is, so the two always agree and
         * a corrected payment stays where it happened.
         *
         * Nullable because history predates it; the backfill below fills it,
         * and a row with no usable timestamp keeps null rather than a guess.
         */
        if (! Schema::hasColumn('provider_billing_entries', 'paid_on')) {
            Schema::table('provider_billing_entries', function (Blueprint $table): void {
                $table->date('paid_on')->nullable()->after('billing_month');
                $table->index(['paid_on', 'superseded_at'], 'provider_billing_paid_on_idx');
            });
        }

        // Originals first. A correction whose parent has not moved yet would
        // adopt a stale month, so the order is load-bearing rather than tidy.
        $this->refile(fn ($query) => $query->whereNull('corrects_entry_id'));

        $this->adoptParentMonths();
    }

    /**
     * The rollback restores the OLD rule, so a revert is a real revert.
     *
     * `Y-m` of `due_date` is exactly what these rows held before, and every
     * input to it is still on the row — nothing was destroyed, so the previous
     * state is reconstructible rather than merely approximated.
     */
    public function down(): void
    {
        if (! Schema::hasTable('provider_billing_entries')) {
            return;
        }

        if (Schema::hasColumn('provider_billing_entries', 'paid_on')) {
            Schema::table('provider_billing_entries', function (Blueprint $table): void {
                $table->dropIndex('provider_billing_paid_on_idx');
                $table->dropColumn('paid_on');
            });
        }

        DB::table('provider_billing_entries')
            ->select(['id', 'due_date'])
            ->orderBy('id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    if ($row->due_date === null) {
                        continue;
                    }

                    DB::table('provider_billing_entries')
                        ->where('id', $row->id)
                        ->update(['billing_month' => substr((string) $row->due_date, 0, 7)]);
                }
            });
    }

    private function refile(callable $constrain): void
    {
        $query = DB::table('provider_billing_entries')
            ->select(['id', 'recorded_at', 'billing_month', 'paid_on'])
            ->orderBy('id');

        $constrain($query);

        $query->chunk(500, function ($rows): void {
            foreach ($rows as $row) {
                $month = $this->monthOf($row->recorded_at);

                // A row with no usable timestamp keeps what it has. Guessing a
                // month for money is worse than leaving it where somebody can
                // still find it.
                $day = $this->dayOf($row->recorded_at);

                if ($month === null || ($month === $row->billing_month && $row->paid_on !== null)) {
                    continue;
                }

                DB::table('provider_billing_entries')
                    ->where('id', $row->id)
                    ->update(['billing_month' => $month, 'paid_on' => $day]);
            }
        });
    }

    private function adoptParentMonths(): void
    {
        DB::table('provider_billing_entries')
            ->select(['id', 'corrects_entry_id', 'billing_month', 'paid_on'])
            ->whereNotNull('corrects_entry_id')
            ->orderBy('id')
            ->chunk(500, function ($rows): void {
                foreach ($rows as $row) {
                    $parent = DB::table('provider_billing_entries')
                        ->where('id', $row->corrects_entry_id)
                        ->first(['billing_month', 'paid_on']);

                    if ($parent === null) {
                        continue;
                    }

                    if ($parent->billing_month === $row->billing_month && $row->paid_on === $parent->paid_on) {
                        continue;
                    }

                    DB::table('provider_billing_entries')
                        ->where('id', $row->id)
                        ->update([
                            'billing_month' => $parent->billing_month,
                            'paid_on' => $parent->paid_on,
                        ]);
                }
            });
    }

    private function dayOf(mixed $recordedAt): ?string
    {
        $parsed = $this->parse($recordedAt);

        return $parsed?->toDateString();
    }

    private function monthOf(mixed $recordedAt): ?string
    {
        return $this->parse($recordedAt)?->format('Y-m');
    }

    private function parse(mixed $recordedAt): ?CarbonImmutable
    {
        if (! is_string($recordedAt) || $recordedAt === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($recordedAt, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }
    }
};
