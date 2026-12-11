<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ExcelSync;

use RuntimeException;

/**
 * One workbook row refused, thrown from inside the row's transaction.
 *
 * Thrown rather than returned for exactly one property: the rollback. Several
 * refusals — a pool rule, an identifier conflict — are only discoverable after
 * the ordinary columns were already written, and returning a result from inside
 * `DB::transaction` would commit that half-replaced account. The throw takes
 * the row's every write back with it; the caller turns the reason into the
 * per-row failure the workbook shows.
 *
 * `$auditAccountId` carries the account id when the refusal is an
 * AUTHORIZATION one — outside scope, or a permission the actor does not hold.
 * Those are audited OUTSIDE the transaction, because an audit row written
 * inside would roll back with the rest.
 *
 * Only authorization refusals are audited. A data refusal — a bad date, an
 * identifier somebody else holds — is the operator's own row to fix and is
 * already in front of them; writing an audit row per malformed cell would bury
 * the denials that matter in the ones that do not.
 */
final class ExcelSyncRowRefused extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?int $auditAccountId = null,
    ) {
        parent::__construct($reason);
    }
}
