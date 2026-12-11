<?php

declare(strict_types=1);

namespace App\Modules\StarlinkIntake\Services\SupplierTask;

/**
 * Does this free text carry a payment card number?
 *
 * «إضافة بطاقة للحساب» asks the supplier to put a card on an account, and
 * LEVANT must never be where the card's number travels: not stored in a
 * task, not forwarded to Telegram, not written to an audit row. The task
 * carries the request and the outcome; the card itself is the supplier's
 * business, entered on Starlink by them. So an Operator's note and a
 * supplier's reason are refused when they contain something shaped like one.
 *
 * Shaped like one means a run of 13–19 digits — contiguous, or in the printed
 * groupings (4-4-4-…, or 4-6-5) with the same separator between groups (a
 * space, a dash, a dot, or the no-break spaces a pasted number carries) —
 * that passes the Luhn check. The groupings are named rather than allowing any
 * separator anywhere, so the estate's own identifiers do not trip it: an ACC
 * (`ACC-DF-15668511-24635-49`) is grouped 8-5-2, a UT id interleaves hex
 * letters, and account numbers and serials are far shorter. Arabic-Indic
 * digits are read as digits, because a number typed on an Arabic keyboard is
 * still the number.
 */
final class PaymentCardNumberGuard
{
    private const PATTERNS = [
        '/(?<!\d)\d{13,19}(?!\d)/u',
        '/(?<!\d)\d{4}([ .\-\x{00A0}\x{202F}])\d{4}\1\d{4}\1\d{1,7}(?!\d)/u',
        '/(?<!\d)\d{4}([ .\-\x{00A0}\x{202F}])\d{4}\1\d{4}\1\d{4}\1\d{1,3}(?!\d)/u',
        '/(?<!\d)\d{4}([ .\-\x{00A0}\x{202F}])\d{6}\1\d{4,5}(?!\d)/u',
    ];

    public static function contains(?string $text): bool
    {
        if ($text === null || $text === '') {
            return false;
        }
        $normalised = strtr($text, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);

        foreach (self::PATTERNS as $pattern) {
            if (preg_match_all($pattern, $normalised, $matches) > 0) {
                foreach ($matches[0] as $candidate) {
                    $digits = preg_replace('/\D/', '', $candidate) ?? '';
                    if (strlen($digits) >= 13 && strlen($digits) <= 19 && self::luhn($digits)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];
            if ($double) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
