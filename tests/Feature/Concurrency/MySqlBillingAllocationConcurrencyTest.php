<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\BillingAccountReservation;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\Billing\BillingAccountAllocator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Two employees pressing "add billing account" in the same second.
 *
 * ## The defect this exists to make impossible
 *
 *     bg.2.02 holds 74
 *     worker A counts 74, decides slot 75
 *     worker B counts 74, decides slot 75
 *     -> 76
 *
 * "Unlikely" is not an answer: both presses happen the moment a batch of
 * activations lands, which is exactly when two people are working the same
 * queue. The rule is a hard ceiling and a probability argument does not enforce
 * one.
 *
 * ## Why this cannot be tested in the default suite
 *
 * SQLite serialises writers, so the race cannot occur and every assertion below
 * would pass whether or not the family lock existed — the most expensive kind of
 * green. Two service calls in one PHP process are worse still: they share a
 * connection and a transaction stack, so `SELECT … FOR UPDATE` against yourself
 * returns immediately and there is only ever one writer.
 *
 * So each worker is a real `php` subprocess (`tests/Support/run-billing-reservation.php`)
 * that spins until an agreed wall-clock instant and then runs at once, against
 * the engine production uses.
 *
 * `DatabaseMigrations` is unusable here for the reason the sibling suites
 * record: it wraps each test in a transaction that is rolled back, and an
 * uncommitted transaction is invisible to another connection — the subprocesses
 * would see an empty database. So: migrate once, truncate between tests.
 *
 * Requires MySQL and `DB_DATABASE=starlink_helper_concurrency`; run with
 * `composer test:mysql`. It skips rather than fails elsewhere, and
 * `test_the_suite_is_actually_running_against_mysql` exists so that skipping can
 * never be mistaken for passing.
 */
final class MySqlBillingAllocationConcurrencyTest extends TestCase
{
    /** Long enough for every child to boot before any one of them writes. */
    private const PROCESS_START_DELAY = 2.0;

    private const DAY = 2;

    /**
     * A small ceiling for the fan-out test.
     *
     * Eight workers cannot cross 75, and a test that cannot reach the boundary
     * proves nothing about it. The rule under test is "never more than the
     * ceiling", not the number itself.
     *
     * Lowered through the worker's constructor argument, NOT through config:
     * the 75 is a business invariant with no production override, and adding
     * one for the benefit of a test would have added one for production too.
     */
    private const SMALL_CAPACITY = 3;

    /** @var list<string> */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

    private static bool $migrated = false;

    private static int $sequence = 0;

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

        $this->truncateEverything();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guard: every test here skips on the wrong driver, so a
        // misconfigured run would report success while proving nothing.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertGreaterThanOrEqual(8, (int) (string) DB::scalar('SELECT VERSION()'));
    }

    // ---- the index itself ----------------------------------------------------

    public function test_the_unique_index_rejects_a_second_live_reservation(): void
    {
        /*
         * The constraint, checked directly rather than through the service.
         *
         * `reserve()` returns the existing reservation when one is held, so a
         * test that only went through it would pass whether or not the index
         * exists — and the index is the half that holds when two connections
         * both find nothing.
         */
        $account = $this->account();
        $this->insertReservation($account, 'bg.2', active: true);

        $this->expectException(QueryException::class);

        $this->insertReservation($account, 'bg.2.01', active: true);
    }

    public function test_settled_reservations_do_not_collide(): void
    {
        /*
         * The control for the test above. The index is on the PAIR with
         * `active_slot`, and a blanket "one reservation per account" rule would
         * also satisfy that assertion while being wrong: an account may be
         * reserved, released and reserved again any number of times.
         */
        $account = $this->account();
        $this->insertReservation($account, 'bg.2', active: false);
        $this->insertReservation($account, 'bg.2', active: false);
        $this->insertReservation($account, 'bg.2.01', active: true);

        $this->assertSame(3, BillingAccountReservation::query()->where('starlink_account_id', $account->id)->count());
    }

    // ---- the race ------------------------------------------------------------

    public function test_two_workers_cannot_both_take_the_last_slot(): void
    {
        /*
         * The brief's exact scenario. 74 persisted, two presses at once: one
         * gets the 75th slot on `bg.2`, the other is sent to `bg.2.01`.
         * Nothing reaches 76.
         */
        $this->fill('bg.2', BillingAccountAllocator::CAPACITY - 1);

        $results = $this->runConcurrently([$this->account()->id, $this->account()->id]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a worker failed: '.($result['error'] ?? ''));
        }

        $chosen = array_column($results, 'billing_account');
        sort($chosen);
        $this->assertSame(['bg.2', 'bg.2.01'], $chosen, 'both workers took the same mailbox');

        $this->assertSame(75, $this->effective('bg.2'));
        $this->assertSame(1, $this->effective('bg.2.01'));
        $this->assertLessThanOrEqual(BillingAccountAllocator::CAPACITY, $this->effective('bg.2'));
    }

    public function test_no_mailbox_exceeds_the_ceiling_under_a_fan_out(): void
    {
        /*
         * Eight simultaneous presses against an empty family, with the ceiling
         * lowered to three. Three fill the base, three fill `.01`, two land in
         * `.02` — and the exact distribution is asserted, not just the maximum:
         * a lock that serialised but let each worker re-read stale counts would
         * keep the maximum under three by accident while scattering the
         * accounts, and "we fill sequentially" is the business rule.
         */
        $accounts = [];
        for ($i = 0; $i < 8; $i++) {
            $accounts[] = $this->account()->id;
        }

        $results = $this->runConcurrently($accounts, self::SMALL_CAPACITY);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a worker failed: '.($result['error'] ?? ''));
            $this->assertSame(self::SMALL_CAPACITY, $result['capacity'], 'the child ignored the lowered ceiling');
        }

        $counts = BillingAccountReservation::query()
            ->where('active_slot', 1)
            ->selectRaw('billing_account, COUNT(*) as aggregate')
            ->groupBy('billing_account')
            ->pluck('aggregate', 'billing_account')
            ->map(static fn ($n): int => (int) $n)
            ->all();
        ksort($counts);

        $this->assertSame(['bg.2' => 3, 'bg.2.01' => 3, 'bg.2.02' => 2], $counts);
        $this->assertSame(8, BillingAccountReservation::query()->where('active_slot', 1)->count());
        $this->assertSame(8, BillingAccountReservation::query()->distinct()->count('starlink_account_id'));

        foreach ($counts as $mailbox => $count) {
            $this->assertLessThanOrEqual(self::SMALL_CAPACITY, $count, "{$mailbox} exceeded the ceiling");
        }
    }

    public function test_two_workers_on_one_account_produce_one_reservation(): void
    {
        /*
         * The double-click, raced. The account-level unique index and the
         * "return what is held" branch have to agree: two slots consumed for
         * one account would silently cost a mailbox a place.
         */
        $account = $this->account();

        $results = $this->runConcurrently([$account->id, $account->id]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a worker failed: '.($result['error'] ?? ''));
            $this->assertSame('bg.2', $result['billing_account']);
        }

        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame(1, $this->effective('bg.2'));

        $ids = array_unique(array_column($results, 'reservation_id'));
        $this->assertCount(1, $ids, 'the two presses produced different reservations');
    }

    public function test_two_wrong_day_replacements_cannot_both_take_the_last_slot(): void
    {
        $this->fill('bg.2', BillingAccountAllocator::CAPACITY - 1);
        $first = $this->account('bg.16.01');
        $second = $this->account('bg.16.01');

        $results = $this->runConcurrently([$first->id, $second->id]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a worker failed: '.($result['error'] ?? ''));
        }
        $chosen = array_column($results, 'billing_account');
        sort($chosen);
        $this->assertSame(['bg.2', 'bg.2.01'], $chosen);
        $this->assertSame(75, $this->effective('bg.2'));
        $this->assertSame(1, $this->effective('bg.2.01'));
        $this->assertSame('bg.16.01', $first->fresh()->billing_account);
        $this->assertSame('bg.16.01', $second->fresh()->billing_account);
        $this->assertSame(2, BillingAccountReservation::query()->where('previous_billing_account', 'bg.16.01')->count());
    }

    public function test_two_workers_replacing_one_wrong_day_assignment_keep_one_reservation(): void
    {
        $account = $this->account('bg.16.01');

        $results = $this->runConcurrently([$account->id, $account->id]);

        foreach ($results as $result) {
            $this->assertTrue($result['ok'], 'a worker failed: '.($result['error'] ?? ''));
            $this->assertSame('bg.2', $result['billing_account']);
        }
        $this->assertCount(1, array_unique(array_column($results, 'reservation_id')));
        $this->assertSame(1, BillingAccountReservation::query()->count());
        $this->assertSame('bg.16.01', BillingAccountReservation::query()->firstOrFail()->previous_billing_account);
        $this->assertSame('bg.16.01', $account->fresh()->billing_account);
        $this->assertSame(1, $this->effective('bg.2'));
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * @param  list<int>  $accountIds  one worker per account
     * @param  int|null  $capacity  test-only ceiling; the production constant when null
     * @return list<array<string,mixed>>
     */
    private function runConcurrently(array $accountIds, ?int $capacity = null): array
    {
        $actor = User::factory()->create();
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];

        foreach ($accountIds as $accountId) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'billing-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-billing-reservation.php'),
                (string) $actor->id,
                (string) $accountId,
                (string) self::DAY,
                $resultFile,
                (string) $startAt,
                (string) ($capacity ?? BillingAccountAllocator::CAPACITY),
            ]));

            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                // The child loads `.env`, which names the developer's own
                // database. These override it so it writes where the test reads.
                [
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => config('database.connections.mysql.database'),
                ] + getenv(),
            );

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes, $resultFile];
        }

        $results = [];
        foreach ($processes as [$process, $pipes, $resultFile]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $raw = (string) file_get_contents($resultFile);
            @unlink($resultFile);

            $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
            $results[] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
    }

    private function effective(string $mailbox): int
    {
        return StarlinkAccount::query()->where('billing_account', $mailbox)->count()
            + BillingAccountReservation::query()->where('billing_account', $mailbox)->where('active_slot', 1)->count();
    }

    private function account(?string $billing = null): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => (string) (700000 + (++self::$sequence))]);
        if ($billing !== null) {
            $account->forceFill(['billing_account' => $billing])->saveQuietly();
        }

        return $account->fresh();
    }

    private function fill(string $billing, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->account($billing);
        }
    }

    private function insertReservation(StarlinkAccount $account, string $mailbox, bool $active): BillingAccountReservation
    {
        return BillingAccountReservation::query()->create([
            'public_id' => (string) Str::ulid(),
            'billing_account' => $mailbox,
            'billing_day' => self::DAY,
            'starlink_account_id' => $account->id,
            'user_id' => null,
            'status' => $active
                ? BillingAccountReservation::STATUS_ACTIVE
                : BillingAccountReservation::STATUS_RELEASED,
            'active_slot' => $active ? 1 : null,
            'expires_at' => now()->addMinutes(10),
        ]);
    }

    private function truncateEverything(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = array_values((array) $row)[0];
            if (! in_array($table, self::PRESERVED_TABLES, true)) {
                DB::statement('TRUNCATE TABLE `'.$table.'`');
            }
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }
}
