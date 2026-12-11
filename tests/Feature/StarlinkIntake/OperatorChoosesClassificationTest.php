<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use App\Platform\Audit\AuditEvent;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * An Operator who serves more than one Classification chooses the
 * Classification before the branch of a New Activation (owner, 2026-10-21).
 *
 * The routing used to gather every branch of every Classification the
 * Operator held into one Entity question and derive the Classification from
 * the branch. That was authorised and it was ambiguous: after a second
 * assignment, nothing established which Classification a request was for.
 *
 *   one Classification   serial → (Classification taken) → branch → place?
 *   several              serial → Classification → its branches only → place?
 *
 * The choice is presentation and narrowing, never authority. It is read from
 * live assignments on every step and again at the write, a choice the person
 * no longer holds restarts rather than falling back to another, and the Place
 * after it is optional exactly as before (owner, 2026-10-20). An Operator of
 * one Classification has it selected for them, with the same narrowing. A
 * Sender and a Supervisor are never asked. Telegram names the Operator's own
 * Classifications on the question's buttons — the one place a Classification
 * name reaches it — and draws one only submit-anywhere reaches by its
 * branches; the web asks the same question by name, on the server's word
 * about who is asked.
 *
 *   ألفا  — branches A1 (two places), A2 (none), A3 (one place)
 *   بيتا  — branches B1 (none), B2 (one place)
 *   غاما  — branch G1 (one place); nobody here holds it
 */
final class OperatorChoosesClassificationTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const OPERATOR = '440100';

    private const SOLO = '440200';

    private const SENDER = '440300';

    private const SUPERVISOR = '440400';

    private Classification $alpha;

    private Classification $beta;

    private Classification $gamma;

    private Entity $a1;

    private Entity $a2;

    private Entity $a3;

    private Entity $b1;

    private Entity $b2;

    private Entity $g1;

    private DistributionPlace $a1First;

    private DistributionPlace $a1Second;

    private DistributionPlace $a3Only;

    private DistributionPlace $b2Only;

    private User $operator;

    private IntakeOperator $operatorRow;

    private User $solo;

    private User $sender;

    private User $supervisor;

    private FakeIntakeTelegramClient $telegram;

    private int $serial = 20000000;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->alpha = Classification::create(['name' => 'شركة ألفا']);
        $this->beta = Classification::create(['name' => 'شركة بيتا']);
        $this->gamma = Classification::create(['name' => 'شركة غاما']);

        $this->a1 = $this->entity($this->alpha, 'فرع ألفا الأول');
        $this->a2 = $this->entity($this->alpha, 'فرع ألفا الثاني');
        $this->a3 = $this->entity($this->alpha, 'فرع ألفا الثالث');
        $this->b1 = $this->entity($this->beta, 'فرع بيتا الأول');
        $this->b2 = $this->entity($this->beta, 'فرع بيتا الثاني');
        $this->g1 = $this->entity($this->gamma, 'فرع غاما');

        $this->a1First = $this->place($this->a1, 'مدرسة ألفا');
        $this->a1Second = $this->place($this->a1, 'مخزن ألفا');
        $this->a3Only = $this->place($this->a3, 'مركز ألفا');
        $this->b2Only = $this->place($this->b2, 'مركز بيتا');
        $this->place($this->g1, 'مركز غاما');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        foreach (['a1', 'a2', 'a3', 'b1', 'b2', 'g1', 'a1First', 'a1Second', 'a3Only', 'b2Only'] as $row) {
            $this->{$row} = $this->{$row}->fresh();
        }

        [$this->operator, $this->operatorRow] = $this->operatorOf([$this->alpha, $this->beta], self::OPERATOR);
        [$this->solo] = $this->operatorOf([$this->alpha], self::SOLO);

        $this->sender = $this->person(User::ROLE_SENDER, self::SENDER);
        foreach ([$this->a1, $this->a2] as $granted) {
            (new UserScopeGrant)->forceFill(['user_id' => $this->sender->id, 'entity_id' => $granted->id, 'granted_at' => now()])->save();
        }
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER, 'label' => 'مرسل ألفا', 'classification_id' => $this->alpha->id,
            'entity_id' => $this->a1->id, 'user_id' => $this->sender->id, 'is_active' => true,
        ])->save();

        $this->supervisor = $this->person(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR);
        (new UserScopeGrant)->forceFill(['user_id' => $this->supervisor->id, 'classification_id' => $this->alpha->id, 'granted_at' => now()])->save();
        IntakePartySupervisor::create([
            'classification_id' => $this->alpha->id, 'name' => 'مشرف ألفا', 'telegram_id' => self::SUPERVISOR, 'is_active' => true,
        ])->forceFill(['user_id' => $this->supervisor->id])->save();

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // ---- who is asked ------------------------------------------------------------------------

    public function test_an_operator_of_one_classification_is_not_asked_it(): void
    {
        $this->startNewActivation(self::SOLO);

        // Not asked — selected for them: the branch question that follows is
        // narrowed to it exactly as a chosen one is.
        $this->assertSame(RequestRoutingStateMachine::STEP_ENTITY, $this->conversation(self::SOLO)->step);
        $this->assertSame($this->alpha->id, (int) $this->conversation(self::SOLO)->selected_classification_id);
        $this->assertSame($this->codesOf([$this->a1, $this->a2, $this->a3]), $this->codesInLastPrompt(self::SOLO));
        $this->assertSame([], array_filter(array_keys($this->buttonsIn(self::SOLO)), fn (string $data): bool => str_starts_with($data, ClassificationChoice::CALLBACK_PREFIX)));
        $this->assertStringNotContainsString($this->alpha->name, $this->everythingSentTo(self::SOLO));

        // The web is told the one Classification — to select it, not to ask:
        // the form asks only when there are two or more.
        $this->signInVerified($this->solo);
        $this->assertSame([['id' => $this->alpha->id, 'name' => $this->alpha->name]], $this->branchesPayload()->json('classifications'));
    }

    public function test_an_operator_of_two_is_asked_the_classification_before_any_branch(): void
    {
        $this->startNewActivation(self::OPERATOR);

        $conversation = $this->conversation(self::OPERATOR);
        $this->assertSame(RequestRoutingStateMachine::STEP_CLASSIFICATION, $conversation->step);
        $this->assertNull($conversation->selected_entity_id);

        // Two buttons, one per Classification, carrying its id — every one a
        // conversation button, refused unless it proves which screen it came from.
        $buttons = $this->buttonsIn(self::OPERATOR);
        $this->assertSame([ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id, ClassificationChoice::CALLBACK_PREFIX.$this->beta->id], array_keys($buttons));
        foreach (array_keys($buttons) as $bare) {
            $this->assertTrue(CustomerCallback::requiresRevision($bare));
        }

        // Their own Classifications, by name (owner, 2026-10-21) — and the
        // body lists no branch at all: nothing here is typed.
        $this->assertSame([$this->alpha->name, $this->beta->name], array_values($buttons));
        $this->assertSame(app(IntakeMessageCatalog::class)->askClassificationChoice(), $this->telegram->lastRenderedText(self::OPERATOR));
        foreach ([$this->a1, $this->a2, $this->b1, $this->b2] as $branch) {
            $this->assertStringNotContainsString((string) $branch->public_code, $this->everythingSentTo(self::OPERATOR));
        }

        // The names are captions only, never message text; and a
        // Classification they do not serve is named nowhere.
        foreach ($this->telegram->renderHistoryFor(self::OPERATOR) as $message) {
            foreach ([$this->alpha->name, $this->beta->name] as $name) {
                $this->assertStringNotContainsString($name, (string) $message->text);
            }
        }
        $this->assertStringNotContainsString($this->gamma->name, $this->everythingSentTo(self::OPERATOR));

        // The web asks the same question, by name, and in the same order.
        $this->signInVerified($this->operator);
        $this->assertSame(
            [['id' => $this->alpha->id, 'name' => $this->alpha->name], ['id' => $this->beta->id, 'name' => $this->beta->name]],
            $this->branchesPayload()->json('classifications'),
        );
    }

    public function test_a_classification_reached_only_by_submit_anywhere_is_never_named(): void
    {
        /*
         * The names on the question are the Operator's own Classifications and
         * nothing else (owner, 2026-10-21). Holding submit-anywhere, they may
         * also file into غاما — so it is offered, after their own — but it is
         * not theirs: it is drawn by its branch, and its name appears nowhere.
         */
        $manager = User::factory()->create();
        $manager->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant($manager, PlatformPermissionService::PERMISSIONS_MANAGE, app(GrantExplicitPermissionCommand::class));
        $permissions->grantExplicitPermission($manager->fresh(), $this->operator, PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE);

        $this->startNewActivation(self::OPERATOR);

        $this->assertSame([
            ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id => $this->alpha->name,
            ClassificationChoice::CALLBACK_PREFIX.$this->beta->id => $this->beta->name,
            ClassificationChoice::CALLBACK_PREFIX.$this->gamma->id => (string) $this->g1->public_code,
        ], $this->buttonsIn(self::OPERATOR));
        $this->assertSame(app(IntakeMessageCatalog::class)->askClassificationChoice(byBranches: true), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertStringNotContainsString($this->gamma->name, $this->everythingSentTo(self::OPERATOR));

        // Chosen like any other, inside its own reach.
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->gamma->id);
        $this->assertSame($this->gamma->id, (int) $this->conversation(self::OPERATOR)->selected_classification_id);
        $this->assertSame($this->g1->id, (int) $this->finishNewActivation(self::OPERATOR)?->entity_id);
        $this->assertStringNotContainsString($this->gamma->name, $this->everythingSentTo(self::OPERATOR));
    }

    public function test_a_classification_with_nothing_to_offer_is_no_choice_and_never_widens_the_one_selected(): void
    {
        /*
         * دلتا's only branch has no public code — nothing the branch question
         * could draw — so it is not offered, and غاما is all that is left:
         * selected without a question, and the branch question after it is
         * غاما's alone. Its one branch, with its one place, resolves outright;
         * a list widened by دلتا's undrawable branch would instead ask a
         * question with a single button.
         */
        $delta = Classification::create(['name' => 'شركة دلتا']);
        $d1 = $this->entity($delta, 'فرع دلتا');
        DB::table('entities')->where('id', $d1->id)->update(['public_code' => null]);
        [, $row] = $this->operatorOf([$this->gamma, $delta], '440500');

        $this->startNewActivation('440500');

        $conversation = $this->conversation('440500');
        $this->assertSame([$this->gamma->id, $this->g1->id], [(int) $conversation->selected_classification_id, (int) $conversation->selected_entity_id]);
        $this->assertSame('ask_name', $conversation->step);
        $this->assertStringNotContainsString($delta->name, $this->everythingSentTo('440500'));
        $this->assertTrue($row->assignedClassifications()->whereKey($delta->id)->exists(), 'دلتا is still held — it is only not offered');
    }

    public function test_a_sender_is_never_asked_the_classification(): void
    {
        $this->startNewActivation(self::SENDER);

        // Derived, as it always was: nothing selected, no question, no name.
        $this->assertSame(RequestRoutingStateMachine::STEP_ENTITY, $this->conversation(self::SENDER)->step);
        $this->assertNull($this->conversation(self::SENDER)->selected_classification_id);
        $this->assertSame($this->codesOf([$this->a1, $this->a2]), $this->codesInLastPrompt(self::SENDER));
        $this->assertStringNotContainsString($this->alpha->name, $this->everythingSentTo(self::SENDER));

        $this->signInVerified($this->sender);
        $this->assertSame([], $this->branchesPayload()->json('classifications'));
    }

    public function test_a_supervisor_is_never_asked_the_classification(): void
    {
        $this->startNewActivation(self::SUPERVISOR);

        $this->assertSame(RequestRoutingStateMachine::STEP_ENTITY, $this->conversation(self::SUPERVISOR)->step);
        $this->assertNull($this->conversation(self::SUPERVISOR)->selected_classification_id);
        $this->assertSame($this->codesOf([$this->a1, $this->a2, $this->a3]), $this->codesInLastPrompt(self::SUPERVISOR));
        $this->assertStringNotContainsString($this->alpha->name, $this->everythingSentTo(self::SUPERVISOR));

        $this->signInVerified($this->supervisor);
        $this->assertSame([], $this->branchesPayload()->json('classifications'));
    }

    // ---- the answer narrows everything after it ----------------------------------------------

    public function test_each_classification_offers_only_its_own_branches(): void
    {
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);

        $this->assertSame($this->alpha->id, (int) $this->conversation(self::OPERATOR)->selected_classification_id);
        $this->assertSame($this->codesOf([$this->a1, $this->a2, $this->a3]), $this->codesInLastPrompt(self::OPERATOR));

        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->beta->id);

        $this->assertSame($this->beta->id, (int) $this->conversation(self::OPERATOR)->selected_classification_id);
        $this->assertSame($this->codesOf([$this->b1, $this->b2]), $this->codesInLastPrompt(self::OPERATOR));
    }

    public function test_a_branch_of_the_other_classification_is_refused_once_one_is_chosen(): void
    {
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);

        // B2 is the Operator's own branch — in بيتا, which they did not choose.
        $this->say(self::OPERATOR, (string) $this->b2->public_code);

        $this->assertStringContainsString(app(IntakeMessageCatalog::class)->placeCodeUnavailable(), (string) $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull($this->conversation(self::OPERATOR)->selected_entity_id);

        // The control: a branch of ألفا is taken.
        $this->say(self::OPERATOR, (string) $this->a2->public_code);
        $this->assertSame($this->a2->id, (int) $this->conversation(self::OPERATOR)->selected_entity_id);
    }

    public function test_a_forged_classification_selects_nothing(): void
    {
        $this->startNewActivation(self::OPERATOR);
        $catalog = app(IntakeMessageCatalog::class);

        // غاما is real and held by nobody here; the next is no Classification
        // at all; the last is typed text. Each puts the same question back.
        foreach ([ClassificationChoice::CALLBACK_PREFIX.$this->gamma->id, ClassificationChoice::CALLBACK_PREFIX.'999999'] as $forged) {
            $this->press(self::OPERATOR, $forged);
            $this->assertSame($catalog->askClassificationChoice(true), $this->telegram->lastRenderedText(self::OPERATOR));
        }
        // Typed text answers nothing — a branch code, or the very id a held
        // Classification's button carries: only a tapped button answers.
        foreach ([(string) $this->g1->public_code, (string) $this->beta->id] as $typed) {
            $this->say(self::OPERATOR, $typed);
            $this->assertSame($catalog->askClassificationChoice(true), $this->telegram->lastRenderedText(self::OPERATOR));
        }

        $conversation = $this->conversation(self::OPERATOR);
        $this->assertSame([RequestRoutingStateMachine::STEP_CLASSIFICATION, null, null], [$conversation->step, $conversation->selected_classification_id, $conversation->selected_entity_id]);
        $this->assertStringNotContainsString((string) $this->g1->public_code, $this->everythingSentTo(self::OPERATOR));

        // The web refuses the same two forgeries, and a Classification that
        // does not contain the branch, with the one destination answer.
        $this->signInVerified($this->operator);
        foreach ([[$this->gamma, $this->g1], [$this->alpha, $this->b2], [$this->gamma, $this->a2]] as [$classification, $entity]) {
            $this->fileOnTheWeb(['classification_id' => $classification->id, 'entity_id' => $entity->id])
                ->assertStatus(422)
                ->assertJsonPath('code', 'place_unavailable');
        }
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    // ---- authority is re-read after the choice -------------------------------------------------

    public function test_a_revoked_classification_cannot_be_filed_into_or_fallen_back_from(): void
    {
        // Revoked while the branch question is open: the next answer restarts,
        // and a branch of بيتا — still theirs — does not quietly continue it.
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);

        $this->say(self::OPERATOR, (string) $this->b2->public_code);
        $this->assertSame(app(IntakeMessageCatalog::class)->routingRestart(), $this->telegram->lastRenderedText(self::OPERATOR));

        // Revoked after the destination was resolved, before «إرسال».
        $this->operatorRow->assignedClassifications()->syncWithoutDetaching([$this->alpha->id]);
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a3->public_code);
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);

        $this->assertNull($this->finishNewActivation(self::OPERATOR));

        // And the web, between the form loading and the submit.
        $this->signInVerified($this->operator);
        $this->fileOnTheWeb(['classification_id' => $this->alpha->id, 'entity_id' => $this->a3->id])
            ->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_a_classification_revoked_while_its_question_is_open_restarts_rather_than_taking_the_other(): void
    {
        // ألفا is revoked with the question on screen; بيتا is all that is
        // left. Tapping ألفا must not be read as "the only one there is" and
        // carry on in بيتا — the request restarts.
        $this->startNewActivation(self::OPERATOR);
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);

        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);

        $this->assertSame(app(IntakeMessageCatalog::class)->routingRestart(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull($this->conversation(self::OPERATOR)->selected_classification_id);

        // The control: the other button on a keyboard drawn while both were
        // held — بيتا, still theirs — is taken.
        $this->operatorRow->assignedClassifications()->syncWithoutDetaching([$this->alpha->id]);
        $this->startNewActivation(self::OPERATOR);
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->beta->id);
        $this->assertSame($this->beta->id, (int) $this->conversation(self::OPERATOR)->selected_classification_id);
    }

    public function test_a_deactivated_classification_cannot_be_filed_into(): void
    {
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a3->public_code);
        $this->alpha->forceFill(['is_active' => false])->save();

        $this->assertNull($this->finishNewActivation(self::OPERATOR));

        $this->signInVerified($this->operator);
        $this->fileOnTheWeb(['classification_id' => $this->alpha->id, 'entity_id' => $this->a3->id])
            ->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());

        // The control: the other Classification still files.
        $this->startNewActivation(self::OPERATOR);
        $this->say(self::OPERATOR, (string) $this->b1->public_code);
        $this->assertSame($this->b1->id, (int) $this->finishNewActivation(self::OPERATOR)?->entity_id);
    }

    public function test_a_branch_moved_out_of_the_chosen_classification_is_not_filed_in_its_new_one(): void
    {
        /*
         * The case every authority check passes: A2 moves from ألفا to بيتا,
         * and the Operator serves both. Filing it would put the request in
         * بيتا, which they did not choose — so it is refused, at the write.
         */
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a2->public_code);
        $this->a2->forceFill(['classification_id' => $this->beta->id])->save();

        $this->assertNull($this->finishNewActivation(self::OPERATOR));

        $this->signInVerified($this->operator);
        $this->fileOnTheWeb(['classification_id' => $this->alpha->id, 'entity_id' => $this->a2->id])
            ->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        $this->assertSame(0, IntakeSubmission::query()->count());

        // Moved while the place question is open: the routing's own last
        // check restarts rather than resolving into بيتا.
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a1->public_code);
        $this->a1->forceFill(['classification_id' => $this->beta->id])->save();
        $this->say(self::OPERATOR, (string) $this->a1First->public_code);

        $this->assertSame(app(IntakeMessageCatalog::class)->routingRestart(), $this->telegram->lastRenderedText(self::OPERATOR));
    }

    // ---- the Place is optional after it, as before -------------------------------------------

    public function test_zero_one_and_several_places_behave_as_before_after_the_classification(): void
    {
        // None: straight to the name, filed against the branch alone.
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a2->public_code);
        $none = $this->finishNewActivation(self::OPERATOR);

        // One: taken without asking.
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a3->public_code);
        $one = $this->finishNewActivation(self::OPERATOR);

        // Several: asked, with «بدون جهة فرعية» beside the codes.
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->say(self::OPERATOR, (string) $this->a1->public_code);
        $this->assertSame(RequestRoutingStateMachine::STEP_PLACE, $this->conversation(self::OPERATOR)->step);
        $this->assertSame([EntityChoice::NO_PLACE_CALLBACK => EntityChoice::NO_PLACE_LABEL], $this->buttonsIn(self::OPERATOR));
        $this->press(self::OPERATOR, EntityChoice::NO_PLACE_CALLBACK);
        $several = $this->finishNewActivation(self::OPERATOR);

        $this->assertSame([$this->alpha->id, $this->a2->id, null], $this->destinationOf($none));
        $this->assertSame([$this->alpha->id, $this->a3->id, $this->a3Only->id], $this->destinationOf($one));
        $this->assertSame([$this->alpha->id, $this->a1->id, null], $this->destinationOf($several));
    }

    // ---- both surfaces, one result -----------------------------------------------------------

    public function test_telegram_and_the_web_file_the_same_destination_and_audit_it_alike(): void
    {
        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->beta->id);
        $this->say(self::OPERATOR, (string) $this->b2->public_code);
        $byBot = $this->finishNewActivation(self::OPERATOR);

        $this->signInVerified($this->operator);
        $byWeb = IntakeSubmission::query()->findOrFail(
            // The same three answers. The web form offers the Place beside
            // «بدون جهة فرعية» rather than taking a single one for them
            // (owner, 2026-10-20), so it names the Place the bot took.
            $this->fileOnTheWeb([
                'classification_id' => $this->beta->id,
                'entity_id' => $this->b2->id,
                'public_code' => $this->b2Only->public_code,
                'identifier_value' => '4PBA00000038',
            ])->assertCreated()->json('request.id'),
        );

        $this->assertSame([$this->beta->id, $this->b2->id, $this->b2Only->id], $this->destinationOf($byBot));
        $this->assertSame($this->destinationOf($byBot), $this->destinationOf($byWeb));

        // The audit says the same of both: the Classification and the scope.
        // (It once carried a `classification_chosen` flag; with an Operator's
        // only Classification selected for them on Telegram but not sent by
        // the web, the flag said different things of the same request.)
        $created = AuditEvent::query()->where('action', 'intake.request.created')->orderBy('id')->get()
            ->map(fn (AuditEvent $event): array => [$event->metadata['classification_id'] ?? null, $event->metadata['submission_scope'] ?? null, $event->metadata['classification_chosen'] ?? null])
            ->all();
        $this->assertSame([[$this->beta->id, 'assigned', null], [$this->beta->id, 'assigned', null]], $created);

        // An Operator of one Classification files the same on both surfaces.
        $this->startNewActivation(self::SOLO);
        $this->say(self::SOLO, (string) $this->a2->public_code);
        $soloByBot = $this->finishNewActivation(self::SOLO);
        $this->signInVerified($this->solo);
        $soloByWeb = IntakeSubmission::query()->findOrFail(
            // The form sends the Classification it selected for them.
            $this->fileOnTheWeb(['classification_id' => $this->alpha->id, 'entity_id' => $this->a2->id, 'identifier_value' => '4PBA00000039'])->assertCreated()->json('request.id'),
        );
        $this->assertSame([$this->alpha->id, $this->a2->id, null], $this->destinationOf($soloByBot));
        $this->assertSame($this->destinationOf($soloByBot), $this->destinationOf($soloByWeb));
    }

    public function test_a_long_list_of_classifications_pages(): void
    {
        // Eight more, each with a branch: ten in all, past one page of eight.
        $extra = [];
        for ($i = 1; $i <= 8; $i++) {
            $classification = Classification::create(['name' => 'تصنيف إضافي '.$i]);
            $this->entity($classification, 'فرع إضافي '.$i);
            $extra[] = $classification;
        }
        app(EntityPublicCodeService::class)->backfill(true);
        $this->operatorRow->assignedClassifications()->syncWithoutDetaching(array_map(fn (Classification $c): int => $c->id, $extra));

        $this->startNewActivation(self::OPERATOR);
        $first = $this->keyboardRows(self::OPERATOR);
        $this->assertCount(EntityChoice::PAGE_SIZE + 1, $first, 'eight Classifications and a pager');
        $this->assertSame([EntityChoice::PAGE_NOOP, ClassificationChoice::PAGE_CALLBACK_PREFIX.'1'], array_map(
            fn (array $button): string => CustomerCallback::parse($button['callback_data'])[0],
            $first[EntityChoice::PAGE_SIZE],
        ));

        $this->press(self::OPERATOR, ClassificationChoice::PAGE_CALLBACK_PREFIX.'1');
        $second = array_keys($this->buttonsIn(self::OPERATOR));
        $this->assertContains(ClassificationChoice::CALLBACK_PREFIX.$extra[7]->id, $second);
        $this->assertSame(RequestRoutingStateMachine::STEP_CLASSIFICATION, $this->conversation(self::OPERATOR)->step);

        // A Classification on the second page is chosen like any other.
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$extra[7]->id);
        $this->assertSame($extra[7]->id, (int) $this->conversation(self::OPERATOR)->selected_classification_id);
    }

    public function test_paging_the_branches_keeps_the_chosen_classification(): void
    {
        // ألفا opts into names and has eleven branches: past one page. A page
        // tap rebuilds the list — inside ألفا, still chosen, never asking the
        // Classification again or mixing in بيتا.
        $this->alpha->forceFill(['telegram_show_entity_names' => true])->save();
        for ($i = 1; $i <= 8; $i++) {
            $this->entity($this->alpha, 'فرع ألفا إضافي '.$i);
        }
        app(EntityPublicCodeService::class)->backfill(true);

        $this->startNewActivation(self::OPERATOR);
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
        $this->assertArrayHasKey(EntityChoice::PAGE_CALLBACK_PREFIX.'1', $this->buttonsIn(self::OPERATOR));

        $this->press(self::OPERATOR, EntityChoice::PAGE_CALLBACK_PREFIX.'1');

        $conversation = $this->conversation(self::OPERATOR);
        $this->assertSame([RequestRoutingStateMachine::STEP_ENTITY, $this->alpha->id], [$conversation->step, (int) $conversation->selected_classification_id]);
        $second = array_keys($this->buttonsIn(self::OPERATOR));
        $this->assertContains(EntityChoice::PAGE_CALLBACK_PREFIX.'0', $second);
        // بيتا's branches are codes (it did not opt into names), so a widened
        // list would print them in the body rather than on a button.
        foreach ([$this->b1, $this->b2] as $other) {
            $this->assertNotContains(EntityChoice::CALLBACK_PREFIX.$other->public_code, $second);
            $this->assertStringNotContainsString((string) $other->public_code, (string) $this->telegram->lastRenderedText(self::OPERATOR));
        }
        $this->assertSame([], array_filter($second, fn (string $data): bool => str_starts_with($data, ClassificationChoice::CALLBACK_PREFIX)));
    }

    // ---- helpers -----------------------------------------------------------------------------

    /** «تفعيل جديد» up to the routing — each with its own serial, so no request is a duplicate of another. */
    private function startNewActivation(string $chat): void
    {
        $bot = app(IntakeBotService::class);
        $bot->handle($this->tap($chat, 'menu:new'));
        $bot->handle($this->message($chat, 'M1HT'.(++$this->serial)));
    }

    private function say(string $chat, string $text): void
    {
        app(IntakeBotService::class)->handle($this->message($chat, $text));
    }

    private function press(string $chat, string $bare): void
    {
        app(IntakeBotService::class)->handle($this->tap($chat, $bare));
    }

    /** The rest of «تفعيل جديد» once the destination is resolved; the request filed, or null. */
    private function finishNewActivation(string $chat): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $bot = app(IntakeBotService::class);
        $bot->handle($this->message($chat, 'Ahmad Ali'));
        $bot->handle($this->tap($chat, 'rq:priority:normal'));
        $bot->handle($this->tap($chat, 'nt:skip'));
        $bot->handle($this->tap($chat, 'rv:send'));
        IntakeConversation::query()->where('telegram_id', $chat)->delete();

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** @param array<string,mixed> $fields */
    private function fileOnTheWeb(array $fields): TestResponse
    {
        return $this->postJson('/api/platform/intake/my-requests', $fields + [
            'activation_notice_version' => NewActivationNotice::VERSION,
            'type' => 'new_activation',
            'identifier_value' => 'M1HT87654321',
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ]);
    }

    private function branchesPayload(): TestResponse
    {
        return $this->getJson('/api/platform/intake/my-entities')->assertOk();
    }

    private function conversation(string $chat): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', $chat)->firstOrFail();
    }

    /** @return array{0:int,1:int,2:?int} */
    private function destinationOf(?IntakeSubmission $request): array
    {
        $this->assertNotNull($request, 'nothing was filed');

        return [
            (int) $request->classification_id,
            (int) $request->entity_id,
            $request->distribution_place_id === null ? null : (int) $request->distribution_place_id,
        ];
    }

    /**
     * @param  list<Entity>  $entities
     * @return list<string>
     */
    private function codesOf(array $entities): array
    {
        return array_map(fn (Entity $entity): string => (string) $entity->public_code, $entities);
    }

    /** @return list<string> the branch codes the last prompt lists, in order */
    private function codesInLastPrompt(string $chat): array
    {
        preg_match_all('/^[A-HJ-NP-Z2-9]{6}$/m', (string) $this->telegram->lastRenderedText($chat), $matches);

        return $matches[0];
    }

    /** @return array<string,string> bare callback => caption, for the last keyboard */
    private function buttonsIn(string $chat): array
    {
        $buttons = [];
        foreach ($this->keyboardRows($chat) as $row) {
            foreach ($row as $button) {
                $buttons[CustomerCallback::parse($button['callback_data'])[0]] = $button['text'];
            }
        }

        return $buttons;
    }

    /** @return list<list<array{text:string,callback_data:string}>> */
    private function keyboardRows(string $chat): array
    {
        return $this->telegram->lastRenderedKeyboard($chat) ?? [];
    }

    /** Every text and caption this chat was shown. */
    private function everythingSentTo(string $chat): string
    {
        $seen = [];
        foreach ($this->telegram->renderHistoryFor($chat) as $message) {
            $seen[] = (string) $message->text;
            foreach ($message->keyboard ?? [] as $row) {
                foreach ($row as $button) {
                    $seen[] = (string) ($button['text'] ?? '');
                }
            }
        }

        return implode("\n", $seen);
    }

    /**
     * @param  list<Classification>  $classifications
     * @return array{0:User,1:IntakeOperator}
     */
    private function operatorOf(array $classifications, string $chat): array
    {
        $user = $this->person(User::ROLE_EMPLOYEE, $chat);
        $row = IntakeOperator::create(['user_id' => $user->id, 'telegram_id' => $chat, 'is_active' => true]);
        $row->assignedClassifications()->attach(array_map(fn (Classification $c): int => $c->id, $classifications));

        return [$user, $row];
    }

    private function person(string $role, string $chat): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@choose.test']);
        $user->forceFill(['role' => $role, 'telegram_chat_id' => $chat, 'telegram_linked_at' => now()])->save();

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
}
