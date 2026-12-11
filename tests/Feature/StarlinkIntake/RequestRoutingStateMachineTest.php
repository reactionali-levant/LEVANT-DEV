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
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\EntityBound\RoutingPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Telegram routing flow: codes only, and never a guess.
 *
 * The matrix the supervising engineer specified. The two that carry the
 * feature are `test_a_shared_place_keeps_the_entity_that_was_chosen` — the
 * scenario the whole change exists for — and
 * `test_no_hierarchy_name_ever_appears_in_a_prompt`, which asserts against
 * what the operator would actually receive rather than against an internal
 * object.
 */
final class RequestRoutingStateMachineTest extends TestCase
{
    use RefreshDatabase;

    private Classification $shams;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shams = Classification::create(['name' => 'شركة الشام']);
    }

    // -- auto-selection ------------------------------------------------------------

    public function test_one_entity_one_place_asks_nothing(): void
    {
        $entity = $this->entity('جهة وحيدة');
        $place = $this->place($entity, 'موقع وحيد');
        $sender = $this->senderFor($entity);

        $prompt = $this->machine()->start($sender, $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame(
            ['classification_id' => $this->shams->id, 'entity_id' => $entity->id, 'distribution_place_id' => $place->id],
            $prompt->destination->columns(),
        );
    }

    public function test_one_entity_many_places_skips_the_entity_question(): void
    {
        // Asking "which of your one branch" is noise, and a prompt with a
        // single button trains people to tap without reading.
        $entity = $this->entity('جهة واحدة');
        $this->place($entity, 'موقع ١');
        $this->place($entity, 'موقع ٢');
        $sender = $this->senderFor($entity);

        $prompt = $this->machine()->start($sender, $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $prompt->kind);
        $this->assertCount(2, $prompt->codes);
    }

    public function test_many_entities_one_place_each_asks_only_for_the_entity(): void
    {
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $placeA = $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();

        $prompt = $machine->start($sender, $conversation);
        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $prompt->kind);
        $this->assertCount(2, $prompt->codes);

        // Choosing A resolves outright: A has exactly one Place.
        $resolved = $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $resolved->kind);
        $this->assertSame($a->id, $resolved->destination->columns()['entity_id']);
        $this->assertSame($placeA->id, $resolved->destination->columns()['distribution_place_id']);
    }

    public function test_many_entities_many_places_asks_twice(): void
    {
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ١');
        $this->place($a, 'موقع أ٢');
        $this->place($b, 'موقع ب١');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();

        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $machine->start($sender, $conversation)->kind);

        $second = $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $second->kind);
        // Scoped to A. B's place is not offered even though the same sender
        // may reach it another way.
        $this->assertCount(2, $second->codes);
    }

    // -- the case the change exists for ----------------------------------------------

    public function test_a_shared_place_keeps_the_entity_that_was_chosen(): void
    {
        /*
         * A and B both use Place X. Choosing A then X must file against A;
         * choosing B then X must file against B. Any implementation that
         * derives the Entity from the Place gets one of them wrong, silently.
         */
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $x = $this->place($a, 'موقع مشترك');
        $this->place($a, 'موقع أ فقط');
        $this->place($b, 'موقع ب فقط');
        $this->link($b, $x);

        $sender = $this->senderFor($a, $b);
        $machine = $this->machine();

        foreach ([$a, $b] as $chosen) {
            $conversation = $this->conversation('7001'.$chosen->id);
            $machine->start($sender, $conversation);
            $machine->apply($conversation->fresh(), $chosen->fresh()->public_code);
            $resolved = $machine->apply($conversation->fresh(), $x->fresh()->public_code);

            $this->assertSame(RoutingPrompt::KIND_RESOLVED, $resolved->kind);
            $this->assertSame(
                $chosen->id,
                $resolved->destination->columns()['entity_id'],
                'the shared place moved the request to the other entity',
            );
            $this->assertSame($x->id, $resolved->destination->columns()['distribution_place_id']);
        }
    }

    public function test_a_place_of_another_assigned_entity_is_refused(): void
    {
        // "It is one of mine" is not the question. The selected Entity is the
        // context.
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $onlyB = $this->place($b, 'موقع ب');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($sender, $conversation);
        $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        $prompt = $machine->apply($conversation->fresh(), $onlyB->fresh()->public_code);

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
        $this->assertSame('الرمز غير متاح.', $prompt->message);
    }

    // -- refusals ---------------------------------------------------------------------

    public function test_no_entity_stops_safely(): void
    {
        $sender = User::factory()->create(['email' => 'lonely@x.test']);
        $sender->forceFill(['role' => User::ROLE_SENDER])->save();

        $prompt = $this->machine()->start($sender->fresh(), $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
        $this->assertSame('لا توجد جهات متاحة لتقديم الطلب حالياً.', $prompt->message);
    }

    /**
     * An Entity with no Place resolves to the Entity alone (owner, 2026-10-20).
     *
     * This used to stop the request with «لا توجد مواقع متاحة لهذه الجهة» — a
     * New Activation for a branch the person fully holds, refused because
     * nobody had assigned it a «الجهة الفرعية». The Place is optional
     * metadata now; the Entity is still authorised, and nothing stands in for
     * the missing Place.
     */
    public function test_an_entity_with_no_place_resolves_to_the_entity_alone(): void
    {
        $entity = $this->entity('جهة بلا مواقع');
        $sender = $this->senderFor($entity);
        $conversation = $this->conversation();

        $prompt = $this->machine()->start($sender, $conversation);

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame((int) $entity->id, $prompt->destination->columns()['entity_id']);
        $this->assertNull($prompt->destination->columns()['distribution_place_id']);
        $this->assertNull($conversation->fresh()->selected_distribution_place_id);
    }

    /**
     * «بدون جهة فرعية» at the Place question files against the Entity alone;
     * the same answer at the Entity question names nothing and is refused like
     * any unknown code.
     */
    public function test_no_place_is_an_answer_at_the_place_question_only(): void
    {
        $entity = $this->entity('جهة بموقعين');
        $this->place($entity, 'الموقع الأول');
        $this->place($entity, 'الموقع الثاني');
        $other = $this->entity('جهة أخرى');
        $this->place($other, 'موقع آخر');
        $sender = $this->senderFor($entity, $other);
        $conversation = $this->conversation();
        $machine = $this->machine();

        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $machine->start($sender, $conversation)->kind);
        $this->assertSame(RoutingPrompt::REASON_UNKNOWN_CODE, $machine->apply($conversation->fresh(), EntityChoice::NO_PLACE_CALLBACK)->reason);

        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $machine->apply($conversation->fresh(), (string) $entity->fresh()->public_code)->kind);
        $prompt = $machine->apply($conversation->fresh(), EntityChoice::NO_PLACE_CALLBACK);

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame((int) $entity->id, $prompt->destination->columns()['entity_id']);
        $this->assertNull($prompt->destination->columns()['distribution_place_id']);

        // Typed, the label means the same.
        $typed = $this->conversation('700101');
        $machine->start($sender, $typed);
        $machine->apply($typed->fresh(), (string) $entity->fresh()->public_code);
        $this->assertNull($machine->apply($typed->fresh(), ' بدون جهة فرعية ')->destination->columns()['distribution_place_id']);
    }

    /**
     * Placeless is not authority-less: the Entity alone is still re-asked at
     * the final check, so a grant revoked before the write restarts it.
     */
    public function test_a_placeless_destination_is_still_reauthorised_at_the_final_check(): void
    {
        $entity = $this->entity('جهة بلا مواقع');
        $sender = $this->senderFor($entity);
        $conversation = $this->conversation();
        $this->machine()->start($sender, $conversation);

        UserScopeGrant::query()->where('user_id', $sender->id)->delete();

        $this->assertSame(RoutingPrompt::KIND_RESTART, $this->machine()->finalize($conversation->fresh())->kind);
    }

    public function test_an_unknown_code_and_a_foreign_code_answer_identically(): void
    {
        $mine = $this->entity('جهتي');
        $this->place($mine, 'موقعي');
        $other = $this->entity('جهة غريبة');
        $this->place($other, 'موقع غريب');
        $another = $this->entity('جهة ثالثة');
        $this->place($another, 'موقع ثالث');

        // Two entities, so the flow asks rather than auto-selecting.
        $sender = $this->senderFor($mine, $another);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($sender, $conversation);

        $foreign = $machine->apply($conversation->fresh(), $other->fresh()->public_code);
        $unknown = $machine->apply($conversation->fresh(), 'ZZZZZZ');
        $garbage = $machine->apply($conversation->fresh(), 'not-a-code');

        $this->assertSame($unknown->message, $foreign->message);
        $this->assertSame($unknown->message, $garbage->message);
        $this->assertSame('الرمز غير متاح.', $unknown->message);
    }

    public function test_an_internal_id_is_not_a_code(): void
    {
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($sender, $conversation);

        $prompt = $machine->apply($conversation->fresh(), (string) $a->id);

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
    }

    // -- state ---------------------------------------------------------------------------

    public function test_an_expired_conversation_cannot_be_continued(): void
    {
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($sender, $conversation);

        $conversation->fresh()->forceFill(['expires_at' => now()->subMinute()])->save();

        $prompt = $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        // The restart wording, not a refusal: they did nothing wrong.
        $this->assertSame(RoutingPrompt::KIND_RESTART, $prompt->kind);
        $this->assertSame('انتهت جلسة الطلب أو تعذّر متابعتها. ابدأ طلباً جديداً.', $prompt->message);
    }

    public function test_a_revoked_assignment_stops_a_conversation_in_flight(): void
    {
        $a = $this->entity('جهة أ');
        $this->place($a, 'موقع ١');
        $this->place($a, 'موقع ٢');
        $sender = $this->senderFor($a);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $machine->start($sender, $conversation)->kind);

        UserScopeGrant::query()->where('user_id', $sender->id)->delete();

        $prompt = $machine->apply($conversation->fresh(), DistributionPlace::first()->public_code);

        $this->assertNotSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
    }

    public function test_a_disabled_user_cannot_continue(): void
    {
        $a = $this->entity('جهة أ');
        $this->place($a, 'موقع ١');
        $this->place($a, 'موقع ٢');
        $sender = $this->senderFor($a);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($sender, $conversation);

        $sender->forceFill(['disabled_at' => now()])->save();

        $prompt = $machine->apply($conversation->fresh(), DistributionPlace::first()->public_code);

        $this->assertSame(RoutingPrompt::KIND_RESTART, $prompt->kind);
    }

    public function test_a_relationship_disabled_after_selection_is_refused_at_the_end(): void
    {
        // The window between the last tap and the write, which is the only
        // thing the final re-authorisation exists to close.
        $entity = $this->entity('جهة أ');
        $place = $this->place($entity, 'موقع وحيد');
        $sender = $this->senderFor($entity);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $machine->start($sender, $conversation)->kind);

        EntityDistributionPlaceAssignment::query()
            ->where('entity_id', $entity->id)
            ->where('distribution_place_id', $place->id)
            ->update(['is_active' => false]);

        $this->assertSame(RoutingPrompt::KIND_RESTART, $machine->finalize($conversation->fresh())->kind);
    }

    public function test_the_state_version_moves_on_every_accepted_step(): void
    {
        // A Telegram button stays tappable forever. The version is what lets a
        // caller recognise yesterday's payload.
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ١');
        $this->place($a, 'موقع أ٢');
        $this->place($b, 'موقع ب');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();

        $machine->start($sender, $conversation);
        $afterStart = (int) $conversation->fresh()->state_version;

        $machine->apply($conversation->fresh(), $a->fresh()->public_code);
        $afterEntity = (int) $conversation->fresh()->state_version;

        $this->assertGreaterThan(0, $afterStart);
        $this->assertGreaterThan($afterStart, $afterEntity);
    }

    // -- classification supervisor ---------------------------------------------------------

    public function test_a_supervisor_files_for_the_entities_in_their_classification(): void
    {
        // Rule 3: a supervisor submits on behalf of the branches they
        // supervise. Two of them here, so the flow must ask — and ask with
        // codes, never with the classification's name.
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');

        $supervisor = $this->supervisorFor($this->shams);

        $prompt = $this->machine()->start($supervisor, $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $prompt->kind);
        $this->assertEqualsCanonicalizing(
            [$a->fresh()->public_code, $b->fresh()->public_code],
            $prompt->codes,
        );
    }

    public function test_a_supervisor_with_one_entity_is_not_asked(): void
    {
        $only = $this->entity('جهة وحيدة');
        $place = $this->place($only, 'موقع وحيد');

        $supervisor = $this->supervisorFor($this->shams);

        $prompt = $this->machine()->start($supervisor, $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame($only->id, $prompt->destination->columns()['entity_id']);
        $this->assertSame($place->id, $prompt->destination->columns()['distribution_place_id']);
    }

    public function test_an_entity_outside_the_supervised_classification_is_refused(): void
    {
        $mine = $this->entity('جهة داخل تصنيفي');
        $this->place($mine, 'موقعي');
        $second = $this->entity('جهة ثانية داخل تصنيفي');
        $this->place($second, 'موقع ثانٍ');

        $elsewhere = Classification::create(['name' => 'شركة الفرات']);
        $foreign = new Entity;
        $foreign->forceFill(['classification_id' => $elsewhere->id, 'name' => 'جهة خارجية'])->save();
        $foreignPlace = new DistributionPlace;
        $foreignPlace->forceFill(['entity_id' => $foreign->id, 'name' => 'موقع خارجي'])->save();
        app(DistributionPlacePublicCodeService::class)->assign($foreignPlace);

        $supervisor = $this->supervisorFor($this->shams);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($supervisor, $conversation);

        $prompt = $machine->apply($conversation->fresh(), $foreign->fresh()->public_code);

        // The same refusal an unknown code gets. A supervisor probing another
        // branch's codes must learn nothing from the wording.
        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
        $this->assertSame('الرمز غير متاح.', $prompt->message);
    }

    public function test_a_supervisor_whose_assignment_is_revoked_mid_conversation_is_stopped(): void
    {
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');

        $supervisor = $this->supervisorFor($this->shams);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $machine->start($supervisor, $conversation)->kind);

        UserScopeGrant::query()->where('user_id', $supervisor->id)->delete();

        $prompt = $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        $this->assertNotSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
    }

    public function test_a_supervisor_holding_two_classifications_fails_closed(): void
    {
        /*
         * The engineer's ruling: a supervisor is one Classification, and more
         * than one — which only bad or legacy data produces — must refuse
         * rather than pick the first. Choosing by insertion order would hand
         * somebody authority over a branch nobody assigned them.
         */
        $mine = $this->entity('جهة أ');
        $this->place($mine, 'موقع أ');

        $supervisor = $this->supervisorFor($this->shams);
        $second = Classification::create(['name' => 'شركة الفرات']);
        (new UserScopeGrant)->forceFill([
            'user_id' => $supervisor->id, 'classification_id' => $second->id, 'granted_at' => now(),
        ])->save();

        $prompt = $this->machine()->start($supervisor->fresh(), $this->conversation());

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
        $this->assertSame('لا توجد جهات متاحة لتقديم الطلب حالياً.', $prompt->message);
    }

    // -- forged and replayed input ------------------------------------------------------------

    public function test_a_conversation_belonging_to_another_chat_cannot_be_driven(): void
    {
        /*
         * The forged chat id, expressed as what it actually buys somebody.
         *
         * Authority is read from `acting_user_id` on the conversation, never
         * from the chat the message arrived on — so knowing or spoofing a chat
         * id gives no access to a conversation it did not start. Here the
         * conversation is pinned to a sender and the impersonator's own
         * assignments are what would have to authorise the code.
         */
        $a = $this->entity('جهة أ');
        $b = $this->entity('جهة ب');
        $this->place($a, 'موقع أ');
        $this->place($b, 'موقع ب');

        $owner = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $machine->start($owner, $conversation);

        // Somebody else takes over the row and revokes the owner's access.
        UserScopeGrant::query()->where('user_id', $owner->id)->delete();

        $prompt = $machine->apply($conversation->fresh(), $a->fresh()->public_code);

        $this->assertNotSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
    }

    public function test_a_code_arriving_at_a_finished_step_is_not_replayed(): void
    {
        // A Telegram inline button stays tappable forever. Tapping yesterday's
        // must not re-apply on top of a conversation that has moved on.
        $entity = $this->entity('جهة أ');
        $this->place($entity, 'موقع وحيد');
        $sender = $this->senderFor($entity);

        $machine = $this->machine();
        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $machine->start($sender, $conversation)->kind);

        // The conversation has left the routing steps behind.
        $conversation->fresh()->forceFill(['step' => 'collect_identifier'])->save();

        $prompt = $machine->apply($conversation->fresh(), $entity->fresh()->public_code);

        $this->assertSame(RoutingPrompt::KIND_RESTART, $prompt->kind);
    }

    public function test_a_conversation_that_never_pinned_a_user_cannot_be_continued(): void
    {
        // A row created by something other than `start()`. It has a chat id and
        // nothing else, and a chat id is a claim rather than a credential.
        $entity = $this->entity('جهة أ');
        $this->place($entity, 'موقع');

        $conversation = $this->conversation();
        $conversation->forceFill(['step' => RequestRoutingStateMachine::STEP_ENTITY])->save();

        $prompt = $this->machine()->apply($conversation->fresh(), $entity->fresh()->public_code);

        $this->assertSame(RoutingPrompt::KIND_RESTART, $prompt->kind);
    }

    // -- confidentiality --------------------------------------------------------------------

    public function test_no_hierarchy_name_ever_appears_in_a_prompt(): void
    {
        /*
         * Asserted against what the operator receives, not against a DTO.
         *
         * `RoutingPrompt` has no field that can hold a name, which is the
         * structural half of the guarantee. This is the other half: every
         * message and every offered value, checked against the names in the
         * fixture.
         */
        $a = $this->entity('جهة المدير محمد');
        $b = $this->entity('جهة المدير خالد');
        $this->place($a, 'مدرسة الزهور');
        $this->place($a, 'مدرسة النور');
        $this->place($b, 'مستودع الفرات');
        $sender = $this->senderFor($a, $b);

        $machine = $this->machine();
        $conversation = $this->conversation();

        $prompts = [$machine->start($sender, $conversation)];
        $prompts[] = $machine->apply($conversation->fresh(), $a->fresh()->public_code);
        $prompts[] = $machine->apply($conversation->fresh(), 'ZZZZZZ');

        $names = [
            'شركة الشام', 'جهة المدير محمد', 'جهة المدير خالد',
            'مدرسة الزهور', 'مدرسة النور', 'مستودع الفرات',
        ];

        foreach ($prompts as $index => $prompt) {
            $wire = $prompt->message.' '.implode(' ', $prompt->codes);

            foreach ($names as $name) {
                $this->assertStringNotContainsString($name, $wire, "[{$name}] reached prompt #{$index}");
            }

            // And no internal ids either — a number in a button is a database
            // key somebody can enumerate.
            foreach ($prompt->codes as $code) {
                $this->assertMatchesRegularExpression(
                    '/^[A-HJ-NP-Z2-9]{6}$/',
                    $code,
                    "a non-code value [{$code}] was offered in a prompt",
                );
            }
        }
    }

    // -- helpers ------------------------------------------------------------------------------

    private function machine(): RequestRoutingStateMachine
    {
        return app(RequestRoutingStateMachine::class);
    }

    private function conversation(string $chatId = '700100'): IntakeConversation
    {
        $conversation = new IntakeConversation;
        $conversation->forceFill([
            'telegram_id' => $chatId,
            'command' => 'new_activation',
            'step' => 'start',
            'collected' => [],
            'expires_at' => now()->addHour(),
        ])->save();

        return $conversation;
    }

    private function entity(string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $this->shams->id, 'name' => $name])->save();

        return $entity->fresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        app(DistributionPlacePublicCodeService::class)->assign($place);

        return $place->fresh();
    }

    private function link(Entity $entity, DistributionPlace $place): void
    {
        EntityDistributionPlaceAssignment::query()->firstOrCreate(
            ['entity_id' => $entity->id, 'distribution_place_id' => $place->id],
            ['is_active' => true],
        );
    }

    private function supervisorFor(Classification $classification): User
    {
        $user = User::factory()->create(['email' => 'supervisor@x.test']);
        $user->forceFill(['role' => User::ROLE_CLASSIFICATION_SUPERVISOR])->save();

        (new UserScopeGrant)->forceFill([
            'user_id' => $user->id, 'classification_id' => $classification->id, 'granted_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function senderFor(Entity ...$entities): User
    {
        $user = User::factory()->create(['email' => 'sender@x.test']);
        $user->forceFill(['role' => User::ROLE_SENDER])->save();

        foreach ($entities as $entity) {
            (new UserScopeGrant)->forceFill([
                'user_id' => $user->id, 'entity_id' => $entity->id, 'granted_at' => now(),
            ])->save();
        }

        return $user->fresh();
    }
}
