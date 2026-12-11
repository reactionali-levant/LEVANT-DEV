<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\Entity;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Platform\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * The one place an Entity public code is generated, assigned, reported on and
 * resolved.
 *
 * Entities need codes because the Telegram request flow may have to ask which
 * Entity a request is for, and it may not use the name to do it: a
 * classification, an entity and a distribution place are the company's
 * operational structure, and Telegram is somebody else's servers.
 *
 * ## Resolution is identification, not authorisation
 *
 * `resolve()` answers "which Entity is this code?" and nothing else. Holding a
 * valid code confers no right to see the Entity, submit against it, or learn
 * that it exists. Every caller must still check the actor's identity, their
 * current assignments, the Entity's active state and the relevant permission —
 * after resolution, on the server, exactly as it would if the caller had
 * supplied a database id. The code is a name, and names are public.
 *
 * That sentence is the reason an out-of-scope code and an unknown code must
 * produce the *same* reply. Anything else is an existence oracle: a person
 * could hold a code they are not entitled to and learn, from the difference in
 * wording, that it belongs to somebody.
 *
 * The mechanics of a race-safe assignment live in `PublicCodeAssigner`, shared
 * with the Distribution Place service. `PublicCode` owns the format. This owns
 * uniqueness against `entities`.
 */
final readonly class EntityPublicCodeService
{
    public function __construct(
        private AuditLogger $audit,
        private PublicCodeAssigner $assigner,
    ) {}

    /**
     * Gives a persisted Entity its code, and returns it.
     *
     * Idempotent. Must be called inside the caller's transaction when the
     * Entity was created in that same transaction.
     */
    public function assign(Entity $entity): string
    {
        return $this->assigner->assign($entity, Entity::class);
    }

    /**
     * Records that a code was assigned. Ids only — the code itself is not
     * written to the audit trail, because the row it names is already
     * identified in the same record and spreading a printable identifier into a
     * second store buys nothing.
     */
    public function auditAssignment(?User $actor, Entity $entity): void
    {
        $this->audit->success('accounts', 'entity.public_code.assigned', $actor, [
            'entity_id' => (int) $entity->getKey(),
        ]);
    }

    /**
     * The Entity a raw code names, or null.
     *
     * Null for anything that is not a code, and null for a code nobody holds —
     * deliberately the same answer, so a caller cannot tell "malformed" from
     * "unassigned" and start probing the space.
     *
     * Returns the record whatever its state. An inactive Entity still *is* the
     * Entity that code names, and hiding it here would move an authorisation
     * decision into a lookup. The caller decides whether it may be used.
     */
    public function resolve(?string $rawCode): ?Entity
    {
        $normalised = PublicCode::normalize($rawCode);
        if ($normalised === null) {
            return null;
        }

        // Two rows holding one code resolve to neither. The column is unique,
        // so the schema forbids it — and `first()` would otherwise choose a
        // branch on somebody's behalf if that index were ever relaxed. The same
        // rule as `DistributionPlacePublicCodeService::resolve()`.
        $matches = Entity::query()->where('public_code', $normalised)->limit(2)->get();
        if ($matches->count() !== 1) {
            return null;
        }

        $entity = $matches->first();

        // The stored value is re-checked against the canonical pattern: a row
        // whose code was written by something other than this service is not
        // trusted merely because it matched.
        return PublicCode::isValid($entity->public_code) ? $entity : null;
    }

    /**
     * What is missing, without changing anything.
     *
     * @return array{total:int,with_code:int,missing:int,invalid:int,active_missing:int}
     */
    public function report(): array
    {
        $rows = Entity::query()->select(['id', 'public_code', 'is_active'])->get();

        $missing = $rows->filter(fn (Entity $e): bool => $e->public_code === null || trim((string) $e->public_code) === '');
        $invalid = $rows->filter(
            fn (Entity $e): bool => $e->public_code !== null
                && trim((string) $e->public_code) !== ''
                && ! PublicCode::isValid($e->public_code),
        );

        return [
            'total' => $rows->count(),
            'with_code' => $rows->count() - $missing->count(),
            'missing' => $missing->count(),
            'invalid' => $invalid->count(),
            // The number that decides whether the request flow can work: an
            // inactive Entity is never offered, so its missing code is not
            // blocking.
            'active_missing' => $missing->filter(fn (Entity $e): bool => (bool) $e->is_active)->count(),
        ];
    }

    /**
     * Gives every Entity without a code one.
     *
     * Dry unless `$apply`. Idempotent: an Entity that already has a valid code
     * is skipped, so a second run changes nothing.
     *
     * A row carrying a malformed code is counted and left alone rather than
     * repaired — that is a conflict somebody has to look at, and overwriting it
     * would destroy the evidence.
     *
     * @return array{applied:bool,candidates:int,assigned:int,invalid:int}
     */
    public function backfill(bool $apply, ?User $actor = null): array
    {
        $before = $this->report();

        if (! $apply) {
            return [
                'applied' => false,
                'candidates' => $before['missing'],
                'assigned' => 0,
                'invalid' => $before['invalid'],
            ];
        }

        $assigned = 0;

        Entity::query()->whereNull('public_code')->orderBy('id')->chunkById(200, function ($chunk) use (&$assigned, $actor): void {
            foreach ($chunk as $entity) {
                // One transaction per row. A collision on one Entity must not
                // roll back the codes already assigned to the others.
                DB::transaction(function () use ($entity, $actor, &$assigned): void {
                    $this->assign($entity);
                    $this->auditAssignment($actor, $entity);
                    $assigned++;
                });
            }
        });

        return [
            'applied' => true,
            'candidates' => $before['missing'],
            'assigned' => $assigned,
            'invalid' => $before['invalid'],
        ];
    }
}
