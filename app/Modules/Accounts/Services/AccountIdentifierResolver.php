<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use Illuminate\Database\Eloquent\Builder;

/**
 * Resolves one user-supplied identifier — account number, Serial, UT, KIT or
 * ACC — to the canonical account row, inside a base query the caller has
 * already scoped.
 *
 * ## Scope before match, always
 *
 * The base query IS the authorisation boundary: rows outside it participate
 * in neither matching nor ambiguity, so a foreign row that happens to share a
 * spelling with an in-scope identifier can neither be found nor turn a valid
 * lookup into a refusal. Reads pass `AccountScopeResolver::apply()` output
 * (the view authority); the intake submission path bounds the query to
 * `RequestDestinationService::authorizedEntitiesFor()` (the submission
 * authority) — this class holds no authority of its own and adds none.
 *
 * ## Exact matching only
 *
 * Generalised from the lookup bot's `AccountSearchService::EXACT_COLUMNS`
 * doctrine: no `%input%` search — a substring search over identifiers turns
 * any surface that uses it into an enumeration oracle. `LOWER(col) = ?`
 * matches the way MySQL's CI collation already compares while staying
 * portable to the case-sensitive SQLite test driver; the estate is a few
 * thousand rows and the lookup bot already accepted the same index trade.
 *
 * Per-column duplicates are impossible — all five columns carry unique
 * indexes — so ambiguity is only ever CROSS-column, and it fails closed.
 */
final class AccountIdentifierResolver
{
    /**
     * The resolvable columns, in the priority order `matchedBy` reports when
     * one account matches through more than one of them.
     */
    public const COLUMNS = ['account_number', 'serial_number', 'ut_number', 'kit_number', 'acc_number'];

    /** Longer than any identifier the estate has ever issued. */
    private const MAX_LENGTH = 64;

    /**
     * @param  Builder<StarlinkAccount>  $base  an ALREADY-SCOPED query; it is
     *                                          cloned, never mutated
     */
    public function resolve(Builder $base, string $raw): AccountIdentifierResolution
    {
        $input = $this->normalize($raw);
        if ($input === '' || strlen($input) > self::MAX_LENGTH || preg_match('/\s/u', $input) === 1) {
            return AccountIdentifierResolution::notMatched();
        }

        $candidates = $this->candidates($input);

        $accounts = (clone $base)
            ->where(function (Builder $query) use ($candidates): void {
                foreach ($candidates as $column => $values) {
                    foreach ($values as $value) {
                        $query->orWhereRaw('LOWER('.$column.') = ?', [mb_strtolower($value)]);
                    }
                }
            })
            // 2 proves ambiguity; 3 is cheap headroom for the log.
            ->limit(3)
            ->get()
            ->unique(fn (StarlinkAccount $account) => $account->getKey())
            ->values();

        if ($accounts->isEmpty()) {
            return AccountIdentifierResolution::notMatched();
        }
        if ($accounts->count() > 1) {
            return AccountIdentifierResolution::ambiguous();
        }

        /** @var StarlinkAccount $account */
        $account = $accounts->first();

        return AccountIdentifierResolution::matched($account, $this->matchedColumn($account, $candidates));
    }

    /**
     * The candidate string(s) each column is asked about. A column with no
     * plausible form for this input is skipped entirely.
     *
     * @return array<string,list<string>>
     */
    private function candidates(string $input): array
    {
        $candidates = [];

        // The account-number grammar (`AccountNumber`): digits, or M+digits,
        // ≤32. Skipping the column otherwise avoids asking it about strings
        // that cannot possibly be one.
        $upper = strtoupper($input);
        if (strlen($upper) <= 32 && preg_match('/^(?:\d+|M\d+)$/', $upper) === 1) {
            $candidates['account_number'] = [$upper];
        }

        // The lookup form — trim + uppercase, no grammar veto, because rows
        // predating the serial grammar must still be findable.
        $candidates['serial_number'] = [SerialNumber::normalize($input)];

        // Both spellings of one terminal — with and without the provider's
        // `ut` prefix — through the one rule `DeviceIdentityResolver` and the
        // provider writer share. A value outside the grammar is asked about
        // exactly as typed.
        $candidates['ut_number'] = UserTerminalId::lookupForms($input);

        // Free-form by design — no invented grammar.
        $candidates['kit_number'] = [$input];
        $candidates['acc_number'] = [$input];

        return $candidates;
    }

    /**
     * Which column produced the match, reported in COLUMNS priority order —
     * one account wearing the same string on two columns is one answer.
     *
     * @param  array<string,list<string>>  $candidates
     */
    private function matchedColumn(StarlinkAccount $account, array $candidates): string
    {
        foreach (self::COLUMNS as $column) {
            $stored = $account->getAttribute($column);
            if (! is_string($stored) || $stored === '') {
                continue;
            }
            foreach ($candidates[$column] ?? [] as $candidate) {
                if (mb_strtolower($stored) === mb_strtolower($candidate)) {
                    return $column;
                }
            }
        }

        // Unreachable while the query and this walk read the same candidates;
        // reported honestly rather than guessed if they ever drift.
        return 'account_number';
    }

    /**
     * The lookup bot's paste normalisation: strip zero-width and bidi
     * characters anywhere, collapse whitespace runs, trim. A Telegram paste
     * drags these along invisibly and none of them is ever part of an
     * identifier.
     */
    private function normalize(string $raw): string
    {
        $clean = preg_replace('/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}\x{00A0}]/u', ' ', $raw);
        $clean = preg_replace('/\s+/u', ' ', (string) $clean);

        return trim((string) $clean);
    }
}
