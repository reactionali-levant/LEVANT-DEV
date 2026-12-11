<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Models\StarlinkAccount;
use App\Modules\Accounts\Services\DeviceIdentityResolver;

/**
 * Does LEVANT's record of a device say what Starlink says, identifier by
 * identifier?
 *
 * ## Resolved is not synchronized
 *
 * `DeviceIdentityResolver` finds the account from ONE positive identifier and
 * lets the others be stale — the property that keeps a transferred or
 * re-kitted dish findable, and lets Provider Sync repair the stale ones. So
 * "this is M1696" and "LEVANT's serial, KIT and UT for M1696 are Starlink's"
 * are different facts: the owner changed M1696's stored KIT, Starlink still
 * named M1696 by its serial and UT, and the panel called the account
 * «مطابق» — true of the identity, silent about the KIT. This answers the
 * second fact, beside the first; it resolves nothing and writes nothing.
 *
 * ## One comparison semantics
 *
 * A stored and a live value are the SAME exactly when the resolver's own
 * lookup forms meet (`DeviceIdentityResolver::lookupForms`): a serial
 * trimmed and uppercased, a KIT trimmed, a UT with or without its `ut`
 * prefix. No raw string comparison, so a casing or a prefix is never a
 * "difference".
 *
 *   live value, stored the same      same
 *   live value, stored other/absent  different
 *   no live value                     unknown — a read that failed or a field
 *                                     Starlink did not report is not a
 *                                     mismatch, and never clears LEVANT's
 *
 * ## Whether a sync can repair it
 *
 * `physical_match` is `ProviderReconciler`'s own test: at least one
 * identifier is the same (it is the same dish, and a sync refreshes the stale
 * others), or LEVANT holds no physical identity at all (a sync populates it).
 * Otherwise the dish on the page is not the one LEVANT recorded, and a sync
 * refuses it as `physical_device_mismatch` — so the overall state is
 * `different_device`, never a "sync to fix it" mismatch. A Standby
 * reactivation reads LEVANT's recorded package only for a physical match: the
 * package of another dish's record is not this line's.
 *
 * A live identifier that belongs to ANOTHER account never reaches this: the
 * resolver refuses that as `identity_conflict` /
 * `device_registered_elsewhere`, fail-closed, before anything is compared.
 */
final readonly class DeviceIdentityComparison
{
    public const SAME = 'same';

    public const DIFFERENT = 'different';

    public const UNKNOWN = 'unknown';

    public const SYNCED = 'synced';

    public const MISMATCH = 'mismatch';

    /** Some identifier differs and none is the same: not the dish LEVANT recorded. */
    public const DIFFERENT_DEVICE = 'different_device';

    /** field => [property on ProviderDeviceIdentity, column] */
    private const FIELDS = [
        'serial' => ['dishSerialNumber', 'serial_number'],
        'kit' => ['kitNumber', 'kit_number'],
        'ut' => ['userTerminalId', 'ut_number'],
    ];

    /**
     * @param  array<string,array{state:string,provider:?string,stored:?string}>  $fields
     */
    private function __construct(public string $state, public array $fields, public bool $physicalMatch) {}

    public static function of(StarlinkAccount $account, ProviderDeviceIdentity $live): self
    {
        $fields = [];
        foreach (self::FIELDS as $field => [$property, $column]) {
            $provider = self::text($live->{$property});
            $stored = self::text($account->{$column});
            $liveForms = DeviceIdentityResolver::lookupForms($column, $provider);
            $storedForms = DeviceIdentityResolver::lookupForms($column, $stored);

            $state = match (true) {
                $liveForms === [] => self::UNKNOWN,
                array_intersect($liveForms, $storedForms) !== [] => self::SAME,
                default => self::DIFFERENT,
            };
            $fields[$field] = ['state' => $state, 'provider' => $provider, 'stored' => $stored];
        }

        $states = array_column($fields, 'state');
        $physicalMatch = in_array(self::SAME, $states, true)
            || array_filter(array_column($fields, 'stored'), static fn (?string $stored): bool => $stored !== null) === [];
        $overall = match (true) {
            in_array(self::DIFFERENT, $states, true) => $physicalMatch ? self::MISMATCH : self::DIFFERENT_DEVICE,
            $states === [self::SAME, self::SAME, self::SAME] => self::SYNCED,
            default => self::UNKNOWN,
        };

        return new self($overall, $fields, $physicalMatch);
    }

    /** @return array{state:string,physical_match:bool,fields:array<string,array{state:string,provider:?string,stored:?string}>} */
    public function toArray(): array
    {
        return ['state' => $this->state, 'physical_match' => $this->physicalMatch, 'fields' => $this->fields];
    }

    private static function text(mixed $value): ?string
    {
        $text = is_string($value) ? trim($value) : null;

        return $text === null || $text === '' ? null : $text;
    }
}
