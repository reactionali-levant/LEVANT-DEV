<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Services\SmartImport\Workbook;

use InvalidArgumentException;

/**
 * One workbook column, one API field.
 *
 *   Workbook column : القيمة المالية
 *   API field       : financial_amount
 *
 * ## The account financial value is a plain number
 *
 * It used to be a pair — amount plus currency — and this class produced both
 * from cells like `130$`, `$130` and `130 USD`. The owner has removed currency
 * from the account financial value entirely: 65 is 65, and no currency carries
 * business meaning on this field any more.
 *
 * So a bare `65` is now the NORMAL cell and is read without complaint. It used
 * to be refused with `financial_currency_missing`, which is the error that made
 * plain files unimportable, and that code no longer exists.
 *
 * ## Legacy cells still read, and their currency is discarded
 *
 * Files in circulation say `65 USD` and `130$`. Refusing them would strand real
 * workbooks for no gain, so they still parse — the currency is simply thrown
 * away rather than stored or shown. Nothing persists it and nothing displays
 * it.
 *
 * ## Why a currency marker is still detected at all
 *
 * Not to store it. To LOCATE the money in a cell that also describes the
 * package:
 *
 *     التجوال - 100 غيغابايت - 45 EUR
 *
 * `100` is a capacity and `45` is the price, and the only thing that tells them
 * apart is that one has a currency standing beside it. Drop the detection and
 * that cell becomes two candidate numbers with nothing to choose between them —
 * so the marker stays as evidence about WHICH number is money, and is then
 * discarded.
 *
 * ## Why parsing is still strict
 *
 * The tempting version — strip everything that is not a digit — turns
 * `130 غيغابايت` into 130 and files a capacity as a price. Money that is wrong
 * is worse than money that is missing, because nobody goes back to a cell that
 * looks filled. Anything that cannot be resolved to exactly one amount stops
 * here and the row is blocked with a message naming what to type.
 *
 * Accepted:
 *   65        130.50      95,50         (the plain forms, and the common case)
 *   130$      $130        130 USD       USD 130      500 ر.س   (legacy)
 *   وضع الاستعداد - 10 EUR               التجوال - 100 غيغابايت - 45 EUR
 * Refused:
 *   130 garbage    USD    1,234.50    45 EUR - 95 USD    التجوال - 100 - 45
 *
 * That last one is the honest cost of removing currency: two bare numbers in a
 * descriptive cell can no longer be told apart, so the cell is refused rather
 * than guessed at.
 */
final class FinancialCellParser
{
    /**
     * Currency markers, used ONLY to find the amount in a descriptive cell.
     *
     * The values are gone — this is now a set of markers, not a mapping — but
     * the members are unchanged, because the question they answer is unchanged:
     * "is there a currency standing next to this number?"
     *
     * @var list<string>
     */
    private const SYMBOLS = ['$', '€', '₺', '£', 'ر.س', 'س.ر'];

    /**
     * The canonical amount, or a refusal.
     *
     * @param  string  $numberFormat  the cell's number format code; retained in the
     *                                signature because callers pass it, and harmless now
     *                                that a number needs no currency to be readable
     * @return string|null null when the cell is empty
     *
     * @throws InvalidArgumentException with a machine code; the caller turns it into a blocker
     */
    public function parse(mixed $value, string $numberFormat): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $text = $this->normalize($value);
            if ($text === '') {
                return null;
            }

            return $this->amountIn($text);
        }

        if (is_int($value) || is_float($value)) {
            /*
             * A real number in a real number cell. This is the case that used
             * to be refused unless the cell's FORMAT declared a currency —
             * which is why a workbook of plain 65s could not be imported at
             * all. Nothing about the value was ever unreadable; the refusal was
             * entirely about a field that no longer exists.
             *
             * Locale-invariant on purpose: `number_format` and a plain cast
             * both follow the runtime's locale, and on an Arabic or European
             * one that writes a comma decimal.
             */
            return $this->canonicalAmount(rtrim(rtrim(sprintf('%.10F', $value), '0'), '.'));
        }

        throw new InvalidArgumentException('financial_value_unreadable');
    }

    /**
     * The whole cell is the amount, or the amount is somewhere inside it.
     *
     * Three passes, in this order and deliberately not merged.
     */
    private function amountIn(string $text): string
    {
        /*
         * 1. The whole cell is a number.
         *
         * First because it is now the ordinary case, and because it must not be
         * reachable by any other path: `65` has no currency beside it and never
         * will, so no amount of marker-hunting should be involved in reading
         * it.
         */
        if ($this->looksLikeAmount($text)) {
            return $this->canonicalAmount($text);
        }

        /*
         * 2. A currency sits at one edge and the rest is the amount — the
         *    legacy `130 USD` / `$130` shapes, still read, currency discarded.
         */
        $edgeFailure = null;
        try {
            $edge = $this->amountBesideEdgeMarker($text);
            if ($edge !== null) {
                return $edge;
            }
        } catch (InvalidArgumentException $e) {
            /*
             * A marker sat at an edge and what was left was not an amount.
             * REMEMBERED rather than thrown, because for a descriptive cell
             * that residue is the description: `التجوال - 45 EUR - 95 USD`
             * ends in a marker, so this pass sees the whole left-hand side as
             * a broken amount — while the cell's real problem is that it names
             * two prices.
             *
             * If the scan then finds nothing either, this is the more useful of
             * the two refusals: `1,234.50 USD` is a bad amount beside a good
             * marker, and reporting a missing amount would send the operator to
             * fix the wrong half of the cell.
             */
            $edgeFailure = $e;
        }

        // 3. A descriptive cell with exactly one number-beside-marker pair.
        return $this->scan($text, $edgeFailure);
    }

    /**
     * A currency marker at either end, with the amount as the remainder.
     *
     * Returns null when no marker sits at an edge; throws when one does and
     * what is left is not a valid amount — `1,234.50 USD` is a bad amount
     * beside a good marker, and reporting it as an unreadable cell would send
     * the operator to fix the wrong half.
     */
    private function amountBesideEdgeMarker(string $text): ?string
    {
        // Longest symbol first, so `ر.س` is tried before any single character
        // that might also appear in it.
        $symbols = self::SYMBOLS;
        usort($symbols, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach ($symbols as $symbol) {
            if (str_starts_with($text, $symbol)) {
                return $this->canonicalAmount(trim(mb_substr($text, mb_strlen($symbol))));
            }
            if (str_ends_with($text, $symbol)) {
                return $this->canonicalAmount(trim(mb_substr($text, 0, mb_strlen($text) - mb_strlen($symbol))));
            }
        }

        /*
         * A three-letter code at either end.
         *
         * Three letters rather than a list of known currencies: refusing SYP
         * because nobody wrote it down would make a correct legacy cell
         * unreadable. The neighbouring character must be a digit or a space so
         * the letters are a separate token — without that, `abc130xyz` would
         * read as a currency-tagged amount.
         */
        if (mb_strlen($text) >= 4) {
            $head = mb_substr($text, 0, 3);
            $tail = mb_substr($text, -3);
            if ($this->isAsciiLetters($head) && $this->isDigitOrSpace(mb_substr($text, 3, 1))) {
                return $this->canonicalAmount(trim(mb_substr($text, 3)));
            }
            if ($this->isAsciiLetters($tail) && $this->isDigitOrSpace(mb_substr($text, -4, 1))) {
                return $this->canonicalAmount(trim(mb_substr($text, 0, mb_strlen($text) - 3)));
            }
        }

        return null;
    }

    /**
     * Find the one monetary amount inside a descriptive cell.
     *
     * The estate's cells price a package and name it in the same breath:
     *
     *     التجوال - 100 غيغابايت - 45 EUR
     *
     * `100` is a capacity and `45` is the price, and the only thing that tells
     * them apart is the currency standing next to one of them. That is the
     * entire rule, and it is why this is a scan for ADJACENT PAIRS rather than
     * a search for a number: a number nobody put a marker beside is not money,
     * however plausible it looks.
     *
     * Exactly one pair is required. Two is not a parser's choice to make —
     * `45 EUR - 95 USD` might be a price change, a range, or a mistake, and
     * picking one would file a number nobody agreed to.
     */
    private function scan(string $text, ?InvalidArgumentException $edgeFailure = null): string
    {
        $numbers = $this->tokens($text, '(?<![\d.])\d+(?:\.\d+)?(?![\d.])');
        $markers = $this->tokens($text, $this->markerPattern());

        $candidates = [];
        foreach ($numbers as [$number, $numberStart, $numberEnd]) {
            foreach ($markers as [, $markerStart, $markerEnd]) {
                if (! $this->adjacent($text, $numberStart, $numberEnd, $markerStart, $markerEnd)) {
                    continue;
                }
                // Keyed by both positions so one number beside one marker is
                // counted once however the two were found.
                $candidates[$numberStart.':'.$markerStart] = $number;
            }
        }

        if (count($candidates) > 1) {
            throw new InvalidArgumentException('financial_value_ambiguous');
        }

        if ($candidates === []) {
            /*
             * Nothing in the cell identifies an amount. Reported as a missing
             * amount rather than a missing currency: currency is not something
             * this field has any more, and telling an operator to add one would
             * send them to fix a field that no longer exists.
             *
             * The edge failure wins when there was one — it names a broken
             * amount, which is more specific than "no amount here at all".
             */
            throw $edgeFailure ?? new InvalidArgumentException('financial_amount_missing');
        }

        return $this->canonicalAmount(array_values($candidates)[0]);
    }

    /** The whole cell, with nothing around it, is a number. */
    private function looksLikeAmount(string $text): bool
    {
        return preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $text) === 1;
    }

    /**
     * Is this number standing next to this marker, with nothing between them?
     *
     * Nothing meaning whitespace. `100 غيغابايت - 45` puts a word and a dash
     * between `100` and `EUR`, so they are not a pair — which is exactly what
     * stops the capacity being read as the price.
     */
    private function adjacent(string $text, int $numberStart, int $numberEnd, int $markerStart, int $markerEnd): bool
    {
        $gap = $markerEnd <= $numberStart
            ? substr($text, $markerEnd, $numberStart - $markerEnd)
            : ($numberEnd <= $markerStart ? substr($text, $numberEnd, $markerStart - $numberEnd) : null);

        return $gap !== null && trim($gap) === '';
    }

    /**
     * Every match of a pattern, with its byte offsets.
     *
     * @return list<array{string,int,int}>
     */
    private function tokens(string $text, string $pattern): array
    {
        if (preg_match_all('/'.$pattern.'/u', $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }

        $out = [];
        foreach ($matches[0] as [$value, $offset]) {
            $out[] = [$value, $offset, $offset + strlen($value)];
        }

        return $out;
    }

    /**
     * A currency marker: one of the known symbols, or a standalone three-letter code.
     *
     * The letter code is fenced by `(?<![A-Za-z])`/`(?![A-Za-z])` so it has to
     * be a word of its own. Without the fence, `EUR` would be found inside
     * `EUROPE`, and a cell reading `EUROPE 45` would price itself.
     */
    private function markerPattern(): string
    {
        $symbols = self::SYMBOLS;
        usort($symbols, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $escaped = array_map(static fn (string $s): string => preg_quote($s, '/'), $symbols);

        return '(?:'.implode('|', $escaped).'|(?<![A-Za-z])[A-Za-z]{3}(?![A-Za-z]))';
    }

    /**
     * Digits only, at most two decimals, no thousands separator — the server's
     * own rule. Padded to two decimals so `130` and `130.00` are one value.
     */
    private function canonicalAmount(string $value): string
    {
        $text = trim($value);
        if ($text === '') {
            // A marker with no amount. `USD` on its own lands here.
            throw new InvalidArgumentException('financial_amount_missing');
        }

        $dot = mb_strpos($text, '.');
        if ($dot === false) {
            $integer = $text;
            $decimal = '';
        } else {
            if (mb_strpos($text, '.', $dot + 1) !== false) {
                // Two separators: a thousands separator became a second dot.
                throw new InvalidArgumentException('financial_amount_invalid');
            }
            $integer = mb_substr($text, 0, $dot);
            $decimal = mb_substr($text, $dot + 1);
        }

        if (! $this->isDigits($integer) || mb_strlen($integer) < 1 || mb_strlen($integer) > 10) {
            throw new InvalidArgumentException('financial_amount_invalid');
        }
        if ($decimal !== '') {
            // Refused rather than rounded. Silently turning 130.567 into 130.57
            // is a change to a money value nobody asked for and nobody sees.
            if (! $this->isDigits($decimal) || mb_strlen($decimal) > 2) {
                throw new InvalidArgumentException('financial_amount_invalid');
            }
        }

        return $integer.'.'.mb_substr($decimal.'00', 0, 2);
    }

    /**
     * Invisible characters out, Arabic digits in, decimal comma to a dot.
     *
     * Excel inserts bidi controls by itself when Arabic and Latin share one
     * cell, so a value that *looks* exactly like `130` can carry marks around
     * it. The Arabic-Indic digit mappings are one-to-one and so cannot change a
     * value — they only stop a correctly typed one being refused in an
     * Arabic-first workbook.
     */
    private function normalize(string $value): string
    {
        $out = '';
        $length = mb_strlen($value);
        for ($i = 0; $i < $length; $i++) {
            $character = mb_substr($value, $i, 1);
            $point = mb_ord($character, 'UTF-8');

            if ($point === false) {
                $out .= $character;

                continue;
            }
            // Bidi controls: LRM, RLM, ALM, the embedding/override set, isolates.
            if ($point === 0x200E || $point === 0x200F || $point === 0x61C
                || ($point >= 0x202A && $point <= 0x202E)
                || ($point >= 0x2066 && $point <= 0x2069)) {
                continue;
            }
            if ($point === 9 || $point === 0xA0 || $point === 0x2007 || $point === 0x202F) {
                $out .= ' ';

                continue;
            }
            if ($point >= 0x660 && $point <= 0x669) {
                $out .= chr(48 + ($point - 0x660));

                continue;
            }
            if ($point >= 0x6F0 && $point <= 0x6F9) {
                $out .= chr(48 + ($point - 0x6F0));

                continue;
            }
            if ($point === 0x66B) {
                $out .= '.';   // Arabic decimal separator

                continue;
            }
            $out .= $character;
        }

        // A decimal comma is how the amount arrives from several locales and
        // `130,50` is one value. A thousands separator becomes a second dot and
        // is refused by canonicalAmount(), which is what the server does too.
        $out = str_replace(',', '.', $out);

        return trim((string) preg_replace('/ {2,}/', ' ', $out));
    }

    private function isAsciiLetters(string $value): bool
    {
        return preg_match('/^[A-Za-z]+$/', $value) === 1;
    }

    private function isDigits(string $value): bool
    {
        return preg_match('/^[0-9]+$/', $value) === 1;
    }

    private function isDigitOrSpace(string $value): bool
    {
        return preg_match('/^[0-9 ]$/', $value) === 1;
    }

    /**
     * Every reason this parser refuses a cell.
     *
     * Declared rather than implied, because the frontend translates blocked
     * reasons from a map and a code nobody declared reaches an operator as
     * "unknown reason". A contract test asserts the reader's own list covers
     * this one.
     *
     * `financial_currency_missing` and `financial_currency_unrecognised` were
     * removed with the currency field. The first was the blocker that made a
     * workbook of plain numbers unimportable; neither describes a problem an
     * operator can now have.
     *
     * @var list<string>
     */
    public const ERROR_CODES = [
        'financial_value_unreadable',
        'financial_amount_missing',
        'financial_amount_invalid',
        'financial_value_ambiguous',
    ];

    public static function messageFor(string $code): string
    {
        return match ($code) {
            'financial_amount_missing' => 'لم يتم العثور على مبلغ في القيمة المالية. اكتب رقماً مثل: 130 أو 130.50.',
            'financial_value_ambiguous' => 'القيمة المالية تحتوي على أكثر من مبلغ. اترك مبلغاً واحداً فقط، مثل: 130.',
            'financial_amount_invalid' => 'المبلغ غير صالح. استخدم رقماً بحد أقصى منزلتين عشريتين وبدون فاصل للآلاف.',
            default => 'قيمة الحقل المالي غير مفهومة.',
        };
    }
}
