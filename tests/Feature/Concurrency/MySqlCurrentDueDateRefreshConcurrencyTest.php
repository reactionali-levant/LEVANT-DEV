<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DueDates\CurrentMonthDueDateRefresher;
use App\Modules\Accounts\Services\ProviderDetailsWriter;
use App\Modules\Accounts\ValueObjects\CurrentMonthDueDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The monthly rollover beside a Provider Sync of the same account, on MySQL.
 *
 * Provider Sync writes `payment_date` and `payment_due_date` together. The
 * rollover computes a due date from the `payment_date` it read, and its UPDATE
 * names that exact value in its WHERE — so whichever commits second, the row
 * ends as one consistent pair: a billing day and that day in this month.
 *
 * Both orders are forced, not hoped for: the test's own connection holds one
 * side's write open in a transaction, a real `php` process runs the other
 * side and is seen waiting on the row lock (performance_schema), and only then
 * does the first side commit.
 *
 * A: the rollover writes first; Provider Sync's fresh pair lands after it.
 * B: Provider Sync writes first; the rollover read the OLD day before that
 *    commit and its UPDATE then finds the row no longer holding it. An UPDATE
 *    by id — the ids read first — would write the old day's date over the new
 *    day here, and this test exists to fail that.
 */
final class MySqlCurrentDueDateRefreshConcurrencyTest extends TestCase
{
    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $actor;

    private StarlinkAccount $account;

    private StarlinkAccount $neighbour;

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

        $this->actor = User::factory()->create();
        $lastMonth15 = (string) CurrentMonthDueDate::for(15, CarbonImmutable::now()->subMonthNoOverflow());
        $this->account = $this->account('7001', '15', $lastMonth15);
        // A second row of the same day, which nobody else touches: it must
        // simply roll over in both orders.
        $this->neighbour = $this->account('7002', '15', $lastMonth15);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_a_the_rollover_writes_first_and_the_provider_pair_lands_after(): void
    {
        $deadlocks = $this->deadlocks();

        DB::beginTransaction();
        $result = app(CurrentMonthDueDateRefresher::class)->refresh(CarbonImmutable::now());
        $this->assertSame(2, $result->changed);
        $worker = $this->spawn('provider-write', ['account' => $this->account->id, 'actor' => $this->actor->id, 'day' => '20', 'due' => $this->due(20)]);
        $this->waitForLockWait();
        DB::commit();

        $this->assertSame(['ok' => true], $this->collect($worker));
        $this->assertPair($this->account, '20', $this->due(20));
        $this->assertPair($this->neighbour, '15', $this->due(15));
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    public function test_b_the_provider_writes_first_and_the_rollover_does_not_split_the_pair(): void
    {
        $deadlocks = $this->deadlocks();

        DB::beginTransaction();
        app(ProviderDetailsWriter::class)->apply($this->account, ['payment_date' => '20', 'payment_due_date' => $this->due(20)], $this->actor);
        // The rollover reads the committed day — still 15 — and plans 15's date.
        $worker = $this->spawn('refresh', []);
        $this->waitForLockWait();
        DB::commit();

        $result = $this->collect($worker);
        $this->assertTrue($result['ok'], json_encode($result));
        // The neighbour still held 15 and moved; the synced row did not match.
        $this->assertSame(1, $result['changed']);
        $this->assertPair($this->account, '20', $this->due(20));
        $this->assertPair($this->neighbour, '15', $this->due(15));
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    private function assertPair(StarlinkAccount $account, string $day, string $due): void
    {
        $row = DB::table('starlink_accounts')->where('id', $account->id)->first(['payment_date', 'payment_due_date']);
        $this->assertSame([$day, $due], [(string) $row->payment_date, substr((string) $row->payment_due_date, 0, 10)], "account {$account->account_number}");
    }

    private function due(int $day): string
    {
        return (string) CurrentMonthDueDate::for($day, CarbonImmutable::now());
    }

    private function account(string $number, string $day, string $due): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => 'standard', 'service_status' => 'فعال', 'payment_date' => $day, 'payment_due_date' => $due])->saveQuietly();

        return $account->fresh();
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'due-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-due-date-refresh.php'),
            $mode, json_encode((object) $arguments, JSON_THROW_ON_ERROR), $resultFile,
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

        return [$process, $pipes, $resultFile];
    }

    /**
     * @param  array{0:resource,1:array<int,resource>,2:string}  $worker
     * @return array<string,mixed>
     */
    private function collect(array $worker): array
    {
        [$process, $pipes, $resultFile] = $worker;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $raw = (string) file_get_contents($resultFile);
        @unlink($resultFile);
        $this->assertNotSame('', $raw, "the worker wrote no result. stdout={$stdout} stderr={$stderr}");

        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
    }

    /** The worker is blocked on a row lock this connection holds — the order is forced. */
    private function waitForLockWait(): void
    {
        $until = microtime(true) + 15;
        while (microtime(true) < $until) {
            if ((int) DB::selectOne('SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits')->n > 0) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('the worker never waited on the row lock');
    }

    private function deadlocks(): int
    {
        return (int) DB::selectOne("SELECT `COUNT` AS n FROM information_schema.INNODB_METRICS WHERE NAME = 'lock_deadlocks'")->n;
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
