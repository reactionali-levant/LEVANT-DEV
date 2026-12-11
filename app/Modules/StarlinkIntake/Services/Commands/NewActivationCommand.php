<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Commands;

use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\ValueObjects\MinorUnits;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\NewActivationData;
use App\Modules\StarlinkIntake\Models\IntakeConversation;
use App\Modules\StarlinkIntake\Models\IntakeSender;
use App\Modules\StarlinkIntake\Services\ActivationWorkflowGate;
use App\Modules\StarlinkIntake\Services\EntityBound\CommercialPlanChoice;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundIntakeGate;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestRoutingStateMachine;
use App\Modules\StarlinkIntake\Services\IntakeHierarchyService;
use App\Modules\StarlinkIntake\Services\IntakeValidator;
use App\Modules\StarlinkIntake\Services\Telegram\IntakeMessageCatalog;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The /جديد wizard: identifier → classification (asked of an Operator who
 * serves several, selected for one who serves one, derived for everybody
 * else) → entity, by button, code or — for an Operator — name → distribution
 * place (optional)
 * → customer name → «رقم الكتاب» (only where the destination's Classification
 * asks it) → priority, then a typed immutable review boundary.
 *
 * Confirmed serial families derive the device type (`M1HT…` and `M1FV…` Mini,
 * `4PBA…` Standard). Unknown prefixes are rejected by the serial grammar.
 *
 * The three hierarchy steps replaced free-text entry. They are numbered lists
 * rather than inline keyboards because a branch can hold hundreds of places,
 * and each level offers only the children of the level above — so a sender
 * cannot pair an entity with a place from a different branch.
 *
 * A single available classification is preselected, since asking someone to
 * choose from a list of one is friction with no purpose.
 */
final class NewActivationCommand implements CommandHandler
{
    use RoutesRequestDestination;

    public const KEY = 'new_activation';

    public function __construct(
        private readonly IntakeValidator $validator,
        private readonly IntakeMessageCatalog $messages,
        private readonly ActivationWorkflowGate $workflowGate,
        private readonly IntakeHierarchyService $hierarchy,
        private readonly EntityBoundIntakeGate $entityBound,
        private readonly RequestRoutingStateMachine $routing,
        private readonly RequestInitiatorResolver $identities,
        private readonly RequestDestinationService $destinations,
        private readonly CommercialCatalogQuery $commercialPlans,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function firstPrompt(IntakeConversation $conversation): string
    {
        return $this->messages->askIdentifier($this->mayAskBookNumber($conversation));
    }

    /**
     * Whether any destination this sender may route to asks «رقم الكتاب» —
     * the first question's total, before the destination is known. The
     * branches the router will offer are the ones asked about here.
     */
    private function mayAskBookNumber(IntakeConversation $c): bool
    {
        if (! $this->workflowGate->enabled()) {
            return false;
        }

        $user = $this->actingUser($c);
        if ($user === null) {
            return false;
        }

        $classificationIds = $this->destinations->authorizedEntitiesFor($user)->pluck('classification_id')->unique();

        return Classification::query()
            ->whereKey($classificationIds->all())
            ->where('new_activation_book_number_enabled', true)
            ->exists();
    }

    public function handleAnswer(IntakeConversation $c, string $text): StepResult
    {
        return match ($c->step) {
            'ask_identifier' => $this->identifier($c, $text),
            'ask_device_type' => $this->deviceType($c, $text),
            'ask_commercial_plan' => $this->commercialPlan($c, $text),
            // Every routing step, one arm. The state machine knows which
            // question is open; deciding it again here would be a second
            // copy of that, and the two would eventually disagree about
            // which Entity a place code is resolved inside.
            RequestRoutingStateMachine::STEP_CLASSIFICATION,
            RequestRoutingStateMachine::STEP_ENTITY,
            RequestRoutingStateMachine::STEP_PLACE => $this->routeStep($c, $text),
            'ask_classification' => $this->classification($c, $text),
            'ask_hierarchy_entity' => $this->hierarchyEntity($c, $text),
            'ask_hierarchy_place' => $this->hierarchyPlace($c, $text),
            'ask_customer_party' => $this->legacyCustomerParty($text),
            'ask_name' => $this->name($c, $text),
            'ask_book_number' => $this->bookNumber($text),
            'ask_type' => $this->typeAskedBeforeTheQuestionWasRemoved($c),
            'ask_priority' => $this->priority($c, $text),
            default => new StepResult(failed: true, message: $this->messages->unknown()),
        };
    }

    private function identifier(IntakeConversation $c, string $text): StepResult
    {
        try {
            $id = $this->validator->validateIdentifier($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidIdentifier());
        }

        $patch = ['identifier_type' => $id['type'], 'identifier_value' => $id['value']];

        return $this->continueWithCommercialChoice($c, $patch + ['device_type' => $id['device_type']]);
    }

    private function deviceType(IntakeConversation $c, string $text): StepResult
    {
        // A short-lived release asked M1FV requesters to choose a type. Such
        // conversations may still be parked here, and old callback buttons
        // may still arrive. Re-read the saved serial and ignore that answer.
        try {
            $id = $this->validator->validateIdentifier((string) ($c->collected['identifier_value'] ?? ''));
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
        }

        return $this->continueWithCommercialChoice($c, [
            'identifier_type' => $id['type'],
            'identifier_value' => $id['value'],
            'device_type' => $id['device_type'],
        ]);
    }

    /** @param array<string,mixed> $patch */
    private function continueWithCommercialChoice(IntakeConversation $c, array $patch): StepResult
    {
        if ((bool) config('accounts.dynamic_plans_enabled') && ! isset($c->collected['commercial_plan_id'])) {
            $choices = $this->commercialChoices();
            if ($choices === []) {
                return new StepResult(failed: true, message: 'لا توجد باقات تفعيل منشورة حالياً. تواصل مع الإدارة أو أرسل /الغاء.');
            }

            return new StepResult(
                message: $this->commercialPlanHeader(),
                nextStep: 'ask_commercial_plan',
                patch: $patch + ['commercial_plan_options' => $choices, 'commercial_plan_page' => 0],
                keyboard: CommercialPlanChoice::keyboard($choices, 0),
            );
        }

        return $this->continueAfterIdentifier($c, $patch);
    }

    private function commercialPlan(IntakeConversation $c, string $text): StepResult
    {
        $options = array_values((array) ($c->collected['commercial_plan_options'] ?? []));
        $liveOptions = $this->commercialChoices();

        // A pager tap redraws the same question at another page; it is not a
        // choice. It uses the live catalog so a hidden plan vanishes as soon
        // as the sender refreshes or pages the list.
        $page = CommercialPlanChoice::pageFromCallback(trim($text));
        if ($page !== null) {
            $page = CommercialPlanChoice::clampPage($page, count($liveOptions));

            return new StepResult(
                message: $this->commercialPlanHeader(),
                nextStep: 'ask_commercial_plan',
                patch: ['commercial_plan_options' => $liveOptions, 'commercial_plan_page' => $page],
                keyboard: CommercialPlanChoice::keyboard($liveOptions, $page),
            );
        }

        $choice = filter_var(trim($text), FILTER_VALIDATE_INT);
        $option = $choice === false || $choice === null
            ? null
            : ($options[$choice - 1] ?? null);
        if (! is_array($option)) {
            if (! $this->sameOfferSequence($options, $liveOptions)) {
                $page = CommercialPlanChoice::clampPage(
                    (int) ($c->collected['commercial_plan_page'] ?? 0),
                    count($liveOptions),
                );

                return new StepResult(
                    message: 'تغيّرت قائمة الباقات. اختر من القائمة المحدّثة.',
                    nextStep: 'ask_commercial_plan',
                    patch: ['commercial_plan_options' => $liveOptions, 'commercial_plan_page' => $page],
                    keyboard: CommercialPlanChoice::keyboard($liveOptions, $page),
                );
            }

            // The refusal redraws the SAME page's buttons rather than a bare
            // text error, so a mistaken number leaves the sender looking at the
            // choices again. The failed path does not advance the step, so the
            // stored page is still the one on screen. Redrawing bumps the
            // revision like any other screen (`renderCustomer`), so the buttons
            // it draws are the live ones and the prior screen's are refused.
            return new StepResult(
                failed: true,
                message: 'رقم غير صحيح. اختر الباقة من الأزرار المعروضة أو أرسل رقم أحد الخيارات.',
                keyboard: CommercialPlanChoice::keyboard($liveOptions, (int) ($c->collected['commercial_plan_page'] ?? 0)),
            );
        }

        // The catalog may have been edited while the chooser was open. A
        // stored button is only a valid new selection if that exact offer is
        // still present in the live new-activation catalog. Refresh the
        // conversation and its revision so old button positions cannot bind
        // to a different offer after the list changes.
        $currentOption = $this->matchingOffer($liveOptions, $option);
        if ($currentOption === null) {
            return new StepResult(
                message: 'تغيّرت قائمة الباقات منذ فتحها. اختر من القائمة المحدّثة.',
                nextStep: 'ask_commercial_plan',
                patch: ['commercial_plan_options' => $liveOptions, 'commercial_plan_page' => 0],
                keyboard: CommercialPlanChoice::keyboard($liveOptions, 0),
            );
        }

        return $this->continueAfterIdentifier($c, [
            'identifier_type' => $c->collected['identifier_type'],
            'identifier_value' => $c->collected['identifier_value'],
            ...$this->commercialSelectionAttributes([
                'commercial_plan_id' => $currentOption['plan_id'] ?? null,
                'commercial_price_id' => $currentOption['price_id'] ?? null,
                'commercial_configuration_id' => $currentOption['configuration_id'] ?? null,
                'commercial_pricing_token' => $currentOption['pricing_token'] ?? null,
                'commercial_plan_preview' => $currentOption['preview'] ?? null,
            ]),
        ]);
    }

    /**
     * Every published New Activation choice, in offer order: fixed plans at
     * their price version, then data-block configurations at their final price
     * and the token of that price. Each option keeps the plan name (for the
     * button caption), the ids and the token, and a `preview` that still holds
     * the price for the review screen; the filing prices it again and refuses a
     * price that moved. The price is deliberately absent from the caption — it
     * is shown at review and frozen at filing, never in the chooser.
     *
     * @return list<array{name_ar:string,plan_id:int,price_id?:int,configuration_id?:int,pricing_token?:string,preview:string}>
     */
    private function commercialChoices(): array
    {
        $choices = [];
        foreach ($this->commercialPlans->customerOffersAnyRegion('new_activation', 'USD') as $offer) {
            $choices[] = [
                'name_ar' => $offer['plan']['name_ar'],
                'plan_id' => $offer['plan']['id'],
                'price_id' => $offer['price']['id'],
                'preview' => $this->preview($offer['plan']['name_ar'], $offer['price']),
            ];
        }
        foreach ($this->commercialPlans->configurationOffersAnyRegion('new_activation', 'USD') as $offer) {
            $choices[] = [
                'name_ar' => $offer['configuration']['name_ar'],
                'plan_id' => $offer['plan']['id'],
                'configuration_id' => $offer['configuration']['id'],
                'pricing_token' => $offer['price']['pricing_token'],
                'preview' => $this->preview($offer['configuration']['name_ar'], $offer['price']),
            ];
        }

        return $choices;
    }

    /** @param list<array<string,mixed>> $options @param array<string,mixed> $candidate @return array<string,mixed>|null */
    private function matchingOffer(array $options, array $candidate): ?array
    {
        foreach ($options as $option) {
            if ((int) ($option['plan_id'] ?? 0) === (int) ($candidate['plan_id'] ?? -1)
                && (int) ($option['configuration_id'] ?? 0) === (int) ($candidate['configuration_id'] ?? 0)) {
                return $option;
            }
        }

        return null;
    }

    /** @param list<array<string,mixed>> $stored @param list<array<string,mixed>> $live */
    private function sameOfferSequence(array $stored, array $live): bool
    {
        if (count($stored) !== count($live)) {
            return false;
        }

        foreach ($stored as $index => $option) {
            if (! is_array($option)
                || (int) ($option['plan_id'] ?? 0) !== (int) ($live[$index]['plan_id'] ?? -1)
                || (int) ($option['configuration_id'] ?? 0) !== (int) ($live[$index]['configuration_id'] ?? 0)) {
                return false;
            }
        }

        return true;
    }

    /**
     * What the review screen repeats back: the name and the price shown. A
     * preview only — the filing prices the choice again from its ids.
     *
     * @param  array{sell_price_minor:int,minor_unit_exponent:int,currency:string}  $price
     */
    private function preview(string $name, array $price): string
    {
        return $name.' — '.MinorUnits::toDecimal($price['sell_price_minor'], $price['minor_unit_exponent']).' '.$price['currency'];
    }

    /**
     * The plan question's text, above the buttons that answer it. The plans are
     * the buttons, one per name, so the body carries no list and no price; the
     * review shows the price back. How the price is computed and kept is not
     * the requester's business (owner, 2026-11-14) and is not said here — the
     * filing still computes and freezes it (`commercialSelectionAttributes`).
     */
    private function commercialPlanHeader(): string
    {
        return "اختر الباقة المطلوبة للتفعيل من الأزرار أدناه.\nللإلغاء أرسل /الغاء.";
    }

    /** @param array<string,mixed> $patch */
    private function continueAfterIdentifier(IntakeConversation $c, array $patch): StepResult
    {

        if (! $this->workflowGate->enabled()) {
            return new StepResult(
                message: $this->messages->askCustomerParty(),
                nextStep: 'ask_customer_party',
                patch: $patch,
            );
        }

        /*
         * One question, a code, and never a list of names.
         *
         * The three hierarchy steps below used to run whenever the entity-bound
         * flag was off. They asked the sender to pick a classification, then an
         * entity, then a place — by printing the names of each into Telegram.
         *
         * The owner's rule is that no classification, entity or place name
         * reaches Telegram for anybody. A menu is a message like any other, so
         * the legacy path is not a lesser exposure than a confirmation screen;
         * it is a larger one, because it lists every branch the sender may
         * reach rather than the one they chose.
         *
         * The place code carries the same information without the names: six
         * characters the server resolves to a `(entity, place)` pair it
         * verifies against the sender's own grants. `openClassificationStep()`
         * and its two siblings are kept and unreferenced deliberately — they
         * are what the web workspace's picker is modelled on, and deleting them
         * would take that reference with them.
         */
        return $this->toTheName($this->beginRouting($c, $patch, $this->messages->askName(), 'ask_name'));
    }

    /**
     * One code, at whichever routing question is open.
     *
     * A refusal lands while the sender is still looking at the prompt
     * rather than after they have filled in four more fields, and every
     * refusal reads the same: unknown, malformed, another branch's, or a
     * relationship somebody switched off are one answer, because a
     * difference between them would confirm whose a guessed code is.
     */
    private function routeStep(IntakeConversation $c, string $text): StepResult
    {
        return $this->toTheName($this->continueRouting($c, $text, $this->messages->askName(), 'ask_name'));
    }

    /**
     * The routing resolved: the name's counter is now exact, because the
     * Classification — and with it whether «رقم الكتاب» follows — is known
     * (`patchFor()` decided it). Anything else the router answered is passed
     * through untouched.
     */
    private function toTheName(StepResult $routed): StepResult
    {
        if ($routed->failed || $routed->nextStep !== 'ask_name') {
            return $routed;
        }

        return new StepResult(
            message: $this->messages->askName((bool) ($routed->patch['book_number_applies'] ?? false)),
            nextStep: 'ask_name',
            patch: $routed->patch,
        );
    }

    /** @param array<string,mixed> $patch */
    private function openClassificationStep(IntakeConversation $c, array $patch): StepResult
    {
        $options = $this->hierarchy->classificationsFor($this->sender($c));

        if ($options->isEmpty()) {
            return new StepResult(failed: true, message: $this->messages->noClassificationAccess());
        }

        if ($options->count() === 1) {
            $only = $options->first();

            return $this->openEntityStep(
                $patch + ['classification_id' => $only->id, 'classification_name' => $only->name],
            );
        }

        $page = $this->hierarchy->page($options);

        return new StepResult(
            message: $this->messages->askHierarchyChoice(
                $this->messages->askClassificationTitle(), $page['lines'], $page['has_more'], $page['total'],
            ),
            nextStep: 'ask_classification',
            patch: $patch + ['hierarchy_page' => 0],
        );
    }

    private function classification(IntakeConversation $c, string $text): StepResult
    {
        $options = $this->hierarchy->classificationsFor($this->sender($c));
        $paged = $this->paginate($c, $options, $text, $this->messages->askClassificationTitle());
        if ($paged !== null) {
            return $paged;
        }

        $id = $this->hierarchy->resolveChoice($options, $text, (int) ($c->collected['hierarchy_page'] ?? 0));
        if ($id === null) {
            return new StepResult(failed: true, message: $this->messages->invalidHierarchyChoice());
        }

        return $this->openEntityStep([
            'classification_id' => $id,
            'classification_name' => $options->firstWhere('id', $id)?->name,
        ]);
    }

    /** @param array<string,mixed> $patch */
    private function openEntityStep(array $patch): StepResult
    {
        $options = $this->hierarchy->entitiesFor((int) $patch['classification_id']);
        if ($options->isEmpty()) {
            return new StepResult(failed: true, message: $this->messages->hierarchyMissing('جهات'));
        }

        $page = $this->hierarchy->page($options);

        return new StepResult(
            message: $this->messages->askHierarchyChoice(
                $this->messages->askEntityTitle(), $page['lines'], $page['has_more'], $page['total'],
            ),
            nextStep: 'ask_hierarchy_entity',
            patch: $patch + ['hierarchy_page' => 0],
        );
    }

    private function hierarchyEntity(IntakeConversation $c, string $text): StepResult
    {
        $classificationId = (int) ($c->collected['classification_id'] ?? 0);
        $options = $this->hierarchy->entitiesFor($classificationId);

        if (trim($text) === '#') {
            return $this->openClassificationStep($c, []);
        }
        $paged = $this->paginate($c, $options, $text, $this->messages->askEntityTitle());
        if ($paged !== null) {
            return $paged;
        }

        $id = $this->hierarchy->resolveChoice($options, $text, (int) ($c->collected['hierarchy_page'] ?? 0));
        if ($id === null) {
            return new StepResult(failed: true, message: $this->messages->invalidHierarchyChoice());
        }

        return $this->openPlaceStep([
            'entity_id' => $id,
            'entity' => $options->firstWhere('id', $id)?->name,
        ]);
    }

    /** @param array<string,mixed> $patch */
    private function openPlaceStep(array $patch): StepResult
    {
        $options = $this->hierarchy->placesFor((int) $patch['entity_id']);
        if ($options->isEmpty()) {
            return new StepResult(failed: true, message: $this->messages->hierarchyMissing('جهات فرعية'));
        }

        $page = $this->hierarchy->page($options);

        return new StepResult(
            message: $this->messages->askHierarchyChoice(
                $this->messages->askPlaceTitle(), $page['lines'], $page['has_more'], $page['total'],
            ),
            nextStep: 'ask_hierarchy_place',
            patch: $patch + ['hierarchy_page' => 0],
        );
    }

    private function hierarchyPlace(IntakeConversation $c, string $text): StepResult
    {
        $entityId = (int) ($c->collected['entity_id'] ?? 0);
        $options = $this->hierarchy->placesFor($entityId);

        if (trim($text) === '#') {
            return $this->openEntityStep(['classification_id' => (int) ($c->collected['classification_id'] ?? 0)]);
        }
        $paged = $this->paginate($c, $options, $text, $this->messages->askPlaceTitle());
        if ($paged !== null) {
            return $paged;
        }

        $id = $this->hierarchy->resolveChoice($options, $text, (int) ($c->collected['hierarchy_page'] ?? 0));
        if ($id === null) {
            return new StepResult(failed: true, message: $this->messages->invalidHierarchyChoice());
        }

        $applies = $this->classificationAsksBookNumber($c->collected['classification_id'] ?? null);

        return new StepResult(
            message: $this->messages->askName($applies),
            nextStep: 'ask_name',
            patch: [
                'distribution_place_id' => $id,
                'distribution_place' => $options->firstWhere('id', $id)?->name,
                'book_number_applies' => $applies,
            ],
        );
    }

    /**
     * Handles the "0 = next page" affordance. Returns null when the answer is
     * not a paging request and should be treated as a selection.
     *
     * @param  Collection<int,covariant \Illuminate\Database\Eloquent\Model>  $options
     */
    private function paginate(IntakeConversation $c, Collection $options, string $text, string $title): ?StepResult
    {
        if (trim($text) !== '0') {
            return null;
        }

        $next = ((int) ($c->collected['hierarchy_page'] ?? 0)) + 1;
        $page = $this->hierarchy->page($options, $next);
        if ($page['lines'] === []) {
            $next = 0;
            $page = $this->hierarchy->page($options, 0);
        }

        return new StepResult(
            message: $this->messages->askHierarchyChoice($title, $page['lines'], $page['has_more'], $page['total']),
            nextStep: $c->step,
            patch: ['hierarchy_page' => $next],
        );
    }

    private function sender(IntakeConversation $c): ?IntakeSender
    {
        return IntakeSender::query()->with('party')->where('telegram_id', $c->telegram_id)->first();
    }

    private function legacyCustomerParty(string $text): StepResult
    {
        try {
            $party = $this->validator->validateCustomerParty($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidCustomerParty());
        }

        return new StepResult(
            message: $this->messages->askName(),
            nextStep: 'ask_name',
            patch: ['customer_party' => $party],
        );
    }

    private function name(IntakeConversation $c, string $text): StepResult
    {
        try {
            $name = $this->validator->validateName($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidName());
        }

        if ($this->asksBookNumber($c)) {
            return new StepResult(
                message: $this->messages->askBookNumber(),
                nextStep: 'ask_book_number',
                patch: ['holder_name' => $name],
            );
        }

        return new StepResult(
            message: $this->messages->askActivationPriority(false),
            nextStep: 'ask_priority',
            patch: ['holder_name' => $name],
        );
    }

    /**
     * «رقم الكتاب», when the destination's Classification asks it.
     *
     * Optional by design: «لا يوجد كتاب» — tapped, or typed — is an answer
     * and the request goes on. Only a reference that is not one is asked again.
     */
    private function bookNumber(string $text): StepResult
    {
        try {
            $book = BookNumber::fromAnswer($text);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->invalidBookNumber());
        }

        return new StepResult(
            message: $this->messages->askActivationPriority(true),
            nextStep: 'ask_priority',
            patch: $book->columns(),
        );
    }

    /**
     * Whether this conversation asks «رقم الكتاب»: what was decided when its
     * destination was resolved (`patchFor()`), so a later change to the
     * setting neither adds the question mid-request nor drops it.
     *
     * A conversation routed before that decision was recorded — open across
     * the deploy, bounded by the conversation TTL — reads the setting now.
     */
    private function asksBookNumber(IntakeConversation $c): bool
    {
        $decided = $c->collected['book_number_applies'] ?? null;

        return $decided !== null
            ? (bool) $decided
            : $this->classificationAsksBookNumber($c->collected['classification_id'] ?? null);
    }

    /**
     * The Classification's setting, read live. A conversation with no
     * Classification — the path with the activation workflow off — has nobody
     * whose setting applies, so it is not asked.
     */
    private function classificationAsksBookNumber(mixed $classificationId): bool
    {
        if ($classificationId === null) {
            return false;
        }

        return (bool) Classification::query()
            ->whereKey((int) $classificationId)
            ->value('new_activation_book_number_enabled');
    }

    /**
     * A conversation already at the removed device-type question.
     *
     * Only one that was open when the question was removed can be here, and
     * conversations expire after `conversation_ttl_minutes`. Whatever was
     * answered — a tap on the old Mini / Standard buttons or any text — is
     * dropped: the type is decided from the serial when the request is
     * assembled, so the conversation moves on to the priority and nobody is
     * left at a question that no longer exists. The serial it already holds is
     * checked again first; one that no longer passes ends the draft.
     */
    private function typeAskedBeforeTheQuestionWasRemoved(IntakeConversation $c): StepResult
    {
        try {
            $this->validator->validateIdentifier((string) ($c->collected['identifier_value'] ?? ''));
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
        }

        // Its name came before the type, and both before «رقم الكتاب»
        // existed: that question was never on this conversation's path.
        return new StepResult(message: $this->messages->askActivationPriority(false), nextStep: 'ask_priority');
    }

    private function priority(IntakeConversation $c, string $text): StepResult
    {
        $priority = $this->normalizePriority($text);
        if ($priority === null) {
            return new StepResult(failed: true, message: $this->messages->invalidPriority());
        }

        if (! $this->workflowGate->enabled()) {
            $data = $c->collected;

            try {
                // The serial's type, re-read rather than taken from the stored
                // conversation, which may predate the question's removal.
                $id = $this->validator->validateIdentifier((string) ($data['identifier_value'] ?? ''));
            } catch (InvalidArgumentException) {
                return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
            }

            return new StepResult(finished: true, attributes: [
                'command' => self::KEY,
                'identifier_type' => $data['identifier_type'],
                'identifier_value' => $data['identifier_value'],
                'holder_name' => $data['holder_name'],
                'customer_party' => $data['customer_party'] ?? null,
                'device_type' => $id['device_type'] ?? ($data['device_type'] ?? null),
                'priority' => $priority,
                'payload' => [],
                ...$this->commercialSelectionAttributes($data),
            ]);
        }

        $collected = $c->collected + ['priority' => $priority];

        // Entity-bound mode re-resolves rather than trusting what the
        // conversation carries. The place was authorised several steps ago, and
        // a conversation is a stored row: it can be replayed, and the place can
        // have been deactivated or moved in between. So the same check runs
        // again here, against live rows, before anything is created.
        if ($this->entityBound->enabled()) {
            return $this->finishEntityBound($c, $collected);
        }

        // Last line of defence: the wizard only ever offered a consistent
        // triple, but a replayed or hand-built conversation must not slip
        // through with a mismatched one.
        if (! $this->hierarchy->isConsistent(
            isset($collected['classification_id']) ? (int) $collected['classification_id'] : null,
            isset($collected['entity_id']) ? (int) $collected['entity_id'] : null,
            isset($collected['distribution_place_id']) ? (int) $collected['distribution_place_id'] : null,
        )) {
            return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
        }

        // And the triple must still be one this sender is entitled to. Checked
        // against the same authority the wizard offered from, so a party that
        // was unlinked or re-linked mid-conversation cannot file under its old
        // classification.
        $allowed = $this->hierarchy->classificationsFor($this->sender($c));
        if ($allowed->isEmpty()) {
            return new StepResult(failed: true, message: $this->messages->noClassificationAccess());
        }
        if ($allowed->firstWhere('id', (int) $collected['classification_id']) === null) {
            return new StepResult(failed: true, message: $this->messages->hierarchyOutsideScope());
        }

        try {
            $data = NewActivationData::fromArray($collected, $this->validator);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
        }

        return new StepResult(finished: true, attributes: $data->toWizardAttributes() + $this->commercialSelectionAttributes($collected) + [
            'classification_id' => (int) $collected['classification_id'],
            'entity_id' => (int) $collected['entity_id'],
            'distribution_place_id' => (int) $collected['distribution_place_id'],
        ]);
    }

    /**
     * The entity-bound finish: hand back the attribute shape the legacy path
     * produces, destination included.
     *
     * It does *not* re-authorise, and that is a deliberate removal rather than
     * an omission.
     *
     * It used to, and `SenderRequestSubmissionService::submit()` authorises
     * again immediately before the write. Two checks where the first covers the
     * second is worse than one: a sabotage that deleted the real check — the
     * one guarding the insert, and the one the web surface also depends on —
     * left the whole suite green, because everything it would have refused had
     * already been refused here. It reads as defence in depth and behaves as
     * dead code, and the day somebody simplifies this method the missing check
     * surfaces as a request filed against a revoked branch rather than as a
     * failing test.
     *
     * Nothing is trusted for longer as a result. `submit()` re-reads live rows
     * at the moment of the write, which is strictly later than here, and the
     * ids it re-reads are the ones this conversation collected.
     *
     * @param  array<string,mixed>  $collected
     */
    private function finishEntityBound(IntakeConversation $c, array $collected): StepResult
    {
        try {
            $data = NewActivationData::fromArray($collected, $this->validator);
        } catch (InvalidArgumentException) {
            return new StepResult(failed: true, message: $this->messages->incompleteActivationData());
        }

        /*
         * The two things the review prints that `NewActivationData` does not
         * carry.
         *
         * `toWizardAttributes()` already has the three ids, and array union
         * keeps the left operand — so repeating those here would be lines that
         * look like they decide something and do not. The place code is not in
         * that shape, and neither is the branch caption.
         *
         * `entity_name_display` is present only when the destination's
         * Classification opted its branches into being named; absent, the
         * review renders exactly as it always has. It is a caption for one
         * message and never an identifier: the ids beside it are what the
         * submission is written from.
         */
        // '' for a branch with no Place: the review still knows it was routed
        // by code, and prints no Place line.
        $review = ['place_public_code' => (string) ($collected['place_public_code'] ?? '')];
        if (($collected['entity_name_display'] ?? null) !== null) {
            $review['entity_name_display'] = (string) $collected['entity_name_display'];
        }

        return new StepResult(finished: true, attributes: $data->toWizardAttributes() + $this->commercialSelectionAttributes($collected) + $review);
    }

    /** @param array<string,mixed> $source @return array{commercial_plan_id?:int,commercial_price_id?:int,commercial_configuration_id?:int,commercial_pricing_token?:string} */
    private function commercialSelectionAttributes(array $source): array
    {
        $preview = is_string($source['commercial_plan_preview'] ?? null) ? ['commercial_plan_preview' => $source['commercial_plan_preview']] : [];
        if (isset($source['commercial_plan_id'], $source['commercial_configuration_id'], $source['commercial_pricing_token'])) {
            return [
                'commercial_plan_id' => (int) $source['commercial_plan_id'],
                'commercial_configuration_id' => (int) $source['commercial_configuration_id'],
                'commercial_pricing_token' => (string) $source['commercial_pricing_token'],
            ] + $preview;
        }
        if (! isset($source['commercial_plan_id'], $source['commercial_price_id'])) {
            return [];
        }

        return [
            'commercial_plan_id' => (int) $source['commercial_plan_id'],
            'commercial_price_id' => (int) $source['commercial_price_id'],
        ] + $preview;
    }

    private function normalizePriority(string $text): ?string
    {
        return match (mb_strtolower(trim($text))) {
            'critical' => 'critical',
            'urgent' => 'urgent',
            'high' => 'high',
            'normal' => 'normal',
            'low' => 'low',
            default => null,
        };
    }
}
