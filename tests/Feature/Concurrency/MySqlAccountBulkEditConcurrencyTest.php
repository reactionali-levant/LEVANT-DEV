<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\BulkEdit\AccountBulkEditService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two bulk account edits over overlapping selections, released together.
 *
 * `AccountBulkEditService::apply()` locks every selected row in one statement,
 * in ascending id order, whatever order the browser sent the ids in. Two
 * employees selecting overlapping pages therefore queue on the first shared
 * row: the second waits for the whole first edit and then applies to what it
 * left. Locking in the order given would let them take the overlap from
 * opposite ends and deadlock — and `DB::transaction()` retries a deadlock
 * victim, so the outcome alone cannot show one happened: InnoDB's
 * `lock_deadlocks` counter must not move.
 *
 * Honest about its reach: what it proves is that the rows are locked in ONE
 * statement, which InnoDB takes along the primary key. Locking them one by
 * one in the order given fails it (ten deadlocks in five rounds, and a worker
 * that gave up). Dropping the statement's `orderBy('id')` alone does not —
 * the engine's index order already decides the locks; the `orderBy` keeps the
 * write and audit order the same on every engine. The lock statement names
 * ids only, never the scope's OR over the hierarchy columns, so no secondary
 * index can choose the order; the scoped race below runs that path, though
 * on a table this small the engine may well have kept to the primary key.
 *
 * SQLite serialises writers and cannot show any of this; separate OS processes
 * on MySQL, several rounds each.
 */
final class MySqlAccountBulkEditConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    private const ROUNDS = 5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $actor;

    private int $classificationId;

    /** @var list<int> */
    private array $ids = [];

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

        $this->actor = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $this->actor->forceFill(['account_scope_mode' => 'all'])->save();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->classificationId = $classification->id;
        foreach (range(1, 60) as $n) {
            $account = StarlinkAccount::createWithNumber(['account_number' => (string) (7000 + $n)]);
            $account->forceFill([
                'device_type' => DeviceType::Standard->value,
                'classification_id' => $classification->id,
                'service_status' => 'فعال',
            ])->saveQuietly();
            $this->ids[] = $account->id;
        }
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    /**
     * Rows 1–45 ascending and rows 16–60 descending: the overlap is reached
     * from opposite ends. Both apply; the overlap carries ONE of the two
     * ownership values throughout, never a mix — the edits ran one after the other on
     * it — and no deadlock was detected and retried along the way.
     */
    public function test_overlapping_selections_in_opposite_orders_queue_and_never_deadlock(): void
    {
        $deadlocks = $this->deadlocks();
        $first = array_slice($this->ids, 0, 45);
        $second = array_reverse(array_slice($this->ids, 15, 45));
        $overlap = array_slice($this->ids, 15, 30);

        foreach (range(1, self::ROUNDS) as $round) {
            // Ownership, not row colour: the colour left the bulk edit on
            // 2026-11-14, and the race is about the lock order, not the field.
            StarlinkAccount::query()->update(['ownership_type' => null]);

            $results = $this->race([
                ['ids' => $first, 'operation' => 'ownership_type', 'value' => 'ملك'],
                ['ids' => $second, 'operation' => 'ownership_type', 'value' => 'إيجار'],
            ]);

            $this->assertSame([['applied', 45], ['applied', 45]], $results, "round {$round}");
            $owners = $this->column('ownership_type');
            $this->assertSame(['ملك'], $this->distinct($owners, array_slice($this->ids, 0, 15)), "round {$round}: rows only the first selected");
            $this->assertSame(['إيجار'], $this->distinct($owners, array_slice($this->ids, 45)), "round {$round}: rows only the second selected");
            $this->assertCount(1, $this->distinct($owners, $overlap), "round {$round}: the overlap was written by both at once");
        }

        $this->assertSame(self::ROUNDS * 2, AuditEvent::query()->where('action', AccountBulkEditService::AUDIT_APPLIED)->count());
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * The same race between two employees whose scope is one Classification:
     * the scope is part of the selection's query, and the lock order must not
     * follow it.
     */
    public function test_scoped_editors_with_overlapping_selections_queue_and_never_deadlock(): void
    {
        $deadlocks = $this->deadlocks();
        $first = array_slice($this->ids, 0, 45);
        $second = array_reverse(array_slice($this->ids, 15, 45));
        $editors = [$this->scopedEditor(), $this->scopedEditor()];

        foreach (range(1, self::ROUNDS) as $round) {
            StarlinkAccount::query()->update(['ownership_type' => null]);

            $results = $this->race([
                ['ids' => $first, 'operation' => 'ownership_type', 'value' => 'ملك', 'user' => $editors[0]->id],
                ['ids' => $second, 'operation' => 'ownership_type', 'value' => 'إيجار', 'user' => $editors[1]->id],
            ]);

            $this->assertSame([['applied', 45], ['applied', 45]], $results, "round {$round}");
            $this->assertCount(1, $this->distinct($this->column('ownership_type'), array_slice($this->ids, 15, 30)), "round {$round}");
        }

        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * Two different fields on the same rows at once, one ascending, one
     * descending: each writes only its own column of a row it re-read under
     * the lock, so neither undoes the other.
     */
    public function test_two_fields_on_the_same_rows_at_once_both_land(): void
    {
        $deadlocks = $this->deadlocks();

        foreach (range(1, self::ROUNDS) as $round) {
            StarlinkAccount::query()->update(['service_status' => 'فعال', 'ownership_type' => null]);

            $results = $this->race([
                ['ids' => $this->ids, 'operation' => 'service_status', 'value' => 'إيقاف مؤقت'],
                ['ids' => array_reverse($this->ids), 'operation' => 'ownership_type', 'value' => 'ملك'],
            ]);

            $this->assertSame([['applied', 60], ['applied', 60]], $results, "round {$round}");
            $this->assertSame(['إيقاف مؤقت'], $this->distinct($this->column('service_status'), $this->ids), "round {$round}");
            $this->assertSame(['ملك'], $this->distinct($this->column('ownership_type'), $this->ids), "round {$round}");
        }

        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * @param  list<array{ids:list<int>,operation:string,value:mixed,user?:int}>  $workers
     * @return list<array{0:string,1:int}>
     */
    private function race(array $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        // `+`: a worker that names its own user keeps it.
        $spawned = array_map(fn (array $worker): array => $this->spawn($worker + ['user' => $this->actor->id], $startAt), $workers);

        return array_map(fn (array $worker): array => $this->collect($worker), $spawned);
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'bulk-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-account-bulk-edit.php'),
            json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), $resultFile, (string) $startAt,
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
     * @return array{0:string,1:int}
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
        $this->assertNotSame('', $raw, "a worker wrote no result. stdout={$stdout} stderr={$stderr}");
        $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue((bool) ($result['ok'] ?? false), $raw);

        return [(string) $result['status'], (int) ($result['changed'] ?? -1)];
    }

    /** An employee whose accounts are one Classification's — a scope that is a query, not "all". */
    private function scopedEditor(): User
    {
        $editor = User::factory()->create(['role' => User::ROLE_EMPLOYEE]);
        $editor->forceFill(['account_scope_mode' => 'restricted'])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $editor->id,
            'classification_id' => $this->classificationId,
            'granted_at' => now(),
        ])->save();

        return $editor->fresh();
    }

    /** @return array<int,string|null> the column, by account id */
    private function column(string $column): array
    {
        return StarlinkAccount::query()->pluck($column, 'id')->all();
    }

    /**
     * @param  array<int,string|null>  $values
     * @param  list<int>  $ids
     * @return list<string|null>
     */
    private function distinct(array $values, array $ids): array
    {
        return array_values(array_unique(array_map(static fn (int $id): ?string => $values[$id] ?? null, $ids)));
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
