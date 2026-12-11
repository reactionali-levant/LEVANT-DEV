<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\AllocationStatus;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\StarlinkIntake\Data\ActivationSnapshot;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Exceptions\ActiveActivationWorkflow;
use App\Modules\StarlinkIntake\Exceptions\IncompleteActivationData;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\SubmissionStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class ActivationPhaseTwoTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_enabled_wizard_persists_canonical_activation_fields_and_creates_waiting_job(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        // The classification comes first: a sender and a supervisor belong to a
        // classification, so it has to exist before they are created.
        [$classification, $entity, $place] = $this->hierarchy('شركة الاختبار', 'مستودع دمشق');
        $party = IntakeParty::create(['name' => 'تصنيف المدارس']);
        $party->forceFill(['classification_id' => $classification->id])->save();
        IntakePartySupervisor::create([
            'intake_party_id' => $party->id, 'classification_id' => $classification->id,
            'name' => 'المشرف', 'telegram_id' => '701', 'is_active' => true,
        ]);
        /*
         * The sender needs a platform user now.
         *
         * The hierarchy walk is gone — it printed branch names into Telegram —
         * and the place code that replaced it is resolved against the sender's
         * own grants, which hang off a platform user. An unlinked sender is
         * refused, and `intake:verify-platform-identities` is what stops one
         * existing in production.
         */
        $senderUser = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => '700',
        ]);
        (new UserScopeGrant)->forceFill([
            'user_id' => $senderUser->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();

        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => '700', 'label' => 'مرسل',
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'user_id' => $senderUser->id,
            'is_active' => true,
        ])->save();
        $this->fakeIntakeTelegram();
        $bot = app(IntakeBotService::class);

        // V2: an approval binds ready stock immediately or refuses, so the
        // fixture provides one — the wizard's own assertions are unchanged.
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M900', 'type' => 'legacy']);
        $stock->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->saveQuietly();

        // One code where two menu choices used to be. The code resolves to the
        // (entity, place) pair server-side; no name is printed either way.
        $code = (string) $place->fresh()->public_code;
        foreach (['/جديد', 'M1HT12345678', $code, 'Ahmad Ali', 'ميني'] as $text) {
            $bot->handle($this->message('700', $text));
        }
        $bot->handle($this->callbackUpdate('700', 'rq:priority:normal'));
        $bot->handle($this->callbackUpdate('700', 'nt:skip'));
        $bot->handle($this->callbackUpdate('700', 'rv:send'));
        $submission = IntakeSubmission::firstOrFail();
        $bot->handle($this->callbackUpdate('701', "apkg:select:{$submission->id}:100gb"));

        $submission->refresh();
        $this->assertSame('شركة الاختبار', $submission->entity);
        $this->assertSame('مستودع دمشق', $submission->distribution_place);
        // Structured hierarchy is the current source of truth; the text above
        // remains as the historical snapshot.
        $this->assertSame($classification->id, $submission->classification_id);
        $this->assertSame($entity->id, $submission->entity_id);
        $this->assertSame($place->id, $submission->distribution_place_id);
        // The snapshot names the classification the request was filed under.
        // Before the consolidation this was the intake party's name; there is
        // only one name now.
        $this->assertSame($classification->name, $submission->party_name_snapshot);
        $this->assertSame('100gb', $submission->package);
        // V2: born bound and Pending — the waiting state no longer exists for
        // new approvals.
        $this->assertSame(ActivationStatus::Pending, IntakeActivationJob::firstOrFail()->status);
    }

    public function test_enabled_approval_atomically_persists_snapshot_and_binds_ready_account(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        [$classification, $supervisor, $submission] = $this->approvalFixture();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->save();

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Unlimited);

        $this->assertSame('approved', $result->status);
        $job = IntakeActivationJob::firstOrFail();
        $this->assertSame(ActivationStatus::Pending, $job->status);
        $this->assertSame($account->id, $job->starlink_account_id);
        $this->assertSame('تصنيف المدارس', $job->classification_name_snapshot);
        $this->assertSame('شركة الاختبار', $job->entity);
        $this->assertSame('مستودع دمشق', $job->distribution_place);
        $this->assertSame('unlimited', $submission->fresh()->package?->value ?? $submission->fresh()->package);
        /*
         * Restated for V2: the binding writes NOTHING to the account row. The
         * active job is the hold — no reserved allocation state, no snapshot
         * columns, no serial — and everything final arrives only when Billing
         * confirms success. The old assertions here pinned the V1 reservation
         * writes.
         */
        $this->assertNotSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
        $this->assertNull($account->fresh()->entity);
        $this->assertNull($account->fresh()->reserved_at);
        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);

        $duplicate = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::Unlimited);
        $this->assertSame('already_handled', $duplicate->status);
        $this->assertSame(1, IntakeActivationJob::count());
    }

    /**
     * Restated twice over for V2, deliberately reversing two old boundaries:
     *
     *  - the ready pool is GLOBAL — the owner removed the classification
     *    partition, so stock filed under another classification is exactly
     *    what a request may consume;
     *  - no stock means an immediate refusal, never a waiting job. The old
     *    test pinned "one active waiting job"; the waiting state no longer
     *    exists for new approvals.
     */
    public function test_ready_stock_is_global_and_no_stock_refuses_without_a_waiting_job(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        [, $supervisor, $submission] = $this->approvalFixture();
        $other = Classification::create(['name' => 'تصنيف آخر']);
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'classification_id' => $other->id,
            'service_status' => 'جاهز للتفعيل',
        ])->save();

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('approved', $result->status);
        $this->assertSame($account->id, $result->activationJob?->starlink_account_id);

        // And with the pool genuinely empty: a clean refusal, zero jobs.
        [, $supervisor2, $second] = [null, $supervisor, $this->submissionFor(
            Classification::query()->where('name', 'تصنيف المدارس')->firstOrFail(),
            'REQP2099',
        )];
        $second->forceFill(['identifier_value' => '4PBA00000099'])->save();

        $refused = app(ActivationApprovalService::class)->approve($supervisor2, $second->id, ActivationPackage::OneHundredGb);

        $this->assertSame('no_stock', $refused->status);
        $this->assertSame(1, IntakeActivationJob::query()->count(), 'a waiting job was created for the no-stock case');
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $second->fresh()->approval_status);
    }

    public function test_general_destinations_in_different_chats_allow_reservation(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => null,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => null,
        ])->save();
        [$classification, $supervisor, $submission] = $this->approvalFixture();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M510', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->save();

        $result = app(ActivationApprovalService::class)->approve(
            $supervisor,
            $submission->id,
            ActivationPackage::OneHundredGb,
        );

        $this->assertSame('approved', $result->status);
        $this->assertSame($account->id, $result->activationJob?->starlink_account_id);
        // V2: the job is the hold; the account row keeps its pool state.
        $this->assertNotSame(AllocationStatus::Reserved, $account->fresh()->allocation_status);
    }

    public function test_identical_general_destination_fails_before_reservation_or_job_creation(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => 1,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => null,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => null,
        ])->save();
        [$classification, $supervisor, $submission] = $this->approvalFixture();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M511', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->save();

        $result = app(ActivationApprovalService::class)->approve(
            $supervisor,
            $submission->id,
            ActivationPackage::OneHundredGb,
        );

        $this->assertSame('prerequisite_failed', $result->status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
        // V2: "not consumed" means the pool status is untouched.
        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
    }

    public function test_missing_destinations_rolls_back_approval_job_and_inventory(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        [$classification, $supervisor, $submission] = $this->approvalFixture();
        $account = StarlinkAccount::createWithNumber(['account_number' => 'M500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->save();

        $result = app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);

        $this->assertSame('prerequisite_failed', $result->status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertNull($submission->fresh()->package);
        $this->assertSame(0, IntakeActivationJob::count());
        // V2: "not consumed" means the pool status is untouched.
        $this->assertSame('جاهز للتفعيل', $account->fresh()->service_status);
        $this->assertDatabaseHas('audit_events', ['action' => 'intake.activation.prerequisite_failed', 'result' => 'error']);
    }

    public function test_active_activation_blocks_completion_but_allows_notes(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        [$classification, $supervisor, $submission] = $this->approvalFixture();
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M901', 'type' => 'legacy']);
        $stock->forceFill([
            'device_type' => 'mini', 'classification_id' => $classification->id,
            'service_status' => 'جاهز للتفعيل',
        ])->saveQuietly();
        app(ActivationApprovalService::class)->approve($supervisor, $submission->id, ActivationPackage::OneHundredGb);
        $actor = User::factory()->create(['is_admin' => true]);
        $statuses = app(SubmissionStatusService::class);

        $statuses->change($actor, $submission, null, 'متابعة داخلية', true);
        $this->assertSame('متابعة داخلية', $submission->fresh()->note);

        $this->expectException(ActiveActivationWorkflow::class);
        $statuses->change($actor, $submission, IntakeSubmission::STATUS_DONE, null, false);
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function callbackUpdate(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'callback-'.$data,
            'from' => ['id' => $chatId],
            'message' => ['chat' => ['id' => $chatId, 'type' => 'private']],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }

    public function test_operational_alerts_are_internal_durable_and_replay_safe(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        [, $supervisor, $submission] = $this->approvalFixture();
        $admin = IntakeBotAdmin::create([
            'telegram_id' => '900', 'name' => 'Operations', 'is_active' => true,
            'can_receive_operational_alerts' => true,
        ]);
        $telegram = $this->fakeIntakeTelegram();
        $service = app(IntakeApprovalService::class);

        $first = $service->approveWithPackage($supervisor, $submission->id, '100gb', 0);
        $replay = $service->approveWithPackage($supervisor, $submission->id, '100gb', 0);

        /*
         * Restated for V2: an empty pool refuses instead of parking a waiting
         * job, and the refusal is retryable — the second attempt answers the
         * same, it is not "already handled". What must NOT repeat is the
         * durable alert, and what must never happen is the internal wording
         * reaching the requester. Those two properties are the test.
         */
        $this->assertSame('no_stock', $first->status);
        $this->assertSame('no_stock', $replay->status);
        $this->assertDatabaseHas('intake_operational_alert_deliveries', [
            'bot_admin_id' => $admin->id,
            'submission_id' => $submission->id,
            'alert_type' => 'waiting_for_account',
            'status' => 'sent',
        ]);
        $this->assertSame(1, IntakeOperationalAlertDelivery::count());
        $telegram->assertRendered(fn ($chat, $message) => $chat === '900' && str_contains($message, 'لا يوجد حساب متاح'))
            ->once();
        /*
         * The sender hears nothing at all here, and that is the V2 boundary
         * rather than an omission.
         *
         * This assertion used to be `assertRendered('تمت الموافقة')->once()`:
         * before V2 an empty pool still approved the request and parked a
         * waiting job, so the requester was told it had been approved. V2
         * refuses instead — see the `no_stock` status asserted above — so there
         * is no approval to announce, and announcing one would tell a requester
         * their request is moving when the estate has nothing to give it.
         *
         * What has not changed, and is the point of the test, is that the
         * internal wording never reaches them.
         */
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, 'تمت الموافقة'));
        $telegram->assertNotRendered(fn ($chat, $message) => $chat === '500' && str_contains($message, 'لا يوجد حساب متاح'));
    }

    public function test_missing_destinations_and_incomplete_data_alert_once_each(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $admin = IntakeBotAdmin::create([
            'telegram_id' => '900', 'name' => 'Operations', 'is_active' => true,
            'can_receive_operational_alerts' => true,
        ]);
        $telegram = $this->fakeIntakeTelegram();
        [, $supervisor, $missingSettings] = $this->approvalFixture('REQP2002');
        $service = app(IntakeApprovalService::class);

        $this->assertSame('prerequisite_failed', $service->approveWithPackage($supervisor, $missingSettings->id, '100gb', 0)->status);
        $this->assertSame('prerequisite_failed', $service->approveWithPackage($supervisor, $missingSettings->id, '100gb', 0)->status);

        $this->validSettings();
        // Incomplete by its customer's name. It used to be by its Place, and
        // a Place is optional now (owner, 2026-10-20) — see
        // `test_a_request_with_no_place_is_complete_activation_data()`.
        $incomplete = $this->submissionFor($supervisor->classification, 'REQP2003', holderName: null);
        $this->assertSame('incomplete_data', $service->approveWithPackage($supervisor, $incomplete->id, '100gb', 0)->status);
        $this->assertSame('incomplete_data', $service->approveWithPackage($supervisor, $incomplete->id, '100gb', 0)->status);

        $this->assertDatabaseHas('intake_operational_alert_deliveries', [
            'bot_admin_id' => $admin->id, 'submission_id' => $missingSettings->id,
            'alert_type' => 'missing_destinations', 'status' => 'sent',
        ]);
        $this->assertDatabaseHas('intake_operational_alert_deliveries', [
            'bot_admin_id' => $admin->id, 'submission_id' => $incomplete->id,
            'alert_type' => 'incomplete_data', 'status' => 'sent',
        ]);
        $this->assertSame(2, IntakeOperationalAlertDelivery::count());
        $telegram->assertRendered(fn ($chat, $message) => $chat === '900' && str_contains($message, 'إعدادات وجهات'))
            ->once();
        $telegram->assertRendered(fn ($chat, $message) => $chat === '900' && str_contains($message, 'طلب تفعيل قديم'))
            ->once();
    }

    /**
     * A New Activation with no «الجهة الفرعية» is complete (owner, 2026-10-20).
     *
     * The snapshot an approval is built from used to require a Place name, so a
     * request filed for a branch with no Place could never be approved: it
     * failed as incomplete data. It carries no Place now — null, never a
     * stand-in — and everything the activation does need is still required.
     */
    public function test_a_request_with_no_place_is_complete_activation_data(): void
    {
        [, $supervisor] = $this->approvalFixture('REQP2004');
        $submission = $this->submissionFor($supervisor->classification, 'REQP2005', distributionPlace: null);

        $snapshot = ActivationSnapshot::fromSubmission($submission, ActivationPackage::Unlimited, app(IntakeValidator::class));

        $this->assertNull($snapshot->distributionPlace);
        $this->assertSame('Ahmad Ali', $snapshot->customerName);

        $this->expectException(IncompleteActivationData::class);
        ActivationSnapshot::fromSubmission(
            $this->submissionFor($supervisor->classification, 'REQP2006', holderName: null),
            ActivationPackage::Unlimited,
            app(IntakeValidator::class),
        );
    }

    public function test_a_failing_shortage_alert_does_not_break_the_refusal(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->validSettings();
        IntakeBotAdmin::create([
            'telegram_id' => '900', 'name' => 'Operations', 'is_active' => true,
            'can_receive_operational_alerts' => true,
        ]);
        $this->fakeIntakeTelegram()->failSends();
        [, $supervisor, $submission] = $this->approvalFixture();

        $result = app(IntakeApprovalService::class)->approveWithPackage($supervisor, $submission->id, '100gb', 0);

        /*
         * Restated for V2: the empty pool refuses (no waiting job exists to
         * assert on), the shortage alert is recorded as failed because the
         * transport said no — and none of that throws or corrupts the
         * submission, which stays approvable for when stock arrives.
         */
        $this->assertSame('no_stock', $result->status);
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertSame(0, IntakeActivationJob::query()->count());
        $this->assertDatabaseHas('intake_operational_alert_deliveries', ['status' => 'failed']);
    }

    public function test_status_service_authorizes_against_locked_current_submission(): void
    {
        $first = Classification::create(['name' => 'الأول']);
        $second = Classification::create(['name' => 'الثاني']);
        $actor = User::factory()->create(['is_admin' => false]);
        $operator = IntakeOperator::create([
            'user_id' => $actor->id, 'telegram_id' => '801', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($first->id);
        $submission = $this->submissionFor($first, 'REQP2004');
        // The row moves under the operator's feet: the stale model they hold
        // still says the first classification.
        IntakeSubmission::whereKey($submission->id)->update(['classification_id' => $second->id]);

        try {
            app(SubmissionStatusService::class)->change($actor, $submission, null, 'stale write', true);
            $this->fail('A stale authorized model must not authorize the current locked row.');
        } catch (AuthorizationException) {
            $this->assertNull($submission->fresh()->note);
            $this->assertDatabaseHas('audit_events', [
                'action' => 'intake.submission.status_change_denied',
                'result' => 'denied',
            ]);
        }
    }

    public function test_status_service_denies_actor_disabled_after_caller_loaded_user(): void
    {
        [, , $submission] = $this->approvalFixture('REQP2005');
        $actor = User::factory()->create(['is_admin' => true, 'disabled_at' => null]);
        User::whereKey($actor->id)->update(['disabled_at' => now()]);

        try {
            app(SubmissionStatusService::class)->change($actor, $submission, null, 'must not persist', true);
            $this->fail('A stale enabled actor must not bypass the current disabled state.');
        } catch (AuthorizationException) {
            $this->assertNull($submission->fresh()->note);
            $this->assertDatabaseHas('audit_events', [
                'actor_user_id' => $actor->id,
                'action' => 'intake.submission.status_change_denied',
                'result' => 'denied',
            ]);
        }
    }

    public function test_status_service_denies_actor_after_current_admin_state_is_removed(): void
    {
        [, , $submission] = $this->approvalFixture('REQP2006');
        $actor = User::factory()->create(['is_admin' => true, 'role' => User::ROLE_ADMIN]);
        User::whereKey($actor->id)->update(['is_admin' => false, 'role' => User::ROLE_EMPLOYEE]);

        try {
            app(SubmissionStatusService::class)->change($actor, $submission, null, 'must not persist', true);
            $this->fail('A stale admin actor must not bypass the current role state.');
        } catch (AuthorizationException) {
            $this->assertNull($submission->fresh()->note);
        }
    }

    public function test_status_service_allows_the_admin_and_refuses_an_operator_on_a_new_activation(): void
    {
        [$classification, , $submission] = $this->approvalFixture('REQP2007');
        $admin = User::factory()->create(['is_admin' => true, 'disabled_at' => null]);
        $service = app(SubmissionStatusService::class);
        $service->change($admin, $submission, null, 'admin note', true);
        $this->assertSame('admin note', $submission->fresh()->note);

        $operatorUser = User::factory()->create(['is_admin' => false, 'disabled_at' => null]);
        $operator = IntakeOperator::create([
            'user_id' => $operatorUser->id, 'telegram_id' => '802', 'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($classification->id);

        // Was: an Operator of the Classification wrote the requester's note on
        // a pending New Activation. Since 2026-10-16 it is not Operator work —
        // the supplier and Billing own it — so the note is refused and the
        // administrator's stays.
        try {
            $service->change($operatorUser, $submission, null, 'operator note', true);
            $this->fail('an Operator wrote the note on a New Activation');
        } catch (AuthorizationException) {
        }
        $this->assertSame('admin note', $submission->fresh()->note);

        // The control: the same Operator still writes on their own work — a
        // request they own (since 2026-10-22 a request is worked by its owner
        // only, `IntakeAuthorizationService::operatorMayWork()`).
        $fault = IntakeSubmission::create([
            'reference' => 'REQP2008', 'command' => 'fault', 'identifier_type' => 'account_number',
            'identifier_value' => '1300', 'sender_telegram_id' => '500', 'status' => 'pending',
        ]);
        $fault->forceFill(['classification_id' => $classification->id, 'owner_operator_id' => $operator->id])->save();
        $service->change($operatorUser, $fault, null, 'operator note', true);
        $this->assertSame('operator note', $fault->fresh()->note);
    }

    public function test_status_service_rejects_unprivileged_actor(): void
    {
        [, , $submission] = $this->approvalFixture();
        $actor = User::factory()->create(['is_admin' => false]);

        $this->expectException(AuthorizationException::class);
        app(SubmissionStatusService::class)->change(
            $actor,
            $submission,
            IntakeSubmission::STATUS_DONE,
            null,
            false,
        );
    }

    private function validSettings(): void
    {
        $settings = new IntakeBotSetting;
        $settings->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1001', 'billing_group_topic_id' => 20,
        ])->save();
    }

    /** @return array{Classification,IntakePartySupervisor,IntakeSubmission} */
    private function approvalFixture(string $reference = 'REQP2001'): array
    {
        $classification = Classification::create(['name' => 'تصنيف المدارس']);
        $supervisor = IntakePartySupervisor::create([
            'classification_id' => $classification->id, 'name' => 'المشرف',
            'telegram_id' => '700', 'is_active' => true,
        ]);

        return [$classification, $supervisor, $this->submissionFor($classification, $reference)];
    }

    private function submissionFor(Classification $classification, string $reference, ?string $distributionPlace = 'مستودع دمشق', ?string $holderName = 'Ahmad Ali'): IntakeSubmission
    {
        return IntakeSubmission::create([
            'reference' => $reference, 'command' => 'new_activation',
            'identifier_type' => 'serial', 'identifier_value' => 'M1HT12345678',
            'holder_name' => $holderName, 'entity' => 'شركة الاختبار',
            'distribution_place' => $distributionPlace, 'device_type' => 'mini',
            'sender_telegram_id' => '500', 'classification_id' => $classification->id,
            'party_name_snapshot' => $classification->name, 'priority' => 'normal',
            'status' => IntakeSubmission::STATUS_PENDING,
            'approval_status' => IntakeSubmission::APPROVAL_PENDING,
        ]);
    }

    /**
     * Seeds one Classification -> Entity -> Distribution Place branch for the
     * wizard to offer.
     *
     * @return array{0:Classification,1:Entity,2:DistributionPlace}
     */
    private function hierarchy(string $entityName, string $placeName): array
    {
        $classification = Classification::create(['name' => 'تصنيف الاختبار']);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $entityName])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $placeName])->save();

        return [$classification, $entity, $place];
    }
}
