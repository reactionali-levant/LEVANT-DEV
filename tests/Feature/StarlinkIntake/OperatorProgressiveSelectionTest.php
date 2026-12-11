<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeOperator;
use App\Modules\StarlinkIntake\Services\ConversationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\EntityBound\RoutingPrompt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Choosing a destination as an operator who covers more than one Classification.
 *
 * The routing machine's rule is the same at every step — zero refuses, one
 * auto-selects, several ask — and this file proves it holds when the candidate
 * set is drawn from SEVERAL classifications rather than one.
 *
 * ## The Classification step (owner, 2026-10-21)
 *
 * This file used to assert that the Classification is never asked: it was
 * derived from the chosen Entity, and an Operator of two Classifications was
 * offered the branches of both in one list. A Classification name may not be
 * sent to Telegram, and a picker was judged worse than the list it would sit
 * in front of. In use it was not: after a second assignment, nothing in the
 * flow established which Classification a New Activation was for.
 *
 * So an Operator whose authority spans more than one Classification is now
 * asked which one first, and offered only its branches after that. The rule
 * at that step is the same as at the others — one Classification is taken
 * without asking — and the question names the Operator's own Classifications
 * on its buttons, the one place a Classification name reaches Telegram
 * (`ClassificationChooserNamePolicy`). `OperatorChoosesClassificationTest`
 * owns the step end to end; the tests here keep proving the hierarchy around
 * it: an Entity is offered if and only if its parent Classification is one the
 * operator currently holds — and, once chosen, is the chosen one — and the
 * parent is re-read on every step.
 *
 * ## Callback payloads are identifiers, never authority
 *
 * A code that was legitimately offered five minutes ago is re-authorised when
 * it comes back. Every test that revokes something mid-conversation is
 * asserting exactly that.
 */
final class OperatorProgressiveSelectionTest extends TestCase
{
    use RefreshDatabase;

    private const CHAT = '330100';

    private RequestRoutingStateMachine $routing;

    private User $user;

    private IntakeOperator $operator;

    private Classification $alpha;

    private Classification $beta;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('starlink_intake.entity_bound.enabled', true);

        $this->routing = app(RequestRoutingStateMachine::class);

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
    }

    private function entity(Classification $classification, string $name): Entity
    {
        $entity = new Entity;
        $entity->forceFill(['classification_id' => $classification->id, 'name' => $name])->save();
        app(EntityPublicCodeService::class)->backfill(true);

        return $entity->refresh();
    }

    private function place(Entity $entity, string $name): DistributionPlace
    {
        $place = new DistributionPlace;
        $place->forceFill(['entity_id' => $entity->id, 'name' => $name])->save();
        DB::table('entity_distribution_place_assignments')->insertOrIgnore([
            'entity_id' => $entity->id,
            'distribution_place_id' => $place->id,
            'is_active' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        app(DistributionPlacePublicCodeService::class)->backfill(true);

        return $place->refresh();
    }

    /**
     * Somebody else who holds the given classification.
     *
     * Without a second operator, the pivot contains only our own rows, and a
     * scope query that forgot to filter by operator would still answer
     * correctly — the assertion would pass while proving nothing about whose
     * assignment it read.
     */
    private function otherOperatorHolding(Classification $classification): IntakeOperator
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => User::ROLE_EMPLOYEE, 'telegram_chat_id' => '330900'])->save();

        $other = IntakeOperator::create([
            'user_id' => $user->id, 'telegram_id' => '330900', 'is_active' => true,
        ]);
        $other->assignedClassifications()->attach($classification->id);

        return $other;
    }

    private function conversation(): IntakeConversation
    {
        // Through the service the bot itself uses, so the row carries the same
        // expiry and state the real flow would give it.
        return app(ConversationService::class)->start(self::CHAT, 'fault');
    }

    private function start(): RoutingPrompt
    {
        return $this->routing->start($this->user->refresh(), $this->conversation());
    }

    // -----------------------------------------------------------------------
    // Auto-selection
    // -----------------------------------------------------------------------

    public function test_one_entity_and_one_place_across_two_classifications_resolves_without_asking(): void
    {
        // Two classifications, but only one branch in total: there is no
        // decision to put to anybody, and asking would train them to tap.
        $entity = $this->entity($this->alpha, 'جهة ألفا');
        $place = $this->place($entity, 'موقع ألفا');
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame($entity->id, $prompt->destination?->entity->id);
        $this->assertSame($place->id, $prompt->destination?->place->id);
        $this->assertSame($this->alpha->id, $prompt->destination?->classification->id);
    }

    public function test_one_entity_with_two_places_skips_straight_to_the_place_question(): void
    {
        $entity = $this->entity($this->alpha, 'جهة ألفا');
        $this->place($entity, 'موقع أول');
        $this->place($entity, 'موقع ثانٍ');
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $prompt->kind);
        $this->assertCount(2, $prompt->codes);
    }

    public function test_no_entities_at_all_fails_closed(): void
    {
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
    }

    /**
     * An Entity with no Place resolves to the Entity alone (owner, 2026-10-20).
     *
     * This used to fail closed — "denied, rather than resolving" — while a
     * Place was a mandatory level of the destination. The Entity is now the
     * lowest mandatory level, so an Operator's only branch with no Place is
     * the destination itself; the Operator's Classification still decides it.
     */
    public function test_an_entity_with_no_place_resolves_to_the_entity_alone(): void
    {
        $entity = $this->entity($this->alpha, 'جهة بلا موقع');
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame((int) $entity->id, $prompt->destination->columns()['entity_id']);
        $this->assertNull($prompt->destination->columns()['distribution_place_id']);
    }

    // -----------------------------------------------------------------------
    // The candidate set spans exactly the held classifications
    // -----------------------------------------------------------------------

    /**
     * Was `test_two_classifications_offer_the_branches_of_both`: one Entity
     * question listing both Classifications' branches. Two Classifications are
     * now asked about first (owner, 2026-10-21), and each answer offers its
     * own branches and nothing of the other's.
     */
    public function test_two_classifications_are_asked_first_and_each_answer_offers_only_its_branches(): void
    {
        $alphaFirst = $this->entity($this->alpha, 'جهة ألفا ١');
        $alphaSecond = $this->entity($this->alpha, 'جهة ألفا ٢');
        $betaFirst = $this->entity($this->beta, 'جهة بيتا ١');
        $betaSecond = $this->entity($this->beta, 'جهة بيتا ٢');
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_ASK_CLASSIFICATION, $prompt->kind);
        $this->assertSame([$this->alpha->id, $this->beta->id], array_map(fn ($c): int => $c->id, $prompt->classifications));
        $this->assertSame([], $prompt->codes, 'a Classification question offered branch codes to type');

        foreach ([[$this->alpha, [$alphaFirst, $alphaSecond]], [$this->beta, [$betaFirst, $betaSecond]]] as [$classification, $branches]) {
            $conversation = $this->conversation();
            $this->routing->start($this->user, $conversation);
            $offered = $this->routing->apply($conversation->refresh(), 'nb:cls:'.$classification->id);

            $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $offered->kind);
            $this->assertSame(array_map(fn (Entity $e): string => (string) $e->public_code, $branches), $offered->codes);
        }
    }

    public function test_holding_only_one_classification_offers_only_its_branch(): void
    {
        $alphaEntity = $this->entity($this->alpha, 'جهة ألفا');
        $betaEntity = $this->entity($this->beta, 'جهة بيتا');
        $this->place($alphaEntity, 'موقع ألفا');
        $this->place($betaEntity, 'موقع بيتا');
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        // One entity, one place -> resolves outright, and it is alpha's.
        $prompt = $this->start();

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame($alphaEntity->id, $prompt->destination?->entity->id);
    }

    public function test_a_code_from_a_classification_the_operator_does_not_hold_is_refused(): void
    {
        $alphaFirst = $this->entity($this->alpha, 'جهة ألفا ١');
        $alphaSecond = $this->entity($this->alpha, 'جهة ألفا ٢');
        $this->place($alphaFirst, 'موقع ١');
        $this->place($alphaSecond, 'موقع ٢');
        $foreign = $this->entity($this->beta, 'جهة بيتا');
        $this->place($foreign, 'موقع بيتا');

        $this->operator->assignedClassifications()->attach($this->alpha->id);
        $this->otherOperatorHolding($this->beta);

        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_ASK_ENTITY, $this->routing->start($this->user, $conversation)->kind);

        // A real, correctly-shaped code for a real branch that a real operator
        // really holds — just not this one.
        $prompt = $this->routing->apply($conversation->refresh(), (string) $foreign->public_code);

        $this->assertSame(RoutingPrompt::KIND_DENIED, $prompt->kind);
        $this->assertNull($prompt->destination);
    }

    // -----------------------------------------------------------------------
    // Revocation mid-conversation
    // -----------------------------------------------------------------------

    public function test_a_callback_tapped_after_the_classification_is_revoked_is_refused(): void
    {
        // Two branches in ألفا, so choosing it asks which — the keyboard the
        // revocation lands under.
        $alphaEntity = $this->entity($this->alpha, 'جهة ألفا');
        $this->entity($this->alpha, 'جهة ألفا ٢');
        $betaEntity = $this->entity($this->beta, 'جهة بيتا');
        $this->place($alphaEntity, 'موقع ألفا');
        $this->place($betaEntity, 'موقع بيتا');
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $conversation = $this->conversation();
        $this->routing->start($this->user, $conversation);
        $offered = $this->routing->apply($conversation->refresh(), 'nb:cls:'.$this->alpha->id);
        $this->assertContains($alphaEntity->public_code, $offered->codes);

        // The admin removes ألفا while the keyboard is still on the operator's
        // screen. The code they are about to tap was legitimately offered.
        //
        // Somebody else keeps ألفا, so the assignment row still exists — the
        // question is whose it is, which is the whole point of the check.
        $this->otherOperatorHolding($this->alpha);
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $prompt = $this->routing->apply($conversation->refresh(), (string) $alphaEntity->public_code);

        // RESTART, not "unknown code": the Classification they chose is gone,
        // and the request starts over rather than continuing in بيتا, which
        // they still hold and did not choose (owner, 2026-10-21).
        $this->assertSame(RoutingPrompt::KIND_RESTART, $prompt->kind);
        $this->assertNull($prompt->destination);
        // And a code from بيتا, typed into that same conversation, is not
        // filed either: the choice was ألفا.
        $this->assertNotSame(
            RoutingPrompt::KIND_RESOLVED,
            $this->routing->apply($conversation->refresh(), (string) $betaEntity->public_code)->kind,
        );
    }

    public function test_the_surviving_classification_still_works_after_the_other_is_revoked(): void
    {
        // The control. A blanket refusal after any revocation would satisfy the
        // test above while breaking the operator's remaining work.
        $alphaEntity = $this->entity($this->alpha, 'جهة ألفا');
        $betaEntity = $this->entity($this->beta, 'جهة بيتا');
        $this->place($alphaEntity, 'موقع ألفا');
        $betaPlace = $this->place($betaEntity, 'موقع بيتا');
        $this->operator->assignedClassifications()->attach([$this->alpha->id, $this->beta->id]);

        $conversation = $this->conversation();
        $this->assertSame(RoutingPrompt::KIND_ASK_CLASSIFICATION, $this->routing->start($this->user, $conversation)->kind);
        $this->operator->assignedClassifications()->detach($this->alpha->id);

        // بيتا, tapped from the keyboard drawn while both were held, is still
        // theirs: it is taken — the revocation of the other does not void it.
        $prompt = $this->routing->apply($conversation->refresh(), 'nb:cls:'.$this->beta->id);

        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $prompt->kind);
        $this->assertSame($betaEntity->id, $prompt->destination?->entity->id);
        $this->assertSame($betaPlace->id, $prompt->destination?->place->id);
        $this->assertSame($this->beta->id, $prompt->destination?->classification->id);
    }

    public function test_finalize_refuses_when_the_classification_is_revoked_after_the_last_tap(): void
    {
        // The narrowest window there is: the operator chose a valid destination
        // and the revocation lands between that tap and the write.
        $entity = $this->entity($this->alpha, 'جهة ألفا');
        $this->place($entity, 'موقع أول');
        $this->place($entity, 'موقع ثانٍ');
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $conversation = $this->conversation();
        $asked = $this->routing->start($this->user, $conversation);
        $this->assertSame(RoutingPrompt::KIND_ASK_PLACE, $asked->kind);

        $chosen = $this->routing->apply($conversation->refresh(), $asked->codes[0]);
        $this->assertSame(RoutingPrompt::KIND_RESOLVED, $chosen->kind);

        $this->operator->assignedClassifications()->detach($this->alpha->id);

        $final = $this->routing->finalize($conversation->refresh());

        // RESTART rather than DENIED, which is the documented split: an
        // assignment that changed underneath a conversation is not something
        // the operator did wrong, and "start again" is the useful thing to say.
        // What matters for authorisation is the same either way — it is not
        // RESOLVED and it carries no destination to write.
        $this->assertSame(RoutingPrompt::KIND_RESTART, $final->kind);
        $this->assertNull($final->destination);
    }

    public function test_finalize_still_succeeds_when_nothing_was_revoked(): void
    {
        $entity = $this->entity($this->alpha, 'جهة ألفا');
        $this->place($entity, 'موقع أول');
        $this->place($entity, 'موقع ثانٍ');
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $conversation = $this->conversation();
        $asked = $this->routing->start($this->user, $conversation);
        $this->routing->apply($conversation->refresh(), $asked->codes[0]);

        $this->assertSame(
            RoutingPrompt::KIND_RESOLVED,
            $this->routing->finalize($conversation->refresh())->kind,
        );
    }

    public function test_a_deactivated_operator_row_cannot_continue_a_started_conversation(): void
    {
        $entity = $this->entity($this->alpha, 'جهة ألفا');
        $this->place($entity, 'موقع أول');
        $this->place($entity, 'موقع ثانٍ');
        $this->operator->assignedClassifications()->attach($this->alpha->id);

        $conversation = $this->conversation();
        $asked = $this->routing->start($this->user, $conversation);

        $this->operator->forceFill(['is_active' => false])->save();

        $this->assertSame(
            RoutingPrompt::KIND_DENIED,
            $this->routing->apply($conversation->refresh(), $asked->codes[0])->kind,
        );
    }
}
