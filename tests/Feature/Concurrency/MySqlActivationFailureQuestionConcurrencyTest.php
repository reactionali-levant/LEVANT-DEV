<?php

declare(strict_types=1);

namespace Tests\Feature\Concurrency;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Enums\ServiceStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * TG-02 on MySQL: one supplier presses «❌» on two devices at the same instant.
 *
 * The rule is one open failure question per supplier, and what makes it hold
 * under a race is the supplier's user row, locked before the check. SQLite
 * takes turns on one connection and cannot show that; these are separate OS
 * processes released together. Each round must end with exactly one question
 * opened and the other press told to wait.
 */
final class MySqlActivationFailureQuestionConcurrencyTest extends TestCase
{
    private const PROCESS_START_DELAY = 1.5;

    private const ROUNDS = 3;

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

    public function test_two_devices_failed_at_once_open_one_question(): void
    {
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $chat = (string) (880 + $round);
            $billing = $this->billing($chat);
            $tokenA = $this->pendingJobWithFailToken("REQFQ{$round}A", "77{$round}", "4PBA0591{$round}001");
            $tokenB = $this->pendingJobWithFailToken("REQFQ{$round}B", "78{$round}", "4PBA0591{$round}002");

            $results = $this->runConcurrently([[$tokenA, $chat], [$tokenB, $chat]]);

            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame(['failure_prompt_open', 'prompt_sending'], $statuses, "round {$round}: ".json_encode($results));
            $this->assertSame(1, IntakeActivationFailurePrompt::query()
                ->where('billing_user_id', $billing->id)->where('active_slot', 1)->count(), "round {$round}: two questions open");
        }
    }

    /** @param list<array{string,string}> $presses  [fail token, supplier chat] @return list<array<string,mixed>> */
    private function runConcurrently(array $presses): array
    {
        $startAt = microtime(true) + self::PROCESS_START_DELAY;
        $processes = [];
        foreach ($presses as [$token, $actor]) {
            $resultFile = (string) tempnam(sys_get_temp_dir(), 'failure-question-cc-');
            $command = implode(' ', array_map('escapeshellarg', [
                PHP_BINARY, base_path('tests/Support/run-activation-phase3-action.php'),
                'fail_click', $token, $actor, $resultFile, (string) $startAt,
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

    /** A dispatched attempt waiting on the supplier, with its «❌» token. */
    private function pendingJobWithFailToken(string $reference, string $number, string $serial): string
    {
        $entity = $this->classification->entities()->create(['name' => 'فرع '.$reference]);
        $place = $entity->distributionPlaces()->create(['name' => 'مكان '.$reference]);
        $account = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $account->forceFill([
            'device_type' => DeviceType::Standard->value,
            'service_status' => ServiceStatus::ReadyForActivation->value,
        ])->saveQuietly();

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
            'status' => ActivationStatus::Pending,
        ]);
        foreach ([['activation', '-1001', 101], ['billing', '-1002', 202]] as [$destination, $chatId, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => $chatId, 'telegram_topic_id' => $destination === 'activation' ? 10 : 20,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        $token = 'fail_'.strtolower($reference).'_token_1234567890';
        (new IntakeActivationAction)->forceFill([
            'activation_job_id' => $job->id, 'action' => ActivationActionType::Fail,
            'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour(),
        ])->save();

        return $token;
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
