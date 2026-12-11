<?php

declare(strict_types=1);

namespace Tests\Feature\Accounts;

use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ActivationDataEntryQueue;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Lifecycle\RequestLifecycleEffect;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The data-entry queue, once it holds more than activations.
 *
 * The table was built for one event: an activation finishes, somebody enters
 * the provider's identifiers. `activation_job_id` was NOT NULL and the unique
 * key, which is exactly right for that one event and cannot represent a stop.
 *
 * It is generalised rather than duplicated. A second task table would mean two
 * queues, two completion services and two places for the web page to read from,
 * and the operator would have to know which of them a piece of work landed in.
 *
 * ## What this file is really guarding
 *
 * The migration relaxes a NOT NULL column, and on SQLite that is implemented by
 * rebuilding the table. A rebuild can take the named indexes and foreign keys
 * with it — the sibling migration on `intake_activation_jobs` lost its triggers
 * exactly this way. So the guarantees are asserted here directly rather than
 * assumed from the migration having run without error: an assertion that only
 * checks the new behaviour would pass just as happily on a table that had
 * quietly lost the old one.
 */
final class DataEntryTaskGeneralizationTest extends TestCase
{
    use RefreshDatabase;

    // ---- the existing activation queue, unchanged --------------------------

    public function test_an_activation_task_still_records_its_job_and_defaults_to_new_activation(): void
    {
        $account = $this->account('109');
        $job = $this->activationJob($account);

        $task = app(ActivationDataEntryQueue::class)->enqueue($job, $account);

        $this->assertSame(ActivationDataEntryTask::OPERATION_NEW_ACTIVATION, $task->operation);
        $this->assertSame($job->id, $task->activationJob?->id, 'the activation foreign key did not survive');
        $this->assertTrue($task->isPending());
    }

    public function test_the_activation_uniqueness_survived_the_rebuild(): void
    {
        /*
         * The guarantee that makes a repeated "تم التفعيل" harmless. If the
         * SQLite table rebuild dropped `ade_task_job_unique`, every other test
         * here would still pass and this one is the only thing that would
         * notice.
         */
        $account = $this->account('109');
        $job = $this->activationJob($account);
        app(ActivationDataEntryQueue::class)->enqueue($job, $account);

        $this->expectException(QueryException::class);
        DB::table('activation_data_entry_tasks')->insert([
            'activation_job_id' => $job->id,
            'starlink_account_id' => $account->id,
            'operation' => ActivationDataEntryTask::OPERATION_NEW_ACTIVATION,
            'status' => ActivationDataEntryTask::STATUS_PENDING,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function test_the_foreign_keys_and_indexes_are_still_declared(): void
    {
        // Read from the schema itself, so a rebuild that silently dropped one
        // is caught by name rather than by a behaviour that happens not to be
        // exercised.
        $indexes = collect(Schema::getIndexes('activation_data_entry_tasks'))
            ->pluck('name')->map(fn ($n) => strtolower((string) $n))->all();

        foreach (['ade_task_job_unique', 'ade_task_status_index', 'ade_task_account_index'] as $expected) {
            $this->assertContains($expected, $indexes, "index {$expected} did not survive the migration");
        }
        $this->assertContains('ade_task_submission_operation_unique', $indexes);
    }

    // ---- lifecycle tasks ---------------------------------------------------

    public function test_a_stop_completion_creates_exactly_one_task(): void
    {
        $account = $this->account('109');
        $submission = $this->submission('device_stop');

        $queue = app(ActivationDataEntryQueue::class);
        $first = $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);
        $again = $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);

        $this->assertSame($first->id, $again->id, 'a second completion created a second task');
        $this->assertSame(1, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
        $this->assertNull($first->activation_job_id, 'a stop task has no activation job');
        $this->assertSame(RequestLifecycleEffect::OPERATION_STOP, $first->operation);
        $this->assertSame($account->id, $first->account?->id);
    }

    public function test_the_operation_is_recorded_rather_than_inferred(): void
    {
        // Stop and temporary stop reach the same account status, so the stored
        // operation is the only thing that tells them apart afterwards.
        $stop = app(ActivationDataEntryQueue::class)->enqueueForSubmission(
            $this->submission('device_stop'), $this->account('109'), RequestLifecycleEffect::OPERATION_STOP,
        );
        $temp = app(ActivationDataEntryQueue::class)->enqueueForSubmission(
            $this->submission('device_temporary_stop'), $this->account('283'), RequestLifecycleEffect::OPERATION_TEMPORARY_STOP,
        );

        $this->assertNotSame($stop->operation, $temp->operation);
    }

    public function test_a_repeat_never_reopens_completed_work(): void
    {
        // The queue must not put finished work back in front of somebody, and
        // a second entry against it would overwrite the first.
        $account = $this->account('109');
        $submission = $this->submission('stopped_device_reactivation');
        $queue = app(ActivationDataEntryQueue::class);

        $task = $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_REACTIVATION);
        $task->forceFill(['status' => ActivationDataEntryTask::STATUS_COMPLETED, 'completed_at' => now()])->save();

        $again = $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_REACTIVATION);

        $this->assertSame($task->id, $again->id);
        $this->assertSame(ActivationDataEntryTask::STATUS_COMPLETED, $again->fresh()->status);
    }

    public function test_one_submission_may_carry_two_different_operations_over_its_life(): void
    {
        /*
         * The uniqueness is on the pair, not on the submission. A request that
         * is stopped and later reactivated is two pieces of Data Entry work,
         * and collapsing them onto the submission alone would silently drop
         * the second.
         */
        $account = $this->account('109');
        $submission = $this->submission('device_stop');
        $queue = app(ActivationDataEntryQueue::class);

        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_STOP);
        $queue->enqueueForSubmission($submission, $account, RequestLifecycleEffect::OPERATION_REACTIVATION);

        $this->assertSame(2, ActivationDataEntryTask::query()->where('submission_id', $submission->id)->count());
    }

    // ---- helpers -----------------------------------------------------------

    private function account(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill(['device_type' => DeviceType::Standard->value])->saveQuietly();

        return $account->fresh();
    }

    private function submission(string $command): IntakeSubmission
    {
        $submission = new IntakeSubmission;
        $submission->forceFill([
            'reference' => 'REQDE'.random_int(10000, 99999),
            'command' => $command,
            'identifier_type' => 'account',
            'identifier_value' => '109',
            'holder_name' => 'عميل',
            'sender_telegram_id' => '500',
            'status' => IntakeSubmission::STATUS_PENDING,
            'payload' => [],
        ])->save();

        return $submission->fresh();
    }

    private function activationJob(StarlinkAccount $account): IntakeActivationJob
    {
        $classification = Classification::create(['name' => 'شركة الشام']);
        $submission = $this->submission('new');
        $submission->forceFill(['classification_id' => $classification->id])->save();

        return IntakeActivationJob::create([
            'submission_id' => $submission->id,
            'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام',
            'device_type' => DeviceType::Standard,
            'package' => '100gb',
            'identifier_type' => 'serial',
            'identifier_value' => 'M1HT88000001',
            'customer_name' => 'عميل',
            'entity' => 'الجهة',
            'distribution_place' => 'المستودع',
            'status' => ActivationStatus::Pending,
        ]);
    }
}
