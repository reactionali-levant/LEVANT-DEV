<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

/**
 * LEVANT's own amount for a Starlink plan, decided by the plan's IDENTITY.
 *
 *     Roam Unlimited  ->  130.00
 *     Roam 100GB      ->   65.00
 *     anything else   ->   null (unknown — never guessed)
 *
 * These are LEVANT's figures, not Starlink's price. The provider charges 45,
 * 95 or 115 in one currency or another and changes it; none of that is read
 * here. A description like "Roam Unlimited - 100 EUR" contains a 100 and is
 * still Unlimited, because the 100 is not followed by a gigabyte word.
 *
 * The server twin of `extension/ops/report-values.js` `financialStatusFor()`,
 * which stays for the legacy Telegram report. Direct sync receives the raw
 * `productId` and `productDescription` and decides here, so the extension is
 * never the authority for a financial value.
 *
 * `classify()` is the one decision and says HOW it knows
 * (`ProviderPlanClassification`): by an id in KNOWN_PRODUCT_IDS, or by the
 * description alone. Every other method delegates to it. Display, comparison
 * and a sync's 65 / 130 take either; a provider WRITE — «تغيير الباقة», a
 * Standby reactivation — takes only a known id.
 */
final readonly class ProviderPlanValue
{
    public const UNLIMITED = '130.00';

    public const ONE_HUNDRED_GB = '65.00';

    /**
     * Starlink's Standby product. Not a plan LEVANT prices, and not a plan at
     * all in LEVANT's sense: a line sits on it for minutes, as the bridge an
     * employee uses to reach a plan the stopped line was not offered.
     */
    public const STANDBY_PRODUCT_ID = 'cy-standby-mode';

    /**
     * Product ids proven against a real account. An id the provider assigns
     * and does not localise is the strongest identity there is, so it wins over
     * the description. Only ids somebody has actually seen are listed.
     *
     * This map is also the provider-WRITE allow-list (0.10.8): a product named
     * only by its description is never written to. A new catalogue's id is
     * added here after a read-only capture of a real account shows it — never
     * inferred from a naming pattern, and never in the extension.
     */
    private const KNOWN_PRODUCT_IDS = [
        'cy-consumer-subscription-roam-100' => self::ONE_HUNDRED_GB,
        // Offered as the 100GB plan in a live change-options read (2026-09-27).
        // The old id stays: accounts subscribed before the -0526 catalogue
        // still report it.
        'cy-consumer-subscription-roam-100-0526' => self::ONE_HUNDRED_GB,
        // Live-verified on a Roam Unlimited account (2026-09-26).
        'cy-consumer-subscription-mini-mobile-regional-increased-0526' => self::UNLIMITED,
        // Starlink's `gr-` catalogue, read only on M1696 (2026-10-04): the
        // change-options offered «التجوال - 100 غيغابايت» now and next cycle at
        // 45, and named the line's own product «التجوال - غير محدود», offered
        // now only at 95. `gr-standby-mode`, the Residential plans and the
        // terminal fees in the same read are none of LEVANT's plans.
        'gr-consumer-subscription-roam-100-0526' => self::ONE_HUNDRED_GB,
        'gr-consumer-subscription-mini-mobile-regional-increased-0526' => self::UNLIMITED,
    ];

    /**
     * The known-id → LEVANT-amount map, read-only, for callers that must stay
     * exactly in step with the provider-write allow-list rather than restate
     * it — the dynamic-plans legacy seeder reads this so it can never invent or
     * drift from an id. Pure accessor; it changes no classification behaviour.
     *
     * @return array<string,string>
     */
    public static function knownProductIds(): array
    {
        return self::KNOWN_PRODUCT_IDS;
    }

    /** تجوال — the substring shared by التجوال and تجوال. */
    private const ROAM_AR = "\u{062A}\u{062C}\u{0648}\u{0627}\u{0644}";

    /** غير محدود, the space optional because both spellings have been observed. */
    private const UNLIMITED_AR = '/\x{063A}\x{064A}\x{0631}\s*\x{0645}\x{062D}\x{062F}\x{0648}\x{062F}/u';

    /** 100 followed by giga / jiga / jeeqa, optionally بايت. */
    private const HUNDRED_GB_AR = '/100\s*[\x{063A}\x{062C}][\x{064A}\x{06CC}][\x{063A}\x{062C}\x{0642}]\x{0627}(?:\x{0628}\x{0627}\x{064A}\x{062A})?/u';

    /**
     * Which plan the product is, and how that is known: a known id first —
     * it wins over any description — then the description's words, else
     * unknown.
     */
    public static function classify(?string $productId, ?string $productDescription): ProviderPlanClassification
    {
        // Trusted only exactly as captured. An id that matches a known one
        // only once normalised (another case, a stray space, a look-alike
        // dash) still names that plan for display, comparison and a sync,
        // but it is not the id anybody saw, so no write is made on it.
        $exact = $productId === null ? null : (self::KNOWN_PRODUCT_IDS[$productId] ?? null);
        if ($exact !== null) {
            return ProviderPlanClassification::knownProductId($exact);
        }
        $byId = self::KNOWN_PRODUCT_IDS[self::normalize($productId)] ?? null;
        if ($byId !== null) {
            return ProviderPlanClassification::description($byId);
        }
        // A Priority product (M2049, 2026-10-31) is no 65 / 130 plan whatever
        // its words say: after Starlink's 2026-12-01 rename its description
        // may read anything, and a description is never allowed to make it
        // Roam (`ProviderDataBlockProducts`).
        if (ProviderDataBlockProducts::isRecognized($productId)) {
            return ProviderPlanClassification::unknown();
        }

        $text = self::normalize($productDescription);
        if ($text === '' || ! self::mentionsRoam($text)) {
            return ProviderPlanClassification::unknown();
        }

        $unlimited = str_contains($text, 'unlimited') || preg_match(self::UNLIMITED_AR, $text) === 1;
        $hundred = preg_match('/100\s*gb/u', $text) === 1 || preg_match(self::HUNDRED_GB_AR, $text) === 1;

        // Both, or neither, is not a plan we can classify. Picking one would
        // be a guess about money.
        if ($unlimited === $hundred) {
            return ProviderPlanClassification::unknown();
        }

        return ProviderPlanClassification::description($unlimited ? self::UNLIMITED : self::ONE_HUNDRED_GB);
    }

    /** The amount, or null when the plan is not one LEVANT prices — by either source. */
    public static function fromSubscription(?string $productId, ?string $productDescription): ?string
    {
        return self::classify($productId, $productDescription)->amount;
    }

    /**
     * The LEVANT package a live Starlink product IS — the plan a live sync
     * would record for it, through the same two functions, so a comparison
     * with what LEVANT holds agrees exactly when a sync would change nothing.
     * Null for a product LEVANT does not sell (Standby included): unknown,
     * never guessed.
     */
    public static function packageForSubscription(?string $productId, ?string $productDescription): ?string
    {
        return self::classify($productId, $productDescription)->package();
    }

    /**
     * The plan a stored amount names, read back: the inverse of the table
     * above, and nothing more.
     *
     *     65.00   ->  AccountPackage::ONE_HUNDRED_GB
     *     130.00  ->  AccountPackage::UNLIMITED
     *     anything else, null or blank  ->  null (unknown)
     *
     * Compared as integer cents, so `65`, `65.0` and `65.00` — whichever
     * spelling the driver hands back — are one amount, while `65.50` is not 65.
     * An amount LEVANT does not price is not a plan, and is never rounded into
     * one.
     */
    public static function packageFor(?string $amount): ?string
    {
        if ($amount === null || trim($amount) === '') {
            return null;
        }

        return match (MoneyCents::fromDecimalString($amount)) {
            MoneyCents::fromDecimalString(self::ONE_HUNDRED_GB) => AccountPackage::ONE_HUNDRED_GB,
            MoneyCents::fromDecimalString(self::UNLIMITED) => AccountPackage::UNLIMITED,
            default => null,
        };
    }

    /**
     * Lowercase, invisible characters out, every space-like and dash-like
     * character folded, Arabic-Indic digits to ASCII — the same normalisation
     * the extension applies, so one plan spelled several ways is one plan.
     */
    private static function normalize(?string $value): string
    {
        $text = mb_strtolower((string) $value);
        $text = (string) preg_replace('/[\x{200B}-\x{200F}\x{061C}\x{0640}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
        $text = (string) preg_replace('/[\s\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]+/u', ' ', $text);
        $text = (string) preg_replace('/[\x{2010}-\x{2015}\x{2212}\x{FE58}\x{FE63}\x{FF0D}]/u', '-', $text);
        $text = (string) preg_replace_callback('/[\x{0660}-\x{0669}]/u', static fn (array $m): string => (string) (mb_ord($m[0]) - 0x0660), $text);
        $text = (string) preg_replace_callback('/[\x{06F0}-\x{06F9}]/u', static fn (array $m): string => (string) (mb_ord($m[0]) - 0x06F0), $text);

        return trim($text);
    }

    private static function mentionsRoam(string $text): bool
    {
        return str_contains($text, 'roam') || str_contains($text, self::ROAM_AR);
    }
}
