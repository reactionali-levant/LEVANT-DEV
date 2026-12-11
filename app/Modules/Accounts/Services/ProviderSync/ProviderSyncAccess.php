<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderSync;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * Which accounts a person may sync, and which they may be told about.
 *
 * The seam the Central Account Access work replaces. Reconciliation runs over
 * the whole estate whatever this says; this decides only whether the result
 * may be WRITTEN to an account, and whether another account involved in a
 * conflict may be NAMED to the person asking.
 *
 * The implementation is the operations module's (`OperationsSyncAccess` over
 * `OperationsAuthorizer`): a holder of `starlink-operations.use` operates EVERY
 * account through the Extension, and may be TOLD about another account only
 * within their generic visibility. The reconciler never asks either question.
 */
interface ProviderSyncAccess
{
    public function mayOperate(User $actor): bool;

    public function mayOperateAccount(User $actor, StarlinkAccount $account): bool;

    /** May this person be shown the number of an account a conflict involves? */
    public function mayIdentify(User $actor, int $accountId): bool;
}
