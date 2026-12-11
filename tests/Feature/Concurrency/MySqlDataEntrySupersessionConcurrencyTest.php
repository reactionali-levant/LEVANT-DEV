<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\SyncsProviderSnapshots;
use Tests\TestCase;

/**
 * A live sync that supersedes a stale follow-up, and a person marking the same
 * follow-up done by hand, released together on MySQL.
 *
 * The sync locks the account and then the item; «مكتمل» locks the item. One
 * of them decides and the other finds it no longer pending: superseded XOR
 * completed, never both, never a completion stamped onto a superseded row.
 */
final class MySqlDataEntrySupersessionConcurrencyTest extends TestCase
{
    use SyncsProviderSnapshots;

    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $syncer;

    private User $entry;

    private StarlinkAccount $stopped;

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

        $this->syncer = User::factory()->admin()->create();
        $this->entry = User::factory()->create();
        $this->entry->forceFill(['role' => User::ROLE_EMPLOYEE])->save();
        app(PlatformPermissionService::class)->bootstrapGrant($this->entry->fresh(), PlatformPermissionService::ACTIVATION_DATA_ENTRY_MANAGE, new GrantExplicitPermissionCommand);
        $this->stopped = $this->account('1300', ['service_status' => 'إيقاف مؤقت']);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_a_sync_and_a_manual_completion_at_once_decide_the_follow_up_once(): void
    {
        foreach (range(1, 4) as $round) {
            $task = $this->staleStop();

            $statuses = $this->race([
                ['sync', ['user' => $this->syncer->id, 'payload' => $this->payload([
                    'client_operation_id' => (string) Str::uuid(),
                    'observed_at' => now()->utc()->format('Y-m-d\TH:i:s\Z'),
                ])]],
                ['complete', ['user' => $this->entry->id, 'task' => $task->id]],
            ]);

            $task->refresh();
            if ($task->status === ActivationDataEntryTask::STATUS_SUPERSEDED) {
                $this->assertContains('complete:task_superseded', $statuses, "round {$round}");
                $this->assertNull($task->completed_at);
                $this->assertNull($task->completed_by_user_id);
            } else {
                $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $task->status, "round {$round}");
                $this->assertContains('complete:completed', $statuses);
                $this->assertNull($task->superseded_at);
                $this->assertSame((int) $this->entry->id, (int) $task->completed_by_user_id);
            }
            $this->assertSame(
                $task->status === ActivationDataEntryTask::STATUS_SUPERSEDED ? 1 : 0,
                DB::table('audit_events')->where('action', 'activation.data_entry.superseded')->where('metadata->activation_data_entry_task_id', $task->id)->count(),
                "round {$round}: superseded is recorded exactly when it happened",
            );
        }
    }

    /** The CHECK, which MySQL enforces and SQLite cannot. */
    public function test_the_schema_refuses_an_incoherent_supersession(): void
    {
        $task = $this->staleStop();
        $activation = $this->staleStop('new_activation');

        foreach ([
            'superseded with no time' => [$task->id, ['status' => 'superseded', 'superseded_reason' => 'provider_reports_active']],
            'superseded with no reason' => [$task->id, ['status' => 'superseded', 'superseded_at' => now()]],
            'a new activation superseded' => [$activation->id, ['status' => 'superseded', 'superseded_at' => now(), 'superseded_reason' => 'provider_reports_active']],
        ] as $what => [$id, $change]) {
            try {
                DB::table('activation_data_entry_tasks')->where('id', $id)->update($change);
                $this->fail("{$what} was accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString('3819', $e->getMessage(), $what);
            }
        }
        // The control: a coherent supersession is accepted.
        DB::table('activation_data_entry_tasks')->where('id', $task->id)->update(['status' => 'superseded', 'superseded_at' => now(), 'superseded_reason' => 'provider_reports_active']);
        $this->assertSame('superseded', $task->fresh()->status);
    }

    // ---- helpers -------------------------------------------------------------

    /** A pending stop follow-up filed two hours ago, the line still read active. */
    private function staleStop(string $operation = 'device_stop'): ActivationDataEntryTask
    {
        DB::table('activation_data_entry_tasks')->where('starlink_account_id', $this->stopped->id)->where('status', 'pending')->update(['status' => 'completed', 'completed_at' => now()]);
        $task = new ActivationDataEntryTask;
        $task->forceFill(['starlink_account_id' => $this->stopped->id, 'operation' => $operation, 'status' => 'pending'])->save();
        $task->forceFill(['created_at' => now()->subHours(2)])->saveQuietly();

        return $task->fresh();
    }

    /**
     * @param  list<array{0:string,1:array<string,mixed>}>  $workers
     * @return list<string>
     */
    private function race(array $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $spawned = array_map(fn (array $worker): array => $this->spawn($worker[0], $worker[1], $startAt), $workers);
        $statuses = array_map(fn (array $worker): string => $this->collect($worker), $spawned);
        sort($statuses);

        return $statuses;
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'ade-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-data-entry-supersession.php'),
            $mode, json_encode($arguments, JSON_THROW_ON_ERROR), $resultFile, (string) $startAt,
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

    /** @param array{0:resource,1:array<int,resource>,2:string} $worker */
    private function collect(array $worker): string
    {
        [$process, $pipes, $resultFile] = $worker;
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $raw = (string) file_get_contents($resultFile);
        @unlink($resultFile);
        $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue((bool) ($result['ok'] ?? false), $raw);

        return (string) $result['status'];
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
