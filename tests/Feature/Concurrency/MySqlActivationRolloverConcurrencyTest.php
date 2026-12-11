<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Data\ActivationRolloverResult;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * «خذ التالي» pressed at the same instant, on MySQL.
 *
 * SQLite takes turns on one connection, so it cannot show that two presses —
 * the same one twice, or two requests reaching for the last account — are
 * decided by the locks and the unique active-slot indexes rather than by luck.
 * These run as separate OS processes released together.
 */
final class MySqlActivationRolloverConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    /** @var list<string> */
    private const PRESERVED_TABLES = ['migrations', 'platform_permissions', 'platform_role_permissions'];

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

        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
        $this->classification = Classification::create(['name' => 'شركة الشام']);
    }

    public function test_the_suite_is_actually_running_against_mysql(): void
    {
        $this->assertSame('mysql', DB::getDriverName());
    }

    public function test_the_same_press_twice_rolls_over_once(): void
    {
        $billing = $this->billing('880');
        [$job, $old, $prompt] = $this->awaitingJob('REQMC1', '770', '4PBA05918910', $billing);
        $spare = $this->readyStock('771');
        $this->readyStock('772');

        $results = $this->runConcurrently([['880', $prompt->id], ['880', $prompt->id]]);

        $committed = array_values(array_filter($results, fn (array $r): bool => $r['status'] === ActivationRolloverResult::REPLACED));
        $this->assertCount(1, $committed, json_encode($results));
        $this->assertSame(2, IntakeActivationJob::where('submission_id', $job->submission_id)->count());
        $this->assertSame(1, IntakeActivationJob::where('submission_id', $job->submission_id)->where('active_slot', 1)->count());
        $this->assertSame($spare->id, IntakeActivationJob::where('submission_id', $job->submission_id)->where('attempt_number', 2)->value('starlink_account_id'));
        $this->assertSame(ServiceStatus::Blocked->value, $old->fresh()->service_status);
        $this->assertSame(1, substr_count((string) $old->fresh()->notes, 'الايميل مستخدم'), 'the note is appended once');
        $this->assertSame(ServiceStatus::ReadyForActivation->value, StarlinkAccount::where('account_number', '772')->value('service_status'));
    }

    public function test_two_requests_racing_for_the_last_account_cannot_both_take_it(): void
    {
        [$first, $firstOld, $firstPrompt] = $this->awaitingJob('REQMC2', '780', '4PBA05918911', $this->billing('881'));
        [$second, $secondOld, $secondPrompt] = $this->awaitingJob('REQMC3', '781', '4PBA05918912', $this->billing('882'));
        $last = $this->readyStock('782');

        $results = $this->runConcurrently([['881', $firstPrompt->id], ['882', $secondPrompt->id]]);

        $statuses = array_column($results, 'status');
        sort($statuses);
        $this->assertSame([ActivationRolloverResult::REPLACED, ActivationRolloverResult::WAITING_FOR_ACCOUNT], $statuses, json_encode($results));
        $this->assertSame(1, IntakeActivationJob::where('starlink_account_id', $last->id)->where('active_slot', 1)->count());
        foreach ([$first, $second] as $job) {
            $this->assertSame(1, IntakeActivationJob::where('submission_id', $job->submission_id)->where('active_slot', 1)->count());
            $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        }
        $this->assertSame(ServiceStatus::Blocked->value, $firstOld->fresh()->service_status);
        $this->assertSame(ServiceStatus::Blocked->value, $secondOld->fresh()->service_status);
        $this->assertSame(1, IntakeActivationJob::where('status', ActivationStatus::WaitingForAccount->value)->count());
    }

    // ---- helpers -------------------------------------------------------------

    /**
     * @param  list<array{0:string,1:int}>  $presses
     * @return list<array<string,mixed>>
     */
    private function runConcurrently(array $presses): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];
        foreach ($presses as [$actor, $promptId]) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'rollover-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, base_path('tests/Support/run-activation-rollover.php'),
                $actor, (string) $promptId, $resultFile, (string) $startAt,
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
            $result = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue((bool) ($result['ok'] ?? false), $raw);
            $results[] = $result;
        }

        return $results;
    }

    private function billing(string $chatId): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'is_admin' => false, 'telegram_chat_id' => $chatId])->save();

        return $user;
    }

    private function readyStock(string $number): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::ReadyForActivation->value,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** @return array{IntakeActivationJob,StarlinkAccount,IntakeActivationFailurePrompt} */
    private function awaitingJob(string $reference, string $number, string $serial, User $billing): array
    {
        $entity = $this->classification->entities()->create(['name' => 'فرع '.$reference]);
        $place = $entity->distributionPlaces()->create(['name' => 'مكان '.$reference]);
        $account = $this->readyStock($number);
        $account->forceFill(['notes' => 'ملاحظة'])->saveQuietly();

        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => $serial, 'holder_name' => 'Concurrent User',
            'classification_id' => $this->classification->id, 'entity_id' => $entity->id, 'distribution_place_id' => $place->id,
            'entity' => $entity->name, 'distribution_place' => $place->name, 'device_type' => 'standard',
            'sender_telegram_id' => '500', 'priority' => 'normal', 'status' => 'pending',
            'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'classification_id' => $this->classification->id, 'entity_id' => $entity->id, 'distribution_place_id' => $place->id,
            'classification_name_snapshot' => $this->classification->name, 'device_type' => 'standard',
            'package' => '100gb', 'identifier_type' => 'serial', 'identifier_value' => $serial,
            'customer_name' => 'Concurrent User', 'entity' => $entity->name, 'distribution_place' => $place->name,
            'status' => ActivationStatus::AwaitingFailureReason,
        ]);
        foreach ([['activation', '-1001', 101], ['billing', '-1002', 202]] as [$destination, $chatId, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => $chatId, 'telegram_topic_id' => $destination === 'activation' ? 10 : 20,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        $prompt = IntakeActivationFailurePrompt::create([
            'activation_job_id' => $job->id, 'billing_user_id' => $billing->id,
            'telegram_user_id' => (string) $billing->telegram_chat_id, 'telegram_message_id' => 1,
            'status' => FailurePromptStatus::Ready, 'expires_at' => now()->addMinutes(10),
        ]);

        return [$job, $account->fresh(), $prompt];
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
