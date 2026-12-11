<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Models\User;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Services\EntityBound\ClassificationChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestination;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\EntityBound\RoutingPrompt;

/**
 * Where the request is going — asked once, the same way, in all three wizards.
 *
 * This replaces `ResolvesSenderPlaceCode`, which asked one question: "which
 * place code?" That was correct while a sender belonged to exactly one Entity,
 * because the Entity was then a fact about the person rather than a choice, and
 * a Place identified its Entity by carrying its id.
 *
 * Neither of those holds now.
 *
 * **A sender may cover several branches.** The old step resolved the Place
 * against `$identity->entity`, which is the *first* of their assignments in id
 * order. For anybody with two, every request would have been filed against one
 * arbitrary branch, and a code from the other would have been refused as if it
 * were somebody else's.
 *
 * **A Place may serve several Entities.** So `distribution_place_id` no longer
 * determines `entity_id`, and asking only for a place code leaves the
 * destination genuinely ambiguous — the shared depot cannot say which branch
 * the request was for. The Entity has to be established first, and the Place
 * resolved inside it.
 *
 * All of that logic lives in `RequestRoutingStateMachine`; this trait is the
 * adapter between it and the wizard's `StepResult`. It deliberately holds no
 * rules of its own: a second place for "which branch may this person use" is a
 * second place for it to be wrong.
 *
 * ## What may be printed, and what still may not
 *
 * No distribution place name, ever, and no classification name in any message
 * text. `RoutingPrompt` has no field a Place name or a message-borne
 * Classification name can go in, so a formatter that wanted to add one would
 * have nothing to read. The one Classification name that reaches Telegram is a
 * button caption on the Classification question an Operator of several is
 * asked (owner, 2026-10-21) — their own Classifications only
 * (`ClassificationChooserNamePolicy`); any other option there is drawn by its
 * branches (`ClassificationChoice`).
 *
 * An **Entity** may be drawn by name on a button, and only when its own
 * Classification has set `telegram_show_entity_names`. That is the owner's
 * exception, and it is narrow by construction: only Entities, only where
 * somebody is being asked to choose one, only the ones they are already
 * authorised for, and only as a caption — the callback carries the public code.
 *
 * The names still travel into the conversation's own `collected` row and into
 * the submission's historical text columns, which are on our servers.
 *
 * The using class must provide, as promoted constructor properties:
 *
 *  - `$messages`   IntakeMessageCatalog
 *  - `$routing`    RequestRoutingStateMachine
 *  - `$identities` SenderIdentityResolver
 */
trait RoutesRequestDestination
{
    /**
     * Open the routing question, carrying whatever the previous step collected.
     *
     * Often it asks nothing. One branch with one place — or none — resolves
     * outright and the sender goes straight to the next question — being asked to choose
     * from a list of one is friction that also trains people to tap without
     * reading, so the tap that matters looks like all the others.
     *
     * @param  array<string,mixed>  $patch
     */
    private function beginRouting(
        IntakeConversation $c,
        array $patch,
        string $resolvedMessage,
        string $resolvedStep,
    ): StepResult {
        $user = $this->actingUser($c);
        if ($user === null) {
            // Worth saying plainly, unlike everything else here: an unfinished
            // sender account is something they can go and get fixed, and a
            // generic refusal would send them looking for a code problem they
            // do not have.
            return new StepResult(failed: true, message: $this->messages->entityBoundSetupIncomplete());
        }

        return $this->fromPrompt(
            $this->routing->start($user, $c),
            $patch,
            $resolvedMessage,
            $resolvedStep,
        );
    }

    /**
     * Apply a code the sender typed at either routing step.
     *
     * One entry point for both, because the state machine already knows which
     * question is open. Deciding here from the conversation's step would be a
     * second copy of that, and the two would eventually disagree about which
     * scope a code is resolved in — which is the difference between refusing a
     * shared depot's code and silently filing against the wrong branch.
     */
    private function continueRouting(
        IntakeConversation $c,
        string $text,
        string $resolvedMessage,
        string $resolvedStep,
    ): StepResult {
        /*
         * A page tap is navigation, not an answer.
         *
         * Detected here rather than in the dispatcher so it stays on the one
         * road every routing answer takes, and so a page number can never be
         * resolved as a code. It cannot collide with one either: a public code
         * is six characters of `[A-HJ-NP-Z2-9]`, and this prefix contains a
         * colon.
         */
        if (str_starts_with($text, EntityChoice::PAGE_CALLBACK_PREFIX)) {
            return $this->repaginate($c, (int) substr($text, strlen(EntityChoice::PAGE_CALLBACK_PREFIX)));
        }
        if (str_starts_with($text, ClassificationChoice::PAGE_CALLBACK_PREFIX)) {
            return $this->repaginateClassifications(
                $c,
                (int) substr($text, strlen(ClassificationChoice::PAGE_CALLBACK_PREFIX)),
                $resolvedMessage,
                $resolvedStep,
            );
        }

        return $this->fromPrompt(
            $this->routing->apply($c, $text),
            [],
            $resolvedMessage,
            $resolvedStep,
        );
    }

    /**
     * One prompt, turned into the wizard's answer.
     *
     * @param  array<string,mixed>  $patch
     */
    private function fromPrompt(
        RoutingPrompt $prompt,
        array $patch,
        string $resolvedMessage,
        string $resolvedStep,
    ): StepResult {
        if ($prompt->kind === RoutingPrompt::KIND_RESOLVED && $prompt->destination !== null) {
            return new StepResult(
                message: $resolvedMessage,
                nextStep: $resolvedStep,
                patch: $patch + $this->patchFor($prompt->destination),
            );
        }

        if ($prompt->isTerminal()) {
            // A refused Place code leaves the Place question open, and its
            // «بدون جهة فرعية» answer stays on screen with the refusal.
            return new StepResult(
                failed: true,
                message: $this->promptText($prompt),
                keyboard: $prompt->placeStillAsked ? $this->placeKeyboard() : null,
            );
        }

        return new StepResult(
            message: $this->promptText($prompt),
            // The same constants the state machine wrote onto the conversation
            // a moment ago. `advance()` sets the step again from this value, so
            // the two must be the same string — otherwise the next message
            // arrives at a step the machine does not recognise, and a request
            // that was going fine restarts for no reason the sender can see.
            nextStep: match ($prompt->kind) {
                RoutingPrompt::KIND_ASK_CLASSIFICATION => RequestRoutingStateMachine::STEP_CLASSIFICATION,
                RoutingPrompt::KIND_ASK_ENTITY => RequestRoutingStateMachine::STEP_ENTITY,
                default => RequestRoutingStateMachine::STEP_PLACE,
            },
            patch: $patch,
            keyboard: match ($prompt->kind) {
                RoutingPrompt::KIND_ASK_CLASSIFICATION => $this->classificationKeyboard($prompt),
                RoutingPrompt::KIND_ASK_PLACE => $this->placeKeyboard(),
                default => $this->entityKeyboard($prompt),
            },
        );
    }

    /**
     * The Classification question's buttons, one page of them.
     *
     * Buttons only: a Classification has no code to type, and the caption —
     * the Operator's own Classification's name, or another's branches — is
     * never read back. The callback carries the Classification's id, which the
     * routing state machine accepts only while it is one of the person's
     * current choices.
     *
     * @return array<int,array<int,array<string,string>>>
     */
    private function classificationKeyboard(RoutingPrompt $prompt, int $page = 0): array
    {
        $choices = $prompt->classifications;
        $pages = max(1, (int) ceil(count($choices) / EntityChoice::PAGE_SIZE));
        // Clamped, like the Entity pager: a stale page number lands somewhere real.
        $page = max(0, min($page, $pages - 1));

        $rows = [];
        foreach (array_slice($choices, $page * EntityChoice::PAGE_SIZE, EntityChoice::PAGE_SIZE) as $choice) {
            $rows[] = [['text' => $choice->label, 'callback_data' => $choice->callbackData()]];
        }

        if ($pages > 1) {
            $rows[] = $this->pagerRow($page, $pages, ClassificationChoice::PAGE_CALLBACK_PREFIX);
        }

        return $rows;
    }

    /**
     * The Place question's one button: «بدون جهة فرعية».
     *
     * The Places themselves stay typed codes, as they always were; this is the
     * explicit way to answer "none" (owner, 2026-10-20: a Place is optional).
     * It carries no identifier — the routing state machine reads it as the
     * Entity alone, at the Place step only.
     *
     * @return array<int,array<int,array<string,string>>>
     */
    private function placeKeyboard(): array
    {
        return [[[
            'text' => EntityChoice::NO_PLACE_LABEL,
            'callback_data' => EntityChoice::NO_PLACE_CALLBACK,
        ]]];
    }

    /**
     * What the bot actually sends, and where that wording comes from.
     *
     * The prompt decides *which* message; the catalog says what it reads like.
     * Both parts matter and they are separate on purpose.
     *
     * `RoutingPrompt` carries a message of its own, and it is not used here.
     * Its wording is the minimum a caller with no catalog could send, and this
     * caller has one: every other thing this bot says lives in
     * `IntakeMessageCatalog`, alongside the "check the code on the «جهتي» page,
     * or send /الغاء" half that turns a refusal into something a person can act
     * on. Two files writing bot copy is two files to keep in Arabic agreement.
     *
     * Nothing is lost from the confidentiality guarantee: the catalog methods
     * used here take no arguments, so there is still nothing a name could be
     * interpolated through. The prompt's own message keeps that property for
     * the state machine's tests, which assert it directly.
     *
     * Denied and restart keep their split. A timeout told as a refusal reads as
     * an accusation for something the person did not do, and people accused
     * wrongly stop reading refusals — including the ones that matter.
     */
    private function promptText(RoutingPrompt $prompt): string
    {
        $message = match ($prompt->kind) {
            /*
             * The wording follows what is actually on screen.
             *
             * Every branch drawn as a code keeps the exact question this flow
             * has always asked — "send the six-character code" is right when
             * that is the only way to answer. As soon as one branch is a named
             * button that sentence is wrong copy: it names an input the person
             * is not being offered and sends them to look up something they can
             * see. The neutral form asks for the branch instead, and still
             * explains the codes when a mixed prompt is listing some.
             */
            RoutingPrompt::KIND_ASK_CLASSIFICATION => $this->messages->askClassificationChoice(
                $prompt->refused,
                byBranches: array_filter($prompt->classifications, static fn (ClassificationChoice $choice): bool => ! $choice->named) !== [],
            ),
            RoutingPrompt::KIND_ASK_ENTITY => match ($prompt->search) {
                RoutingPrompt::SEARCH_SAME_NAME => $this->messages->entitySearchSameName(),
                RoutingPrompt::SEARCH_CANDIDATES => $this->messages->entitySearchCandidates(),
                RoutingPrompt::SEARCH_CANDIDATES_CAPPED => $this->messages->entitySearchCandidates(capped: true),
                RoutingPrompt::SEARCH_NOT_FOUND => $this->messages->entitySearchNotFound(),
                default => $prompt->hasNamedChoices()
                    ? $this->messages->askEntityChoice($prompt->unnamedCodes() !== [], $prompt->searchable)
                    : $this->messages->askEntityCode(),
            },
            RoutingPrompt::KIND_ASK_PLACE => $this->messages->askPlaceCode(),
            RoutingPrompt::KIND_RESTART => $this->messages->routingRestart(),
            // Every unusable code, identically — and "nothing to file against"
            // separated from it, because the sender sent nothing wrong and
            // telling them to check a code would send them looking for a
            // problem they do not have.
            //
            // Split on the reason rather than on "was this prompt carrying
            // codes", which is what the first version did and which got it
            // backwards: a refused code carries no codes either, so every
            // mistyped code answered "there are no branches available".
            RoutingPrompt::KIND_DENIED => $prompt->reason === RoutingPrompt::REASON_UNKNOWN_CODE
                ? $this->messages->placeCodeUnavailable()
                // No branch at all. A branch without a Place is not this: it
                // resolves to the branch alone.
                : $this->messages->noRoutingTargets(),
            default => $this->messages->placeCodeUnavailable(),
        };

        if ($prompt->codes === []) {
            return $message;
        }

        /*
         * The body lists the branches that are *not* drawn by name, and only
         * those.
         *
         * A Classification that opted in gets buttons, and its names stay off
         * this text on purpose: `sendCustomerMessage()` mirrors the body into
         * the classification's relay group and a button caption is not
         * mirrored, so listing the names here would copy them into a second
         * chat that never asked to see them.
         *
         * A Classification that did not opt in gets exactly what it always got
         * — its codes, printed here, typed back. "Off preserves the existing
         * behaviour" has to mean that: a button captioned with a code is a
         * different interaction, and it is not one that branch agreed to.
         *
         * The two halves meet in one prompt for an operator assigned across
         * both, and they resolve identically — `apply()` takes the same string
         * from a tap and from a typed message.
         *
         * No names and no numbering in the list. A numbered list would be a
         * second identifier for the same thing — "reply 2" is easier to mistype
         * into the wrong branch than a six-character code, and it would mean
         * the visible order decided where a request went.
         */
        $codes = $prompt->kind === RoutingPrompt::KIND_ASK_ENTITY
            ? $prompt->unnamedCodes()
            : $prompt->codes;

        if ($codes === []) {
            return $message;
        }

        return $message."\n\n".implode("\n", $codes);
    }

    /**
     * The Entity buttons for one page, or null when this prompt has none.
     *
     * Null for every prompt except the Entity question and for a Classification
     * that has not opted into names — those render the way this flow always
     * has, as a list of codes.
     *
     * There is no "too many" case. `telegram_show_entity_names` is a
     * presentation policy for a Classification, not a hint: a person with
     * twenty branches and a person with sixty are owed the same answer, and
     * falling back to codes past a threshold would show somebody the exact
     * thing their Classification decided they should not have to read. Long
     * lists page instead.
     *
     * ## The caption is drawn; the code is carried
     *
     * `callback_data` is the public code and nothing else. A name is display
     * text: it can be edited between the moment this keyboard is drawn and the
     * moment somebody taps it, and a button that carried its own caption back
     * would either fail on a renamed branch or, worse, match a different one.
     * The code cannot move.
     *
     * A navigation button carries a page number and nothing else — no name, and
     * no identity. Which branches that page holds is recomputed from the
     * actor's grants when they tap it, so a page number is a position in a list
     * that is built fresh, never a claim about what is in it.
     *
     * @return ?array<int,array<int,array<string,string>>>
     */
    private function entityKeyboard(RoutingPrompt $prompt, int $page = 0): ?array
    {
        if ($prompt->kind !== RoutingPrompt::KIND_ASK_ENTITY || ! $prompt->hasNamedChoices()) {
            return null;
        }

        /*
         * Only the named branches go on buttons.
         *
         * The rest are listed in the body and typed, which is what their own
         * Classification asked for by leaving the setting off. Paging counts
         * the named ones only, so a long list of opted-out branches cannot push
         * the opted-in ones onto a second page nobody looks for.
         */
        $choices = $prompt->namedChoices();
        $total = count($choices);
        $pages = max(1, (int) ceil($total / EntityChoice::PAGE_SIZE));
        // Clamped rather than trusted. A page number arrives from a callback,
        // and a stale one — from a keyboard drawn when the actor held more
        // branches — must land somewhere real instead of on an empty screen.
        $page = max(0, min($page, $pages - 1));

        $rows = [];
        foreach (array_slice($choices, $page * EntityChoice::PAGE_SIZE, EntityChoice::PAGE_SIZE) as $choice) {
            // One per row. Two short branch names side by side would be fine
            // and three long ones would be unreadable, and which it is not
            // known until runtime.
            $rows[] = [[
                'text' => $choice->label,
                'callback_data' => EntityChoice::CALLBACK_PREFIX.$choice->code,
            ]];
        }

        if ($pages > 1) {
            $rows[] = $this->pagerRow($page, $pages, EntityChoice::PAGE_CALLBACK_PREFIX);
        }

        // Search results are one short page, and the way back to the whole
        // question is the first page of it — rebuilt from current authority,
        // like any page.
        if ($prompt->isSearchResult()) {
            $rows[] = [['text' => EntityChoice::ALL_BRANCHES_LABEL, 'callback_data' => EntityChoice::PAGE_CALLBACK_PREFIX.'0']];
        }

        return $rows;
    }

    /**
     * Previous / Next, and where in the list this is.
     *
     * The counter is there because a keyboard of ten branches out of sixty
     * looks exactly like a keyboard of ten branches out of ten, and somebody
     * who cannot see their branch needs to know whether to keep looking.
     * Western digits: it is a position, not a quantity anybody reads aloud.
     *
     * @return array<int,array<string,string>>
     */
    private function pagerRow(int $page, int $pages, string $prefix): array
    {
        $row = [];
        if ($page > 0) {
            $row[] = ['text' => '‹ السابق', 'callback_data' => $prefix.($page - 1)];
        }
        $row[] = [
            'text' => ($page + 1).'/'.$pages,
            // Telegram requires callback_data on every button. This one is
            // answered by doing nothing, so tapping the counter is inert rather
            // than a way to reach a handler that was never meant for it.
            'callback_data' => EntityChoice::PAGE_NOOP,
        ];
        if ($page < $pages - 1) {
            $row[] = ['text' => 'التالي ›', 'callback_data' => $prefix.($page + 1)];
        }

        return $row;
    }

    /**
     * Redraw the Entity question at another page.
     *
     * Everything is recomputed: the state machine is asked again, so the branch
     * list is rebuilt from the actor's grants as they stand at the tap. A page
     * number cannot carry an Entity that has since left their scope, because it
     * carries no Entity at all — it says "second page of whatever you may file
     * for now".
     *
     * Returns a failure when the answer is no longer the Entity question, which
     * is what a tap on a keyboard from an abandoned conversation produces.
     *
     * Inside the Classification an Operator chose, when they chose one: the
     * page is of that Classification's branches, and turning it neither resets
     * the choice nor asks it again.
     */
    private function repaginate(IntakeConversation $c, int $page): StepResult
    {
        $user = $this->actingUser($c);
        if ($user === null) {
            return new StepResult(failed: true, message: $this->messages->entityBoundSetupIncomplete());
        }

        $prompt = $this->routing->reopenEntityQuestion($user, $c);
        if ($prompt->kind !== RoutingPrompt::KIND_ASK_ENTITY) {
            // The set changed under them — down to one branch, or to none. The
            // state machine has already decided what that means; render it.
            return $this->fromPrompt($prompt, [], $this->messages->askPlaceCode(), RequestRoutingStateMachine::STEP_PLACE);
        }

        return new StepResult(
            message: $this->promptText($prompt),
            nextStep: RequestRoutingStateMachine::STEP_ENTITY,
            keyboard: $this->entityKeyboard($prompt, $page),
        );
    }

    /**
     * Redraw the Classification question at another page, rebuilt from the
     * person's current authority — or whatever the routing makes of a choice
     * that has since gone away.
     */
    private function repaginateClassifications(
        IntakeConversation $c,
        int $page,
        string $resolvedMessage,
        string $resolvedStep,
    ): StepResult {
        $user = $this->actingUser($c);
        if ($user === null) {
            return new StepResult(failed: true, message: $this->messages->entityBoundSetupIncomplete());
        }

        $prompt = $this->routing->reopenClassificationQuestion($user, $c);
        if ($prompt->kind !== RoutingPrompt::KIND_ASK_CLASSIFICATION) {
            return $this->fromPrompt($prompt, [], $resolvedMessage, $resolvedStep);
        }

        return new StepResult(
            message: $this->promptText($prompt),
            nextStep: RequestRoutingStateMachine::STEP_CLASSIFICATION,
            keyboard: $this->classificationKeyboard($prompt, $page),
        );
    }

    /**
     * The canonical destination, ready to store.
     *
     * Ids for the submission's foreign keys, names for the historical text
     * columns every existing screen reads, and the place code for the review
     * message — which is the only one of them the bot ever prints. All three
     * Place keys are null for a destination with no Place: the review then
     * prints no Place line, and nothing stands in for the missing record.
     *
     * `entity_id` is written explicitly rather than inferred from the place
     * later. Once a Place is shared it cannot be recovered from
     * `distribution_place_id`, so a row missing it is a row whose destination
     * is genuinely unknown.
     *
     * @return array<string,mixed>
     */
    private function patchFor(RequestDestination $destination): array
    {
        $patch = $destination->columns() + [
            'entity' => $destination->entity->name,
            'distribution_place' => $destination->place?->name,
            'place_public_code' => $destination->place?->public_code,
        ];

        /*
         * Whether the review may repeat the branch by name.
         *
         * `entity` above is the historical text column and has always been
         * written; it is on our servers and the review never printed it. This
         * separate key is the permission to print it, decided here — where the
         * Classification that owns the destination is known — so the message
         * catalog stays a formatter and never has to look a policy up.
         *
         * Absent means absent. A review assembled without this key renders
         * exactly as it does today, which is what every other request type and
         * every Classification with the setting off will get.
         */
        if ($destination->classification->telegram_show_entity_names) {
            $patch['entity_name_display'] = $destination->entity->name;
        }

        /*
         * Whether this request is asked «رقم الكتاب», decided once, here.
         *
         * This is the moment the Classification becomes known, and the answer
         * is kept for the rest of the conversation: an administrator turning
         * the setting on or off a minute later neither springs a question on a
         * sender mid-request nor erases a book number already given. The
         * submission keeps whatever this conversation asked and answered.
         */
        $patch['book_number_applies'] = (bool) $destination->classification->new_activation_book_number_enabled;

        return $patch;
    }

    /**
     * The platform user behind the chat.
     *
     * Resolved from the chat only at the start. From then on the state machine
     * reads the user it pinned on the conversation, so a chat re-pointed at
     * somebody else mid-request cannot finish under the previous person's
     * assignments.
     */
    private function actingUser(IntakeConversation $c): ?User
    {
        $resolved = $this->identities->fromTelegramChat((string) $c->telegram_id);

        return $resolved['identity']?->user;
    }
}
