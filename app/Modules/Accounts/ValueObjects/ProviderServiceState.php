<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use App\Modules\Accounts\Enums\ServiceStatus;
use InvalidArgumentException;

/**
 * What the provider says about the service, translated into the only two
 * LEVANT statuses a provider reading may produce.
 *
 * The owner's rule, and the whole of it:
 *
 *     Starlink active          ->  فعال
 *     any non-active state     ->  إيقاف مؤقت
 *
 * LEVANT does not keep Starlink's distinctions between suspended, paused and
 * inactive as separate statuses. An operator who wants to say WHY a device is
 * stopped writes an account note; nothing here invents one.
 *
 * ## Why this is a boundary and not a writer rule
 *
 * The provider writer used to store whatever word arrived. The ops report
 * spells the states `فعال`, `موقوف`, `إيقاف مؤقت` and `غير فعال`, so `موقوف`
 * — never an approved status — landed in `service_status` as new vocabulary,
 * and the retired `غير فعال` kept being written as though it were live. The
 * translation happens here, once, and the writer accepts only its two answers.
 *
 * ## A closed list, not a guess
 *
 * Words are compared after the same normalisation `ServiceStatus::match()`
 * uses (and lowercased, for the English spellings). A word on neither list is
 * refused rather than read as "not active": an unrecognised status is a
 * message somebody has to look at, not a stopped device. Notably absent is
 * `غير مفعل`, which is one word short of LEVANT's own `غير مفعل بعد` and must
 * never be mistaken for a provider state.
 */
final readonly class ProviderServiceState
{
    public const ERR_UNRECOGNISED = 'provider_status_unrecognised';

    /** @var list<string> */
    private const ACTIVE = ['فعال', 'active'];

    /** @var list<string> */
    private const NOT_ACTIVE = [
        'موقوف',
        'إيقاف مؤقت',
        'ايقاف مؤقت',
        'غير فعال',
        'inactive',
        'suspended',
        'paused',
        'stopped',
    ];

    /** The LEVANT status for Starlink's own active flag. */
    public static function fromActive(bool $active): ServiceStatus
    {
        return $active ? ServiceStatus::Active : ServiceStatus::Suspended;
    }

    /**
     * The LEVANT status for a provider status word.
     *
     * @throws InvalidArgumentException `provider_status_unrecognised`
     */
    public static function fromReportedWord(string $raw): ServiceStatus
    {
        $word = ServiceStatus::normalizedWord($raw);
        $word = $word === null ? null : mb_strtolower($word);

        return match (true) {
            in_array($word, self::ACTIVE, true) => ServiceStatus::Active,
            in_array($word, self::NOT_ACTIVE, true) => ServiceStatus::Suspended,
            default => throw new InvalidArgumentException(self::ERR_UNRECOGNISED),
        };
    }

    /**
     * The statuses a provider reading may produce — and therefore the only
     * ones the provider writer accepts. `جاهز للتفعيل`, `غير مفعل بعد` and the
     * other LEVANT decisions are never a provider's to set.
     *
     * @return list<ServiceStatus>
     */
    public static function producible(): array
    {
        return [ServiceStatus::Active, ServiceStatus::Suspended];
    }
}
