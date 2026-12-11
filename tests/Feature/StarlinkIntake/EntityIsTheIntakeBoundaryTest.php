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
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeBotSetting;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowService;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * The Entity is the lowest mandatory Intake authorisation boundary; a
 * Distribution Place («الجهة الفرعية») is optional metadata (owner, 2026-10-20).
 *
 * ## The production symptom
 *
 * A Sender holding an Entity asked to stop a device of that Entity and was told
 * the device was not among the branches they may use. The device was theirs:
 * its row had no Place, or a Place whose assignment to the Entity had been
 * retired, and the destination rule demanded a live `(Entity, Place)` pair.
 *
 * ## What this file pins
 *
 * - An existing account is the requester's by its Entity alone. A missing Place
 *   files with none; a stale one (inactive Place, retired assignment, a Place
 *   assigned only to another Entity) is LEFT OFF the request — never copied —
 *   the account row is untouched, and the audit row says why.
 * - A foreign Entity stays refused, whatever Place its account names — a Place
 *   can neither widen nor move the authority.
 * - New Activation files, is approved and completes with no Place. A Place that
 *   IS named is still held to a live pair with the Entity.
 * - A branch with several Places offers «بدون جهة فرعية»; a branch with one
 *   still takes it without asking.
 * - The platform's own Place-level account grants are not touched: a person
 *   granted one Place sees that Place's accounts and nothing else of its
 *   Entity, and a Place grant still makes nobody a requester.
 *
 * Each refusal is paired with a control that succeeds, so a blanket refusal
 * cannot read as the rule working.
 */
final class EntityIsTheIntakeBoundaryTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const SENDER = '850100';

    private const SUPERVISOR = '850200';

    private const SERIAL = 'M1HT12345678';

    private Classification $classification;

    /** Two live Places, plus a retired assignment and an inactive Place. */
    private Entity $north;

    /** No Place at all. */
    private Entity $south;

    /** Exactly one live Place. */
    private Entity $east;

    private Entity $foreign;

    private DistributionPlace $northPlace;

    private DistributionPlace $northSecondPlace;

    private DistributionPlace $northRetiredPlace;

    private DistributionPlace $northInactivePlace;

    private DistributionPlace $eastPlace;

    private DistributionPlace $foreignPlace;

    private User $senderUser;

    private User $supervisorUser;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        (new IntakeBotSetting)->forceFill([
            'id' => IntakeBotSetting::SINGLETON_ID,
            'activation_group_chat_id' => '-1001',
            'activation_group_topic_id' => 10,
            'billing_group_chat_id' => '-1002',
            'billing_group_topic_id' => 20,
        ])->save();

        $this->classification = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entity($this->classification, 'فرع الشمال');
        $this->south = $this->entity($this->classification, 'فرع الجنوب');
        $this->east = $this->entity($this->classification, 'فرع الشرق');
        $foreignClassification = Classification::create(['name' => 'شركة الفرات']);
        $this->foreign = $this->entity($foreignClassification, 'فرع غريب');

        $this->northPlace = $this->place($this->north, 'مدرسة الزهور');
        $this->northSecondPlace = $this->place($this->north, 'مخزن الشمال');
        $this->northRetiredPlace = $this->place($this->north, 'مكان سابق');
        $this->northInactivePlace = $this->place($this->north, 'مكان معطّل');
        $this->eastPlace = $this->place($this->east, 'مركز الشرق');
        $this->foreignPlace = $this->place($this->foreign, 'مركز الفرات');
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->north->id)
            ->where('distribution_place_id', $this->northRetiredPlace->id)
            ->update(['is_active' => false]);
        $this->northInactivePlace->forceFill(['is_active' => false])->save();

        foreach (['north', 'south', 'east', 'foreign', 'northPlace', 'northSecondPlace', 'northRetiredPlace', 'northInactivePlace', 'eastPlace', 'foreignPlace'] as $property) {
            $this->{$property} = $this->{$property}->fresh();
        }

        $this->senderUser = $this->user(User::ROLE_SENDER, self::SENDER, ['entity_id' => $this->north->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER, 'label' => 'مرسل الشمال', 'classification_id' => $this->classification->id,
            'entity_id' => $this->north->id, 'user_id' => $this->senderUser->id, 'is_active' => true,
        ])->save();

        $this->supervisorUser = $this->user(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR, ['classification_id' => $this->classification->id]);
        $row = IntakePartySupervisor::create([
            'classification_id' => $this->classification->id,
            'name' => 'المشرف',
            'telegram_id' => self::SUPERVISOR,
            'is_active' => true,
        ]);
        $row->forceFill(['user_id' => $this->supervisorUser->id])->save();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- existing accounts: the Entity decides ---------------------------------------------

    /** @return array<string,array{0:string}> */
    public static function existingAccountTypes(): array
    {
        return [
            'fault' => ['fault'],
            'password' => ['password_change'],
            'stop' => ['device_stop'],
            'temporary stop' => ['device_temporary_stop'],
            'reactivation' => ['stopped_device_reactivation'],
        ];
    }

    #[DataProvider('existingAccountTypes')]
    public function test_an_account_with_no_place_is_filed_against_its_entity(string $type): void
    {
        $this->account('M100', $this->north, null);

        $result = $this->fileExisting($this->senderUser, $type, 'M100');

        $this->assertNull($result['error'], "{$type} was refused for an account with no Place");
        $this->assertSame($this->north->id, $result['submission']->entity_id);
        $this->assertSame($this->classification->id, $result['submission']->classification_id);
        $this->assertNull($result['submission']->distribution_place_id);
        $this->assertNull($result['submission']->distribution_place);
    }

    /** @return array<string,array{0:string}> */
    public static function stalePlaces(): array
    {
        return [
            'a retired assignment' => ['northRetiredPlace'],
            'an inactive place' => ['northInactivePlace'],
            'another entity\'s place' => ['foreignPlace'],
        ];
    }

    #[DataProvider('stalePlaces')]
    public function test_a_stale_place_is_left_off_the_request_and_the_account_is_untouched(string $stale): void
    {
        $place = $this->{$stale};
        $account = $this->account('M200', $this->north, $place);

        $resolution = app(RequestDestinationService::class)->resolveExistingAccount($this->senderUser, 'M200');
        $this->assertTrue($resolution->isAuthorized(), 'a stale Place refused the Entity\'s own account');
        $this->assertSame(ExistingAccountResolution::PLACE_NOT_SELECTABLE, $resolution->placeNote);

        $result = $this->fileExisting($this->senderUser, 'fault', 'M200');

        $this->assertNull($result['error']);
        $this->assertSame($this->north->id, $result['submission']->entity_id);
        $this->assertNull($result['submission']->distribution_place_id, 'an invalid pair was copied onto the request');
        $this->assertNull($result['submission']->distribution_place);
        $this->assertSame($place->id, (int) $account->fresh()->distribution_place_id, 'the account row was rewritten');
        $audit = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail();
        $this->assertSame(ExistingAccountResolution::PLACE_NOT_SELECTABLE, $audit->metadata['place_note'] ?? null);
    }

    public function test_a_live_place_still_travels_with_the_request(): void
    {
        // The control for the two tests above: optional is not "dropped".
        $this->account('M300', $this->north, $this->northPlace);

        $resolution = app(RequestDestinationService::class)->resolveExistingAccount($this->senderUser, 'M300');
        $result = $this->fileExisting($this->senderUser, 'fault', 'M300');

        $this->assertNull($resolution->placeNote);
        $this->assertSame($this->northPlace->id, $result['submission']->distribution_place_id);
        $this->assertSame($this->northPlace->name, $result['submission']->distribution_place);
        $audit = AuditEvent::query()->where('action', 'intake.request.created')->latest('id')->firstOrFail();
        $this->assertArrayNotHasKey('place_note', $audit->metadata);
    }

    public function test_a_foreign_entity_is_refused_whatever_place_its_account_names(): void
    {
        // A foreign account with no Place, and one whose Place is the
        // requester's own: neither the absence nor the Place can make it theirs.
        $this->account('M1100', $this->foreign, null);
        $this->account('M1200', $this->foreign, $this->northPlace);
        $this->account('M400', $this->north, null);
        $destinations = app(RequestDestinationService::class);

        foreach ([$this->senderUser, $this->supervisorUser] as $actor) {
            foreach (['M1100', 'M1200'] as $number) {
                $resolution = $destinations->resolveExistingAccount($actor, $number);
                $this->assertFalse($resolution->isAuthorized(), "{$number} was usable by {$actor->role}");
                $this->assertSame(ExistingAccountResolution::ENTITY_OUTSIDE_SCOPE, $resolution->reason);
            }
            // The control: their own Entity's placeless account.
            $this->assertTrue($destinations->resolveExistingAccount($actor, 'M400')->isAuthorized());
        }

        $this->assertSame(
            SenderRequestSubmissionService::ERR_ACCOUNT_UNAVAILABLE,
            $this->fileExisting($this->senderUser, 'fault', 'M1200')['error'],
        );
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_the_telegram_refusal_of_a_foreign_account_is_the_scope_sentence_and_only_for_scope(): void
    {
        $this->account('M500', $this->north, $this->northRetiredPlace);
        $this->account('M1300', $this->foreign, null);
        $bot = app(IntakeBotService::class);

        $bot->handle($this->tap(self::SENDER, 'menu:fault'));
        $bot->handle($this->message(self::SENDER, 'M1300'));
        $refusal = $this->telegram->lastRenderedText(self::SENDER);

        IntakeConversation::query()->delete();
        $bot->handle($this->tap(self::SENDER, 'menu:fault'));
        $bot->handle($this->message(self::SENDER, 'M500'));
        $accepted = $this->telegram->lastRenderedText(self::SENDER);

        $this->assertStringContainsString('ضمن الجهات المسموح لك بها', $refusal);
        $this->assertStringNotContainsString('ضمن الجهات المسموح لك بها', $accepted, 'a retired Place was told as a scope refusal');
    }

    // ---- the platform's Place-level grants stay narrow ---------------------------------------

    public function test_a_place_level_platform_grant_is_not_widened_to_its_entity(): void
    {
        $this->account('M600', $this->north, $this->northPlace);
        $this->account('M601', $this->north, null);
        $this->account('M602', $this->north, $this->northSecondPlace);

        $employee = $this->user(User::ROLE_EMPLOYEE, '850300', ['distribution_place_id' => $this->northPlace->id]);
        $employee->forceFill(['account_scope_mode' => 'restricted'])->save();
        app(AccountScopeResolver::class)->forget($employee);

        $visible = app(AccountScopeResolver::class)
            ->apply(StarlinkAccount::query()->withoutGlobalScopes(), $employee->fresh())
            ->orderBy('account_number')
            ->pluck('account_number')
            ->all();

        $this->assertSame(['M600'], $visible, 'a Place grant reached the rest of its Entity');

        // And a Place grant is still no submission authority at all — the
        // Intake rule moved to the Entity, the view rule did not move.
        $placeSender = $this->user(User::ROLE_SENDER, '850400', ['distribution_place_id' => $this->northPlace->id]);
        $destinations = app(RequestDestinationService::class);
        $this->assertCount(0, $destinations->authorizedEntitiesFor($placeSender));
        $this->assertFalse($destinations->resolveExistingAccount($placeSender, 'M600')->isAuthorized());
    }

    // ---- New Activation without a Place -------------------------------------------------------

    public function test_a_branch_with_no_place_files_a_new_activation_on_the_web(): void
    {
        $this->signInOnTheWeb($this->supervisorUser);

        $id = $this->fileOnTheWeb(['entity_id' => $this->south->id])->assertCreated()->json('request.id');

        $submission = IntakeSubmission::query()->findOrFail($id);
        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertNull($submission->distribution_place_id);
        $this->assertNull($submission->distribution_place);
    }

    public function test_no_place_does_not_open_a_foreign_entity_on_the_web(): void
    {
        // Optional Place, mandatory Entity: naming none can never be what lets
        // a forged branch through. The Supervisor holds `south`, not `foreign`.
        $this->signInOnTheWeb($this->supervisorUser);

        $this->fileOnTheWeb(['entity_id' => $this->foreign->id])
            ->assertStatus(422)->assertJsonPath('code', SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE);
        $this->assertSame(0, IntakeSubmission::query()->count());

        // The control: their own placeless branch files.
        $this->fileOnTheWeb(['entity_id' => $this->south->id])->assertCreated();
    }

    public function test_the_web_place_is_optional_even_where_the_branch_has_places(): void
    {
        $this->signInOnTheWeb($this->supervisorUser);

        $none = $this->fileOnTheWeb(['entity_id' => $this->north->id])->assertCreated()->json('request.id');
        $this->assertNull(IntakeSubmission::query()->findOrFail($none)->distribution_place_id);

        // The control: a named live Place is still kept.
        $named = $this->fileOnTheWeb([
            'entity_id' => $this->north->id,
            'public_code' => $this->northPlace->public_code,
            'identifier_value' => 'M1HT12345679',
        ])->assertCreated()->json('request.id');
        $this->assertSame($this->northPlace->id, IntakeSubmission::query()->findOrFail($named)->distribution_place_id);
    }

    /** @return array<string,array{0:string}> */
    public static function invalidPairs(): array
    {
        return [
            'another entity\'s place' => ['foreignPlace'],
            'a sibling branch\'s place' => ['eastPlace'],
            'a retired assignment' => ['northRetiredPlace'],
            'an inactive place' => ['northInactivePlace'],
        ];
    }

    #[DataProvider('invalidPairs')]
    public function test_a_named_place_that_is_not_a_live_pair_with_the_entity_is_refused(string $property): void
    {
        $this->signInOnTheWeb($this->supervisorUser);

        $this->fileOnTheWeb([
            'entity_id' => $this->north->id,
            'distribution_place_id' => $this->{$property}->id,
        ])->assertStatus(422)->assertJsonPath('code', SenderRequestSubmissionService::ERR_PLACE_UNAVAILABLE);

        $this->assertSame(0, IntakeSubmission::query()->count(), 'optional was read as "accept any pair"');
    }

    public function test_a_branch_with_several_places_offers_no_place_in_telegram(): void
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->message(self::SENDER, '/جديد'));
        $bot->handle($this->message(self::SENDER, self::SERIAL));

        $prompt = $this->telegram->lastRendered(self::SENDER);
        $this->assertContains(EntityChoice::NO_PLACE_CALLBACK, array_map(
            fn (string $data): string => explode('~', $data)[0],
            $prompt->callbackData(),
        ), 'no «بدون جهة فرعية» choice was offered');
        $this->assertStringContainsString((string) $this->northPlace->public_code, $prompt->text);
        $this->assertStringContainsString((string) $this->northSecondPlace->public_code, $prompt->text);

        $bot->handle($this->tap(self::SENDER, EntityChoice::NO_PLACE_CALLBACK));
        $bot->handle($this->message(self::SENDER, 'Ahmad Ali'));
        $bot->handle($this->tap(self::SENDER, 'rq:priority:normal'));
        $bot->handle($this->tap(self::SENDER, 'nt:skip'));
        $bot->handle($this->tap(self::SENDER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame('Ahmad Ali', $submission->holder_name);
        $this->assertNull($submission->distribution_place_id);
    }

    public function test_the_no_place_button_survives_a_refused_place_code(): void
    {
        /*
         * A refused Place code leaves the Place question open, and «بدون جهة
         * فرعية» is still a valid answer to it. The refusal used to redraw the
         * screen without the button — typing the phrase still worked, tapping
         * no longer could. It stays now, after every kind of refusal, and the
         * refusal itself chooses nothing: the question is still open until the
         * person answers it.
         */
        $bot = app(IntakeBotService::class);
        $bot->handle($this->message(self::SENDER, '/جديد'));
        $bot->handle($this->message(self::SENDER, self::SERIAL));
        $refusal = app(IntakeMessageCatalog::class)->placeCodeUnavailable();

        foreach ([
            'no such code' => 'ZZZZZZ',
            'not a code at all' => 'أي نص',
            'a sibling branch\'s place' => (string) $this->eastPlace->public_code,
            'another entity\'s place' => (string) $this->foreignPlace->public_code,
            'a retired assignment' => (string) $this->northRetiredPlace->public_code,
            'an inactive place' => (string) $this->northInactivePlace->public_code,
        ] as $case => $typed) {
            $bot->handle($this->message(self::SENDER, $typed));

            $screen = $this->telegram->lastRendered(self::SENDER);
            $this->assertSame($refusal, $screen->text, $case);
            $this->assertSame([EntityChoice::NO_PLACE_CALLBACK], array_map(
                fn (string $data): string => explode('~', $data)[0],
                $screen->callbackData(),
            ), $case.': «بدون جهة فرعية» is gone');

            $conversation = IntakeConversation::query()->where('telegram_id', self::SENDER)->sole();
            $this->assertSame(
                ['routing_place', $this->north->id, null],
                [$conversation->step, (int) $conversation->selected_entity_id, $conversation->selected_distribution_place_id],
                $case.': the refusal answered the question',
            );
        }

        // The button drawn with the last refusal is the live one, and it is
        // still the person's deliberate answer.
        $bot->handle($this->tap(self::SENDER, EntityChoice::NO_PLACE_CALLBACK));
        $bot->handle($this->message(self::SENDER, 'Ahmad Ali'));
        $bot->handle($this->tap(self::SENDER, 'rq:priority:normal'));
        $bot->handle($this->tap(self::SENDER, 'nt:skip'));
        $bot->handle($this->tap(self::SENDER, 'rv:send'));

        $submission = IntakeSubmission::query()->sole();
        $this->assertSame([$this->north->id, null], [(int) $submission->entity_id, $submission->distribution_place_id]);
    }

    public function test_a_branch_with_one_place_still_takes_it_without_asking(): void
    {
        $sender = $this->user(User::ROLE_SENDER, '850500', ['entity_id' => $this->east->id]);
        (new IntakeSender)->forceFill([
            'telegram_id' => '850500', 'label' => 'مرسل الشرق', 'classification_id' => $this->classification->id,
            'entity_id' => $this->east->id, 'user_id' => $sender->id, 'is_active' => true,
        ])->save();
        $bot = app(IntakeBotService::class);

        $bot->handle($this->message('850500', '/جديد'));
        $bot->handle($this->message('850500', self::SERIAL));
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $this->telegram->lastRenderedText('850500'), 'a single Place was asked for');
        $bot->handle($this->message('850500', 'Ahmad Ali'));
        $bot->handle($this->tap('850500', 'rq:priority:normal'));
        $bot->handle($this->tap('850500', 'nt:skip'));
        $bot->handle($this->tap('850500', 'rv:send'));

        $this->assertSame($this->eastPlace->id, IntakeSubmission::query()->sole()->distribution_place_id);
    }

    // ---- approval, the job and the completed account ------------------------------------------

    public function test_a_placeless_new_activation_is_approved_and_completes_with_no_place(): void
    {
        // A stock account that last belonged to another Entity, Place and all.
        $stock = $this->readyStock('M911', $this->foreign, $this->foreignPlace);
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb(['entity_id' => $this->south->id])->assertCreated()->json('request.id');

        $this->commit($id, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');

        $job = IntakeActivationJob::query()->where('submission_id', $id)->sole();
        $this->assertSame($this->south->id, (int) $job->entity_id);
        $this->assertNull($job->distribution_place_id);
        $this->assertNull($job->distribution_place);
        $this->assertSame($stock->id, (int) $job->starlink_account_id);

        $result = app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id);

        $this->assertSame('activated', $result->status);
        $account = $stock->fresh();
        $this->assertSame($this->classification->id, (int) $account->classification_id);
        $this->assertSame($this->south->id, (int) $account->entity_id);
        $this->assertNull($account->distribution_place_id, 'the stock account kept another Entity\'s Place');
    }

    public function test_the_job_column_rollback_refuses_while_an_attempt_has_no_place(): void
    {
        // 2026_10_20_000001 made the attempt's Place name nullable. Going back
        // would need a name for every placeless attempt, and inventing one is
        // exactly what the column change exists to avoid — so `down()` refuses.
        $this->readyStock('M915', $this->foreign, $this->foreignPlace);
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb(['entity_id' => $this->south->id])->assertCreated()->json('request.id');
        $this->commit($id, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        $this->assertNull(IntakeActivationJob::query()->where('submission_id', $id)->sole()->distribution_place);

        $migration = require base_path('app/Modules/StarlinkIntake/Database/migrations/2026_10_20_000001_allow_activation_jobs_without_place.php');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('filed without a Distribution Place');
        $migration->down();
    }

    public function test_a_place_named_at_filing_and_retired_before_the_write_is_not_written(): void
    {
        $stock = $this->readyStock('M912', $this->foreign, $this->foreignPlace);
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb([
            'entity_id' => $this->north->id,
            'public_code' => $this->northSecondPlace->public_code,
        ])->assertCreated()->json('request.id');
        $this->assertSame($this->northSecondPlace->id, IntakeSubmission::query()->findOrFail($id)->distribution_place_id);

        $this->commit($id, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        $job = IntakeActivationJob::query()->where('submission_id', $id)->sole();
        $this->assertSame($this->northSecondPlace->id, (int) $job->distribution_place_id);

        // Retired between approval and Billing's decision.
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->north->id)
            ->where('distribution_place_id', $this->northSecondPlace->id)
            ->update(['is_active' => false]);

        $this->assertSame('activated', app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id)->status);

        $account = $stock->fresh();
        $this->assertSame($this->north->id, (int) $account->entity_id);
        $this->assertNull($account->distribution_place_id, 'a retired pair was written onto the account');
    }

    public function test_a_live_place_named_at_filing_is_written_to_the_activated_account(): void
    {
        // The control for the two above.
        $stock = $this->readyStock('M913', $this->foreign, $this->foreignPlace);
        $this->signInOnTheWeb($this->supervisorUser);
        $id = $this->fileOnTheWeb([
            'entity_id' => $this->north->id,
            'public_code' => $this->northPlace->public_code,
        ])->assertCreated()->json('request.id');
        $this->commit($id, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        $job = IntakeActivationJob::query()->where('submission_id', $id)->sole();

        app(ActivationWorkflowService::class)->activateForUser($this->billing(), $job->id);

        $this->assertSame($this->northPlace->id, (int) $stock->fresh()->distribution_place_id);
    }

    public function test_the_trusted_commit_re_authorises_the_entity_not_the_place(): void
    {
        $this->readyStock('M914', $this->foreign, $this->foreignPlace);
        $this->signInOnTheWeb($this->supervisorUser);
        $retiredLater = $this->fileOnTheWeb([
            'entity_id' => $this->north->id,
            'public_code' => $this->northSecondPlace->public_code,
        ])->assertCreated()->json('request.id');
        $revokedLater = $this->fileOnTheWeb([
            'entity_id' => $this->south->id,
            'identifier_value' => 'M1HT12345679',
        ])->assertCreated()->json('request.id');

        // The Place is retired: not the filer's authority, so the commit goes.
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->north->id)
            ->where('distribution_place_id', $this->northSecondPlace->id)
            ->update(['is_active' => false]);
        $this->commit($retiredLater, 'unlimited')->assertOk()->assertJsonPath('result', 'approved');
        // …and the retired Place is not carried onto the attempt: the request
        // keeps what it was filed with, the attempt only a live pair.
        $job = IntakeActivationJob::query()->where('submission_id', $retiredLater)->sole();
        $this->assertNull($job->distribution_place_id);
        $this->assertNull($job->distribution_place);
        $this->assertSame($this->northSecondPlace->id, IntakeSubmission::query()->findOrFail($retiredLater)->distribution_place_id);
        $audit = AuditEvent::query()->where('action', 'intake.activation.approval_committed')->latest('id')->firstOrFail();
        $this->assertSame(ExistingAccountResolution::PLACE_NOT_SELECTABLE, $audit->metadata['place_note'] ?? null);

        // The Entity is retired: that is authority, and it is refused.
        $this->south->forceFill(['is_active' => false])->save();
        $this->commit($revokedLater, 'unlimited')->assertNotFound();
        $this->assertSame(IntakeSubmission::APPROVAL_PENDING, IntakeSubmission::query()->findOrFail($revokedLater)->approval_status);
        $this->assertSame(1, IntakeActivationJob::query()->count());
    }

    // ---- helpers ------------------------------------------------------------------------------

    /**
     * @return array{submission:?IntakeSubmission,error:?string}
     */
    private function fileExisting(User $actor, string $type, string $number): array
    {
        $identity = app(RequestInitiatorResolver::class)->fromUser($actor)['identity'];
        $this->assertNotNull($identity, 'the fixture actor has no usable intake identity');

        return app(SenderRequestSubmissionService::class)->submit(
            $identity,
            $type,
            [
                'identifier_type' => 'account_number',
                'identifier_value' => $number,
                'priority' => 'normal',
                'payload' => in_array($type, ['device_stop', 'device_temporary_stop'], true) ? ['stop_reason' => 'انتهى العقد'] : [],
            ],
            null,
            null,
            SenderRequestSubmissionService::SOURCE_WEB,
        );
    }

    /** @param array<string,mixed> $overrides */
    private function fileOnTheWeb(array $overrides): TestResponse
    {
        return $this->postJson('/api/platform/intake/my-requests', $overrides + [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'identifier_value' => self::SERIAL,
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ]);
    }

    private function commit(int $submissionId, string $package): TestResponse
    {
        return $this->postJson("/api/platform/intake/my-requests/{$submissionId}/activation-package", [
            'package' => $package,
            'revision' => 0,
        ]);
    }

    private function account(string $number, Entity $entity, ?DistributionPlace $place): StarlinkAccount
    {
        $account = StarlinkAccount::createWithNumber(['account_number' => $number, 'type' => 'legacy']);
        $account->forceFill([
            'device_type' => DeviceType::Mini,
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place?->id,
            'is_active' => true,
        ])->saveQuietly();

        return $account->fresh();
    }

    /** Ready stock that still carries the hierarchy of a previous life. */
    private function readyStock(string $number, Entity $entity, DistributionPlace $place): StarlinkAccount
    {
        $stock = StarlinkAccount::createWithNumber(['account_number' => $number]);
        $stock->forceFill([
            'device_type' => 'mini',
            'service_status' => 'جاهز للتفعيل',
            'classification_id' => $entity->classification_id,
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
        ])->saveQuietly();

        return $stock->fresh();
    }

    private function billing(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_BILLING, 'telegram_chat_id' => '900'])->save();

        return $user->fresh();
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    /** @param array<string,int> $grant */
    private function user(string $role, string $chat, array $grant): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@boundary.test', 'password' => 'CorrectHorse99']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();
        (new UserScopeGrant)->forceFill($grant + ['user_id' => $user->id, 'granted_at' => now()])->save();

        return $user->fresh();
    }

    private function signInOnTheWeb(User $user): void
    {
        if (! $user->hasTwoFactorEnrolled()) {
            $service = app(TwoFactorService::class);
            $payload = $service->beginSetup($user);
            $service->confirmSetup($user, $this->totpCodeFor($payload['secret']));
        }

        $this->actingAs($user->fresh());
        $this->withSession(['2fa_verified_at' => time(), '2fa_fresh_at' => time()]);
        $this->withHeaders(['Referer' => 'http://localhost/']);
    }

    /** @return array<string,mixed> */
    private function message(string $chatId, string $text): array
    {
        RateLimiter::clear('intake:'.$chatId);

        return ['message' => [
            'message_id' => random_int(1000, 99999),
            'chat' => ['id' => $chatId, 'type' => 'private'],
            'from' => ['id' => $chatId],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $chatId, string $data): array
    {
        return ['callback_query' => [
            'id' => (string) random_int(1000, 99999),
            'from' => ['id' => $chatId],
            'message' => [
                'message_id' => $this->customerCallbackMessageId($chatId),
                'chat' => ['id' => $chatId, 'type' => 'private'],
            ],
            'data' => $this->customerCallback($chatId, $data),
        ]];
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
        $code = ((ord($h[$offset]) & 0x7F) << 24)
            | ((ord($h[$offset + 1]) & 0xFF) << 16)
            | ((ord($h[$offset + 2]) & 0xFF) << 8)
            | (ord($h[$offset + 3]) & 0xFF);

        return str_pad((string) ($code % 1000000), 6, '0', STR_PAD_LEFT);
    }
}
