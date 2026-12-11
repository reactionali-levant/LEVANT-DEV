<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services;

use App\Modules\StarlinkIntake\Models\IntakeActivationJob;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;
use App\Modules\StarlinkIntake\Models\IntakeSubmissionConversion;

final readonly class ApprovalResult
{
    private function __construct(
        public string $status,
        public ?IntakeSubmission $submission = null,
        public ?IntakeActivationJob $activationJob = null,
        public ?SerialResolution $resolution = null,
        /** Set when the decision was on an Operator's conversion rather than a filed request. */
        public ?IntakeSubmissionConversion $conversion = null,
    ) {}

    public static function approved(IntakeSubmission $submission, ?IntakeActivationJob $job = null): self
    {
        return new self('approved', $submission, $job);
    }

    /**
     * The Supervisor approved an Operator's conversion: the request is its new
     * type and actionable. Still `approved` — every surface that treats an
     * approval as an approval keeps doing so — with the conversion alongside,
     * so the wording can say it was a TYPE CHANGE that was approved.
     */
    public static function conversionApproved(IntakeSubmission $submission, IntakeSubmissionConversion $conversion): self
    {
        return new self('approved', $submission, conversion: $conversion);
    }

    /**
     * The Supervisor rejected an Operator's conversion. NOT `rejected`: the
     * request was not refused — it is back to its previous type, pending and
     * with the Operators — so nothing that follows a rejected request (the
     * requester's message, the reason prompt) may follow this.
     */
    public static function conversionRejected(IntakeSubmission $submission, IntakeSubmissionConversion $conversion): self
    {
        return new self('conversion_rejected', $submission, conversion: $conversion);
    }

    public static function prerequisiteFailed(IntakeSubmission $submission): self
    {
        return new self('prerequisite_failed', $submission);
    }

    public static function incompleteData(IntakeSubmission $submission): self
    {
        return new self('incomplete_data', $submission);
    }

    public static function operationalError(?IntakeSubmission $submission = null): self
    {
        return new self('operational_error', $submission);
    }

    public static function rejected(IntakeSubmission $submission): self
    {
        return new self('rejected', $submission);
    }

    public static function alreadyHandled(?IntakeSubmission $submission = null): self
    {
        return new self('already_handled', $submission);
    }

    public static function denied(?IntakeSubmission $submission = null): self
    {
        return new self('denied', $submission);
    }

    /**
     * The card this decision came from was drawn for an earlier revision of
     * the request — it was converted since. Nothing was changed, and it is
     * deliberately not `denied`: the Supervisor may well be entitled to decide
     * the request, just not from that card.
     */
    public static function stale(IntakeSubmission $submission): self
    {
        return new self('stale', $submission);
    }

    /**
     * A package-selecting request (New Activation) reached an approval that
     * carries no package — or, with the activation workflow on, the generic
     * path that would mark it approved without binding a serial or stock.
     * Approving it IS choosing the package; nothing was changed.
     */
    public static function packageRequired(IntakeSubmission $submission): self
    {
        return new self('package_required', $submission);
    }

    /**
     * A package was offered for a request whose approval has none to choose —
     * or one that contradicts the request: a legacy package on a request with
     * a commercial selection, or `commercial` on one without.
     */
    public static function packageNotAccepted(IntakeSubmission $submission): self
    {
        return new self('package_not_accepted', $submission);
    }

    public static function notFound(): self
    {
        return new self('not_found');
    }

    /**
     * The serial decision table said no.
     *
     * The submission is deliberately left `approval_pending`: every one of
     * these refusals can resolve itself — stock arrives, a running activation
     * finishes, a status changes — and the supervisor should be able to press
     * approve again rather than re-file the request. The resolution rides
     * along so the surface can word the refusal (and gate the notes) without
     * re-deriving it.
     */
    public static function serialRefused(IntakeSubmission $submission, SerialResolution $resolution): self
    {
        $status = match ($resolution->outcome) {
            SerialResolution::REFUSED_STATUS => 'serial_not_eligible',
            SerialResolution::REFUSED_FOREIGN => 'serial_foreign',
            SerialResolution::REFUSED_DUPLICATE => 'serial_duplicate',
            SerialResolution::REFUSED_IN_FLIGHT => 'serial_in_flight',
            SerialResolution::NO_STOCK => 'no_stock',
            default => 'operational_error',
        };

        return new self($status, $submission, resolution: $resolution);
    }
}
