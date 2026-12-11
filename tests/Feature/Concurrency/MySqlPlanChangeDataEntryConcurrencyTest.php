<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePlanChangeExecution as Execution;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeExecutionService;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\TestCase;
use Throwable;

/**
 * A «تغيير الباقة» proved twice at once, on MySQL (2026-10-22).
 *
 * The claimant's verified report and a live sync reading the target can land
 * together. Both lock the execution row; whichever turns it verified queues
 * the Data Entry item in its own transaction, and the other finds it verified
 * and queues nothing — `(submission_id, operation)` is the last word. These
 * run as separate OS processes released together.
 *
 * Manual completion now owes the same administrative follow-up. It must not
 * manufacture provider verification, and its request/account foreign keys
 * must not reverse the order of a concurrent live sync's locks.
 */
final class MySqlPlanChangeDataEntryConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    private const ROUNDS = 4;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private User $operator;

    private StarlinkAccount $account;

    private User $manualUser;

    private IntakeOperator $manualOperator;

    private FakeIntakeTelegramClient $telegram;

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
        $this->telegram = new FakeIntakeTelegramClient;
        $this->app->instance(IntakeTelegramClient::class, $this->telegram);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1009001',
            'data_entry_group_topic_id' => 77,
        ])->save();
        $classification = Classification::create(['name' => 'شركة الشام']);
        $this->operator = User::factory()->create();
        $this->manualUser = User::factory()->create([
            'role' => User::ROLE_EMPLOYEE,
            'is_admin' => false,
            'telegram_chat_id' => '883201',
            'telegram_linked_at' => now(),
        ]);
        $this->manualOperator = IntakeOperator::create([
            'user_id' => $this->manualUser->id,
            'telegram_id' => '883201',
            'is_active' => true,
        ]);
        $this->manualOperator->assignedClassifications()->sync([$classification->id]);
        $this->account = StarlinkAccount::createWithNumber(['account_number' => '271']);
        $this->account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'financial_value_amount' => '65.00',
            'classification_id' => $classification->id,
        ])->saveQuietly();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_a_report_and_a_sync_proving_it_at_once_queue_one_item(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $execution = $this->unknownExecution("RACEV{$round}");

            $statuses = $this->race([
                ['report', ['user' => $this->operator->id, 'execution' => $execution->public_id]],
                ['sync', ['user' => $this->operator->id, 'account' => $this->account->id, 'correlation' => $execution->correlation_id]],
            ]);

            $this->assertSame(['synced', 'verified'], $statuses, "round {$round}");
            $this->assertSame(Execution::STATE_VERIFIED, $execution->fresh()->state, "round {$round}");
            $tasks = ActivationDataEntryTask::query()->where('submission_id', $execution->submission_id)->get();
            $this->assertCount(1, $tasks, "round {$round}: one item");
            $this->assertSame(ActivationDataEntryTask::OPERATION_PLAN_CHANGE, $tasks[0]->operation);
            $this->assertSame((int) $execution->id, (int) $tasks[0]->plan_change_execution_id);
            $this->assertNotNull($tasks[0]->notice_message_id, "round {$round}: its notice went out");
        }
    }

    public function test_two_verified_reports_at_once_queue_one_item(): void
    {
        foreach (range(1, self::ROUNDS) as $round) {
            $execution = $this->unknownExecution("RACER{$round}");
            $report = ['report', ['user' => $this->operator->id, 'execution' => $execution->public_id]];

            $this->assertSame(['verified', 'verified'], $this->race([$report, $report]), "round {$round}");
            $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $execution->submission_id)->count(), "round {$round}");
        }
    }

    /** @return iterable<string,array{string,string}> */
    public static function manualRaces(): iterable
    {
        foreach (['manual-complete', 'manual-status'] as $manual) {
            foreach (['report', 'sync'] as $proof) {
                yield $manual.' against '.$proof => [$manual, $proof];
            }
        }
    }

    #[DataProvider('manualRaces')]
    public function test_manual_completion_and_provider_proof_racing_keep_one_follow_up(string $manual, string $proof): void
    {
        foreach (range(1, 2) as $round) {
            $execution = $this->unknownExecution('MANUAL'.$round);
            $beforeAccount = $this->account->fresh()->getAttributes();
            $results = $this->raceResults([
                [$manual, ['user' => $this->manualUser->id, 'submission' => $execution->submission_id]],
                $this->proofWorker($proof, $execution),
            ]);
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame(['done', $proof === 'sync' ? 'synced' : 'verified'], $statuses);
            $this->assertSame('done', IntakeSubmission::query()->findOrFail($execution->submission_id)->status);
            $this->assertSame(Execution::STATE_VERIFIED, $execution->fresh()->state);
            $this->assertSame(1, (int) $execution->fresh()->active_slot);
            $this->assertSame(1, Execution::query()->where('submission_id', $execution->submission_id)->count());
            $this->assertSame($beforeAccount, $this->account->fresh()->getAttributes());

            $tasks = ActivationDataEntryTask::query()->where('submission_id', $execution->submission_id)->get();
            $this->assertCount(1, $tasks);
            $task = $tasks->sole();
            $this->assertSame(ActivationDataEntryTask::STATUS_PENDING, $task->status);
            $notices = array_merge(...array_column($results, 'data_entry_notices'));
            $this->assertCount(1, $notices, 'Only the transaction that created the task announces it.');
            $this->assertSame('-1009001', $notices[0]['chat_id']);
            $this->assertSame(77, $notices[0]['topic_id']);
            $this->assertStringContainsString($execution->submission_reference, $notices[0]['text']);
            $this->assertNotNull($task->notice_message_id);

            if ($task->plan_change_execution_id === null) {
                $this->assertSame('manual_completion', $task->plan_change_completion['source']);
                $this->assertSame('100gb', $task->plan_change_completion['current_package']);
                $this->assertSame('unlimited', $task->plan_change_completion['target_package']);
                $this->assertSame($this->manualUser->id, $task->plan_change_completion['completed_by_user_id']);
                $this->assertStringNotContainsString('من Starlink', $notices[0]['text']);
            } else {
                $this->assertSame((int) $execution->id, (int) $task->plan_change_execution_id);
                $this->assertNull($task->plan_change_completion);
                $this->assertStringContainsString('من Starlink', $notices[0]['text']);
            }
        }
    }

    /** @return iterable<string,array{string}> */
    public static function manualSurfaces(): iterable
    {
        yield 'completion transaction' => ['manual-complete'];
        yield 'direct status transaction' => ['manual-status'];
    }

    /**
     * Holding the account makes a manual completion wait BEFORE it takes the
     * request. The sync can still reach the request through the task's foreign
     * key and commit. Taking request then account creates the opposite waits
     * and deadlocks; a sync has no automatic transaction retry to hide that.
     */
    #[DataProvider('manualSurfaces')]
    public function test_a_manual_completion_waiting_for_the_account_does_not_block_a_syncs_request_key(string $manual): void
    {
        $execution = $this->unknownExecution('LOCKMAN1');
        $worker = null;
        $error = null;
        $deadlocksBefore = (int) DB::table('information_schema.innodb_metrics')->where('name', 'lock_deadlocks')->value('count');
        $timeout = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS timeout')->timeout;
        DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
        DB::beginTransaction();
        try {
            $account = StarlinkAccount::query()->whereKey($this->account->id)->lockForUpdate()->firstOrFail();
            $worker = $this->spawn($manual, [
                'user' => $this->manualUser->id,
                'submission' => $execution->submission_id,
            ], microtime(true));
            $this->awaitAccountLockWait();

            // A stronger probe than the FK's shared lock: the manual waiter
            // cannot already own this request while waiting for our account.
            DB::select('SELECT id FROM intake_submissions WHERE id = ? FOR UPDATE', [$execution->submission_id]);
            app(PlanChangeExecutionService::class)->confirmFromLiveSync(
                $account, $this->operator, $execution->correlation_id, 'unlimited',
                'cy-consumer-subscription-mini-mobile-regional-increased-0526', 'SL-271-1', 'SUB-271-1', true,
            );
            DB::commit();
        } catch (Throwable $e) {
            $error = $e;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }

        // Always join the worker after releasing the parent locks, including
        // the failure path, so a regression cannot leave a process behind.
        $result = $worker === null ? null : $this->collectResult($worker);
        if ($error !== null) {
            throw $error;
        }
        $this->assertSame('done', $result['status']);
        $this->assertSame([], $result['data_entry_notices']);
        $this->assertSame($deadlocksBefore, (int) DB::table('information_schema.innodb_metrics')->where('name', 'lock_deadlocks')->value('count'));
        $task = ActivationDataEntryTask::query()->where('submission_id', $execution->submission_id)->sole();
        $this->assertSame((int) $execution->id, (int) $task->plan_change_execution_id);
        $this->assertNull($task->plan_change_completion);
        $this->assertCount(1, $this->telegram->renderHistoryFor('-1009001'));
        $this->assertSame(Execution::STATE_VERIFIED, $execution->fresh()->state);
    }

    /** @return iterable<string,array{string,string}> */
    public static function authorityRevocations(): iterable
    {
        foreach (self::manualSurfaces() as $surface => [$manual]) {
            foreach (['assignment', 'disabled'] as $revocation) {
                yield $surface.' after '.$revocation => [$manual, $revocation];
            }
        }
    }

    /**
     * Assignment removal and user disabling commit before ownership release.
     * Authority must see that removal after an account wait, even while the
     * old owner still occupies the request. A preliminary ordinary SELECT
     * inside this transaction would retain the revoked pivot in MySQL's
     * repeatable-read snapshot and incorrectly permit completion.
     */
    #[DataProvider('authorityRevocations')]
    public function test_authority_revoked_while_completion_waits_for_the_account_is_seen(string $manual, string $revocation): void
    {
        $execution = $this->unknownExecution('REVOKE01');
        $worker = null;
        $error = null;
        DB::beginTransaction();
        try {
            StarlinkAccount::query()->whereKey($this->account->id)->lockForUpdate()->firstOrFail();
            $worker = $this->spawn($manual, [
                'user' => $this->manualUser->id,
                'submission' => $execution->submission_id,
            ], microtime(true));
            $this->awaitAccountLockWait();
            if ($revocation === 'assignment') {
                DB::table('intake_operator_party')
                    ->where('intake_operator_id', $this->manualOperator->id)
                    ->where('classification_id', $this->account->classification_id)
                    ->delete();
            } else {
                User::query()->whereKey($this->manualUser->id)->update(['disabled_at' => now()]);
            }
            DB::commit();
        } catch (Throwable $e) {
            $error = $e;
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $result = $worker === null ? null : $this->collectResult($worker);
        if ($error !== null) {
            throw $error;
        }

        $this->assertSame($manual === 'manual-complete' ? 'not_completed' : 'forbidden', $result['status']);
        $this->assertSame([], $result['data_entry_notices']);
        $request = IntakeSubmission::query()->findOrFail($execution->submission_id);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $request->status);
        $this->assertSame((int) $this->manualOperator->id, (int) $request->owner_operator_id);
        $this->assertSame(0, ActivationDataEntryTask::query()->where('submission_id', $request->id)->count());
        $this->assertSame(Execution::STATE_VERIFICATION_UNKNOWN, $execution->fresh()->state);
        $this->assertSame(1, (int) $execution->fresh()->active_slot);
    }

    /**
     * A caller may already have a read view when it reaches the service. The
     * unique key still decides who created the task; duplicate recovery must
     * use a current read to find the winner, not repeat the stale SELECT.
     */
    public function test_a_completion_inside_an_older_snapshot_reuses_the_verified_task(): void
    {
        $execution = $this->unknownExecution('OLDVIEW1');
        $request = IntakeSubmission::query()->findOrFail($execution->submission_id);
        DB::beginTransaction();
        try {
            $this->assertSame(0, ActivationDataEntryTask::query()->where('submission_id', $request->id)->count());
            [$mode, $arguments] = $this->proofWorker('report', $execution);
            $result = $this->collectResult($this->spawn($mode, $arguments, microtime(true)));
            $this->assertSame('verified', $result['status']);
            $this->assertCount(1, $result['data_entry_notices']);
            $this->assertSame(0, ActivationDataEntryTask::query()->where('submission_id', $request->id)->count(), 'The parent still has the old read view.');

            $completed = app(SubmissionStatusService::class)->change(
                $this->manualUser, $request, IntakeSubmission::STATUS_DONE, null, false,
            );
            $this->assertSame(IntakeSubmission::STATUS_DONE, $completed->status);
            DB::commit();
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
        $task = ActivationDataEntryTask::query()->where('submission_id', $request->id)->sole();
        $this->assertSame((int) $execution->id, (int) $task->plan_change_execution_id);
        $this->assertNull($task->plan_change_completion);
        $this->assertSame([], $this->telegram->renderHistoryFor('-1009001'));
    }

    /** @return iterable<string,array{string}> */
    public static function manualTaskStates(): iterable
    {
        yield 'pending manual task' => [ActivationDataEntryTask::STATUS_PENDING];
        yield 'already entered manual task' => [ActivationDataEntryTask::STATUS_COMPLETED];
    }

    #[DataProvider('manualTaskStates')]
    public function test_later_concurrent_proofs_preserve_the_first_manual_task_and_its_notice(string $status): void
    {
        $execution = $this->unknownExecution('FIRSTMAN');
        $request = IntakeSubmission::query()->findOrFail($execution->submission_id);
        $this->assertNotNull(app(RequestCompletionService::class)->complete($this->manualOperator, $request));
        $this->assertSame(Execution::STATE_VERIFICATION_UNKNOWN, $execution->fresh()->state);
        $this->assertSame(1, (int) $execution->fresh()->active_slot);
        $task = ActivationDataEntryTask::query()->where('submission_id', $request->id)->sole();
        $this->assertNull($task->plan_change_execution_id);
        $this->assertSame('manual_completion', $task->plan_change_completion['source']);
        $this->assertCount(1, $this->telegram->renderHistoryFor('-1009001'));
        if ($status === ActivationDataEntryTask::STATUS_COMPLETED) {
            $task->forceFill([
                'status' => $status,
                'completed_at' => now(),
                'completed_by_user_id' => $this->manualUser->id,
            ])->save();
        }
        $before = $task->fresh()->getAttributes();
        $beforeAccount = $this->account->fresh()->getAttributes();

        $results = $this->raceResults([
            $this->proofWorker('report', $execution),
            $this->proofWorker('sync', $execution),
        ]);
        $this->assertSame([], array_merge(...array_column($results, 'data_entry_notices')));
        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $request->id)->count());
        $this->assertSame($before, $task->fresh()->getAttributes());
        $this->assertSame($beforeAccount, $this->account->fresh()->getAttributes());
        $this->assertSame(Execution::STATE_VERIFIED, $execution->fresh()->state);
        $this->assertSame(1, Execution::query()->where('submission_id', $request->id)->count());
    }

    // ---- harness ----------------------------------------------------------------------

    /** A request whose change may have landed and nothing proved yet. */
    private function unknownExecution(string $reference): Execution
    {
        $request = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'plan_change',
            'identifier_type' => 'account_number', 'identifier_value' => '271',
            'sender_telegram_id' => '883100', 'status' => 'pending', 'approval_status' => 'approved',
            'priority' => 'normal', 'payload' => ['current_package' => '100gb', 'target_package' => 'unlimited'],
            'classification_id' => $this->account->classification_id,
            'owner_operator_id' => $this->manualOperator->id,
        ]);
        $execution = new Execution;
        $execution->forceFill([
            'public_id' => (string) Str::uuid(),
            'correlation_id' => (string) Str::uuid(),
            'submission_id' => $request->id,
            'submission_reference' => $reference,
            'command_revision' => 0,
            'current_package' => '100gb',
            'target_package' => 'unlimited',
            'target_product_id' => 'cy-consumer-subscription-mini-mobile-regional-increased-0526',
            'service_line_id' => 'SL-271-1', 'subscription_reference_id' => 'SUB-271-1',
            'starlink_account_id' => $this->account->id,
            'account_number' => '271',
            'executed_by_user_id' => $this->operator->id,
            'state' => Execution::STATE_VERIFICATION_UNKNOWN,
            'active_slot' => 1,
            'claimed_at' => now(),
            'lease_expires_at' => now()->addSeconds(Execution::LEASE_SECONDS),
            'reported_at' => now(),
        ])->save();

        return $execution->fresh();
    }

    /**
     * @param  list<array{0:string,1:array<string,int|string>}>  $workers
     * @return list<string> the workers' statuses, sorted
     */
    private function race(array $workers): array
    {
        $statuses = array_column($this->raceResults($workers), 'status');
        sort($statuses);

        return $statuses;
    }

    /**
     * @param  list<array{0:string,1:array<string,int|string>}>  $workers
     * @return list<array<string,mixed>>
     */
    private function raceResults(array $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $spawned = array_map(fn (array $worker): array => $this->spawn($worker[0], $worker[1], $startAt), $workers);

        return array_map(fn (array $worker): array => $this->collectResult($worker), $spawned);
    }

    /** @return array{0:string,1:array<string,int|string>} */
    private function proofWorker(string $mode, Execution $execution): array
    {
        return [$mode, $mode === 'report'
            ? ['user' => $this->operator->id, 'execution' => $execution->public_id]
            : ['user' => $this->operator->id, 'account' => $this->account->id, 'correlation' => $execution->correlation_id]];
    }

    private function awaitAccountLockWait(): void
    {
        $until = microtime(true) + 10;
        while (microtime(true) < $until) {
            $waiting = DB::selectOne(
                'SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w '
                .'JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID = w.REQUESTING_ENGINE_LOCK_ID '
                ."WHERE l.OBJECT_SCHEMA = ? AND l.OBJECT_NAME = 'starlink_accounts'",
                [config('database.connections.mysql.database')],
            );
            if ((int) $waiting->n > 0) {
                return;
            }
            usleep(50_000);
        }
        $this->fail('The manual worker never waited for the held account.');
    }

    /**
     * @param  array<string,int|string>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments, float $startAt): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'plan-verify-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-plan-change-verify.php'),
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

    /**
     * @param  array{0:resource,1:array<int,resource>,2:string}  $worker
     * @return array<string,mixed>
     */
    private function collectResult(array $worker): array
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

        return $result;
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
