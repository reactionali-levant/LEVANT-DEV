<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ProviderBilling;

use App\Modules\Accounts\Models\ProviderBillingEntry;
use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\ProviderLoginAccountNumber;

/**
 * الرقم — the business number behind a captured ACC.
 *
 * The ledger could say WHETHER a payment matched an account and never WHICH
 * one, so checking a month against the supplier's invoices meant looking every
 * ACC up by hand. This answers it once, on the server, for every consumer.
 *
 * ## Why the server and not the page
 *
 * Three surfaces read this ledger — the finance workspace, the supplier's view
 * and the XLSX export — and a fourth will. A rule implemented in React would be
 * absent from the export, which is the copy people actually reconcile against,
 * and a second implementation there would be free to disagree with the first.
 * So the server decides both the number and its provenance, and every consumer
 * renders what it is given.
 *
 * ## Two sources, in this order
 *
 * **The LEVANT record, always, when there is one.** It is what every other
 * screen, export and report in the platform files this device under. A derived
 * value must never be able to contradict it.
 *
 * It is reached two ways, and both are the same source: the link the capture
 * stored, and a live exact match on the ACC. The stored link answers for a row
 * whose ACC has since been moved by a transfer — it names the account the
 * payment was actually about. The live match answers for a row captured before
 * Data Entry created the account, which is the ordinary order of work and
 * leaves that link null forever. Between them there is no row that resolves
 * today and stops resolving tomorrow, and no reconciliation job: an account
 * appearing IS the reconciliation.
 *
 * That precedence is NOT implemented here. It lives in
 * `ProviderBillingLeventAccountResolver`, because the invoice population needs
 * the same answer — which classification, which price — and a second
 * implementation there was free to disagree with this one. It did: the
 * population read `$entry->account` alone, so a payment captured before Data
 * Entry showed a number from here and no classification from there. One
 * primitive means that divergence is not expressible.
 *
 * **The provider login, for DIRECT operations only.** See the guard below.
 *
 * ## The guard
 *
 * A billing mailbox holds many accounts. Its login therefore names none of
 * them, and `bg.13` rendered in a column headed الرقم would put a mailbox where
 * a device belongs — on the screen people use to check invoices.
 *
 * So derivation is allowed only for the two operations that are, by
 * definition, one account each. A null operation type is not evidence of
 * anything and fails closed with the rest: those rows predate the
 * classification and could be mailbox payments.
 *
 * `ProviderLoginAccountNumber` would refuse `bg.13` on its own. The two layers
 * are independent on purpose — the parser guards the address shape, this guards
 * what the row MEANS, and a mailbox provisioned under a personal-looking
 * address would defeat the first alone.
 *
 * ## What it never does
 *
 * Write. Match fuzzily. Pick a row when two answer. Read an account the caller
 * could not already have reached through the entry they hold.
 */
final readonly class ProviderBillingAccountNumberResolver
{
    /** The account exists in LEVANT and this is the number it is filed under. */
    public const SOURCE_LEVENT = 'levent_match';

    /** No LEVANT row; read out of the Starlink login the payment was made from. */
    public const SOURCE_LOGIN = 'provider_login';

    /** Neither source could answer safely. */
    public const SOURCE_NOT_FOUND = 'not_found';

    public function __construct(
        private ProviderBillingLeventAccountResolver $accounts = new ProviderBillingLeventAccountResolver,
    ) {}

    public function resolve(ProviderBillingEntry $entry): ResolvedAccountNumber
    {
        return $this->resolveMany([$entry])[(int) $entry->id] ?? ResolvedAccountNumber::notFound();
    }

    /**
     * Every entry in one pass — two queries for the batch, not two per row.
     *
     * The export chunks thousands of rows through here and the workspace pages
     * fifty at a time; resolving row by row would put a query behind each cell
     * of a column.
     *
     * @param  iterable<ProviderBillingEntry>  $entries
     * @return array<int,ResolvedAccountNumber> keyed by entry id
     */
    public function resolveMany(iterable $entries): array
    {
        $entries = is_array($entries) ? $entries : iterator_to_array($entries);
        if ($entries === []) {
            return [];
        }

        return $this->resolveWith($entries, $this->accounts->resolveMany($entries));
    }

    /**
     * The same answer from accounts the caller already resolved, so a page that
     * also needs them for `ProviderBillingAttention` resolves them once.
     *
     * @param  list<ProviderBillingEntry>  $entries
     * @param  array<int,StarlinkAccount>  $accounts  keyed by entry id, from `ProviderBillingLeventAccountResolver`
     * @return array<int,ResolvedAccountNumber> keyed by entry id
     */
    public function resolveWith(array $entries, array $accounts): array
    {
        $resolved = [];
        foreach ($entries as $entry) {
            $resolved[(int) $entry->id] = $this->resolveOne($entry, $accounts[(int) $entry->id] ?? null);
        }

        return $resolved;
    }

    private function resolveOne(ProviderBillingEntry $entry, ?StarlinkAccount $account): ResolvedAccountNumber
    {
        $number = $account === null ? '' : (string) $account->account_number;

        if ($number !== '') {
            return ResolvedAccountNumber::fromLevent($number);
        }

        if (! in_array($entry->operation_type, ProviderBillingEntry::DIRECT_OPERATIONS, true)) {
            return ResolvedAccountNumber::notFound();
        }

        $derived = ProviderLoginAccountNumber::derive($entry->provider_login_snapshot);

        return $derived === null
            ? ResolvedAccountNumber::notFound()
            : ResolvedAccountNumber::fromLogin($derived);
    }
}
