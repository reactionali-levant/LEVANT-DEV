<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\InventoryDrift;

/**
 * Whether a trace is the inventory worker's own.
 *
 * Two pieces of evidence: the LEVANT user the worker is paired as, and the
 * provider-sync operation ids its ledger lists. With the user known, the
 * ACTOR decides — the worker's sync that its ledger forgot is still its own —
 * and an operation id the ledger claims but somebody else performed is NOT
 * the worker's: it is reported as that person's change, with an anomaly, so a
 * ledger entry can never turn a member of staff's write into the worker's.
 * With no user known, only the ledger's operation ids attribute anything.
 */
final readonly class HermesAttribution
{
    public const ANOMALY_FOREIGN_ACTOR = 'ledger_operation_id_under_another_actor';

    /** @param array<string,string> $operations lower-case operation id → ledger account number */
    public function __construct(
        public ?int $userId,
        private array $operations,
    ) {}

    /** @return array{0:bool,1:?string} whether it is the worker's, and an anomaly if the evidence disagrees */
    public function classify(?int $actorUserId, ?string $operationId): array
    {
        $listed = $operationId !== null && isset($this->operations[strtolower($operationId)]);

        if ($this->userId === null) {
            return [$listed, null];
        }
        if ($actorUserId === $this->userId) {
            return [true, null];
        }

        return [false, $listed ? self::ANOMALY_FOREIGN_ACTOR : null];
    }

    public function ledgerAccountFor(?string $operationId): ?string
    {
        return $operationId === null ? null : ($this->operations[strtolower($operationId)] ?? null);
    }
}
