<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two operators pressing إنهاء on the same request at the same instant.
 *
 * SQLite cannot show this. One connection means the two calls take turns and
 * the idempotency guard passes for a reason that has nothing to do with the
 * lock — so the `lockForUpdate()` in `RequestCompletionService::commit()` and
 * the `UNIQUE (submission_id, operation)` index on the data-entry queue are
 * both untested there. These run as separate OS processes against MySQL,
 * released together.
 *
 * ## What must be true afterwards
 *
 * Exactly one of the two calls reports that it finalised. The account moved
 * once. There is one data-entry task, not two. And the internal account note is
 * appended once — a note appended twice is the failure mode that survives every
 * other check, because the request still ends `done` and the status is still
 * right; only the text quietly doubles.
 */
final class MySqlRequestCompletionConcurrencyTest extends TestCase
{
    /** Long enough for both children to boot before either one writes. */
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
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

    // ---- the index itself ----------------------------------------------------

    public function test_the_unique_index_rejects_a_hand_written_duplicate_task(): void
    {
        /*
         * The constraint, checked directly rather than through the service.
         *
         * The service is idempotent on purpose, so a test that only went
         * through it would pass whether or not the index exists — and the index
         * is the half that holds when two connections both find nothing.
         */
        [$operator, $submission, $account] = $this->fixture();
        $queue = app(ActivationDataEntryQueue::class);
        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);

        $this->expectException(QueryException::class);

        DB::table('activation_data_entry_tasks')->insert([
            'submission_id' => $submission->id,
            'operation' => RequestLifecycleEffect::OPERATION_STOP,
            'starlink_account_id' => $account->id,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_same_submission_may_hold_two_different_operations(): void
    {
        /*
         * The control for the test above. The index is on the PAIR, and a
         * blanket "one task per submission" rule would also pass that
         * assertion while being wrong: a request can legitimately leave more
         * than one kind of follow-up.
         */
        [$operator, $submission, $account] = $this->fixture();
        $queue = app(ActivationDataEntryQueue::class);

        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);
        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_REACTIVATION);

        $this->assertSame(2, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
    }

    public function test_enqueueing_the_same_pair_twice_leaves_one_task(): void
    {
        [$operator, $submission, $account] = $this->fixture();
        $queue = app(ActivationDataEntryQueue::class);

        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);
        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);

        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
    }

    // ---- the race ------------------------------------------------------------

    public function test_two_simultaneous_finishes_finalise_exactly_once(): void
    {
        [$operator, $submission, $account] = $this->fixture();
        $account->forceFill(['notes' => 'ملاحظة سابقة'])->saveQuietly();
        $this->draftFor($submission, $operator, 'مدفوع', 'أوقفناه من اللوحة');

        $results = $this->runConcurrently($operator->id, $submission->id, 2);

        foreach ($results as $index => $result) {
            $this->assertTrue($result['ok'] ?? false, "worker {$index} crashed: ".json_encode($result));
        }

        $finalised = count(array_filter($results, static fn (array $r): bool => (bool) ($r['finalised'] ?? false)));
        $this->assertSame(1, $finalised, 'both presses reported finalising the same request');

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertSame(ServiceStatus::Suspended->value, $account->fresh()->service_status);
    }

    public function test_a_simultaneous_double_finish_appends_the_internal_note_once(): void
    {
        /*
         * The failure that hides. A doubled note still leaves the request done
         * and the status right, so every other assertion in this file would
         * pass while the account's note quietly said everything twice.
         */
        [$operator, $submission, $account] = $this->fixture();
        $account->forceFill(['notes' => 'ملاحظة سابقة'])->saveQuietly();
        $this->draftFor($submission, $operator, null, 'أوقفناه من اللوحة');

        $this->runConcurrently($operator->id, $submission->id, 2);

        $notes = (string) $account->fresh()->notes;
        $this->assertSame(
            1,
            substr_count($notes, 'أوقفناه من اللوحة'),
            "the internal note was appended more than once: {$notes}",
        );
        $this->assertStringContainsString('ملاحظة سابقة', $notes, 'the finish destroyed the note that was already there');
    }

    public function test_a_simultaneous_double_finish_leaves_one_data_entry_task(): void
    {
        [$operator, $submission, $account] = $this->fixture();
        $this->draftFor($submission, $operator, 'مدفوع', null);

        $this->runConcurrently($operator->id, $submission->id, 2);

        $this->assertSame(
            1,
            ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count(),
            'a simultaneous double finish queued the same follow-up twice',
        );
    }

    // ---- helpers -------------------------------------------------------------

    /** @return list<array<string,mixed>> */
    private function runConcurrently(int $operatorId, int $submissionId, int $workers): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];

        for ($i = 0; $i < $workers; $i++) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'finish-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                base_path('tests/Support/run-request-completion.php'),
                (string) $operatorId,
                (string) $submissionId,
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

    /**
     * A STAGED draft: the operator already pressed «تم».
     *
     * Completion has been staged since 2026_09_19_000001: a draft with no
     * `target_status` is a card from before staging, and `finish()` refuses it
     * («outcome missing») rather than inferring `done`. This helper used to
     * insert exactly such a draft, so from that migration on BOTH workers were
     * refused, neither finalised, and the race these tests exist to prove went
     * unexercised while they failed on "0 is identical to 1".
     */
    private function draftFor(IntakeSubmission $submission, IntakeOperator $operator, ?string $financial, ?string $note): void
    {
        DB::table('intake_completion_drafts')->insert([
            'submission_id' => $submission->id,
            'operator_telegram_id' => $operator->telegram_id,
            'target_status' => IntakeSubmission::STATUS_DONE,
            'financial_status' => $financial,
            'account_note' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{0:IntakeOperator,1:IntakeSubmission,2:StarlinkAccount} */
    private function fixture(): array
    {
        $user = User::factory()->create([
            'role' => User::ROLE_ADMIN,
            'is_admin' => true,
            'telegram_chat_id' => '700',
            'telegram_linked_at' => now(),
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'c:'.$this->classification->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $operator = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => '700']);

        $account = StarlinkAccount::createWithNumber(['account_number' => '109']);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'classification_id' => $this->classification->id,
            'service_status' => ServiceStatus::Active->value,
        ])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => 'REQCC1',
            'command' => 'device_stop',
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'sender_telegram_id' => '500',
            'owner_operator_id' => $operator->id,
            'classification_id' => $this->classification->id,
            'status' => IntakeSubmission::STATUS_PENDING,
        ]);

        return [$operator, $submission->fresh(), $account->fresh()];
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
