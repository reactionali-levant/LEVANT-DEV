<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

/**
 * TXT → structured records for the inventory-update-v1 format.
 *
 * Pure function: takes a UTF-8 string and returns a list of arrays.
 * Mirror of `parse_record` + helpers from `D:\Data entry script\update_inventory.py`.
 *
 * Per-record shape (every key always present):
 *   acc, ut, kit, sn, subscription, suspended, paused, billing_acc — strings (possibly "")
 *   monthly  — array<"YYYY-MM", int>
 *   invoices — array<"YYYY-MM", list<{date, amount, status}>>
 */
final class Parser
{
    /**
     * Split the raw text into individual records (each starting with
     * `حساب:` at line-start). Returns a list of trimmed record blocks.
     *
     * @return array<int, string>
     */
    public static function split(string $text): array
    {
        if (preg_match_all(Labels::RECORD_START, $text, $matches, PREG_OFFSET_CAPTURE) === false) {
            return [];
        }
        $offsets = array_map(static fn ($pair) => $pair[1], $matches[0] ?? []);
        if ($offsets === []) {
            return [];
        }
        $offsets[] = strlen($text);

        $records = [];
        for ($i = 0, $n = count($offsets) - 1; $i < $n; $i++) {
            $records[] = trim(substr($text, $offsets[$i], $offsets[$i + 1] - $offsets[$i]));
        }
        return $records;
    }

    /**
     * Parse a single record block into the shape described in the
     * file-level docblock.
     *
     * @return array{acc:string, ut:string, kit:string, sn:string, subscription:string, suspended:string, paused:string, billing_acc:string, monthly:array<string,int>, invoices:array<string,array<int,array{date:string,amount:string,status:string}>>}
     */
    public static function parseRecord(string $block): array
    {
        $patterns = Labels::fieldPatterns();
        $first = static function (string $pattern, string $haystack): string {
            if (preg_match($pattern, $haystack, $m) === 1 && isset($m[1])) {
                return Labels::stripMarkers($m[1]);
            }
            return '';
        };

        return [
            'acc'          => self::parseAcc($first($patterns['acc_line'], $block)),
            'ut'           => $first($patterns['ut'],           $block),
            'kit'          => $first($patterns['kit'],          $block),
            'sn'           => $first($patterns['sn'],           $block),
            'subscription' => $first($patterns['subscription'], $block),
            'suspended'    => $first($patterns['suspended'],    $block),
            'paused'       => $first($patterns['paused'],       $block),
            'billing_acc'  => $first($patterns['billing_acc'],  $block),
            'monthly'      => self::parseMonthly($block),
            'invoices'     => self::parseInvoices($block),
        ];
    }

    /**
     * Pull the ACC code out of the `حساب:` line, dropping the customer
     * name that may follow ` - <Name>`. Mirrors Python's `parse_acc`.
     */
    public static function parseAcc(string $line): string
    {
        $line = Labels::stripMarkers($line);
        if (preg_match('/(ACC[-\w]+)/', $line, $m) === 1) {
            return $m[1];
        }
        $parts = explode(' - ', $line, 2);
        return trim($parts[0]);
    }

    /**
     * @return array<string, int>  "YYYY-M" → integer GB consumption
     */
    public static function parseMonthly(string $text): array
    {
        $out = [];
        if (preg_match_all(Labels::MONTHLY, $text, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($matches as $match) {
            $month = (int) $match[1];
            $year  = (int) $match[2];
            $raw   = Labels::stripMarkers($match[3] ?? '');

            if ($raw === '' || str_starts_with($raw, '—') || str_starts_with($raw, '-')) {
                continue;
            }
            if (preg_match('/([\d,\.]+)\s*\w*/u', $raw, $nm) !== 1) {
                continue;
            }
            $numStr = str_replace(',', '', $nm[1]);
            if (!is_numeric($numStr)) {
                continue;
            }
            $out[sprintf('%d-%d', $year, $month)] = (int) (float) $numStr;
        }
        return $out;
    }

    /**
     * @return array<string, array<int, array{date:string, amount:string, status:string}>>
     */
    public static function parseInvoices(string $text): array
    {
        if (preg_match(Labels::INVOICE_SECTION, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }
        $offset = ($m[0][1] ?? 0) + strlen($m[0][0] ?? '');
        $block  = substr($text, $offset);

        $out = [];
        if (preg_match_all(Labels::INVOICE_LINE, $block, $matches, PREG_SET_ORDER) === false) {
            return [];
        }

        foreach ($matches as $match) {
            $year  = $match[1] ?? '';
            $month = $match[2] ?? '';
            $day   = $match[3] ?? '';
            $rest  = $match[4] ?? null;

            $dateStr = sprintf('%s-%s-%s', $year, $month, $day);
            $amount  = '';
            $status  = '';

            if ($rest !== null && $rest !== '') {
                $parts = array_filter(array_map(
                    [Labels::class, 'stripMarkers'],
                    explode(' - ', $rest),
                ), static fn (string $p) => $p !== '');
                foreach ($parts as $part) {
                    $hasDigit    = (bool) preg_match('/\d/', $part);
                    $hasCurrency = (bool) preg_match(Labels::CURRENCY, $part);
                    if ($hasDigit && $hasCurrency) {
                        $amount = $part;
                    } else {
                        $status = $status === '' ? $part : trim($status . ' ' . $part);
                    }
                }
            }

            $key = sprintf('%d-%d', (int) $year, (int) $month);
            $entry = ['date' => $dateStr, 'amount' => $amount, 'status' => $status];
            $existing = $out[$key] ?? [];
            // Dedupe: only add if not already present (same Python behaviour).
            $duplicate = false;
            foreach ($existing as $e) {
                if ($e === $entry) { $duplicate = true; break; }
            }
            if (!$duplicate) {
                $existing[] = $entry;
            }
            $out[$key] = $existing;
        }

        return $out;
    }
}
