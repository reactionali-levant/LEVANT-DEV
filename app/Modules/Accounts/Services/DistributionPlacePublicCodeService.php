<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Models\User;
use App\Modules\Accounts\Models\DistributionPlace;
use App\Modules\Accounts\ValueObjects\PublicCode;
use App\Platform\Audit\AuditLogger;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * The one place a Distribution Place public code is generated, assigned,
 * reported on and resolved.
 *
 * Nothing else may invent a code. A controller that called `random_int` itself
 * would be a second implementation of the format, the collision policy and the
 * uniqueness guarantee, and the second one is always the one that drifts.
 *
 * ## Resolution is identification, not authorisation
 *
 * `resolve()` answers "which Distribution Place is this code?" and nothing else.
 * Holding a valid code confers no right to see the record, submit against it,
 * or learn that it exists. Every caller must still check the actor's identity,
 * its Entity assignment, the place's Entity, classification consistency, the
 * active state and the relevant request permission — after resolution, on the
 * server, exactly as it would if the caller had supplied a database id. The
 * code is a name, and names are public.
 *
 * ## Uniqueness
 *
 * The database unique index is the authority, not the pre-check. Every write
 * path here tolerates losing a race and retries, because two requests can both
 * find a candidate free and then both try to store it.
 */
final class DistributionPlacePublicCodeService
{
    /**
     * Attempts before a generation is declared failed.
     *
     * Six characters over a 32-letter alphabet is about 1.07 billion codes. At
     * a million places — three orders of magnitude beyond anything this system
     * will hold — a single draw collides with probability under 0.1%, so five
     * consecutive collisions is not bad luck. It means the table is far larger
     * than the format supports, or something is wrong. Either way the right
     * answer is a clear failure, not an unbounded loop holding a row lock.
     */
    public const MAX_ATTEMPTS = 5;

    public const ERR_EXHAUSTED = 'public_code_collision_exhausted';

    public const ERR_INVALID_PRESENT = 'public_code_invalid_present';

    /** @var Closure():string */
    private readonly Closure $generator;

    /**
     * @param  (Closure():string)|null  $generator  overridden only by tests that
     *                                              need a deterministic or a
     *                                              deliberately colliding draw
     */
    public function __construct(
        private readonly AuditLogger $audit,
        ?Closure $generator = null,
    ) {
        $this->generator = $generator ?? static fn (): string => PublicCode::generate();
    }

    // -----------------------------------------------------------------------
    // Assignment
    // -----------------------------------------------------------------------

    /**
     * Gives a persisted place its code, and returns it.
     *
     * Idempotent: a place that already carries a valid code keeps it and the
     * existing value is returned. A place carrying a *non-null but invalid*
     * code is refused rather than quietly overwritten — that is a conflict a
     * human has to see, and replacing it would destroy the evidence of however
     * it got there.
     *
     * Must be called inside the caller's transaction when the place was created
     * in that same transaction, so a failure here takes the place with it.
     *
     * @throws RuntimeException on an invalid existing code or exhausted attempts
     */
    public function assign(DistributionPlace $place): string
    {
        $existing = $place->public_code;
        if (PublicCode::isValid($existing)) {
            return (string) $existing;
        }
        if ($existing !== null && trim((string) $existing) !== '') {
            throw new RuntimeException(self::ERR_INVALID_PRESENT);
        }

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $candidate = ($this->generator)();

            try {
                // A targeted UPDATE writing exactly one column. That is what
                // makes the catch below safe to interpret: the only unique
                // index this statement can violate is the public code's, so a
                // constraint failure means "taken", never something else.
                //
                // `whereNull` is the concurrency guard. If another connection
                // assigned a code between our read and this write, zero rows
                // change and we adopt theirs instead of overwriting it.
                $affected = DistributionPlace::query()
                    ->whereKey($place->getKey())
                    ->whereNull('public_code')
                    ->update(['public_code' => $candidate]);
            } catch (QueryException $e) {
                if (! $this->isUniqueViolation($e)) {
                    throw $e;
                }

                continue;
            }

            if ($affected === 1) {
                $place->setAttribute('public_code', $candidate);
                $place->syncOriginalAttribute('public_code');

                return $candidate;
            }

            // Somebody won the race. Whatever they stored is now the answer.
            $current = DistributionPlace::query()->whereKey($place->getKey())->value('public_code');
            if (PublicCode::isValid($current)) {
                $place->setAttribute('public_code', $current);
                $place->syncOriginalAttribute('public_code');

                return (string) $current;
            }

            throw new RuntimeException(self::ERR_INVALID_PRESENT);
        }

        throw new RuntimeException(self::ERR_EXHAUSTED);
    }

    /**
     * Records that a code was assigned during ordinary creation.
     *
     * Ids only. The code itself is not written to the audit trail: it is a low
     * sensitivity identifier, but the record it names is already identified by
     * its id in the same row, so the code adds nothing an operator reading the
     * trail needs and would spread a printable identifier into a second store.
     * The place's own row remains the one source of its code.
     */
    public function auditAssignment(User $actor, DistributionPlace $place): void
    {
        $this->audit->success('accounts', 'place.public_code.assigned', $actor, [
            'distribution_place_id' => (int) $place->getKey(),
        ]);
    }

    // -----------------------------------------------------------------------
    // Resolution
    // -----------------------------------------------------------------------

    /**
     * The Distribution Place a raw code names, or null.
     *
     * Null for anything that is not a code, and null for a code nobody holds —
     * deliberately the same answer, so a caller cannot tell "malformed" from
     * "unassigned" and start probing the space.
     *
     * The stored value is re-checked against the canonical pattern after the
     * lookup. MySQL's default collation is case-insensitive, so `7km4qx` would
     * otherwise match a row whose stored value is lowercase — a value that
     * should not exist, that the verifier reports, and that must not silently
     * start resolving as though it were canonical.
     *
     * A code held by more than one row resolves to nothing at all. The column
     * carries a unique index, so this is a state the schema forbids — and it is
     * checked anyway, because `first()` would otherwise pick one of two places
     * and file somebody's request against whichever the optimiser returned.
     * Refusing an ambiguous code was what the estate-wide readiness gate bought
     * for the whole estate at once; it is bought here, per lookup, for exactly
     * the code in hand.
     *
     * **This grants nothing.** See the class docblock.
     */
    public function resolve(?string $rawCode): ?DistributionPlace
    {
        $normalized = PublicCode::normalize($rawCode);
        if ($normalized === null) {
            return null;
        }

        $matches = DistributionPlace::query()->where('public_code', $normalized)->limit(2)->get();
        if ($matches->count() !== 1) {
            return null;
        }

        $place = $matches->first();

        return $place->public_code === $normalized ? $place : null;
    }

    // -----------------------------------------------------------------------
    // Reporting
    // -----------------------------------------------------------------------

    /**
     * The state of the estate, in counts and ids.
     *
     * No name, no entity, no classification, no Telegram or customer data. An
     * operator repairing identifiers needs to know which rows and why, and the
     * report is written where names would be a liability.
     *
     * @return array{
     *   total:int, with_code:int, valid:int,
     *   active_missing:list<int>, inactive_missing:list<int>,
     *   invalid:list<array{id:int,reason:string}>,
     *   duplicates:list<array{code:string,ids:list<int>}>,
     *   migration_pending?:bool, ready:bool
     * }
     */
    public function report(): array
    {
        // Run before the migration — which a deployment script can easily do,
        // by ordering its preflights wrongly — this would otherwise die with
        // "Unknown column 'public_code'" and a stack trace. It still fails, and
        // it should, but it fails saying what is actually wrong.
        if (! Schema::hasColumn('distribution_places', 'public_code')) {
            return [
                'total' => DistributionPlace::query()->count(),
                'with_code' => 0,
                'valid' => 0,
                'active_missing' => [],
                'inactive_missing' => [],
                'invalid' => [],
                'duplicates' => [],
                'migration_pending' => true,
                'ready' => false,
            ];
        }

        $rows = DistributionPlace::query()
            ->orderBy('id')
            ->get(['id', 'is_active', 'public_code']);

        $activeMissing = [];
        $inactiveMissing = [];
        $invalid = [];
        $byCode = [];
        $valid = 0;
        $withCode = 0;

        foreach ($rows as $row) {
            $id = (int) $row->id;
            $code = $row->public_code;

            if ($code === null || $code === '') {
                if ((bool) $row->is_active) {
                    $activeMissing[] = $id;
                } else {
                    $inactiveMissing[] = $id;
                }

                continue;
            }

            $withCode++;
            $reason = $this->invalidReason($code);
            if ($reason !== null) {
                $invalid[] = ['id' => $id, 'reason' => $reason];

                continue;
            }

            $valid++;
            // Grouped on the canonical value. A duplicate that differs only by
            // case is already reported as invalid above, so this bucket holds
            // genuine collisions only.
            $byCode[$code][] = $id;
        }

        $duplicates = [];
        foreach ($byCode as $code => $ids) {
            if (count($ids) > 1) {
                $duplicates[] = ['code' => (string) $code, 'ids' => $ids];
            }
        }

        return [
            'total' => $rows->count(),
            'with_code' => $withCode,
            'valid' => $valid,
            'active_missing' => $activeMissing,
            'inactive_missing' => $inactiveMissing,
            'invalid' => $invalid,
            'duplicates' => $duplicates,
            'migration_pending' => false,
            // Phase 6 readiness, stated once and read by both the report and
            // the verifier so they can never disagree.
            'ready' => $activeMissing === [] && $invalid === [] && $duplicates === [],
        ];
    }

    /**
     * Why a stored value is not a canonical code, or null when it is.
     *
     * Machine-readable and specific, because "invalid" alone does not tell an
     * operator whether the row was hand-edited, imported, or lower-cased by a
     * migration somebody wrote in a hurry.
     */
    public function invalidReason(string $code): ?string
    {
        if (PublicCode::isValid($code)) {
            return null;
        }
        if (trim($code) !== $code) {
            return 'surrounding_whitespace';
        }
        if (preg_match('/\s/', $code) === 1) {
            return 'internal_whitespace';
        }
        if (strlen($code) !== PublicCode::LENGTH) {
            return 'wrong_length';
        }
        if (strtoupper($code) !== $code) {
            return 'lowercase';
        }
        if (preg_match('/[IO01]/', $code) === 1) {
            return 'ambiguous_character';
        }

        return 'invalid_character';
    }

    // -----------------------------------------------------------------------
    // Backfill
    // -----------------------------------------------------------------------

    /**
     * Gives every code-less place a code.
     *
     * Dry-run by default: `$apply = false` reads, counts and returns, and
     * writes nothing at all — not a row, not an audit event.
     *
     * Refuses to run when the estate already contains an invalid or duplicated
     * non-null code. Those are conflicts somebody has to resolve, and a
     * backfill that quietly filled in around them would leave the operator
     * believing the estate was healthy because the command said "done".
     *
     * Idempotent. Only rows whose code is null are touched, so a second run
     * changes nothing and a valid existing code is never replaced. Inactive
     * places are included: a place that is reactivated later must not need a
     * second backfill, and its code must never have belonged to anything else.
     *
     * Each row is its own transaction, so an interrupted run leaves the rows it
     * finished with their codes and the rest untouched. Re-running completes it.
     *
     * @return array{
     *   applied:bool, candidates:int, assigned:int, skipped:int,
     *   blocked:bool, report:array<string,mixed>, ids:list<int>
     * }
     */
    public function backfill(bool $apply, ?User $actor = null): array
    {
        $report = $this->report();
        $blocked = ($report['migration_pending'] ?? false)
            || $report['invalid'] !== []
            || $report['duplicates'] !== [];

        $candidates = ($report['migration_pending'] ?? false) ? [] : DistributionPlace::query()
            ->whereNull('public_code')
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($blocked || ! $apply) {
            return [
                'applied' => false,
                'candidates' => count($candidates),
                'assigned' => 0,
                'skipped' => 0,
                'blocked' => $blocked,
                'report' => $report,
                'ids' => [],
            ];
        }

        $assigned = [];
        $skipped = 0;

        foreach ($candidates as $id) {
            $result = DB::transaction(function () use ($id): bool {
                // Re-read under the lock. Another run, or an ordinary creation,
                // may have given this row a code since the id list was built.
                $place = DistributionPlace::query()->whereKey($id)->lockForUpdate()->first();
                if ($place === null || $place->public_code !== null) {
                    return false;
                }
                $this->assign($place);

                return true;
            }, 3);

            if ($result) {
                $assigned[] = $id;
            } else {
                $skipped++;
            }
        }

        if ($assigned !== []) {
            $this->audit->success('accounts', 'place.public_codes.backfilled', $actor, [
                'assigned' => count($assigned),
                'skipped' => $skipped,
                // Ids, capped. A full estate would put thousands of integers in
                // one metadata blob; the count is the operational fact and the
                // sample is enough to spot-check. No code is recorded.
                'distribution_place_ids' => array_slice($assigned, 0, 200),
                'ids_truncated' => max(0, count($assigned) - 200),
            ]);
        }

        return [
            'applied' => true,
            'candidates' => count($candidates),
            'assigned' => count($assigned),
            'skipped' => $skipped,
            'blocked' => false,
            'report' => $this->report(),
            'ids' => $assigned,
        ];
    }

    /**
     * Whether a query failure was a unique-constraint violation.
     *
     * SQLSTATE 23000 on MySQL and on SQLite through PDO, 23505 on PostgreSQL.
     * Checked by state rather than message so it does not depend on the
     * server's language settings.
     */
    private function isUniqueViolation(QueryException $e): bool
    {
        return in_array((string) $e->getCode(), ['23000', '23505'], true);
    }
}
