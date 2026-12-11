<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Modules\StarlinkIntake\Models\IntakeCompletionDraft;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminder;
use App\Modules\StarlinkIntake\Models\IntakeStopDueReminderDelivery;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestCompletionService;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Intake\StopDueReminderFixture;
use Tests\TestCase;

/**
 * A near-due stop reminder beside the writers it races, on MySQL.
 *
 * Every order is forced, not hoped for: this test's own connection holds one
 * side open in a transaction, a real `php` process runs the other and is seen
 * waiting on the row lock (performance_schema), and only then does the first
 * side commit.
 *
 * - Two reminder workers on one owed interval: exactly one message.
 * - A second worker arriving while the first is mid-send: it sees the claim
 *   and sends nothing.
 * - The Operator's «إنهاء» committing first: no reminder after it.
 * - A reminder in flight when «إنهاء» is pressed: the completion waits for
 *   it, finishes, and nothing is sent after.
 * - The request handed to another Operator first: the new owner is warned,
 *   the old one is not.
 * - A stop → temporary stop conversion approved while a worker waits: the
 *   worker finds the reminder carried, not ended, and the owed interval is
 *   sent once, under the new type.
 * - A worker holding the request when that approval arrives: the approval
 *   waits, carries the reminder and sends the owed interval itself.
 * - A warning in flight across the conversion and its approval: recorded
 *   once, its old buttons refused, the next one named for the new type.
 */
final class MySqlStopDueReminderConcurrencyTest extends TestCase
{
    use StopDueReminderFixture;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

    private static bool $migrated = false;

    private IntakeSubmission $submission;

    private IntakeStopDueReminder $reminder;

    /** @var array<int,array{0:resource,1:array<int,resource>,2:string}> spawned and not yet collected */
    private array $workers = [];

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

        $this->setUpStopDueFixture();
        // The workers run on the real clock, so this side does too.
        $this->travelBack();
        $this->dueOn(CarbonImmutable::now((string) config('app.timezone'))->addDays(2)->format('Y-m-d'));

        $this->submission = $this->fileStop();
        $this->approve($this->submission);
        $this->reminder = $this->reminderFor($this->submission);
        $this->assertSame(1, $this->reminder->delivered_count, 'the approval did not send the first warning');
        // The next interval is owed now.
        IntakeStopDueReminder::query()->whereKey($this->reminder->id)->update(['next_reminder_at' => now()->subMinute()]);
    }

    /**
     * A test that fails while this connection holds a transaction must not
     * leave it behind: its locks would hold the next test's TRUNCATE forever,
     * and a worker still waiting on them would write into the next test.
     */
    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($this->workers as [$process, $pipes, $resultFile]) {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            @unlink($resultFile);
        }
        $this->workers = [];

        parent::tearDown();
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_two_workers_on_one_owed_interval_send_it_once(): void
    {
        $deadlocks = $this->deadlocks();

        DB::beginTransaction();
        IntakeSubmission::query()->lockForUpdate()->findOrFail($this->submission->id);
        $first = $this->spawn('remind', ['reminder' => $this->reminder->id]);
        $second = $this->spawn('remind', ['reminder' => $this->reminder->id]);
        $this->waitForLockWaits(2);
        DB::commit();

        $results = [$this->collect($first), $this->collect($second)];
        foreach ($results as $result) {
            $this->assertTrue($result['ok'], json_encode($result));
        }
        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertContains('sent', $statuses);
        $this->assertSame(1, count(array_keys($statuses, 'sent', true)), 'one interval was sent twice: '.json_encode($statuses));
        $this->assertSame([self::OWNER], array_merge(...array_column($results, 'sent_to')));
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->count());
        $this->assertSame(2, $this->reminder->fresh()->delivered_count);
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    public function test_a_worker_arriving_mid_send_sees_the_claim_and_sends_nothing(): void
    {
        $release = sys_get_temp_dir().'/stop-due-release-'.bin2hex(random_bytes(6));
        $first = $this->spawn('remind', ['reminder' => $this->reminder->id, 'hold' => $release]);
        try {
            // The first worker has committed its claim and is waiting on Telegram.
            $until = microtime(true) + 20;
            while (IntakeStopDueReminderDelivery::query()->where('cycle', 2)->where('status', IntakeStopDueReminderDelivery::STATUS_SENDING)->doesntExist()) {
                $this->assertLessThan($until, microtime(true), 'the first worker never claimed the interval');
                usleep(50_000);
            }

            $this->assertSame(['ok' => true, 'status' => 'in_flight', 'sent_to' => []], $this->collect($this->spawn('remind', ['reminder' => $this->reminder->id])));
        } finally {
            touch($release);
        }

        $this->assertSame(['ok' => true, 'status' => 'sent', 'sent_to' => [self::OWNER]], $this->collect($first));
        @unlink($release);
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->count());
        $this->assertNull($this->reminder->fresh()->claimed_at);
    }

    public function test_a_completion_that_commits_first_leaves_nothing_to_send(): void
    {
        $deadlocks = $this->deadlocks();
        $this->stageCompletion();

        DB::beginTransaction();
        $this->assertNotNull(app(RequestCompletionService::class)->finish($this->owner, self::OWNER, $this->submission->fresh()));
        $worker = $this->spawn('remind', ['reminder' => $this->reminder->id]);
        $this->waitForLockWaits(1);
        DB::commit();

        $result = $this->collect($worker);
        $this->assertSame(['ok' => true, 'status' => 'ended', 'sent_to' => []], $result);
        $fresh = $this->reminder->fresh();
        $this->assertSame(IntakeStopDueReminder::ENDED_DONE, $fresh->ended_reason);
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->count(), 'a reminder was claimed after the request was done');
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    public function test_a_reminder_in_flight_does_not_block_or_outlive_the_completion(): void
    {
        $deadlocks = $this->deadlocks();
        $this->stageCompletion();

        DB::beginTransaction();
        $this->assertSame('sent', app(StopDueReminderService::class)->remind($this->reminder->id)->status);
        $worker = $this->spawn('finish', ['operator' => $this->owner->id, 'submission' => $this->submission->id]);
        $this->waitForLockWaits(1);
        DB::commit();

        $this->assertSame(['ok' => true, 'status' => 'finished', 'sent_to' => []], $this->collect($worker));
        $this->assertSame(IntakeSubmission::STATUS_DONE, $this->submission->fresh()->status);

        IntakeStopDueReminder::query()->whereKey($this->reminder->id)->update(['next_reminder_at' => now()->subMinute()]);
        $this->assertSame('ended', app(StopDueReminderService::class)->remind($this->reminder->id)->status);
        $this->assertSame(2, IntakeStopDueReminderDelivery::query()->count());
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    public function test_a_handover_that_commits_first_warns_the_new_owner_only(): void
    {
        $deadlocks = $this->deadlocks();

        DB::beginTransaction();
        IntakeSubmission::query()->lockForUpdate()->findOrFail($this->submission->id)
            ->forceFill(['owner_operator_id' => $this->other->id])->save();
        $worker = $this->spawn('remind', ['reminder' => $this->reminder->id]);
        $this->waitForLockWaits(1);
        DB::commit();

        $this->assertSame(['ok' => true, 'status' => 'sent', 'sent_to' => [self::OTHER]], $this->collect($worker));
        $this->assertSame(
            [$this->other->id],
            IntakeStopDueReminderDelivery::query()->where('cycle', 2)->pluck('operator_id')->map(fn ($id): int => (int) $id)->all(),
        );
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * The approval commits first. This connection approves inside its own
     * open transaction, so the carry and the approval's own send of the owed
     * interval commit together while the worker waits on the request: the
     * worker must then find the same reminder at the new revision — not end it
     * as a revision it was not armed for — and owe nothing more.
     */
    public function test_a_stop_to_temporary_stop_approval_committing_first_carries_the_reminder_past_a_waiting_worker(): void
    {
        $deadlocks = $this->deadlocks();
        $this->convert($this->submission, 't', $this->owner);

        DB::beginTransaction();
        IntakeSubmission::query()->lockForUpdate()->findOrFail($this->submission->id);
        $worker = $this->spawn('remind', ['reminder' => $this->reminder->id]);
        $this->waitForLockWaits(1);
        $this->assertSame('approved', app(IntakeApprovalService::class)->approve($this->supervisor(), $this->submission->id, 1)->status);
        DB::commit();

        $this->assertSame(['ok' => true, 'status' => 'not_due', 'sent_to' => []], $this->collect($worker));
        $reminder = $this->reminder->fresh();
        $this->assertSame([IntakeStopDueReminder::STATUS_ACTIVE, 'device_temporary_stop', 1, 2], [$reminder->status, $reminder->command, $reminder->command_revision, $reminder->delivered_count]);
        $this->assertSame(1, IntakeStopDueReminder::query()->count());
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->count());
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertCount(2, $warnings);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً', $warnings[1]);
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /** A reminder worker holds the request; the approval waits for it, then carries and sends. */
    public function test_a_stop_to_temporary_stop_approval_waiting_on_a_worker_carries_and_sends_once(): void
    {
        $deadlocks = $this->deadlocks();
        $this->convert($this->submission, 't', $this->owner);

        DB::beginTransaction();
        // Still awaiting the Supervisor: the worker holds the rows and sends nothing.
        $this->assertSame('paused', app(StopDueReminderService::class)->remind($this->reminder->id)->status);
        $approval = $this->spawn('approve', ['supervisor' => $this->supervisor()->id, 'submission' => $this->submission->id]);
        $this->waitForLockWaits(1);
        DB::commit();

        $this->assertSame([
            'ok' => true,
            'status' => 'approved',
            'sent_to' => [self::OWNER],
            'warnings' => ['⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً، وتاريخ الاستحقاق '.$this->reminder->payment_due_date->format('Y-m-d').' قريب. يرجى إكمال الطلب.'],
        ], $this->collect($approval));
        $reminder = $this->reminder->fresh();
        $this->assertSame([IntakeStopDueReminder::STATUS_ACTIVE, 'device_temporary_stop', 1, 2], [$reminder->status, $reminder->command, $reminder->command_revision, $reminder->delivered_count]);
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->count());
        $this->assertSame($deadlocks, $this->deadlocks(), 'a deadlock was detected and retried');
    }

    /**
     * A warning claimed for the stop is still on its way when the Operator
     * converts the request and the Supervisor approves: the approval does not
     * send a second one beside it, the one in flight is recorded once on the
     * carried reminder, and its stop-revision buttons are refused.
     */
    public function test_a_warning_in_flight_across_the_conversion_is_recorded_once_and_its_buttons_go_stale(): void
    {
        $release = sys_get_temp_dir().'/stop-due-release-'.bin2hex(random_bytes(6));
        $worker = $this->spawn('remind', ['reminder' => $this->reminder->id, 'hold' => $release]);
        try {
            $until = microtime(true) + 20;
            while (IntakeStopDueReminderDelivery::query()->where('cycle', 2)->where('status', IntakeStopDueReminderDelivery::STATUS_SENDING)->doesntExist()) {
                $this->assertLessThan($until, microtime(true), 'the worker never claimed the interval');
                usleep(50_000);
            }

            $this->convert($this->submission, 't', $this->owner);
            $this->approve($this->submission);
            $this->assertSame('device_temporary_stop', $this->submission->fresh()->command);
            $this->assertCount(1, $this->warningsTo(self::OWNER), 'the approval sent a warning beside the one in flight');
        } finally {
            touch($release);
        }

        $this->assertSame(['ok' => true, 'status' => 'sent', 'sent_to' => [self::OWNER]], $this->collect($worker));
        @unlink($release);
        $reminder = $this->reminder->fresh();
        $this->assertSame(['device_temporary_stop', 1, 2, null], [$reminder->command, $reminder->command_revision, $reminder->delivered_count, $reminder->claimed_at]);
        $this->assertSame(1, IntakeStopDueReminderDelivery::query()->where('cycle', 2)->count());

        // The message in flight was drawn for the stop's revision.
        $this->pressAs(self::OWNER, "st:done:{$this->submission->id}:0");
        $this->assertSame(0, IntakeCompletionDraft::query()->count(), 'a button drawn for the stop opened a completion of the temporary stop');
        $this->pressAs(self::OWNER, "st:done:{$this->submission->id}:1");
        $this->assertSame(1, IntakeCompletionDraft::query()->count());

        // The next one names the request as it is now.
        IntakeStopDueReminder::query()->whereKey($this->reminder->id)->update(['next_reminder_at' => now()->subMinute()]);
        $this->assertSame('sent', app(StopDueReminderService::class)->remind($this->reminder->id)->status);
        $warnings = $this->warningsTo(self::OWNER);
        $this->assertStringStartsWith('⚠️ تذكير: طلب الإيقاف المؤقت للجهاز 1300 ما زال مفتوحاً', end($warnings));
    }

    private function supervisor(): IntakePartySupervisor
    {
        return IntakePartySupervisor::query()->where('telegram_id', self::SUPERVISOR)->firstOrFail();
    }

    /** «تم» on the card: the completion the next «إنهاء» commits. */
    private function stageCompletion(): void
    {
        $this->pressAs(self::OWNER, "st:done:{$this->submission->id}:0");
        $this->assertSame(1, (int) DB::table('intake_completion_drafts')->where('submission_id', $this->submission->id)->count());
    }

    /**
     * @param  array<string,mixed>  $arguments
     * @return array{0:resource,1:array<int,resource>,2:string}
     */
    private function spawn(string $mode, array $arguments): array
    {
        $resultFile = (string) tempnam(sys_get_temp_dir(), 'stop-due-cc-');
        $command = implode(' ', array_map('escapeshellarg', [
            PHP_BINARY, base_path('tests/Support/run-stop-due-reminder.php'),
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
        $this->workers[(int) $process] = [$process, $pipes, $resultFile];

        return [$process, $pipes, $resultFile];
    }

    /**
     * @param  array{0:resource,1:array<int,resource>,2:string}  $worker
     * @return array<string,mixed>
     */
    private function collect(array $worker): array
    {
        [$process, $pipes, $resultFile] = $worker;
        unset($this->workers[(int) $process]);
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

    /** The workers are blocked on a row lock this connection holds — the order is forced. */
    private function waitForLockWaits(int $workers): void
    {
        $until = microtime(true) + 20;
        while (microtime(true) < $until) {
            if ((int) DB::selectOne('SELECT COUNT(DISTINCT REQUESTING_THREAD_ID) AS n FROM performance_schema.data_lock_waits')->n >= $workers) {
                return;
            }
            usleep(50_000);
        }
        $this->fail("fewer than {$workers} workers ever waited on the row lock");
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
