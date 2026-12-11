<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services;

use App\Modules\Accounts\Enums\ServiceStatus;

/**
 * The owner's status-derived cell colours — presentation, never business
 * state.
 *
 * Two surfaces read this one table: the accounts page (via the mirrored
 * `resources/js/api/serviceStatusColors.ts`, contract-tested against this
 * file) and the XLSX export. The RGB values are stored exactly as the owner
 * specified them; `argb()` prepends the opaque alpha only where the XLSX
 * stylesheet demands it. Unspecified cells get NO fill — `جاهز للتفعيل`
 * and every legacy value included — and nothing here invents a colour.
 *
 * `row_color` is the operator-authored whole-row highlight and a different
 * concept entirely; this class never reads or writes it.
 */
final readonly class ServiceStatusCellPalette
{
    /**
     * status => [account-number cell RGB, status cell RGB], null = no fill.
     *
     * @var array<string, array{?string, ?string}>
     */
    private const FILLS = [
        'فعال' => ['BF8F00', '00B050'],
        'إيقاف مؤقت' => ['ED7D31', 'ED7D31'],
        'محظور' => ['C00000', 'C00000'],
        'غير مفعل بعد' => ['92D050', null],
        'مفعل من قبل الجهة' => ['305496', '305496'],
    ];

    public static function accountNumberFill(?string $serviceStatus): ?string
    {
        return self::fillsFor($serviceStatus)[0];
    }

    public static function statusFill(?string $serviceStatus): ?string
    {
        return self::fillsFor($serviceStatus)[1];
    }

    /** An XLSX fill takes ARGB; the owner's constant stays RGB. */
    public static function argb(string $rgb): string
    {
        return 'FF'.$rgb;
    }

    /** @return array{?string, ?string} */
    private static function fillsFor(?string $serviceStatus): array
    {
        // The same canonicaliser every write path uses, so a stored
        // hamza-less legacy row still finds its colour.
        $canonical = ServiceStatus::canonical($serviceStatus);

        return $canonical === null ? [null, null] : (self::FILLS[$canonical] ?? [null, null]);
    }
}
