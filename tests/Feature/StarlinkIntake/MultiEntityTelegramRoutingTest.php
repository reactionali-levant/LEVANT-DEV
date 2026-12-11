<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\EntityDistributionPlaceAssignment;
use App\Modules\Accounts\Models\UserScopeGrant;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\IntakeBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Tests\Support\Telegram\FakeIntakeTelegramClient;
use Tests\Support\Telegram\InteractsWithIntakeTelegram;
use Tests\TestCase;

/**
 * A sender who covers more than one branch, over Telegram.
 *
 * `EntityBoundTelegramIntakeTest` covers the single-branch sender, whose flow is
 * unchanged. This file is the case that flow could not express, and the two
 * facts it turns on are worth restating because everything here follows from
 * them:
 *
 *  - **a sender may hold several Entities**, so which one a request is for is a
 *    question rather than a fact about the person, and
 *  - **a Place may serve several Entities**, so `distribution_place_id` no
 *    longer determines `entity_id` and a place code alone cannot say where a
 *    request was going.
 *
 * The destination is therefore the pair, chosen in that order, and the
 * confidentiality rule from the single-branch case still holds throughout: the
 * bot sends public codes and never a classification, entity or place name.
 */
final class MultiEntityTelegramRoutingTest extends TestCase
{
    use InteractsWithIntakeTelegram;
    use MockeryPHPUnitIntegration;
    use RefreshDatabase;

    private const CHAT = '700200';

    private Classification $mine;

    private Entity $north;

    private Entity $south;

    private DistributionPlace $northPlace;

    private DistributionPlace $southPlace;

    /** Serves both branches — the case a place code cannot resolve on its own. */
    private DistributionPlace $sharedPlace;

    private User $senderUser;

    private FakeIntakeTelegramClient $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('starlink_intake.activation_workflow.enabled', true);
        config()->set('starlink_intake.entity_bound.enabled', true);
        config()->set('starlink_intake.threads.new_activation', '42');

        $this->mine = Classification::create(['name' => 'شركة الشام']);
        $this->north = $this->entityFor($this->mine, 'فرع الشمال');
        $this->south = $this->entityFor($this->mine, 'فرع الجنوب');

        $this->northPlace = $this->placeFor($this->north, 'مدرسة الزهور');
        $this->southPlace = $this->placeFor($this->south, 'مدرسة النور');
        $this->sharedPlace = $this->placeFor($this->north, 'مستودع مشترك');

        /*
         * A spare Place in each branch, and it is load-bearing.
         *
         * The machine does not ask a question with one answer, so a branch left
         * with a single usable Place is auto-selected and the place step never
         * happens. A test that then sends a place code has it read as the
         * *next* question's answer — which is how the first version of
         * `test_a_retired_share_...` filed a request it expected to be refused
         * and called that a bug in the code rather than in itself.
         *
         * With a spare in each branch the question is always asked, so a code
         * that is refused is refused as a code.
         */
        $this->placeFor($this->north, 'مخزن الشمال');
        $this->placeFor($this->south, 'مخزن الجنوب');

        app(DistributionPlacePublicCodeService::class)->backfill(true);
        app(EntityPublicCodeService::class)->backfill(true);

        // The shared depot: created under the north branch, and the south
        // branch hands over there too. Both relationships are live.
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $this->south->id, 'distribution_place_id' => $this->sharedPlace->id],
            ['is_active' => true],
        );

        $this->north = $this->north->fresh();
        $this->south = $this->south->fresh();
        $this->northPlace = $this->northPlace->fresh();
        $this->southPlace = $this->southPlace->fresh();
        $this->sharedPlace = $this->sharedPlace->fresh();

        $this->linkSender([$this->north, $this->south]);

        $this->telegram = $this->fakeIntakeTelegram();
    }

    // -- the question that did not exist before --------------------------------

    public function test_a_sender_with_two_branches_is_asked_which_one(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        $asked = $this->lastMessage();

        $this->assertStringContainsString('رمز الجهة', $asked);
        // Both codes offered, and nothing else about them.
        $this->assertStringContainsString((string) $this->north->public_code, $asked);
        $this->assertStringContainsString((string) $this->south->public_code, $asked);
    }

    public function test_the_branch_question_names_nothing(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        foreach (['شركة الشام', 'فرع الشمال', 'فرع الجنوب'] as $name) {
            $this->assertStringNotContainsString($name, $this->allMessages(), "[{$name}] reached Telegram");
        }
    }

    public function test_the_chosen_branch_is_what_the_request_is_filed_against(): void
    {
        $this->runWizard((string) $this->south->public_code, (string) $this->southPlace->public_code);

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission, 'no request was created');
        $this->assertSame($this->south->id, $submission->entity_id);
        $this->assertSame($this->southPlace->id, $submission->distribution_place_id);
        $this->assertSame($this->mine->id, $submission->classification_id);
    }

    public function test_the_other_branch_files_against_the_other_branch(): void
    {
        // The same conversation with one different code. If the entity were
        // being inferred from the place, or taken from the first assignment in
        // id order, one of these two tests would fail.
        $this->runWizard((string) $this->north->public_code, (string) $this->northPlace->public_code);

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
    }

    // -- the shared place ------------------------------------------------------

    public function test_a_shared_place_is_filed_against_whichever_branch_was_chosen(): void
    {
        /*
         * The heart of it. One Place, one code, two branches — and the row that
         * comes out has to name the branch the operator chose, not the one the
         * Place was created under.
         *
         * `distribution_places.entity_id` says north. This request is south's.
         */
        $this->runWizard((string) $this->south->public_code, (string) $this->sharedPlace->public_code);

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission, 'the shared place could not be filed against');
        $this->assertSame($this->south->id, $submission->entity_id, 'the shared place resolved to its owning branch');
        $this->assertSame($this->sharedPlace->id, $submission->distribution_place_id);
    }

    public function test_the_same_shared_place_files_against_north_when_north_is_chosen(): void
    {
        $this->runWizard((string) $this->north->public_code, (string) $this->sharedPlace->public_code);

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission);
        $this->assertSame($this->north->id, $submission->entity_id);
    }

    public function test_a_retired_share_stops_being_offered_to_that_branch(): void
    {
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->south->id)
            ->where('distribution_place_id', $this->sharedPlace->id)
            ->update(['is_active' => false]);

        // Refused for south...
        $this->assertNull(
            $this->fileAt((string) $this->south->public_code, (string) $this->sharedPlace->public_code),
            'a retired share was still filed against',
        );

        // ...and — the half that matters — still usable by north. Retiring one
        // branch's use of a shared depot must not remove the depot.
        $filed = $this->fileAt((string) $this->north->public_code, (string) $this->sharedPlace->public_code);

        $this->assertNotNull($filed, 'the other branch lost a place it still shares');
        $this->assertSame($this->sharedPlace->id, $filed->distribution_place_id);
    }

    // -- the selected branch is the context ------------------------------------

    public function test_a_place_from_the_senders_other_branch_is_refused(): void
    {
        /*
         * "It is one of mine" is not the question.
         *
         * The operator chose north; the south place is theirs too, and is still
         * refused, because a Place two branches share must not be allowed to
         * move the request to the other one. This is the case a naive "is this
         * place in any of my entities" check would let through.
         */
        $this->assertNull($this->fileAt(
            (string) $this->north->public_code, (string) $this->southPlace->public_code,
        ));
    }

    public function test_the_other_branchs_place_is_refused_at_the_place_step(): void
    {
        /*
         * Where the refusal happens, not only that one happens.
         *
         * "No request was filed" is also true when the place step waves the
         * code through and the write refuses it later — and a sabotage that
         * removed the scoping from the place step passed on exactly that
         * reading. The sender would be told their name was invalid, four
         * questions after the mistake they actually made.
         *
         * So: the reply to the wrong branch's code is the code refusal, and the
         * conversation is still at the place question.
         */
        $this->freshProbe();
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->north->public_code));
        $service->handle($this->update((string) $this->southPlace->public_code));

        $reply = $this->lastMessage();

        $this->assertStringNotContainsString('أرسل الاسم', $reply, 'the wizard moved on from a refused code');
        $this->assertSame($this->replyToPlaceCode('B29RHT'), $reply);
    }

    public function test_a_refused_code_keeps_the_catalog_wording(): void
    {
        // The bot's copy lives in `IntakeMessageCatalog`, which is where the
        // "check the code, or send /الغاء" half comes from. A refusal without
        // it leaves the sender with nothing to do next, and the state machine's
        // own terse message is the one that would appear if the mapping were
        // dropped.
        $reply = $this->replyAtBranchStep('B29RHT');

        $this->assertStringContainsString('الغاء', $reply, 'the refusal offers no way out');
        $this->assertStringContainsString('٦ خانات', $reply);
    }

    public function test_a_place_code_at_the_branch_step_is_refused_like_any_bad_code(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->northPlace->public_code));

        $placeCodeAtEntityStep = $this->lastMessage();
        $unknown = $this->replyAtBranchStep('B29RHT');

        // Identical. A place code answering the branch question differently
        // from an unassigned one would confirm that the code exists.
        $this->assertSame($unknown, $placeCodeAtEntityStep);
    }

    public function test_a_branch_the_sender_does_not_hold_answers_like_an_unknown_code(): void
    {
        $foreign = $this->entityFor(Classification::create(['name' => 'شركة الفرات']), 'فرع غريب');
        app(EntityPublicCodeService::class)->backfill(true);
        $foreign = $foreign->fresh();

        $this->assertSame(
            $this->replyAtBranchStep('B29RHT'),
            $this->replyAtBranchStep((string) $foreign->public_code),
        );
    }

    // -- one branch, one place: nothing is asked -------------------------------

    public function test_a_sender_with_one_branch_and_one_place_is_asked_nothing(): void
    {
        /*
         * The behaviour change this wiring introduces, asserted rather than
         * left to be discovered.
         *
         * The old flow asked every sender for a place code, including the ones
         * with a single location. The state machine does not ask a question
         * with one answer — a prompt with one option trains people to answer
         * without reading, and then the answer that matters looks like all the
         * others.
         *
         * The request is still fully attributed. What is gone is the typing.
         */
        // Down to one branch with one usable Place: the south grant goes, and
        // every relationship north holds except the one Place is retired. Both
        // halves are needed — the spare added in setUp is exactly what would
        // otherwise keep the question open and make this test assert nothing.
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)
            ->where('entity_id', $this->south->id)->delete();
        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $this->north->id)
            ->where('distribution_place_id', '!=', $this->northPlace->id)
            ->update(['is_active' => false]);

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));

        // Straight to the name question: neither branch nor place was asked.
        $this->assertStringNotContainsString('رمز الجهة', $this->allMessages());
        $this->assertStringNotContainsString('رمز الجهة الفرعية', $this->allMessages());

        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));

        $submission = IntakeSubmission::query()->latest('id')->first();

        $this->assertNotNull($submission, 'the auto-routed request was not filed');
        $this->assertSame($this->north->id, $submission->entity_id);
        $this->assertSame($this->northPlace->id, $submission->distribution_place_id);
    }

    // -- authority is re-read --------------------------------------------------

    public function test_a_branch_revoked_mid_conversation_files_nothing(): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->south->public_code));
        $service->handle($this->update((string) $this->southPlace->public_code));

        // Revoked after the destination was chosen and before the write. The
        // final authorisation is the only check that closes this window.
        UserScopeGrant::query()->where('user_id', $this->senderUser->id)
            ->where('entity_id', $this->south->id)->delete();

        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));

        $this->assertSame(0, IntakeSubmission::query()->count());
    }

    public function test_no_name_appears_anywhere_in_a_two_branch_conversation(): void
    {
        $this->runWizard((string) $this->south->public_code, (string) $this->sharedPlace->public_code);

        $everything = $this->allMessages();
        foreach ([
            'شركة الشام', 'فرع الشمال', 'فرع الجنوب',
            'مدرسة الزهور', 'مدرسة النور', 'مستودع مشترك',
        ] as $name) {
            $this->assertStringNotContainsString($name, $everything, "[{$name}] reached Telegram");
        }
    }

    // -- helpers ---------------------------------------------------------------

    private function runWizard(string $entityCode, string $placeCode): void
    {
        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($entityCode));
        $service->handle($this->update($placeCode));
        $service->handle($this->update('Ahmad Ali'));
        $service->handle($this->update('ميني'));
        $service->handle($this->tap('rq:priority:normal'));
        $service->handle($this->tap('nt:skip'));
        $service->handle($this->tap('rv:send'));
    }

    /**
     * Runs one whole wizard and returns the request it filed, or null.
     *
     * It counted rows once, and that was not enough. A refused place code does
     * not end the conversation — the wizard is still waiting for one, so the
     * next thing the test sends is read as the answer to the *next* question,
     * and a request can still come out at a place nobody chose. Counting saw a
     * row and called it success.
     *
     * Returning the row means the caller has to say which Place it expected,
     * which is the assertion that was missing.
     */
    private function fileAt(string $entityCode, string $placeCode): ?IntakeSubmission
    {
        $before = (int) IntakeSubmission::query()->max('id');
        $this->freshProbe();
        $this->runWizard($entityCode, $placeCode);

        return IntakeSubmission::query()->where('id', '>', $before)->latest('id')->first();
    }

    /** The bot's reply to one code at the place question, north chosen. */
    private function replyToPlaceCode(string $code): string
    {
        $this->freshProbe();

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update((string) $this->north->public_code));
        $service->handle($this->update($code));

        return $this->lastMessage();
    }

    /** The bot's reply to one code at the branch question. */
    private function replyAtBranchStep(string $code): string
    {
        $this->freshProbe();

        $service = $this->app->make(IntakeBotService::class);
        $service->handle($this->update('/جديد'));
        $service->handle($this->update('M1HT12345678'));
        $service->handle($this->update($code));

        return $this->lastMessage();
    }

    /**
     * A clean spy and a clean throttle.
     *
     * Each probe is a separate conversation from the same chat; without the
     * reset the per-chat limiter fires partway through and the comparison would
     * be between a refusal and a rate-limit notice.
     */
    private function freshProbe(): void
    {
        $this->telegram = $this->fakeIntakeTelegram();
        RateLimiter::clear('intake:'.self::CHAT);
        RateLimiter::clear('intake-bot:'.self::CHAT);
    }

    private function lastMessage(): string
    {
        $messages = $this->sentMessages();

        return $messages === [] ? '' : (string) end($messages);
    }

    private function allMessages(): string
    {
        return implode("\n", $this->sentMessages());
    }

    /** @return list<string> */
    private function sentMessages(): array
    {
        $sent = [];
        $this->telegram->assertRendered(function (...$args) use (&$sent): bool {
            $sent[] = (string) ($args[1] ?? '');

            return true;
        });

        return $sent;
    }

    /** @return array<string,mixed> */
    private function update(string $text): array
    {
        return ['message' => [
            'chat' => ['id' => self::CHAT, 'type' => 'private'],
            'from' => ['id' => self::CHAT, 'username' => 'u'],
            'text' => $text,
        ]];
    }

    /** @return array<string,mixed> */
    private function tap(string $data): array
    {
        return ['callback_query' => [
            'id' => 'cbq1',
            'from' => ['id' => self::CHAT],
            'message' => ['chat' => ['id' => self::CHAT, 'type' => 'private']],
            'data' => $this->customerCallback(self::CHAT, $data),
        ]];
    }

    private function entityFor(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();

        return $entity;
    }

    private function placeFor(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();

        return $place;
    }

    /** @param list<Entity> $entities */
    private function linkSender(array $entities): void
    {
        $this->senderUser = User::factory()->create([
            'role' => User::ROLE_SENDER,
            'telegram_chat_id' => self::CHAT,
        ]);

        foreach ($entities as $entity) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $this->senderUser->id, 'entity_id' => $entity->id, 'granted_at' => now(),
            ])->save();
        }

        // The compatibility row still names one branch. It is not the
        // authority — the grants are — and a test that let it decide would be
        // testing the row rather than the assignment.
        $sender = new IntakeSender;
        $sender->forceFill([
            'telegram_id' => self::CHAT,
            'label' => 'مرسل الشام',
            'classification_id' => $this->mine->id,
            'entity_id' => $entities[0]->id,
            'user_id' => $this->senderUser->id,
            'is_active' => true,
        ])->save();
    }
}
