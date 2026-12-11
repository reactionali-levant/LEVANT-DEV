<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Enums;

use Normalizer;

/**
 * The service statuses the owner approved for Activation V2, and the only
 * values a new write may set. The cases below are the list; this sentence
 * deliberately does not count them, because it said "six" for a while after
 * `محجوز للنقل` made it seven. `service_status` is the business source of
 * truth for activation eligibility:
 *
 *   جاهز للتفعيل  → free stock; may receive a previously unknown serial
 *   غير مفعل بعد  → a known serial, eligible to be activated directly
 *   anything else → not activation-eligible
 *
 * ## Canonicalisation is deliberate and closed
 *
 * `match()` trims, collapses internal whitespace, NFC-normalises, strips
 * tatweel and harakat, and applies the explicit alias table below. That is a
 * reversal of the earlier rule that a missing hamza was a different value:
 * the owner decided `ايقاف مؤقت` IS `إيقاف مؤقت`, entered on a keyboard that
 * types it differently, and new writes should store the canonical form.
 *
 * What did not reverse: there is no fuzzy matching. The alias table is a
 * closed list changed only in code review, and anything it does not name is
 * refused — `فعالة` is a mistake to report, never a status to guess.
 *
 * ## The two retired statuses
 *
 * `محجوز` (the never-completed inventory-intent rollout) and `غير فعال` are
 * legacy data now: rows that hold them keep them, re-sending a stored value
 * unchanged stays allowed (`ServiceStatusTransitionService::approve()`), and
 * owner-reviewed batches migrate them deliberately. They are named as
 * constants below so compatibility readers spell them once.
 */
enum ServiceStatus: string
{
    case Suspended = 'إيقاف مؤقت';
    case ReadyForActivation = 'جاهز للتفعيل';
    case NotYetActivated = 'غير مفعل بعد';
    case Active = 'فعال';
    case Blocked = 'محظور';
    case ActivatedByEntity = 'مفعل من قبل الجهة';
    /*
     * An OPERATIONAL hold, not inventory that may be activated.
     *
     * The device is spoken for because it is being moved, so it must not be
     * drawn from the ready pool — and nothing here makes it eligible. Activation
     * asks for `جاهز للتفعيل` or `غير مفعل بعد` BY NAME
     * (`ActivationSerialResolver`, `ActivationInventoryReadinessService`), never
     * "is this a member of the enum", so adding a case cannot widen eligibility.
     *
     * Distinct from the retired `محجوز` below: that was an abandoned
     * inventory-intent rollout, this is a live word the owner uses.
     */
    case ReservedForTransfer = 'محجوز للنقل';

    /** Retired vocabulary, kept spellable for compatibility readers. */
    public const LEGACY_RESERVED = 'محجوز';

    public const LEGACY_INACTIVE = 'غير فعال';

    /**
     * Known harmless spelling variants → the canonical case.
     *
     * Keys are stored post-normalisation (trimmed, collapsed, NFC, stripped),
     * so lookup happens on the same form matching does.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        // Hamza-less alef: the spelling production carried before the
        // vocabulary existed.
        'ايقاف مؤقت' => 'إيقاف مؤقت',
    ];

    /**
     * The approved status this raw string is, or null when it is not one.
     */
    public static function match(?string $raw): ?self
    {
        $normalized = self::normalizeRaw($raw);
        if ($normalized === null) {
            return null;
        }

        return self::tryFrom(self::ALIASES[$normalized] ?? $normalized);
    }

    /** The stored (canonical) form of this raw value, or null when refused. */
    public static function canonical(?string $raw): ?string
    {
        return self::match($raw)?->value;
    }

    /** True when this raw value is one of the approved ones, whatever its form. */
    public static function isApproved(?string $raw): bool
    {
        return self::match($raw) !== null;
    }

    /**
     * Whether this raw value is the retired `محجوز`.
     *
     * Compatibility reader for code that still branches on the old
     * inventory-intent word while its rewrite lands. Compares on the same
     * normalised form `match()` uses, so `' محجوز '` still answers true.
     */
    public static function isReservedIntent(?string $raw): bool
    {
        return self::normalizeRaw($raw) === self::LEGACY_RESERVED;
    }

    /** @return list<string> the approved values, in the owner's order */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * The same normalised form `match()` compares on, for a reader that keeps
     * its own closed word list — `ProviderServiceState` — so a provider word
     * and a LEVANT status are cleaned by one rule rather than two.
     */
    public static function normalizedWord(?string $raw): ?string
    {
        return self::normalizeRaw($raw);
    }

    /**
     * The shared normalisation: trim (Unicode-aware), collapse internal
     * whitespace runs, NFC, strip tatweel and harakat. Null for empty input.
     */
    private static function normalizeRaw(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = preg_replace('/^[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+|[\s\x{00A0}\x{200E}\x{200F}\x{FEFF}]+$/u', '', $raw);
        if (! is_string($value) || $value === '') {
            return null;
        }

        $value = preg_replace('/[\s\x{00A0}]+/u', ' ', $value);
        if (! is_string($value)) {
            return null;
        }

        $value = Normalizer::normalize($value, Normalizer::FORM_C);
        if (! is_string($value) || $value === '') {
            return null;
        }

        // Tatweel (U+0640) and harakat (U+064B–U+0652): decoration on a
        // status word, never meaning. None of the approved values carries either.
        $value = preg_replace('/[\x{0640}\x{064B}-\x{0652}]/u', '', $value);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
