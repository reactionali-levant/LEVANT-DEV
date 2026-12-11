<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\Plans\CommercialCatalogQuery;
use App\Modules\Accounts\Services\Plans\DataBlockCurrentConfiguration;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PlanChangeCommand;
use App\Modules\StarlinkIntake\Services\Commands\TechnicalAccountAdditionCommand;
use App\Modules\StarlinkIntake\Services\EntityBound\EntityBoundIntakeGate;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorIdentity;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\SenderRequestSubmissionService;
use App\Modules\StarlinkIntake\Services\EntityBound\TrustedOwnRequestPolicy;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Platform\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The sender's own two pages: «جهتي» and «تقديم طلب».
 *
 * Everything here is derived from the authenticated user. There is no user id,
 * entity id or classification id in any request this controller accepts, and no
 * amount of query string can widen what comes back — the identity is resolved
 * server-side on every call and the entity comes from it.
 *
 * The identifiers a caller may send are which of *their own* branches a request
 * is for and, optionally, which place inside it — and even those are
 * re-resolved and re-authorised rather than trusted.
 */
final class SenderWorkspaceController extends Controller
{
    public function __construct(
        private readonly RequestInitiatorResolver $identities,
        private readonly CommandRegistry $registry,
        private readonly SenderRequestSubmissionService $requests,
        private readonly EntityBoundIntakeGate $gate,
        private readonly RequestDestinationService $destinations,
        private readonly AuditLogger $audit,
        private readonly IntakeApprovalService $approvals,
        private readonly TrustedOwnRequestPolicy $ownRequests,
        private readonly CommercialCatalogQuery $commercialPlans,
        private readonly PlanChangeIntentResolver $planChangeIntents,
    ) {}

    /**
     * «جهاتي ومواقعي» — every branch this person may file for, and the places
     * inside each.
     *
     * Plural now, and the name changed with it. A sender may cover more than
     * one branch, and a page called «جهتي» that lists two is worse than one
     * that lists the wrong thing — it tells somebody there is one when the
     * choice they are about to make in Telegram has two answers.
     *
     * **Names are shown here and only here.** This is the web application: our
     * own servers, behind a session and two-factor, scoped on every call. The
     * Telegram flow receives codes and nothing else. Somebody has to be able to
     * find out which code means which place, and a screen they have to
     * authenticate into is the right place for that; a chat message is not.
     *
     * Deliberately still not an account surface: no inventory, no account
     * numbers, no scope-grant records, no branch that is not theirs, and no
     * global place search.
     */
    public function myEntities(Request $request): JsonResponse
    {
        $identity = $this->resolve($request);
        if (! $identity instanceof RequestInitiatorIdentity) {
            return $identity;
        }

        /*
         * Read through the same service the bot uses.
         *
         * Not through the identity's single entity, and not through a query
         * written here. If this page and the Telegram flow ever disagree about
         * what somebody may file for, the page is what they will believe — and
         * they will copy a code that the bot then refuses, with no way to tell
         * which of the two is wrong.
         */
        $entities = $this->destinations->authorizedEntitiesFor($identity->user);
        $classifications = $this->destinations->classificationChoicesFor($identity->user);

        return response()->json([
            'entities' => $entities->map(fn (Entity $entity): array => [
                'id' => (int) $entity->getKey(),
                'name' => (string) $entity->name,
                // The code the operator types into Telegram. Null only while a
                // backfill is outstanding, which the readiness verifier fails
                // on; the page renders a pending state rather than an empty
                // cell so the cause is visible.
                'public_code' => $entity->public_code,
                'is_active' => (bool) $entity->is_active,
                'classification' => [
                    'id' => (int) $entity->classification_id,
                    'name' => (string) ($entity->classification?->name ?? ''),
                    // Whether a New Activation here asks «رقم الكتاب» — for
                    // drawing the form's control. The submission decides
                    // again against the same setting.
                    'asks_book_number' => (bool) ($entity->classification?->new_activation_book_number_enabled ?? false),
                ],
                'places' => $this->destinations
                    ->authorizedPlacesFor($identity->user, $entity)
                    ->map(fn (DistributionPlace $place): array => [
                        'id' => (int) $place->getKey(),
                        'name' => (string) $place->name,
                        'public_code' => $place->public_code,
                        'is_active' => (bool) $place->is_active,
                    ])->values()->all(),
            ])->values()->all(),
            /*
             * The Classifications an Operator files inside (owner,
             * 2026-10-21), in the order the bot offers them: two or more is
             * the question the form asks before a branch, and one is selected
             * for them without asking — as the bot does. Empty for a Sender and
             * a Supervisor, and the form asks nothing then: the branch decides,
             * as it always has. The same server rule as the bot's question, so
             * the two surfaces cannot disagree about who is asked. Names are
             * fine here, on our own authenticated page.
             */
            'classifications' => $classifications->map(fn (Classification $classification): array => [
                'id' => (int) $classification->getKey(),
                'name' => (string) $classification->name,
            ])->values()->all(),
            'capabilities' => [
                'can_submit_request' => $this->gate->enabled(),
            ],
            'request_types' => $this->registry->requestTypes(),
            'activation_notice' => NewActivationNotice::presentation(),
        ]);
    }

    /** Published USD plan choices. No provider or internal cost data is returned. */
    public function commercialPlans(Request $request, string $direction): JsonResponse
    {
        $identity = $this->resolve($request);
        if (! $identity instanceof RequestInitiatorIdentity) {
            return $identity;
        }
        if (! in_array($direction, ['new_activation', 'plan_change'], true)) {
            return response()->json(['code' => 'invalid_request_type'], 404);
        }
        if (! (bool) config('accounts.dynamic_plans_enabled')) {
            return response()->json(['enabled' => false, 'offers' => [], 'configurations' => []]);
        }

        if ($direction === 'plan_change') {
            $identifier = trim((string) $request->query('identifier_value', ''));
            if ($identifier === '') {
                return response()->json(['enabled' => true, 'offers' => [], 'configurations' => []]);
            }
            $resolved = $this->destinations->resolveExistingAccount($identity->user, $identifier);
            // The manual commercial workflow resolves the current plan from
            // LEVANT's own record, not a provider reading — an unknown or stale
            // read neither blocks a valid stored plan nor misreports it.
            $current = $resolved->target?->account === null ? null : $this->planChangeIntents->commercialStatePlan($resolved->target->account);
            if ($current === null) {
                return response()->json(['enabled' => true, 'offers' => [], 'configurations' => []]);
            }
            $account = $resolved->target->account;
            $accountNumber = (string) $account->account_number;
            // Leaving a data-block plan for another plan is not a built
            // transition (owner): a data-block line is offered no fixed-plan
            // switch, only its OWN plan's other configurations. A fixed line is
            // offered fixed switches (and data-block configurations below —
            // entering Priority).
            $offers = $current->hasDataBlocks() ? [] : array_values(array_filter(
                $this->commercialPlans->customerOffersAnyRegion($direction, 'USD', $accountNumber),
                static fn (array $offer): bool => $offer['plan']['id'] !== $current->id,
            ));
            // The manual flow's current configuration is LEVANT's own stored
            // quote, not a provider pool reading (an unread/stale pool neither
            // hides nor blocks it). A monthly-block change is next cycle only.
            $currentConfiguration = $current->hasDataBlocks()
                ? $this->planChangeIntents->currentConfigurationFromState($account, $current)?->commercial_plan_configuration_id
                : null;
            $configurations = [];
            foreach ($this->commercialPlans->configurationOffersAnyRegion($direction, 'USD', $accountNumber) as $offer) {
                // A data-block line never leaves its own plan here (Local <->
                // Global is unsupported), so only its own plan's configurations
                // are a change; a fixed line may enter any data-block plan.
                if ($current->hasDataBlocks() && $offer['plan']['id'] !== $current->id) {
                    continue;
                }
                $timings = DataBlockCurrentConfiguration::offerTimings($offer, $current, $currentConfiguration);
                if ($timings !== []) {
                    $configurations[] = ['timing_options' => $timings] + $offer;
                }
            }

            return response()->json(['enabled' => true, 'offers' => $offers, 'configurations' => $configurations]);
        }

        return response()->json([
            'enabled' => true,
            'offers' => $this->commercialPlans->customerOffersAnyRegion($direction, 'USD'),
            'configurations' => $this->commercialPlans->configurationOffersAnyRegion($direction, 'USD'),
        ]);
    }

    /**
     * The single-entity shape, kept for the page that has not been rebuilt yet.
     *
     * @deprecated Use `myEntities()`. This reports the first authorised branch
     *             and is wrong for anybody covering more than one — which is
     *             exactly the state the rest of this change exists to support.
     *             Removed once the workspace page ships.
     */
    public function myEntity(Request $request): JsonResponse
    {
        $identity = $this->resolve($request);
        if (! $identity instanceof RequestInitiatorIdentity) {
            return $identity;
        }

        /*
         * Null for anybody covering more than one branch, which is every
         * classification supervisor.
         *
         * This endpoint's whole shape is "your one entity", so there is no
         * honest answer to give them — and picking the first would be the exact
         * bug the deprecation note above describes. `myEntities()` is the
         * endpoint that can answer, and the client is told to use it rather
         * than handed a branch nobody chose.
         */
        if ($identity->entity === null) {
            return response()->json(['code' => 'multiple_entities_use_my_entities'], 409);
        }

        $places = $this->destinations->authorizedPlacesFor($identity->user, $identity->entity);

        return response()->json([
            'entity' => [
                'name' => $identity->entity->name,
                'is_active' => (bool) $identity->entity->is_active,
            ],
            'classification' => [
                'name' => $identity->classification->name,
            ],
            'places' => $places->map(fn (DistributionPlace $place): array => [
                'id' => (int) $place->getKey(),
                'name' => (string) $place->name,
                'public_code' => $place->public_code,
                'is_active' => (bool) $place->is_active,
            ])->values()->all(),
            'capabilities' => [
                'can_submit_request' => $this->gate->enabled(),
            ],
            'request_types' => $this->registry->requestTypes(),
            'activation_notice' => NewActivationNotice::presentation(),
        ]);
    }

    /**
     * «تقديم طلب» — creates one request through the same service Telegram uses.
     *
     * The payload carries answers and one place reference. It does not carry a
     * classification, an entity or a sender: those have no parameters, so a
     * forged one has nothing to forge.
     */
    public function store(Request $request): JsonResponse
    {
        if (! $this->gate->enabled()) {
            return response()->json(['code' => 'entity_bound_disabled'], 503);
        }

        $identity = $this->resolve($request);
        if (! $identity instanceof RequestInitiatorIdentity) {
            return $identity;
        }

        $data = $request->validate([
            'type' => ['required', Rule::in($this->registry->keys())],
            'activation_notice_version' => ['required_if:type,new_activation', 'prohibited_unless:type,new_activation', Rule::in([NewActivationNotice::VERSION])],
            // Optional. Either form is accepted and neither is trusted; both
            // are re-resolved and re-authorised against this sender's grants.
            'distribution_place_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation'],
            'public_code' => ['nullable', 'string', 'max:32', 'prohibited_unless:type,new_activation'],
            /*
             * Which branch, for a sender who covers several.
             *
             * Needed because a Place may serve more than one Entity: a place id
             * alone no longer says where the request is going, and the fallback
             * — the sender's compatibility Entity — is whichever of theirs
             * sorts first. Filing a shared depot's request against the wrong
             * branch is the failure this parameter exists to prevent.
             *
             * Not trusted. It is re-authorised against live grants inside the
             * submission service, exactly like the place, so a forged id is
             * refused rather than honoured.
             */
            'entity_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation'],
            /*
             * The Classification an Operator files inside — chosen, or their
             * only one, selected by the form. A narrowing, never authority:
             * the branch must be in it or the request is refused with the
             * answer every unusable destination gets, and the branch is then
             * authorised exactly as without it. A forged one can only refuse.
             */
            'classification_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation'],
            'identifier_value' => ['required', 'string', 'max:255'],
            'identifier_type' => ['nullable', 'string', 'max:8'],
            'holder_name' => ['nullable', 'string', 'max:255'],
            'device_type' => ['nullable', 'string', 'max:16'],
            /*
             * «رقم الكتاب», New Activation only. The shape is checked here;
             * whether this request may or must carry one is the submission
             * service's decision, against the destination's Classification —
             * a state and a value that disagree are refused there by name.
             */
            'book_number_status' => ['nullable', 'string', Rule::in(BookNumber::STATUSES), 'prohibited_unless:type,new_activation'],
            'book_number' => ['nullable', 'string', 'max:255', 'prohibited_unless:type,new_activation'],
            'package' => ['nullable', 'string', 'max:32', 'prohibited_if:type,technical_account_addition'],
            'commercial_plan_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation,plan_change'],
            'commercial_price_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation,plan_change'],
            /*
             * A data-block configuration is chosen by its id plus the token of
             * the price it was shown at — never by a price. The server prices
             * it again at the filing and refuses a token that is no longer the
             * price; a client naming a price or a quote is refused by name
             * rather than ignored, so nobody believes their figure counted.
             */
            'commercial_configuration_id' => ['nullable', 'integer', 'min:1', 'prohibited_unless:type,new_activation,plan_change', 'prohibits:commercial_price_id', 'required_with:commercial_pricing_token'],
            'commercial_pricing_token' => ['nullable', 'string', 'regex:/^[0-9a-f]{64}$/', 'required_with:commercial_configuration_id'],
            'commercial_sell_price_minor' => ['prohibited'],
            'sell_price_minor' => ['prohibited'],
            'commercial_selection' => ['prohibited'],
            'commercial_price_quote_id' => ['prohibited'],
            'plan_change_timing' => ['nullable', 'string', Rule::in(['immediate', 'next_cycle']), 'prohibited_unless:type,plan_change'],
            'priority' => ['nullable', Rule::in(['critical', 'urgent', 'high', 'normal', 'low'])],
            'note' => ['nullable', 'string', 'max:2000'],
            'problem' => ['nullable', 'string', 'max:2000', 'prohibited_if:type,technical_account_addition'],
            /*
             * Why a stop was asked for.
             *
             * Its own parameter rather than reusing `problem`, because they are
             * different facts with different words on every screen — and a
             * shared key would put a stop reason under «وصف المشكلة» in the
             * operator's view the moment somebody rendered it generically.
             *
             * Required-ness is not expressed here: it depends on the type, and
             * the check below is where the type is known.
             */
            'stop_reason' => ['nullable', 'string', 'max:1000', 'prohibited_if:type,technical_account_addition'],
            // «إضافة حساب تقني», and only it: its two answers, required there.
            // The submission service re-applies `TechnicalAccountDetails`.
            'technical_email' => ['required_if:type,technical_account_addition', 'prohibited_unless:type,technical_account_addition', 'nullable', 'string', 'email', 'max:'.TechnicalAccountDetails::EMAIL_MAX],
            'technical_number' => ['required_if:type,technical_account_addition', 'prohibited_unless:type,technical_account_addition', 'nullable', 'string', 'max:'.TechnicalAccountDetails::NUMBER_MAX],
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $type = (string) $data['type'];
        $existingAccountRequest = $this->registry->isAccountScoped($type);

        /*
         * No Place is demanded, on any type (owner, 2026-10-20).
         *
         * It used to be required for a New Activation, which refused a branch
         * with no «الجهة الفرعية» outright. The Entity is the lowest mandatory
         * level of a destination; a Place named here is re-resolved and checked
         * against it by the submission service, and none named files against
         * the Entity alone. The existing-account types never choose one: the
         * account row holds the destination, and a client that sends one is a
         * client that can send the wrong one — so those keys stay prohibited.
         */

        /*
         * The per-type rules the shared validator cannot express.
         *
         * A stop needs a reason and a reactivation must not carry one. Both are
         * enforced here rather than left to the client: the web form and the
         * bot are two callers of one service, and a rule only one of them
         * applies is a rule the other can be used to skip.
         */
        $reason = trim((string) ($data['stop_reason'] ?? ''));

        if (in_array($type, ['device_stop', 'device_temporary_stop'], true) && $reason === '') {
            return response()->json(['code' => 'stop_reason_required'], 422);
        }

        if ($type === 'stopped_device_reactivation' && $reason !== '') {
            // Refused rather than dropped. A caller sending a reason for a type
            // that has none has misunderstood something, and silently
            // discarding it would hide that until somebody wondered where their
            // text went.
            return response()->json(['code' => 'stop_reason_not_accepted'], 422);
        }

        if ($type === 'new_activation' && trim((string) ($data['device_type'] ?? '')) !== '') {
            // The device type is the serial's (owner, 2026-10-14) and the
            // server derives it. A client naming one is refused, never
            // ignored: a form still asking would let a sender believe their
            // choice counted.
            return response()->json(['code' => 'server_selects_device_type'], 422);
        }

        if ($type === PlanChangeCommand::KEY
            && (trim((string) ($data['package'] ?? '')) !== '' || $reason !== '' || trim((string) ($data['problem'] ?? '')) !== '')) {
            // The server derives which change this is from the account
            // (`PlanChangeIntentResolver`). A client describing it — a target
            // package above all — is refused, never ignored, exactly like a
            // client naming a billing mailbox.
            return response()->json(['code' => 'server_selects_package'], 422);
        }

        $result = $this->requests->submit(
            $identity,
            (string) $data['type'],
            [
                '_activation_notice_version' => $type === 'new_activation' ? NewActivationNotice::VERSION : null,
                'identifier_type' => $data['identifier_type'] ?? 'device',
                'identifier_value' => $data['identifier_value'],
                'holder_name' => $data['holder_name'] ?? null,
                'device_type' => $data['device_type'] ?? null,
                'book_number_status' => $data['book_number_status'] ?? null,
                'book_number' => $data['book_number'] ?? null,
                'package' => $data['package'] ?? null,
                'commercial_plan_id' => $data['commercial_plan_id'] ?? null,
                'commercial_price_id' => $data['commercial_price_id'] ?? null,
                'commercial_configuration_id' => $data['commercial_configuration_id'] ?? null,
                'commercial_pricing_token' => $data['commercial_pricing_token'] ?? null,
                'plan_change_timing' => $data['plan_change_timing'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'note' => $data['note'] ?? null,
                // One payload key per type, never both. `problem` belongs to a
                // fault; `stop_reason` belongs to a stop; a reactivation has
                // neither and stores an empty payload rather than an invented
                // default.
                'payload' => match (true) {
                    $type === TechnicalAccountAdditionCommand::KEY => [
                        TechnicalAccountDetails::EMAIL_KEY => $data['technical_email'] ?? null,
                        TechnicalAccountDetails::NUMBER_KEY => $data['technical_number'] ?? null,
                    ],
                    $reason !== '' => ['stop_reason' => $reason],
                    ($data['problem'] ?? null) !== null => ['problem' => $data['problem']],
                    default => [],
                },
            ],
            /*
             * Nothing about a destination is forwarded for an existing-account
             * request.
             *
             * Not validated, not compared — not sent. The submission service
             * ignores these three parameters for these types anyway, and
             * passing them would leave a reader of this call wondering which
             * one wins. A forged entity or place cannot override the account
             * because the account is the only thing consulted.
             */
            $existingAccountRequest ? null : ($data['public_code'] ?? null),
            $existingAccountRequest || ! isset($data['distribution_place_id'])
                ? null
                : (int) $data['distribution_place_id'],
            SenderRequestSubmissionService::SOURCE_WEB,
            entityId: $existingAccountRequest || ! isset($data['entity_id'])
                ? null
                : (int) $data['entity_id'],
            classificationId: $existingAccountRequest || ! isset($data['classification_id'])
                ? null
                : (int) $data['classification_id'],
        );

        if ($result['submission'] === null) {
            // A refused place answers 422 with one code, the same one for every
            // cause — the caller cannot tell "no such place" from "not yours".
            $status = $result['error'] === SenderRequestSubmissionService::ERR_NOT_READY ? 503 : 422;

            $payload = ['code' => $result['error']];
            // Case B carries the device's own status, which the SPA words the
            // refusal from — and never the account's internal notes. This
            // response is the requester's; it sent `refusal.notes` until the
            // projection below replaced the hand-built pair.
            $refusal = $result['refusal'] ?? null;
            if ($refusal !== null && $result['error'] === SenderRequestSubmissionService::ERR_SERIAL_NOT_ELIGIBLE) {
                $payload['refusal'] = $refusal->forRequester();
            }
            // The state the device already holds, which the page names — the
            // same status word the account page shows its holder.
            if ($result['error'] === SenderRequestSubmissionService::ERR_ALREADY_IN_STATE) {
                $payload['refusal'] = ['service_status' => (string) ($result['service_status'] ?? '')];
            }

            return response()->json($payload, $status);
        }

        $submission = $result['submission'];

        return response()->json([
            'request' => $this->requestShape($submission) + [
                'created_at' => $submission->created_at?->toIso8601String(),
                // A Supervisor's or Operator's own New Activation waits for THEIR
                // package decision, as it does in the bot: the page asks for it
                // next and sends it to commitActivationPackage().
                'awaits_package_decision' => $this->ownRequests->settles($identity, $submission)
                    && $this->registry->approvalSelectsPackage((string) $submission->command)
                    && $submission->approval_status === IntakeSubmission::APPROVAL_PENDING,
            ],
        ], 201);
    }

    /**
     * A trusted initiator commits their own New Activation by choosing its
     * package — the web half of the bot's package keyboard.
     *
     * Nothing is decided here. `IntakeApprovalService::approveTrustedWithPackage()`
     * is the same call the bot's `apkg:select` button makes: it re-derives the
     * actor's trusted identity from the locked user row, requires that they
     * filed this request, re-authorises the destination, runs the serial
     * decision table and the stock binding, and records the commit against the
     * actor — never as a self-approval. The package is the person's explicit
     * choice from the two the domain knows; the free-text `package` the form
     * may carry is request information and is never read as this decision.
     *
     * `revision` is the request's `command_revision`, bound like every other
     * approval. Somebody else's request, a missing one and one this actor may
     * no longer commit all answer `request_not_found`, so an id cannot be
     * probed. A refusal the requester can recover from (no stock yet, the
     * serial's own status) answers 200 with the result, and the request stays
     * pending for another try — the same as pressing the bot's button again.
     */
    public function commitActivationPackage(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'package' => ['required', Rule::enum(ActivationPackage::class)],
            'revision' => ['required', 'integer', 'min:0'],
        ]);

        $actor = User::query()->find($request->user()?->id);
        if ($actor === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        $result = $this->approvals->approveTrustedWithPackage($actor, $id, (string) $data['package'], (int) $data['revision']);
        $submission = $result->submission?->fresh();

        return match ($result->status) {
            'approved', 'no_stock', 'serial_not_eligible', 'serial_foreign', 'serial_duplicate',
            'serial_in_flight', 'prerequisite_failed', 'incomplete_data' => response()->json([
                'result' => $result->status,
                'request' => $submission === null ? null : $this->requestShape($submission),
                // The filer's own request: the requester's projection, so the
                // status and never the account's internal notes.
                'refusal' => $result->resolution?->forRequester(),
            ]),
            'already_handled' => response()->json(['code' => 'already_handled'], 409),
            'stale' => response()->json(['code' => 'stale_action'], 409),
            'denied', 'not_found' => response()->json(['code' => 'request_not_found'], 404),
            // A package that contradicts the request's commercial selection.
            'package_not_accepted' => response()->json(['code' => 'package_not_accepted'], 422),
            default => response()->json(['code' => 'operational_error'], 422),
        };
    }

    /** @return array<string,mixed> */
    private function requestShape(IntakeSubmission $submission): array
    {
        return [
            'id' => (int) $submission->getKey(),
            'reference' => $submission->reference,
            'type' => $submission->command,
            'status' => $submission->status,
            'approval_status' => $submission->approval_status,
            'command_revision' => (int) $submission->command_revision,
        ];
    }

    /**
     * The sender behind this request, or the response to send instead.
     *
     * A broken identity is a setup problem, not a rejection of what they asked
     * for, and it is worded as one — but the specific reason stays in the audit
     * trail rather than in the response.
     */
    private function resolve(Request $request): RequestInitiatorIdentity|JsonResponse
    {
        $actor = User::query()->find($request->user()?->id);
        if ($actor === null) {
            return response()->json(['code' => 'forbidden'], 403);
        }

        $resolved = $this->identities->fromUser($actor);
        if ($resolved['identity'] === null) {
            $this->audit->denied('starlink-intake', 'intake.sender_workspace.denied', $actor, [
                'reason' => $resolved['reason'],
            ]);

            return response()->json([
                'code' => 'sender_setup_incomplete',
            ], 403);
        }

        return $resolved['identity'];
    }
}
