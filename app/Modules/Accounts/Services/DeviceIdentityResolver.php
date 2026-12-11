<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\ValueObjects\AccountIdentifier;
use App\Modules\Accounts\ValueObjects\ProviderDeviceIdentity;
use App\Modules\Accounts\ValueObjects\SerialNumber;
use App\Modules\Accounts\ValueObjects\UserTerminalId;
use Illuminate\Database\Eloquent\Builder;

/**
 * The LEVANT account a physical Starlink terminal belongs to.
 *
 * ## Why this exists next to AccountIdentifierResolver rather than inside it
 *
 * That class answers a different question: "a human typed ONE identifier,
 * which account is it?" — so it tries every column and fails closed on
 * cross-column ambiguity, which is right for a search box and for the lookup
 * bot.
 *
 * This answers "the provider handed me THREE identifiers of KNOWN types, which
 * account is the device?" Each value belongs to exactly one column, they are
 * ranked, and two of them disagreeing is a data-integrity fact rather than an
 * ambiguous search. Folding that into the other class would make both questions
 * harder to read and would give a search box a priority order it has no use for.
 *
 * Both share the rule that matters: **scope before match, always.** The base
 * query IS the authorisation boundary and this class adds none.
 *
 * ## The order, and what it is not for
 *
 *     1. dishSerialNumber -> serial_number   strongest, survives a transfer
 *     2. serialNumber     -> kit_number      fallback
 *     3. userTerminalId   -> ut_number       last fallback
 *
 * The order applies when a higher identifier is **not found**. It is not a way
 * to settle a disagreement: if the serial names one account and the KIT names
 * another, both came off one terminal, so at least one stored value is wrong
 * and the honest answer is a refusal. Preferring the serial there would write a
 * billing mailbox onto an account the rest of the evidence disputes, and
 * nothing downstream could tell.
 *
 * ## ACC is never read
 *
 * Not as a fallback, not as a tie-break. A transferred device keeps its dish
 * and gets a new `accountReferenceId`, so ACC identifies a device only until
 * the first time it matters.
 */
final class DeviceIdentityResolver
{
    /** No identifier this caller can see matched anything. */
    public const NOT_FOUND = 'identity_not_found';

    /** Two identifiers off one terminal named different accounts. */
    public const CONFLICT = 'identity_conflict';

    /**
     * Column by priority, with the normaliser that column's writers use.
     *
     * Reading the normaliser from the same value objects the writers use is
     * what makes a lookup and a stored value meet: a serial is trimmed and
     * uppercased, a KIT is trimmed only and keeps the provider's own casing,
     * and a UT is either of its two spellings (`UserTerminalId`).
     *
     * @var array<string,string>
     */
    private const COLUMN_FOR = [
        'dishSerialNumber' => 'serial_number',
        'kitNumber' => 'kit_number',
        'userTerminalId' => 'ut_number',
    ];

    /**
     * @param  Builder<StarlinkAccount>  $base  an ALREADY-SCOPED query; cloned, never mutated
     */
    public function resolve(Builder $base, ProviderDeviceIdentity $identity): DeviceIdentityResolution
    {
        /** @var array<string,StarlinkAccount> $found column => account, in priority order */
        $found = [];

        foreach (self::COLUMN_FOR as $property => $column) {
            $forms = self::lookupForms($column, $identity->{$property});
            if ($forms === []) {
                continue;
            }

            $account = $this->matchOne($base, $column, $forms);
            if ($account !== null) {
                $found[$column] = $account;
            }
        }

        if ($found === []) {
            return DeviceIdentityResolution::notFound();
        }

        /*
         * Disagreement is checked across everything that resolved, before the
         * priority order is allowed to pick a winner. Doing it the other way
         * round — take the highest, then look — is the same code with the
         * conflict rule quietly disabled.
         */
        $owners = array_map(static fn (StarlinkAccount $account): int => (int) $account->getKey(), $found);
        if (count(array_unique($owners)) > 1) {
            return DeviceIdentityResolution::conflict(array_keys($found), $owners);
        }

        $column = (string) array_key_first($found);

        return DeviceIdentityResolution::matched($found[$column], $column, $owners);
    }

    /**
     * One column, one terminal, at most one row.
     *
     * `LOWER(col) = ?` matches the way MySQL's case-insensitive collation
     * already compares while staying portable to the case-sensitive SQLite
     * test driver — the same compromise `AccountIdentifierResolver` makes, for
     * the same reason. Every form is compared EXACTLY; more than one form only
     * ever means more than one spelling of the same value.
     *
     * `limit(2)` rather than `first()`: every one of these columns carries a
     * UNIQUE index, so two rows is impossible for one spelling. Two spellings
     * of one UT on two different rows is not impossible — the index compares
     * strings, not terminals — and that, like a dropped index, returns nothing:
     * the lookup fails closed instead of silently billing whichever row the
     * database happened to order first.
     *
     * @param  Builder<StarlinkAccount>  $base
     * @param  list<string>  $forms  lowercase, non-empty
     */
    private function matchOne(Builder $base, string $column, array $forms): ?StarlinkAccount
    {
        $rows = (clone $base)
            ->where(function (Builder $query) use ($column, $forms): void {
                foreach ($forms as $form) {
                    $query->orWhereRaw('LOWER('.$column.') = ?', [$form]);
                }
            })
            ->limit(2)
            ->get();

        return $rows->count() === 1 ? $rows->first() : null;
    }

    /**
     * The lowercase spellings to look this column up by — empty when there is
     * nothing to look up.
     *
     * A terminal id arrives from Starlink without the `ut` prefix the estate
     * usually stores, and until this read `UserTerminalId` the raw value never
     * met the stored one: the ops report and the billing reservation fell back
     * to the serial and the KIT without saying so.
     *
     * Public because "is this stored value the same identifier as that live
     * one" must have exactly this answer wherever it is asked —
     * `DeviceIdentityComparison` compares through it, so the panel cannot
     * call a value different that this lookup would have matched.
     *
     * @return list<string>
     */
    public static function lookupForms(string $column, ?string $raw): array
    {
        if ($column === 'ut_number') {
            return UserTerminalId::lookupForms($raw);
        }

        $value = $column === 'serial_number'
            ? SerialNumber::normalize((string) $raw)
            : (string) AccountIdentifier::normalize($raw);

        return $value === '' ? [] : [mb_strtolower($value)];
    }
}
