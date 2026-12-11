<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use Illuminate\Support\Facades\Log;

/**
 * Which LEVANT account a supplier payment is about.
 *
 * One definition, used by everything that needs it. It was two: the ledger's
 * الرقم column resolved a payment to an account through the stored link OR an
 * exact ACC match, while the invoice population read `$entry->account` and
 * nothing else.
 *
 * That difference was not cosmetic. A capture made before Data Entry created
 * the account leaves `starlink_account_id` null FOREVER — the ordinary order of
 * work, not an edge case — so the same row could print a resolved account
 * number while its classification, entity, Ameen code and financial value all
 * came back null. The invoice then filed a device with a known owner into
 * غير_مصنف.xlsx, and priced it at 130 because the account's own financial
 * value of 65 was invisible. Wrong workbook and wrong price on one line, and
 * the price is the half nobody would catch by eye.
 *
 * ## The precedence
 *
 * 1. **The stored link wins.** It names the account the payment was actually
 *    about. A Starlink transfer issues a new ACC for the same dish, so the
 *    live ACC can point somewhere else entirely — and September's payment is
 *    still September's account.
 * 2. **Otherwise one exact ACC match.** Exact, and TWO MATCHES COUNT AS NONE.
 *    `acc_number` is UNIQUE since the 2026-08-24 migration so this is defence
 *    in depth, but a unique index is a deployment fact rather than a language
 *    guarantee — it is absent mid-migration and on a restored estate, and
 *    picking whichever row came back first would attach another account's
 *    classification and price to somebody's payment.
 * 3. **Otherwise nothing.** The provider LOGIN is never used here. A billing
 *    mailbox holds many accounts, so its address identifies no device and
 *    cannot confer ownership, a classification, or a price. It may still
 *    produce a displayed NUMBER for a direct capture — that is
 *    `ProviderBillingAccountNumberResolver`'s business and a strictly weaker
 *    claim than this one.
 *
 * It reads and never writes, and it never widens a scope: the account is
 * consulted only to answer a question about an entry the caller already holds.
 */
final readonly class ProviderBillingLeventAccountResolver
{
    public function resolve(ProviderBillingEntry $entry): ?StarlinkAccount
    {
        return $this->resolveMany([$entry])[(int) $entry->id] ?? null;
    }

    /**
     * Every entry in one pass — two queries for the batch, not two per row.
     *
     * The export chunks thousands of rows through here and an invoice period
     * can hold seven hundred; resolving row by row would put two queries behind
     * every line of the workbook.
     *
     * @param  iterable<ProviderBillingEntry>  $entries
     * @param  list<string>  $with  relations to eager-load on the resolved accounts
     * @return array<int,StarlinkAccount> keyed by entry id; absent means unresolved
     */
    public function resolveMany(iterable $entries, array $with = []): array
    {
        $entries = is_array($entries) ? $entries : iterator_to_array($entries);
        if ($entries === []) {
            return [];
        }

        $ids = [];
        $accs = [];
        foreach ($entries as $entry) {
            if ($entry->starlink_account_id !== null) {
                $ids[(int) $entry->starlink_account_id] = true;
            }
            if (is_string($entry->acc_snapshot) && $entry->acc_snapshot !== '') {
                $accs[$entry->acc_snapshot] = true;
            }
        }

        $byId = $this->accountsById(array_keys($ids), $with);
        $byAcc = $this->accountsByAccNumber(array_keys($accs), $with);

        $resolved = [];
        foreach ($entries as $entry) {
            $account = $entry->starlink_account_id !== null
                ? ($byId[(int) $entry->starlink_account_id] ?? null)
                : null;

            if ($account === null && is_string($entry->acc_snapshot) && $entry->acc_snapshot !== '') {
                $account = $byAcc[$entry->acc_snapshot] ?? null;
            }

            if ($account !== null) {
                $resolved[(int) $entry->id] = $account;
            }
        }

        return $resolved;
    }

    /**
     * @param  list<int>  $ids
     * @param  list<string>  $with
     * @return array<int,StarlinkAccount>
     */
    private function accountsById(array $ids, array $with): array
    {
        if ($ids === []) {
            return [];
        }

        return StarlinkAccount::query()
            ->when($with !== [], fn ($query) => $query->with($with))
            ->whereIn('id', $ids)
            ->get()
            ->keyBy(fn (StarlinkAccount $account): int => (int) $account->id)
            ->all();
    }

    /**
     * @param  list<string>  $accs
     * @param  list<string>  $with
     * @return array<string,StarlinkAccount>
     */
    private function accountsByAccNumber(array $accs, array $with): array
    {
        if ($accs === []) {
            return [];
        }

        $map = [];
        $ambiguous = [];

        StarlinkAccount::query()
            ->when($with !== [], fn ($query) => $query->with($with))
            ->whereIn('acc_number', $accs)
            ->get()
            ->each(function (StarlinkAccount $account) use (&$map, &$ambiguous): void {
                $acc = (string) $account->acc_number;
                if (array_key_exists($acc, $map)) {
                    unset($map[$acc]);
                    $ambiguous[$acc] = true;

                    return;
                }
                if (! array_key_exists($acc, $ambiguous)) {
                    $map[$acc] = $account;
                }
            });

        if ($ambiguous !== []) {
            /*
             * Reported rather than silently absorbed: the row reads as
             * unresolved, which is indistinguishable from an account Data Entry
             * has not created yet, and those two want opposite responses. One
             * line per batch rather than per row.
             */
            Log::warning('provider_billing.account_number.ambiguous_acc', [
                'acc_numbers' => array_keys($ambiguous),
            ]);
        }

        return $map;
    }
}
