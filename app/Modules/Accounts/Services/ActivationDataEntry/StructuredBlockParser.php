<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\ActivationDataEntry;

use App\Modules\Accounts\ValueObjects\ProviderServiceState;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * The provider block a data-entry employee pastes into Telegram.
 *
 *     === START ===
 *     ACCOUNT_ID: ACC-DF-14897372-36983-66
 *     ACCOUNT_NAME: JAMEEL ALKURDI 1300
 *     ...
 *     === END ===
 *
 * ## What it tolerates, and why each one
 *
 * **CRLF as well as LF** — the block is copied out of a desktop mail client on
 * Windows as often as it is typed.
 *
 * **Any key order** — it is assembled by a person, and insisting on an order
 * would produce refusals that look arbitrary and teach nothing.
 *
 * **Surrounding whitespace** — a leading space after the colon is invisible and
 * would otherwise become part of a serial number.
 *
 * **Unknown keys** — `NOTES:` and anything else the provider adds later are
 * ignored rather than refused. The alternative is a parser that breaks on the
 * day the provider adds a field, for a field nobody wanted.
 *
 * ## What it refuses, and why each one
 *
 * **A recognised key twice.** Two `DEVICE_SN` lines with different values is a
 * paste that went wrong, and picking either is picking at random. This is the
 * one place where being strict is obviously right: the person can see both
 * lines and fix it.
 *
 * **A missing recognised key.** Every one of them is a field this exists to
 * write. Accepting nine of ten leaves an account that looks entered and is not,
 * with the work item already closed behind it.
 *
 * **An unreadable date or financial value.** Same reason: better a refusal the
 * sender can act on than a row that is quietly incomplete.
 *
 * **A status word nobody listed.** `STATUS` is translated by
 * `ProviderServiceState` into `فعال` or `إيقاف مؤقت`; a word on neither of its
 * lists is refused rather than stored, which is how `موقوف` used to become
 * status vocabulary nobody approved.
 *
 * ## What it does not do
 *
 * It does not look anything up, does not decide who may send it, and does not
 * write. It turns text into a value object or throws. The block itself is never
 * returned, logged or carried forward — only the fields, and only to the
 * service that applies them.
 */
final readonly class StructuredBlockParser
{
    public const ERR_NOT_A_BLOCK = 'block_not_recognised';

    public const ERR_DUPLICATE_KEY = 'block_duplicate_key';

    public const ERR_MISSING_KEY = 'block_missing_key';

    public const ERR_BAD_DATE = 'block_bad_due_date';

    public const START = '=== START ===';

    public const END = '=== END ===';

    /**
     * The fields this reads. Anything else in the block is ignored.
     *
     * @var list<string>
     */
    public const RECOGNIZED = [
        'ACCOUNT_ID',
        'ACCOUNT_NAME',
        'DEVICE_KIT',
        'DEVICE_SN',
        'DEVICE_UT',
        'FINANCIAL_STATUS',
        'STATUS',
        'DUE_DATE',
        'BILLING',
        'KUNYA',
    ];

    /**
     * Whether this text is even claiming to be one of these blocks.
     *
     * Used by the bot to decide whether to handle a message at all, so an
     * ordinary chat message is not answered with a parse error.
     */
    public function looksLikeBlock(string $text): bool
    {
        $normalized = $this->normalize($text);

        return str_contains($normalized, self::START) && str_contains($normalized, self::END);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function parse(string $text): ParsedActivationDetails
    {
        $normalized = $this->normalize($text);

        $start = strpos($normalized, self::START);
        $end = strpos($normalized, self::END);
        if ($start === false || $end === false || $end < $start) {
            throw new InvalidArgumentException(self::ERR_NOT_A_BLOCK);
        }

        $body = substr($normalized, $start + strlen(self::START), $end - $start - strlen(self::START));

        $fields = [];
        foreach (explode("\n", $body) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $colon = strpos($line, ':');
            if ($colon === false) {
                // A line that is not `KEY: value` at all. Ignored on the same
                // reasoning as an unknown key — a stray blank-ish line or a
                // separator must not fail a block that is otherwise complete.
                continue;
            }

            $key = strtoupper(trim(substr($line, 0, $colon)));
            if (! in_array($key, self::RECOGNIZED, true)) {
                continue;
            }

            if (array_key_exists($key, $fields)) {
                throw new InvalidArgumentException(self::ERR_DUPLICATE_KEY);
            }

            // `substr` from the FIRST colon only. `ACCOUNT_ID` values contain
            // hyphens and `DEVICE_UT` values contain more of them; splitting on
            // every colon would truncate a value that legitimately holds one.
            $fields[$key] = trim(substr($line, $colon + 1));
        }

        foreach (self::RECOGNIZED as $key) {
            if (! array_key_exists($key, $fields) || $fields[$key] === '') {
                throw new InvalidArgumentException(self::ERR_MISSING_KEY);
            }
        }

        return new ParsedActivationDetails(
            accountId: $fields['ACCOUNT_ID'],
            accountName: $fields['ACCOUNT_NAME'],
            deviceKit: $fields['DEVICE_KIT'],
            deviceSerial: $fields['DEVICE_SN'],
            deviceUt: $fields['DEVICE_UT'],
            // The key is historic: it carries the AMOUNT and nothing else is
            // read from it. `financial_status` is LEVANT's own field and a
            // provider block never writes it.
            financialValue: FinancialValue::fromLine($fields['FINANCIAL_STATUS']),
            // The provider's word, translated at the boundary into one of the
            // two statuses a provider reading may produce.
            serviceStatus: ProviderServiceState::fromReportedWord($fields['STATUS']),
            dueDate: $this->parseDueDate($fields['DUE_DATE']),
            billing: $fields['BILLING'],
            kunya: $fields['KUNYA'],
        );
    }

    /**
     * `28/8/2026` — day first, unpadded, as the provider writes it.
     *
     * Parsed by hand rather than with a permissive date library. `strtotime`
     * would read `3/4/2026` as the third of April on one machine and the fourth
     * of March on another, and a payment due date that is a month wrong is not
     * an error anybody notices until it matters.
     *
     * @throws InvalidArgumentException
     */
    private function parseDueDate(string $raw): DateTimeImmutable
    {
        if (preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', trim($raw), $m) !== 1) {
            throw new InvalidArgumentException(self::ERR_BAD_DATE);
        }

        [$day, $month, $year] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        // Rejects 31/2 and 13/1 rather than rolling them into March and the
        // next January, which is what a lenient parser does silently.
        if (! checkdate($month, $day, $year)) {
            throw new InvalidArgumentException(self::ERR_BAD_DATE);
        }

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d 00:00:00', $year, $month, $day));
    }

    /** CRLF and lone CR both become LF, and the whole block loses its edges. */
    private function normalize(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}
