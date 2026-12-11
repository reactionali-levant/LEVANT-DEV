<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Enums\DeviceType;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeBotAdmin;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeOperationalAlertDelivery;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundReadinessService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * An operator files requests, and what happens when the estate is unhealthy.
 *
 * ## What went wrong in production
 *
 * An operator — a real one, correctly assigned, filing «بلاغ عطل» against an
 * account inside their own classification — was refused with "خدمة الطلبات غير
 * متاحة حالياً لأسباب فنية". Nothing was wrong with them or their request.
 *
 * `EntityBoundReadinessService` is an **estate-wide** gate, and it was applied
 * to every request type. One half-provisioned `intake_senders` row — no linked
 * user, no entity, belonging to nobody in this story — made `report()['ready']`
 * false, and that single row refused every request from everybody.
 *
 * It should never have covered this request at all. Readiness exists so nobody
 * routes by a Distribution Place code while codes might be missing or
 * duplicated. An existing-account request resolves no code: the operational
 * number selects the account and the hierarchy is read off its row. There was
 * no guarantee to lose, so the gate is now scoped to the types that route.
 *
 * ## And then it happened again, one dimension over
 *
 * Narrowing by *type* left the gate estate-wide over the type that survived.
 * Twelve Entities with no Distribution Place — none of them anybody's
 * destination that day — refused a New Activation for a branch that had an
 * active assignment, an active place and a public code. An Entity is created
 * active and placeless, so creating one turned New Activation off for the whole
 * estate until somebody assigned it a place.
 *
 * The gate is now scoped by *destination* as well: a request is judged against
 * the branch it names, live and uncached. The tests below moved with it — where
 * they used to break an unrelated sender row and assert a code-routed refusal,
 * they now break the branch the request is actually for, and a new test asserts
 * that the unrelated break no longer refuses anything.
 *
 * ## And the message was not true
 *
 * "تم إبلاغ المسؤول" — the administrator has been notified. Five call sites
 * emitted that sentence and not one of them raised an alert of any kind, so the
 * estate stayed broken while everybody refused believed it was already being
 * looked at. The claim is now made only by a caller holding a delivery result.
 */
final class OperatorIntakeReadinessTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const OPERATOR_CHAT = '7584854472';

    private const SUPERVISOR_CHAT = '7584854473';

    private const SENDER_CHAT = '7584854474';

    private const ADMIN_CHAT = '7584854475';

    private Classification $classification;

    private Entity $north;

    private Entity $south;

    private DistributionPlace $northPlace;

    private User $operatorUser;

    /** @return list<array{0:string,1:string}> */
    private function sent(): array
    {
        return $this->intakeTelegramFake?->renderedPairs() ?? [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entityNamed($this->classification, 'فرع الشمال');
        $this->south = $this->entityNamed($this->classification, 'فرع الجنوب');
        $this->northPlace = $this->placeNamed($this->north, 'مدرسة الزهور');
        $this->placeNamed($this->north, 'مخزن الشمال');
        $this->placeNamed($this->south, 'مدرسة النور');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->northPlace = $this->northPlace->fresh();

        $this->operatorUser = $this->makeOperator();
        $this->makeSupervisor();
        $this->makeSender();

        $this->accountNumbered('M723', $this->north, $this->northPlace, $this->classification);

        $telegram = $this->fakeIntakeTelegram();
    }

    // -- 1..5, 13: the operator files ------------------------------------------

    public function test_an_operator_needs_no_intake_sender_row(): void
    {
        // The premise of the whole operator route. If a fixture ever grew one,
        // every test below would pass for the wrong reason.
        $this->assertSame(0, IntakeSender::query()->where('telegram_id', self::OPERATOR_CHAT)->count());
        $this->assertNull(app(RequestInitiatorResolver::class)
            ->fromTelegramChat(self::OPERATOR_CHAT)['identity']?->sender);
    }

    public function test_an_operator_can_start_a_request(): void
    {
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'menu:fault'));

        $this->assertStringContainsString('رقم الجهاز', $this->lastMessage());
    }

    /** @return list<array{0:string}> */
    public static function existingAccountTypes(): array
    {
        return [
            ['fault'],
            ['password_change'],
            ['device_stop'],
            ['device_temporary_stop'],
            ['stopped_device_reactivation'],
        ];
    }

    #[DataProvider('existingAccountTypes')]
    public function test_an_operator_files_every_existing_account_type(string $type): void
    {
        $submission = $this->runWizard(self::OPERATOR_CHAT, $type, 'M723');

        $this->assertNotNull($submission, "{$type} was refused for a correctly configured operator");
        // Account-derived, not initiator-derived. An operator may hold several
        // classifications, so "theirs" is not a single answer.
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
        $this->assertSame($this->operatorUser->id, $submission->created_by_user_id);
    }

    public function test_an_operator_new_activation_routes_by_authorized_codes(): void
    {
        $submission = $this->runNewActivation(
            self::OPERATOR_CHAT,
            (string) $this->south->public_code,
            (string) DistributionPlace::query()->where('entity_id', $this->south->id)->firstOrFail()->public_code,
        );

        $this->assertNotNull($submission, 'the operator could not file a new activation');
        $this->assertSame($this->south->id, $submission->entity_id);
    }

    // -- 6, 14: it still fails closed ------------------------------------------

    public function test_an_account_outside_the_operator_classification_is_refused(): void
    {
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = $this->entityNamed($foreign, 'فرع غريب');
        $foreignPlace = $this->placeNamed($foreignEntity, 'موقع غريب');
        $this->accountNumbered('M999', $foreignEntity, $foreignPlace, $foreign);

        $this->assertNull($this->runWizard(self::OPERATOR_CHAT, 'fault', 'M999'));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_an_unhealthy_estate_still_refuses_an_account_outside_scope(): void
    {
        /*
         * The test that guards the fix itself.
         *
         * Narrowing the readiness gate means an existing-account request now
         * proceeds on an estate that used to stop it. If that had also skipped
         * the per-request authorisation, this hotfix would have turned a
         * configuration fault into an authorisation hole — and every other test
         * here would still have passed.
         */
        $this->breakTheEstate();
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = $this->entityNamed($foreign, 'فرع غريب');
        $foreignPlace = $this->placeNamed($foreignEntity, 'موقع غريب');
        $this->accountNumbered('M999', $foreignEntity, $foreignPlace, $foreign);

        $this->assertFalse(app(EntityBoundReadinessService::class)->report()['ready'], 'the estate was meant to be unhealthy');

        // The control: their own account files on the same unhealthy estate, so
        // the refusal below is the scope rule and not the estate.
        $this->assertNotNull($this->runWizard(self::OPERATOR_CHAT, 'fault', 'M723'));
        $this->assertNull($this->runWizard(self::OPERATOR_CHAT, 'fault', 'M999'));
        $this->assertSame(1, IntakeSubmission::query()->count());
    }

    public function test_an_operator_with_no_assigned_classification_is_refused(): void
    {
        IntakeOperator::query()->where('telegram_id', self::OPERATOR_CHAT)
            ->firstOrFail()->assignedClassifications()->detach();

        $this->assertNull($this->runWizard(self::OPERATOR_CHAT, 'fault', 'M723'));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- the production defect, directly ---------------------------------------

    #[DataProvider('existingAccountTypes')]
    public function test_an_unhealthy_estate_does_not_block_an_existing_account_request(string $type): void
    {
        // Exactly the production shape: one broken sender row, belonging to
        // nobody in this request, refusing everybody's requests.
        $this->breakTheEstate();

        $submission = $this->runWizard(self::OPERATOR_CHAT, $type, 'M723');

        $this->assertNotNull($submission, "{$type} was refused because an unrelated sender row is broken");
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    public function test_a_broken_branch_elsewhere_does_not_block_a_code_routed_request(): void
    {
        /*
         * The second production defect, directly.
         *
         * Two unrelated things are wrong with the estate — a half-provisioned
         * sender row and an Entity with no Distribution Place — and neither of
         * them is this request's destination. The estate audit fails on both,
         * and the request goes through, because the branch it names is
         * healthy.
         */
        $this->breakTheEstate();
        $this->entityNamed($this->classification, 'فرع بلا مكان');

        $this->assertFalse(
            app(EntityBoundReadinessService::class)->report()['ready'],
            'the estate audit was meant to fail — otherwise this test proves nothing',
        );

        $submission = $this->runNewActivation(
            self::OPERATOR_CHAT,
            (string) $this->south->public_code,
            (string) DistributionPlace::query()->where('entity_id', $this->south->id)->firstOrFail()->public_code,
        );

        $this->assertNotNull($submission, 'a healthy branch was refused because another branch is incomplete');
        $this->assertSame($this->south->id, $submission->entity_id);
    }

    public function test_a_destination_that_stops_being_routable_is_refused_before_the_write(): void
    {
        /*
         * The other half, and the reason this is a narrowing rather than a
         * removal. A new activation picks its destination by public code, and
         * the branch it picked has to still be routable when the row is
         * written — a Telegram exchange spans minutes, and the last tap is not
         * the moment the estate was read.
         *
         * The wizard refuses a branch that is already broken at the step that
         * offers its places; this closes the window after that step.
         */
        $submission = $this->runNewActivationRacingTheDestination();

        $this->assertNull($submission, 'a request was filed against a branch with nowhere to deliver to');
        $this->assertStringContainsString('غير متاحة حالياً لأسباب فنية', $this->lastMessage());
    }

    /**
     * The same race with only the Place retired is not an estate fault any more
     * (owner, 2026-10-20: a Place is optional metadata, the Entity is the
     * boundary).
     *
     * The Place the operator chose is refused — as that Place, in the words a
     * refused code gets — and nobody is told the service is down or paged:
     * the branch itself is healthy. And it stays usable: started again, the
     * request routes to the branch alone and is filed with no Place.
     */
    public function test_a_retired_place_alone_is_refused_as_that_place_and_alerts_nobody(): void
    {
        $this->makeAlertableAdmin();
        $confirm = $this->newActivationConfirmUpdate();
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->south->id)
            ->update(['is_active' => false]);

        $this->app->make(IntakeBotService::class)->handle($confirm);

        $this->assertSame(0, IntakeSubmission::query()->count(), 'filed against a Place that was retired');
        $this->assertSame(0, IntakeOperationalAlertDelivery::query()->count(), 'an administrator was paged for a retired Place');
        $this->assertStringNotContainsString('لأسباب فنية', $this->lastMessageTo(self::OPERATOR_CHAT));
        $this->assertSame(
            app(IntakeMessageCatalog::class)->placeCodeUnavailable(),
            $this->lastMessageTo(self::OPERATOR_CHAT),
        );

        $this->forgetChatThrottle();
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'menu:new'));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'M1HT12345678'));
        $bot->handle($this->message(self::OPERATOR_CHAT, (string) $this->south->public_code));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'Ahmad Ali'));
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'rq:priority:normal'));
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'nt:skip'));
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'rv:send'));

        $submission = IntakeSubmission::query()->firstOrFail();
        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertNull($submission->distribution_place_id);
        $this->assertNull($submission->distribution_place);
    }

    // -- 8, 9, 10, 11: the alert, and telling the truth about it ---------------

    public function test_no_admin_notification_is_claimed_when_nobody_could_be_alerted(): void
    {
        // No bot admin has `can_receive_operational_alerts` — the column
        // defaults to false, so this is what an estate that never configured
        // alerting looks like.
        $this->runNewActivationRacingTheDestination();

        $reply = $this->lastMessage();
        $this->assertStringContainsString('غير متاحة حالياً لأسباب فنية', $reply);
        $this->assertStringContainsString('تواصل مع المسؤول', $reply);
        $this->assertStringNotContainsString('تم إبلاغ المسؤول', $reply);
        $this->assertSame(0, IntakeOperationalAlertDelivery::query()->count());
    }

    public function test_an_administrator_is_actually_alerted_and_then_the_claim_is_made(): void
    {
        $admin = $this->makeAlertableAdmin();

        $this->runNewActivationRacingTheDestination();

        // Persisted through the existing mechanism, not a new one.
        $delivery = IntakeOperationalAlertDelivery::query()->firstOrFail();
        $this->assertSame('rollout_readiness_blocker', $delivery->alert_type);
        $this->assertSame('sent', $delivery->status);
        $this->assertSame($admin->id, $delivery->bot_admin_id);

        // The admin got a message naming the technical category.
        $toAdmin = $this->messagesTo(self::ADMIN_CHAT);
        $this->assertNotEmpty($toAdmin, 'no administrator was messaged');
        $this->assertStringContainsString('تنبيه تشغيلي', $toAdmin[0]);
        $this->assertStringContainsString('entity_without_public_code', $toAdmin[0]);
        // A retired Place is not a branch fault (owner, 2026-10-20) and is
        // never what an administrator is paged about.
        $this->assertStringNotContainsString('entity_without_selectable_place', $toAdmin[0]);
        // Request content never travels with an operational alert.
        $this->assertStringNotContainsString('Ahmad Ali', $toAdmin[0]);

        // And only now is the claim true.
        $this->assertStringContainsString('تم إبلاغ المسؤول', $this->lastMessageTo(self::OPERATOR_CHAT));
    }

    public function test_a_standing_fault_alerts_once_and_keeps_telling_the_truth(): void
    {
        $this->makeAlertableAdmin();

        $this->runNewActivationRacingTheDestination();
        // Two full wizards from one chat exceed the per-chat throttle, which is
        // real behaviour and not what this test is about.
        $this->forgetChatThrottle();
        $this->runNewActivationRacingTheDestination();

        // One delivery for one standing condition — a refusal is not a reason
        // to message an administrator again about something they already know.
        $this->assertSame(1, IntakeOperationalAlertDelivery::query()->count());
        // The claim stays true on the second refusal: they were told.
        $this->assertStringContainsString('تم إبلاغ المسؤول', $this->lastMessageTo(self::OPERATOR_CHAT));
    }

    public function test_a_failing_alert_delivery_neither_lies_nor_breaks_the_update(): void
    {
        $this->makeAlertableAdmin();

        $confirm = $this->newActivationConfirmUpdate();
        $this->breakTheDestination();

        // Telegram refuses the admin message; the requester's own messages
        // still go through.
        $telegram = $this->fakeIntakeTelegram();
        $telegram->failSendsWhen(fn (string $chat): bool => $chat === self::ADMIN_CHAT);

        $this->app->make(IntakeBotService::class)->handle($confirm);

        $this->assertSame('failed', IntakeOperationalAlertDelivery::query()->firstOrFail()->status);
        $reply = $this->lastMessageTo(self::OPERATOR_CHAT);
        $this->assertStringContainsString('تواصل مع المسؤول', $reply);
        $this->assertStringNotContainsString('تم إبلاغ المسؤول', $reply, 'claimed a notification that failed to send');
    }

    public function test_an_alert_that_throws_does_not_break_the_webhook(): void
    {
        $this->makeAlertableAdmin();

        $confirm = $this->newActivationConfirmUpdate();
        $this->breakTheDestination();

        $telegram = $this->fakeIntakeTelegram();
        $telegram->throwOnSendWhen(fn (string $chat): bool => $chat === self::ADMIN_CHAT);

        $response = $this->postJson('/api/starlink-intake/telegram/webhook', $confirm, [
            'X-Telegram-Bot-Api-Secret-Token' => (string) config('starlink_intake.webhook_secret'),
        ]);

        // A 5xx is a Telegram retry, and a retry replays the same update.
        $response->assertOk()->assertJson(['ok' => true]);
    }

    // -- 7: the reason is logged ------------------------------------------------

    public function test_the_refusal_is_logged_with_a_deterministic_reason(): void
    {
        $captured = [];
        Log::listen(function ($log) use (&$captured): void {
            if ($log->message === 'intake.telegram.request_unavailable') {
                $captured[] = $log->context;
            }
        });

        $this->runNewActivationRacingTheDestination();

        $this->assertCount(1, $captured, 'the refusal left nothing in the log to diagnose');
        $context = $captured[0];
        $this->assertSame('operator', $context['actor_type']);
        $this->assertSame('new_activation', $context['command']);
        $this->assertSame('submission_readiness', $context['stage']);
        $this->assertSame('entity_bound_not_ready', $context['reason_code']);
        $this->assertFalse($context['alert_queued']);
        $this->assertNotNull($context['update_id']);
        // Never the customer's words.
        $this->assertStringNotContainsString('Ahmad Ali', json_encode($context, JSON_UNESCAPED_UNICODE));
    }

    public function test_the_disabled_gate_is_logged_as_its_own_reason(): void
    {
        // A switched-off service and an unhealthy estate produce the same
        // sentence to the user and must not produce the same line in the log —
        // that ambiguity is what made the production report unreadable.
        config()->set('starlink_intake.entity_bound.enabled', false);

        $captured = [];
        Log::listen(function ($log) use (&$captured): void {
            if ($log->message === 'intake.telegram.request_unavailable') {
                $captured[] = $log->context;
            }
        });

        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'menu:fault'));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'M723'));

        $this->assertCount(1, $captured);
        $this->assertSame('entity_bound_disabled', $captured[0]['reason_code']);
        $this->assertSame('wizard_step', $captured[0]['stage']);
    }

    // -- 12: the other two initiators are untouched -----------------------------

    public function test_a_supervisor_still_files_an_existing_account_request(): void
    {
        $submission = $this->runWizard(self::SUPERVISOR_CHAT, 'fault', 'M723');

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    public function test_a_sender_still_files_an_existing_account_request(): void
    {
        $submission = $this->runWizard(self::SENDER_CHAT, 'fault', 'M723');

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    public function test_the_unavailable_copy_lives_in_the_catalog_and_only_one_form_claims_a_notification(): void
    {
        $catalog = app(IntakeMessageCatalog::class);

        $this->assertStringNotContainsString('تم إبلاغ المسؤول', $catalog->entityBoundNotReady());
        $this->assertStringContainsString('تواصل مع المسؤول', $catalog->entityBoundNotReady());
        $this->assertStringContainsString('تم إبلاغ المسؤول', $catalog->entityBoundNotReadyAdminNotified());
    }

    // -- fixtures ---------------------------------------------------------------

    private function forgetChatThrottle(): void
    {
        Cache::flush();
    }

    /** One half-provisioned sender row: the production estate, minimally. */
    /**
     * Something is wrong with the estate, and none of it is this request.
     *
     * A half-provisioned sender row: no linked user, no entity, belonging to
     * nobody in this story. It fails the estate audit, and after this change it
     * refuses nothing.
     */
    private function breakTheEstate(): void
    {
        (new IntakeSender)->forceFill([
            'user_id' => null,
            'classification_id' => $this->classification->id,
            'entity_id' => null,
            'telegram_id' => '5550001',
            'label' => 'مرسل قديم',
            'is_active' => true,
        ])->save();
    }

    /**
     * The branch a new activation here is filed against, broken under the
     * operator between the last tap and the write.
     *
     * Two things, and since 2026-10-20 both are needed. The Place the operator
     * chose is retired, which refuses the destination they named; the branch
     * loses its public code, which is the branch fault that turns that refusal
     * into "temporarily unavailable" and an administrator's alert. A retired
     * Place alone is not a branch fault any more — a Place is optional
     * metadata — and is refused as that Place, alerting nobody
     * (`test_a_retired_place_alone_is_refused_as_that_place_and_alerts_nobody`).
     *
     * The assignment is deactivated rather than deleted, because that is what
     * an operator actually does and because `entity_distribution_place_assignments`
     * is the business truth about where a Place may be used — a live Place with
     * a retired relationship is exactly the case a `distribution_places.entity_id`
     * read would get wrong.
     */
    private function breakTheDestination(): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->south->id)
            ->update(['is_active' => false]);
        Entity::query()->whereKey($this->south->id)->update(['public_code' => null]);
    }

    /**
     * A wizard whose destination is fine until the moment before the write.
     *
     * Run to the confirm button against a healthy branch, then break that
     * branch, then confirm. This is the only shape that reaches the submission
     * check over Telegram: a branch already broken is refused earlier, at the
     * step that would have offered its places, which is the individual refusal
     * the routing flow has always done.
     */
    private function runNewActivationRacingTheDestination(): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');

        // Healed first, so calling this twice reproduces the same race twice.
        // Without it the second wizard is refused at its routing step by the
        // break the first one left behind, and a test about two refusals of the
        // same condition would be measuring two different things.
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->south->id)
            ->update(['is_active' => true]);
        Entity::query()->whereKey($this->south->id)->update(['public_code' => $this->south->public_code]);

        $confirm = $this->newActivationConfirmUpdate();

        $this->breakTheDestination();

        $this->app->make(IntakeBotService::class)->handle($confirm);

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function makeAlertableAdmin(): IntakeBotAdmin
    {
        $admin = IntakeBotAdmin::create([
            'telegram_id' => self::ADMIN_CHAT,
            'name' => 'المسؤول',
            'is_active' => true,
        ]);
        $admin->forceFill(['can_receive_operational_alerts' => true])->save();

        return $admin->fresh();
    }

    private function southPlaceCode(): string
    {
        return (string) DistributionPlace::query()->where('entity_id', $this->south->id)->firstOrFail()->public_code;
    }

    private function runWizard(string $chat, string $type, string $number): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap($chat, 'menu:'.self::MENU[$type]));
        $bot->handle($this->message($chat, $number));
        foreach (self::ANSWERS[$type] as $answer) {
            $bot->handle(str_starts_with($answer, 'rq:')
                ? $this->tap($chat, $answer)
                : $this->message($chat, $answer));
        }
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private function runNewActivation(string $chat, string $entityCode, string $placeCode): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap($chat, 'menu:new'));
        $bot->handle($this->message($chat, 'M1HT12345678'));
        $bot->handle($this->message($chat, $entityCode));
        $bot->handle($this->message($chat, $placeCode));
        $bot->handle($this->message($chat, 'Ahmad Ali'));
        $bot->handle($this->message($chat, 'ميني'));
        $bot->handle($this->tap($chat, 'rq:priority:normal'));
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** @return array<string,mixed> */
    private function newActivationConfirmUpdate(): array
    {
        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'menu:new'));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'M1HT12345678'));
        $bot->handle($this->message(self::OPERATOR_CHAT, (string) $this->south->public_code));
        $bot->handle($this->message(self::OPERATOR_CHAT, $this->southPlaceCode()));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'Ahmad Ali'));
        $bot->handle($this->message(self::OPERATOR_CHAT, 'ميني'));
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'rq:priority:normal'));
        $bot->handle($this->tap(self::OPERATOR_CHAT, 'nt:skip'));

        return $this->tap(self::OPERATOR_CHAT, 'rv:send');
    }

    private const MENU = [
        'fault' => 'fault',
        'password_change' => 'password',
        'device_stop' => 'stop',
        'device_temporary_stop' => 'tempstop',
        'stopped_device_reactivation' => 'reactivate',
    ];

    private const ANSWERS = [
        'fault' => ['لا يوجد اتصال منذ الصباح', 'rq:priority:urgent'],
        'password_change' => ['rq:priority:normal'],
        'device_stop' => ['انتهى العقد'],
        'device_temporary_stop' => ['إجازة صيفية'],
        'stopped_device_reactivation' => [],
    ];

    private function makeOperator(): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => self::OPERATOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => self::OPERATOR_CHAT,
            'is_active' => true,
        ]);
        $operator->assignedClassifications()->attach($this->classification->id);

        // The production actor was also a bot admin. Kept, because it is the
        // reported shape — and because an admin flag must not by itself confer
        // alert delivery, which `makeAlertableAdmin()` sets separately.
        IntakeBotAdmin::create([
            'telegram_id' => self::OPERATOR_CHAT,
            'name' => 'المشغل',
            'is_active' => true,
        ]);

        return $user->fresh();
    }

    private function makeSupervisor(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_CLASSIFICATION_SUPERVISOR,
            'telegram_chat_id' => self::SUPERVISOR_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'c:'.$this->classification->id,
            'classification_id' => $this->classification->id,
            'granted_at' => now(),
        ])->save();

        $party = IntakeParty::create(['name' => 'شركة الشام']);
        $party->forceFill(['classification_id' => $this->classification->id])->save();
        $row = IntakePartySupervisor::create([
            'intake_party_id' => $party->id,
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR_CHAT,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $user->id])->save();
    }

    private function makeSender(): void
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::SENDER_CHAT,
            'telegram_linked_at' => now(),
        ])->save();
        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id,
            'scope_key' => 'e:'.$this->north->id,
            'entity_id' => $this->north->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id,
            'telegram_id' => self::SENDER_CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();
    }

    private function accountNumbered(string $number, Entity $entity, DistributionPlace $place, Classification $classification): void
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
    }

    private function entityNamed(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeNamed(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function lastMessage(): string
    {
        $all = $this->sent();

        return $all === [] ? '' : (string) end($all)[1];
    }

    private function lastMessageTo(string $chat): string
    {
        $matching = $this->messagesTo($chat);

        return $matching === [] ? '' : (string) end($matching);
    }

    /** @return list<string> */
    private function messagesTo(string $chat): array
    {
        return array_values(array_map(
            static fn (array $row): string => $row[1],
            array_filter($this->sent(), static fn (array $row): bool => $row[0] === $chat),
        ));
    }

    /** @return array<string,mixed> */
    private function message(string $chat, string $text): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'message' => [
                'message_id' => random_int(1, 999999),
                'chat' => ['id' => (int) $chat, 'type' => 'private'],
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'text' => $text,
            ],
        ];
    }

    /** @return array<string,mixed> */
    private function tap(string $chat, string $data): array
    {
        return [
            'update_id' => random_int(1, 999999),
            'callback_query' => [
                'id' => (string) random_int(1, 999999),
                'from' => ['id' => (int) $chat, 'is_bot' => false],
                'message' => [
                    'message_id' => $this->customerCallbackMessageId((string) $chat),
                    'chat' => ['id' => (int) $chat, 'type' => 'private'],
                ],
                'data' => $this->customerCallback((string) $chat, $data),
            ],
        ];
    }
}
