<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\InventoryUpdateV1;

/**
 * Arabic label regex patterns and content-normalization rules used by
 * the inventory-update-v1 parser.
 *
 * These literals were ported from `D:\Data entry script\update_inventory.py`
 * (the canonical source the format must remain bug-compatible with).
 * v2 will be a NEW class — do NOT mutate this in-place.
 *
 * Why keep them in a dedicated file: the regexes are the most volatile
 * piece of the format. Centralising them makes review and v2 forking
 * trivial; it also keeps the Parser free of literal Arabic strings,
 * which simplifies code review on a reviewer's terminal.
 */
final class Labels
{
    /** Record delimiter — every record starts with this label at line start. */
    public const RECORD_START = '/^\s*حساب\s*:/mu';

    /**
     * Per-field extraction patterns. The capture group is the value
     * after `:` up to end-of-line.
     *
     * @return array<string, string>
     */
    public static function fieldPatterns(): array
    {
        return [
            'acc_line'     => '/حساب\s*:\s*([^\n\r]+)/u',
            'ut'           => '/معرّف\s*الطرفية\s*:\s*([^\n\r]+)/u',
            'kit'          => '/الرقم\s*التسلسلي\s*:\s*([^\n\r]+)/u',
            'sn'           => '/رقم\s*الطبق\s*:\s*([^\n\r]+)/u',
            'subscription' => '/الاشتراك\s*:\s*([^\n\r]+)/u',
            'suspended'    => '/موقوف\s*:\s*([^\n\r]+)/u',
            'paused'       => '/إيقاف\s*مؤقت\s*:\s*([^\n\r]+)/u',
            'billing_acc'  => '/حساب\s*الفوترة\s*:\s*([^\n\r]+)/u',
        ];
    }

    /** Monthly consumption line — captures (month, year, raw_value). */
    public const MONTHLY = '/شهر\s*(\d{1,2})\s*-\s*(\d{4})\s*:\s*([^\n\r]+)/u';

    /** Section header that introduces the invoice block. */
    public const INVOICE_SECTION = '/الفواتير(?:\s+المدفوعة)?/u';

    /** Invoice line — captures (year, month, day, optional rest). */
    public const INVOICE_LINE = '/(\d{4})-(\d{2})-(\d{2})(?:\s*-\s*([^\n\r]+))?/u';

    /** Currency markers that signal the rest part is an amount. */
    public const CURRENCY = '/(EUR|USD|SAR|ر\.س)/iu';

    /** Status emojis to strip from any free-form value. */
    public const STATUS_MARKERS = ["✅", "❌", "⏳", "🖥️", "📊", "🧾"];

    /** Trailing side-comments to strip from any free-form value. */
    public const TRAILING_NOTES = ["← (جاري)", "← آخر فاتورة", "(جاري)", "آخر فاتورة"];

    /**
     * Strip status emojis + trailing notes + the literal `←` arrow,
     * collapse whitespace, and trim. Mirror of the Python `strip_markers`.
     */
    public static function stripMarkers(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        foreach (self::STATUS_MARKERS as $marker) {
            $value = str_replace($marker, '', $value);
        }
        foreach (self::TRAILING_NOTES as $note) {
            $value = str_replace($note, '', $value);
        }
        $value = str_replace('←', '', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        return trim($value);
    }
}
