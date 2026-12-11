<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Console\Commands;

use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * php artisan accounts:identifier-census
 *
 * What the secondary-identifier unique indexes would refuse, and why. Read-only:
 * it selects and counts, and writes nothing anywhere. Run it on production
 * BEFORE the migration — a clean workbook says nothing about the estate, which
 * has been written by four different paths over a long time.
 *
 * It reports, per column:
 *
 *   - how many accounts carry a value, how many are NULL, how many are the
 *     empty string (which the migration turns into NULL, because '' is a value
 *     to a unique index and two of them collide);
 *   - how many values differ from their canonical form only by invisible
 *     whitespace — NBSP, bidi marks, a stray BOM — which is how one identifier
 *     comes to look like two;
 *   - every value held by more than one account once normalised, with the
 *     account numbers holding it, so somebody can decide which is right.
 *
 * Nothing is chosen for you. A duplicate is a question about two physical
 * devices, and the answer is not in this table.
 */
final class IdentifierCensusCommand extends Command
{
    protected $signature = 'accounts:identifier-census
                            {--limit=50 : How many duplicate groups to list per column}';

    protected $description = 'Read-only report of KIT / UT / ACC duplicates and blanks before the unique indexes.';

    public function handle(): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $blocking = 0;

        foreach (AccountIdentifier::COLUMNS as $column) {
            $this->line('');
            $this->info("== {$column} ==");

            $total = DB::table('starlink_accounts')->count();
            $filled = DB::table('starlink_accounts')->whereNotNull($column)->count();
            $empty = DB::table('starlink_accounts')
                ->whereNotNull($column)->where($column, '')->count();

            $this->line("accounts:            {$total}");
            $this->line('with a value:        '.($filled - $empty));
            $this->line('NULL:                '.($total - $filled));
            $this->line("empty string:        {$empty}   (the migration stores these as NULL)");

            $this->line('needs trimming:      '.$this->untrimmedCount($column)
                .'   (differs only by invisible whitespace)');

            $duplicates = $this->duplicates($column, $limit);
            if ($duplicates === []) {
                $this->line('duplicates:          none — this column will take its index');

                continue;
            }

            $blocking += count($duplicates);
            $this->warn('duplicates:          '.count($duplicates).' value(s) held by more than one account');
            foreach ($duplicates as $value => $accounts) {
                $this->line('  "'.$value.'"  ->  '.implode(', ', $accounts));
            }
        }

        $this->line('');
        if ($blocking > 0) {
            $this->warn("{$blocking} duplicate group(s) would refuse the migration. Resolve them, then re-run this census.");

            return self::FAILURE;
        }

        $this->info('No duplicates. The migration would add all three indexes.');

        return self::SUCCESS;
    }

    /**
     * Values whose stored form is not their canonical form.
     *
     * Counted in PHP because the difference is invisible characters SQL's TRIM
     * does not touch, which is the whole point of counting it.
     */
    private function untrimmedCount(string $column): int
    {
        $count = 0;
        DB::table('starlink_accounts')
            ->whereNotNull($column)
            ->orderBy('id')
            ->select(['id', $column])
            ->chunk(1000, function ($rows) use ($column, &$count): void {
                foreach ($rows as $row) {
                    $raw = (string) $row->{$column};
                    if (AccountIdentifier::normalize($raw) !== $raw) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * Normalised values held by more than one account, with those accounts.
     *
     * Grouped in SQL so the comparison uses the column's own collation — the
     * same one the unique index will use. Counting case-sensitively in PHP
     * would report a clean estate that MySQL then rejects.
     *
     * @return array<string,list<string>>
     */
    private function duplicates(string $column, int $limit): array
    {
        $values = DB::table('starlink_accounts')
            ->select($column)
            ->whereNotNull($column)
            ->where($column, '<>', '')
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->limit($limit)
            ->pluck($column);

        $out = [];
        foreach ($values as $value) {
            $out[(string) $value] = DB::table('starlink_accounts')
                ->where($column, $value)
                ->orderBy('id')
                ->pluck('account_number')
                ->map(static fn ($n): string => (string) $n)
                ->all();
        }

        return $out;
    }
}
