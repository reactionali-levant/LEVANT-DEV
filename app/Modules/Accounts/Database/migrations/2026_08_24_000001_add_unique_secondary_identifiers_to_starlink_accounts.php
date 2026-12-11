<?php

declare(strict_types=1);

use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One KIT, one UT, one ACC — one account each, enforced by the database.
 *
 * The application already refuses a row claiming an identifier another account
 * holds (`account_identifier_conflict`, in both Smart Import and the Excel
 * sync). That check reads the other accounts without locking them, so two
 * writers claiming one identifier for two DIFFERENT accounts lock different
 * rows, both observe it as free, and both commit. `serial_number` closed the
 * same race with an index in the Activation V2 work; these three are the rest
 * of it.
 *
 * Same philosophy, same shape as `..._add_unique_serial_number_...`:
 *
 *  1. trim to the canonical form every writer now stores
 *     (`AccountIdentifier::normalize()` — whitespace only, case untouched);
 *  2. empty strings become NULL, because '' is a value to a unique index and
 *     two accounts with an empty KIT would collide where two with no KIT do
 *     not;
 *  3. duplicates are counted AFTER that, per column, and the migration refuses
 *     with the offenders named — a deploy against a dirty estate fails at the
 *     census rather than half-way through the DDL.
 *
 * ## What a refusal does and does not undo
 *
 * Stated plainly because it is easy to assume otherwise: MySQL does not roll
 * DDL back, and Laravel does not wrap a migration in a transaction there. Steps
 * 1 and 2 are ordinary UPDATEs and they COMMIT before step 3 can throw. So a
 * refused run leaves the trimming and the ''→NULL applied and adds no index.
 * That is safe — both are idempotent and both are what every writer would have
 * stored anyway — but "the migration failed" does not mean "nothing changed".
 * Re-running after fixing the duplicates is the intended path.
 *
 * Run `php artisan accounts:identifier-census` first. It is read-only and tells
 * you exactly what this would refuse.
 */
return new class extends Migration
{
    /** column => index name */
    private const INDEXES = [
        'kit_number' => 'starlink_accounts_kit_number_unique',
        'ut_number' => 'starlink_accounts_ut_number_unique',
        'acc_number' => 'starlink_accounts_acc_number_unique',
    ];

    public function up(): void
    {
        foreach (array_keys(self::INDEXES) as $column) {
            $this->normalize($column);
        }

        $offenders = [];
        foreach (array_keys(self::INDEXES) as $column) {
            $duplicates = $this->duplicatesIn($column);
            if ($duplicates !== []) {
                $offenders[] = $column.': '.implode(', ', $duplicates);
            }
        }

        if ($offenders !== []) {
            throw new RuntimeException(
                'Cannot add the secondary-identifier unique indexes. Duplicated after '
                ."normalisation:\n  ".implode("\n  ", $offenders)
                ."\nResolve them first — one identifier, one account. "
                .'`php artisan accounts:identifier-census` lists the accounts holding each.'
            );
        }

        Schema::table('starlink_accounts', function (Blueprint $table): void {
            foreach (self::INDEXES as $column => $name) {
                $table->unique($column, $name);
            }
        });
    }

    public function down(): void
    {
        // The normalisation is not reversed: the original spellings are gone and
        // inventing them back would be fabrication. Dropping the indexes is
        // enough to return to the previous behaviour.
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            foreach (self::INDEXES as $name) {
                $table->dropUnique($name);
            }
        });
    }

    /**
     * Trim in PHP rather than SQL.
     *
     * `TRIM()` handles spaces; it does not handle the NBSP, bidi marks and BOM
     * that arrive from a spreadsheet, and those are exactly the invisible
     * differences that make one identifier look like two. The canonical helper
     * is the same one every writer now calls, so the stored form and the
     * migrated form cannot disagree.
     */
    private function normalize(string $column): void
    {
        DB::table('starlink_accounts')
            ->whereNotNull($column)
            ->orderBy('id')
            ->select(['id', $column])
            ->chunk(500, function ($rows) use ($column): void {
                foreach ($rows as $row) {
                    $raw = (string) $row->{$column};
                    $clean = AccountIdentifier::normalize($raw);
                    if ($clean === $raw) {
                        continue;
                    }
                    DB::table('starlink_accounts')->where('id', $row->id)->update([$column => $clean]);
                }
            });
    }

    /**
     * Values held by more than one account, as the index will see them.
     *
     * Grouped in SQL on purpose: the comparison then uses the column's own
     * collation, which is what the unique index will use. Counting duplicates
     * case-sensitively in PHP would pass a census that MySQL then rejects,
     * because its default collation is case-insensitive.
     *
     * @return list<string>
     */
    private function duplicatesIn(string $column): array
    {
        return DB::table('starlink_accounts')
            ->select($column)
            ->whereNotNull($column)
            ->groupBy($column)
            ->havingRaw('COUNT(*) > 1')
            ->limit(25)
            ->pluck($column)
            ->map(static fn ($value): string => (string) $value)
            ->all();
    }
};
