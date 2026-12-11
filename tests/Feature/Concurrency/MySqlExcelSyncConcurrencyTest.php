<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two workbooks syncing the same account at the same instant.
 *
 * SQLite cannot show this: one connection means the two calls take turns, and
 * every interleaving that matters disappears. These run as separate OS
 * processes against MySQL, released together, so the overlap is real.
 *
 * ## What the row lock guarantees, and what it does not
 *
 * `syncRow()` takes `lockForUpdate()` on the account and does everything else
 * inside that transaction, so two syncs of ONE account serialise: the second
 * waits, then reads what the first wrote. Neither loses its write and neither
 * reads a half-applied row.
 *
 * The application's ownership check cannot hold the other half on its own: two
 * syncs of two DIFFERENT accounts claiming one KIT lock different rows, so both
 * can observe it free. That is what the UNIQUE indexes on `kit_number`,
 * `ut_number` and `acc_number` are for, and the last test here is the proof —
 * whichever worker loses, it loses with `account_identifier_conflict` rather
 * than a 500, and the estate ends with exactly one owner.
 */
final class MySqlExcelSyncConcurrencyTest extends TestCase
{
    /** Long enough for both children to boot before either one writes. */
    private const PROCESS_START_DELAY = 1.5;

    /**
     * Truncating these would take the role-permission seeds with them, and the
     * scope resolver fails closed without `starlink-accounts.view` — every row
     * would come back `account_outside_scope` and read as a concurrency defect.
     *
     * @var list<string>
     */
    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

    private static bool $migrated = false;

    private Classification $classification;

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
        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        // Guards the guard: every test here skips on the wrong driver, so a
        // misconfigured run would report success while proving nothing.
        $this->assertSame('mysql', DB::getDriverName());
        $this->assertGreaterThanOrEqual(8, (int) (string) DB::scalar('SELECT VERSION()'));
    }

    public function test_two_syncs_of_one_account_serialise_and_neither_write_is_lost(): void
    {
        /*
         * Both workers patch the same account at once, each writing a different
         * column. The row lock makes them take turns, so both columns are
         * present afterwards — a lost update would leave one of them null.
         */
        $account = $this->account('109');
        $actor = $this->actor();

        $results = $this->runConcurrently([
            ['109', ['account_name' => 'من الأول']],
            ['109', ['billing_account' => 'bg-7']],
        ]);

        foreach ($results as $index => $result) {
            $this->assertTrue($result['ok'] ?? false, "worker {$index} failed: ".json_encode($result));
            $this->assertSame(1, $result['synced'], "worker {$index} did not apply its row");
        }

        $account = $account->fresh();
        $this->assertSame('من الأول', $account->account_name, 'a concurrent sync lost the name');
        $this->assertSame('bg-7', $account->billing_account, 'a concurrent sync lost the billing account');
    }

    public function test_one_account_cannot_take_an_identifier_a_concurrent_sync_is_keeping(): void
    {
        /*
         * The holder keeps its KIT while another account tries to claim it.
         *
         * These lock different rows, so the ownership check is the only thing
         * standing between them — and it is enough here because the holder is
         * not releasing the value. What this pins is that the claim is refused
         * against the CURRENT state rather than against a snapshot read before
         * the transaction opened.
         */
        $holder = $this->account('900');
        $holder->forceFill(['kit_number' => 'KIT900'])->saveQuietly();
        $this->account('901');
        $this->actor();

        $results = $this->runConcurrently([
            ['900', ['account_name' => 'المالك']],
            ['901', ['kit_number' => 'KIT900']],
        ]);

        $this->assertTrue($results[0]['ok'] ?? false);
        $this->assertSame(1, $results[0]['synced']);

        $this->assertTrue($results[1]['ok'] ?? false);
        $this->assertSame(0, $results[1]['synced'], 'a contested KIT was accepted');
        $this->assertSame('account_identifier_conflict', $results[1]['results'][0]['reason']);

        $this->assertSame('KIT900', $holder->fresh()->kit_number);
        $this->assertNull(StarlinkAccount::query()->where('account_number', '901')->value('kit_number'));
        $this->assertSame(
            1,
            StarlinkAccount::query()->where('kit_number', 'KIT900')->count(),
            'one KIT ended up on two accounts',
        );
    }

    public function test_two_accounts_claiming_one_identifier_cannot_both_win(): void
    {
        /*
         * The race the application check cannot see.
         *
         * Two different accounts, one KIT, at the same instant. Each locks its
         * own row, so both ownership checks can read the value as free — and
         * the UNIQUE index is the only thing left. Exactly one commits; the
         * other is translated back into the ordinary conflict result, because a
         * constraint violation surfaced as a 500 tells the operator nothing
         * while the outcome is the same: somebody else has it.
         */
        $this->account('910');
        $this->account('911');
        $this->actor();

        $results = $this->runConcurrently([
            ['910', ['kit_number' => 'KITRACE']],
            ['911', ['kit_number' => 'KITRACE']],
        ]);

        foreach ($results as $index => $result) {
            $this->assertTrue($result['ok'] ?? false, "worker {$index} crashed: ".json_encode($result));
        }

        $winners = array_sum(array_map(static fn (array $r): int => (int) $r['synced'], $results));
        $this->assertSame(1, $winners, 'both workers claimed the same KIT');

        $this->assertSame(
            1,
            StarlinkAccount::query()->where('kit_number', 'KITRACE')->count(),
            'one KIT ended up on two accounts',
        );

        // The loser is told what happened, in the same words the check uses.
        $loser = array_values(array_filter(
            $results,
            static fn (array $r): bool => (int) $r['failed'] === 1,
        ));
        $this->assertCount(1, $loser);
        $this->assertSame('account_identifier_conflict', $loser[0]['results'][0]['reason']);
    }

    // ---- harness ---------------------------------------------------------------

    /**
     * @param  list<array{0:string,1:array<string,mixed>}>  $calls
     * @return list<array<string,mixed>>
     */
    private function runConcurrently(array $calls): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $actorId = (string) $this->actor()->id;
        $processes = [];

        foreach ($calls as [$accountNumber, $fields]) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'excel-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-excel-sync.php'),
                $actorId,
                $accountNumber,
                base64_encode(json_encode($fields, JSON_THROW_ON_ERROR)),
                $resultFile,
                (string) $startAt,
            ]));

            $pipes = [];
            $process = proc_open(
                $command,
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                base_path(),
                // The child loads `.env`, which names the developer's own
                // database. These override it so it writes where the test reads.
                ['DB_CONNECTION' => 'mysql', 'DB_DATABASE' => config('database.connections.mysql.database')] + getenv(),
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

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
        ])->saveQuietly();

        return $account->fresh();
    }

    private function actor(): User
    {
        $existing = User::query()->where('email', 'concurrency@excel.test')->first();
        if ($existing !== null) {
            return $existing;
        }

        $user = User::factory()->create([
            'email' => 'concurrency@excel.test',
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        return $user->fresh();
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
