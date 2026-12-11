<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeGroup;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeTelegramClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\ResolvesClassificationForParty;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

final class IntakeApprovalFlowTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;
    use ResolvesClassificationForParty;

    public function test_normal_new_activation_is_pending_and_supervisor_gets_approval_buttons(): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();

        $this->submitNewActivation('500');

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700'
                && is_string($message)
                && str_contains($message, 'بانتظار الموافقة')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard), 'ap:ok:'.$submission->id)
                && str_contains(json_encode($keyboard), 'ap:no:'.$submission->id))
            ->once();
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);
    }

    public function test_new_activation_does_not_dm_operator_unless_explicit_party_supervisor(): void
    {
        $operator = $this->operator('700');
        $party = $this->partyWithGroup();
        $this->assignOperators($party, $operator->id);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();

        $this->submitNewActivation('500');

        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard));
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::firstOrFail()->approval_status);
    }

    public function test_no_supervisors_keeps_new_activation_pending_without_forwarding(): void
    {
        $party = $this->partyWithGroup();
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();

        $this->submitNewActivation('500');

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'بانتظار موافقة'))
            ->once();
    }

    public function test_approve_forwards_to_group_and_notifies_sender(): void
    {
        $party = $this->partyWithGroup();
        $supervisor = $this->supervisor($party, '700');
        $operator = $this->operator('800');
        $this->assignOperators($party, $operator->id);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $svc->handle($this->callbackUpdate('700', "ap:ok:{$submission->id}"));
        $submission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700'
                && is_string($message)
                && str_contains($message, 'الباقة')
                && is_array($keyboard)
                && str_contains(json_encode($keyboard, JSON_UNESCAPED_UNICODE), 'apkg:select'))
            ->once();

        $svc->handle($this->callbackUpdate('700', "apkg:select:{$submission->id}:100gb"));

        $submission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->approval_status);
        $this->assertSame('100gb', $submission->payload['package'] ?? null);
        $this->assertSame($supervisor->id, $submission->approved_by_supervisor_id);
        $this->assertNull($submission->approved_by_operator_id);
        $this->assertNotNull($submission->approved_at);
        $this->assertNotNull($submission->forwarded_at);
        // Was: the Operator owned it and was sent a card. A New Activation is
        // not Operator work since 2026-10-16: nobody owns it and no Operator
        // is sent anything; the Classification's group still gets its post.
        $this->assertNull($submission->owner_operator_id);
        $tg->assertRendered(fn ($chat, $message, $thread = null, ...$rest) => $chat === '-100777' && is_string($message) && $thread === 77)->once();
        $tg->assertNotRendered(fn ($chat) => $chat === '800');
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'تمت الموافقة'))
            ->once();
    }

    public function test_workflow_off_approval_can_finish_a_commercial_request_filed_before_the_plan_was_hidden(): void
    {
        config()->set('starlink_intake.activation_workflow.enabled', false);
        $party = $this->partyWithGroup();
        $supervisor = $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $this->spyTelegram();
        $this->submitNewActivation('500');
        $submission = IntakeSubmission::firstOrFail();
        $plan = CommercialPlan::forceCreate([
            'key' => 'approval-hidden-after-filing', 'name_ar' => 'خطة سابقة',
            'status' => CommercialPlan::STATUS_ACTIVE, 'visible_in_new_activation' => true,
        ]);
        $price = CommercialPlanPrice::create([
            'commercial_plan_id' => $plan->id, 'currency' => 'USD', 'minor_unit_exponent' => 2,
            'sell_price_minor' => 11500, 'cost_minor' => 7600, 'billing_cycle' => 'monthly',
            'effective_from' => now()->subMinute(),
        ]);
        $selection = app(CustomerPlanSelection::class)->snapshot($plan->id, $price->id, 'new_activation', 'USD');
        $this->assertNotNull($selection);
        $submission->forceFill(['payload' => ['commercial_selection' => $selection]])->save();
        $plan->forceFill(['visible_in_new_activation' => false])->save();

        $result = app(IntakeApprovalService::class)->approveWithPackage(
            $supervisor, $submission->id, 'commercial', 0,
        );

        $this->assertSame('approved', $result->status);
        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
        $this->assertSame('commercial', $submission->fresh()->payload['package'] ?? null);
        $this->assertSame(CommercialPlan::STATUS_ACTIVE, $plan->fresh()->status);
    }

    public function test_reject_marks_not_done_starts_reason_flow_and_reason_is_saved(): void
    {
        $party = $this->partyWithGroup();
        $supervisor = $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));

        $submission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $submission->approval_status);
        $this->assertSame(IntakeSubmission::STATUS_NOT_DONE, $submission->status);
        $this->assertSame($supervisor->id, $submission->rejected_by_supervisor_id);
        $this->assertNull($submission->rejected_by_operator_id);
        $this->assertNotNull($submission->rejected_at);
        $this->assertNull($submission->forwarded_at);
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'approval_rejection']);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);

        $svc->handle($this->message('700', 'بيانات العميل غير مكتملة'));

        $this->assertSame('بيانات العميل غير مكتملة', $submission->fresh()->rejection_reason);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '700']);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'بيانات العميل غير مكتملة'))
            ->once();
    }

    public function test_unrelated_user_cannot_save_rejection_reason(): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();
        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));

        $svc->handle($this->message('701', 'سبب غير مخول'));

        $this->assertNull($submission->fresh()->rejection_reason);
    }

    public function test_rejection_reason_can_be_skipped(): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));
        $svc->handle($this->message('700', '/تخطي'));

        $this->assertNull($submission->fresh()->rejection_reason);
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '700']);
    }

    /**
     * A command or a greeting at the reason prompt is never the reason (TG-13).
     *
     * The prompt took the Supervisor's next message of any kind and sent it to
     * the requester as «سبب الرفض»: a `/start`, a new `/جديد`, an `/استعلام`
     * naming another request. Only `/تخطي` and cancel were exempt. Now the
     * prompt ends as skipped — the requester already has the plain rejection —
     * and the message is handled as it would have been without it.
     */
    #[DataProvider('notReasons')]
    public function test_a_command_or_greeting_at_the_reason_prompt_is_never_sent_as_the_reason(string $typed): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();
        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));
        // The guard: the prompt is open, so what follows is really what it does
        // with this message, not a request that was never asked about.
        $this->assertDatabaseHas('intake_conversations', ['telegram_id' => '700', 'command' => 'approval_rejection']);

        $svc->handle($this->message('700', $typed));

        $this->assertNull($submission->fresh()->rejection_reason, "«{$typed}» was saved as the reason");
        $tg->assertNotRendered(
            fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, $typed),
            "«{$typed}» reached the requester",
        );
        $this->assertDatabaseMissing('intake_conversations', ['telegram_id' => '700', 'command' => 'approval_rejection']);

        if ($typed === '/جديد') {
            // Handled as the command it is: the Supervisor is in a new
            // request, not stuck at a prompt that already ended.
            $this->assertNotNull(
                IntakeConversation::query()->where('telegram_id', '700')->value('command'),
                '/جديد was swallowed instead of starting a request',
            );
        }
    }

    /** @return array<string,array{string}> */
    public static function notReasons(): array
    {
        return [
            'start' => ['/start'],
            'an inquiry naming another request' => ['/استعلام REQ-OTHER-1'],
            'a help word' => ['مساعدة'],
            'a new request' => ['/جديد'],
        ];
    }

    public function test_a_written_reason_still_reaches_the_requester(): void
    {
        // The control: the fix must not swallow a real reason, including one
        // that merely mentions a word the triggers use.
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();
        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));

        $svc->handle($this->message('700', 'مساعدة العميل غير ممكنة لأن الجهاز مسروق'));

        $this->assertSame('مساعدة العميل غير ممكنة لأن الجهاز مسروق', $submission->fresh()->rejection_reason);
        $tg->assertRendered(fn ($chat, $message, ...$rest) => $chat === '500' && is_string($message) && str_contains($message, 'الجهاز مسروق'))->once();
    }

    public function test_the_requester_is_told_of_a_rejection_only_after_it_committed(): void
    {
        /*
         * The rejection notice used to be sent inside the rejection's own
         * transaction: a Telegram request held the request's row lock, and a
         * transaction that then rolled back had already told the requester
         * their request was rejected. The approval's notice was always sent
         * after commit; the rejection's now is too.
         */
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $outside = DB::transactionLevel();
        $levels = [];
        $tg->failSendsWhen(function (string $chat, string $text) use (&$levels): bool {
            if ($chat === '500' && str_contains($text, 'تم رفض')) {
                $levels[] = DB::transactionLevel();
            }

            return false;
        });

        $svc->handle($this->callbackUpdate('700', "ap:no:{$submission->id}"));

        $this->assertSame(IntakeSubmission::APPROVAL_REJECTED, $submission->fresh()->approval_status);
        $this->assertSame([$outside], $levels, 'the requester was told inside the rejection\'s transaction');
    }

    public function test_first_supervisor_action_wins_and_double_approve_does_not_double_forward(): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700');
        $this->supervisor($party, '701');
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $svc->handle($this->callbackUpdate('700', "ap:ok:{$submission->id}"));
        $svc->handle($this->callbackUpdate('700', "apkg:select:{$submission->id}:100gb"));
        $svc->handle($this->callbackUpdate('701', "ap:ok:{$submission->id}"));

        $this->assertSame(IntakeSubmission::APPROVAL_APPROVED, $submission->fresh()->approval_status);
        $tg->assertRendered(fn ($chat, $message, $thread = null, ...$rest) => $chat === '-100777' && is_string($message) && $thread === 77)->once();
        $tg->assertAcknowledged(fn ($id, $text = null) => $id === 'cbq1' && $text === 'اختر الباقة', 2);
    }

    public function test_unrelated_and_inactive_supervisors_cannot_approve(): void
    {
        $party = $this->partyWithGroup();
        $this->supervisor($party, '700', active: false);
        $otherParty = $this->partyWithGroup();
        $this->supervisor($otherParty, '701');
        $admin = $this->operator('702', admin: true);
        IntakeSender::create(['telegram_id' => '500', 'label' => 'P', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);
        $this->submitNewActivation('500', $svc);
        $submission = IntakeSubmission::firstOrFail();

        $svc->handle($this->callbackUpdate('701', "ap:ok:{$submission->id}"));
        $svc->handle($this->callbackUpdate('702', "ap:ok:{$submission->id}"));
        $svc->handle($this->callbackUpdate('700', "ap:ok:{$submission->id}"));

        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->fresh()->approval_status);
        $this->assertNull($submission->fresh()->forwarded_at);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null) => $chat === '-100777' && $thread === 77);
        $tg->assertNotRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard));
        $this->assertNotNull($admin->id);
    }

    public function test_unlinked_supervisor_cannot_self_approve_and_operator_commands_still_work(): void
    {
        $party = $this->partyWithGroup();
        $supervisor = $this->supervisor($party, '700');
        $operator = $this->operator('700');
        $this->assignOperators($party, $operator->id);
        IntakeSender::create(['telegram_id' => '700', 'label' => 'Supervisor Sender', 'classification_id' => $this->classificationFor($party), 'is_active' => true]);
        $tg = $this->spyTelegram();
        $svc = $this->app->make(IntakeBotService::class);

        $this->submitNewActivation('700', $svc);

        $submission = IntakeSubmission::firstOrFail();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->forwarded_at);

        $svc->handle($this->callbackUpdate('700', "apkg:select:{$submission->id}:unlimited"));

        $submission->refresh();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, $submission->approval_status);
        $this->assertNull($submission->approved_by_supervisor_id);
        $this->assertNull($submission->approved_by_operator_id);
        $this->assertNull($submission->forwarded_at);
        $this->assertNotNull($supervisor->id);

        $svc->handle($this->message('700', '/mine'));
        $tg->assertRendered(fn ($chat, $message, $thread = null, $keyboard = null) => $chat === '700' && $thread === null && is_array($keyboard));
    }

    private function submitNewActivation(string $chatId, ?IntakeBotService $svc = null): void
    {
        $svc ??= $this->app->make(IntakeBotService::class);
        $svc->handle($this->message($chatId, '/جديد'));
        $svc->handle($this->message($chatId, 'M1HT12345678'));
        $svc->handle($this->message($chatId, 'جهة العميل'));
        $svc->handle($this->message($chatId, 'Ahmad Ali'));
        $svc->handle($this->message($chatId, 'ميني'));
        $svc->handle($this->callbackUpdate($chatId, 'rq:priority:normal'));
        $svc->handle($this->callbackUpdate($chatId, 'nt:skip'));
        $svc->handle($this->callbackUpdate($chatId, 'rv:send'));
    }

    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'username' => 'u'.$chatId],
            'text' => $text,
        ]];
    }

    private function callbackUpdate(string $fromId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => $fromId],
            'message' => ['chat' => ['id' => $fromId, 'type' => 'private']],
            'data' => $this->customerCallback($fromId, $data),
        ]];
    }

    private function partyWithGroup(): IntakeParty
    {
        $group = IntakeGroup::create(['name' => 'مجموعة', 'telegram_chat_id' => '-100777', 'thread_new_activation' => 77]);

        return IntakeParty::create(['name' => 'جهة', 'group_id' => $group->id]);
    }

    private function supervisor(IntakeParty $party, string $telegramId, bool $active = true): IntakePartySupervisor
    {
        return IntakePartySupervisor::create([
            'classification_id' => $this->classificationFor($party),
            'name' => 'Supervisor '.$telegramId,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }

    private function operator(string $telegramId, bool $active = true, bool $admin = false): IntakeOperator
    {
        return IntakeOperator::create([
            'user_id' => User::factory()->create(['name' => 'Op '.$telegramId, 'is_admin' => $admin])->id,
            'telegram_id' => $telegramId,
            'is_active' => $active,
        ]);
    }

    private function spyTelegram(): IntakeTelegramClient
    {
        $tg = $this->fakeIntakeTelegram();

        return $tg;
    }
}
