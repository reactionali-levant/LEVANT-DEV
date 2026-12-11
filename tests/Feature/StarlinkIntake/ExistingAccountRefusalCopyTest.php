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
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeParty;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Platform\Audit\AuditEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * What an existing-account request says when it cannot be filed.
 *
 * ## The production report
 *
 * A classification supervisor ran `/fault`, typed account `500`, described the
 * problem, chose a priority, reached the review screen — which rendered
 * correctly as a fault — pressed «إرسال البلاغ ✅», and was answered:
 *
 *     ⛔ لا يمكن استخدام هذا الرمز.
 *     تأكد من الرمز (٦ خانات) من صفحة «جهتي» على المنصّة…
 *
 * It reads like `/fault` fell into Entity/Distribution-Place public-code
 * routing at the last step. **It did not, and it cannot.** Only
 * `NewActivationCommand` uses `RoutesRequestDestination`; the fault wizard has
 * no step that resolves a code and no trait that could.
 *
 * What actually happened is narrower and, for the person reading it, worse.
 * `authorizeExistingAccount()` could not resolve `500` for that supervisor —
 * unknown number, another branch's account, or an account with no destination
 * on its row, all of which deliberately look identical so the number space
 * cannot be walked. The service reported `place_unavailable`, and
 * `finalizeEntityBound()` renders **every** non-readiness error with the
 * place-code copy. So a refusal about an account number was explained as a
 * six-character code the flow never asked for, and the operator was sent to a
 * page to check something that has nothing to do with their request.
 *
 * The domain fault is that the last branch in the confirm path forgot the
 * request's destination mode. That is what these tests pin.
 *
 * The refusal itself stays uniform inside the account family — this is not an
 * existence oracle and must not become one.
 */
final class ExistingAccountRefusalCopyTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const SUPERVISOR_CHAT = '8218990679';

    private const OPERATOR_CHAT = '8218990680';

    private const SENDER_CHAT = '8218990681';

    private Classification $classification;

    private Entity $entity;

    private DistributionPlace $place;

    /** @return list<string> */
    private function sent(): array
    {
        return $this->intakeTelegramFake?->renderedTexts() ?? [];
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
        $this->entity = new Entity;
        $this->entity->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الشمال'])->save();
        $this->place = new DistributionPlace;
        $this->place->forceFill(['entity_id' => $this->entity->id, 'name' => 'مدرسة الزهور'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        $this->entity = $this->entity->fresh();
        $this->place = $this->place->fresh();

        $this->makeSupervisor();
        $this->makeOperator();
        $this->makeSender();

        // The account the actors legitimately hold — the control for every
        // refusal below.
        $this->accountAt('700', $this->entity, $this->place, $this->classification);

        $telegram = $this->fakeIntakeTelegram();
    }

    /** @return list<array{0:string}> */
    public static function initiators(): array
    {
        return [
            'classification supervisor' => [self::SUPERVISOR_CHAT],
            'operator' => [self::OPERATOR_CHAT],
            'sender' => [self::SENDER_CHAT],
        ];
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

    // -- the production report, exactly ----------------------------------------

    public function test_a_supervisor_refused_on_an_account_is_not_told_to_check_a_six_character_code(): void
    {
        // `500` exists nowhere — the same shape as the production attempt.
        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '500');

        $reply = $this->lastMessage();

        // The exact sentence from the production screenshot. `/fault` never
        // asks for a code, so naming one explains the refusal with a fact about
        // a different flow.
        $this->assertStringNotContainsString('٦ خانات', $reply, 'an account refusal was explained as a public-code problem');
        $this->assertStringNotContainsString('«جهتي»', $reply);
        // And it must actually say something about what was asked for.
        $this->assertStringContainsString('جهاز', $reply);
    }

    #[DataProvider('initiators')]
    public function test_no_initiator_is_told_about_codes_when_an_account_is_refused(string $chat): void
    {
        $this->runWizard($chat, 'fault', '500');

        $this->assertStringNotContainsString('٦ خانات', $this->lastMessage());
    }

    #[DataProvider('existingAccountTypes')]
    public function test_no_existing_account_type_is_told_about_codes_when_refused(string $type): void
    {
        $this->runWizard(self::SUPERVISOR_CHAT, $type, '500');

        $this->assertStringNotContainsString('٦ خانات', $this->lastMessage(), "{$type} explained an account refusal as a code problem");
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- the refusal is still a refusal, and still uniform ---------------------

    #[DataProvider('initiators')]
    public function test_the_control_an_account_they_hold_still_files(string $chat): void
    {
        // Without this, every assertion above is satisfied by a bot that
        // refuses everything with nicer wording.
        $submission = $this->runWizard($chat, 'fault', '700');

        $this->assertNotNull($submission, 'a legitimate account was refused');
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertSame($this->place->id, $submission->distribution_place_id);
        $this->assertSame($this->classification->id, $submission->classification_id);
    }

    public function test_an_out_of_scope_account_is_still_refused(): void
    {
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'فرع غريب'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'موقع غريب'])->save();
        $this->accountAt('900', $foreignEntity->fresh(), $foreignPlace->fresh(), $foreign);

        $this->assertNull($this->runWizard(self::SUPERVISOR_CHAT, 'fault', '900'));
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_unknown_and_out_of_scope_are_worded_identically(): void
    {
        /*
         * The refusal must not become an existence oracle. An account that does
         * not exist and one belonging to somebody else answer with the same
         * sentence — otherwise the number space can be walked from one valid
         * account.
         */
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'فرع غريب'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'موقع غريب'])->save();
        $this->accountAt('900', $foreignEntity->fresh(), $foreignPlace->fresh(), $foreign);

        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '500');
        $unknown = $this->lastMessage();

        $this->intakeTelegramFake?->reset();
        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '900');
        $outOfScope = $this->lastMessage();

        $this->assertSame($unknown, $outOfScope, 'the refusal distinguishes an unknown account from another branch\'s');
    }

    public function test_an_account_with_no_destination_reads_the_same_way(): void
    {
        /*
         * Spare stock is legal: Smart Import accepts a classification with no
         * entity and no place, because stock has no destination until a request
         * reserves it. Such an account cannot be filed against — and that is a
         * third distinct internal cause that must still produce one sentence.
         */
        $spare = (new StarlinkAccount)->forceFill(['account_number' => '800', 'type' => 'legacy']);
        $spare->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => null,
            'distribution_place_id' => null,
            'is_active' => true,
        ])->save();

        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '800');
        $spareReply = $this->lastMessage();

        $this->intakeTelegramFake?->reset();
        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '500');

        $this->assertSame($this->lastMessage(), $spareReply);
        $this->assertStringNotContainsString('٦ خانات', $spareReply);
    }

    // -- the log has to make this diagnosable ---------------------------------

    public function test_the_refusal_is_logged_with_its_destination_mode(): void
    {
        /*
         * The refusal now happens at the identifier STEP (device-identity
         * widening): the wizard resolves before anything else is collected,
         * so the machine reason lands in the step's own event. The property
         * this test guards is unchanged — every refusal leaves a precise
         * server-side reason, and none of it reaches the incident event.
         */
        $refused = [];
        $unavailable = [];
        Log::listen(function ($log) use (&$refused, &$unavailable): void {
            if ($log->message === 'intake.telegram.device_identifier_refused') {
                $refused[] = $log->context;
            }
            if ($log->message === 'intake.telegram.request_unavailable') {
                $unavailable[] = $log->context;
            }
        });

        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '500');

        $this->assertCount(1, $refused, 'an account refusal left nothing in the log');
        // An ordinary refusal is not an outage. `request_unavailable` is the
        // event monitoring may treat as an incident, and a mistyped account
        // number must never reach it or the real alert drowns.
        $this->assertSame([], $unavailable, 'a validation refusal was filed as service unavailability');

        $context = $refused[0];
        $this->assertSame('fault', $context['command']);
        $this->assertSame('wizard_identifier_step', $context['stage']);
        $this->assertSame('account_not_found', $context['resolution_reason']);
        $this->assertSame('classification_supervisor', $context['actor_type']);
        // The typed identifier is a guessed value and never a log field.
        $this->assertStringNotContainsString('500', json_encode($context, JSON_UNESCAPED_UNICODE));
    }

    // -- new activation keeps its own copy ------------------------------------

    public function test_a_new_activation_still_talks_about_codes(): void
    {
        /*
         * The other side of the same boundary. `new_activation` really does
         * route by public code, so a bad code there must still say so — a fix
         * that made every refusal talk about account numbers would just move
         * the confusion.
         */
        // A second branch, so the wizard actually asks for an Entity code. With
        // one entity and one place the routing resolves silently and there is
        // no code question to get wrong — which would make this pass without
        // testing anything.
        $second = new Entity;
        $second->forceFill(['classification_id' => $this->classification->id, 'name' => 'فرع الجنوب'])->save();
        $secondPlace = new DistributionPlace;
        $secondPlace->forceFill(['entity_id' => $second->id, 'name' => 'مدرسة النور'])->save();
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        $bot = $this->app->make(IntakeBotService::class);
        $bot->handle($this->tap(self::SUPERVISOR_CHAT, 'menu:new'));
        $bot->handle($this->message(self::SUPERVISOR_CHAT, 'M1HT12345678'));
        $this->assertStringContainsString('رمز الجهة', $this->lastMessage(), 'the entity code was never asked for');

        $bot->handle($this->message(self::SUPERVISOR_CHAT, 'ZZZZZZ'));

        $this->assertStringContainsString('٦ خانات', $this->lastMessage());
    }

    // -- the refusal predicate is reportable ----------------------------------

    public function test_a_healthy_account_at_a_deactivated_relationship_is_filed_without_its_place_and_says_which(): void
    {
        /*
         * A retired Entity–Place relationship USED to block an existing-account
         * request: the account, the Place and the actor were all healthy, the
         * relationship between the Place and the Entity had been switched off
         * through ordinary administration, and the requester was told — in the
         * one sentence every refusal shares — that the device was not among the
         * branches they may use. It was theirs.
         *
         * The owner ruled on 2026-10-20 that the Entity is the lowest mandatory
         * boundary and a Place is optional metadata. So the request is filed
         * against the account's Entity, WITHOUT the retired Place: the invalid
         * pair is never copied onto the request, the account row keeps what it
         * holds, and the estate fact the old refusal carried survives as a note
         * — on the resolution, and in the request's audit row.
         */
        $assignment = EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->entity->id)
            ->where('distribution_place_id', $this->place->id)
            ->firstOrFail();
        $assignment->forceFill(['is_active' => false])->save();

        // The account and the place are both untouched and healthy.
        $this->assertTrue($this->place->fresh()->is_active);

        $supervisor = User::query()->where('telegram_chat_id', self::SUPERVISOR_CHAT)->firstOrFail();
        $resolution = app(RequestDestinationService::class)->resolveExistingAccount($supervisor, '700');

        $this->assertTrue($resolution->isAuthorized());
        $this->assertSame(ExistingAccountResolution::AUTHORIZED, $resolution->reason);
        $this->assertSame(ExistingAccountResolution::PLACE_NOT_SELECTABLE, $resolution->placeNote);
        $this->assertNull($resolution->target->columns()['distribution_place_id']);

        $submission = $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '700');

        $this->assertNotNull($submission, 'a retired Place refused the Entity\'s own account');
        $this->assertSame($this->entity->id, $submission->entity_id);
        $this->assertSame($this->classification->id, $submission->classification_id);
        $this->assertNull($submission->distribution_place_id, 'the retired pair was copied onto the request');
        $this->assertNull($submission->distribution_place);
        // The account row is not repaired behind anybody's back.
        $this->assertSame(
            $this->place->id,
            StarlinkAccount::query()->where('account_number', '700')->value('distribution_place_id'),
        );
        $audit = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail();
        $this->assertSame(ExistingAccountResolution::PLACE_NOT_SELECTABLE, $audit->metadata['place_note'] ?? null);
    }

    public function test_each_refusal_predicate_reports_itself(): void
    {
        $supervisor = User::query()->where('telegram_chat_id', self::SUPERVISOR_CHAT)->firstOrFail();
        $destinations = app(RequestDestinationService::class);

        // Authorized — the control. Without it every code below could be
        // produced by a resolver that refuses everything.
        $this->assertSame(
            ExistingAccountResolution::AUTHORIZED,
            $destinations->resolveExistingAccount($supervisor, '700')->reason,
        );

        $this->assertSame(
            ExistingAccountResolution::NUMBER_BLANK,
            $destinations->resolveExistingAccount($supervisor, '   ')->reason,
        );

        $this->assertSame(
            ExistingAccountResolution::NOT_FOUND,
            $destinations->resolveExistingAccount($supervisor, '500')->reason,
        );

        $spare = (new StarlinkAccount)->forceFill(['account_number' => '800', 'type' => 'legacy']);
        $spare->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $this->classification->id,
            'entity_id' => null,
            'distribution_place_id' => null,
            'is_active' => true,
        ])->save();
        $this->assertSame(
            ExistingAccountResolution::WITHOUT_DESTINATION,
            $destinations->resolveExistingAccount($supervisor, '800')->reason,
        );

        // Another branch's account: in scope terms, outside the supervisor's
        // single classification grant.
        $foreign = Classification::create(['name' => 'شركة الفرات']);
        $foreignEntity = new Entity;
        $foreignEntity->forceFill(['classification_id' => $foreign->id, 'name' => 'فرع غريب'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreignEntity->id, 'name' => 'موقع غريب'])->save();
        $this->accountAt('900', $foreignEntity->fresh(), $foreignPlace->fresh(), $foreign);
        $this->assertSame(
            ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE,
            $destinations->resolveExistingAccount($supervisor, '900')->reason,
        );
    }

    public function test_the_reason_never_reaches_telegram(): void
    {
        // Every predicate above is a fact about the estate. The caller gets one
        // sentence, and it must not carry any of them.
        $this->runWizard(self::SUPERVISOR_CHAT, 'fault', '500');
        $reply = $this->lastMessage();

        foreach ([
            ExistingAccountResolution::NOT_FOUND,
            ExistingAccountResolution::WITHOUT_DESTINATION,
            ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE,
            ExistingAccountResolution::PLACE_NOT_SELECTABLE,
            ExistingAccountResolution::CLASSIFICATION_INCONSISTENT,
        ] as $reason) {
            $this->assertStringNotContainsString($reason, $reply);
        }
        $this->assertStringNotContainsString('شركة الشام', $reply);
        $this->assertStringNotContainsString('فرع الشمال', $reply);
    }

    public function test_the_authorize_wrapper_agrees_with_the_resolution(): void
    {
        /*
         * The two views must never disagree. `authorizeExistingAccount()` is
         * `resolveExistingAccount()` with the reason discarded — asserted here
         * so a future edit cannot quietly give them separate logic, which is
         * the shape where the permissive one becomes a hole.
         */
        $supervisor = User::query()->where('telegram_chat_id', self::SUPERVISOR_CHAT)->firstOrFail();
        $destinations = app(RequestDestinationService::class);

        foreach (['700', '500', '   '] as $number) {
            $wrapper = $destinations->authorizeExistingAccount($supervisor, $number);
            $resolution = $destinations->resolveExistingAccount($supervisor, $number);

            $this->assertSame($wrapper === null, ! $resolution->isAuthorized(), "disagreement on {$number}");
        }
    }

    // -- a future request type cannot inherit code routing by accident --------

    public function test_every_registered_command_declares_a_destination_mode(): void
    {
        /*
         * The registry is the single authority the confirm path now reads to
         * decide how a refusal is worded, and `SenderRequestSubmissionService`
         * reads it to decide whether an account or a code selects the
         * destination. A command with no mode would reach both with a null.
         */
        $registry = app(CommandRegistry::class);

        foreach ($registry->keys() as $key) {
            $this->assertNotNull(
                $registry->destinationModeFor($key),
                "{$key} is registered with no destination mode",
            );
        }
    }

    public function test_an_unknown_request_type_does_not_default_to_code_routing(): void
    {
        /*
         * The dangerous shape is `else => new_destination`: a request type
         * nobody classified quietly inheriting public-code routing, which is
         * the permissive direction. It must be refused instead.
         */
        $registry = app(CommandRegistry::class);

        $this->assertNull($registry->destinationModeFor('some_future_request'));
        $this->assertFalse($registry->requiresDestinationRouting('some_future_request'));
        $this->assertFalse($registry->isAccountScoped('some_future_request'));

        $identity = app(RequestInitiatorResolver::class)->fromTelegramChat(self::SUPERVISOR_CHAT)['identity'];
        $this->assertNotNull($identity);

        $result = app(SenderRequestSubmissionService::class)->submit(
            $identity,
            'some_future_request',
            ['identifier_type' => 'account_number', 'identifier_value' => '700'],
            null,
            null,
            SenderRequestSubmissionService::SOURCE_TELEGRAM,
        );

        $this->assertNull($result['submission']);
        $this->assertSame(SenderRequestSubmissionService::ERR_INVALID_TYPE, $result['error']);
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // -- helpers ---------------------------------------------------------------

    private function runWizard(string $chat, string $type, string $number): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = $this->app->make(IntakeBotService::class);

        $bot->handle($this->tap($chat, 'menu:'.self::MENU[$type]));
        $bot->handle($this->message($chat, $number));
        /*
         * The identifier step resolves (device-identity widening), so a
         * refused identifier keeps the conversation at ask_identifier and the
         * refusal copy IS the last message. Stopping here keeps every
         * assertion below reading the refusal rather than the generic
         * fall-through the remaining taps would produce.
         */
        if (IntakeConversation::query()->where('telegram_id', $chat)->value('step') === 'ask_identifier') {
            return null;
        }
        foreach (self::ANSWERS[$type] as $answer) {
            $bot->handle(str_starts_with($answer, 'rq:')
                ? $this->tap($chat, $answer)
                : $this->message($chat, $answer));
        }
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    private const MENU = [
        'fault' => 'fault',
        'password_change' => 'password',
        'device_stop' => 'stop',
        'device_temporary_stop' => 'tempstop',
        'stopped_device_reactivation' => 'reactivate',
    ];

    private const ANSWERS = [
        'fault' => ['تجربة', 'rq:priority:critical'],
        'password_change' => ['rq:priority:normal'],
        'device_stop' => ['انتهى العقد'],
        'device_temporary_stop' => ['إجازة صيفية'],
        'stopped_device_reactivation' => [],
    ];

    private function accountAt(string $number, Entity $entity, DistributionPlace $place, Classification $classification): void
    {
        $account = (new StarlinkAccount)->forceFill(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Standard,
            'classification_id' => $classification->id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
        ])->save();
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

    private function makeOperator(): void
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
            'scope_key' => 'e:'.$this->entity->id,
            'entity_id' => $this->entity->id,
            'granted_at' => now(),
        ])->save();
        (new IntakeSender)->forceFill([
            'user_id' => $user->id,
            'classification_id' => $this->classification->id,
            'entity_id' => $this->entity->id,
            'telegram_id' => self::SENDER_CHAT,
            'label' => 'المرسل',
            'is_active' => true,
        ])->save();
    }

    private function lastMessage(): string
    {
        $all = $this->sent();

        return $all === [] ? '' : (string) end($all);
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
