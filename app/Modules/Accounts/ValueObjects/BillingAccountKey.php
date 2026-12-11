<?php

declare(strict_types=1);

namespace App\Modules\Accounts\ValueObjects;

use InvalidArgumentException;

/**
 * A billing mailbox, named once.
 *
 * `starlink_accounts.billing_account` is a free-text `string(255)` with no
 * parser behind it (migration `2026_07_25_000003…:54`), and the estate already
 * holds two spellings of the same mailbox: the Activation Data Entry block
 * Billing types by hand stores `bg.28.03`, and the Excel-sync path stores
 * `bg-7`. Counting those apart would report one mailbox holding 150 accounts as
 * two holding 75 each — which is the exact number this whole feature exists to
 * enforce. So both separators parse, and exactly one is written.
 *
 * That is the ONLY tolerance. `bg:28:03` — a value the block parser will
 * happily store, and does in a test that exists to prove colon-splitting —
 * fails to parse, as does anything else an operator typed. A value nobody can
 * read is reported by `accounts:billing-capacity`, never repaired in place.
 *
 * This class is the single authority for the grammar, the day rule and the
 * candidate walk. Nothing else swaps a separator, pads a sequence, or clamps a
 * day; a second copy of any of those is how the extension and the server would
 * start disagreeing about which mailbox `bg-28-01` is.
 */
final readonly class BillingAccountKey
{
    public const ERR_INVALID = 'invalid_billing_account';

    public const ERR_INVALID_DAY = 'invalid_billing_day';

    /**
     * The grammar's own ceiling, and deliberately not a product one.
     *
     * The sequence is two digits, so the walk ends at 99 — a hundred mailboxes
     * of 75 is 7,500 accounts on a single billing day, roughly twice the whole
     * current estate. The extension's `buildCandidates` stops at `-05`
     * (extensions/levant-ops-report/content.js:1146), which is a release-
     * triggering limit; this is not one.
     */
    public const MAX_SEQUENCE = 99;

    /** Days a billing key may name. The clamp to 28 happens in normalizeDay(). */
    private const MIN_DAY = 1;

    private const MAX_DAY = 31;

    /**
     * At or past this, the day is administered as the 28th.
     *
     * Transcribed from the extension, not re-derived: February has no 29th in
     * three years out of four.
     */
    private const CLAMP_DAY = 28;

    /**
     * Both spellings of one mailbox.
     *
     * The estate holds `bg.28.03` (the Activation Data Entry block Billing
     * types by hand) beside `bg-7` (the Excel-sync path), because the column
     * has never had a parser. Which characters separate the parts is grammar,
     * so it is stated once here and read by everything that has to match the
     * column — never re-listed at a query site.
     *
     * @var list<string>
     */
    public const SEPARATORS = ['.', '-'];

    private const PATTERN = '/^bg[.-](\d{1,2})(?:[.-](\d{2}))?$/';

    private function __construct(
        public string $value,
        public int $day,
        public ?int $sequence,
    ) {}

    /**
     * @throws InvalidArgumentException ERR_INVALID
     */
    public static function parse(string $raw): self
    {
        return self::tryParse($raw) ?? throw new InvalidArgumentException(self::ERR_INVALID);
    }

    /** The reading half: the census walks a column nobody validated. */
    public static function tryParse(?string $raw): ?self
    {
        if ($raw === null) {
            return null;
        }

        $candidate = strtolower(trim($raw));
        if (preg_match(self::PATTERN, $candidate, $m) !== 1) {
            return null;
        }

        $day = (int) $m[1];
        if ($day < self::MIN_DAY || $day > self::MAX_DAY) {
            return null;
        }

        if (! isset($m[2])) {
            return new self(self::format($day, null), $day, null);
        }

        // `.00` is the base spelled wrongly, and accepting it would give one
        // mailbox two keys — the defect this class exists to prevent.
        $sequence = (int) $m[2];
        if ($sequence < 1 || $sequence > self::MAX_SEQUENCE) {
            return null;
        }

        return new self(self::format($day, $sequence), $day, $sequence);
    }

    /**
     * The address spelling, as the extension deny-list writes it.
     *
     * `bg-1@shamstar.site` names the same mailbox as `bg.1`, and
     * `BLOCKED_BILLING_EMAILS` (extensions/levant-ops-report/content.js:1085)
     * is 29 of those. Taking the local part is a grammar question, so it lives
     * here rather than in the command that reads the list — otherwise the
     * `@`-splitting would be a second place the spelling is decided.
     *
     * A bare key is accepted too: the list may be written either way, and the
     * point of the option is that the owner can paste what they already have.
     */
    public static function tryParseMailbox(?string $raw): ?self
    {
        if ($raw === null) {
            return null;
        }

        $candidate = trim($raw);
        if (! str_contains($candidate, '@')) {
            return self::tryParse($candidate);
        }

        // Exactly one `@`. Two means it is not an address, and guessing which
        // one separates the local part would be inventing a rule.
        $parts = explode('@', $candidate);

        return count($parts) === 2 ? self::tryParse($parts[0]) : null;
    }

    /**
     * @throws InvalidArgumentException ERR_INVALID_DAY
     */
    public static function base(int $day): self
    {
        self::assertDay($day);

        return new self(self::format($day, null), $day, null);
    }

    /**
     * @throws InvalidArgumentException ERR_INVALID | ERR_INVALID_DAY
     */
    public static function child(int $day, int $sequence): self
    {
        self::assertDay($day);
        if ($sequence < 1 || $sequence > self::MAX_SEQUENCE) {
            throw new InvalidArgumentException(self::ERR_INVALID);
        }

        return new self(self::format($day, $sequence), $day, $sequence);
    }

    /**
     * The established billing-day rule, preserved verbatim.
     *
     * From `normalizeBillingDay` at extensions/levant-ops-report/content.js:1137:
     * an integer 1–31, with 28 and above administered as the 28th. Anything
     * else — a float, a word, a zero, a 32 — is refused rather than coerced,
     * because a billing day guessed wrong assigns an account to the wrong
     * mailbox family and nobody notices until that family overfills.
     *
     * `true` is refused too: PHP would read it as 1, and a boolean reaching
     * here means the caller lost track of what it was holding.
     */
    public static function normalizeDay(mixed $raw): ?int
    {
        if (is_bool($raw) || $raw === null) {
            return null;
        }
        if (is_string($raw)) {
            $raw = trim($raw);
        }
        if (! is_numeric($raw)) {
            return null;
        }

        $number = $raw + 0;
        if (! is_int($number) && (! is_float($number) || floor($number) !== $number)) {
            return null;
        }

        $day = (int) $number;
        if ($day < self::MIN_DAY || $day > self::MAX_DAY) {
            return null;
        }

        return $day >= self::CLAMP_DAY ? self::CLAMP_DAY : $day;
    }

    /**
     * Every mailbox a billing day may use, in fill order.
     *
     * The base first, then `.01` upward. The allocator takes the first with
     * room; a candidate that does not exist yet counts zero and is therefore
     * chosen rather than skipped, which is what keeps the sequence dense.
     *
     * @return list<self>
     *
     * @throws InvalidArgumentException ERR_INVALID_DAY
     */
    public static function candidatesForDay(int $day): array
    {
        self::assertDay($day);

        $out = [self::base($day)];
        for ($i = 1; $i <= self::MAX_SEQUENCE; $i++) {
            $out[] = self::child($day, $i);
        }

        return $out;
    }

    /**
     * SQL terms that match one billing day's family, and nothing else.
     *
     * Anchored on purpose. `LIKE 'bg.2%'` would sweep in `bg.20` and read a
     * hundred of another day's accounts as this day's capacity; a child must be
     * introduced by a separator, so the prefixes end in one.
     *
     * `.` and `-` are literal in `LIKE` — the wildcards are `%` and `_`, and a
     * generated term contains neither beyond the trailing one.
     *
     * @return array{exact: list<string>, prefixes: list<string>}
     *
     * @throws InvalidArgumentException ERR_INVALID_DAY
     */
    public static function familyMatchTerms(int $day): array
    {
        self::assertDay($day);

        $exact = [];
        $prefixes = [];
        foreach (self::SEPARATORS as $separator) {
            $base = 'bg'.$separator.$day;
            $exact[] = $base;
            foreach (self::SEPARATORS as $child) {
                $prefixes[] = $base.$child;
            }
        }

        return ['exact' => $exact, 'prefixes' => $prefixes];
    }

    /**
     * Does this mailbox belong to the family a provider billing day uses?
     *
     * The one definition, read by the allocator (a stored mailbox from another
     * day is stale and gets a fresh slot) and by `BillingMailboxComparison`
     * (a Starlink contact from another day is a difference to show). Compared
     * through normalizeDay(), never raw: a line billed on the 30th belongs to
     * `bg.28`, so `bg-28-03` beside day 30 is correct, and a `bg-30` contact —
     * a family the allocator never issues — is not the 30th's mailbox.
     *
     * @param  mixed  $providerDay  as the provider reports it
     */
    public function servesBillingDay(mixed $providerDay): bool
    {
        $day = self::normalizeDay($providerDay);

        return $day !== null && $this->day === $day;
    }

    public function isBase(): bool
    {
        return $this->sequence === null;
    }

    /** The next mailbox in the family, or null at the grammar's end. */
    public function next(): ?self
    {
        $sequence = ($this->sequence ?? 0) + 1;

        return $sequence > self::MAX_SEQUENCE ? null : self::child($this->day, $sequence);
    }

    /**
     * The Starlink contact spelling: the canonical value with dots as hyphens.
     *
     * The one conversion, in the one place. `extensions/levant-ops-report/content.js`
     * builds this string itself today; when the transport lands it receives it
     * from here instead.
     */
    public function mailboxLocalPart(): string
    {
        return str_replace('.', '-', $this->value);
    }

    public function email(string $domain): string
    {
        return $this->mailboxLocalPart().'@'.$domain;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    private static function format(int $day, ?int $sequence): string
    {
        return $sequence === null
            ? 'bg.'.$day
            : 'bg.'.$day.'.'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT);
    }

    private static function assertDay(int $day): void
    {
        if ($day < self::MIN_DAY || $day > self::MAX_DAY) {
            throw new InvalidArgumentException(self::ERR_INVALID_DAY);
        }
    }
}
