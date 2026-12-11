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
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use App\Modules\StarlinkIntake\Services\Telegram\CustomerCallback;
use App\Platform\Auth\Services\PlatformPermissionService;
use App\Platform\Console\GrantExplicitPermissionCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A Classification may let its own branches be named in Telegram.
 *
 * The platform rule is that no hierarchy name crosses that channel: a
 * destination is chosen by a six-character public code the server resolves,
 * because every byte of a Telegram message sits in a third party's storage and
 * in a chat history on a phone this company does not administer.
 * `TelegramCarriesNoHierarchyTest` still enforces that for everything else.
 *
 * `classifications.telegram_show_entity_names` is the owner's exception, and
 * the tests here are about how narrow it is. It covers Entities and not
 * Classifications or Distribution Places; it applies where somebody is being
 * asked to choose a branch and nowhere else; it never widens the set of
 * branches offered; and it changes a caption, never an identifier.
 *
 * ## The identifier is the thing to watch
 *
 * A name can be edited between the moment a button is drawn and the moment it
 * is tapped. Every button carries the public code, so the label is text that
 * was true when it was drawn and is never read back — which is what
 * `test_a_button_still_resolves_after_the_branch_is_renamed` exists to prove.
 */
final class ClassificationEntityNameDisplayTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '7100200';

    private const NORTH_NAME = 'إدارة الإعلام';

    private const SOUTH_NAME = 'إدارة الشؤون';

    private Classification $named;

    private Classification $coded;

    private Entity $north;

    private Entity $south;

    private Entity $foreign;

    private User $senderUser;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        $this->named = Classification::create(['name' => 'شركة الشام']);
        $this->coded = Classification::create(['name' => 'شركة الفرات']);

        $this->north = $this->entityFor($this->named, self::NORTH_NAME);
        $this->south = $this->entityFor($this->named, self::SOUTH_NAME);
        $this->foreign = $this->entityFor($this->coded, 'فرع الفرات');

        // Two Places per branch, so the place question is always asked. A
        // branch with one is auto-selected and the step never happens, which
        // would make a test about the place step pass without running it.
        foreach ([$this->north, $this->south, $this->foreign] as $entity) {
            $this->placeFor($entity, 'مدرسة '.$entity->name);
            $this->placeFor($entity, 'مخزن '.$entity->name);
        }

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->foreign = $this->foreign->fresh();

        $this->linkSender([$this->north, $this->south]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // -- 6, 7, 20: the flag is off ---------------------------------------------

    public function test_a_classification_defaults_to_codes(): void
    {
        // The migration's whole promise: an estate that never heard of this
        // setting behaves exactly as it did.
        $this->assertFalse($this->named->fresh()->telegram_show_entity_names);
        // Read back rather than trusting the in-memory model: the default is
        // the column's, so an unrefreshed instance has nothing to report.
        $this->assertFalse(Classification::create(['name' => 'شركة جديدة'])->fresh()->telegram_show_entity_names);
    }

    public function test_the_entity_question_still_lists_codes_when_the_flag_is_off(): void
    {
        $this->askForBranch();

        $this->assertStringContainsString((string) $this->north->public_code, $this->lastText());
        $this->assertStringContainsString((string) $this->south->public_code, $this->lastText());
        $this->assertStringNotContainsString(self::NORTH_NAME, $this->lastText());
        $this->assertNull($this->lastKeyboard(), 'a keyboard appeared for a classification that did not ask for one');
    }

    public function test_a_typed_code_still_files_the_request_when_the_flag_is_off(): void
    {
        $submission = $this->fileByTypingCodes();

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    // -- 8, 9, 10: the flag is on ----------------------------------------------

    public function test_the_entity_question_offers_names_as_buttons_when_the_flag_is_on(): void
    {
        $this->enableNames($this->named);

        $this->askForBranch();

        $labels = array_column(array_merge(...(array) $this->lastKeyboard()), 'text');
        $this->assertSame([self::NORTH_NAME, self::SOUTH_NAME], $labels);

        // The names are on the buttons and not in the message body, which is
        // what is mirrored into the classification's relay group.
        $this->assertStringNotContainsString(self::NORTH_NAME, $this->lastText());
        $this->assertStringNotContainsString((string) $this->north->public_code, $this->lastText());
    }

    public function test_the_button_carries_the_code_and_never_the_name(): void
    {
        $this->enableNames($this->named);

        $this->askForBranch();

        $callbacks = array_column(array_merge(...(array) $this->lastKeyboard()), 'callback_data');
        // The revision the screen was drawn at rides along; the payload under it
        // is still the public code and nothing else, which is what this asserts.
        $payloads = array_map(fn (string $data): string => CustomerCallback::parse($data)[0], $callbacks);
        $this->assertSame([
            EntityChoice::CALLBACK_PREFIX.$this->north->public_code,
            EntityChoice::CALLBACK_PREFIX.$this->south->public_code,
        ], $payloads);
        foreach ($callbacks as $data) {
            $this->assertNotNull(CustomerCallback::parse($data)[1], 'a branch button was drawn without a revision');
        }

        foreach ($callbacks as $callback) {
            $this->assertStringNotContainsString(self::NORTH_NAME, $callback);
            $this->assertStringNotContainsString(self::SOUTH_NAME, $callback);
            // Nor an internal id, which would be a different kind of leak and
            // would also make the callback unresolvable by a typed answer.
            $this->assertStringNotContainsString((string) $this->north->id, $callback);
        }
    }

    public function test_tapping_a_named_button_files_against_that_branch(): void
    {
        $this->enableNames($this->named);
        $submission = $this->fileByTappingTheBranch($this->south);

        $this->assertNotNull($submission, 'the tapped branch produced no request');
        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertSame($this->named->id, $submission->classification_id);
    }

    // -- 16, 17, 18: renames ---------------------------------------------------

    public function test_a_button_still_resolves_after_the_branch_is_renamed(): void
    {
        /*
         * The race this design exists to survive: a button is drawn, an admin
         * renames the branch, and the button is tapped afterwards.
         *
         * It must reach the same branch. A callback carrying the caption would
         * either fail to match anything or — worse — match whichever branch had
         * since been given that name.
         */
        $this->enableNames($this->named);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $drawn = array_merge(...(array) $this->lastKeyboard());
        $southButton = $drawn[1];
        $this->assertSame(self::SOUTH_NAME, $southButton['text']);

        // A different branch takes the caption the button still shows, so a
        // name-based match would now resolve to the wrong row.
        $this->south->forceFill(['name' => 'اسم جديد تماماً'])->save();
        $this->north->forceFill(['name' => self::SOUTH_NAME])->save();

        $this->send($service, $this->tap($southButton['callback_data']));
        $this->send($service, $this->update((string) $this->placeCodeIn($this->south)));
        $this->answerTail($service);

        $submission = IntakeSubmission::query()->latest('id')->first();
        $this->assertNotNull($submission);
        $this->assertSame($this->south->id, $submission->entity_id, 'a rename moved the request to another branch');
    }

    // -- 12, 13, 14: scope and privacy -----------------------------------------

    public function test_a_branch_outside_the_senders_grants_is_never_named(): void
    {
        // Both classifications name their branches. The sender holds grants in
        // one of them, so the other's names must not appear — the flag decides
        // how an authorised branch is drawn, never which branches exist.
        $this->enableNames($this->named);
        $this->enableNames($this->coded);

        $this->askForBranch();

        $rendered = json_encode($this->lastKeyboard(), JSON_UNESCAPED_UNICODE).$this->lastText();
        $this->assertStringNotContainsString('فرع الفرات', $rendered);
        $this->assertStringNotContainsString((string) $this->foreign->public_code, $rendered);
    }

    public function test_only_the_granted_branches_are_named(): void
    {
        $this->enableNames($this->named);
        // A third branch in the same classification that this sender does not
        // hold. Same classification, same flag, still not theirs.
        $unheld = $this->entityFor($this->named, 'فرع غير ممنوح');
        $this->placeFor($unheld, 'مكان');
        app(EntityPublicCodeService::class)->backfill(true);

        $this->askForBranch();

        $labels = array_column(array_merge(...(array) $this->lastKeyboard()), 'text');
        $this->assertSame([self::NORTH_NAME, self::SOUTH_NAME], $labels);
        $this->assertNotContains('فرع غير ممنوح', $labels);
    }

    // -- 15: two classifications, decided independently ------------------------

    public function test_a_mixed_prompt_draws_each_branch_the_way_its_own_classification_asked(): void
    {
        /*
         * Somebody whose branches span both classifications is asked one
         * question listing branches from each, and the two halves are rendered
         * differently in that one prompt.
         *
         * A Sender holding `submit-anywhere`, because that is the identity
         * still offered such a list. A Telegram Sender profile is otherwise
         * Classification-bound — `authorizedEntitiesFor()` confines it to the
         * classification on its `intake_senders` row — and an Operator of both
         * classifications, the identity these tests used before, is now asked
         * which Classification first (owner, 2026-10-21;
         * `test_an_operator_of_both_is_asked_the_classification_by_its_branches`).
         * The mixed list is the only shape that proves the policy is read per
         * branch rather than once per prompt.
         *
         * The opted-out half keeps the behaviour it has always had: its codes
         * are printed in the message and typed back. It does NOT become a
         * button captioned with a code — that is a different interaction, and
         * not one that classification agreed to by leaving the setting off.
         */
        $this->enableNames($this->named);
        $chat = $this->senderFilingAnywhere();

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $chat));
        $this->send($service, $this->update('M1HT12345678', $chat));

        // The opted-in branches: named buttons, canonical code in the callback.
        $buttons = [];
        foreach (array_merge(...(array) $this->lastKeyboard()) as $button) {
            $buttons[CustomerCallback::parse($button['callback_data'])[0]] = $button['text'];
        }
        $this->assertSame(self::NORTH_NAME, $buttons[EntityChoice::CALLBACK_PREFIX.$this->north->public_code]);
        $this->assertSame(self::SOUTH_NAME, $buttons[EntityChoice::CALLBACK_PREFIX.$this->south->public_code]);

        // The opted-out branch is on no button at all, by name or by code.
        $this->assertArrayNotHasKey(EntityChoice::CALLBACK_PREFIX.$this->foreign->public_code, $buttons);
        $this->assertNotContains((string) $this->foreign->public_code, $buttons);
        $this->assertNotContains('فرع الفرات', $buttons);

        // It is in the body as a code, the way it always was — and the opted-in
        // branches are not, so their names stay out of the relay mirror.
        $this->assertStringContainsString((string) $this->foreign->public_code, $this->lastText());
        $this->assertStringNotContainsString('فرع الفرات', $this->lastText());
        $this->assertStringNotContainsString((string) $this->north->public_code, $this->lastText());
        $this->assertStringNotContainsString(self::NORTH_NAME, $this->lastText());
    }

    public function test_both_halves_of_a_mixed_prompt_reach_their_own_branch(): void
    {
        /*
         * The other half of the previous test: not just what is drawn, but that
         * each path files against the branch it names. A tapped button and a
         * typed code end at the same `apply()`, so the difference is
         * presentation and nothing else.
         */
        $this->enableNames($this->named);
        $chat = $this->senderFilingAnywhere();

        // Tapped, from the named half.
        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $chat));
        $this->send($service, $this->update('M1HT12345678', $chat));
        $this->send($service, $this->tap(EntityChoice::CALLBACK_PREFIX.$this->north->public_code, $chat));
        $this->send($service, $this->update($this->placeCodeIn($this->north), $chat));
        $this->answerTail($service, chat: $chat);

        $tapped = IntakeSubmission::query()->latest('id')->first();
        $this->assertNotNull($tapped, 'the tapped named branch filed nothing');
        $this->assertSame($this->north->id, $tapped->entity_id);

        // Typed, from the code-only half.
        $this->send($service, $this->update('/جديد', $chat));
        $this->send($service, $this->update('4PBA00000038', $chat));
        $this->send($service, $this->update((string) $this->foreign->public_code, $chat));
        $this->send($service, $this->update($this->placeCodeIn($this->foreign), $chat));
        $this->answerTail($service, chat: $chat);

        $typed = IntakeSubmission::query()->latest('id')->first();
        $this->assertNotNull($typed, 'the typed code filed nothing');
        $this->assertSame($this->foreign->id, $typed->entity_id);
        $this->assertNotSame($tapped->id, $typed->id);
    }

    public function test_a_code_only_prompt_is_untouched_by_the_feature(): void
    {
        // The control at the other end: a list spanning classifications that
        // all left the setting off is exactly what it was before any of this.
        $chat = $this->senderFilingAnywhere();

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $chat));
        $this->send($service, $this->update('M1HT12345678', $chat));

        $this->assertNull($this->lastKeyboard(), 'a keyboard appeared for classifications that did not ask for one');
        foreach ([$this->north, $this->south, $this->foreign] as $entity) {
            $this->assertStringContainsString((string) $entity->public_code, $this->lastText());
            $this->assertStringNotContainsString((string) $entity->name, $this->lastText());
        }
    }

    public function test_an_operator_of_both_is_asked_the_classification_by_its_name(): void
    {
        /*
         * An Operator of both classifications is asked which one first (owner,
         * 2026-10-21). The buttons name the two Classifications: they are this
         * Operator's own, and naming them on this one question is the owner's
         * exception to "no Classification name on Telegram". They were drawn
         * by their branches until the owner ruled that; the names are still
         * captions only — the buttons carry ids, the text above them names
         * nothing, and no branch is shown before a Classification is chosen.
         */
        $this->enableNames($this->named);
        $chat = $this->linkOperator([$this->named, $this->coded]);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $chat));
        $this->send($service, $this->update('M1HT12345678', $chat));

        $buttons = [];
        foreach (array_merge(...(array) $this->lastKeyboard()) as $button) {
            $buttons[CustomerCallback::parse($button['callback_data'])[0]] = $button['text'];
        }
        $this->assertSame([
            ClassificationChoice::CALLBACK_PREFIX.$this->named->id => $this->named->name,
            ClassificationChoice::CALLBACK_PREFIX.$this->coded->id => $this->coded->name,
        ], $buttons);

        // The names are captions, never text, and no branch is shown yet —
        // the question is answered by the buttons.
        foreach ([$this->named->name, $this->coded->name] as $classificationName) {
            $this->assertStringNotContainsString($classificationName, $this->allText());
        }
        foreach ([self::NORTH_NAME, (string) $this->north->public_code, (string) $this->foreign->public_code] as $branch) {
            $this->assertStringNotContainsString($branch, $this->lastText().implode("\n", $buttons));
        }

        // Choosing the opted-in one offers its branches, by name, and nothing
        // of the other's.
        $this->send($service, $this->tap(ClassificationChoice::CALLBACK_PREFIX.$this->named->id, $chat));
        $labels = array_column(array_merge(...(array) $this->lastKeyboard()), 'text');
        $this->assertSame([self::NORTH_NAME, self::SOUTH_NAME], $labels);
        $this->assertStringNotContainsString((string) $this->foreign->public_code, $this->lastText());
    }

    public function test_turning_it_on_for_one_classification_leaves_the_other_alone(): void
    {
        // The same rule from the sender's side, where the prompt is never
        // mixed: two senders, one classification each, one setting changed.
        $this->enableNames($this->named);
        $otherChat = $this->linkSenderTo($this->coded, [$this->foreign], '7100999');

        $this->askForBranch();
        $this->assertNotNull($this->lastKeyboard(), 'the opted-in classification lost its buttons');

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $otherChat));
        $this->send($service, $this->update('M1HT12345678', $otherChat));

        // One branch, so this classification is never asked which — the point
        // is only that nothing about it changed. Its request still resolves by
        // code and its name is nowhere in the exchange.
        $this->assertStringNotContainsString('فرع الفرات', $this->allText());
    }

    // -- 11: places are not part of this ---------------------------------------

    public function test_distribution_places_keep_their_codes(): void
    {
        $this->enableNames($this->named);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $this->send($service, $this->tap(EntityChoice::CALLBACK_PREFIX.$this->north->public_code));

        // The place question: codes in the body, no place names anywhere. Its
        // one button is «بدون جهة فرعية» (owner, 2026-10-20: a Place is
        // optional), which names no Place and carries no code — the Places
        // themselves never become buttons, captioned or not.
        $keyboard = $this->lastKeyboard();
        $this->assertSame([[[
            'text' => EntityChoice::NO_PLACE_LABEL,
            'callback_data' => EntityChoice::NO_PLACE_CALLBACK,
        ]]], array_map(
            fn (array $row): array => array_map(
                fn (array $button): array => ['text' => $button['text'], 'callback_data' => explode('~', $button['callback_data'])[0]],
                $row,
            ),
            $keyboard ?? [],
        ), 'the place step grew Place buttons');
        $this->assertStringContainsString((string) $this->placeCodeIn($this->north), $this->lastText());
        foreach ($this->north->distributionPlaces as $place) {
            $this->assertStringNotContainsString((string) $place->name, $this->lastText());
        }
    }

    // -- the review ------------------------------------------------------------

    public function test_the_review_names_the_branch_only_when_the_flag_is_on(): void
    {
        $this->enableNames($this->named);
        $this->fileByTappingTheBranch($this->north, send: false);

        $this->assertStringContainsString(self::NORTH_NAME, $this->lastText());
        // The place is still a code and the classification is still absent.
        $this->assertStringContainsString((string) $this->placeCodeIn($this->north), $this->lastText());
        $this->assertStringNotContainsString('شركة الشام', $this->lastText());
    }

    public function test_the_review_stays_code_only_when_the_flag_is_off(): void
    {
        // The control. Without it the assertion above would pass on a review
        // that always named the branch.
        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $this->send($service, $this->update((string) $this->north->public_code));
        $this->send($service, $this->update((string) $this->placeCodeIn($this->north)));
        $this->answerTail($service, send: false);

        $this->assertStringNotContainsString(self::NORTH_NAME, $this->lastText());
        $this->assertStringContainsString((string) $this->placeCodeIn($this->north), $this->lastText());
    }

    // -- fallbacks -------------------------------------------------------------

    public function test_a_branch_with_an_unusable_name_falls_back_to_its_code(): void
    {
        /*
         * Written past the model on purpose.
         *
         * `NormalizesName` refuses a blank name, so this is not a state the
         * application can reach — which is exactly why the fallback is worth
         * pinning: it exists for a row that got there some other way, and a
         * blank button is not something a person can choose.
         */
        $this->enableNames($this->named);
        DB::table('entities')->where('id', $this->north->id)->update(['name' => '   ']);

        $this->askForBranch();

        $labels = array_column(array_merge(...(array) $this->lastKeyboard()), 'text');
        $this->assertSame([(string) $this->north->public_code, self::SOUTH_NAME], $labels);
    }

    public function test_a_very_long_name_is_cut_for_the_button_and_kept_in_the_database(): void
    {
        $this->enableNames($this->named);
        $long = str_repeat('ن', 120);
        $this->north->forceFill(['name' => $long])->save();

        $this->askForBranch();

        $labels = array_column(array_merge(...(array) $this->lastKeyboard()), 'text');
        $this->assertSame(EntityChoice::LABEL_LIMIT, mb_strlen($labels[0]));
        $this->assertStringEndsWith('…', $labels[0]);
        $this->assertSame($long, $this->north->fresh()->name, 'the stored name was truncated');
    }

    // -- the wording follows what is on screen ---------------------------------

    public function test_an_all_code_prompt_keeps_the_exact_wording_it_always_had(): void
    {
        // The question this flow has always asked. It is right while the only
        // way to answer is to type a code, and it must not drift because a
        // different classification somewhere else opted into names.
        $this->askForBranch();

        $this->assertStringContainsString(
            'أرسل رمز الجهة التي تريد تقديم الطلب عنها (٦ خانات).',
            $this->lastText(),
        );
        $this->assertStringContainsString('«جهاتي ومواقعي»', $this->lastText());
    }

    public function test_an_all_named_prompt_asks_for_the_branch_not_for_a_code(): void
    {
        /*
         * "Send the six-character code" in front of a keyboard of named buttons
         * describes an input the person is not being offered, and sends them to
         * a page to look up something they can see.
         */
        $this->enableNames($this->named);

        $this->askForBranch();

        $this->assertSame('اختر الجهة التي تريد تقديم الطلب عنها.', $this->lastText());
        $this->assertStringNotContainsString('٦ خانات', $this->lastText());
        // And the neutral wording still carries no branch name.
        $this->assertStringNotContainsString(self::NORTH_NAME, $this->lastText());
        $this->assertStringNotContainsString(self::SOUTH_NAME, $this->lastText());
    }

    public function test_a_mixed_prompt_is_neutral_and_still_explains_its_codes(): void
    {
        // Some branches are buttons and some are codes, so the wording asks for
        // the branch and keeps the sentence that explains where codes come
        // from — the half that is still typed needs it.
        $this->enableNames($this->named);
        $chat = $this->senderFilingAnywhere();

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد', $chat), $chat);
        $this->send($service, $this->update('M1HT12345678', $chat), $chat);

        $this->assertStringContainsString('اختر الجهة التي تريد تقديم الطلب عنها.', $this->lastText());
        $this->assertStringContainsString('«جهاتي ومواقعي»', $this->lastText());
        $this->assertStringNotContainsString('أرسل رمز الجهة التي تريد', $this->lastText());

        // The body names nothing: the opted-in branches are on buttons and the
        // opted-out one is a code.
        foreach ([self::NORTH_NAME, self::SOUTH_NAME, 'فرع الفرات'] as $name) {
            $this->assertStringNotContainsString($name, $this->lastText());
        }
        $this->assertStringContainsString((string) $this->foreign->public_code, $this->lastText());
    }

    // -- pagination ------------------------------------------------------------
    //
    // A Classification that asked for names asked for them at every size. The
    // keyboard pages rather than growing, and it never falls back to codes:
    // showing somebody twenty-one branches as codes would show them the exact
    // thing their Classification decided they should not have to read.

    public function test_a_long_branch_list_pages_instead_of_showing_codes(): void
    {
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $this->askForBranch();

        $rows = (array) $this->lastKeyboard();
        $this->assertNotNull($this->lastKeyboard(), 'a long list fell back to something without buttons');

        // One page of branches plus a pager row.
        $this->assertCount(EntityChoice::PAGE_SIZE + 1, $rows);
        foreach (array_slice($rows, 0, EntityChoice::PAGE_SIZE) as $row) {
            $this->assertStringStartsWith(EntityChoice::CALLBACK_PREFIX, $row[0]['callback_data']);
        }

        // And not one public code anywhere in the body.
        foreach ($this->allBranchCodes() as $code) {
            $this->assertStringNotContainsString($code, $this->lastText());
        }
    }

    public function test_next_and_previous_move_between_pages(): void
    {
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $first = $this->branchLabels();

        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'1'));
        $second = $this->branchLabels();
        $this->assertNotSame($first, $second, 'Next redrew the same page');
        $this->assertSame([], array_intersect($first, $second), 'two pages showed the same branch');

        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'0'));
        $this->assertSame($first, $this->branchLabels(), 'Previous did not return to the first page');
    }

    public function test_a_pager_button_from_the_previous_page_is_refused(): void
    {
        /*
         * Pagination is the case a step-shaped staleness check cannot see.
         *
         * Page 1 and page 2 are the same step, on the same message, for the same
         * conversation — everything a step or a message id could compare is
         * identical, and only the revision differs. Without it, page 1's Next is
         * still live under page 2 and taps forward from where the requester is
         * not.
         */
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('ut00508d06-01c9851c-18cf9437'));

        // Next, as it was drawn on the first page. Kept, then left behind.
        $stalePagerButton = $this->currentCallbackFor(EntityChoice::PAGE_CALLBACK_PREFIX.'1');

        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'1'));
        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'2'));
        $lastPage = $this->branchLabels();

        // Two renders later, that button still points at the middle page. It
        // must not take the requester there from where they now are.
        $this->send($service, $this->tapRaw($stalePagerButton));

        $this->assertSame($lastPage, $this->branchLabels(), 'a pager button from an earlier render moved the list');
    }

    public function test_the_pager_names_no_branch(): void
    {
        // Navigation carries a page number and nothing else. A name in a
        // callback would be a name the server could be asked to route on.
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $this->askForBranch();

        $rows = (array) $this->lastKeyboard();
        $pager = end($rows);
        foreach ($pager as $button) {
            $this->assertStringStartsWith(EntityChoice::PAGE_CALLBACK_PREFIX, $button['callback_data']);
            $this->assertStringNotContainsString(self::NORTH_NAME, $button['callback_data']);
            $this->assertMatchesRegularExpression('/^nb:page:(\d+|noop)$/', CustomerCallback::parse($button['callback_data'])[0]);
        }
    }

    public function test_a_branch_on_the_second_page_files_correctly(): void
    {
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'1'));

        $chosen = ((array) $this->lastKeyboard())[0][0];
        $code = substr(CustomerCallback::parse($chosen['callback_data'])[0], strlen(EntityChoice::CALLBACK_PREFIX));
        $entity = Entity::query()->where('public_code', $code)->firstOrFail();

        $this->send($service, $this->tap($chosen['callback_data']));
        $this->send($service, $this->update($this->placeCodeIn($entity)));
        $this->answerTail($service);

        $submission = IntakeSubmission::query()->latest('id')->first();
        $this->assertNotNull($submission);
        $this->assertSame($entity->id, $submission->entity_id);
    }

    public function test_a_stale_page_tap_cannot_show_a_branch_the_actor_has_lost(): void
    {
        /*
         * The keyboard is drawn while they hold twenty-one branches, their
         * grants are cut to two, and then they tap Next.
         *
         * The page number carries no Entity, so the second page is rebuilt from
         * whatever they may file for now — which is one page, with no pager.
         */
        $this->enableNames($this->named);
        $extra = $this->makeBranches(21);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $revoked = $extra[0]->fresh();

        UserScopeGrant::query()
            ->where('user_id', $this->senderUser->id)
            ->whereNotIn('entity_id', [$this->north->id, $this->south->id])
            ->delete();

        $this->send($service, $this->tap(EntityChoice::PAGE_CALLBACK_PREFIX.'1'));

        $rendered = json_encode($this->lastKeyboard(), JSON_UNESCAPED_UNICODE).$this->lastText();
        $this->assertStringNotContainsString((string) $revoked->public_code, $rendered);
        $this->assertStringNotContainsString((string) $revoked->name, $rendered);
        $this->assertSame([self::NORTH_NAME, self::SOUTH_NAME], $this->branchLabels());
    }

    public function test_a_stale_entity_tap_is_refused_once_the_grant_is_gone(): void
    {
        // The button carries a real code, and the code is still real. What
        // changed is who may use it — which `authorizeFinalDestination()` asks
        // at the write, not when the keyboard was drawn.
        $this->enableNames($this->named);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));

        UserScopeGrant::query()
            ->where('user_id', $this->senderUser->id)
            ->where('entity_id', $this->south->id)
            ->delete();

        $this->send($service, $this->tap(EntityChoice::CALLBACK_PREFIX.$this->south->public_code));
        $this->send($service, $this->update($this->placeCodeIn($this->south)));
        $this->answerTail($service);

        $this->assertSame(0, IntakeSubmission::query()->count(), 'a revoked branch was still filed against');
    }

    public function test_the_page_counter_does_nothing(): void
    {
        $this->enableNames($this->named);
        $this->makeBranches(21);

        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $before = $this->branchLabels();

        $this->send($service, $this->tap(EntityChoice::PAGE_NOOP));

        // Nothing sent, so the last message is still the keyboard they had.
        $this->assertSame($before, $this->branchLabels());
    }

    // -- helpers ---------------------------------------------------------------

    /**
     * Send one update without the per-chat throttle deciding the test.
     *
     * The bot rate-limits a chat to a handful of updates a minute, which is
     * real behaviour and is exercised by its own tests. A paginated wizard is
     * two updates longer than an unpaginated one, so without this the tests
     * below would be measuring the limiter rather than the keyboard.
     *
     * @param  array<string,mixed>  $update
     */
    private function send(IntakeBotService $service, array $update, ?string $chat = null): void
    {
        $chat ??= self::CHAT;
        RateLimiter::clear('intake:'.$chat);
        RateLimiter::clear('intake-bot:'.$chat);
        $service->handle($update);
    }

    /**
     * Grow the sender's authorised set to `$total` branches.
     *
     * @return list<Entity> the ones added
     */
    private function makeBranches(int $total): array
    {
        $added = [];
        for ($i = count([$this->north, $this->south]); $i < $total; $i++) {
            $entity = $this->entityFor($this->named, "فرع رقم {$i}");
            // Two, so the place question is always asked. A branch with one
            // place is auto-selected and the step never happens, and a test
            // that then sends a place code has it read as the *next*
            // question's answer.
            $this->placeFor($entity, "مكان {$i}");
            $this->placeFor($entity, "مخزن {$i}");
            $this->grantEntity($entity);
            $added[] = $entity;
        }
        // Both backfills. A Place created straight through the model has no
        // public code — only `MasterDataService` issues one — and a branch
        // whose places cannot be named is a branch whose place step refuses
        // every code the test sends.
        app(EntityPublicCodeService::class)->backfill(true);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        return array_map(static fn (Entity $e): Entity => $e->fresh(), $added);
    }

    /** The branch buttons of the last keyboard, ignoring the pager row. */
    private function branchLabels(): array
    {
        $labels = [];
        foreach ((array) $this->lastKeyboard() as $row) {
            foreach ($row as $button) {
                if (str_starts_with((string) $button['callback_data'], EntityChoice::CALLBACK_PREFIX)) {
                    $labels[] = (string) $button['text'];
                }
            }
        }

        return $labels;
    }

    /** @return list<string> */
    private function allBranchCodes(): array
    {
        return Entity::query()
            ->where('classification_id', $this->named->id)
            ->pluck('public_code')
            ->filter()
            ->map(static fn ($code): string => (string) $code)
            ->values()
            ->all();
    }

    private function enableNames(Classification $classification): void
    {
        $classification->forceFill(['telegram_show_entity_names' => true])->save();
    }

    /** Walks to the branch question and leaves it on screen. */
    private function askForBranch(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
    }

    private function fileByTypingCodes(): ?IntakeSubmission
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $this->send($service, $this->update((string) $this->north->public_code));
        $this->send($service, $this->update((string) $this->placeCodeIn($this->north)));
        $this->answerTail($service);

        return IntakeSubmission::query()->latest('id')->first();
    }

    private function fileByTappingTheBranch(Entity $entity, bool $send = true): ?IntakeSubmission
    {
        $service = $this->app->make(IntakeBotService::class);
        $this->send($service, $this->update('/جديد'));
        $this->send($service, $this->update('M1HT12345678'));
        $this->send($service, $this->tap(EntityChoice::CALLBACK_PREFIX.$entity->public_code));
        $this->send($service, $this->update((string) $this->placeCodeIn($entity)));
        $this->answerTail($service, $send);

        return $send ? IntakeSubmission::query()->latest('id')->first() : null;
    }

    /** The questions after the destination: customer, device type, priority, send. */
    private function answerTail(IntakeBotService $service, bool $send = true, ?string $chat = null): void
    {
        $this->send($service, $this->update('Ahmad Ali', $chat), $chat);
        $this->send($service, $this->update('ميني', $chat), $chat);
        $this->send($service, $this->tap('rq:priority:normal', $chat), $chat);
        // The optional note stands between the last answer and the review, so
        // it is answered even when the caller only wants to look at the review.
        $this->send($service, $this->tap('nt:skip', $chat), $chat);
        if ($send) {
            $this->send($service, $this->tap('rv:send', $chat), $chat);
        }
    }

    private function placeCodeIn(Entity $entity): string
    {
        return (string) DistributionPlace::query()
            ->where('entity_id', $entity->id)
            ->orderBy('id')
            ->firstOrFail()
            ->public_code;
    }

    /** The text of the most recent outgoing message. */
    private function lastText(): string
    {
        return (string) ($this->lastSend()[1] ?? '');
    }

    /** The inline keyboard of the most recent outgoing message, if any. */
    private function lastKeyboard(): ?array
    {
        $keyboard = $this->lastSend()[3] ?? null;

        return is_array($keyboard) ? $keyboard : null;
    }

    /** @return array<int,mixed> */
    private function lastSend(): array
    {
        $calls = [];
        $this->telegram->assertRendered(function (...$args) use (&$calls): bool {
            $calls[] = $args;

            return true;
        });

        return $calls === [] ? [] : (array) end($calls);
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place->fresh();
    }

    private function grantEntity(Entity $entity): void
    {
        (new UserScopeGrant)->forceFill([
            'user_id' => $this->senderUser->id, 'entity_id' => $entity->id, 'granted_at' => now(),
        ])->save();
    }

    /** @param list<Entity> $entities */
    private function linkSender(array $entities): void
    {
        $this->senderUser = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
        ]);

        foreach ($entities as $entity) {
            $this->grantEntity($entity);
        }

        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => self::CHAT,
            'label' => 'مرسل',
            'classification_id' => $this->named->id,
            'entity_id' => $entities[0]->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }

    /**
     * An operator assigned to these classifications — asked which one first
     * when there is more than one (owner, 2026-10-21).
     *
     * @param  list<Classification>  $classifications
     */
    private function linkOperator(array $classifications): string
    {
        $chat = '7100777';
        $user = User::factory()->create();
        $user->forceFill([
            'role' => User::ROLE_EMPLOYEE,
            'telegram_chat_id' => $chat,
            'telegram_linked_at' => now(),
        ])->save();

        $operator = IntakeOperator::create([
            'user_id' => $user->id,
            'telegram_id' => $chat,
            'is_active' => true,
        ]);
        foreach ($classifications as $classification) {
            $operator->assignedClassifications()->syncWithoutDetaching([$classification->id]);
        }

        return $chat;
    }

    /**
     * The default sender, holding `starlink-intake.requests.submit-anywhere`:
     * the one identity still offered the branches of more than one
     * Classification in a single prompt, since an Operator of several is now
     * asked the Classification first.
     */
    private function senderFilingAnywhere(): string
    {
        $manager = User::factory()->create();
        $manager->forceFill(['role' => User::ROLE_ADMIN, 'is_admin' => true])->save();
        $permissions = app(PlatformPermissionService::class);
        $permissions->bootstrapGrant($manager, PlatformPermissionService::PERMISSIONS_MANAGE, app(GrantExplicitPermissionCommand::class));
        $permissions->grantExplicitPermission($manager->fresh(), $this->senderUser, PlatformPermissionService::INTAKE_REQUESTS_SUBMIT_ANYWHERE);

        return self::CHAT;
    }

    /**
     * A second sender, bound to another Classification.
     *
     * @param  list<Entity>  $entities
     */
    private function linkSenderTo(Classification $classification, array $entities, string $chat): string
    {
        $user = User::factory()->create(['role' => User::ROLE_SENDER, 'telegram_chat_id' => $chat]);
        foreach ($entities as $entity) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
            ])->save();
        }

        (new IntakeSender)->forceFill([
            'telegram_id' => $chat,
            'label' => 'مرسل آخر',
            'classification_id' => $classification->id,
            'entity_id' => $entities[0]->id,
            'user_id' => $user->id,
            'is_active' => true,
        ])->save();

        return $chat;
    }

    /** Every outgoing message body, joined. */
    private function allText(): string
    {
        $texts = [];
        $this->telegram->assertRendered(function (...$args) use (&$texts): bool {
            $texts[] = (string) ($args[1] ?? '');

            return true;
        });

        return implode('
', $texts);
    }

    /** @return array<string,mixed> */
    private function update(string $text, ?string $chat = null): array
    {
        $chat ??= self::CHAT;

        return ['message' => [
            'chat' => ['id' => $chat, 'type' => 'private'],
            'from' => ['id' => $chat, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data, ?string $chat = null): array
    {
        $chat ??= self::CHAT;

        return $this->tapRaw($this->customerCallback($chat, $data), $chat);
    }

    /** A tap carrying exactly this `callback_data`, stale revision and all. */
    private function tapRaw(string $data, ?string $chat = null): array
    {
        $chat ??= self::CHAT;

        return ['callback_query' => [
            'id' => 'cbq'.substr(md5($data.$chat), 0, 8),
            'from' => ['id' => $chat],
            'message' => ['chat' => ['id' => $chat, 'type' => 'private']],
            'data' => $data,
        ]];
    }

    /** The button as it is drawn right now, revision included. */
    private function currentCallbackFor(string $bare, ?string $chat = null): string
    {
        return $this->customerCallback($chat ?? self::CHAT, $bare);
    }
}
