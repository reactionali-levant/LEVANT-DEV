<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\ValueObjects\PublicCode;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Giving a row a public code, race-safely.
 *
 * Extracted because Entities now need codes for the Telegram request flow and
 * Distribution Places already had them. The two tables are different; the
 * *policy* is not, and it is the policy that is easy to get subtly wrong:
 *
 *   - the database unique index is the authority, never the pre-check — two
 *     connections can both find a candidate free and both try to store it
 *   - a `whereNull` guard on the UPDATE, so a connection that lost the race
 *     adopts the winner's code instead of overwriting it
 *   - a bounded number of attempts, because an unbounded retry loop holding a
 *     row lock is how a collision becomes an outage
 *   - a non-null but malformed existing code is a conflict a human must see,
 *     not something to quietly replace — overwriting destroys the evidence of
 *     however it got there
 *
 * A second copy of that reasoning is a second thing to keep in step, and the
 * copy is always the one that drifts.
 *
 * `PublicCode` remains the sole authority on the *format*. This owns
 * uniqueness against one table.
 */
final readonly class PublicCodeAssigner
{
    /**
     * Attempts before a generation is declared failed.
     *
     * Six characters over a 32-letter alphabet is about 1.07 billion codes. At
     * a million rows — orders of magnitude beyond anything this system holds —
     * a single draw collides with probability under 0.1%, so five consecutive
     * collisions is not bad luck. It means the table is far larger than the
     * format supports, or something is wrong, and the right answer is a clear
     * failure rather than a loop.
     */
    public const MAX_ATTEMPTS = 5;

    public const ERR_EXHAUSTED = 'public_code_collision_exhausted';

    public const ERR_INVALID_PRESENT = 'public_code_invalid_present';

    /** @var Closure():string */
    private Closure $generator;

    /**
     * @param  (Closure():string)|null  $generator  overridden only by tests that
     *                                              need a deterministic or a
     *                                              deliberately colliding draw
     */
    public function __construct(?Closure $generator = null)
    {
        $this->generator = $generator ?? static fn (): string => PublicCode::generate();
    }

    /**
     * Assigns a code to one persisted row and returns it.
     *
     * Idempotent: a row already carrying a valid code keeps it.
     *
     * Must be called inside the caller's transaction when the row was created
     * in that same transaction, so a failure here takes the row with it.
     *
     * @param  class-string<Model>  $modelClass
     *
     * @throws RuntimeException on an invalid existing code or exhausted attempts
     */
    public function assign(Model $row, string $modelClass, string $column = 'public_code'): string
    {
        $existing = $row->getAttribute($column);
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
                // index this statement can violate is the code's, so a
                // constraint failure means "taken" and never something else.
                $affected = $modelClass::query()
                    ->whereKey($row->getKey())
                    ->whereNull($column)
                    ->update([$column => $candidate]);
            } catch (QueryException $e) {
                if (! $this->isUniqueViolation($e)) {
                    throw $e;
                }

                continue;
            }

            if ($affected === 1) {
                $row->setAttribute($column, $candidate);
                $row->syncOriginalAttribute($column);

                return $candidate;
            }

            // Somebody won the race between our read and our write. Whatever
            // they stored is now the answer.
            $current = $modelClass::query()->whereKey($row->getKey())->value($column);
            if (PublicCode::isValid($current)) {
                $row->setAttribute($column, $current);
                $row->syncOriginalAttribute($column);

                return (string) $current;
            }

            throw new RuntimeException(self::ERR_INVALID_PRESENT);
        }

        throw new RuntimeException(self::ERR_EXHAUSTED);
    }

    /**
     * Whether a query failure was a uniqueness violation rather than anything
     * else. Checked by SQLSTATE, which both drivers report the same way.
     */
    public function isUniqueViolation(QueryException $e): bool
    {
        return ($e->errorInfo[0] ?? null) === '23000'
            || str_contains(mb_strtolower($e->getMessage()), 'unique');
    }
}
