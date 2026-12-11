<?php

declare(strict_types=1);

namespace Tests\Feature\MySql;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Services\ProviderBilling\ProviderBillingLedger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The ACC search, against the engine production actually uses.
 *
 * ## Why this suite exists
 *
 * The ledger's `LIKE … ESCAPE` clause shipped once as `ESCAPE '\'`. SQLite
 * accepts that — it does not process backslash escapes inside string literals,
 * so the literal is one character and the clause is valid. MySQL does process
 * them, so the backslash escaped the closing quote, the statement never
 * prepared, and every ACC search in production answered 500 while the whole
 * test suite stayed green.
 *
 * The obvious repair is the mirror image. `ESCAPE '\\'` is what MySQL needs and
 * what SQLite refuses outright — "ESCAPE expression must be a single character",
 * because SQLite hands the two characters through unprocessed. There is no SQL
 * literal that means one backslash to both engines, which is why the escape
 * character is now BOUND.
 *
 * A unit test can pin the shape of the SQL
 * (`Tests\Unit\Accounts\ProviderBillingLikeEscapeTest`), and the default suite
 * proves the behaviour on SQLite. Neither can prove MySQL accepts the statement,
 * and that is the exact thing that was broken. Only running it can.
 *
 * ## Running it
 *
 * `composer test:mysql`, which needs `DB_DATABASE=starlink_helper_concurrency`
 * and the credentials from `.env`. It SKIPS rather than fails anywhere else, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping can
 * never be mistaken for passing.
 */
final class MySqlProviderBillingSearchTest extends TestCase
{
    private static bool $migrated = false;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires MySQL. Run with `composer test:mysql`.');
        }

        if (! self::$migrated) {
            $this->artisan('migrate:fresh', ['--force' => true])->run();
            self::$migrated = true;
        }

        DB::table('provider_billing_entries')->delete();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guard: every test here skips on the wrong driver, so a
        // misconfigured run would report success while proving nothing.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertTrue(Schema::hasTable('provider_billing_entries'));
    }

    /**
     * The statement prepares at all.
     *
     * This is the assertion the whole file is for. `ESCAPE '\'` failed here with
     * SQLSTATE 42000 / 1064 before a single row was ever compared, so any
     * result — even an empty one — is proof the clause is now valid MySQL.
     */
    public function test_the_acc_search_prepares_and_runs_on_mysql(): void
    {
        $this->entry('ACC-DF-11111111-11111-11');

        $found = $this->search('11111111');

        $this->assertSame(['ACC-DF-11111111-11111-11'], $found);
    }

    /**
     * Literal wildcard matching, on the engine that decides it.
     *
     * @return list<array{0:string,1:list<string>}>
     */
    public static function searches(): array
    {
        return [
            'literal percent' => ['100%', ['ACC-100%-SPECIAL']],
            'bare percent finds only the row containing one' => ['%', ['ACC-100%-SPECIAL']],
            'literal underscore' => ['_', ['ACC_UNDER_SCORE']],
            'literal backslash' => ['\\', ['ACC-BACK\\SLASH']],
            'ordinary substring' => ['UNDER', ['ACC_UNDER_SCORE']],
            'matches nothing' => ['ZZZZ', []],
        ];
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('searches')]
    public function test_wildcards_in_the_term_are_matched_literally(string $term, array $expected): void
    {
        foreach (['ACC-100%-SPECIAL', 'ACC_UNDER_SCORE', 'ACC-BACK\\SLASH', 'ACC-PLAIN-01'] as $acc) {
            $this->entry($acc);
        }

        $this->assertSame($expected, $this->search($term));
    }

    /**
     * A term made only of wildcards must not become "everything".
     *
     * The control for the row above it: if the escaping were dropped entirely,
     * `%` would match all four rows and the single-row expectation would fail —
     * so this pins that the clause is doing work rather than merely parsing.
     */
    public function test_escaping_is_load_bearing_and_not_merely_syntactic(): void
    {
        foreach (['ACC-100%-SPECIAL', 'ACC_UNDER_SCORE', 'ACC-BACK\\SLASH', 'ACC-PLAIN-01'] as $acc) {
            $this->entry($acc);
        }

        $this->assertCount(1, $this->search('%'));
        $this->assertCount(4, $this->search('ACC'), 'an ordinary substring still matches every row');
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * The displayed-number precedence, on the engine production uses.
     *
     * The search mirrors `ProviderBillingAccountNumberResolver`: the stored
     * link wins, and the current-ACC match participates only when it does not.
     * That is expressed as correlated EXISTS clauses comparing
     * `starlink_accounts.acc_number` to `provider_billing_entries.acc_snapshot`
     * — a column pair this suite had not exercised before, on a module whose
     * last cross-engine comparison bug was green in CI and broken in
     * production.
     */
    public function test_the_stored_link_outranks_a_reassigned_acc_on_mysql(): void
    {
        $linked = DB::table('starlink_accounts')->insertGetId([
            'account_number' => '453',
            'acc_number' => 'ACC-OLD-HOME',
            'device_type' => 'standard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('starlink_accounts')->insert([
            'account_number' => '900',
            'acc_number' => 'ACC-MOVED',
            'device_type' => 'standard',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->entry('ACC-MOVED', $linked);

        $this->assertSame(['ACC-MOVED'], $this->searchNumber('453'));
        $this->assertSame([], $this->searchNumber('900'));
    }

    /** @return list<string> */
    private function searchNumber(string $term): array
    {
        $rows = app(ProviderBillingLedger::class)
            ->query(['month' => '2026-09', 'search' => $term])
            ->pluck('acc_snapshot')
            ->all();

        sort($rows);

        return $rows;
    }

    /** @return list<string> */
    private function search(string $term): array
    {
        $rows = app(ProviderBillingLedger::class)
            ->query(['month' => '2026-09', 'acc' => $term])
            ->pluck('acc_snapshot')
            ->all();

        sort($rows);

        return $rows;
    }

    private function entry(string $acc, ?int $accountId = null): void
    {
        $entry = new ProviderBillingEntry;
        foreach ([
            'public_id' => (string) Str::ulid(),
            'submission_uuid' => (string) Str::uuid(),
            'acc_snapshot' => $acc,
            'starlink_account_id' => $accountId,
            'billing_account' => 'bg.18',
            'amount_usd' => '115.00',
            'billing_month' => '2026-09',
            'due_date' => '2026-09-18',
            'match_state' => ProviderBillingEntry::UNMATCHED,
            'recorded_at' => now(),
        ] as $key => $value) {
            $entry->{$key} = $value;
        }
        $entry->save();
    }
}
