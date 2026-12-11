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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\EnrolsTwoFactor;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * Inside the Classification an Operator files for, a branch may be typed by
 * name as well as by code (owner, 2026-10-21) — the fast way through a long
 * list — and the search never leaves that Classification or their authority.
 *
 *   exact public code          chooses
 *   exact name, one branch     chooses (whitespace and case folded, no more)
 *   exact name, several        offered side by side, each with its code
 *   part of a name             offered, never chosen — not even one
 *   anything else              one answer, and the whole question again
 *
 * Only where the Classification draws its branches by name: one drawn by code
 * takes codes, as it always has. A Sender's and a Supervisor's branch
 * questions are unchanged.
 *
 *   ألفا   (names) — A1 مستشفى الزهور (two places), A2 and A3 both shown as
 *                    مدرسة النور (A3 one place), A4 مدرسة الأمل, A5 Alpha Clinic
 *   بيتا   (names) — B1 مستشفى الشفاء (one place), B2 مدرسة الرواد
 *   غاما   (codes) — G1 مكتب غاما, G2 مخزن غاما
 *   دلتا   (names) — D1 مكتب دلتا; held by nobody here
 */
final class OperatorEntitySearchTest extends TestCase
{
    use EnrolsTwoFactor;
    use InteractsWithIntakeTelegram;
    use RefreshDatabase;

    private const OPERATOR = '450100';

    private const SENDER = '450300';

    private const SUPERVISOR = '450400';

    private Classification $alpha;

    private Classification $beta;

    private Classification $gamma;

    private Entity $a1;

    private Entity $a2;

    private Entity $a3;

    private Entity $a4;

    private Entity $a5;

    private Entity $b1;

    private Entity $b2;

    private Entity $g1;

    private Entity $g2;

    private Entity $d1;

    private DistributionPlace $a3Only;

    private DistributionPlace $b1Only;

    private User $operator;

    private IntakeOperator $operatorRow;

    private FakeIntakeTelegramClient $telegram;

    private IntakeMessageCatalog $catalog;

    private int $serial = 30000000;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.rate_limit.per_minute', 500);

        $this->alpha = $this->classification('شركة ألفا', names: true);
        $this->beta = $this->classification('شركة بيتا', names: true);
        $this->gamma = $this->classification('شركة غاما', names: false);
        $delta = $this->classification('شركة دلتا', names: true);

        $this->a1 = $this->entity($this->alpha, 'مستشفى الزهور');
        $this->a2 = $this->entity($this->alpha, 'مدرسة النور');
        $this->a3 = $this->entity($this->alpha, 'مدرسة النور القديمة');
        // Two branches of one Classification that read the same. The estate's
        // unique index refuses one canonical name twice, so this is the drift
        // it cannot see — a display name edited past its stored key, or two
        // that a collation folds differently — and exactly the case where the
        // search must not choose for the person.
        DB::table('entities')->where('id', $this->a3->id)->update(['name' => 'مدرسة النور']);
        $this->a4 = $this->entity($this->alpha, 'مدرسة الأمل');
        $this->a5 = $this->entity($this->alpha, 'Alpha Clinic');
        $this->b1 = $this->entity($this->beta, 'مستشفى الشفاء');
        $this->b2 = $this->entity($this->beta, 'مدرسة الرواد');
        $this->g1 = $this->entity($this->gamma, 'مكتب غاما');
        $this->g2 = $this->entity($this->gamma, 'مخزن غاما');
        $this->d1 = $this->entity($delta, 'مكتب دلتا');

        $this->place($this->a1, 'بوابة الزهور');
        $this->place($this->a1, 'جناح الزهور');
        $this->a3Only = $this->place($this->a3, 'ملحق النور');
        $this->b1Only = $this->place($this->b1, 'ملحق الشفاء');
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);
        foreach (['a1', 'a2', 'a3', 'a4', 'a5', 'b1', 'b2', 'g1', 'g2', 'd1', 'a3Only', 'b1Only'] as $row) {
            $this->{$row} = $this->{$row}->fresh();
        }

        $this->operator = $this->person(User::ROLE_EMPLOYEE, self::OPERATOR);
        $this->operatorRow = IntakeOperator::create(['user_id' => $this->operator->id, 'telegram_id' => self::OPERATOR, 'is_active' => true]);
        $this->operatorRow->assignedClassifications()->attach([$this->alpha->id, $this->beta->id, $this->gamma->id]);

        $sender = $this->person(User::ROLE_SENDER, self::SENDER);
        foreach ([$this->a1, $this->a2, $this->a3] as $granted) {
            (new UserScopeGrant)->forceFill(['user_id' => $sender->id, 'entity_id' => $granted->id, 'granted_at' => now()])->save();
        }
        (new IntakeSender)->forceFill([
            'telegram_id' => self::SENDER, 'label' => 'مرسل ألفا', 'classification_id' => $this->alpha->id,
            'entity_id' => $this->a1->id, 'user_id' => $sender->id, 'is_active' => true,
        ])->save();

        $supervisor = $this->person(User::ROLE_CLASSIFICATION_SUPERVISOR, self::SUPERVISOR);
        (new UserScopeGrant)->forceFill(['user_id' => $supervisor->id, 'classification_id' => $this->alpha->id, 'granted_at' => now()])->save();
        IntakePartySupervisor::create([
            'classification_id' => $this->alpha->id, 'name' => 'مشرف ألفا', 'telegram_id' => self::SUPERVISOR, 'is_active' => true,
        ])->forceFill(['user_id' => $supervisor->id])->save();

        $this->telegram = $this->fakeIntakeTelegram();
        $this->catalog = app(IntakeMessageCatalog::class);
    }

    // ---- what chooses --------------------------------------------------------------------------

    public function test_an_exact_code_or_a_unique_exact_name_chooses_inside_the_chosen_classification(): void
    {
        $this->openAlpha();
        // The question says it takes a name.
        $this->assertSame($this->catalog->askEntityChoice(false, true), $this->telegram->lastRenderedText(self::OPERATOR));

        // The code, as always.
        $this->say(self::OPERATOR, (string) $this->a4->public_code);
        $this->assertSame($this->a4->id, $this->selectedEntity());

        // The name — with its spacing and case as somebody actually types them.
        foreach ([[$this->a4, '  مدرسة   الأمل '], [$this->a5, 'alpha CLINIC'], [$this->a1, 'مستشفى الزهور']] as [$branch, $typed]) {
            $this->openAlpha();
            $this->say(self::OPERATOR, $typed);
            $this->assertSame($branch->id, $this->selectedEntity(), $typed);
        }

        // A1 has two places: the name took the branch, and the place is asked.
        $this->assertSame(RequestRoutingStateMachine::STEP_PLACE, $this->conversation()->step);
    }

    public function test_branches_sharing_a_name_are_offered_side_by_side_and_never_chosen(): void
    {
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة النور');

        $this->assertNull($this->conversation()->selected_entity_id);
        $this->assertSame(RequestRoutingStateMachine::STEP_ENTITY, $this->conversation()->step);
        $this->assertSame($this->catalog->entitySearchSameName(), $this->telegram->lastRenderedText(self::OPERATOR));
        // Each with its code, so the two buttons can be told apart; and the
        // way back to the whole list.
        $this->assertSame([
            EntityChoice::CALLBACK_PREFIX.$this->a2->public_code => 'مدرسة النور · '.$this->a2->public_code,
            EntityChoice::CALLBACK_PREFIX.$this->a3->public_code => 'مدرسة النور · '.$this->a3->public_code,
            EntityChoice::PAGE_CALLBACK_PREFIX.'0' => EntityChoice::ALL_BRANCHES_LABEL,
        ], $this->buttonsIn(self::OPERATOR));

        // The tap chooses: A3, whose one place is taken without asking.
        $this->press(self::OPERATOR, EntityChoice::CALLBACK_PREFIX.$this->a3->public_code);
        $this->assertSame(
            [$this->alpha->id, $this->a3->id, $this->a3Only->id],
            $this->destinationOf($this->finish()),
        );
    }

    public function test_part_of_a_name_offers_candidates_and_never_chooses_even_one(): void
    {
        // One branch has this inside its name — it is offered, not taken.
        $this->openAlpha();
        $this->say(self::OPERATOR, 'الزهور');
        $this->assertNull($this->conversation()->selected_entity_id);
        $this->assertSame($this->catalog->entitySearchCandidates(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame([
            EntityChoice::CALLBACK_PREFIX.$this->a1->public_code => 'مستشفى الزهور',
            EntityChoice::PAGE_CALLBACK_PREFIX.'0' => EntityChoice::ALL_BRANCHES_LABEL,
        ], $this->buttonsIn(self::OPERATOR));

        // Typed without the hamza: close, and still only a candidate. A
        // near-miss never resolves a request.
        $this->say(self::OPERATOR, 'مدرسة الامل');
        $this->assertNull($this->conversation()->selected_entity_id);
        $this->assertSame([EntityChoice::CALLBACK_PREFIX.$this->a4->public_code], $this->branchButtonsIn(self::OPERATOR));

        // Shared by several: all of them, none chosen — مستشفى is in ألفا's
        // one hospital only; بيتا's is outside the chosen Classification.
        $this->say(self::OPERATOR, 'مدرسة');
        $this->assertNull($this->conversation()->selected_entity_id);
        $this->assertSame(
            array_map(fn (Entity $e): string => EntityChoice::CALLBACK_PREFIX.$e->public_code, [$this->a2, $this->a3, $this->a4]),
            $this->branchButtonsIn(self::OPERATOR),
        );

        // One letter narrows nothing and is not searched.
        $this->say(self::OPERATOR, 'م');
        $this->assertSame($this->catalog->entitySearchNotFound(), $this->telegram->lastRenderedText(self::OPERATOR));
    }

    public function test_more_candidates_than_a_page_are_cut_and_the_person_told_to_type_more(): void
    {
        for ($i = 1; $i <= EntityChoice::PAGE_SIZE + 2; $i++) {
            $this->entity($this->alpha, 'فرع اختبار '.$i);
        }
        app(EntityPublicCodeService::class)->backfill(true);

        $this->openAlpha();
        $this->say(self::OPERATOR, 'فرع اختبار');

        $this->assertNull($this->conversation()->selected_entity_id);
        $this->assertSame($this->catalog->entitySearchCandidates(capped: true), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertCount(EntityChoice::PAGE_SIZE, $this->branchButtonsIn(self::OPERATOR));
        $this->assertArrayHasKey(EntityChoice::PAGE_CALLBACK_PREFIX.'0', $this->buttonsIn(self::OPERATOR));
    }

    // ---- what is not found ---------------------------------------------------------------------

    public function test_a_branch_outside_the_chosen_classification_is_not_found_exactly_like_one_nobody_has(): void
    {
        /*
         * بيتا's branches are the Operator's own, by name and by code; دلتا's
         * is nobody's here. Inside ألفا each is answered exactly like a name
         * and a code that exist nowhere — the same words and the same buttons
         * — so the answer says nothing about which of them exists.
         */
        $this->openAlpha();
        $answers = [];
        foreach (['مستشفى الشفاء', (string) $this->b1->public_code, 'مكتب دلتا', (string) $this->d1->public_code, 'مكتب غاما', 'لا يوجد شيء بهذا الاسم', 'ZZZZZZ'] as $typed) {
            $this->say(self::OPERATOR, $typed);
            $answers[$typed] = [$this->telegram->lastRenderedText(self::OPERATOR), array_keys($this->buttonsIn(self::OPERATOR))];
            $this->assertNull($this->conversation()->selected_entity_id, $typed);
            $this->assertSame(RequestRoutingStateMachine::STEP_ENTITY, $this->conversation()->step, $typed);
        }

        $this->assertCount(1, array_unique(array_map('serialize', $answers)), 'a branch outside the Classification was answered differently');
        // The answer is "not found", with ألفا's whole question under it — and
        // nothing of بيتا, غاما or دلتا.
        [$text, $buttons] = reset($answers);
        $this->assertSame($this->catalog->entitySearchNotFound(), $text);
        $this->assertSame(
            array_map(fn (Entity $e): string => EntityChoice::CALLBACK_PREFIX.$e->public_code, [$this->a1, $this->a2, $this->a3, $this->a4, $this->a5]),
            array_values(array_filter($buttons, fn (string $data): bool => str_starts_with($data, EntityChoice::CALLBACK_PREFIX))),
        );
        $sent = $this->everythingSentTo(self::OPERATOR);
        foreach ([$this->b1, $this->b2, $this->g1, $this->g2, $this->d1] as $outside) {
            $this->assertStringNotContainsString((string) $outside->public_code, $sent);
        }
    }

    public function test_a_classification_drawn_by_code_takes_codes_only(): void
    {
        // غاما never opted into names: its question asks for a code, a name
        // typed there is refused like a bad code, and the code still works.
        $this->startNewActivation();
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->gamma->id);
        $this->assertStringStartsWith($this->catalog->askEntityCode(), (string) $this->telegram->lastRenderedText(self::OPERATOR));

        $this->say(self::OPERATOR, 'مكتب غاما');
        $this->assertSame($this->catalog->placeCodeUnavailable(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull($this->conversation()->selected_entity_id);
        // A refused branch is not the Place question: no «بدون جهة فرعية» here.
        $this->assertSame([], $this->buttonsIn(self::OPERATOR));
        $this->assertStringNotContainsString('مكتب غاما', implode("\n", array_map(fn ($m): string => (string) $m->text, $this->telegram->renderHistoryFor(self::OPERATOR))));

        $this->say(self::OPERATOR, (string) $this->g1->public_code);
        $this->assertSame($this->g1->id, $this->selectedEntity());
    }

    // ---- a Sender and a Supervisor are unchanged -----------------------------------------------

    public function test_a_sender_and_a_supervisor_still_answer_the_branch_question_by_button_or_code(): void
    {
        foreach ([self::SENDER, self::SUPERVISOR] as $chat) {
            $this->startNewActivation($chat);
            $this->assertNull($this->conversation($chat)->selected_classification_id);
            // The question they always had: named buttons, no word of typing a name.
            $this->assertSame($this->catalog->askEntityChoice(), $this->telegram->lastRenderedText($chat));
            $this->assertArrayNotHasKey(EntityChoice::PAGE_CALLBACK_PREFIX.'0', $this->buttonsIn($chat));

            // A name typed is what it always was: a code that cannot be used.
            $this->say($chat, 'مستشفى الزهور');
            $this->assertSame($this->catalog->placeCodeUnavailable(), $this->telegram->lastRenderedText($chat), $chat);
            $this->assertNull($this->conversation($chat)->selected_entity_id, $chat);
            $this->assertArrayNotHasKey(EntityChoice::NO_PLACE_CALLBACK, $this->buttonsIn($chat), $chat);

            $this->say($chat, (string) $this->a2->public_code);
            $this->assertSame($this->a2->id, $this->selectedEntity($chat), $chat);
        }
    }

    // ---- authority is re-read after a search ---------------------------------------------------

    public function test_a_candidate_tapped_after_the_classification_is_revoked_restarts(): void
    {
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة النور');
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);

        $this->press(self::OPERATOR, EntityChoice::CALLBACK_PREFIX.$this->a3->public_code);

        $this->assertSame($this->catalog->routingRestart(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull($this->conversation()->selected_entity_id);
    }

    public function test_a_candidate_moved_to_another_classification_is_not_found_rather_than_followed(): void
    {
        // A3 moves to بيتا — which the Operator also serves — after it was
        // offered. Tapping it does not follow it there.
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة النور');
        $this->a3->forceFill(['classification_id' => $this->beta->id])->save();

        $this->press(self::OPERATOR, EntityChoice::CALLBACK_PREFIX.$this->a3->public_code);

        $this->assertSame($this->catalog->entitySearchNotFound(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertNull($this->conversation()->selected_entity_id);

        // The control: A2, still in ألفا, is taken.
        $this->say(self::OPERATOR, (string) $this->a2->public_code);
        $this->assertSame($this->a2->id, $this->selectedEntity());
    }

    public function test_a_branch_chosen_by_name_is_not_filed_once_its_classification_is_revoked_or_it_is_deactivated(): void
    {
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة الأمل');
        $this->assertSame($this->a4->id, $this->selectedEntity());
        $this->operatorRow->assignedClassifications()->detach($this->alpha->id);
        $this->assertNull($this->finish());

        $this->operatorRow->assignedClassifications()->syncWithoutDetaching([$this->alpha->id]);
        $this->openAlpha();
        $this->say(self::OPERATOR, 'alpha clinic');
        $this->assertSame($this->a5->id, $this->selectedEntity());
        $this->a5->forceFill(['is_active' => false])->save();
        $this->assertNull($this->finish());

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_all_branches_goes_back_to_the_whole_question_inside_the_classification(): void
    {
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة النور');
        $this->press(self::OPERATOR, EntityChoice::PAGE_CALLBACK_PREFIX.'0');

        $this->assertSame([RequestRoutingStateMachine::STEP_ENTITY, $this->alpha->id], [$this->conversation()->step, (int) $this->conversation()->selected_classification_id]);
        $this->assertSame($this->catalog->askEntityChoice(false, true), $this->telegram->lastRenderedText(self::OPERATOR));
        // The whole list again; the two same-named branches still carry codes.
        $buttons = $this->buttonsIn(self::OPERATOR);
        $this->assertSame(
            array_map(fn (Entity $e): string => EntityChoice::CALLBACK_PREFIX.$e->public_code, [$this->a1, $this->a2, $this->a3, $this->a4, $this->a5]),
            array_keys($buttons),
        );
        $this->assertSame('مدرسة النور · '.$this->a3->public_code, $buttons[EntityChoice::CALLBACK_PREFIX.$this->a3->public_code]);
        $this->assertSame('مستشفى الزهور', $buttons[EntityChoice::CALLBACK_PREFIX.$this->a1->public_code]);
    }

    // ---- the Place stays optional --------------------------------------------------------------

    public function test_the_place_after_a_branch_chosen_by_name_behaves_as_before(): void
    {
        // None: filed against the branch alone.
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مدرسة الأمل');
        $none = $this->finish();

        // Several: asked, with «بدون جهة فرعية»; another branch's place cannot
        // move the request or answer for this branch.
        $this->openAlpha();
        $this->say(self::OPERATOR, 'مستشفى الزهور');
        $this->assertSame([EntityChoice::NO_PLACE_CALLBACK => EntityChoice::NO_PLACE_LABEL], $this->buttonsIn(self::OPERATOR));
        $this->say(self::OPERATOR, (string) $this->b1Only->public_code);
        $this->assertSame($this->catalog->placeCodeUnavailable(), $this->telegram->lastRenderedText(self::OPERATOR));
        $this->assertSame([$this->a1->id, null], [$this->selectedEntity(), $this->conversation()->selected_distribution_place_id]);
        // The refusal keeps «بدون جهة فرعية» on screen; typed, it is the
        // same answer.
        $this->assertSame([EntityChoice::NO_PLACE_CALLBACK => EntityChoice::NO_PLACE_LABEL], $this->buttonsIn(self::OPERATOR));
        $this->say(self::OPERATOR, EntityChoice::NO_PLACE_LABEL);
        $several = $this->finish();

        $this->assertSame([$this->alpha->id, $this->a4->id, null], $this->destinationOf($none));
        $this->assertSame([$this->alpha->id, $this->a1->id, null], $this->destinationOf($several));
    }

    // ---- the web ---------------------------------------------------------------------------------

    public function test_the_web_refuses_a_branch_or_place_outside_the_chosen_classification_and_files_without_a_place(): void
    {
        $this->signInVerified($this->operator);

        foreach ([
            ['entity_id' => $this->b2->id],
            ['entity_id' => $this->a1->id, 'public_code' => $this->b1Only->public_code],
            ['entity_id' => $this->a2->id, 'public_code' => $this->a3Only->public_code],
        ] as $forged) {
            $this->fileOnTheWeb(['classification_id' => $this->alpha->id] + $forged)
                ->assertStatus(422)->assertJsonPath('code', 'place_unavailable');
        }
        $this->assertSame(0, IntakeSubmission::query()->count());

        $filed = IntakeSubmission::query()->findOrFail(
            $this->fileOnTheWeb(['classification_id' => $this->alpha->id, 'entity_id' => $this->a4->id])->assertCreated()->json('request.id'),
        );
        $this->assertSame([$this->alpha->id, $this->a4->id, null], $this->destinationOf($filed));
    }

    // ---- helpers -----------------------------------------------------------------------------

    /** «تفعيل جديد» to the Classification question, then ألفا. */
    private function openAlpha(): void
    {
        $this->startNewActivation();
        $this->press(self::OPERATOR, ClassificationChoice::CALLBACK_PREFIX.$this->alpha->id);
    }

    private function startNewActivation(string $chat = self::OPERATOR): void
    {
        IntakeConversation::query()->where('telegram_id', $chat)->delete();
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

    /** The rest of «تفعيل جديد»; the request filed, or null. */
    private function finish(string $chat = self::OPERATOR): ?IntakeSubmission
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
            'identifier_value' => 'M1HT'.(++$this->serial),
            'holder_name' => 'Ahmad Ali',
            'priority' => 'normal',
        ]);
    }

    private function conversation(string $chat = self::OPERATOR): IntakeConversation
    {
        return IntakeConversation::query()->where('telegram_id', $chat)->firstOrFail();
    }

    private function selectedEntity(string $chat = self::OPERATOR): ?int
    {
        $id = $this->conversation($chat)->selected_entity_id;

        return $id === null ? null : (int) $id;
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

    /** @return array<string,string> bare callback => caption, for the last keyboard */
    private function buttonsIn(string $chat): array
    {
        $buttons = [];
        foreach ($this->telegram->lastRenderedKeyboard($chat) ?? [] as $row) {
            foreach ($row as $button) {
                $buttons[CustomerCallback::parse($button['callback_data'])[0]] = $button['text'];
            }
        }

        return $buttons;
    }

    /** @return list<string> the branch buttons on the last keyboard, bare, in order */
    private function branchButtonsIn(string $chat): array
    {
        return array_values(array_filter(
            array_keys($this->buttonsIn($chat)),
            fn (string $data): bool => str_starts_with($data, EntityChoice::CALLBACK_PREFIX),
        ));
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

    private function classification(string $name, bool $names): Classification
    {
        $classification = Classification::create(['name' => $name]);
        $classification->forceFill(['telegram_show_entity_names' => $names])->save();

        return $classification->fresh();
    }

    private function person(string $role, string $chat): User
    {
        $user = User::factory()->create(['email' => $role.'-'.$chat.'@search.test']);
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
