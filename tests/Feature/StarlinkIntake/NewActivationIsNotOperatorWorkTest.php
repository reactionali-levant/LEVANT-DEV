<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Admin\UserDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * New Activation is not Operator work (owner, 2026-10-16).
 *
 * It goes from the Classification Supervisor's package decision to the
 * supplier and Billing, and on to Data Entry. No Operator owns it, is sent it,
 * lists it or acts on it — even a row filed with an Operator as its owner
 * before the rule. These pin each Operator surface, with a fault as the
 * control that the surface itself still works, and pin that the approved
 * request still reaches the activation workflow without anybody else.
 */
final class NewActivationIsNotOperatorWorkTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const OPERATOR_CHAT = '7300';

    private const SUPERVISOR_CHAT = '7301';

    private Classification $classification;

    private IntakeOperator $operator;

    private IntakePartySupervisor $supervisor;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);
        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001', 'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002', 'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $operatorUser = User::factory()->create(['telegram_chat_id' => self::OPERATOR_CHAT]);
        $this->operator = IntakeOperator::create(['user_id' => $operatorUser->id, 'telegram_id' => self::OPERATOR_CHAT, 'is_active' => true]);
        $this->operator->assignedClassifications()->sync([$this->classification->id]);
        $this->supervisor = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id, 'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT, 'is_active' => true,
        ]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    public function test_an_approved_new_activation_reaches_the_activation_workflow_and_no_operator_hears(): void
    {
        $stock = StarlinkAccount::createWithNumber(['account_number' => 'M900', 'type' => 'legacy']);
        $stock->forceFill(['device_type' => 'mini', 'service_status' => 'جاهز للتفعيل'])->saveQuietly();
        $activation = $this->request('new_activation', 'NAOP0001', ['approval_status' => IntakeSubmission::APPROVAL_PENDING]);

        $result = app(IntakeApprovalService::class)->approveWithPackage($this->supervisor, $activation->id, 'unlimited', 0);

        $this->assertSame('approved', $result->status);
        $job = IntakeActivationJob::query()->sole();
        $this->assertSame($activation->id, $job->submission_id);
        $this->assertSame(ActivationStatus::Pending, $job->status);
        // Sent to the supplier's activation group, waiting on nobody else.
        $this->assertNotEmpty($this->telegram->renderHistoryFor('-1001'), 'the supplier was not sent the job');
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR_CHAT), 'an Operator was sent the New Activation');
    }

    /**
     * Filed through the shared creation path the web and the entity-bound bot
     * both use, a New Activation has no owner; a fault filed the same way by
     * the same person is the Operator's (the control).
     */
    public function test_the_shared_creation_path_files_a_new_activation_with_no_owner(): void
    {
        config()->set('starlink_intake.entity_bound.enabled', true);
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);
        $account = StarlinkAccount::createWithNumber(['account_number' => '1500', 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => 'standard', 'classification_id' => $this->classification->id,
            'entity_id' => $entity->id, 'distribution_place_id' => $place->id,
            'service_status' => 'فعال', 'activated_at' => now()->subDay(),
        ])->save();
        $sender = User::factory()->create(['telegram_chat_id' => '7302']);
        $sender->forceFill(['role' => User::ROLE_SENDER])->save();
        (new UserScopeGrant)->forceFill(['user_id' => $sender->id, 'entity_id' => $entity->id, 'granted_at' => now()])->save();
        (new IntakeSender)->forceFill([
            'telegram_id' => '7302', 'label' => 'مرسل', 'classification_id' => $this->classification->id,
            'entity_id' => $entity->id, 'user_id' => $sender->id, 'is_active' => true,
        ])->save();
        $this->signInVerified($sender->fresh());

        $this->postJson('/api/platform/intake/my-requests', [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation', 'identifier_value' => 'M1HT12345678', 'holder_name' => 'Ahmad Ali',
            'entity_id' => $entity->id, 'public_code' => (string) $place->fresh()->public_code,
        ])->assertCreated();
        // Filing it tells the Operator nothing.
        $this->assertSame([], $this->telegram->renderHistoryFor(self::OPERATOR_CHAT), 'an Operator was sent the New Activation');
        $this->postJson('/api/platform/intake/my-requests', [
            'type' => 'fault', 'identifier_value' => '1500', 'problem' => 'لا يعمل',
        ])->assertCreated();

        $this->assertNull(IntakeSubmission::query()->where('command', 'new_activation')->sole()->owner_operator_id);
        $this->assertSame($this->operator->id, IntakeSubmission::query()->where('command', 'fault')->sole()->owner_operator_id);
        // The control: the fault, filed the same way, is the Operator's and reaches them.
        $this->assertNotEmpty($this->telegram->renderHistoryFor(self::OPERATOR_CHAT), 'an ordinary request no longer reaches its Operator');
    }

    public function test_a_new_activation_is_never_operator_work(): void
    {
        $this->assertFalse(IntakeSubmission::isOperatorWork('new_activation'));
        foreach (['fault', 'password_change', 'device_stop', 'device_temporary_stop', 'stopped_device_reactivation', 'plan_change'] as $type) {
            $this->assertTrue(IntakeSubmission::isOperatorWork($type), $type);
        }

        $owned = $this->request('new_activation', 'NAOP0002');
        $this->assertFalse($owned->isOperatorActionable(), 'an approved, pending New Activation reads as Operator work');
        $this->assertTrue($this->request('fault', 'NAOP0003')->isOperatorActionable(), 'the control');
    }

    public function test_mine_lists_only_operator_work_even_for_a_row_filed_with_an_owner(): void
    {
        $this->request('new_activation', 'NAOP0004');
        $this->request('fault', 'NAOP0005');

        $this->say('/mine');

        $texts = implode("\n", $this->telegram->renderedTexts(self::OPERATOR_CHAT));
        $this->assertStringContainsString('NAOP0005', $texts, 'the control: their fault is listed');
        $this->assertStringNotContainsString('NAOP0004', $texts, '/mine listed a New Activation');
    }

    public function test_the_operator_bot_neither_shows_nor_notes_a_new_activation(): void
    {
        $activation = $this->request('new_activation', 'NAOP0006');
        $notOperatorWork = app(IntakeMessageCatalog::class)->operatorNotOperatorWork();

        $this->say('/طلب NAOP0006');
        $this->assertSame($notOperatorWork, $this->telegram->lastRendered(self::OPERATOR_CHAT)?->text);

        $this->say('/ملاحظة NAOP0006');
        $this->assertSame($notOperatorWork, $this->telegram->lastRendered(self::OPERATOR_CHAT)?->text);
        $this->assertNull($activation->fresh()->note);

        // The control: the same commands work on their fault.
        $this->request('fault', 'NAOP0007');
        $this->say('/طلب NAOP0007');
        $this->assertStringContainsString('NAOP0007', (string) $this->telegram->lastRendered(self::OPERATOR_CHAT)?->text);
    }

    /**
     * A completion card, or a note question, opened on a New Activation before
     * the rule asks nothing and writes nothing: the card's buttons answer that
     * it is not Operator work, and a note typed into the old question is not
     * saved — where it used to be refused below and still told «تم الحفظ».
     */
    public function test_a_completion_card_or_note_prompt_from_before_writes_nothing(): void
    {
        $activation = $this->request('new_activation', 'NAOP0012');
        $notOperatorWork = app(IntakeMessageCatalog::class)->operatorNotOperatorWork();

        foreach (['fin', 'note', 'cust'] as $action) {
            app(IntakeBotService::class)->handle(['callback_query' => [
                'id' => 'cb-'.$action, 'from' => ['id' => self::OPERATOR_CHAT],
                'message' => ['message_id' => 1, 'chat' => ['id' => self::OPERATOR_CHAT, 'type' => 'private']],
                'data' => "cf:{$action}:{$activation->id}",
            ]]);
            $this->assertSame($notOperatorWork, collect($this->telegram->callbackAcknowledgements())->last()['text'], $action);
        }
        $this->assertNull(IntakeConversation::query()->where('telegram_id', self::OPERATOR_CHAT)->first(), 'a prompt was opened');

        IntakeConversation::create([
            'telegram_id' => self::OPERATOR_CHAT, 'command' => 'operator_note', 'step' => 'note',
            'collected' => ['submission_id' => $activation->id], 'expires_at' => now()->addHour(),
        ]);
        $this->say('ملاحظة قديمة');

        $this->assertSame($notOperatorWork, $this->telegram->lastRendered(self::OPERATOR_CHAT)?->text);
        $this->assertNull($activation->fresh()->note);
    }

    public function test_an_operators_status_button_on_a_new_activation_changes_nothing(): void
    {
        $activation = $this->request('new_activation', 'NAOP0008');

        app(IntakeBotService::class)->handle(['callback_query' => [
            'id' => 'cb-done', 'from' => ['id' => self::OPERATOR_CHAT],
            'message' => ['message_id' => 1, 'chat' => ['id' => self::OPERATOR_CHAT, 'type' => 'private']],
            'data' => "st:done:{$activation->id}",
        ]]);

        $this->assertSame(IntakeSubmission::STATUS_PENDING, $activation->fresh()->status);
    }

    public function test_the_web_queue_neither_lists_nor_writes_a_new_activation(): void
    {
        $activation = $this->request('new_activation', 'NAOP0009');
        $fault = $this->request('fault', 'NAOP0010');
        $this->signInVerified($this->operator->user->fresh());

        $body = $this->getJson('/api/platform/requests?view=assigned')->assertOk();
        $ids = array_column($body->json('items'), 'id');
        $this->assertContains($fault->id, $ids);
        $this->assertNotContains($activation->id, $ids);
        $this->assertNotContains('new_activation', $body->json('filters.type') ?? []);

        $this->postJson("/api/platform/requests/{$activation->id}/assigned", ['note' => 'ملاحظة'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->postJson("/api/platform/requests/{$activation->id}/assigned", ['status' => 'done'])
            ->assertStatus(404)->assertJsonPath('code', 'request_not_found');
        $this->assertNull($activation->fresh()->note);
        $this->assertSame(IntakeSubmission::STATUS_PENDING, $activation->fresh()->status);

        // The control: a note on their fault is written.
        $this->postJson("/api/platform/requests/{$fault->id}/assigned", ['note' => 'ملاحظة'])->assertOk();
        $this->assertSame('ملاحظة', $fault->fresh()->note);
    }

    public function test_an_operators_workload_and_deletion_never_count_a_new_activation(): void
    {
        $this->request('new_activation', 'NAOP0011');
        $admin = User::factory()->create(['is_admin' => true, 'role' => User::ROLE_ADMIN]);
        $this->signInVerified($admin);

        $operations = $this->getJson('/api/platform/admin/intake/operations')->assertOk();
        $this->assertSame(1, $operations->json('summary.pending'), 'the administrator still sees it pending');
        $this->assertSame([], $operations->json('pending_by_operator'), 'an Operator carries a New Activation as workload');

        $this->assertSame([], $this->ownedOpenBlockers($admin));

        // The control: a fault they own is workload and does hold deletion back.
        $this->request('fault', 'NAOP0012');
        $this->signInVerified($admin);
        $this->assertSame(1, $this->getJson('/api/platform/admin/intake/operations')->assertOk()->json('pending_by_operator.0.pending'));
        $this->assertSame([['type' => 'owned_open_requests', 'count' => 1]], $this->ownedOpenBlockers($admin));
    }

    /** @return list<array{type:string,count:int}> */
    private function ownedOpenBlockers(User $admin): array
    {
        $impact = app(UserDeletionService::class)->impact($admin, $this->operator->user->fresh());

        return array_values(array_filter($impact['blockers'], fn (array $blocker): bool => $blocker['type'] === 'owned_open_requests'));
    }

    /** A pending, approved request of this type, owned by the Operator — as rows filed before the rule are. */
    private function request(string $command, string $reference, array $overrides = []): IntakeSubmission
    {
        $submission = IntakeSubmission::create([
            'reference' => $reference, 'command' => $command,
            'identifier_type' => $command === 'new_activation' ? 'serial' : 'account_number',
            'identifier_value' => $command === 'new_activation' ? 'M1HT12345678' : '1300',
            'holder_name' => 'Ahmad Ali', 'device_type' => 'mini', 'priority' => 'normal',
            'sender_telegram_id' => '500', 'status' => IntakeSubmission::STATUS_PENDING,
        ]);
        $submission->forceFill(array_merge([
            'classification_id' => $this->classification->id,
            'party_name_snapshot' => $this->classification->name,
            'entity' => 'شركة الاختبار', 'distribution_place' => 'مستودع دمشق',
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'owner_operator_id' => $this->operator->id,
        ], $overrides))->save();

        return $submission->fresh();
    }

    private function say(string $text): void
    {
        app(IntakeBotService::class)->handle(['message' => [
            'message_id' => random_int(100000, 999999),
            'chat' => ['id' => self::OPERATOR_CHAT, 'type' => 'private'],
            'from' => ['id' => self::OPERATOR_CHAT, 'username' => 'op'],
            'text' => $text,
        ]]);
    }
}
