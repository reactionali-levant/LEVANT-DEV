<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTask;
use App\Modules\StarlinkIntake\Models\IntakeSupplierTaskDelivery;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskOperatorFlow;
use App\Modules\StarlinkIntake\Services\SupplierTask\SupplierTaskService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Audit\AuditEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;

/**
 * «طلبات المورد» under genuine concurrency, on MySQL.
 *
 * SQLite takes turns on one connection, so it cannot show that the task row
 * lock and `UNIQUE (starlink_account_id, type, open_slot)` — not the order
 * the test ran things in — keep a double-submitted request from reaching the
 * supplier twice and two suppliers' answers from both landing. Separate OS
 * processes released together, three rounds each; and the schema's CHECKs,
 * which MySQL enforces and SQLite does not.
 */
final class MySqlSupplierTaskConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $operatorUser;

    private StarlinkAccount $account;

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

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
        ])->save();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->operatorUser = User::factory()->create(['telegram_chat_id' => '881300']);
        $operator = IntakeOperator::create(['user_id' => $this->operatorUser->id, 'telegram_id' => '881300', 'is_active' => true]);
        $operator->assignedClassifications()->sync([$classification->id]);
        foreach (['881900', '881901'] as $chat) {
            User::factory()->create()->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => $chat])->save();
        }
        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271']);
        $this->account->forceFill(['classification_id' => $classification->id])->saveQuietly();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_a_double_submitted_request_reaches_the_supplier_once(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateTasks();
            }
            $create = ['create', ['user' => $this->operatorUser->id, 'account' => $this->account->id, 'type' => 'payment']];

            $statuses = $this->race([$create, $create]);

            $this->assertSame(['created', 'supplier_task_exists'], $statuses, "round {$round}");
            $this->assertSame(1, IntakeSupplierTask::query()->where('open_slot', 1)->count());
            $this->assertSame(1, IntakeSupplierTaskDelivery::query()->where('recipient', 'supplier')->count(), 'one card');
        }
    }

    public function test_two_suppliers_answering_at_once_decide_it_once(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateTasks();
            }
            $token = $this->ask();

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['resolve', ['token' => $token, 'chat' => '881901']],
            ]);

            $this->assertSame(['decided', 'done'], $statuses, "round {$round}");
            $task = IntakeSupplierTask::query()->sole();
            $this->assertSame('done', $task->status);
            $this->assertNull($task->open_slot);
            $this->assertSame(1, AuditEvent::query()->where('action', 'intake.supplier_task.resolved')->count());
            $this->assertSame(1, IntakeSupplierTaskDelivery::query()->where('recipient', 'operator')->count(), 'one notice owed');
        }
    }

    public function test_a_yes_and_a_no_reason_at_once_have_exactly_one_answer(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateTasks();
            }
            $token = $this->ask();
            $this->assertSame('note_requested', app(SupplierTaskService::class)->requestNote($token, '881901'));

            $statuses = $this->race([
                ['resolve', ['token' => $token, 'chat' => '881900']],
                ['note', ['chat' => '881901', 'text' => 'لا يوجد رصيد']],
            ]);

            $task = IntakeSupplierTask::query()->sole();
            if ($task->status === 'done') {
                $this->assertSame(['done', 'note_refused'], $statuses, "round {$round}");
                $this->assertNull($task->outcome_note);
            } else {
                $this->assertSame('not_done', $task->status, "round {$round}");
                $this->assertSame(['decided', 'noted'], $statuses);
                $this->assertSame('لا يوجد رصيد', $task->outcome_note);
            }
            $this->assertNull($task->note_prompt_open);
            $this->assertSame(1, IntakeSupplierTaskDelivery::query()->where('recipient', 'operator')->count());
        }
    }

    /** A double tap of the bot's «✅ إرسال إلى المورد»: one task, one «أُرسل», the other told the screen is gone. */
    public function test_a_double_tapped_confirm_files_one_task(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateTasks();
            }
            $conversations = app(ConversationService::class);
            $conversation = $conversations->startWith('881300', SupplierTaskOperatorFlow::COMMAND, SupplierTaskOperatorFlow::STEP_REVIEW, [
                'flow' => '0a1b2c3d', 'account_id' => $this->account->id, 'account_number' => '271', 'type' => 'payment', 'note' => null,
            ]);
            $data = 'os:y:0a1b2c3d:'.$conversations->nextRevision($conversation);
            $tap = ['confirm', ['chat' => '881300', 'data' => $data]];

            $statuses = $this->race([$tap, $tap]);

            $this->assertSame(['sent', 'stale'], $statuses, "round {$round}");
            $this->assertSame(1, IntakeSupplierTask::query()->count());
            $this->assertSame(0, AuditEvent::query()->where('action', 'intake.supplier_task.denied')->count(), 'the losing tap reached create()');
        }
    }

    /** «سحب الطلب» and a supplier's «✅» at once: exactly one ends the task. */
    public function test_a_withdrawal_and_a_yes_at_once_end_the_task_once(): void
    {
        foreach (range(1, 3) as $round) {
            if ($round > 1) {
                $this->truncateTasks();
            }
            $token = $this->ask();
            $task = IntakeSupplierTask::query()->sole();

            $statuses = $this->race([
                ['withdraw', ['user' => $this->operatorUser->id, 'task' => $task->public_id]],
                ['resolve', ['token' => $token, 'chat' => '881900']],
            ]);

            $task->refresh();
            if ($task->status === 'cancelled') {
                // The «✅» met the task already withdrawn, under its row lock.
                $this->assertSame(['withdrawn', 'withdrawn'], $statuses, "round {$round}");
                $this->assertSame(0, IntakeSupplierTaskDelivery::query()->where('recipient', 'operator')->count());
            } else {
                $this->assertSame('done', $task->status, "round {$round}");
                $this->assertSame(['done', 'state_conflict'], $statuses);
                $this->assertSame(1, IntakeSupplierTaskDelivery::query()->where('recipient', 'operator')->count());
            }
            $this->assertNull($task->open_slot);
            $this->assertSame(1, AuditEvent::query()->whereIn('action', ['intake.supplier_task.withdrawn', 'intake.supplier_task.resolved'])->count());
        }
    }

    /** The CHECKs, which MySQL enforces and SQLite cannot. */
    public function test_the_schema_refuses_an_incoherent_task(): void
    {
        $this->ask();
        $id = IntakeSupplierTask::query()->sole()->id;

        foreach ([
            'an open task with no slot' => ['open_slot' => null],
            'a decided task holding the slot' => ['status' => 'done', 'decided_at' => now()],
            'a decided task with no decision time' => ['status' => 'done', 'open_slot' => null],
            'a refusal with no reason' => ['status' => 'not_done', 'open_slot' => null, 'decided_at' => now()],
            'an unknown type' => ['type' => 'refund'],
            'an open note on an answered task' => ['status' => 'done', 'open_slot' => null, 'decided_at' => now(), 'note_prompt_open' => 1, 'note_prompt_chat_id' => '881900'],
            'a withdrawn task holding the slot' => ['status' => 'cancelled', 'decided_at' => now()],
            'a withdrawn task with no decision time' => ['status' => 'cancelled', 'open_slot' => null],
        ] as $what => $change) {
            try {
                DB::table('intake_supplier_tasks')->where('id', $id)->update($change);
                $this->fail("{$what} was accepted");
            } catch (QueryException $e) {
                $this->assertStringContainsString('3819', $e->getMessage(), $what);
            }
        }
        // The control: a coherent answer is accepted.
        DB::table('intake_supplier_tasks')->where('id', $id)->update(['status' => 'not_done', 'open_slot' => null, 'decided_at' => now(), 'outcome_note' => 'x']);
        $this->assertSame('not_done', IntakeSupplierTask::query()->sole()->status);

        try {
            DB::table('intake_supplier_task_deliveries')->insert(['task_id' => $id, 'recipient' => 'requester', 'status' => 'pending', 'attempt_count' => 0]);
            $this->fail('a requester delivery was accepted');
        } catch (QueryException $e) {
            $this->assertStringContainsString('3819', $e->getMessage(), 'a supplier task has no requester');
        }
    }

    // ---- helpers -------------------------------------------------------------

    /** A payment task for the fixture account; answers the card's token. */
    private function ask(): string
    {
        $telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $telegram);
        app(SupplierTaskService::class)->create($this->operatorUser, $this->account->id, 'payment', null, SupplierTaskService::CHANNEL_WEB);
        $token = substr((string) ($telegram->lastRenderedCallbacks('-1001')[0] ?? ''), 5);
        $this->assertNotSame('', $token);

        return $token;
    }

    private function truncateTasks(): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['intake_supplier_task_deliveries', 'intake_supplier_tasks', 'intake_conversations', 'audit_events'] as $table) {
            DB::statement('TRUNCATE TABLE `'.$table.'`');
        }
        DB::statement('SET FOREIGN_KEY_CHECKS=1');
    }

    /**
     * @param  list<array{0:string,1:array<string,int|string>}>  $workers
     * @return list<string> sorted statuses of the workers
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
     * @param  array<string,int|string>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'task-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-supplier-task.php'),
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
