<?php

declare(strict_types=1);

namespace App\Modules\StarlinkHelper\Services\Operations;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\ProviderSync\ProviderSyncAccess;

/**
 * Direct sync's access answer: the Extension rule, from `OperationsAuthorizer`.
 *
 * A holder of `starlink-operations.use` may sync EVERY account through the
 * Extension, whatever their website scope — the rule is decided in
 * `OperationsAuthorizer` and only read here. What they may be TOLD about
 * another account in a conflict is still their generic visibility
 * (`OperationsAuthorizer::canSee()`), so operating an account never discloses
 * a neighbour's number.
 */
final readonly class OperationsSyncAccess implements ProviderSyncAccess
{
    public function __construct(private OperationsAuthorizer $authorizer) {}

    public function mayOperate(User $actor): bool
    {
        return $this->authorizer->mayOperate($actor);
    }

    public function mayOperateAccount(User $actor, StarlinkAccount $account): bool
    {
        return $this->authorizer->mayOperateAccount($actor, $account);
    }

    public function mayIdentify(User $actor, int $accountId): bool
    {
        return $this->authorizer->canSee($actor, $accountId);
    }
}
