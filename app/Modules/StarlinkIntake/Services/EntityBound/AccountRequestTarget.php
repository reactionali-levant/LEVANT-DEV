<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\EntityBound;

use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * An existing account, and the destination it already carries.
 *
 * The existing-account request types — stop, temporary stop, reactivate, fault,
 * password, plan change — do not choose a destination. The account was placed
 * somewhere when it was activated, and that placement is stored on the row: a
 * Classification, an Entity and, where one was recorded, a Distribution Place.
 * Asking an operator to pick them again would be asking them to re-state a fact
 * the database already holds, and would give them the opportunity to state it
 * wrongly.
 *
 * So the account number is the destination selector, and this object is the
 * answer: the row, plus the destination read off it and authorised against the
 * person asking.
 *
 * Only ever constructed by
 * `RequestDestinationService::resolveExistingAccount()`, after the actor has
 * been checked against the account's own Entity — the authority. The account's
 * Place rides along as metadata when it is still actively assigned to that
 * Entity, and is left off when it is absent or retired; it never decides
 * whether the account is the actor's (owner, 2026-10-20). Holding one means the
 * check passed *at the moment it was made*, which is why the service is asked
 * again immediately before the write.
 */
final readonly class AccountRequestTarget
{
    public function __construct(
        public StarlinkAccount $account,
        public RequestDestination $destination,
    ) {}

    /**
     * The columns a submission persists for this request.
     *
     * The hierarchy ids come from the destination, which was built from the
     * account's own columns — read explicitly, never derived from one another.
     * In particular the Entity is not inferred from the Place: a Place may
     * serve several Entities, and the account already says which one it
     * belongs to.
     *
     * @return array{classification_id:int,entity_id:int,distribution_place_id:?int}
     */
    public function columns(): array
    {
        return $this->destination->columns();
    }

    /** The canonical operational number, as stored. */
    public function accountNumber(): string
    {
        return (string) $this->account->account_number;
    }

    public function accountId(): int
    {
        return (int) $this->account->getKey();
    }
}
