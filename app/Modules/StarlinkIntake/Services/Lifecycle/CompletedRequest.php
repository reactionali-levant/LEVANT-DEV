<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\Lifecycle;

use App\Modules\Accounts\Models\ActivationDataEntryTask;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\StarlinkIntake\Models\IntakeSubmission;

/**
 * What a completion actually did, handed to the notifiers after the commit.
 *
 * The notifiers run outside the transaction and must not re-read the row to
 * find out what happened — a re-read races anybody editing the account in the
 * meantime, and the message would then describe a state the completion did not
 * produce. This carries the answer forward instead.
 *
 * `financialStatus` and `accountNote` are null when the operator skipped them,
 * which is the distinction the Data Entry message needs: a field nobody touched
 * has no business appearing in a list of what changed.
 */
final readonly class CompletedRequest
{
    public function __construct(
        public IntakeSubmission $submission,
        public ?StarlinkAccount $account,
        /**
         * Null when no account effect was applied.
         *
         * Two ways to get there and both are ordinary: the operator chose
         * `not_done`, so the operation did not happen; or the request type has
         * no lifecycle effect at all, like a fault or a plan change. The request
         * still closed and the requester is told — the completion simply
         * wrote nothing to an account. A manual plan change may still carry a
         * task, explicitly sourced from the completion rather than an account
         * write; its dedicated notifier runs after that transaction commits.
         */
        public ?RequestLifecycleEffect $effect,
        public ?ActivationDataEntryTask $task,
        public ?string $financialStatus,
        public ?string $accountNote,
        /** The status actually committed: `done` or `not_done`. */
        public string $status = IntakeSubmission::STATUS_DONE,
    ) {}
}
