<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\BillingCycleReasonText;
use App\Modules\Accounts\ValueObjects\MoneyCents;
use App\Modules\Accounts\ValueObjects\ProviderBillingBusinessTime;
use App\Modules\Accounts\ValueObjects\ProviderBillingPeriod;
use App\Modules\Accounts\ValueObjects\ProviderLoginAccountNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The one query behind the workspace, the summary and the export.
 *
 * One place rather than three, because a filter that means something different
 * in the export than on screen is how a reconciliation stops reconciling: the
 * totals a person checks and the file they send to accounting have to be the
 * same set of rows.
 *
 * A month is always required. This ledger has no "everything" view — it is a
 * monthly reconciliation workspace, and an unbounded query over financial
 * history is a slow page and a denial-of-service in the same shape.
 */
final readonly class ProviderBillingLedger
{
    public const ERR_INVALID_MONTH = 'invalid_billing_month';

    /**
     * The LIKE escape character, bound into the query rather than written into
     * its text. One character, as both engines require.
     *
     * `escapeLike()` below prefixes `%`, `_` and the backslash itself with this,
     * so the two must stay in step — which is why it is a constant rather than
     * a value repeated at either site.
     */
    private const LIKE_ESCAPE = '\\';

    /** The tri-state the operator picks from. `all` is simply no constraint. */
    public const SETTLEMENT_ALL = 'all';

    public const SETTLEMENT_UNPAID = 'unpaid';

    public const SETTLEMENT_PAID = 'paid';

    /** @var list<string> */
    public const SETTLEMENT_STATES = [
        self::SETTLEMENT_ALL,
        self::SETTLEMENT_UNPAID,
        self::SETTLEMENT_PAID,
    ];

    public function __construct(
        private ProviderBillingAccountNumberResolver $accountNumbers,
        private ProviderBillingInvoiceContext $invoiceContext,
        private ProviderBillingAmeenCodes $ameenCodes,
        private ProviderBillingLeventAccountResolver $accounts,
        private ProviderBillingAttention $attention,
    ) {}

    /**
     * A whole page, with the account numbers resolved in one pass.
     *
     * The list path, so a page of fifty rows costs two account queries rather
     * than a hundred.
     *
     * @param  list<ProviderBillingEntry>  $entries
     * @return list<array<string,mixed>>
     */
    public function presentMany(array $entries, bool $showsAmeen = false): array
    {
        // Resolved once, for the number and the current reasons together: the
        // two read the same account, so they cannot describe different ones.
        $accounts = $this->accounts->resolveMany($entries);
        $numbers = $this->accountNumbers->resolveWith($entries, $accounts);
        $reasons = $this->attention->forMany($entries, $accounts);
        $invoices = $this->invoiceContext->forMany($entries);
        /*
         * رمز الأمين only when the caller may read it.
         *
         * `ameen_code` is in `StarlinkAccount::SENSITIVE_FIELDS`, and
         * `sensitive-fields.view` was deliberately revoked from the supplier's
         * role. Defaulting to FALSE means a caller that forgets to pass the
         * flag withholds the value rather than leaking it — the safe direction
         * for a field an external party reads this page.
         */
        $ameen = $showsAmeen ? $this->ameenCodes->forEntries($entries, $numbers) : [];

        return array_map(
            fn (ProviderBillingEntry $entry): array => $this->present(
                $entry,
                $numbers[(int) $entry->id] ?? null,
                $invoices[(int) $entry->id] ?? null,
                $ameen[(int) $entry->id] ?? null,
                $reasons[(int) $entry->id] ?? null,
            ),
            $entries,
        );
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return Builder<ProviderBillingEntry>
     *
     * @throws InvalidArgumentException ERR_INVALID_MONTH
     */
    public function query(array $filters): Builder
    {
        /*
         * One month, or a small set of them.
         *
         * The workspace asks for a single month. The daily view asks for a
         * span, because a provider payment DAY and a capture MONTH are
         * different dimensions — a payment due 8 October is usually September
         * money — so pinning it to the date's own month would hide entries from
         * their own day.
         */
        $months = $filters['months'] ?? null;

        if (is_array($months) && $months !== []) {
            foreach ($months as $candidate) {
                if (! is_string($candidate) || ! ProviderBillingPeriod::isMonth($candidate)) {
                    throw new InvalidArgumentException(self::ERR_INVALID_MONTH);
                }
            }

            $query = ProviderBillingEntry::query()->current()->whereIn('billing_month', $months);
        } else {
            $month = is_string($filters['month'] ?? null) ? $filters['month'] : '';
            if (! ProviderBillingPeriod::isMonth($month)) {
                throw new InvalidArgumentException(self::ERR_INVALID_MONTH);
            }

            $query = ProviderBillingEntry::query()->current()->where('billing_month', $month);
        }

        /*
         * The caller's own scope, applied BEFORE the filter and independently of
         * it.
         *
         * A supplier reads this page too, bounded to the mailboxes they are
         * assigned. The `billing_account` filter below is a convenience the page
         * sends; if it were applied INSTEAD of this, naming somebody else's
         * mailbox would replace the supplier's scope with it and the filter
         * would have become the authorization. Both are applied, so a filter can
         * only ever narrow.
         *
         * An empty restricted scope is refused upstream — reaching here with one
         * would mean an authorizer returned a scope it should have refused, so
         * the query answers nothing rather than everything.
         */
        $scope = $filters['scope'] ?? null;
        if ($scope instanceof ProviderBillingViewScope) {
            self::confine($query, $scope);
        }

        // Parsed rather than matched as text: `bg-6` and `bg.6` are one mailbox,
        // and a filter that disagreed with the capture path about that would
        // silently hide rows from the person reconciling them.
        $mailbox = BillingAccountKey::tryParse(is_string($filters['billing_account'] ?? null)
            ? $filters['billing_account'] : null);
        if ($mailbox !== null) {
            $query->where('billing_account', $mailbox->value);
        }

        /*
         * The operation the capture was for, from the model's own list.
         *
         * Matched against `ProviderBillingEntry::OPERATIONS` rather than a
         * second list written here, so `billing_account` cannot drift out of
         * one of them: it is server-assigned on the mailbox path and a filter
         * that silently dropped it would hide every mailbox row from anybody
         * who picked it.
         */
        $operation = $filters['operation_type'] ?? null;
        if (is_string($operation) && in_array($operation, ProviderBillingEntry::OPERATIONS, true)) {
            $query->where('operation_type', $operation);
        }

        /*
         * Has LEVANT paid the supplier for this row's day yet?
         *
         * TABLE-ONLY by construction: the controller reads this parameter in
         * `index()` alone, so `summary()`, `daily()` and `export()` cannot see
         * it. `unpaid` is the same predicate `remaining_amount_usd` is summed
         * over — one definition, so the card and the rows it opens can never
         * disagree — and `paid` is its exact inverse.
         */
        $settlement = $filters['settlement_status'] ?? null;
        if ($settlement === self::SETTLEMENT_UNPAID) {
            self::constrainSettlement($query, false);
        } elseif ($settlement === self::SETTLEMENT_PAID) {
            self::constrainSettlement($query, true);
        }

        /*
         * The payment days somebody picked, when they picked any.
         *
         * `paid_on` — the day the SUPPLIER PAID, and the same column the day
         * cards are built from. The strip and a day-scoped file therefore
         * describe one set, which is the property that makes the file
         * checkable against the supplier's own daily invoice.
         *
         * Grouped in a closure, like the scope disjunction above, so the days
         * NARROW everything beside them. A bare `orWhereDate` chain at this
         * level would `OR` past the mailbox filter and past
         * `ProviderBillingViewScope`, and picking a day another supplier also
         * billed on would hand over their rows.
         *
         * `orWhereDate` rather than `whereIn`, and that is not style. Measured
         * on both engines: the column is DATE, and Laravel writes a date-cast
         * attribute through `getDateFormat()`, so SQLite stores
         * `2026-09-08 00:00:00` in it while MySQL truncates to `2026-09-08`.
         * `whereIn('paid_on', ['2026-09-08'])` matches every row in production
         * and ZERO in the test database — a filter that is green in CI and
         * silently empty everywhere else. `whereDate` compiles to each
         * driver's own day comparison and is what `forDate()` beside it already
         * uses.
         */
        $days = $filters['paid_on_dates'] ?? null;
        if (is_array($days) && $days !== []) {
            $query->where(function (Builder $inner) use ($days): void {
                foreach ($days as $day) {
                    $inner->orWhereDate('paid_on', $day);
                }
            });
        }

        /*
         * One amount bucket inside one billing mailbox — the drill-down behind
         * a «$115 × 20» chip.
         *
         * LOCAL, and it has to stay local. These two keys are set only by the
         * bucket route; the workspace's own `billing_account` filter above is a
         * different thing with a different lifetime, and both are applied, so a
         * chip can only ever narrow what the page was already showing. Neither
         * key is ever read on `index`, `summary` or `export`.
         *
         * The mailbox is matched EXACTLY rather than through
         * `BillingAccountKey`, and that is the opposite of the filter above on
         * purpose: this value is not typed by a person, it is the grouping key
         * `ProviderBillingDailyBreakdown::mailboxRows()` produced from the
         * stored snapshot. Normalising it here would make the rows a chip opens
         * disagree with the count printed on it.
         */
        $bucketMailbox = $filters['bucket_billing_account'] ?? null;
        if (is_string($bucketMailbox)) {
            /*
             * `''` is the DIRECT bucket, not "any mailbox".
             *
             * A direct capture has no mailbox by contract and the breakdown
             * groups those under an empty key, so the chip that opens them has
             * to be able to ask for exactly that. Reading an empty string as
             * "unfiltered" would make that one chip open the whole day.
             */
            $bucketMailbox === ''
                ? $query->whereNull('billing_account')
                : $query->where('billing_account', $bucketMailbox);
        }

        /*
         * The amount, already canonicalised to `X.YY` at the boundary.
         *
         * A plain equality is safe on both engines: the column is DECIMAL and
         * both compare it numerically, so `115`, `115.0` and `115.00` select
         * the same rows. The canonicalisation is still done before this, so the
         * value the query carries is the same spelling the chip displays.
         */
        $bucketAmount = $filters['bucket_amount_usd'] ?? null;
        if (is_string($bucketAmount) && $bucketAmount !== '') {
            $query->where('amount_usd', $bucketAmount);
        }

        $acc = is_string($filters['acc'] ?? null) ? trim($filters['acc']) : '';
        if ($acc !== '') {
            /*
             * A contains-search, and the only one here. `LIKE %…%` cannot use
             * the index, so it is bounded twice: the month predicate above has
             * already narrowed the set, and the term itself is capped — a
             * one-character search against a whole month is a table scan
             * somebody would notice.
             */
            $term = mb_substr($acc, 0, 64);

            /*
             * `ESCAPE` stated explicitly, because the two drivers disagree
             * about the default: MySQL uses backslash, SQLite has NO default
             * escape character at all. Without the clause the same escaped term
             * is a correct literal search in production and an inert one in the
             * test database.
             *
             * The escape character is BOUND rather than written as a literal,
             * and that is the whole point. Measured on both engines:
             *
             *     ESCAPE '\'    SQLite ok      MySQL 1064 — the backslash
             *                                  escapes the closing quote
             *     ESCAPE '\\'   SQLite refuses MySQL ok
             *                   "must be a single character"
             *     ESCAPE ?      SQLite ok      MySQL ok
             *
             * There is no SQL LITERAL that means one backslash to both, so
             * picking one is picking which engine to break — and the first
             * attempt here picked the one the test suite could not see, which
             * left every production ACC search erroring behind a green CI. A
             * bound parameter has no string-literal grammar for a driver to
             * disagree about, so the argument stops existing.
             *
             * The column name is the only literal; the term and the escape
             * character are both bound.
             */
            $query->whereRaw(
                'acc_snapshot LIKE ? ESCAPE ?',
                ['%'.self::escapeLike($term).'%', self::LIKE_ESCAPE],
            );
        }

        /*
         * The operator's one search box.
         *
         * `acc` above is kept and unchanged: it is an existing API parameter
         * with existing callers, and redefining it in place would have been a
         * silent contract change. This is a NEW key beside it.
         *
         * ## What it covers, and why الرقم is two predicates
         *
         * ACC, the billing mailbox and the provider login are columns and are
         * matched directly. الرقم is not a column — it is RESOLVED, and
         * `ProviderBillingAccountNumberResolver` has exactly two approved
         * sources: the LEVANT account (by stored link, or by exact ACC match)
         * and, for a DIRECT capture where no account exists yet, the number
         * derived from the login. A search that covered only the first would
         * answer "no rows" for a number printed on the operator's own screen,
         * so both are here.
         *
         * The second half goes through `ProviderLoginAccountNumber::loginFor()`
         * rather than deriving in SQL: the estate's two login prefixes stay in
         * the one class that owns that grammar, and the match is EXACT, so a
         * search can never invent a number for a row that has none.
         *
         * ## What it deliberately does NOT cover
         *
         * `ameen_code`. It is a SENSITIVE field gated behind
         * `starlink-accounts.sensitive-fields.view` and refused outright to the
         * supplier role. A search predicate is a read: matching on it would let
         * somebody who cannot SEE the column confirm its contents one guess at
         * a time, which is the same leak with extra steps.
         *
         * Grouped in a closure, like every disjunction in this method, so the
         * OR narrows the mailbox filter and `ProviderBillingViewScope` instead
         * of OR-ing past them.
         */
        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : '';
        if ($search !== '') {
            $term = mb_substr($search, 0, 64);
            $like = '%'.self::escapeLike($term).'%';
            $login = ProviderLoginAccountNumber::loginFor($term);

            $query->where(function (Builder $inner) use ($like, $login): void {
                $inner->whereRaw('acc_snapshot LIKE ? ESCAPE ?', [$like, self::LIKE_ESCAPE])
                    ->orWhereRaw('billing_account LIKE ? ESCAPE ?', [$like, self::LIKE_ESCAPE]);

                /*
                 * The login is searched as TEXT only when the term is not a
                 * number, and that distinction is not fussiness.
                 *
                 * `LIKE` is case-insensitive on both engines, and the estate's
                 * mini logins END in the digits of their number — so searching
                 * `M204` as text matches `ahmadshaM204@shamstar.site`, which is
                 * account M204, and ALSO matches it when that row is a billing
                 * MAILBOX capture whose الرقم is deliberately nothing at all.
                 * A number search was answering with rows whose number is not
                 * that number, which is exactly the failure this search was
                 * required not to have.
                 *
                 * So a term that IS a number in the estate's grammar means
                 * الرقم and is answered by the exact derivation below; anything
                 * else is free text and searches the login as written.
                 */
                if ($login === null) {
                    $inner->orWhereRaw('provider_login_snapshot LIKE ? ESCAPE ?', [$like, self::LIKE_ESCAPE]);
                }

                /*
                 * الرقم, in the resolver's own PRECEDENCE — not an OR over its
                 * three sources, which is what this was and it was wrong.
                 *
                 * `ProviderBillingAccountNumberResolver` displays exactly one
                 * number: the linked account's, ELSE the exactly-ACC-matched
                 * account's, ELSE the login derivation for a direct capture.
                 * OR-ing the three makes a row answer for numbers it does not
                 * display, and the case is not hypothetical — a Starlink
                 * TRANSFER reassigns an ACC, so a row linked to account 453 can
                 * carry an `acc_snapshot` that now belongs to account 900. The
                 * screen says 453; the OR also answered `search=900`, which
                 * hands somebody a row that is not the row they searched for on
                 * the page they reconcile invoices against.
                 *
                 * Same in the other direction: a direct capture that has SINCE
                 * gained a LEVANT account displays the LEVANT number, and its
                 * old login-derived number must stop answering — direct rows
                 * are specifically expected to gain an account later.
                 *
                 * So each tier below carries the NEGATION of the tiers above
                 * it. The resolver stays the single authority for what is
                 * displayed; this is the smallest query expression that agrees
                 * with it.
                 */
                $linkedNumber = static function (QueryBuilder $sub): void {
                    $sub->selectRaw('1')
                        ->from('starlink_accounts')
                        ->whereColumn('starlink_accounts.id', 'provider_billing_entries.starlink_account_id')
                        ->whereNotNull('starlink_accounts.account_number')
                        ->where('starlink_accounts.account_number', '<>', '');
                };

                /*
                 * Ambiguity is not modelled, deliberately: `acc_number` is
                 * UNIQUE as of the 2026-08-24 migration, so "two matches count
                 * as none" cannot fire here. The resolver keeps its own guard
                 * because it is defence in depth over a live column.
                 */
                $accMatchedNumber = static function (QueryBuilder $sub): void {
                    $sub->selectRaw('1')
                        ->from('starlink_accounts')
                        ->whereColumn('starlink_accounts.acc_number', 'provider_billing_entries.acc_snapshot')
                        ->whereNotNull('starlink_accounts.account_number')
                        ->where('starlink_accounts.account_number', '<>', '');
                };

                // Tier 1 — the stored link wins outright.
                $inner->orWhereExists(function (QueryBuilder $sub) use ($like, $linkedNumber): void {
                    $linkedNumber($sub);
                    $sub->whereRaw('starlink_accounts.account_number LIKE ? ESCAPE ?', [$like, self::LIKE_ESCAPE]);
                });

                // Tier 2 — only when the link yields no number at all.
                $inner->orWhere(function (Builder $viaAcc) use ($like, $linkedNumber, $accMatchedNumber): void {
                    $viaAcc->whereNotExists($linkedNumber)
                        ->whereExists(function (QueryBuilder $sub) use ($like, $accMatchedNumber): void {
                            $accMatchedNumber($sub);
                            $sub->whereRaw('starlink_accounts.account_number LIKE ? ESCAPE ?', [$like, self::LIKE_ESCAPE]);
                        });
                });

                // Tier 3 — only when LEVANT names the row nothing, and only for
                // the two operations the resolver allows a derivation for. A
                // billing mailbox holds many accounts, so its login names none.
                if ($login !== null) {
                    $inner->orWhere(function (Builder $direct) use ($login, $linkedNumber, $accMatchedNumber): void {
                        $direct->whereNotExists($linkedNumber)
                            ->whereNotExists($accMatchedNumber)
                            ->where('provider_login_snapshot', $login)
                            ->whereIn('operation_type', ProviderBillingEntry::DIRECT_OPERATIONS);
                    });
                }
            });
        }

        /*
         * «مشاكل تحتاج متابعة» — the rows needing attention NOW, as decided by
         * `ProviderBillingAttention` over this same query. Last, so it runs the
         * rule over the rows every other filter and the caller's scope already
         * chose; the ids it keeps are exactly the rows the count counts.
         */
        if (($filters['needs_review'] ?? false) === true) {
            $this->attention->narrow($query);
        }

        return $query->orderByDesc('recorded_at')->orderByDesc('id');
    }

    /**
     * Rows whose payment day LEVANT has, or has not, already settled.
     *
     * ## The unit is the DAY, because that is the only unit there is
     *
     * There is no per-entry settlement and this must not invent one. The
     * supplier sends one invoice per day, `provider_billing_day_settlements` is
     * `UNIQUE(settlement_scope, paid_on)`, and a row that exists with a null
     * `reverted_at` IS the settlement. So an entry is PAID exactly when its own
     * `paid_on` day carries a live settlement in the same scope, and OUTSTANDING
     * otherwise.
     *
     * A null `paid_on` is therefore outstanding and can never be anything else:
     * no day settlement can cover a row that belongs to no day. `NOT EXISTS`
     * gives that for free, which is why it is not written as a special case.
     *
     * ## Why a correlated EXISTS and not a list of days
     *
     * `whereIn('paid_on', $days)` is the shape this module has already been
     * burned by: the column is DATE, Laravel writes a date-cast attribute
     * through `getDateFormat()`, and SQLite stores `2026-09-08 00:00:00` where
     * MySQL truncates. That comparison matched every row in production and zero
     * in the test database. Here BOTH sides are date columns written by the
     * same framework path, so `whereColumn` compares like with like and there is
     * no PHP-supplied string to be formatted differently by two drivers.
     *
     * @param  Builder<ProviderBillingEntry>  $query
     */
    private static function constrainSettlement(Builder $query, bool $paid): void
    {
        $correlate = static function (QueryBuilder $sub): void {
            $sub->selectRaw('1')
                ->from('provider_billing_day_settlements')
                ->where('settlement_scope', ProviderBillingDaySettlementService::SCOPE)
                ->whereNull('reverted_at')
                ->whereColumn('provider_billing_day_settlements.paid_on', 'provider_billing_entries.paid_on');
        };

        $paid ? $query->whereExists($correlate) : $query->whereNotExists($correlate);
    }

    /**
     * @param  array<string,mixed>  $filters
     * @return array{total_amount_usd:string,entry_count:int,needs_review_count:int,remaining_amount_usd:string}
     */
    public function summary(array $filters): array
    {
        $base = $this->query($filters);

        return [
            // Summed in the database at the column's own precision. Adding
            // decimals in PHP floats is how a ledger's total stops matching the
            // sum of its rows.
            'total_amount_usd' => number_format((float) ((clone $base)->sum('amount_usd')), 2, '.', ''),
            'entry_count' => (clone $base)->count(),
            /*
             * «مشاكل تحتاج متابعة»: the rows needing a person NOW, each once
             * however many reasons it carries — `ProviderBillingAttention`'s
             * answer, the same one `needs_review=1` opens.
             *
             * `unmatched_count` and `review_count` were here beside it, counting
             * the capture-time `match_state`. They were removed (2026-10-14)
             * rather than redefined: they never cleared when the account was
             * created or its mailbox corrected, and three overlapping figures
             * were the page's confusion. A client still reading them finds
             * them gone, which is better than finding them quietly changed.
             */
            'needs_review_count' => $this->attention->count($base),
            /*
             * المبلغ المتبقي للدفع — what LEVANT still owes the supplier, under the
             * same filters as the total beside it.
             *
             * Summed in integer CENTS rather than in SQL, and that is not
             * style: `total_amount_usd` above sums a DECIMAL column in the
             * database, which is exact on MySQL and inexact on SQLite because
             * SQLite has no DECIMAL type. The day strip already computes money
             * through `MoneyCents` for exactly that reason, and this figure is
             * checked against the day strip by an operator — the two have to
             * agree to the cent or the page is arguing with itself.
             *
             * `total_amount_usd` is deliberately left as it is. Changing how a
             * live KPI is summed is its own decision, and quietly doing it
             * inside a feature that adds a second card is how a number nobody
             * questioned starts moving.
             */
            'remaining_amount_usd' => self::outstandingAmount($base),
        ];
    }

    /**
     * One person's supplier ledger over an arbitrary run of payment days, for
     * the operations dashboard.
     *
     * Everything here is SUPPLIER cost — what the supplier paid Starlink, filed
     * by `paid_on` — and nothing here is a customer or device payment. It is
     * bounded by the caller's own `ProviderBillingViewScope`, exactly as the
     * ledger page is, and it reads `current()` rows only, so a corrected entry
     * counts once at its corrected amount and a deleted one not at all.
     *
     * Money is added in integer cents, for the reason `summary()` gives for its
     * outstanding figure: the dashboard's numbers are checked against the day
     * strip, which adds cents in PHP.
     *
     * A day counts as settled only when it also carries rows this caller may
     * see — the same rule the daily read follows, so a settlement cannot
     * confirm that somebody else billed on that day.
     *
     * @param  list<string>  $days  the period's calendar days, `Y-m-d`, oldest first
     * @return array{entry_count:int,total_amount_usd:string,remaining_amount_usd:string,accounts:int,paid_days:int,settled_days:int,needs_review_count:int,daily:list<array{date:string,amount_usd:string,entries:int}>}
     */
    public function periodSummary(ProviderBillingViewScope $scope, array $days): array
    {
        $base = $this->scopeQuery($scope)->current()
            ->whereDate('paid_on', '>=', $days[0])
            ->whereDate('paid_on', '<=', $days[count($days) - 1]);

        $daily = array_fill_keys($days, ['cents' => 0, 'entries' => 0]);
        $accounts = [];
        $total = 0;
        foreach ((clone $base)->toBase()->get(['amount_usd', 'paid_on', 'acc_snapshot']) as $row) {
            $cents = MoneyCents::fromDecimalString((string) $row->amount_usd);
            $total += $cents;
            $accounts[(string) $row->acc_snapshot] = true;
            $day = substr((string) $row->paid_on, 0, 10);
            if (isset($daily[$day])) {
                $daily[$day]['cents'] += $cents;
                $daily[$day]['entries']++;
            }
        }

        $paidDays = array_keys(array_filter($daily, fn (array $day): bool => $day['entries'] > 0));
        $settled = $paidDays === [] ? [] : DB::table('provider_billing_day_settlements')
            ->where('settlement_scope', ProviderBillingDaySettlementService::SCOPE)
            ->whereNull('reverted_at')
            ->whereDate('paid_on', '>=', $days[0])
            ->whereDate('paid_on', '<=', $days[count($days) - 1])
            ->pluck('paid_on')
            ->map(fn ($day): string => substr((string) $day, 0, 10))
            ->all();

        return [
            'entry_count' => array_sum(array_column($daily, 'entries')),
            'total_amount_usd' => MoneyCents::toDecimalString($total),
            'remaining_amount_usd' => self::outstandingAmount($base),
            'accounts' => count($accounts),
            'paid_days' => count($paidDays),
            'settled_days' => count(array_intersect($paidDays, $settled)),
            'needs_review_count' => $this->attention->count($base),
            'daily' => array_map(
                fn (string $day): array => [
                    'date' => $day,
                    'amount_usd' => MoneyCents::toDecimalString($daily[$day]['cents']),
                    'entries' => $daily[$day]['entries'],
                ],
                $days,
            ),
        ];
    }

    /**
     * The outstanding money in one filtered set, to the cent.
     *
     * Rows are read rather than aggregated in SQL for the reason above: this
     * has to agree with the day strip, and the day strip adds integer cents in
     * PHP. The set is one month under the caller's filters, which is the same
     * volume `daysInMonth()` already reads for the strip.
     *
     * @param  Builder<ProviderBillingEntry>  $base
     */
    private static function outstandingAmount(Builder $base): string
    {
        $outstanding = clone $base;
        self::constrainSettlement($outstanding, false);

        $cents = 0;
        foreach ($outstanding->get(['amount_usd']) as $row) {
            $cents += MoneyCents::fromDecimalString((string) $row->amount_usd);
        }

        return MoneyCents::toDecimalString($cents);
    }

    /**
     * The wire shape of one entry.
     *
     * `processor_charge_id` is deliberately absent: it is a payment-processor
     * reference kept as reconciliation evidence, and nothing on this page needs
     * it. It is in the row and out of the payload.
     *
     * @return array<string,mixed>
     */
    public function present(
        ProviderBillingEntry $entry,
        ?ResolvedAccountNumber $number = null,
        ?array $invoiceContext = null,
        ?string $ameenCode = null,
        ?array $reasons = null,
    ): array {
        // Resolved for one row when a caller has no batch to give — correct,
        // and a few queries. `presentMany()` is the path every list takes.
        $number ??= $this->accountNumbers->resolve($entry);
        $reasons ??= $this->attention->forMany([$entry])[(int) $entry->id] ?? [];
        $invoiceContext ??= $this->invoiceContext->forMany([$entry])[(int) $entry->id] ?? [];

        return [
            'entry_id' => $entry->public_id,
            'acc' => $entry->acc_snapshot,
            /*
             * رمز الأمين — the account's id in the company's accounting
             * program. Null unless the caller holds `sensitive-fields.view`;
             * see `presentMany()`.
             */
            'ameen_code' => $ameenCode,
            /*
             * The billing CYCLE this payment is for, and the day it fell due.
             *
             * Both snapshotted at registration from the cycle Starlink
             * PUBLISHES for the account — see `CurrentBillingCycleResolver`.
             * Deliberately separate from `billing_month` and `due_date` below,
             * which are the month the money is FILED under and the legacy
             * invoice scalar: three different facts, three fields, none
             * standing in for another.
             *
             * Rows captured before 2026-09-14 were snapshotted from the
             * account's payment-ATTEMPT history instead, under the rule that
             * has since been withdrawn. Their stored values are untouched.
             */
            'billing_period_month' => $entry->billing_period_month,
            'billing_due_date' => $entry->billing_due_date?->toDateString(),
            'billing_period_state' => $entry->billing_period_state,
            'billing_period_reason' => $entry->billing_period_reason,
            /*
             * What this row needs from somebody NOW, and how to say it.
             *
             * `ProviderBillingAttention`'s current answer — the one the count
             * and `needs_review=1` read — never the capture-time `match_state`,
             * which is why that field is no longer sent: it described what the
             * capture saw, and a row showing it beside a current answer is the
             * contradiction this replaced. The codes are stable for a client to
             * branch on; the sentences are what a person reads, one per code,
             * and never echo a provider string.
             */
            'review_reasons' => $reasons,
            'review_reason_texts' => ProviderBillingAttention::texts($entry, $reasons),
            'billing_period_reason_text' => $entry->billing_period_state === BillingCycle::UNRESOLVED
                ? BillingCycleReasonText::arabic($entry->billing_period_reason)
                : null,
            'billing_period_source' => $entry->billing_period_source,
            'billing_day_of_month' => $entry->billing_day_of_month,
            // الرقم: the estate's own number for the device this ACC names. Its
            // source stays machine data: the workspace shows the number, and
            // whether a LEVANT account stands behind it is said by
            // `review_reasons`, in words.
            'account_number' => $number->number,
            'account_number_source' => $number->source,
            'amount_usd' => $entry->amount_usd,
            'due_date' => $entry->due_date?->toDateString(),
            'billing_account' => $entry->billing_account,
            // Null for a standalone account, which is the truthful value and
            // what the table renders as a blank cell.
            'operation_type' => $entry->operation_type,
            'provider_login' => $entry->provider_login_snapshot,
            /*
             * The day the SUPPLIER PAID — what the row is filed under, and what
             * the daily cards group by.
             *
             * `due_date` above is the INVOICE's date and may be months earlier;
             * `recorded_at` below is when an employee typed it in. Three
             * different facts, three fields, none of them standing in for
             * another.
             */
            'provider_paid_on' => $entry->paid_on?->toDateString(),
            // Instants carry the business offset, so the time a person reads
            // sits on the same day `paid_on` files it under.
            'provider_paid_at' => ProviderBillingBusinessTime::iso($entry->provider_paid_at),
            'billing_month' => $entry->billing_month,
            'provider_currency' => $entry->provider_currency,
            'provider_amount' => $entry->provider_amount,
            'recorded_at' => ProviderBillingBusinessTime::iso($entry->recorded_at),
            'recorded_by' => $entry->recordedBy?->name,
            // Context the supplier typed. Rendered through React's escaping on
            // the page and through SpreadsheetSafeCell in the export.
            'supplier_note' => $entry->supplier_note,
            'is_correction' => $entry->corrects_entry_id !== null,
            'correction_reason' => $entry->correction_reason,
            /*
             * Which Starlink invoice this payment settled.
             *
             * `due_date` above is the LEGACY scalar and, on an attributed row,
             * now equals the invoice's own date. On a legacy row it is whatever
             * was captured — complete, and not repaired. Consumers wanting the
             * truth read `invoices[]`; `due_date` remains for the surfaces that
             * predate this and for rows with nothing better.
             */
            ...$invoiceContext,
        ];
    }

    /**
     * `_` and `%` are wildcards; a term containing one must not become a pattern.
     *
     * Meaningless without the bound `LIKE_ESCAPE` at the call site — the two
     * halves are one mechanism, neither works alone, and neither is correct if
     * they name different characters. The backslash is replaced first, so
     * escaping it does not double the backslashes this method just introduced.
     */
    private static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $term);
    }

    /**
     * Bound a query to what one person may see.
     *
     * Extracted so the WRITE paths can use the exact same rule. Inline
     * correction and deletion resolve an entry through `scopeQuery()` below,
     * which calls this — so "the rows you can see" and "the rows you may edit"
     * are one definition and cannot drift into disagreeing.
     *
     * @param  Builder<ProviderBillingEntry>  $query
     */
    public static function confine(Builder $query, ProviderBillingViewScope $scope): void
    {
        if ($scope->isUnrestricted) {
            return;
        }

        /*
         * A supplier sees two things, and they are reached differently.
         *
         * Their MAILBOX entries come from `provider_billing_capturers`, as
         * before. Their DIRECT entries have no mailbox at all, so nothing in
         * that list can describe them — they are scoped by who recorded them.
         * Grouped in one closure so the whole disjunction sits inside any
         * filter beside it rather than replacing it.
         */
        $query->where(function ($inner) use ($scope): void {
            if ($scope->mailboxes !== []) {
                $inner->whereIn('billing_account', $scope->mailboxes);
            }

            if ($scope->ownDirectEntriesForUserId !== null) {
                $inner->orWhere(function ($own) use ($scope): void {
                    // Their own work, and only the direct kind: a mailbox entry
                    // they happened to record for a mailbox since reassigned is
                    // not theirs to read any more.
                    $own->whereNull('billing_account')
                        ->where('recorded_by_user_id', $scope->ownDirectEntriesForUserId);
                });
            }

            // A scope naming neither is refused upstream; answering nothing
            // here rather than everything is the safe reading if it is not.
            if ($scope->mailboxes === [] && $scope->ownDirectEntriesForUserId === null) {
                $inner->whereRaw('1 = 0');
            }
        });
    }

    /**
     * A query over exactly the entries this scope may reach, unfiltered by month.
     *
     * The write side's entry point: `ProviderBillingAuthorizer::entryInScopeFor()`
     * adds `->current()->where('public_id', …)` to it, so an id outside the
     * caller's scope simply is not found.
     *
     * @return Builder<ProviderBillingEntry>
     */
    public function scopeQuery(ProviderBillingViewScope $scope): Builder
    {
        $query = ProviderBillingEntry::query();
        self::confine($query, $scope);

        return $query;
    }
}
