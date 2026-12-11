<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Models\User;
use App\Modules\Accounts\Models\CommercialPlan;
use App\Modules\Accounts\Models\CommercialPlanPrice;
use App\Modules\Accounts\Models\CommercialPriceQuote;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\Services\Plans\CustomerPlanSelection;
use App\Modules\Accounts\ValueObjects\AccountNumber;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\StarlinkIntake\Data\ActivationSnapshot;
use App\Modules\StarlinkIntake\Enums\ActivationPackage;
use App\Modules\StarlinkIntake\Enums\ActivationStatus;
use App\Modules\StarlinkIntake\Exceptions\ActivationPrerequisiteFailed;
use App\Modules\StarlinkIntake\Exceptions\IncompleteActivationData;
use App\Modules\StarlinkIntake\Exceptions\InvalidAllocationInventory;
use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakePartySupervisor;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Services\Approval\SupervisorApprovalAuthority;
use App\Modules\StarlinkIntake\Services\EntityBound\ExistingAccountResolution;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestDestinationService;
use App\Modules\StarlinkIntake\Services\EntityBound\RequestInitiatorResolver;
use App\Modules\StarlinkIntake\Services\EntityBound\TrustedOwnRequestPolicy;
use App\Platform\Audit\AuditLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

final readonly class ActivationApprovalService
{
    public function __construct(
        private ActivationWorkflowGate $gate,
        private ActivationSerialResolver $resolver,
        private IntakeValidator $validator,
        private AuditLogger $audit,
        private RequestInitiatorResolver $initiators,
        private RequestDestinationService $destinations,
        private SupervisorApprovalAuthority $authority,
        private TrustedOwnRequestPolicy $ownRequests,
    ) {}

    /**
     * @param  ?int  $expectedRevision  the revision the package keyboard was
     *                                  drawn at. Every surface passes it; null
     *                                  is for callers with no card behind them.
     *                                  New Activation is never converted, so
     *                                  this is always 0 in practice — bound
     *                                  anyway, so the one approval path that
     *                                  allocates inventory cannot be the one
     *                                  that skips the check.
     */
    public function approve(IntakePartySupervisor $supervisor, int $submissionId, ActivationPackage $package, ?int $expectedRevision = null): ApprovalResult
    {
        try {
            return DB::transaction(function () use ($supervisor, $submissionId, $package, $expectedRevision): ApprovalResult {
                $submission = IntakeSubmission::query()->lockForUpdate()->find($submissionId);
                if ($submission === null) {
                    return ApprovalResult::notFound();
                }
                if ($expectedRevision !== null && ! $this->authority->isCurrentRevision($submission, $expectedRevision)) {
                    $this->audit->denied('starlink-intake', 'intake.activation.approval_denied', null, [
                        'submission_id' => $submissionId,
                        'supervisor_id' => $supervisor->id,
                        'reason' => 'stale_revision',
                    ]);

                    return ApprovalResult::stale($submission);
                }

                // The same authority the card and the Request Center ask. New
                // Activation is never converted, so this is always its
                // revision-0 arm: the requester may not approve it.
                $refusal = $this->authority->refusal($supervisor, $submission);
                if ($refusal !== null) {
                    $this->audit->denied('starlink-intake', 'intake.activation.approval_denied', null, [
                        'submission_id' => $submissionId,
                        'supervisor_id' => $supervisor->id,
                        'own_submission' => $refusal === SupervisorApprovalAuthority::SELF_ORIGINAL_REQUEST,
                        'reason' => $refusal,
                    ]);

                    return ApprovalResult::denied($submission);
                }
                if ($submission->approval_status !== IntakeSubmission::APPROVAL_PENDING) {
                    return ApprovalResult::alreadyHandled($submission);
                }

                return $this->commitLocked($submission, $package, $supervisor->id, null, 'supervisor_approval');
            }, 3);
        } catch (ActivationPrerequisiteFailed) {
            return $this->failedResult($submissionId, $supervisor->id, 'prerequisite');
        } catch (IncompleteActivationData) {
            return $this->failedResult($submissionId, $supervisor->id, 'incomplete');
        } catch (UniqueConstraintViolationException) {
            return ApprovalResult::alreadyHandled(IntakeSubmission::find($submissionId));
        } catch (InvalidAllocationInventory $e) {
            report($e);
            $this->auditOperationalFailure($submissionId, $supervisor->id, 'invalid_inventory');

            return ApprovalResult::operationalError(IntakeSubmission::find($submissionId));
        } catch (\Throwable $e) {
            report($e);
            $this->auditOperationalFailure($submissionId, $supervisor->id, 'application_failure');

            return ApprovalResult::operationalError(IntakeSubmission::find($submissionId));
        }
    }

    /** Commit a trusted initiator's own request without fabricating self-approval. */
    public function approveTrusted(User $actor, int $submissionId, ActivationPackage $package, ?int $expectedRevision = null): ApprovalResult
    {
        try {
            return DB::transaction(function () use ($actor, $submissionId, $package, $expectedRevision): ApprovalResult {
                $canonical = User::query()->lockForUpdate()->find($actor->id);
                $identity = $canonical === null ? null : $this->initiators->fromUser($canonical)['identity'];
                $submission = IntakeSubmission::query()->lockForUpdate()->find($submissionId);

                if ($submission === null) {
                    return ApprovalResult::notFound();
                }
                if ($expectedRevision !== null && ! $this->authority->isCurrentRevision($submission, $expectedRevision)) {
                    $this->audit->denied('starlink-intake', 'intake.activation.trusted_commit_denied', $canonical, [
                        'submission_id' => $submissionId,
                        'reason' => 'stale_revision',
                    ]);

                    return ApprovalResult::stale($submission);
                }
                // Their own request, inside the scope they hold by assignment:
                // filed elsewhere by the submit-anywhere exception, the package
                // is that Classification's Supervisor's to choose.
                if ($identity === null || ! $this->ownRequests->settles($identity, $submission)
                    || $submission->command !== 'new_activation') {
                    $this->audit->denied('starlink-intake', 'intake.activation.trusted_commit_denied', $canonical, [
                        'submission_id' => $submissionId,
                    ]);

                    return ApprovalResult::denied($submission);
                }
                if ($submission->approval_status !== IntakeSubmission::APPROVAL_PENDING) {
                    return ApprovalResult::alreadyHandled($submission);
                }

                /*
                 * Their authority over the request's Entity, re-read now —
                 * and only that (owner, 2026-10-20). The Entity is the
                 * boundary; the Place the request was filed with is metadata
                 * that was checked as a pair when it was filed, and it travels
                 * onto the attempt as recorded. A Place retired since then
                 * does not take back a request its filer still holds the
                 * Entity of, and a request filed with no Place is complete.
                 */
                $entity = $submission->entity_id === null ? null : Entity::query()->find($submission->entity_id);
                if ($entity === null
                    || $this->destinations->authorizeFinalDestination($canonical, $entity) === null) {
                    return ApprovalResult::denied($submission);
                }

                return $this->commitLocked(
                    $submission,
                    $package,
                    null,
                    $canonical,
                    'trusted_'.$identity->initiatorType,
                );
            }, 3);
        } catch (ActivationPrerequisiteFailed) {
            return ApprovalResult::prerequisiteFailed(IntakeSubmission::find($submissionId));
        } catch (IncompleteActivationData) {
            return ApprovalResult::incompleteData(IntakeSubmission::find($submissionId));
        } catch (UniqueConstraintViolationException) {
            return ApprovalResult::alreadyHandled(IntakeSubmission::find($submissionId));
        } catch (InvalidAllocationInventory $e) {
            report($e);

            return ApprovalResult::operationalError(IntakeSubmission::find($submissionId));
        } catch (\Throwable $e) {
            report($e);

            return ApprovalResult::operationalError(IntakeSubmission::find($submissionId));
        }
    }

    private function commitLocked(
        IntakeSubmission $submission,
        ActivationPackage $package,
        ?int $supervisorId,
        ?User $actor,
        string $source,
    ): ApprovalResult {
        $this->gate->assertReady();
        // A request filed with a commercial selection is approved as
        // `commercial` and as nothing else, and only such a request may be:
        // until the 2026-10-31 review, `100gb` or `unlimited` chosen on one
        // activated it on the legacy package and dropped the frozen plan,
        // price and quote the requester was shown. Refused by name, under the
        // lock, before anything is written — whichever surface sent it.
        if ($package->contradicts($submission->payload)) {
            $this->audit->denied('starlink-intake', 'intake.activation.approval_denied', $actor, [
                'submission_id' => $submission->id,
                'supervisor_id' => $supervisorId,
                'reason' => 'package_contradicts_selection',
                'package' => $package->value,
            ]);

            return ApprovalResult::packageNotAccepted($submission);
        }
        $commercial = $package === ActivationPackage::Commercial
            ? $this->commercialSelection($submission)
            : null;
        $snapshot = ActivationSnapshot::fromSubmission($submission, $package, $this->validator);

        /*
         * Serial only. An old submission naming a UT — or a serial outside the
         * supported families — cannot be approved under V2; the same message
         * that covers any other unusable request covers it, and the requester
         * files again with the device's serial.
         */
        $serial = SerialNumber::tryFrom($snapshot->identifierValue);
        if ($serial === null) {
            throw new IncompleteActivationData;
        }

        /*
         * The decision table runs BEFORE the submission is marked approved.
         *
         * Every refusal here is recoverable — stock arrives, a running
         * activation finishes, a status changes — so the submission stays
         * `approval_pending` and the supervisor simply approves again later.
         * Marking it approved first would strand it: approved, jobless, and
         * invisible to every retry path. `forUpdate` because this answer is
         * about to be acted on: the matched or selected account row stays
         * locked until this transaction commits, which is what serialises two
         * approvals racing for the same serial or the same stock.
         */
        $resolution = $this->resolver->resolve(
            $serial,
            $snapshot->deviceType,
            $submission->classification_id,
            $submission->entity_id,
            forUpdate: true,
        );

        if (! $resolution->isUsable()) {
            $this->audit->denied('starlink-intake', 'intake.activation.approval_serial_refused', $actor, [
                'submission_id' => $submission->id,
                'outcome' => $resolution->outcome,
                'supervisor_id' => $supervisorId,
                'approval_source' => $source,
            ]);

            return ApprovalResult::serialRefused($submission->fresh(), $resolution);
        }

        $account = $resolution->account;

        /*
         * The account's device type is authoritative for Case A: the serial
         * names a physical device, and whatever the requester picked in a
         * dropdown cannot change what is sitting on the shelf. For Case C the
         * pool was filtered by the requested type, so the two already agree.
         */
        $deviceType = $account->device_type;
        if ($deviceType === null) {
            $this->audit->error('starlink-intake', 'intake.activation.inventory_invalid', null, [
                'submission_id' => $submission->id,
                'starlink_account_id' => $account->id,
            ]);
            throw new InvalidAllocationInventory;
        }

        try {
            AccountNumber::from($account->account_number, $deviceType);
        } catch (\InvalidArgumentException) {
            $this->audit->error('starlink-intake', 'intake.activation.inventory_invalid', null, [
                'submission_id' => $submission->id,
                'starlink_account_id' => $account->id,
            ]);
            throw new InvalidAllocationInventory;
        }

        $payload = is_array($submission->payload) ? $submission->payload : [];
        $payload['package'] = $package->value;
        $submission->forceFill([
            'package' => $package->value,
            'payload' => $payload,
            // M1FV requests filed during the temporary explicit-choice step
            // may have stored the sender's guess. Persist the now-confirmed
            // Mini type with approval so the request and activation job agree.
            'device_type' => $snapshot->deviceType->value,
            'approval_status' => IntakeSubmission::APPROVAL_APPROVED,
            'approved_by_supervisor_id' => $supervisorId,
            'approved_at' => now(),
        ])->save();

        /*
         * The request's Place, while it is still a live pair with its Entity.
         * A Place is optional metadata (owner, 2026-10-20): one retired since
         * the request was filed is left off the attempt — never written on as
         * a pair that stopped being one — and the audit row says so. The
         * request itself keeps what it was filed with.
         */
        $place = $this->destinations->usablePlaceOf(
            $submission->entity_id === null ? null : (int) $submission->entity_id,
            $submission->distribution_place_id === null ? null : (int) $submission->distribution_place_id,
        );
        $placeDropped = $submission->distribution_place_id !== null && $place === null;

        /*
         * Born bound and Pending. The job row IS the reservation: the unique
         * (starlink_account_id, active_slot) index holds the account, the
         * unique (identifier_value, active_slot) index holds the serial, and
         * the account row itself is not written — nothing final lands there
         * until Billing confirms success. `identifier_value` is stored
         * normalised so both uniques compare on one form.
         */
        $job = IntakeActivationJob::create([
            'submission_id' => $snapshot->submissionId,
            'attempt_number' => 1,
            'starlink_account_id' => $account->id,
            'classification_name_snapshot' => $snapshot->classificationName,
            'device_type' => $deviceType,
            'package' => $snapshot->package,
            'commercial_plan_id' => $commercial['plan_id'] ?? null,
            'commercial_plan_price_id' => $commercial['price_id'] ?? null,
            'commercial_price_quote_id' => $commercial['quote_id'] ?? null,
            'commercial_plan_name_snapshot' => $commercial['name_ar'] ?? null,
            'identifier_type' => 'serial',
            'identifier_value' => $serial->value,
            'customer_name' => $snapshot->customerName,
            'entity' => $snapshot->entity,
            'distribution_place' => $placeDropped ? null : $snapshot->distributionPlace,
            'status' => ActivationStatus::Pending,
            'classification_id' => $submission->classification_id,
            'entity_id' => $submission->entity_id,
            'distribution_place_id' => $place?->id,
        ]);

        $this->audit->success('starlink-intake', 'intake.activation.approval_committed', $actor, [
            'submission_id' => $submission->id,
            'activation_job_id' => $job->id,
            'starlink_account_id' => $account->id,
            'supervisor_id' => $supervisorId,
            'approval_source' => $source,
            'package' => $package->value,
            ...($commercial === null ? [] : ['commercial_plan_id' => $commercial['plan_id']]),
            'allocation' => $resolution->outcome,
            ...($placeDropped ? ['place_note' => ExistingAccountResolution::PLACE_NOT_SELECTABLE] : []),
        ]);

        return ApprovalResult::approved($submission->fresh(), $job->fresh());
    }

    /** @return array{plan_id:int,price_id:?int,quote_id?:int,name_ar:string}|null */
    private function commercialSelection(IntakeSubmission $submission): ?array
    {
        $selection = is_array($submission->payload) ? ($submission->payload['commercial_selection'] ?? null) : null;
        if (! is_array($selection)) {
            throw new IncompleteActivationData;
        }
        if (CustomerPlanSelection::isConfiguration($selection)) {
            return $this->configurationSelection($selection);
        }

        $planId = filter_var($selection['plan_id'] ?? null, FILTER_VALIDATE_INT);
        $priceId = filter_var($selection['price_id'] ?? null, FILTER_VALIDATE_INT);
        $price = $priceId === false || $priceId === null ? null : CommercialPlanPrice::query()->find((int) $priceId);
        $plan = $planId === false || $planId === null ? null : CommercialPlan::query()->find((int) $planId);

        // A data-block plan's price version is its BASE price; it is never a
        // whole price, so a fixed-shape selection on one is not the request
        // anybody was offered.
        if ($plan === null || $price === null || (int) $price->commercial_plan_id !== $plan->id
            || $plan->hasDataBlocks()
            || $price->currency !== 'USD'
            || $price->sell_price_minor !== (int) ($selection['sell_price_minor'] ?? -1)
            || $price->minor_unit_exponent !== (int) ($selection['minor_unit_exponent'] ?? -1)
            || ($selection['currency'] ?? null) !== 'USD'
            || trim((string) ($selection['plan_name_ar'] ?? '')) === '') {
            throw new IncompleteActivationData;
        }

        return ['plan_id' => $plan->id, 'price_id' => $price->id, 'name_ar' => (string) $selection['plan_name_ar']];
    }

    /**
     * A data-block selection approves only with the quote it was filed with,
     * and only while that quote still says what the request says: same plan,
     * same configuration, USD, the same final price and name. The quote is
     * immutable, so a mismatch means the request's payload is not the one
     * filed — refused, never repaired.
     *
     * @param  array<string,mixed>  $selection
     * @return array{plan_id:int,price_id:null,quote_id:int,name_ar:string}
     */
    private function configurationSelection(array $selection): array
    {
        $quoteId = filter_var($selection['quote_id'] ?? null, FILTER_VALIDATE_INT);
        $quote = $quoteId === false || $quoteId === null ? null : CommercialPriceQuote::query()->find((int) $quoteId);

        if ($quote === null || $quote->direction !== 'new_activation'
            || $quote->commercial_plan_id !== filter_var($selection['plan_id'] ?? null, FILTER_VALIDATE_INT)
            || $quote->commercial_plan_configuration_id !== filter_var($selection['configuration_id'] ?? null, FILTER_VALIDATE_INT)
            || $quote->currency !== 'USD' || ($selection['currency'] ?? null) !== 'USD'
            || $quote->minor_unit_exponent !== ($selection['minor_unit_exponent'] ?? null)
            || $quote->final_sell_price_minor !== ($selection['sell_price_minor'] ?? null)
            || $quote->name_snapshot !== ($selection['plan_name_ar'] ?? null)) {
            throw new IncompleteActivationData;
        }

        return ['plan_id' => $quote->commercial_plan_id, 'price_id' => null, 'quote_id' => $quote->id, 'name_ar' => $quote->name_snapshot];
    }

    private function failedResult(int $submissionId, int $supervisorId, string $kind): ApprovalResult
    {
        $submission = IntakeSubmission::find($submissionId);
        if ($submission === null) {
            return ApprovalResult::notFound();
        }
        $action = $kind === 'prerequisite'
            ? 'intake.activation.prerequisite_failed'
            : 'intake.activation.incomplete_data';
        $this->audit->error('starlink-intake', $action, null, [
            'submission_id' => $submissionId,
            'supervisor_id' => $supervisorId,
        ]);

        return $kind === 'prerequisite'
            ? ApprovalResult::prerequisiteFailed($submission)
            : ApprovalResult::incompleteData($submission);
    }

    private function auditOperationalFailure(int $submissionId, int $supervisorId, string $reason): void
    {
        try {
            $this->audit->error('starlink-intake', 'intake.activation.approval_failed', null, [
                'submission_id' => $submissionId,
                'supervisor_id' => $supervisorId,
                'reason' => $reason,
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
