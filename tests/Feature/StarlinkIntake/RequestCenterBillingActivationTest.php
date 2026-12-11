<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Enums\ActivationActionType;
use App\Modules\StarlinkIntake\Enums\ActivationDeliveryStatus;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationAction;
use App\Modules\StarlinkIntake\Models\IntakeActivationDelivery;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Billing activating and failing work from the web.
 *
 * The point of these is that the web is not a second implementation. Telegram
 * identifies its actor by chat id and its work by a callback token; a browser
 * has neither. What both share is the transition — same job status, same
 * account release, same audit trail — so the tests below assert the *outcome*
 * matches, and that the two surfaces cannot both win.
 */
final class RequestCenterBillingActivationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        (new IntakeBotSetting)->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();
    }

    // ---- completion --------------------------------------------------------------

    public function test_completing_an_activation_moves_job_account_and_submission(): void
    {
        [$job, $account, $submission] = $this->reservedJob();
        $billing = $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertOk()->assertJsonPath('result', 'activated');

        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame($billing->id, (int) $job->fresh()->processed_by_user_id);
        $this->assertSame(AllocationStatus::Activated, $account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertNull($account->fresh()->reserved_at);

        $this->assertDatabaseHas('audit_events', [
            'module' => 'starlink-intake', 'action' => 'intake.activation.completed',
        ]);
    }

    public function test_a_second_completion_is_refused(): void
    {
        [$job] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();
        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(409)->assertJsonPath('code', 'already_handled');

        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'intake.activation.completed')->count(),
        );
    }

    public function test_a_telegram_completion_beats_a_later_web_completion(): void
    {
        [$job, $account] = $this->reservedJob();
        $telegramActor = $this->billing('900');
        $token = $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');

        app(ActivationWorkflowService::class)->activate($token, '900');

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(409)->assertJsonPath('code', 'already_handled');

        $this->assertSame($telegramActor->id, (int) $job->fresh()->processed_by_user_id);
        $this->assertSame(AllocationStatus::Activated, $account->fresh()->allocation_status);
    }

    public function test_a_web_completion_beats_a_later_telegram_completion(): void
    {
        [$job] = $this->reservedJob();
        $billing = $this->billing('900');
        $token = $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();

        // The web consumed and invalidated the job's actions, so the stale
        // button cannot overturn it.
        $result = app(ActivationWorkflowService::class)->activate($token, '900');

        $this->assertNotSame('activated', $result->status);
        $this->assertSame($billing->id, (int) $job->fresh()->processed_by_user_id);
        $this->assertSame(
            1,
            DB::table('audit_events')->where('action', 'intake.activation.completed')->count(),
        );
    }

    // ---- failure -------------------------------------------------------------------

    public function test_failing_an_activation_releases_the_account_and_stores_the_reason(): void
    {
        [$job, $account, $submission] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", [
            'reason' => 'الجهاز غير متاح',
        ])->assertOk()->assertJsonPath('result', 'failed');

        $fresh = $job->fresh();
        $this->assertSame(ActivationStatus::Failed, $fresh->status);
        $this->assertSame('الجهاز غير متاح', $fresh->failure_reason);

        // Released back to the queue, reservation cleared, allocation order
        // preserved — the same reset the Telegram path performs.
        $freshAccount = $account->fresh();
        $this->assertSame(AllocationStatus::Available, $freshAccount->allocation_status);
        $this->assertNull($freshAccount->reserved_at);
        $this->assertNull($freshAccount->entity);
        $this->assertSame(1, (int) $freshAccount->allocation_order);

        // Billing's negative decision is terminal for the request even though
        // the activation outcome itself remains failed on the job.
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);

        foreach (['intake.activation.failed', 'intake.activation.account_released'] as $action) {
            $this->assertDatabaseHas('audit_events', ['action' => $action]);
        }
    }

    public function test_a_reason_is_required(): void
    {
        [$job, $account] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", [])->assertStatus(422);
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => '   '])
            ->assertStatus(422);

        // Nothing moved.
        $this->assertSame(ActivationStatus::Pending, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    public function test_a_second_failure_cannot_apply_again(): void
    {
        [$job] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'سبب أول'])->assertOk();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'سبب ثانٍ'])
            ->assertStatus(409);

        $this->assertSame('سبب أول', $job->fresh()->failure_reason);
    }

    public function test_completion_and_failure_racing_produce_one_result(): void
    {
        [$job, $account] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'تراجع'])
            ->assertStatus(409);

        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Activated, $account->fresh()->allocation_status);
    }

    public function test_a_web_failure_reaches_the_same_state_as_a_telegram_failure(): void
    {
        // Two identical jobs, failed by the two surfaces, compared field by
        // field. If the transitions ever diverge this is what notices.
        [$webJob, $webAccount] = $this->reservedJob('710', 'REQW001', 'ut-web', 2);
        [$tgJob, $tgAccount] = $this->reservedJob('720', 'REQT001', 'ut-tg', 3);

        $this->billing('900');
        $this->postJson("/api/platform/requests/activations/{$webJob->id}/fail", ['reason' => 'سبب موحّد'])
            ->assertOk();

        $workflow = app(ActivationWorkflowService::class);
        $token = $this->tokenFor($tgJob, ActivationActionType::Fail, 'failure_token_12345678901');
        $started = $workflow->startFailure($token, '900');
        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);
        $workflow->submitFailureReason('900', 'سبب موحّد');

        $this->assertSame($tgJob->fresh()->status, $webJob->fresh()->status);
        $this->assertSame($tgJob->fresh()->failure_reason, $webJob->fresh()->failure_reason);
        $this->assertSame($tgAccount->fresh()->allocation_status, $webAccount->fresh()->allocation_status);
        $this->assertSame(
            $tgAccount->fresh()->inventory_service_status,
            $webAccount->fresh()->inventory_service_status,
        );
        $this->assertNull($webAccount->fresh()->reserved_at);
        $this->assertNull($tgAccount->fresh()->reserved_at);
    }

    public function test_a_telegram_failure_in_flight_blocks_the_web(): void
    {
        [$job] = $this->reservedJob();
        $this->billing('900');
        $workflow = app(ActivationWorkflowService::class);
        $token = $this->tokenFor($job, ActivationActionType::Fail, 'failure_token_12345678901');
        $started = $workflow->startFailure($token, '900');
        $workflow->confirmFailurePrompt($started->prompt->id, true, 303);

        // Somebody is mid-decision in Telegram. Two people deciding opposite
        // outcomes at once is what the prompt slot exists to prevent.
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'من الويب'])
            ->assertStatus(409)->assertJsonPath('code', 'conflict');
        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(409)->assertJsonPath('code', 'conflict');
    }

    // ---- authorization ----------------------------------------------------------------

    public function test_a_user_without_the_processing_permission_is_refused(): void
    {
        [$job, $account] = $this->reservedJob();
        $this->login(User::ROLE_EMPLOYEE);

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');

        $this->assertSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    public function test_a_disabled_billing_user_cannot_process(): void
    {
        [$job, $account] = $this->reservedJob();
        $billing = $this->billing();
        $billing->forceFill(['disabled_at' => now()])->save();
        app('auth')->forgetGuards();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertStatus(401);
        $this->assertSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    public function test_activation_actions_need_fresh_two_factor(): void
    {
        [$job, $account] = $this->reservedJob();
        $this->billing();
        $this->withSession(['2fa_verified_at' => time() - 3600]);

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertStatus(403);
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'سبب'])
            ->assertStatus(403);

        $this->assertSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    public function test_a_forged_job_id_is_non_enumerating(): void
    {
        $this->billing();

        $this->postJson('/api/platform/requests/activations/999999/complete')
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
    }

    // ---- projection ---------------------------------------------------------------------

    public function test_the_billing_projection_carries_no_account_or_hierarchy_ids(): void
    {
        $this->reservedJob();
        $this->billing();

        $row = $this->getJson('/api/platform/requests')->assertOk()->json('items.0');

        foreach ([
            'starlink_account_id', 'account_id', 'classification_id', 'entity_id',
            'distribution_place_id', 'submission_id', 'intake_party_id',
        ] as $absent) {
            $this->assertArrayNotHasKey($absent, $row);
        }
        // Snapshot labels only — what the Telegram message already shows.
        $this->assertArrayHasKey('classification_name', $row);
        $this->assertArrayHasKey('entity_name', $row);
        $this->assertTrue($row['capabilities']['can_complete_activation']);
    }

    public function test_billing_still_cannot_reach_accounts_or_hierarchy(): void
    {
        $this->billing();

        foreach ([
            '/api/accounts/starlink-accounts',
            '/api/accounts/starlink-accounts-export',
            '/api/accounts/master-data/admin/entities',
            '/api/accounts/master-data/admin/classifications',
            '/api/platform/admin/users',
            '/api/platform/intake/senders',
        ] as $denied) {
            $this->assertContains(
                $this->getJson($denied)->status(),
                [401, 403],
                $denied.' must stay denied to billing',
            );
        }
    }

    // ---- fixtures ---------------------------------------------------------------------------

    /** @return array{IntakeActivationJob,StarlinkAccount,IntakeSubmission} */
    private function reservedJob(string $number = '700', string $reference = 'REQ90001', string $identifier = 'ut-9001', int $order = 1): array
    {
        $classification = Classification::firstOrCreate(['name' => 'شركة الشام']);
        $entity = Entity::query()->where('classification_id', $classification->id)->first();
        if ($entity === null) {
            $entity = new Entity;
            $entity->forceFill(['classification_id' => $classification->id, 'name' => 'المدير محمد'])->save();
            $place = new DistributionPlace;
            $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        }

        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => $identifier,
            'holder_name' => 'عميل', 'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور', 'device_type' => DeviceType::Standard->value,
            'sender_telegram_id' => '500', 'classification_id' => $classification->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'allocation_status' => AllocationStatus::Reserved,
            // Unique per classification + device type, so each fixture needs
            // its own slot.
            'allocation_order' => $order,
            'inventory_service_status' => 'غير فعال',
            'entity' => 'المدير محمد',
            'distribution_place' => 'مدرسة الزهور',
            'package' => '100gb',
            'reserved_at' => now(),
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
        ])->save();

        $job = IntakeActivationJob::create([
            'submission_id' => $submission->id, 'attempt_number' => 1,
            'starlink_account_id' => $account->id, 'classification_id' => $classification->id,
            'classification_name_snapshot' => 'شركة الشام', 'device_type' => DeviceType::Standard,
            'package' => '100gb', 'identifier_type' => 'serial',
            'identifier_value' => $identifier, 'customer_name' => 'عميل',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور',
            'status' => ActivationStatus::Pending,
        ]);

        // The dispatch readiness check requires both destinations delivered.
        foreach ([['activation', 101, '-1001', 10], ['billing', 202, '-1002', 20]] as [$destination, $messageId, $chat, $topic]) {
            IntakeActivationDelivery::firstOrCreate([
                'activation_job_id' => $job->id, 'destination' => $destination,
            ], [
                'telegram_chat_id' => $chat, 'telegram_topic_id' => $topic,
                'telegram_message_id' => $messageId, 'status' => ActivationDeliveryStatus::Sent,
            ]);
        }

        return [$job, $account, $submission];
    }

    private function tokenFor(IntakeActivationJob $job, ActivationActionType $type, string $token): string
    {
        IntakeActivationAction::firstOrCreate([
            'activation_job_id' => $job->id, 'action' => $type,
        ], [
            'token_hash' => hash('sha256', $token),
            'expires_at' => now()->addHour(),
        ]);

        return $token;
    }

    private function billing(?string $chatId = null): User
    {
        return $this->login(User::ROLE_BILLING, $chatId);
    }

    private function login(string $role, ?string $chatId = null): User
    {
        $user = User::factory()->create(['email' => $role.'@billing.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chatId])->save();

        $service = app(TwoFactorService::class);
        $payload = $service->beginSetup($user);
        $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));

        $user = $user->fresh();
        $this->actingAs($user);
        $this->withSession(['2fa_verified_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);

        return $user;
    }

    private function totpCodeFor(string $secret): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $b32 = strtoupper((string) preg_replace('/[^A-Z2-7]/i', '', $secret));
        $out = '';
        $buf = 0;
        $bits = 0;
        for ($i = 0, $n = strlen($b32); $i < $n; $i++) {
            $buf = ($buf << 5) | strpos($alphabet, $b32[$i]);
            $bits += 5;
            if ($bits >= 8) {
                $bits -= 8;
                $out .= chr(($buf >> $bits) & 0xFF);
            }
        }
        $h = hash_hmac('sha1', pack('N*', 0).pack('N*', (int) floor(time() / 30)), $out, true);
        $offset = ord($h[strlen($h) - 1]) & 0x0F;
        $value = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
