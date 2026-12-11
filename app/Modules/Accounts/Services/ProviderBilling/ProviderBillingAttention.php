<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\BillingAccountKey;
use App\Modules\Accounts\ValueObjects\BillingCycle;
use App\Modules\Accounts\ValueObjects\BillingCycleReasonText;
use App\Modules\Accounts\ValueObjects\ProviderLoginAccountNumber;
use Illuminate\Database\Eloquent\Builder;

/**
 * What a supplier payment needs from a person NOW — the one answer the
 * workspace's count, its drilldown and every row read.
 *
 * ## Current, not captured
 *
 * The queue used to be `match_state`, the snapshot the capture wrote. That
 * snapshot never moves on its own, so it stayed wrong after the world was put
 * right. A payment captured before Data Entry created its account kept calling
 * itself «غير مطابق» while the الرقم beside it — resolved live — showed the
 * account it now matched. A mailbox mismatch stayed in the queue after Finance
 * moved the account to the mailbox the payment was made from, and the only way
 * out was to edit the payment, which is rewriting financial history to clear a
 * warning.
 *
 * So the reasons are decided here, against the account as it stands, through
 * the same `ProviderBillingLeventAccountResolver` the الرقم column uses. The
 * stored `match_state` stays as it was written — evidence of what the capture
 * saw — and is read only as that: whether the server ever confirmed the
 * mailbox.
 *
 * ## The three reasons
 *
 *     account_not_matched       no LEVANT account resolves for the ACC now —
 *                               except a New Activation still waiting for
 *                               Data Entry to give its device an ACC
 *     billing_account_mismatch  it resolves, and the account's mailbox now
 *                               differs from the one the payment was made on
 *     billing_cycle_unresolved  the cycle could not be read; the recheck
 *                               writes the row's own state when it is
 *
 * ### A confirmed mailbox stays confirmed
 *
 * The mailbox is compared only on a row the server never confirmed:
 * `match_state` unmatched (there was no account to compare with) or mismatch
 * (there was, and it disagreed). A row captured MATCHED was checked when the
 * money moved, and a later move of the account to another mailbox is an
 * allocation event, not a fault in September's payment; re-judging it would
 * fill the queue with every past payment of every reallocated account. So the
 * current answer can clear a problem the capture recorded, and can find one the
 * capture could not check, but never invents one about a payment it confirmed.
 * A full correction re-checks and rewrites `match_state` — that is the
 * legitimate rewrite, and it stays one.
 *
 * ## One definition, three readers
 *
 * `reasonsFor()` is the whole rule. The count and the drilldown run it over the
 * rows of the caller's filtered query and keep the ids it flags; the row reads
 * it for itself. There is no SQL copy of the rule to drift, which matters
 * because the mailbox comparison is `BillingAccountKey`'s grammar — the estate
 * stores `bg.28.03` and `bg-7` for the same kind of key, and only the parser
 * may say two spellings are one mailbox.
 *
 * SQL only narrows which rows are worth running it on: `candidates()` keeps a
 * row unless it was captured MATCHED, still links its account, and has a
 * resolved cycle. Such a row resolves through its link (the foreign key nulls
 * the link if the account goes), had its mailbox confirmed, and has a cycle —
 * `reasonsFor()` returns nothing for it, so leaving it out changes no answer.
 *
 * It reads and never writes, and it never widens a scope: it narrows the query
 * it is handed, inside whatever `ProviderBillingViewScope` that query carries.
 */
final readonly class ProviderBillingAttention
{
    public const ACCOUNT_NOT_MATCHED = 'account_not_matched';

    public const BILLING_ACCOUNT_MISMATCH = 'billing_account_mismatch';

    public const BILLING_CYCLE_UNRESOLVED = 'billing_cycle_unresolved';

    /** Who reads the sentence: the workspace, or the supplier's extension queue. */
    public const AUDIENCE_WORKSPACE = 'workspace';

    public const AUDIENCE_SUPPLIER = 'supplier';

    /** Rows read per pass when a count or a drilldown runs the rule. */
    private const CHUNK = 500;

    public function __construct(
        private ProviderBillingLeventAccountResolver $accounts = new ProviderBillingLeventAccountResolver,
    ) {}

    /**
     * Every current reason for one row, in a stable order.
     *
     * `$account` is what `ProviderBillingLeventAccountResolver` resolved for
     * this row — the caller passes it so a page resolves its accounts once for
     * the number and the reasons together. `$named` is the account the row's
     * provider login names (`ProviderLoginAccountNumber`), read only for a New
     * Activation no account resolves for.
     *
     * @return list<string>
     */
    public static function reasonsFor(ProviderBillingEntry $entry, ?StarlinkAccount $account, ?StarlinkAccount $named): array
    {
        $reasons = [];

        if ($account === null) {
            if (! self::awaitsItsAccount($entry, $named)) {
                $reasons[] = self::ACCOUNT_NOT_MATCHED;
            }
        } elseif ($entry->billing_account !== null
            && $entry->match_state !== ProviderBillingEntry::MATCHED
            && BillingAccountKey::tryParse($account->billing_account)?->value !== $entry->billing_account) {
            // A direct capture has no mailbox, so nothing can disagree with it —
            // the capture path's own rule. The comparison is the capture's and
            // the full correction's: the account's mailbox through the parser,
            // against the stored key the payment was made on.
            $reasons[] = self::BILLING_ACCOUNT_MISMATCH;
        }

        if ($entry->billing_period_state === BillingCycle::UNRESOLVED) {
            $reasons[] = self::BILLING_CYCLE_UNRESOLVED;
        }

        return $reasons;
    }

    /**
     * The current reasons for a batch, keyed by entry id — two account queries
     * for the batch, not two per row.
     *
     * @param  list<ProviderBillingEntry>  $entries
     * @param  array<int,StarlinkAccount>|null  $accounts  already resolved, keyed by entry id
     * @return array<int,list<string>>
     */
    public function forMany(array $entries, ?array $accounts = null): array
    {
        $accounts ??= $this->accounts->resolveMany($entries);
        $named = $this->namedByLogin($entries, $accounts);

        $reasons = [];
        foreach ($entries as $entry) {
            $id = (int) $entry->id;
            $reasons[$id] = self::reasonsFor($entry, $accounts[$id] ?? null, $named[$id] ?? null);
        }

        return $reasons;
    }

    /**
     * A New Activation paid before Data Entry gave its device an ACC.
     *
     * The supplier pays Starlink first and Data Entry records the account
     * afterwards. For a new activation that is the order of work, so no LEVANT
     * account carries the ACC yet — and the row was counted in «مشاكل تحتاج
     * متابعة» as «لم يتم العثور على حساب LEVANT لهذا الـ ACC» although nothing
     * was wrong (owner, 2026-10-16).
     *
     * It stops waiting once the device has an ACC in LEVANT. An account holding
     * THIS ACC resolves, and the row is judged like any other. The account the
     * login names holding a DIFFERENT ACC means the payment's ACC is not that
     * device's — a real problem, flagged as before. Only a New Activation: a
     * transfer or a renewal pays for an account that already exists, and a
     * missing one is still a problem.
     */
    private static function awaitsItsAccount(ProviderBillingEntry $entry, ?StarlinkAccount $named): bool
    {
        return $entry->operation_type === ProviderBillingEntry::OPERATION_NEW_ACTIVATION
            && trim((string) $named?->acc_number) === '';
    }

    /**
     * The account each unresolved New Activation's login names, keyed by entry
     * id — one query for the batch. Exact account numbers only, as
     * `ProviderLoginAccountNumber` derives them; a login that names nothing
     * names nothing here either.
     *
     * @param  list<ProviderBillingEntry>  $entries
     * @param  array<int,StarlinkAccount>  $accounts
     * @return array<int,StarlinkAccount>
     */
    private function namedByLogin(array $entries, array $accounts): array
    {
        $numbers = [];
        foreach ($entries as $entry) {
            if (! isset($accounts[(int) $entry->id]) && $entry->operation_type === ProviderBillingEntry::OPERATION_NEW_ACTIVATION) {
                $number = ProviderLoginAccountNumber::derive($entry->provider_login_snapshot);
                if ($number !== null) {
                    $numbers[(int) $entry->id] = $number;
                }
            }
        }
        if ($numbers === []) {
            return [];
        }

        $byNumber = StarlinkAccount::query()
            ->whereIn('account_number', array_values(array_unique($numbers)))
            ->get(['id', 'account_number', 'acc_number'])
            ->keyBy('account_number');

        $named = [];
        foreach ($numbers as $id => $number) {
            if ($byNumber->has($number)) {
                $named[$id] = $byNumber->get($number);
            }
        }

        return $named;
    }

    /**
     * The reasons as sentences a person can act on.
     *
     * Every sentence is a literal written here; the cycle's detail comes from
     * `BillingCycleReasonText`, which refuses to echo a code it does not know,
     * so a provider string never reaches a screen. An unknown reason is
     * skipped rather than printed.
     *
     * The supplier's queue offers one action — rechecking the cycle — so for
     * the other two the sentence says plainly that LEVANT follows them up and
     * the supplier has nothing to do: a queue item worded like a task the
     * reader cannot perform is the confusion this replaces.
     *
     * @param  list<string>  $reasons
     * @return list<string>
     */
    public static function texts(ProviderBillingEntry $entry, array $reasons, string $audience = self::AUDIENCE_WORKSPACE): array
    {
        $levantFollowsUp = $audience === self::AUDIENCE_SUPPLIER ? ' تتابعه إدارة LEVANT، ولا يلزمك إجراء.' : '';

        $texts = [];
        foreach ($reasons as $reason) {
            $text = match ($reason) {
                self::ACCOUNT_NOT_MATCHED => 'لم يتم العثور على حساب LEVANT لهذا الـ ACC.'.$levantFollowsUp,
                self::BILLING_ACCOUNT_MISMATCH => 'حساب الفوترة الحالي للحساب لا يطابق حساب الفوترة المسجّل لهذه الدفعة.'.$levantFollowsUp,
                self::BILLING_CYCLE_UNRESOLVED => self::cycleText($entry),
                default => null,
            };

            if (is_string($text)) {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * Narrow a query to exactly the rows needing attention now.
     *
     * Run against the caller's own filtered query, so the ids it keeps are
     * already inside their scope and their filters, and then applied to that
     * same query as an id list — the rows a drilldown opens are the rows the
     * count counted, by construction.
     *
     * @param  Builder<ProviderBillingEntry>  $query
     * @return Builder<ProviderBillingEntry>
     */
    public function narrow(Builder $query): Builder
    {
        return $query->whereIntegerInRaw($query->qualifyColumn('id'), $this->idsNeedingAttention($query));
    }

    /** @param  Builder<ProviderBillingEntry>  $query */
    public function count(Builder $query): int
    {
        return count($this->idsNeedingAttention($query));
    }

    /**
     * The supplier's extension queue: the rows whose cycle the supplier can
     * recheck there, and no others.
     *
     * The cycle is the one reason that queue can act on, and the one whose
     * condition is the row's own column — the recheck rewrites that column —
     * so this is `reasonsFor()`'s cycle arm expressed as a filter. A row
     * needing only LEVANT's follow-up stays on the website's workspace, where
     * the people who can resolve it read it.
     *
     * @param  Builder<ProviderBillingEntry>  $query
     * @return Builder<ProviderBillingEntry>
     */
    public static function narrowToSupplierActionable(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('billing_period_state'), BillingCycle::UNRESOLVED);
    }

    /**
     * @param  Builder<ProviderBillingEntry>  $query
     * @return list<int>
     */
    private function idsNeedingAttention(Builder $query): array
    {
        $ids = [];

        // Re-ordered by id alone: chunkById pages on the id, and an inherited
        // `recorded_at` order would let it skip rows between pages.
        self::candidates((clone $query)->reorder())
            ->chunkById(self::CHUNK, function ($entries) use (&$ids): void {
                foreach ($this->forMany($entries->all()) as $id => $reasons) {
                    if ($reasons !== []) {
                        $ids[] = $id;
                    }
                }
            });

        return $ids;
    }

    /**
     * The rows `reasonsFor()` could flag — see the class docblock for why every
     * row left out answers nothing.
     *
     * @param  Builder<ProviderBillingEntry>  $query
     * @return Builder<ProviderBillingEntry>
     */
    private static function candidates(Builder $query): Builder
    {
        return $query->where(function (Builder $candidate) use ($query): void {
            $candidate->where($query->qualifyColumn('match_state'), '<>', ProviderBillingEntry::MATCHED)
                ->orWhereNull($query->qualifyColumn('starlink_account_id'))
                ->orWhere($query->qualifyColumn('billing_period_state'), BillingCycle::UNRESOLVED);
        });
    }

    private static function cycleText(ProviderBillingEntry $entry): string
    {
        $detail = BillingCycleReasonText::arabic($entry->billing_period_reason);

        // The detail says WHY when the reason is one we recognise; the generic
        // fallback already says what to do, so it is not repeated after it.
        return $detail === BillingCycleReasonText::arabic(null)
            ? 'تعذّر تحديد دورة الفوترة لهذه الدفعة ويجب إعادة فحصها.'
            : 'تعذّر تحديد دورة الفوترة لهذه الدفعة ويجب إعادة فحصها: '.$detail.'.';
    }
}
