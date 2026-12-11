<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Enums\FailurePromptStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationFailurePrompt;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MySqlActivationPhaseThreeConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires disposable MySQL 8.0.46.');
        }
        config()->set('starlink_intake.activation_workflow.enabled', true);
    }

    public function test_duplicate_activate_and_failure_reason_races_have_one_winner(): void
    {
        $this->assertStringStartsWith('8.0.46', (string) DB::scalar('SELECT VERSION()'));
        $billing = $this->billing('880');

        [$activateJob, $activateToken] = $this->jobWithAction('MYSQLP301', 'M701', ActivationActionType::Activate);
        $activateResults = $this->runConcurrently([
            ['activate', $activateToken, '880'],
            ['activate', $activateToken, '880'],
        ]);
        $this->assertSame(['activated', 'already_processed'], $this->statuses($activateResults));
        $activateJob->refresh();
        $this->assertSame(ActivationStatus::Activated, $activateJob->status);
        $this->assertNull($activateJob->active_slot);
        $this->assertSame(1, IntakeActivationAction::where('activation_job_id', $activateJob->id)->whereNotNull('consumed_at')->count());
        $this->assertSame(AllocationStatus::Activated, $activateJob->account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $activateJob->submission->fresh()->status);

        [$failureJob, $failureToken] = $this->jobWithAction('MYSQLP302', 'M702', ActivationActionType::Fail);
        $activateOpposing = 'mysql_opposing_activate_token';
        IntakeActivationAction::create([
            'activation_job_id' => $failureJob->id, 'token_hash' => hash('sha256', $activateOpposing),
            'action' => ActivationActionType::Activate, 'expires_at' => now()->addHour(),
        ]);
        $prompt = IntakeActivationFailurePrompt::create([
            'activation_job_id' => $failureJob->id, 'billing_user_id' => $billing->id,
            'telegram_user_id' => '880', 'telegram_message_id' => 1,
            'status' => FailurePromptStatus::Ready, 'expires_at' => now()->addMinutes(10),
        ]);
        $failureJob->status = ActivationStatus::AwaitingFailureReason;
        $failureJob->save();
        IntakeActivationAction::where('activation_job_id', $failureJob->id)->where('action', 'fail')->update([
            'claimed_by_user_id' => $billing->id, 'claimed_at' => now(),
        ]);
        IntakeActivationAction::where('activation_job_id', $failureJob->id)->where('action', 'activate')->update(['invalidated_at' => now()]);

        $reasonResults = $this->runConcurrently([
            ['reason', 'سبب التزامن الأول', '880'],
            ['reason', 'سبب التزامن الثاني', '880'],
        ]);
        $statuses = $this->statuses($reasonResults);
        $this->assertContains('failed', $statuses);
        $this->assertCount(1, array_filter($statuses, fn (string $status): bool => $status === 'failed'));
        $failureJob->refresh();
        $this->assertSame(ActivationStatus::Failed, $failureJob->status);
        $this->assertNull($failureJob->active_slot);
        $this->assertSame(AllocationStatus::Available, $failureJob->account->fresh()->allocation_status);
        $this->assertSame('غير فعال', $failureJob->account->fresh()->service_status);
        $this->assertSame(FailurePromptStatus::Consumed, $prompt->fresh()->status);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $failureJob->submission->fresh()->status);
        $this->assertSame(0, IntakeActivationFailurePrompt::where('activation_job_id', $failureJob->id)->where('active_slot', 1)->count());

        $this->assertSame(0, DB::table('intake_activation_jobs')->whereNotNull('active_slot')
            ->whereIn('id', [$activateJob->id, $failureJob->id])->count());
    }

    public function test_concurrent_callbacks_cannot_win_during_partial_dispatch(): void
    {
        $this->assertStringStartsWith('8.0.46', (string) DB::scalar('SELECT VERSION()'));
        $this->billing('881');
        [$job, $token] = $this->jobWithAction('MYSQLP303', 'M703', ActivationActionType::Activate);
        IntakeActivationDelivery::where('activation_job_id', $job->id)
            ->where('destination', 'billing')
            ->update(['status' => ActivationDeliveryStatus::Uncertain->value, 'telegram_message_id' => null]);

        $results = $this->runConcurrently([
            ['activate', $token, '881'],
            ['activate', $token, '881'],
        ]);

        $this->assertSame(['dispatch_incomplete', 'dispatch_incomplete'], $this->statuses($results));
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $job->account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $job->submission->fresh()->status);
        $this->assertNull(IntakeActivationAction::where('activation_job_id', $job->id)->firstOrFail()->consumed_at);
        $this->assertSame(0, IntakeActivationFailurePrompt::where('activation_job_id', $job->id)->count());
    }

    /** @return array{IntakeActivationJob,string} */
    private function jobWithAction(string $reference, string $number, ActivationActionType $type): array
    {
        $party = IntakeParty::create(['name' => $reference]);
        $classification = Classification::create(['name' => $reference]);
        $entity = $classification->entities()->create([
            'name' => "Entity {$reference}",
        ]);
        $place = $entity->distributionPlaces()->create([
            'name' => "Place {$reference}",
        ]);
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation', 'identifier_type' => 'serial',
            'identifier_value' => 'M1HT12345678', 'holder_name' => 'Concurrent User',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'entity' => $entity->name, 'distribution_place' => $place->name, 'device_type' => 'mini',
            'sender_telegram_id' => '500', 'party_id' => $party->id, 'party_name_snapshot' => $party->name,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'intake_party_id' => $party->id,
            'classification_id' => $classification->id,
            'allocation_status' => 'reserved', 'allocation_order' => 1, 'service_status' => 'غير فعال',
            'entity' => 'Entity', 'distribution_place' => 'Place', 'package' => '100gb', 'reserved_at' => now(),
        ])->save();
        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1, 'starlink_account_id' => $account->id,
            'intake_party_id' => $party->id,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'classification_name_snapshot' => $classification->name,
            'device_type' => 'mini', 'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $submission->identifier_value, 'customer_name' => 'Concurrent User',
            'entity' => $entity->name, 'distribution_place' => $place->name, 'status' => ActivationStatus::Pending,
        ]);
        foreach ([['activation', '-1001', 101], ['billing', '-1002', 202]] as [$destination, $chatId, $messageId]) {
            IntakeActivationDelivery::create([
                'activation_job_id' => $job->id, 'destination' => $destination,
                'telegram_chat_id' => $chatId, 'telegram_topic_id' => 1,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }
        $token = strtolower($type->value).'_mysql_concurrency_token_'.$job->id;
        IntakeActivationAction::create([
            'activation_job_id' => $job->id, 'token_hash' => hash('sha256', $token),
            'action' => $type, 'expires_at' => now()->addHour(),
        ]);

        return [$job, $token];
    }

    private function billing(string $chatId): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'is_admin' => false, 'telegram_chat_id' => $chatId])->save();

        return $user;
    }

    /** @param list<array{string,string,string}> $calls @return list<array<string,mixed>> */
    private function runConcurrently(array $calls): array
    {
        $start = microtime(true) + 0.8;
        $processes = [];
        foreach ($calls as [$mode, $value, $actor]) {
            $file = tempnam(sys_get_temp_dir(), 'phase3-result-');
            $command = implode(' ', array_map('escapeshellarg', [PHP_BINARY, base_path('tests/Support/run-activation-phase3-action.php'), $mode, $value, $actor, $file, (string) $start]));
            $pipes = [];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes, $file];
        }

        $results = [];
        foreach ($processes as [$process, $pipes, $file]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "stdout={$stdout} stderr={$stderr}");
            $result = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue((bool) ($result['ok'] ?? false), json_encode($result));
            $results[] = $result;
            @unlink($file);
        }

        return $results;
    }

    /** @param list<array<string,mixed>> $results @return list<string> */
    private function statuses(array $results): array
    {
        $statuses = array_column($results, 'status');
        sort($statuses);

        return $statuses;
    }
}
