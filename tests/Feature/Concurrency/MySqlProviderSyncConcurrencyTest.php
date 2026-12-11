<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\ProviderReconciliationCase;
use App\Modules\Accounts\Models\ProviderSyncRun;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncMode;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncOutcome;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncRejected;
use App\Platform\Audit\AuditEvent;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * Direct sync under real contention, on the engine production runs.
 *
 * What SQLite cannot show: that one operation id sent four times at once is
 * claimed once; that two syncs of one account take turns on its row lock and
 * the second sees the first's writes; that two accounts racing for one dish
 * never both end up holding it and neither sees an SQL error; and that the
 * same finding arriving four times at once is one review case, not a deadlock.
 */
final class MySqlProviderSyncConcurrencyTest extends TestCase
{
    use SyncsProviderSnapshots;

    private const PROCESS_START_DELAY = 2.0;

    private const PRESERVED_TABLES = [
        'migrations',
        'platform_permissions',
        'platform_role_permissions',
    ];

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

        $this->truncateEverything();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_one_operation_sent_four_times_at_once_is_applied_once(): void
    {
        $account = $this->account('1300');
        $payload = $this->payload();

        $results = $this->race(array_fill(0, 4, $payload));

        $this->assertNoRawFailure($results);
        $applied = array_filter($results, static fn (array $r): bool => ($r['ok'] ?? false) && ! $r['replayed']);
        $this->assertCount(1, $applied, 'the operation was applied more than once');
        foreach ($results as $result) {
            if (! ($result['ok'] ?? false)) {
                $this->assertSame(ProviderSyncRejected::IN_PROGRESS, $result['rejected']);
            }
        }

        $this->assertSame(1, ProviderSyncRun::query()->count());
        $this->assertSame(1, AuditEvent::query()->where('action', 'provider_sync.synced')->count());
        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
    }

    public function test_two_syncs_of_one_account_take_turns(): void
    {
        $account = $this->account('1300');

        $results = $this->race([$this->payload(), $this->payload()]);

        $this->assertNoRawFailure($results);
        $outcomes = array_column($results, 'outcome');
        sort($outcomes);
        // The second decided on the first's writes, never on the row as it
        // was before them.
        $this->assertSame([ProviderSyncOutcome::EXACT_MATCH, ProviderSyncOutcome::SAFE_PROVIDER_UPDATE], $outcomes);
        $this->assertSame(self::SERIAL, $account->fresh()->serial_number);
    }

    public function test_two_accounts_racing_for_one_dish_never_both_hold_it(): void
    {
        $this->account('1300');
        $this->account('1301');

        $results = $this->race([
            $this->payload(),
            $this->payload(['alias_evidence' => $this->aliases('ahmadsyria1301@shamstar.site')]),
        ]);

        $this->assertNoRawFailure($results);
        $this->assertSame(1, StarlinkAccount::query()->where('serial_number', self::SERIAL)->count());

        $outcomes = array_column($results, 'outcome');
        $this->assertContains(ProviderSyncOutcome::SAFE_PROVIDER_UPDATE, $outcomes);
        $loser = array_values(array_diff($outcomes, [ProviderSyncOutcome::SAFE_PROVIDER_UPDATE]));
        $this->assertCount(1, $loser, 'both accounts were written');
        // Whichever moment the loser looked: the dish already held elsewhere,
        // the estate moved under it, or the unique index caught the race.
        $this->assertContains($loser[0], [
            ProviderSyncOutcome::NUMBER_COLLISION,
            ProviderSyncOutcome::IDENTIFIER_CONFLICT,
            ProviderSyncOutcome::CONCURRENT_CHANGE,
        ]);
    }

    public function test_the_same_finding_four_times_at_once_is_one_case(): void
    {
        // No account 1300 and no holder of the dish: account_not_found, with
        // no account row for the four syncs to queue on.
        $results = $this->race([$this->payload(), $this->payload(), $this->payload(), $this->payload()]);

        $this->assertNoRawFailure($results);
        $this->assertSame(
            array_fill(0, 4, ProviderSyncOutcome::ACCOUNT_NOT_FOUND),
            array_column($results, 'outcome'),
        );

        $case = ProviderReconciliationCase::query()->sole();
        $this->assertSame(4, (int) $case->occurrences);
        $this->assertSame(4, ProviderSyncRun::query()->where('status', ProviderSyncRun::STATUS_COMPLETED)->count());
    }

    public function test_a_kept_billing_mismatch_seen_by_four_syncs_at_once_is_one_case(): void
    {
        // Four syncs of four different accounts hold no row in common, and all
        // four report the same Starlink mailbox against LEVANT's — the
        // billing case's own upsert is the only thing they meet on. Here the
        // same account four times: every sighting counted, one row.
        $this->account('1300', ['billing_account' => 'bg.13']);
        $payload = fn (): array => $this->payload(['billing_contacts' => ['mailboxes' => ['bg-14@shamstar.site']]]);

        $results = $this->race([$payload(), $payload(), $payload(), $payload()]);

        $this->assertNoRawFailure($results);
        $case = ProviderReconciliationCase::query()->where('outcome', ProviderReconciliationCase::BILLING_MAILBOX_MISMATCH)->sole();
        $this->assertSame(4, (int) $case->occurrences);
    }

    // ---- helpers ----------------------------------------------------------------

    /** @param list<array<string,mixed>> $results */
    private function assertNoRawFailure(array $results): void
    {
        foreach ($results as $result) {
            $this->assertArrayNotHasKey('error', $result, 'a worker failed raw: '.json_encode($result));
        }
    }

    /**
     * One worker per payload, all released at the same instant.
     *
     * @param  list<array<string,mixed>>  $payloads
     * @return list<array<string,mixed>>
     */
    private function race(array $payloads): array
    {
        $actor = User::factory()->admin()->create();
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];

        foreach ($payloads as $payload) {
            $payloadFile = (string) tempnam(sys_get_temp_dir(), 'sync-payload-');
            file_put_contents($payloadFile, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'sync-result-');

            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-provider-sync.php'),
                (string) $actor->id,
                $payloadFile,
                ProviderSyncMode::LIVE,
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
                [
                    'DB_CONNECTION' => 'mysql',
                    'DB_DATABASE' => config('database.connections.mysql.database'),
                ] + getenv(),
            );

            $this->assertIsResource($process);
            $processes[] = [$process, $pipes, $resultFile, $payloadFile];
        }

        $results = [];
        foreach ($processes as [$process, $pipes, $resultFile, $payloadFile]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);

            $raw = (string) file_get_contents($resultFile);
            @unlink($resultFile);
            @unlink($payloadFile);

            $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
            $results[] = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        }

        return $results;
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
