<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Models\User;
use App\Modules\Accounts\Models\Classification;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DistributionPlacePublicCodeService;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\BookNumber;
use App\Modules\StarlinkIntake\Data\TechnicalAccountDetails;
use App\Modules\StarlinkIntake\Enums\ActivationOperationalAlertType;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\ActivationOperationalNotifier;
use App\Modules\StarlinkIntake\Services\ActivationSerialResolver;
use App\Modules\StarlinkIntake\Services\Commands\CommandRegistry;
use App\Modules\StarlinkIntake\Services\Commands\PlanChangeCommand;
use App\Modules\StarlinkIntake\Services\Commands\TechnicalAccountAdditionCommand;
use App\Modules\StarlinkIntake\Services\IntakeApprovalService;
use App\Modules\StarlinkIntake\Services\IntakeRoutingService;
use App\Modules\StarlinkIntake\Services\IntakeSubmissionForwardingService;
use App\Modules\StarlinkIntake\Services\Lifecycle\ServiceStateNoOp;
use App\Modules\StarlinkIntake\Services\NewActivationNotice;
use App\Modules\StarlinkIntake\Services\OperatorBotService;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntent;
use App\Modules\StarlinkIntake\Services\PlanChange\PlanChangeIntentResolver;
use App\Modules\StarlinkIntake\Services\ReferenceGenerator;
use App\Modules\StarlinkIntake\Services\SerialResolution;
use App\Modules\StarlinkIntake\Services\StopDueReminder\StopDueReminderLifecycle;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The one place a sender's request becomes a row.
 *
 * Telegram and the web are two ways of collecting the same five or six answers.
 * If each built its own submission they would drift — one would forget the
 * approval routing, or set a different owner, or attribute the request
 * differently — and the divergence would only show up as a request nobody
 * processed. So both call this, and neither writes an `IntakeSubmission`.
 *
 * What the callers do supply is only *answers*. Authority is never passed in:
 * the identity arrives as a fully resolved SenderIdentity, and the branch is
 * taken from it rather than from anything the caller sent. A payload naming a
 * classification, an entity or another sender is ignored, because there is no
 * parameter for it.
 *
 * ## The place
 *
 * Optional (owner, 2026-10-20): the Entity is the lowest mandatory level of a
 * destination, and a request may name no «الجهة الفرعية» at all. A caller that
 * does name one may do it by public code or by id. Both are re-resolved here
 * against live rows and then authorised as a pair with the request's Entity,
 * so the two forms are exactly equally trustworthy: neither is trusted at all.
 *
 * ## Failure is uniform
 *
 * Every way of naming a place the sender may not use — malformed, unknown,
 * another entity's, another classification's, inactive, or inactive further up
 * the tree — returns the same `place_unavailable`. A caller cannot learn from
 * the answer whether the code exists. The specific reason is recorded for the
 * audit trail and never returned.
 */
final readonly class SenderRequestSubmissionService
{
    public const ERR_PLACE_UNAVAILABLE = 'place_unavailable';

    /**
     * The account named by an existing-account request could not be used.
     *
     * Distinct from `ERR_PLACE_UNAVAILABLE` because the two are about different
     * questions, and collapsing them is what put "check the six-character code
     * on the «جهتي» page" in front of a supervisor who had typed an account
     * number into `/fault` — a flow that never asks for a code and has no step
     * that could. The caller renders copy from the destination mode; it needs a
     * code that says which mode failed.
     *
     * Inside this one code every cause stays deliberately indistinguishable:
     * unknown number, another branch's account, and an account with no Entity
     * on its row all return it. Telling them apart would let the number space
     * be walked from one valid account. An account's Place is never among the
     * causes: a missing or retired one is left off the request instead.
     */
    public const ERR_ACCOUNT_UNAVAILABLE = 'account_unavailable';

    public const ERR_INVALID_TYPE = 'invalid_request_type';

    public const ERR_COMMERCIAL_PLAN_UNAVAILABLE = 'commercial_plan_unavailable';

    public const ERR_DUPLICATE_OPEN = 'duplicate_open_request';

    public const ERR_NOT_READY = 'entity_bound_not_ready';

    // The serial decision table, asked at filing time. Same resolver the
    // approval uses, so the two surfaces cannot disagree about a serial.
    public const ERR_SERIAL_INVALID = 'invalid_serial_number';

    public const ERR_SERIAL_NOT_ELIGIBLE = 'serial_not_eligible';

    public const ERR_SERIAL_FOREIGN = 'serial_foreign';

    public const ERR_SERIAL_DUPLICATE = 'serial_duplicate';

    public const ERR_SERIAL_IN_FLIGHT = 'serial_in_flight';

    /**
     * «تغيير الباقة» on an account whose current package is not one LEVANT
     * can name (`PlanChangeIntentResolver`). Nothing is filed.
     */
    public const ERR_PLAN_CHANGE_UNSUPPORTED = 'plan_change_package_unknown';

    /**
     * The package change the requester reviewed is not the one the account
     * means NOW — a sync moved the plan while they were on the review screen.
     * Refused, never silently flipped to the opposite change.
     */
    public const ERR_PLAN_CHANGE_CHANGED = 'plan_change_intent_changed';

    /**
     * The device already holds the state the request asks for — a temporary
     * stop for a device «إيقاف مؤقت», a reactivation for one «فعال»
     * (`ServiceStateNoOp`). Nothing is filed. Decided at the write, from the
     * account as it is then, whatever the wizard or the form saw earlier; the
     * result carries `service_status` so the caller can name the state.
     */
    public const ERR_ALREADY_IN_STATE = 'device_already_in_requested_state';

    /**
     * «إضافة حساب تقني» without a valid «الإيميل» and «الرقم»
     * (`TechnicalAccountDetails`). The bot's wizard and the web form both
     * check first; this is the rule they cannot skip. Nothing is filed.
     */
    public const ERR_TECHNICAL_DETAILS_INVALID = 'technical_account_details_invalid';

    /** «رقم الكتاب» that is not a reference, or a state and a value that disagree. */
    public const ERR_BOOK_NUMBER_INVALID = BookNumber::ERR_INVALID;

    /** The web form left «رقم الكتاب» unanswered where the Classification asks it. */
    public const ERR_BOOK_NUMBER_REQUIRED = 'book_number_required';

    /** The web form answered «رقم الكتاب» where the Classification does not ask it. */
    public const ERR_BOOK_NUMBER_NOT_ACCEPTED = 'book_number_not_accepted';

    /** The sender's own account is not fully provisioned — distinct from a refused code. */
    public const SETUP_INCOMPLETE = 'sender_setup_incomplete';

    public const SOURCE_TELEGRAM = 'telegram';

    public const SOURCE_WEB = 'web';

    /**
     * Every request type the platform has.
     *
     * The two stops are separate entries and stay separate everywhere — same
     * fields, different meaning. «إيقاف الجهاز» ends a device's service;
     * «إيقاف مؤقت» pauses it. Merging them because the forms match would make
     * the list, the filters, the SLA and the operator's queue unable to tell
     * apart the two things an operator most needs to tell apart.
     */

    /**
     * The types filed against an account that already exists.
     *
     * These do not choose a destination and never enter the routing wizard. The
     * account was placed somewhere when it was activated and its row holds
     * where; the operational number the operator types is therefore the
     * destination selector, and the Classification and Entity are read off the
     * account — with its Place, while that is still assigned to the Entity.
     *
     * Only a new activation is different in kind: no existing account has been
     * allocated to a destination yet, so it must use confidential code routing.
     */
    public function __construct(
        private CommandRegistry $registry,
        private DistributionPlacePublicCodeService $publicCodes,
        private EntityBoundReadinessService $readiness,
        private ReferenceGenerator $references,
        private IntakeRoutingService $routing,
        private IntakeSubmissionForwardingService $forwarder,
        private OperatorBotService $operators,
        private IntakeApprovalService $approval,
        private AuditLogger $audit,
        private RequestDestinationService $destinations,
        private ActivationOperationalNotifier $alerts,
        private readonly ActivationSerialResolver $serials,
        private PlanChangeIntentResolver $planChanges,
        private CustomerPlanSelection $commercialPlans,
        private StopDueReminderLifecycle $stopDueReminders,
        private TrustedOwnRequestPolicy $ownRequests,
    ) {}

    /**
     * Finds the Place a caller named. It decides nothing.
     *
     * This used to resolve *and* authorise, and the authorising half has been
     * removed rather than moved, because it was the wrong test and it hid the
     * right one.
     *
     * It compared `$place->entity_id` against the sender's single Entity. Both
     * halves of that are now false: a sender may hold several Entities, and a
     * Place may serve several — so the column names the branch a Place was
     * created under and says nothing about which branches may route to it. A
     * request for a shared depot would have been filed against its creating
     * branch no matter which one the operator chose.
     *
     * There is also a structural reason not to fix it in place.
     * `authorizeFinalDestination()` below already asks the decisive question,
     * and a lookup that pre-filters on its own idea of authority silently
     * covers it: a sabotage that deletes the real check keeps passing, because
     * everything it would have refused was already gone. That exact pattern was
     * found and removed from the routing state machine's `finalize()`, and this
     * is the same shape.
     *
     * So: find the row, decide once, further down.
     *
     * `$rawCode` and `$placeId` are alternatives; a caller supplying both gets
     * the code, because a code is what a human typed and the id is what a
     * client filled in.
     */
    private function findPlace(?string $rawCode, ?int $placeId = null): ?DistributionPlace
    {
        $place = null;

        if ($rawCode !== null && trim($rawCode) !== '') {
            // Phase 5's resolver, and only it. A second normalizer here would
            // be a second definition of what a code is.
            $place = $this->publicCodes->resolve($rawCode);
        } elseif ($placeId !== null) {
            $place = DistributionPlace::query()->with('entity')->whereKey($placeId)->first();
        }

        if ($place === null) {
            return null;
        }

        $place->loadMissing('entity.classification');

        return $place;
    }

    /**
     * Creates one request.
     *
     * @param  array<string,mixed>  $answers  identifier_type, identifier_value,
     *                                        holder_name, device_type, priority,
     *                                        package, note, payload — request
     *                                        content only, never authority
     * @param  ?int  $entityId  which of the sender's branches this request is
     *                          for. Required in substance whenever they hold
     *                          more than one, and an *id* rather than a claim:
     *                          it is re-authorised below against live grants,
     *                          so a forged one buys nothing.
     * @param  ?int  $classificationId  the Classification an Operator filed
     *                                  inside — chosen, or selected for them
     *                                  when they serve one (owner, 2026-10-21) —
     *                                  a narrowing, never authority: the branch
     *                                  must be in it, and is then authorised
     *                                  exactly as before.
     * @return array{submission:?IntakeSubmission,error:?string}
     */
    public function submit(
        RequestInitiatorIdentity $identity,
        string $type,
        array $answers,
        ?string $placeCode,
        ?int $placeId,
        string $source,
        bool $allowDuplicate = false,
        bool $deferApprovalRequest = false,
        ?int $entityId = null,
        ?int $classificationId = null,
    ): array {
        $noticeAccepted = ($answers['_activation_notice_version'] ?? null) === NewActivationNotice::VERSION;
        if ($this->registry->destinationModeFor($type) === null) {
            return $this->fail(self::ERR_INVALID_TYPE, $identity, ['type' => $type]);
        }

        /*
         * An existing-account request takes its destination from the account.
         *
         * Nothing the caller sent about a place or an entity is read on this
         * path — not the place code, not the place id, not `entityId`. A forged
         * one cannot override the account because it is never consulted, which
         * is a stronger guarantee than validating it would be.
         *
         * And no readiness check of any kind, deliberately. These types resolve
         * no public code: the operational number selects the account and the
         * Classification, Entity and Place are read off its row, so there is
         * nothing for readiness to protect. Applying it anyway had a cost paid
         * in production — one half-provisioned `intake_senders` row belonging to
         * nobody involved refused an operator's «بلاغ عطل» against an account
         * they hold.
         *
         * Everything after this point is shared with the routed types: the
         * duplicate guard, the write, the routing of the notification and the
         * audit entry all work from `$destination` exactly as before.
         */
        if ($this->registry->isAccountScoped($type)) {
            $resolution = $this->destinations->resolveExistingAccount(
                $identity->user,
                (string) ($answers['identifier_value'] ?? ''),
            );
            $target = $resolution->target;

            if ($target === null) {
                // One answer for an unknown identifier, another branch's
                // account, an account with no Entity and an inconsistent row.
                // Telling them apart would let the identifier space be walked.
                //
                // The precise predicate goes to the audit trail, which is on
                // our servers and read by the people who can repair an estate.
                // It is never returned and never sent.
                return $this->fail(self::ERR_ACCOUNT_UNAVAILABLE, $identity, [
                    'named_by' => 'device_identifier',
                    'resolution' => $resolution->reason,
                ]) + ['resolution' => $resolution->reason];
            }

            /*
             * Canonicalise before anything reads the answers.
             *
             * The caller may have named the account by Serial, UT, KIT or ACC
             * (the wizard step already canonicalises; the web workspace and
             * any future caller may not). From here on the submission carries
             * the operational account number: the duplicate guard compares
             * one spelling, the stored row reads device-first, and the
             * in-transaction re-authorization below re-resolves the exact
             * unique `account_number` path.
             */
            $answers['identifier_type'] = 'account_number';
            $answers['identifier_value'] = $target->accountNumber();
            $deviceType = $target->account->device_type?->value;
            if ($deviceType !== null) {
                $answers['device_type'] = $deviceType;
            }

            if ($type === PlanChangeCommand::KEY) {
                $targetPlanId = filter_var($answers['commercial_plan_id'] ?? null, FILTER_VALIDATE_INT);
                if (config('accounts.dynamic_plans_enabled') && (! $targetPlanId || $targetPlanId < 1)) {
                    return $this->fail(self::ERR_COMMERCIAL_PLAN_UNAVAILABLE, $identity, ['stage' => 'commercial_plan']);
                }
                // A configuration of the line's OWN data-block plan is a change of
                // its monthly blocks: the resolver needs which one (2026-10-31).
                $targetConfigurationId = filter_var($answers['commercial_configuration_id'] ?? null, FILTER_VALIDATE_INT);
                $planned = $this->planChangeAnswers($answers, $this->planChanges->resolve(
                    $target->account,
                    config('accounts.dynamic_plans_enabled') ? (int) $targetPlanId : null,
                    $targetConfigurationId === false ? null : $targetConfigurationId,
                ));
                if ($planned['error'] !== null) {
                    return $this->fail($planned['error'], $identity, ['stage' => 'plan_change_intent']);
                }
                $answers = $planned['answers'];

                $selected = $this->commercialPlanAnswers($type, $answers, (string) $target->account->account_number);
                if ($selected === null) {
                    return $this->fail(self::ERR_COMMERCIAL_PLAN_UNAVAILABLE, $identity, ['stage' => 'commercial_plan']);
                }
                $answers = $selected;
            }

            // Its two answers, re-applied whoever sent them; the payload
            // filed is exactly these two keys.
            if ($type === TechnicalAccountAdditionCommand::KEY) {
                $details = TechnicalAccountDetails::fromPayload($answers['payload'] ?? null);
                if ($details === null) {
                    return $this->fail(self::ERR_TECHNICAL_DETAILS_INVALID, $identity, ['stage' => 'technical_account_details']);
                }
                $answers['payload'] = $details->payload();
            }

            return $this->createSubmission(
                $identity,
                $type,
                $answers,
                $target->destination,
                $source,
                $allowDuplicate,
                $deferApprovalRequest,
                $resolution->placeNote,
            );
        }

        /*
         * The Place, when the caller named one — and only then.
         *
         * Naming none is a complete answer: the request is filed against the
         * Entity (owner, 2026-10-20). Naming one that does not resolve is
         * refused, never quietly turned into "none": the person chose a
         * Place, and filing without it would drop what they said.
         */
        $namesPlace = ($placeCode !== null && trim($placeCode) !== '') || $placeId !== null;
        $place = $namesPlace ? $this->findPlace($placeCode, $placeId) : null;
        if ($namesPlace && $place === null) {
            // One reason for every cause. The audit records that a place was
            // refused and for whom; it does not record the code, which would
            // put a guessed identifier into the trail on every failed attempt.
            return $this->fail(self::ERR_PLACE_UNAVAILABLE, $identity, [
                'named_by' => $placeCode !== null && trim($placeCode) !== '' ? 'public_code' : 'id',
            ]);
        }

        /*
         * Which branch, and then the one decision.
         *
         * A caller that resolved the branch — the Telegram wizard, which asked
         * — names it. A caller that did not falls back to the sender's
         * compatibility Entity, which is right for anybody holding exactly one
         * and is *not* trusted for anybody holding several: the authorisation
         * below re-reads the grants, so a fallback that picked the wrong branch
         * is refused rather than filed.
         */
        // Null for a classification supervisor, who holds several Entities and
        // names one per request. A caller that supplied nothing gets a refusal
        // rather than the first branch in id order.
        $entity = $entityId === null
            ? $identity->entity
            : Entity::query()->with('classification')->find($entityId);

        if ($entity === null) {
            return $this->fail(self::ERR_PLACE_UNAVAILABLE, $identity, ['named_by' => 'entity']);
        }

        /*
         * The Classification chosen before the branch, when one was.
         *
         * A branch outside it is refused with the one answer every other
         * destination refusal gets — never filed into the Classification the
         * branch happens to be in now. That is the case this exists for: a
         * branch moved to another Classification the same Operator also
         * serves passes every authority check below, and would land the
         * request somewhere they did not choose. It narrows and decides
         * nothing else; the branch is authorised exactly as before.
         */
        if ($classificationId !== null && (int) $entity->classification_id !== $classificationId) {
            return $this->fail(self::ERR_PLACE_UNAVAILABLE, $identity, ['named_by' => 'classification']);
        }

        /*
         * The destination, authorised immediately before the write, and the
         * only authorisation on this path.
         *
         * The question is not "may this sender name this Place" — with a Place
         * two Entities share, that question has no single answer. It is whether
         * **this Entity**, with this Place when one was named, is still a
         * destination this user may file to, at this instant. A conversation
         * spans minutes and an assignment can be revoked inside that window.
         */
        $destination = $this->destinations->authorizeFinalDestination(
            $identity->user,
            $entity,
            $place,
        );
        if ($destination === null) {
            /*
             * Refused — and one cause is worth wording differently.
             *
             * A branch the actor genuinely holds that the estate cannot route
             * to — today, one with no public code to name it by — fails for a
             * reason that is nothing to do with the person or the code they
             * typed. Answering "check the code on the «جهتي» page" sends them
             * looking for a problem they do not have, and nobody who could
             * repair the estate hears about it. That case answers "temporarily
             * unavailable" and raises an operational alert.
             *
             * This is the gate that used to be estate-wide, scoped to the one
             * branch the request names. Estate-wide, twelve Entities with no
             * place — none of them anybody's destination — refused every New
             * Activation in production. A branch with no Place is no longer a
             * fault of any size (owner, 2026-10-20).
             */
            $problems = $this->unreadyDestinationProblems($identity->user, $entity);
            if ($problems !== []) {
                return $this->failNotReady($identity, $entity, $problems);
            }

            return $this->fail(self::ERR_PLACE_UNAVAILABLE, $identity, ['named_by' => 'destination']);
        }

        /*
         * New activations are judged by the serial before anything is written.
         *
         * The same decision table the approval runs, asked read-only at filing
         * time: a device that is already active, another Entity's, duplicated
         * in the estate, or mid-activation can never become an approvable
         * request, and parking it in a supervisor's queue only moves the
         * refusal to a worse moment. An empty ready pool deliberately does NOT
         * refuse here — stock can arrive before the approval does.
         */
        if ($type === 'new_activation') {
            $book = $this->bookNumberAnswers($answers, $destination->classification, $source);
            if ($book['error'] !== null) {
                return $this->fail($book['error'], $identity, ['stage' => 'book_number']);
            }
            $answers = $book['answers'];

            $probe = $this->probeSerial($answers, $destination->classification->id, $destination->entity->id);
            if ($probe['error'] !== null) {
                return $this->fail($probe['error'], $identity, [
                    'stage' => 'serial_probe',
                ]) + ['refusal' => $probe['refusal']];
            }
            $answers = $probe['answers'];

            $selected = $this->commercialPlanAnswers($type, $answers, null);
            if ($selected === null) {
                return $this->fail(self::ERR_COMMERCIAL_PLAN_UNAVAILABLE, $identity, ['stage' => 'commercial_plan']);
            }
            $answers = $selected;
        }

        if ($type === 'new_activation' && $noticeAccepted) {
            $answers['payload'] = array_merge($answers['payload'] ?? [], [
                'activation_notice_consent' => NewActivationNotice::receipt((int) $identity->user->getKey(), $source),
            ]);
        }

        return $this->createSubmission(
            $identity,
            $type,
            $answers,
            $destination,
            $source,
            $allowDuplicate,
            $deferApprovalRequest,
        );
    }

    /**
     * «رقم الكتاب», held to its three states and to whoever decides whether it
     * was asked.
     *
     * Every caller's answer must be one of the three states, its value a
     * reference (`BookNumber`); anything else is refused by name rather than
     * stored or dropped.
     *
     * Whether it is asked is decided differently by the two callers, and on
     * purpose:
     *
     *  - The web form is one request in one step, so the Classification's
     *    setting NOW decides: where it asks, the form must say a reference or
     *    «لا يوجد كتاب» (a missing answer is not "none"); where it does not, an
     *    answer is refused. The form's own control is a hint drawn from the
     *    same setting; this is the decision.
     *  - The bot decided when the conversation's destination was resolved
     *    (`RoutesRequestDestination::patchFor()`), on the server, and kept that
     *    for the conversation — so a setting changed a minute later neither
     *    refuses a request the sender has finished nor erases what they
     *    answered. Its answers are server-made state, not a client's claim.
     *
     * @param  array<string,mixed>  $answers
     * @return array{error:?string, answers:array<string,mixed>}
     */
    private function bookNumberAnswers(array $answers, Classification $classification, string $source): array
    {
        try {
            $book = BookNumber::fromStored(
                isset($answers['book_number_status']) ? (string) $answers['book_number_status'] : null,
                isset($answers['book_number']) ? (string) $answers['book_number'] : null,
            );
        } catch (InvalidArgumentException) {
            return ['error' => self::ERR_BOOK_NUMBER_INVALID, 'answers' => $answers];
        }

        if ($source === self::SOURCE_WEB) {
            $asks = (bool) $classification->new_activation_book_number_enabled;
            if ($asks && $book->status === BookNumber::NOT_ASKED) {
                return ['error' => self::ERR_BOOK_NUMBER_REQUIRED, 'answers' => $answers];
            }
            if (! $asks && $book->status !== BookNumber::NOT_ASKED) {
                return ['error' => self::ERR_BOOK_NUMBER_NOT_ACCEPTED, 'answers' => $answers];
            }
        }

        return ['error' => null, 'answers' => array_merge($answers, $book->columns())];
    }

    /**
     * A plan change's payload, derived here and never taken from the caller.
     *
     * The derived change replaces whatever payload arrived. When the caller
     * sent the change its requester REVIEWED (the bot does), that must be the
     * change derived now; any difference — the plan moved, or a forged pair —
     * refuses the request rather than filing a change nobody confirmed. A
     * caller that sent none (the web) gets the derived one. The request's own
     * `package` column belongs to New Activation and stays empty.
     *
     * @param  array<string,mixed>  $answers
     * @return array{error:?string, answers:array<string,mixed>}
     */
    private function planChangeAnswers(array $answers, ?PlanChangeIntent $intent): array
    {
        if ($intent === null) {
            return ['error' => self::ERR_PLAN_CHANGE_UNSUPPORTED, 'answers' => $answers];
        }

        $sent = $answers['payload'] ?? null;
        if (is_array($sent) && (array_key_exists('current_package', $sent) || array_key_exists('target_package', $sent)
            || array_key_exists('current_plan_id', $sent) || array_key_exists('target_plan_id', $sent))) {
            $reviewed = PlanChangeIntent::fromPayload($sent);
            if ($reviewed === null || ! $reviewed->equals($intent)) {
                return ['error' => self::ERR_PLAN_CHANGE_CHANGED, 'answers' => $answers];
            }
        }

        $selection = is_array($answers['payload'] ?? null)
            ? ($answers['payload']['commercial_selection'] ?? null)
            : null;
        $timing = $answers['plan_change_timing'] ?? (is_array($answers['payload'] ?? null) ? ($answers['payload']['plan_change_timing'] ?? null) : null);
        $answers['payload'] = $intent->payload();
        if (is_array($selection)) {
            $answers['payload']['commercial_selection'] = $selection;
        }
        if (is_string($timing)) {
            $answers['payload']['plan_change_timing'] = $timing;
        }
        $answers['package'] = null;

        return ['error' => null, 'answers' => $answers];
    }

    /** @param array<string,mixed> $answers @return array<string,mixed>|null */
    private function commercialPlanAnswers(string $type, array $answers, ?string $accountConstraint): ?array
    {
        $configurationKeys = ($answers['commercial_configuration_id'] ?? null) !== null || ($answers['commercial_pricing_token'] ?? null) !== null;
        if (! (bool) config('accounts.dynamic_plans_enabled')) {
            // A data-block choice is refused, never ignored, while the catalog
            // is off — a request filed without it would not be the one chosen.
            if ($configurationKeys) {
                return null;
            }
            if ($type === PlanChangeCommand::KEY && (($answers['commercial_plan_id'] ?? null) !== null || ($answers['commercial_price_id'] ?? null) !== null || ($answers['plan_change_timing'] ?? null) !== null)) {
                return null;
            }

            return $answers;
        }

        $planId = filter_var($answers['commercial_plan_id'] ?? null, FILTER_VALIDATE_INT);
        $priceId = filter_var($answers['commercial_price_id'] ?? null, FILTER_VALIDATE_INT);
        $configurationId = filter_var($answers['commercial_configuration_id'] ?? null, FILTER_VALIDATE_INT);
        if ($type === PlanChangeCommand::KEY && $planId === false && $priceId === false) {
            return null;
        }
        // One choice: a fixed plan's price version, OR a data-block
        // configuration with the token of the price it was shown at — never both.
        $isConfiguration = $configurationKeys;
        if ($planId === false || $planId === null
            || ($isConfiguration ? ($configurationId === false || $configurationId === null || ($answers['commercial_price_id'] ?? null) !== null)
                : ($priceId === false || $priceId === null))) {
            return null;
        }

        $direction = $type === PlanChangeCommand::KEY ? 'plan_change' : 'new_activation';
        $timing = $type === PlanChangeCommand::KEY ? ($answers['plan_change_timing'] ?? null) : null;
        if ($type === PlanChangeCommand::KEY) {
            $plan = CommercialPlan::query()->find((int) $planId);
            if ($plan === null || ! in_array($timing, ['immediate', 'next_cycle'], true)
                || ($answers['payload']['target_plan_id'] ?? null) !== $plan->id) {
                return null;
            }
            // A change of a Priority line's monthly blocks (owner, 2026-10-31)
            // is from the next cycle only. The offer shows nothing else; a
            // request that says otherwise is refused here rather than filed
            // for a claim that would refuse it. (Which configuration it is was
            // resolved from this same `commercial_configuration_id`.)
            if (($answers['payload']['target_configuration_id'] ?? null) !== null && $timing !== 'next_cycle') {
                return null;
            }
        }
        $token = $answers['commercial_pricing_token'] ?? null;
        $snapshot = $isConfiguration
            ? (is_string($token)
                ? $this->commercialPlans->configurationSnapshot((int) $planId, (int) $configurationId, $token, $direction, 'USD', $accountConstraint, is_string($timing) ? $timing : null)
                : null)
            : $this->commercialPlans->snapshot((int) $planId, (int) $priceId, $direction, 'USD', $accountConstraint, is_string($timing) ? $timing : null);
        if ($snapshot === null) {
            return null;
        }

        $payload = is_array($answers['payload'] ?? null) ? $answers['payload'] : [];
        $payload['commercial_selection'] = $snapshot;
        unset($answers['commercial_plan_id'], $answers['commercial_price_id'], $answers['plan_change_timing'],
            $answers['commercial_configuration_id'], $answers['commercial_pricing_token']);
        $answers['payload'] = $payload;

        return $answers;
    }

    /**
     * The filing-time half of the serial decision table.
     *
     * Returns the answers with the identifier normalised — `identifier_type`
     * forced to `serial` and the value in canonical form — so the duplicate
     * guard, the stored submission and the job-level unique index all compare
     * one spelling.
     *
     * @param  array<string,mixed>  $answers
     * @return array{error:?string, refusal:?SerialResolution, answers:array<string,mixed>}
     */
    private function probeSerial(array $answers, int $classificationId, int $entityId): array
    {
        $serial = SerialNumber::tryFrom((string) ($answers['identifier_value'] ?? ''));
        if ($serial === null) {
            return ['error' => self::ERR_SERIAL_INVALID, 'refusal' => null, 'answers' => $answers];
        }

        $answers['identifier_type'] = 'serial';
        $answers['identifier_value'] = $serial->value;
        // The exact validated serial family decides the type for every
        // submission surface; any stale/requester-supplied value is ignored.
        $deviceType = $serial->deviceType();
        $answers['device_type'] = $deviceType->value;

        $resolution = $this->serials->resolve(
            $serial,
            $deviceType,
            $classificationId,
            $entityId,
        );

        $error = match ($resolution->outcome) {
            SerialResolution::REFUSED_STATUS => self::ERR_SERIAL_NOT_ELIGIBLE,
            SerialResolution::REFUSED_FOREIGN => self::ERR_SERIAL_FOREIGN,
            SerialResolution::REFUSED_DUPLICATE => self::ERR_SERIAL_DUPLICATE,
            SerialResolution::REFUSED_IN_FLIGHT => self::ERR_SERIAL_IN_FLIGHT,
            default => null,
        };

        return ['error' => $error, 'refusal' => $error === null ? null : $resolution, 'answers' => $answers];
    }

    /**
     * The write, shared by both ways a destination is decided.
     *
     * Everything from the duplicate guard onward is identical whether the
     * destination came from the routing wizard or from the account row, and
     * it has to stay identical: the duplicate rule, the columns persisted,
     * the notification routing and the audit entry are properties of a
     * request, not of how its destination was found.
     *
     * Extracted rather than duplicated for the existing-account path — two
     * copies of a write is two places for the audit entry to be forgotten.
     *
     * @param  array<string,mixed>  $answers
     * @param  ?string  $placeNote  `ExistingAccountResolution::PLACE_NOT_SELECTABLE`
     *                              when the account's own Place was left off this
     *                              request; recorded in the audit row, decides nothing
     * @return array{submission:?IntakeSubmission,error:?string}
     */
    private function createSubmission(
        RequestInitiatorIdentity $identity,
        string $type,
        array $answers,
        RequestDestination $destination,
        string $source,
        bool $allowDuplicate,
        bool $deferApprovalRequest,
        ?string $placeNote = null,
    ): array {
        $identifier = (string) ($answers['identifier_value'] ?? '');
        if (! $allowDuplicate && $identifier !== '' && $this->openDuplicateFor($identifier) !== null) {
            return $this->fail(self::ERR_DUPLICATE_OPEN, $identity, ['type' => $type]);
        }

        $held = null;
        $scope = null;
        // The account id is only a lock hint. Resolve authority again below,
        // after the lock, before the first repeatable-read snapshot is opened.
        $dynamicAccountId = $type === PlanChangeCommand::KEY && isset($answers['payload']['target_plan_id'])
            ? StarlinkAccount::query()->where('account_number', $identifier)->value('id') : null;
        try {
            $submission = DB::transaction(function () use ($identity, $type, $answers, $destination, $dynamicAccountId, &$held, &$scope): IntakeSubmission {
                $lockedAccount = $dynamicAccountId === null ? null : StarlinkAccount::query()->whereKey($dynamicAccountId)->lockForUpdate()->first();
                if ($dynamicAccountId !== null) {
                    CommercialPlan::query()->whereKey($answers['payload']['target_plan_id'])->sharedLock()->first();
                    CommercialPlanPrice::query()->whereKey($answers['payload']['commercial_selection']['price_id'] ?? 0)->sharedLock()->first();
                }
                $target = $this->registry->isAccountScoped($type)
                    ? $this->destinations->authorizeExistingAccount(
                        $identity->user,
                        (string) ($answers['identifier_value'] ?? ''),
                    )
                    : null;
                $current = $this->registry->isAccountScoped($type)
                    ? $target?->destination
                    : $this->destinations->authorizeFinalDestination(
                        $identity->user,
                        $destination->entity,
                        $destination->place,
                    );
                if ($current === null || $current->columns() !== $destination->columns()) {
                    throw new RuntimeException('destination_authorization_lost');
                }

                // Record the live authority that allowed this destination.
                $scope = $this->destinations->submissionScopeFor(
                    $identity->user,
                    (int) $destination->entity->getKey(),
                );

                /*
                 * A request that would change nothing, judged here and only
                 * here: at the write, on the account just re-read, for the bot
                 * and the web alike. The wizard says it earlier where it can,
                 * but a sync may move the device while somebody is still
                 * answering questions, and a forged form never asked.
                 */
                $held = ServiceStateNoOp::alreadyIn($type, $target?->account);
                if ($held !== null) {
                    throw new RuntimeException(self::ERR_ALREADY_IN_STATE);
                }

                if ($type === PlanChangeCommand::KEY && isset($answers['payload']['target_plan_id'])) {
                    $account = $lockedAccount;
                    if ($account === null || $account->id !== $target?->account->id) {
                        throw new RuntimeException(self::ERR_PLAN_CHANGE_CHANGED);
                    }
                    $shown = PlanChangeIntent::fromPayload($answers['payload']);
                    $configuration = $answers['payload']['target_configuration_id'] ?? null;
                    $actual = $account === null ? null : $this->planChanges->resolve($account, (int) $answers['payload']['target_plan_id'], is_int($configuration) ? $configuration : null);
                    if ($shown === null || $actual === null || ! $shown->equals($actual)) {
                        throw new RuntimeException(self::ERR_PLAN_CHANGE_CHANGED);
                    }
                    $selection = $answers['payload']['commercial_selection'] ?? [];
                    // A data-block selection is re-checked by its freeze below.
                    if (! CustomerPlanSelection::isConfiguration($selection)
                        && $this->commercialPlans->snapshot((int) $shown->targetPlanId, (int) ($selection['price_id'] ?? 0), 'plan_change', 'USD', (string) $account->account_number, $selection['plan_change_timing'] ?? null) === null) {
                        throw new RuntimeException(self::ERR_COMMERCIAL_PLAN_UNAVAILABLE);
                    }
                }

                /*
                 * A data-block selection is frozen HERE, in the transaction that
                 * files the request: priced again from the current versions, it
                 * must still carry the token and final price the requester was
                 * shown, and its quote is written with the request or not at all.
                 * A price that moved since the choice refuses the filing; it is
                 * never swapped for the new one behind the requester's back.
                 */
                $selection = $answers['payload']['commercial_selection'] ?? null;
                if (CustomerPlanSelection::isConfiguration($selection)) {
                    $frozen = $this->commercialPlans->freezeConfiguration(
                        $selection,
                        $type === PlanChangeCommand::KEY ? 'plan_change' : 'new_activation',
                        'USD',
                        $type === PlanChangeCommand::KEY ? (string) ($target?->account->account_number ?? '') : null,
                    );
                    if ($frozen === null) {
                        throw new RuntimeException(self::ERR_COMMERCIAL_PLAN_UNAVAILABLE);
                    }
                    $answers['payload']['commercial_selection'] = $frozen;
                }

                $submission = new IntakeSubmission;
                $submission->forceFill([
                    'command' => $type,
                    'reference' => $this->references->generate(),

                    // ---- request content, from the caller ----
                    'identifier_type' => $answers['identifier_type'] ?? null,
                    'identifier_value' => $answers['identifier_value'] ?? null,
                    'holder_name' => $answers['holder_name'] ?? null,
                    'device_type' => $answers['device_type'] ?? null,
                    'package' => $answers['package'] ?? null,
                    'priority' => $answers['priority'] ?? null,
                    /*
                     | The requester's note, and `note` is deliberately not
                     | touched here. That column is the operator's completion
                     | note and it is sent to the customer; writing the
                     | requester's words into it meant whoever completed the
                     | request overwrote them.
                     */
                    'requester_note' => $answers['note'] ?? null,
                    'payload' => $answers['payload'] ?? [],

                    /*
                     | «رقم الكتاب», New Activation only, held to its three
                     | states on the way in. Every other type is `not_asked`
                     | whatever its answers carry: the question belongs to one
                     | request type.
                     */
                    ...($type === 'new_activation'
                        ? BookNumber::fromStored(
                            isset($answers['book_number_status']) ? (string) $answers['book_number_status'] : null,
                            isset($answers['book_number']) ? (string) $answers['book_number'] : null,
                        )->columns()
                        : BookNumber::notAsked()->columns()),

                    /*
                     | ---- branch, from the authorised destination ----
                     |
                     | All three written explicitly, and `entity_id` in particular.
                     | It used to be recoverable from the place, and with a Place
                     | that may serve several Entities it is not: a row missing it
                     | has a genuinely unknown destination, and no later query can
                     | reconstruct which branch the request was for.
                     */
                    ...$destination->columns(),
                    // The historical text columns keep recording the names, so old
                    // rows and new ones read the same way in every existing screen.
                    'entity' => $destination->entity->name,
                    'distribution_place' => $destination->place?->name,
                    'party_name_snapshot' => $destination->classification->name,

                    // ---- who ----
                    'created_by_user_id' => $identity->user->getKey(),
                    'sender_telegram_id' => $identity->telegramChatId(),
                    'sender_label' => $identity->label(),
                    'sender_username' => $answers['sender_username'] ?? null,

                    // Nobody's, for a type that is not Operator work: a New
                    // Activation is the supplier's and Billing's.
                    'owner_operator_id' => IntakeSubmission::isOperatorWork($type)
                        ? $this->routing->autoOwnerFor($destination->classification)?->id
                        : null,
                    'status' => IntakeSubmission::STATUS_PENDING,

                    /*
                     | Written here, inside the transaction, rather than patched
                     | by `route()` after the commit.
                     |
                     | It used to be `NOT_REQUIRED` for every row and was flipped
                     | to `PENDING` a moment later. That left a window in which a
                     | gated request existed, was `pending`, and claimed to need
                     | no approval — and `/mine` reads exactly those two columns.
                     | A crash in between made the window permanent.
                     |
                     | The gate is a property of the request TYPE, so it is known
                     | before the row is written and there is no reason to write
                     | the wrong value first.
                     */
                    'approval_status' => $this->registry->requiresSupervisorApproval($type)
                        ? IntakeSubmission::APPROVAL_PENDING
                        : IntakeSubmission::APPROVAL_NOT_REQUIRED,
                    'approval_requested_at' => $this->registry->requiresSupervisorApproval($type) ? now() : null,
                ])->save();

                // A stop filed close to its due date is chased until it is
                // done. Decided now, on the date the account holds today, and
                // committed with the request (`StopDueReminderLifecycle`).
                $this->stopDueReminders->armForNewRequestLocked($submission);

                return $submission;
            }, 3);
        } catch (RuntimeException $e) {
            if (in_array($e->getMessage(), [self::ERR_PLAN_CHANGE_CHANGED, self::ERR_COMMERCIAL_PLAN_UNAVAILABLE], true)) {
                return $this->fail($e->getMessage(), $identity, ['stage' => 'plan_change_recheck']);
            }
            if ($e->getMessage() === self::ERR_ALREADY_IN_STATE && $held !== null) {
                return $this->fail(self::ERR_ALREADY_IN_STATE, $identity, [
                    'type' => $type,
                    'service_status' => $held->value,
                ]) + ['service_status' => $held->value];
            }
            if ($e->getMessage() !== 'destination_authorization_lost') {
                throw $e;
            }

            // The recheck failed, and which question it was asking decides how
            // the caller explains it — the same split as the resolve above.
            return $this->fail(
                $this->registry->isAccountScoped($type) ? self::ERR_ACCOUNT_UNAVAILABLE : self::ERR_PLACE_UNAVAILABLE,
                $identity,
                ['named_by' => 'destination_recheck'],
            );
        }

        // Recorded before routing, which may approve the request on the spot:
        // the trail must read created-then-approved, never the reverse.
        $this->audit->success('starlink-intake', 'intake.request.created', $identity->user, [
            'submission_id' => (int) $submission->getKey(),
            'type' => $type,
            'source' => $source,
            'initiator_type' => $identity->initiatorType,
            'actor_role' => $identity->user->role,
            'distribution_place_id' => $destination->columns()['distribution_place_id'],
            'entity_id' => $destination->columns()['entity_id'],
            'classification_id' => $destination->columns()['classification_id'],
            'submission_scope' => $scope,
            // Only when the account's Place was left off — the estate fact the
            // old refusal used to carry, now a note on a request that was filed.
            ...($placeNote === null ? [] : ['place_note' => $placeNote]),
        ]);

        // After the commit, deliberately. A notifier that cannot reach Telegram
        // must not undo a request the sender was told was filed — the same rule
        // the activation notifier follows.
        $this->route($submission, $type, $deferApprovalRequest, $identity);

        return ['submission' => $submission->refresh(), 'error' => null];
    }

    /**
     * Routing and notification, identical for both surfaces.
     *
     * This is the part that most wanted to be duplicated, and the part where
     * duplication would be least visible: a web request that skipped approval
     * would simply sit there looking fine.
     */
    private function route(IntakeSubmission $submission, string $type, bool $deferApprovalRequest, RequestInitiatorIdentity $identity): void
    {
        /*
         * The gate is the registry's answer, not a command name.
         *
         * This method is the reason the policy is centralised: it is the ONE
         * place both surfaces route through, so a request filed on the web and
         * the same request filed in Telegram cannot disagree about whether a
         * supervisor sees it first. The forward and the operator notification
         * are the two things that must not happen before approval, and they are
         * both on the other side of this branch.
         */
        if (! $this->registry->requiresSupervisorApproval($type)) {
            $this->forwarder->forward($submission);
            $this->operators->notifyNewSubmission($submission);

            return;
        }

        // Deferred only when the caller is going to settle it itself — which
        // is what the bot does for a trusted initiator's own request, AFTER
        // the requester's confirmation message so the approval notice threads
        // onto it. The request is already marked as awaiting approval by the
        // write above, so nothing is left in an in-between state if the
        // caller never asks.
        if ($deferApprovalRequest) {
            return;
        }

        /*
         * A trusted initiator's own gated request has nobody above them to ask
         * — the same answer the bot gives. Before this the web sent it to the
         * approval rota, which handed a Supervisor a card for their own request
         * that could only refuse them.
         *
         * New Activation is the one they cannot settle on the spot: approving
         * it IS choosing the package, and nobody may choose it for them. So,
         * exactly as the bot does, it waits for THEIR package decision
         * (`IntakeApprovalService::approveTrustedWithPackage()`, reached on the
         * web through `SenderWorkspaceController::commitActivationPackage()`)
         * and no card goes to anybody.
         */
        if ($this->ownRequests->settles($identity, $submission)) {
            if (! $this->registry->approvalSelectsPackage($type)) {
                $this->approval->settleTrustedOwnRequest($identity->user, $submission);
            }

            return;
        }

        $this->approval->requestApproval($submission);
    }

    /**
     * An open work item for the same device, whatever its type.
     *
     * Cross-command on purpose, matching the existing Telegram guard: one open
     * item for a device should be seen before a second is filed.
     */
    public function openDuplicateFor(string $identifierValue): ?IntakeSubmission
    {
        if ($identifierValue === '') {
            return null;
        }

        return IntakeSubmission::query()
            ->where('identifier_value', $identifierValue)
            ->whereNotIn('status', [IntakeSubmission::STATUS_DONE, IntakeSubmission::STATUS_NOT_DONE])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Whether a refused destination was refused because the estate is broken.
     *
     * Reporting only, and it can grant nothing: it runs *after*
     * `authorizeFinalDestination()` has already said no, and all it changes is
     * how that no is worded and whether an administrator is told. A wrong
     * answer here makes a refusal harder to explain, never easier to obtain —
     * the same construction as `RequestDestinationService::refusalReasonFor()`,
     * for the same reason.
     *
     * Scoped to Entities this actor may actually file for. An Entity outside
     * their scope returns nothing, so a forged id naming somebody else's broken
     * branch is refused with the same words as an unknown one; a difference
     * there would confirm that the branch exists and what is wrong with it.
     *
     * @return list<string>
     */
    private function unreadyDestinationProblems(User $user, Entity $entity): array
    {
        $authorized = $this->destinations->authorizedEntitiesFor($user)
            ->firstWhere('id', $entity->getKey());

        return $authorized === null ? [] : $this->readiness->problemsForEntity($authorized);
    }

    /**
     * This branch cannot be routed to, and somebody who can fix it is told.
     *
     * Raised here rather than at the Telegram surface so the web flow alerts on
     * the same condition — a branch is not less broken because the request
     * arrived over HTTP. The reason codes come from the readiness service and
     * are machine-readable strings; no request content, no identity, no code.
     *
     * ## What crosses to Telegram, and what does not
     *
     * The alert carries reason codes and nothing else. Not the Entity's name —
     * hierarchy names never reach Telegram — and not its id either: an
     * administrator reading a chat cannot act on a bare foreign key, and
     * `intake:verify-entity-bound-readiness` names every affected id on a
     * terminal, which is where an id belongs. The id does go to the audit
     * trail, on our servers, so an incident can be traced to a branch.
     *
     * ## Alerting once per condition, now per branch
     *
     * The condition key carries the Entity id, so two different broken branches
     * raise two alerts rather than one silently standing for both — and one
     * branch that stays broken still alerts once however many people are
     * refused by it.
     *
     * @param  list<string>  $reasons
     * @return array{submission:null,error:string,alert_delivered:bool}
     */
    private function failNotReady(RequestInitiatorIdentity $identity, Entity $entity, array $reasons): array
    {
        $reasons = collect($reasons)->unique()->sort()->values()->all();
        $entityId = (int) $entity->getKey();

        $delivered = $this->alerts->notifySystem(
            ActivationOperationalAlertType::RolloutReadinessBlocker,
            'entity_bound_readiness:'.$entityId.':'.implode(',', $reasons),
            "تنبيه تشغيلي: تعذّر استقبال طلب تفعيل جديد لأن إعدادات إحدى الجهات والجهات الفرعية غير مكتملة.\n"
                .'الأسباب: '.(implode('، ', $reasons) ?: 'غير محدد')."\n"
                .'شغّل: php artisan intake:verify-entity-bound-readiness',
        );

        return $this->fail(self::ERR_NOT_READY, $identity, [
            'reasons' => $reasons,
            'blocked_entity_id' => $entityId,
            'alert_delivered' => $delivered,
        ]) + ['alert_delivered' => $delivered];
    }

    /**
     * @param  array<string,mixed>  $metadata
     * @return array{submission:null,error:string}
     */
    private function fail(string $error, RequestInitiatorIdentity $identity, array $metadata): array
    {
        $this->audit->denied('starlink-intake', 'intake.request.denied', $identity->user, $metadata + [
            'reason' => $error,
            'entity_id' => $identity->entity === null ? null : (int) $identity->entity->getKey(),
        ]);

        return ['submission' => null, 'error' => $error];
    }
}
