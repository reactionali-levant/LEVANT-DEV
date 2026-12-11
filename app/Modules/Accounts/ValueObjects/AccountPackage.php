<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * What `starlink_accounts.package` means, and how it is written for a human.
 *
 * ## One authority for a label that now has three audiences
 *
 * The column has existed since the activation workflow started writing it and
 * was never presented anywhere. The owner asked for it on the web table, in the
 * account API and on both Telegram lookup cards — three surfaces, and three
 * places to spell «غير محدود» slightly differently.
 *
 * So the label lives here. The API resource sends the RAW stored value and this
 * renders it for the surfaces that render text; the SPA maps the same raw
 * values in `accountColumns.tsx`, which is the one duplication that cannot be
 * removed without shipping Arabic from PHP into a React table. `AccountPackageTest`
 * pins the labels so the views cannot drift silently.
 *
 * ## Why this is not `ActivationPackage`
 *
 * `App\Modules\StarlinkIntake\Enums\ActivationPackage` is the WRITE side: the
 * activation workflow chooses a package and stores its value. This is the READ
 * side, and it lives in `Accounts` because the column does.
 *
 * Importing the intake enum here would point a dependency the wrong way —
 * `TelegramAccountLookup` has no reason to know the intake module exists, and
 * `Accounts` references it today only from console commands and seeders, never
 * from a resource. `AccountPackageTest` asserts the two vocabularies match
 * case for case. A commercial package's exact name comes from its frozen
 * activation snapshot; this class provides a safe generic label for account
 * lists.
 *
 * ## Null is not a package
 *
 * Most of the estate predates the workflow that writes this column, and an
 * account activated before it carries null. That is "nobody recorded one",
 * which is a different fact from any package, and it renders as the dash every
 * other unknown field in this system uses. It is never inferred from
 * `financial_status`, from billing, from a payment or from the latest request —
 * those describe what somebody PAID, and a plan is not a payment.
 *
 * The column is not the only record of the plan, though. Provider Sync writes
 * LEVANT's own plan value (65 / 130) from Starlink's product identity. Which
 * of the two a surface reads first is that surface's ruling: plan change and
 * the Extension's panel read `StoredPlan` (the synced value first, owner
 * 2026-10-03); the lookup card reads a known `package` first and the synced
 * value only as its fallback (owner, 2026-10-14). This class only names a
 * package; it does not choose one.
 */
final readonly class AccountPackage
{
    /** The raw values the activation workflow stores. */
    public const ONE_HUNDRED_GB = '100gb';

    public const UNLIMITED = 'unlimited';

    /** The account's selected dynamic plan (its name lives on the account). */
    public const COMMERCIAL = 'commercial';

    /** What an unrecorded package looks like on every surface. */
    public const UNKNOWN_LABEL = '—';

    /**
     * The two known values, in the order a human would list them.
     *
     * @var array<string,string>
     */
    private const LABELS = [
        self::ONE_HUNDRED_GB => '100 GB',
        self::UNLIMITED => 'غير محدود',
        self::COMMERCIAL => 'الباقة التجارية المختارة',
    ];

    /**
     * The label for a stored value, or the dash.
     *
     * Tolerant of case and surrounding whitespace because the column is a
     * plain string rather than an enum cast — a value that arrived through an
     * import or a historical write is still the same package. It is NOT
     * tolerant of anything else: an unrecognised value renders as unknown
     * rather than being echoed back, so a stray string cannot reach a customer
     * card looking like a plan we sell.
     */
    public static function label(?string $stored): string
    {
        return self::LABELS[self::normalise($stored)] ?? self::UNKNOWN_LABEL;
    }

    /** Is this a recognized account package value? */
    public static function isKnown(?string $stored): bool
    {
        return array_key_exists(self::normalise($stored), self::LABELS);
    }

    /** @return array<string,string> raw value => label */
    public static function all(): array
    {
        return self::LABELS;
    }

    private static function normalise(?string $stored): string
    {
        return mb_strtolower(trim((string) $stored));
    }
}
