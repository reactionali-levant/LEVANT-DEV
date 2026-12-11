<?php

declare(strict_types=1);

namespace App\Modules\TelegramAccountLookup\Services;

use App\Models\User;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\AccountScopeResolver;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Finds accounts for a Telegram lookup, within the sender's row scope.
 *
 * Scope is applied by AccountScopeResolver inside the query, not by filtering
 * loaded results. That is the difference between "the employee cannot see it"
 * and "the employee cannot learn it exists": a post-filter still tells you the
 * row count, and a capped query would return someone else's rows and then drop
 * them, changing which of your own rows you get.
 *
 * Search strategy, narrowest first:
 *   1. exact match on account number, serial, KIT or ACC (case-insensitive),
 *      and on the UT when — and only when — the input is a COMPLETE one
 *   2. account-name substring, only if explicitly enabled in config
 *
 * There is deliberately no %input% search over identifiers. A substring search
 * on an account number turns the bot into an enumeration oracle.
 *
 * ## A UT is whole or it is not a UT lookup
 *
 * There used to be a second stage between those two: `LIKE '%input'` on
 * `ut_number`, from five characters up, because Levant Link documented "the
 * last 5 digits or more". The owner retired it (2026-10-17): a fragment of a
 * terminal id found whichever terminal happened to end that way. A UT now
 * matches only as the complete id `UserTerminalId` defines — three full
 * eight-digit hex groups, with or without `ut` — compared against both stored
 * spellings, case-insensitively. A fragment reaches no identifier column as a
 * substring; it is compared exactly against the other identifiers, like any
 * other text, and finds nothing there unless it IS one of them.
 */
final readonly class AccountSearchService
{
    /**
     * Compared exactly with whatever was typed. `ut_number` is not one of
     * them: it is compared only with a complete terminal id (see search()).
     *
     * @var list<string>
     */
    private const EXACT_COLUMNS = ['account_number', 'serial_number', 'kit_number', 'acc_number'];

    public function __construct(
        private AccountScopeResolver $scope,
        private array $config,
    ) {}

    /**
     * @return array{accounts:Collection<int,StarlinkAccount>,truncated:bool,kind:string}
     *                                                                                    `truncated` means more matches exist than the cap allows — the caller
     *                                                                                    asks for a narrower search rather than showing an arbitrary subset.
     */
    public function search(User $user, string $query): array
    {
        $cap = (int) ($this->config['max_results'] ?? 10);

        // Only a complete terminal id is a UT lookup. `lookupForms()` alone is
        // not that proof: for a value outside the grammar it returns the value
        // as typed — right for its other readers, and here it would compare
        // `d992e656` against `ut_number` like a UT. `canonical()` is null for
        // anything that is not three full groups.
        $utForms = UserTerminalId::canonical($query) === null ? [] : UserTerminalId::lookupForms($query);

        $exact = $this->run($user, fn (Builder $q) => $q->where(function (Builder $inner) use ($query, $utForms): void {
            foreach (self::EXACT_COLUMNS as $column) {
                $inner->orWhereRaw('LOWER('.$column.') = ?', [mb_strtolower($query)]);
            }
            if ($utForms !== []) {
                // Both spellings, so a row stored with or without `ut` is found
                // and no stored value is rewritten to make the comparison easy.
                $inner->orWhereRaw(
                    'LOWER(ut_number) IN ('.implode(', ', array_fill(0, count($utForms), '?')).')',
                    $utForms,
                );
            }
        }), $cap);

        if ($exact->isNotEmpty()) {
            return $this->result($exact, $cap, 'exact_identifier');
        }

        $nameMin = (int) ($this->config['account_name_min_length'] ?? 3);
        if (($this->config['account_name_search'] ?? false) === true && mb_strlen($query) >= $nameMin) {
            $named = $this->run(
                $user,
                fn (Builder $q) => $q->whereRaw("LOWER(account_name) LIKE ? ESCAPE '!'", ['%'.$this->escapeLike(mb_strtolower($query)).'%']),
                $cap,
            );
            if ($named->isNotEmpty()) {
                return $this->result($named, $cap, 'account_name');
            }
        }

        return ['accounts' => new Collection, 'truncated' => false, 'kind' => 'none'];
    }

    /**
     * Re-reads one account through the scoped query.
     *
     * Used when a sender picks from a pending list: the list is only a set of
     * ids, and the grant that produced it may have been revoked since. Anything
     * now out of scope comes back null and is reported as "not found", exactly
     * as a nonexistent id would be.
     */
    public function findInScope(User $user, int $accountId): ?StarlinkAccount
    {
        return $this->baseQuery($user)->whereKey($accountId)->first();
    }

    /**
     * The account ids this user may see — the same set the web list and export
     * resolve. Exposed so a test can assert the two agree.
     *
     * @return list<int>
     */
    public function visibleIds(User $user): array
    {
        return $this->baseQuery($user)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Drops any memoised scope for this user.
     *
     * AccountScopeResolver caches per user for the life of its instance, which
     * is right for one web request but wrong for a long-lived bot process: a
     * grant revoked between two messages must apply to the second one. Called
     * once at the start of every update.
     */
    public function forgetScope(User $user): void
    {
        $this->scope->forget($user);
    }

    /**
     * @param  callable(Builder):Builder  $filter
     * @return Collection<int,StarlinkAccount>
     */
    private function run(User $user, callable $filter, int $cap): Collection
    {
        // One over the cap, so "there are more than you can be shown" is a fact
        // from the database rather than a guess.
        return $filter($this->baseQuery($user))
            ->orderBy('account_number')
            ->limit($cap + 1)
            ->get();
    }

    /** @return Builder<StarlinkAccount> */
    private function baseQuery(User $user): Builder
    {
        /*
         * The ENTITY, and nothing else from the hierarchy.
         *
         * This loaded no hierarchy at all, for a reason that still holds for
         * two thirds of it: data that is never loaded cannot be leaked by the
         * next person who adds a line to a formatter, and the classification
         * and distribution-place NAMES never reach Telegram under any setting.
         *
         * The Entity changed. A Classification may now opt its own branch names
         * in (`telegram_show_entity_names`), so the cards and the selection list
         * render it — and a lazy read per row would be an N+1 in exactly the two
         * surfaces that are lists.
         *
         * The column lists are the point, not decoration. `entityRecord` brings
         * the name the policy may print plus the key it needs to reach its
         * Classification; the Classification brings its id and the FLAG, and
         * deliberately NOT its name. So the defence in depth survives intact for
         * the two names that are still unconditionally private: they are not
         * merely unrendered, they are not in memory.
         */
        $query = StarlinkAccount::query()->with([
            'activeActivationJob',
            'commercialPlan:id,key,name_ar',
            'commercialPriceQuote:id,commercial_plan_id,name_snapshot',
            'entityRecord:id,name,classification_id',
            'entityRecord.classification:id,telegram_show_entity_names',
        ]);

        return $this->scope->apply($query, $user);
    }

    /**
     * @param  Collection<int,StarlinkAccount>  $found
     * @return array{accounts:Collection<int,StarlinkAccount>,truncated:bool,kind:string}
     */
    private function result(Collection $found, int $cap, string $kind): array
    {
        return [
            'accounts' => $found->take($cap)->values(),
            'truncated' => $found->count() > $cap,
            'kind' => $kind,
        ];
    }

    /**
     * Neutralises LIKE metacharacters so a `%` typed by a sender matches a
     * literal `%` instead of everything.
     *
     * Escapes with `!` rather than a backslash because the two drivers disagree
     * about backslashes in string literals: MySQL needs `ESCAPE '\\'` and SQLite
     * needs `ESCAPE '\'`, and one of them errors on the other's form. `!` is an
     * ordinary character in both.
     */
    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
