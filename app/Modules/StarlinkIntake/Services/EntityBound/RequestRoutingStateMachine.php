<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\EntityPublicCodeService;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use Illuminate\Database\Eloquent\Collection;

/**
 * Choosing where a request goes, over Telegram, naming only what may be named.
 *
 * Resolve the Entity, resolve the Place inside it, hand back a destination —
 * with one question before them for an Operator who serves more than one
 * Classification (below). The rules at each step are the same and are worth
 * stating once because they are what the whole feature is:
 *
 *   zero valid choices  -> stop, generically (Entities); no Place (Places)
 *   exactly one         -> take it, and do not ask
 *   more than one       -> ask, using public codes only
 *
 * The Place step is the exception in the first row, and on purpose: the
 * Entity is the lowest mandatory level of a destination and a Place is
 * optional metadata (owner, 2026-10-20). An Entity with no usable Place used to
 * stop the request here — a New Activation for a branch the person fully holds,
 * refused because nobody had assigned it a «الجهة الفرعية». It now resolves to
 * the Entity alone. Where the Entity offers several Places the question is
 * still asked, answered only from that Entity's own list — or with
 * «بدون جهة فرعية» (`EntityChoice::NO_PLACE_CALLBACK`), which files against the
 * Entity with no Place. One Place is still taken without asking.
 *
 * "Do not ask when there is one" is not a convenience. A prompt with a single
 * button trains people to tap without reading, and the tap that matters — the
 * one where there genuinely were two branches — looks identical.
 *
 * "Do not choose when there are two" is the other half, and it is the one that
 * would silently file requests against the wrong branch.
 *
 * ## An Operator's Classification comes first; everybody else's is derived
 *
 * For a Sender and a Supervisor the Classification is derived from the Entity,
 * after the Entity is known, and never asked — their Classification semantics
 * are their own (owner, 2026-10-21).
 *
 * An Operator files inside a Classification fixed before the branch (owner,
 * 2026-10-21): offering every branch of every Classification in one list —
 * the earlier behaviour — left nothing establishing which Classification a New
 * Activation was for. One whose filing authority spans more than one is asked
 * which (`RequestDestinationService::classificationChoicesFor()`); one with a
 * single Classification has it selected for them, without a question. Either
 * way it is stored on the conversation and narrows every step after it: only
 * that Classification's branches are offered, accepted or searched, and the
 * final check refuses a branch that is no longer in it. A Classification the
 * person no longer holds — revoked, or deactivated — restarts the request; it
 * never falls back to another Classification.
 *
 * The question shows the names of the Operator's own Classifications — the
 * one place a Classification name reaches Telegram
 * (`ClassificationChooserNamePolicy`) — and draws any other option by its
 * branches (`ClassificationChoice`). Only a tapped button answers it; the
 * button carries the id, never the name.
 *
 * ## Inside it, a branch may be typed by name
 *
 * An Operator's branch question also takes a branch's name, where that
 * Classification draws its branches by name — the fast way through a long
 * list. It searches the chosen Classification's authorised branches and
 * nothing else (`EntityNameSearch`): an exact public code or a unique exact
 * name chooses; several branches with that name, or a partial name, are
 * offered as buttons and never chosen for the person; anything else — a
 * branch of another Classification, outside their authority, or nobody's —
 * gets one answer and the question again. A Sender's and a Supervisor's
 * branch questions are unchanged.
 *
 * ## Authority is re-read at every step
 *
 * A Telegram exchange spans minutes. An assignment can be revoked, an Entity
 * deactivated or a relationship switched off inside that window, so nothing
 * here trusts what an earlier step decided: `RequestDestinationService` is
 * asked again on every message and once more immediately before the caller
 * writes anything.
 *
 * The acting user comes from the conversation row, not from the chat id. A
 * chat re-pointed at a different person mid-conversation cannot finish under
 * the previous person's assignments.
 */
final readonly class RequestRoutingStateMachine
{
    public const STEP_CLASSIFICATION = 'routing_classification';

    public const STEP_ENTITY = 'routing_entity';

    public const STEP_PLACE = 'routing_place';

    public function __construct(
        private RequestDestinationService $destinations,
        private EntityPublicCodeService $entityCodes,
        private DistributionPlacePublicCodeService $placeCodes,
        private ClassificationChooserNamePolicy $classificationNames,
    ) {}

    /**
     * Begin, and get as far as the choices allow.
     *
     * Auto-selection cascades: one Entity with one Place — or with none —
     * resolves outright and the operator is never asked anything. One Entity
     * with several Places skips straight to the Place question — asking "which
     * of your one branch" would be noise. An Operator of one Classification is
     * never asked which Classification, for the same reason: it is selected
     * for them, and narrows what follows exactly as a chosen one does.
     */
    public function start(User $user, IntakeConversation $conversation): RoutingPrompt
    {
        $entities = $this->destinations->authorizedEntitiesFor($user);

        if ($entities->isEmpty()) {
            return RoutingPrompt::noEntities();
        }

        $classificationIds = $this->classificationIdsToOffer($user, $entities);
        $asksClassification = count($classificationIds) > 1;
        // An Operator's only Classification, selected without a question.
        // Nobody else gets one: a Sender's and a Supervisor's set is empty.
        $selected = count($classificationIds) === 1 ? $classificationIds[0] : null;

        // Pinned now. Every later step re-checks *this* user rather than
        // whoever the chat resolves to at that moment.
        $conversation->forceFill([
            'acting_user_id' => $user->getKey(),
            'selected_classification_id' => $selected,
            'selected_entity_id' => null,
            'selected_distribution_place_id' => null,
            'step' => $asksClassification ? self::STEP_CLASSIFICATION : self::STEP_ENTITY,
            'state_version' => (int) $conversation->state_version + 1,
        ])->save();

        if ($asksClassification) {
            return RoutingPrompt::askClassification($this->classificationButtons($user, $entities, $classificationIds));
        }

        return $this->offerEntities(
            $user,
            $conversation,
            $selected === null ? $entities : $entities->where('classification_id', $selected)->values(),
        );
    }

    /**
     * The Entity question again, inside whatever was chosen before it — for a
     * page tap, which must neither reset the Classification nor ask it again.
     *
     * Rebuilt from current authority like every other step. Nothing chosen
     * yet is the original question, so it starts over exactly as `start()`
     * does; a chosen Classification the person no longer holds restarts.
     */
    public function reopenEntityQuestion(User $user, IntakeConversation $conversation): RoutingPrompt
    {
        if ($conversation->selected_classification_id === null) {
            return $this->start($user, $conversation);
        }
        if ($conversation->step !== self::STEP_ENTITY || $this->actor($conversation)?->getKey() !== $user->getKey()) {
            return RoutingPrompt::restart();
        }

        $entities = $this->destinations->authorizedEntitiesFor($user, (int) $conversation->selected_classification_id);

        return $entities->isEmpty()
            ? RoutingPrompt::restart()
            : $this->offerEntities($user, $conversation, $entities);
    }

    /**
     * The Classification question again, at another page — or, when the
     * person no longer has a choice to make, whatever `start()` makes of that.
     */
    public function reopenClassificationQuestion(User $user, IntakeConversation $conversation): RoutingPrompt
    {
        if ($conversation->step !== self::STEP_CLASSIFICATION) {
            return RoutingPrompt::restart();
        }

        return $this->start($user, $conversation);
    }

    /**
     * Apply whatever the operator sent at the current step.
     *
     * One entry point for a typed code and for a tapped button, because they
     * are the same act and two handlers would be two places for the
     * authorisation to drift.
     */
    public function apply(IntakeConversation $conversation, string $rawCode): RoutingPrompt
    {
        $user = $this->actor($conversation);
        if ($user === null) {
            return RoutingPrompt::restart();
        }

        return match ($conversation->step) {
            self::STEP_CLASSIFICATION => $this->applyClassification($user, $conversation, $rawCode),
            self::STEP_ENTITY => $this->applyEntityCode($user, $conversation, $rawCode),
            self::STEP_PLACE => $this->applyPlaceCode($user, $conversation, $rawCode),
            // A code arriving at a step that does not take one is a replayed
            // button from an earlier message, or a conversation that has moved
            // on. Neither is an error the person made.
            default => RoutingPrompt::restart(),
        };
    }

    /**
     * The last word, immediately before the caller writes the submission.
     *
     * Deliberately separate from `apply()`. Everything it checks has been
     * checked already, and that is the point: between the operator's last tap
     * and the write there is another window, and this is the only check that
     * closes it.
     */
    public function finalize(IntakeConversation $conversation): RoutingPrompt
    {
        $user = $this->actor($conversation);
        if ($user === null) {
            return RoutingPrompt::restart();
        }

        /*
         * Loaded plainly, and authorised in exactly one place.
         *
         * This used to fetch the Place through `authorizedPlacesFor()` and then
         * *also* call `authorizeFinalDestination()`. Both are real checks, and
         * having both meant neither was load-bearing: a sabotage that deleted
         * the final authorisation entirely still passed every test, because the
         * lookup above had already refused everything it would have refused.
         *
         * Two guards where the first silently covers the second is worse than
         * one. It reads as defence in depth and behaves as dead code, and the
         * day somebody simplifies the lookup the missing check surfaces as a
         * privilege escalation rather than as a failing test.
         *
         * So: read the rows, decide once.
         */
        $entity = $conversation->selected_entity_id === null
            ? null
            : Entity::query()->with('classification')->find($conversation->selected_entity_id);

        // No Place selected is a destination of its own — the Entity alone —
        // reached only when the Entity offered none. A selected Place that has
        // since vanished is not that: the choice the person made no longer
        // exists, so they start again rather than lose it silently.
        $placeId = $conversation->selected_distribution_place_id;
        $place = $placeId === null ? null : DistributionPlace::query()->find($placeId);

        if ($entity === null || ($placeId !== null && $place === null)) {
            return RoutingPrompt::restart();
        }

        // The Classification the Operator chose, when they chose one. The
        // branch must still be in it: one moved to another Classification
        // after it was chosen — even one they also serve — would file the
        // request somewhere they did not choose, so they start again.
        // Authority itself is the next line's.
        $chosen = $conversation->selected_classification_id;
        if ($chosen !== null && (int) $entity->classification_id !== (int) $chosen) {
            return RoutingPrompt::restart();
        }

        $destination = $this->destinations->authorizeFinalDestination($user, $entity, $place);

        // Null here means something changed after the operator chose. Generic,
        // and the restart wording rather than a refusal — they did nothing
        // wrong.
        return $destination === null
            ? RoutingPrompt::restart()
            : RoutingPrompt::resolved($destination);
    }

    // -----------------------------------------------------------------------
    // Steps
    // -----------------------------------------------------------------------

    /**
     * A tapped Classification, accepted only while the person may still file
     * into it.
     *
     * Asked once, of the one Entity query every answer reads, narrowed to the
     * id: a Classification they do not hold, revoked or deactivated since the
     * buttons were drawn, or no Classification at all narrows it to nothing.
     * Anything that selects nothing — typed text included — puts the question
     * back from current authority. It never falls through to the branches:
     * that list spans Classifications, which is the thing this question exists
     * to prevent.
     */
    private function applyClassification(User $user, IntakeConversation $conversation, string $raw): RoutingPrompt
    {
        $id = ClassificationChoice::idFrom($raw);
        $entities = $id === null ? new Collection : $this->destinations->authorizedEntitiesFor($user, $id);

        if ($entities->isEmpty()) {
            $all = $this->destinations->authorizedEntitiesFor($user);
            $ids = $this->classificationIdsToOffer($user, $all);

            // Down to one Classification, or none, and not the one tapped: the
            // question they were answering no longer exists. Restart — never
            // take the one that is left, which is exactly the one they did not
            // choose.
            return count($ids) < 2
                ? RoutingPrompt::restart()
                : RoutingPrompt::askClassification($this->classificationButtons($user, $all, $ids), refused: true);
        }

        $conversation->forceFill([
            'selected_classification_id' => $id,
            'selected_entity_id' => null,
            'selected_distribution_place_id' => null,
            'step' => self::STEP_ENTITY,
            'state_version' => (int) $conversation->state_version + 1,
        ])->save();

        return $this->offerEntities($user, $conversation, $entities);
    }

    private function applyEntityCode(User $user, IntakeConversation $conversation, string $rawCode): RoutingPrompt
    {
        if ($conversation->selected_classification_id === null) {
            // A Sender's or a Supervisor's question: a public code, exactly as
            // it always was.
            $entity = $this->destinations->resolveEntityCodeFor($user, $rawCode);

            return $entity === null
                ? RoutingPrompt::unknownCode()
                : $this->selectEntity($user, $conversation, $entity);
        }

        $chosen = (int) $conversation->selected_classification_id;
        $inside = $this->destinations->authorizedEntitiesFor($user, $chosen);

        // A Classification the person can no longer file into ends the request
        // here rather than at the next step: an answer from another
        // Classification would otherwise read as "not found" and leave them
        // retyping into a choice that is gone.
        if ($inside->isEmpty()) {
            return RoutingPrompt::restart();
        }

        // Inside the chosen Classification only. A real, authorised branch of
        // another Classification the same Operator serves is not found here,
        // exactly like a code nobody has — the choice already made is the
        // context.
        $entity = $this->destinations->resolveEntityCodeFor($user, $rawCode);
        if ($entity !== null && (int) $entity->classification_id === $chosen) {
            return $this->selectEntity($user, $conversation, $entity);
        }

        return $this->searchByName($user, $conversation, $inside, $rawCode);
    }

    /**
     * Typed text that is not one of the chosen Classification's codes, read as
     * a branch name — among that Classification's authorised branches whose
     * names may be shown, and nowhere else.
     *
     * A Classification that draws its branches by code takes codes only, as it
     * always has: a name there would be matched against something the person
     * is never shown, and the reply would put the link between a name and a
     * code onto Telegram.
     *
     * @param  Collection<int,Entity>  $inside  the chosen Classification's
     *                                          authorised branches, never empty
     */
    private function searchByName(User $user, IntakeConversation $conversation, Collection $inside, string $typed): RoutingPrompt
    {
        $named = $inside->filter(fn (Entity $entity): bool => $this->isDrawnByName($entity));
        if ($named->isEmpty()) {
            return RoutingPrompt::unknownCode();
        }

        $found = EntityNameSearch::in($named, $typed);

        $entity = $found->resolved();
        if ($entity !== null) {
            return $this->selectEntity($user, $conversation, $entity);
        }

        if ($found->kind === EntityNameSearch::NONE) {
            return RoutingPrompt::searched($this->entityChoicesFor($inside, distinct: true), RoutingPrompt::SEARCH_NOT_FOUND);
        }

        // Never more than one page: a search that matches more than that has
        // not narrowed anything yet, and the person is told to type more.
        $shown = array_slice($found->entities, 0, EntityChoice::PAGE_SIZE);

        return RoutingPrompt::searched(
            $this->entityChoicesFor($shown, distinct: true),
            match (true) {
                $found->kind === EntityNameSearch::SAME_NAME => RoutingPrompt::SEARCH_SAME_NAME,
                count($found->entities) > count($shown) => RoutingPrompt::SEARCH_CANDIDATES_CAPPED,
                default => RoutingPrompt::SEARCH_CANDIDATES,
            },
        );
    }

    /**
     * The Entity question for this set, or the one Entity in it taken without
     * asking.
     *
     * Inside an Operator's Classification the question also takes a typed
     * name, and two buttons that would read the same carry their codes.
     *
     * @param  Collection<int,Entity>  $entities  never empty
     */
    private function offerEntities(User $user, IntakeConversation $conversation, Collection $entities): RoutingPrompt
    {
        if ($entities->count() > 1) {
            $insideClassification = $conversation->selected_classification_id !== null;

            return RoutingPrompt::askEntity(
                $this->entityChoicesFor($entities, distinct: $insideClassification),
                searchable: $insideClassification && $entities->contains(fn (Entity $entity): bool => $this->isDrawnByName($entity)),
            );
        }

        return $this->selectEntity($user, $conversation, $entities->first());
    }

    private function applyPlaceCode(User $user, IntakeConversation $conversation, string $rawCode): RoutingPrompt
    {
        $entity = $conversation->selected_entity_id === null
            ? null
            : Entity::query()->with('classification')->find($conversation->selected_entity_id);

        if ($entity === null) {
            return RoutingPrompt::restart();
        }

        // «بدون جهة فرعية», tapped or typed: the branch with no Place (owner,
        // 2026-10-20). Finalized like a Place would be, so the Entity is
        // re-authorised before anything resolves.
        if ($rawCode === EntityChoice::NO_PLACE_CALLBACK || trim($rawCode) === EntityChoice::NO_PLACE_LABEL) {
            $conversation->forceFill([
                'selected_distribution_place_id' => null,
                'state_version' => (int) $conversation->state_version + 1,
            ])->save();

            return $this->finalize($conversation);
        }

        /*
         * Scoped to the Entity already chosen, and this is the shared-place
         * case in one line.
         *
         * A code naming a real Place linked to some *other* Entity the same
         * operator is assigned to is refused here. "It is one of mine" is not
         * the question — the selected Entity is the context, and a Place that
         * two branches share must not be allowed to move the request to the
         * other one.
         */
        $place = $this->destinations->resolvePlaceCodeFor($user, $entity, $rawCode);
        if ($place === null) {
            // The question stays open, «بدون جهة فرعية» with it.
            return RoutingPrompt::unknownPlaceCode();
        }

        $conversation->forceFill([
            'selected_distribution_place_id' => $place->getKey(),
            'state_version' => (int) $conversation->state_version + 1,
        ])->save();

        return $this->finalize($conversation);
    }

    /** Fixes the Entity, then resolves the Place question behind it. */
    private function selectEntity(User $user, IntakeConversation $conversation, Entity $entity): RoutingPrompt
    {
        $places = $this->destinations->authorizedPlacesFor($user, $entity);

        if ($places->isEmpty()) {
            // Nothing to ask: the Entity alone is the destination. Finalized
            // like any other choice, so the Entity is re-authorised before the
            // caller moves on.
            $conversation->forceFill([
                'selected_entity_id' => $entity->getKey(),
                'selected_distribution_place_id' => null,
                'state_version' => (int) $conversation->state_version + 1,
            ])->save();

            return $this->finalize($conversation);
        }

        $conversation->forceFill([
            'selected_entity_id' => $entity->getKey(),
            'selected_distribution_place_id' => null,
            'step' => self::STEP_PLACE,
            'state_version' => (int) $conversation->state_version + 1,
        ])->save();

        if ($places->count() > 1) {
            return RoutingPrompt::askPlace($this->placeCodesFor($places));
        }

        $conversation->forceFill([
            'selected_distribution_place_id' => $places->first()->getKey(),
        ])->save();

        return $this->finalize($conversation);
    }

    // -----------------------------------------------------------------------
    // Internals
    // -----------------------------------------------------------------------

    /**
     * The platform user this conversation is acting as, if it may still act.
     *
     * Null for an expired conversation, one that never pinned a user, and one
     * whose user has since been disabled — all of which the caller turns into
     * the same restart message.
     */
    private function actor(IntakeConversation $conversation): ?User
    {
        if ($conversation->acting_user_id === null) {
            return null;
        }
        if ($conversation->expires_at !== null && $conversation->expires_at->isPast()) {
            return null;
        }

        $user = User::query()->find($conversation->acting_user_id);

        return $user === null || $user->isDisabled() ? null : $user;
    }

    /**
     * The Entities to offer, each with the caption it is drawn with.
     *
     * An Entity without a code is dropped rather than shown by name or by id.
     * It should be unreachable — the readiness verifier fails on a selectable
     * Entity with no code — and if it is ever reached, offering nothing is the
     * only answer that does not leak. Silence here is loud in the verifier.
     * That holds whether or not names are switched on: a named button with no
     * code behind it would be a button that cannot be resolved.
     *
     * ## The policy is read per Entity, not once per prompt
     *
     * `telegram_show_entity_names` belongs to the Classification that owns the
     * Entity, and this list is not always one Classification's: a holder of
     * submit-anywhere who is not asked the Classification is offered branches
     * of several in the same prompt. Read once for the whole prompt, one
     * Classification's decision would silently govern another's names — which
     * is the one thing a per-Classification setting must never do.
     *
     * The set itself is unchanged. It arrives from
     * `RequestDestinationService::authorizedEntitiesFor()` and this method only
     * decides how each surviving row is drawn; nothing here widens it, and an
     * Entity outside the actor's grants is not in it to be named.
     *
     * `$distinct` gives two named branches whose captions would read the same
     * their codes as well (`EntityChoice::withCode()`), so an explicit choice
     * between same-named branches is a choice somebody can actually make. On
     * an Operator's questions only; a Sender's and a Supervisor's are drawn as
     * they always were.
     *
     * @param  iterable<Entity>  $entities
     * @return list<EntityChoice>
     */
    private function entityChoicesFor(iterable $entities, bool $distinct = false): array
    {
        $choices = [];
        foreach ($entities as $entity) {
            $code = $entity->public_code;
            if (! is_string($code) || $code === '') {
                continue;
            }

            $choices[] = $this->isDrawnByName($entity)
                ? EntityChoice::named($code, $entity->name)
                : EntityChoice::byCode($code);
        }

        if (! $distinct) {
            return $choices;
        }

        $seen = array_count_values(array_map(
            static fn (EntityChoice $choice): string => EntityNameSearch::normalize($choice->label),
            $choices,
        ));

        return array_map(
            static fn (EntityChoice $choice): EntityChoice => $seen[EntityNameSearch::normalize($choice->label)] > 1 ? $choice->withCode() : $choice,
            $choices,
        );
    }

    /** Whether this branch's own Classification draws its branches by name. */
    private function isDrawnByName(Entity $entity): bool
    {
        $entity->loadMissing('classification');

        return $entity->classification?->telegram_show_entity_names === true;
    }

    /**
     * The Classifications an Operator files inside, in the order they are
     * offered: two or more is the question, one is selected for them, and none
     * — a Sender, a Supervisor — means the Classification is derived.
     *
     * Built from the same Entity set the Entity question would offer, so a
     * Classification is an option exactly when it has a branch that question
     * could draw: one whose branches all lack a public code would lead to an
     * empty question, and is left off rather than offered.
     *
     * @param  Collection<int,Entity>  $entities  `authorizedEntitiesFor()`, unnarrowed
     * @return list<int>
     */
    private function classificationIdsToOffer(User $user, Collection $entities): array
    {
        $ids = [];
        foreach ($this->destinations->classificationChoicesFor($user) as $classification) {
            $id = (int) $classification->getKey();
            if ($this->entityChoicesFor($entities->where('classification_id', $id)) !== []) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * The Classification question's buttons: an Operator's own Classifications
     * by name (`ClassificationChooserNamePolicy`), any other by its branches.
     *
     * @param  Collection<int,Entity>  $entities  `authorizedEntitiesFor()`, unnarrowed
     * @param  list<int>  $ids  `classificationIdsToOffer()`
     * @return list<ClassificationChoice>
     */
    private function classificationButtons(User $user, Collection $entities, array $ids): array
    {
        $names = $this->classificationNames->namesFor($user);

        return array_map(
            fn (int $id): ClassificationChoice => isset($names[$id])
                ? ClassificationChoice::named($id, $names[$id])
                : ClassificationChoice::byBranches($id, $this->entityChoicesFor($entities->where('classification_id', $id))),
            $ids,
        );
    }

    /**
     * @param  iterable<DistributionPlace>  $places
     * @return list<string>
     */
    private function placeCodesFor(iterable $places): array
    {
        $codes = [];
        foreach ($places as $place) {
            $code = $place->public_code;
            if (is_string($code) && $code !== '') {
                $codes[] = $code;
            }
        }

        return $codes;
    }
}
