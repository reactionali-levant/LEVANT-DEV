<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;

/**
 * رمز الأمين for a page or a file of ledger rows.
 *
 * The account's identifier in الأمين, the company's external accounting
 * program. It is on the ledger because the manager reconciles this file against
 * that program, and it is in one class because the page and the export show the
 * same column — two copies of this lookup would eventually disagree about which
 * rows have a code.
 *
 * ## It is SENSITIVE and this class does not enforce that
 *
 * `ameen_code` is in `StarlinkAccount::SENSITIVE_FIELDS`, and
 * `starlink-accounts.sensitive-fields.view` was deliberately revoked from the
 * `billing` role — the supplier's — because it exposes the estate's financial
 * columns. The permission check lives at each CALL SITE, where the actor is
 * known, and this is never called without it. Stated here because a resolver
 * that looks like it handles its own authorization is one somebody will call
 * from a third place without checking.
 *
 * ## Reached the same two ways as الرقم
 *
 * Deliberately identical to `ProviderBillingAccountNumberResolver`: the two
 * columns sit beside each other, and a row showing a business number with an
 * empty Ameen code — because one lookup followed the stored link and the other
 * did not — would read as missing data rather than as a different rule.
 */
final readonly class ProviderBillingAmeenCodes
{
    /**
     * @param  list<ProviderBillingEntry>  $entries
     * @param  array<int,ResolvedAccountNumber>  $resolvedNumbers  keyed by entry id
     * @return array<int,string|null> keyed by ENTRY id
     */
    public function forEntries(array $entries, array $resolvedNumbers = []): array
    {
        $ids = [];
        $accs = [];
        foreach ($entries as $entry) {
            if ($entry->starlink_account_id !== null) {
                $ids[] = (int) $entry->starlink_account_id;
            }
            if (is_string($entry->acc_snapshot) && $entry->acc_snapshot !== '') {
                $accs[] = $entry->acc_snapshot;
            }
        }

        /*
         * The third route: the number the row already DISPLAYS.
         *
         * A direct capture has no mailbox and frequently no linked account —
         * the ACC was captured before Data Entry created the record, or a
         * transfer moved it — so the two routes above miss and the cell came
         * back blank on exactly the rows a new activation produces.
         *
         * But الرقم resolves for those rows, and it IS
         * `starlink_accounts.account_number`, which is the key every Ameen code
         * was imported against. The data was never missing; it was unreachable.
         *
         * Only for entries the first two routes cannot answer, so a linked
         * account always wins — a transfer moves an ACC and the linked account
         * is still the one the payment was for.
         */
        $numbers = [];
        foreach ($entries as $entry) {
            if ($entry->starlink_account_id !== null) {
                continue;
            }
            $number = $resolvedNumbers[(int) $entry->id]->number ?? null;
            if (is_string($number) && $number !== '') {
                $numbers[] = $number;
            }
        }

        if ($ids === [] && $accs === [] && $numbers === []) {
            return [];
        }

        $accounts = StarlinkAccount::query()
            ->where(function ($q) use ($ids, $accs, $numbers): void {
                if ($ids !== []) {
                    $q->whereIn('id', array_values(array_unique($ids)));
                }
                if ($accs !== []) {
                    $q->orWhereIn('acc_number', array_values(array_unique($accs)));
                }
                if ($numbers !== []) {
                    // EXACT values only. No prefix, no LIKE, no normalisation:
                    // `M59` must never answer for `M590`.
                    $q->orWhereIn('account_number', array_values(array_unique($numbers)));
                }
            })
            ->get(['id', 'acc_number', 'account_number', 'ameen_code']);

        $byId = [];
        $byAcc = [];
        $byNumber = [];
        foreach ($accounts as $account) {
            $byId[(int) $account->id] = $account->ameen_code;
            $acc = (string) $account->acc_number;
            if ($acc !== '') {
                // Two accounts on one ACC is a data-integrity stop elsewhere;
                // here it means neither answers, exactly as the number resolver
                // treats an ambiguous match.
                $byAcc[$acc] = array_key_exists($acc, $byAcc) ? null : $account->ameen_code;
            }
            $number = (string) $account->account_number;
            if ($number !== '') {
                // Same rule. `account_number` is the estate's business key and
                // is meant to be unique; where it is not, two accounts answer
                // and neither is this row's. A wrong Ameen code in a
                // reconciliation column is worse than an empty one — an empty
                // cell is visibly missing and a wrong one is not.
                $byNumber[$number] = array_key_exists($number, $byNumber) ? null : $account->ameen_code;
            }
        }

        $out = [];
        foreach ($entries as $entry) {
            if ($entry->starlink_account_id !== null) {
                // The stored link first: it still answers for a row whose ACC a
                // Starlink transfer has since moved.
                $out[(int) $entry->id] = $byId[(int) $entry->starlink_account_id] ?? null;

                continue;
            }

            // Then an exact ACC match, for a row captured before Data Entry
            // created the account.
            $code = $byAcc[(string) $entry->acc_snapshot] ?? null;

            if ($code === null) {
                // Then the number the row displays — see above.
                $number = $resolvedNumbers[(int) $entry->id]->number ?? null;
                $code = is_string($number) ? ($byNumber[$number] ?? null) : null;
            }

            $out[(int) $entry->id] = $code;
        }

        return $out;
    }
}
