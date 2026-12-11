<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeAuthorizationService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A filed request must have somewhere to go and somebody to own it.
 *
 * ## The exact combination, because it is the shipped default
 *
 * `STARLINK_INTAKE_ENTITY_BOUND_ENABLED` and
 * `STARLINK_INTAKE_ACTIVATION_WORKFLOW_ENABLED` both default to FALSE. With
 * both off, `/جديد` runs the oldest wizard: a free-text customer party, no
 * hierarchy step at all, and `IntakeBotService::finalize()` takes the
 * destination from the PERSON:
 *
 *     classification_id = $participant->classificationId
 *     owner_operator_id = primaryOperatorFor($participant->classification)
 *
 * `IntakeParticipant::fromOperator()` reports null for both whenever an
 * operator serves anything other than exactly one active classification —
 * correctly, because there is no single one to name and picking the first would
 * file the request against a branch nobody chose.
 *
 * The row that came out had BOTH columns null, and the requester was told
 * «تم استلام طلبك وهو بانتظار موافقة المشرف». It was received, and then:
 *
 *  - `IntakeRoutingService::operatorsForSubmission()` finds no operators for a
 *    null classification and falls back to the owner, which is also null, so
 *    NOBODY is notified;
 *  - `IntakeAuthorizationService::operatorCanManage()` has no classification to
 *    check and falls back to the owner column, so NO operator can act on it —
 *    only an administrator, who has no reason to be looking.
 *
 * ## Why it surfaced now
 *
 * Nothing about it is new. What changed is that the operator admin screen now
 * assigns several classifications in one save, so operators serving more than
 * one stopped being rare.
 *
 * ## What the other paths already do, and why they are pinned here
 *
 * The five existing-account commands refuse at `DeviceIdentifierStep` when
 * entity-bound is off, and the workflow-gated `/جديد` refuses at
 * `noClassificationAccess()` because an operator holds no `intake_senders` row.
 * Both are correct and neither is stated anywhere as the invariant it upholds,
 * so both are pinned below: an edit that removes either one puts the hole back.
 */
final class LegacyPathOperatorRoutingTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const CHAT = '810100';

    private Classification $alpha;

    private Classification $beta;

    private User $user;

    private IntakeOperator $operator;

    protected function setUp(): void
    {
        parent::setUp();

        // Both defaults, stated rather than inherited: this file is about the
        // path a production bot runs when nobody has set either variable.
        config()->set('starlink_intake.entity_bound.enabled', false);
        config()->set('starlink_intake.activation_workflow.enabled', false);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
        ])->save();

        $this->alpha = Classification::create(['name' => 'ألفا']);
        $this->beta = Classification::create(['name' => 'بيتا']);

        $this->user = User::factory()->create();
        $this->user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::CHAT,
            'telegram_linked_at' => now(),
        ])->save();

        $this->operator = IntakeOperator::create([
            'user_id' => $this->user->id,
            'telegram_id' => self::CHAT,
            'is_active' => true,
        ]);

        $this->fakeIntakeTelegram();
    }

    // -- driving the oldest wizard ---------------------------------------------

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        return ['message' => [
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq'.random_int(1000, 9999),
            'from' => ['id' => $chatId],
            'message' => ['chat' => ['id' => $chatId, 'type' => 'private']],
            'data' => $this->customerCallback($chatId, $data),
        ]];
    }

    private function newActivation(string $chatId): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap($chatId, 'menu:new'));
        $bot->handle($this->message($chatId, 'M1HT12345678'));
        $bot->handle($this->message($chatId, 'جهة الاختبار'));
        $bot->handle($this->message($chatId, 'Ahmad Ali'));
        $bot->handle($this->message($chatId, 'ميني'));
        $bot->handle($this->tap($chatId, 'rq:priority:normal'));
        $bot->handle($this->tap($chatId, 'nt:skip'));
        $bot->handle($this->tap($chatId, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** @return list<string> */
    private function texts(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
    }

    private function lastText(): string
    {
        $all = $this->texts();

        return $all === [] ? '' : (string) end($all);
    }

    // -- the defect -------------------------------------------------------------

    public function test_a_multi_classification_operator_cannot_file_an_unowned_request(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $submission = $this->newActivation(self::CHAT);

        $this->assertNull(
            $submission,
            'a request with no classification and no owner reaches nobody and can be managed by nobody',
        );
    }

    public function test_an_operator_with_no_classification_at_all_also_fails_closed(): void
    {
        $submission = $this->newActivation(self::CHAT);

        $this->assertNull($submission);
    }

    public function test_the_refusal_is_never_dressed_up_as_a_filed_request(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->newActivation(self::CHAT);

        // The failure mode being replaced is not an error; it is a false
        // success. «تم استلام طلبك» for a request nobody will ever see is worse
        // than any refusal, because the person stops chasing it.
        foreach ($this->texts() as $text) {
            $this->assertStringNotContainsString('تم استلام طلبك', $text);
        }
        $this->assertNotSame('', $this->lastText());
    }

    public function test_no_unowned_unrouted_row_can_exist_after_the_attempt(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
        $this->newActivation(self::CHAT);

        $orphans = IntakeSubmission::query()
            ->whereNull('classification_id')
            ->whereNull('owner_operator_id')
            ->count();

        $this->assertSame(0, $orphans, 'an unowned, unrouted request was created');
    }

    // -- the refusal is narrow: everything legitimate still works ---------------

    public function test_an_operator_with_exactly_one_classification_still_files_normally(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $submission = $this->newActivation(self::CHAT);

        $this->assertNotNull($submission, 'a single-classification operator must be unaffected');
        $this->assertSame($this->alpha->id, $submission->classification_id);
    }

    public function test_a_second_classification_being_inactive_leaves_one_and_still_files(): void
    {
        // Proves the guard reads the same ACTIVE set `IntakeParticipant` does,
        // rather than counting raw pivot rows.
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);
        $this->beta->forceFill(['is_active' => false])->save();

        $submission = $this->newActivation(self::CHAT);

        $this->assertNotNull($submission);
        $this->assertSame($this->alpha->id, $submission->classification_id);
    }

    public function test_a_sender_is_unaffected(): void
    {
        $senderChat = '810200';
        (new IntakeSender)->forceFill([
            'telegram_id' => $senderChat,
            'label' => 'مرسل',
            'classification_id' => $this->alpha->id,
            'is_active' => true,
        ])->save();

        $submission = $this->newActivation($senderChat);

        $this->assertNotNull($submission, 'sender behaviour must not change');
        $this->assertSame($this->alpha->id, $submission->classification_id);
    }

    public function test_a_filed_request_has_somebody_to_notify_and_somebody_who_may_act(): void
    {
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $submission = $this->newActivation(self::CHAT);
        $this->assertNotNull($submission);

        $this->assertTrue(
            app(IntakeRoutingService::class)->operatorsForSubmission($submission)->isNotEmpty(),
            'nobody would be notified about this request',
        );
        $this->assertTrue(
            app(IntakeAuthorizationService::class)->operatorCanManage($this->operator, $submission),
            'no operator could act on this request',
        );
    }

    public function test_an_unclassified_sender_is_deliberately_left_alone(): void
    {
        /*
         * The same orphan row, from the other direction, and NOT fixed here.
         *
         * A sender whose `intake_senders` row carries no classification files a
         * request with both columns null exactly as a multi-classification
         * operator used to. It is the same defect — but it is their RECORD that
         * is misconfigured rather than their role, an administrator fixes it in
         * one click, and refusing them would take a live sender workflow
         * offline the next morning over a data problem.
         *
         * An operator serving several classifications is not misconfigured:
         * that is what the role is for, and the platform now assigns them in
         * one save. Different situation, different answer.
         *
         * This test exists so the difference is deliberate and visible. If the
         * owner decides senders should fail closed too, this is the test that
         * states the current rule and the one to change.
         */
        $senderChat = '810300';
        (new IntakeSender)->forceFill([
            'telegram_id' => $senderChat,
            'label' => 'مرسل بلا تصنيف',
            'classification_id' => null,
            'is_active' => true,
        ])->save();

        $submission = $this->newActivation($senderChat);

        $this->assertNotNull($submission, 'sender behaviour was changed by an operator fix');
        $this->assertNull($submission->classification_id);
    }

    // -- the two refusals that already existed, pinned --------------------------

    public function test_the_workflow_gated_wizard_still_refuses_an_operator_early(): void
    {
        // With the activation workflow ON, `/جديد` uses the hierarchy steps,
        // which read `intake_senders` — a table an operator deliberately has no
        // row in. It refuses at the first hierarchy step, before any request
        // exists. Pinned so removing it is a visible failure rather than a
        // silent return of the NULL/NULL row.
        config()->set('starlink_intake.activation_workflow.enabled', true);
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $this->assertNull($this->newActivation(self::CHAT));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_existing_account_commands_are_refused_while_entity_bound_is_off(): void
    {
        // All five existing-account types resolve their destination from the
        // account row, which only the entity-bound path does. `DeviceIdentifierStep`
        // refuses them plainly rather than filing something nothing authorised.
        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap(self::CHAT, 'menu:fault'));
        $bot->handle($this->message(self::CHAT, '700'));

        $this->assertStringContainsString('غير متاحة حالياً', $this->lastText());
        $this->assertSame(0, IntakeSubmission::query()->count());
    }
}
