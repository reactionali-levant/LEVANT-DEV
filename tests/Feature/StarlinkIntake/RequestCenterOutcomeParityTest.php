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
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationCompletionNotifier;
use App\Modules\StarlinkIntake\Services\ActivationTelegramHandler;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The two outcomes a person actually experiences: their sender hears about the
 * decision, and either Billing outcome terminally resolves operator work.
 *
 * These are asserted end to end rather than by inspecting intermediate state,
 * because both are the kind of behaviour that survives a refactor in code and
 * quietly stops working in practice.
 */
final class RequestCenterOutcomeParityTest extends TestCase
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

        // Telegram is faked throughout: what is being proven is which
        // notifications are attempted, not that Telegram accepted them.
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 555]], 200)]);
    }

    // ---- 1. sender notification parity -------------------------------------------

    public function test_a_web_completion_notifies_the_sender_exactly_as_telegram_does(): void
    {
        [$webJob] = $this->reservedJob('700', 'REQWEB1', 'ut-web-1', 1);
        [$tgJob] = $this->reservedJob('710', 'REQTG1', 'ut-tg-1', 2);

        $this->billing('900');
        $this->postJson("/api/platform/requests/activations/{$webJob->id}/complete")->assertOk();

        $token = $this->tokenFor($tgJob, ActivationActionType::Activate, 'activate_token_1234567890');
        app(ActivationTelegramHandler::class);
        app(ActivationWorkflowService::class)->activate($token, '900');
        app(ActivationCompletionNotifier::class)->success($tgJob->fresh());

        // One notification each, of the same kind, through the same notifier.
        foreach ([$webJob, $tgJob] as $job) {
            $this->assertSame(1, $this->deliveries($job->id, 'sender_success'), 'one success notification');
            $this->assertSame(0, $this->deliveries($job->id, 'sender_failure'), 'and no failure one');
        }
    }

    public function test_a_web_failure_notifies_the_sender_with_the_reason(): void
    {
        [$job] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", [
            'reason' => 'الجهاز غير متاح',
        ])->assertOk();

        $this->assertSame(1, $this->deliveries($job->id, 'sender_failure'), 'sender told');
        $this->assertSame(0, $this->deliveries($job->id, 'sender_success'), 'and not told it worked');

        // The notifier refuses to send a failure with no reason, so the reason
        // reaching the job is what makes the notification possible at all.
        $this->assertSame('الجهاز غير متاح', $job->fresh()->failure_reason);
    }

    public function test_notification_happens_only_after_the_transition_is_committed(): void
    {
        [$job, $account] = $this->reservedJob();
        $this->billing();

        // Every outbound call fails. The notifier runs after the commit, so the
        // business transition must survive intact — a sender who did not hear
        // about an activation still had their account activated.
        Http::fake(['*' => Http::response('gateway down', 502)]);

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertOk()->assertJsonPath('result', 'activated');

        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Activated, $account->fresh()->allocation_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.activation.completed']);

        // The attempt is recorded as failed rather than lost, so recovery can
        // retry it later.
        $this->assertSame(1, $this->deliveries($job->id, 'sender_success'));
    }

    public function test_a_notifier_exception_does_not_corrupt_the_committed_transition(): void
    {
        [$job, $account, $submission] = $this->reservedJob();
        $this->billing();

        Http::fake(function (): void {
            throw new \RuntimeException('connection reset');
        });

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'سبب'])
            ->assertOk()->assertJsonPath('result', 'failed');

        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame(AllocationStatus::Available, $account->fresh()->allocation_status);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
    }

    public function test_a_replayed_action_does_not_notify_the_sender_twice(): void
    {
        [$job] = $this->reservedJob();
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();
        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(409)->assertJsonPath('code', 'already_handled');

        // Two guards agree here: the controller only notifies when the call
        // newly processed the job, and the delivery row is claimed once per
        // (job, event) regardless.
        $this->assertSame(1, $this->deliveries($job->id, 'sender_success'));
    }

    public function test_a_telegram_decision_followed_by_a_web_attempt_notifies_once(): void
    {
        [$job] = $this->reservedJob();
        $this->billing('900');
        $token = $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');

        $result = app(ActivationWorkflowService::class)->activate($token, '900');
        app(ActivationCompletionNotifier::class)->success($result->job);

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertStatus(409);

        $this->assertSame(1, $this->deliveries($job->id, 'sender_success'));
    }

    public function test_the_sender_notification_carries_no_token_or_financial_field(): void
    {
        // The client refuses to send without a token, so one is configured for
        // this test only — the point is what the outgoing message contains.
        config()->set('starlink_intake.bot_token', 'test-intake-token');
        $this->app->forgetInstance(IntakeTelegramClient::class);

        [$job, $account] = $this->reservedJob();
        $account->forceFill(['billing_account' => 'BILL-SECRET', 'financial_status' => 'متأخر'])->save();
        $this->tokenFor($job, ActivationActionType::Activate, 'activate_token_1234567890');
        $this->billing();

        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();

        $body = collect(Http::recorded())
            ->map(fn (array $pair): string => (string) $pair[0]->body())
            ->implode("\n");

        $this->assertNotSame('', $body, 'the sender was messaged at all');
        foreach (['activate_token_1234567890', 'BILL-SECRET', 'متأخر'] as $secret) {
            $this->assertStringNotContainsString($secret, $body, 'must not reach the sender');
        }
        // What the sender does get is their own request reference.
        $this->assertStringContainsString('REQ90001', $body);
    }

    // ---- 2. failure resolves the request without returning it to Operator ------------

    public function test_a_failed_activation_is_terminal_and_absent_from_the_operator_queue(): void
    {
        [$job, $account, $submission, $operator] = $this->reservedJobOwnedByOperator();
        $originalOwner = $submission->owner_operator_id;

        $this->billing();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'الجهاز معطوب'])
            ->assertOk();

        $fresh = $submission->fresh();

        // The approved outcome, field by field.
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
        $this->assertSame('الجهاز معطوب', $job->fresh()->failure_reason);
        $this->assertSame(AllocationStatus::Available, $account->fresh()->allocation_status);
        $this->assertNull($account->fresh()->reserved_at);
        $this->assertSame(1, (int) $account->fresh()->allocation_order, 'allocation order preserved');
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $fresh->status);

        // Ownership is untouched — no new assignment was invented.
        $this->assertSame($originalOwner, $fresh->owner_operator_id);
        $this->assertSame($operator->id, (int) $fresh->owner_operator_id);

        // The canonical `/mine` predicate is pending + owned. A terminal
        // Billing decision must therefore be absent.
        $mine = IntakeSubmission::query()
            ->where('status', IntakeSubmission::STATUS_PENDING)
            ->where('owner_operator_id', $operator->id)
            ->pluck('id')->all();
        $this->assertNotContains($submission->id, $mine, 'Billing failure returned to the operator queue');
    }

    /**
     * Was: the former owner kept the failed activation in their queue as
     * history, with nothing to press. Since 2026-10-16 a New Activation is not
     * Operator work, so it is not in the queue of the Operator it was filed
     * with either, and a write to it answers as one to somebody else's request.
     */
    public function test_the_failed_request_is_not_in_its_former_operators_queue_and_cannot_be_acted_on(): void
    {
        [$job, , $submission, $operator] = $this->reservedJobOwnedByOperator();

        $this->billing();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'الجهاز معطوب'])
            ->assertOk();

        $this->loginAs($operator->user_id);
        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertSame('assigned', $body->json('mode'));
        $this->assertNotContains($submission->id, array_column($body->json('items'), 'id'));

        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'not_done'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['note' => 'stale operator note'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->fresh()->status);
        $this->assertNull($submission->fresh()->note);
        $this->assertSame(ActivationStatus::Failed, $job->fresh()->status);
    }

    public function test_a_successful_activation_cannot_be_mutated_by_its_former_operator(): void
    {
        [$job, , $submission, $operator] = $this->reservedJobOwnedByOperator();

        $this->billing();
        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")->assertOk();

        $this->loginAs($operator->user_id);
        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['note' => 'stale operator note'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');

        $this->assertSame(IntakeSubmission::STATUS_DONE, $submission->fresh()->status);
        $this->assertNull($submission->fresh()->note);
        $this->assertSame(ActivationStatus::Activated, $job->fresh()->status);
    }

    public function test_another_operator_still_cannot_see_or_process_it(): void
    {
        [$job, , $submission] = $this->reservedJobOwnedByOperator();

        $this->billing();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'الجهاز معطوب'])
            ->assertOk();

        $stranger = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'email' => 'stranger@parity.test']);
        IntakeOperator::create(['user_id' => $stranger->id, 'telegram_id' => '7800099', 'is_active' => true]);

        $this->loginAs($stranger->id);
        $body = $this->getJson('/api/platform/requests')->assertOk();

        $this->assertNotContains($submission->id, array_column($body->json('items'), 'id'));
        $this->postJson("/api/platform/requests/{$submission->id}/assigned", ['status' => 'done'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
    }

    public function test_a_repeated_failure_or_a_completion_cannot_reapply_the_transition(): void
    {
        [$job, $account, $submission, $operator] = $this->reservedJobOwnedByOperator();

        $this->billing();
        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'الأول'])->assertOk();

        $this->postJson("/api/platform/requests/activations/{$job->id}/fail", ['reason' => 'الثاني'])
            ->assertStatus(409);
        $this->postJson("/api/platform/requests/activations/{$job->id}/complete")
            ->assertStatus(409);

        $this->assertSame('الأول', $job->fresh()->failure_reason);
        $this->assertSame(AllocationStatus::Available, $account->fresh()->allocation_status);
        $this->assertSame($operator->id, (int) $submission->fresh()->owner_operator_id);
        $this->assertSame(1, $this->deliveries($job->id, 'sender_failure'), 'notified once');
    }

    // ---- fixtures ------------------------------------------------------------------------

    private function deliveries(int $jobId, string $event): int
    {
        return DB::table('intake_activation_completion_deliveries')
            ->where('activation_job_id', $jobId)->where('event', $event)->count();
    }

    /** @return array{IntakeActivationJob,StarlinkAccount,IntakeSubmission,IntakeOperator} */
    private function reservedJobOwnedByOperator(): array
    {
        $owner = User::factory()->create(['role' => User::ROLE_EMPLOYEE, 'email' => 'owner@parity.test']);
        $operator = IntakeOperator::create([
            'user_id' => $owner->id, 'telegram_id' => '7800001', 'is_active' => true,
        ]);

        [$job, $account, $submission] = $this->reservedJob();
        $submission->forceFill(['owner_operator_id' => $operator->id])->save();

        return [$job, $account, $submission->fresh(), $operator];
    }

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
            // A real numeric chat id, so the notifier actually attempts a send.
            'sender_telegram_id' => '5550001', 'classification_id' => $classification->id,
            'priority' => 'normal', 'status' => 'pending', 'approval_status' => 'approved', 'package' => '100gb',
        ]);

        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'allocation_status' => AllocationStatus::Reserved,
            'allocation_order' => $order,
            'inventory_service_status' => 'غير فعال',
            'entity' => 'المدير محمد', 'distribution_place' => 'مدرسة الزهور', 'package' => '100gb',
            'reserved_at' => now(), 'classification_id' => $classification->id, 'entity_id' => $entity->id,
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
        $user = User::factory()->create(['email' => 'billing@parity.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => $chatId])->save();

        return $this->authenticate($user);
    }

    private function loginAs(int $userId): User
    {
        return $this->authenticate(User::query()->findOrFail($userId));
    }

    private function authenticate(User $user): User
    {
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
