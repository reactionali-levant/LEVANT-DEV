<?php

declare(strict_types=1);

namespace App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1;

use App\Modules\ExcelLab\Services\Templates\Matchers\HeaderTextMatcher;
use App\Modules\ExcelLab\Services\Templates\Rules\NotEmptyRule;
use App\Modules\ExcelLab\Services\Templates\Rules\NumericRule;
use App\Modules\ExcelLab\Services\Templates\Rules\RegexRule;
use App\Modules\ExcelLab\Services\Templates\TemplateCapabilities;
use App\Modules\ExcelLab\Services\Templates\TemplateColumn;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnRole;
use App\Modules\ExcelLab\Services\Templates\TemplateDefinition;
use App\Modules\ExcelLab\Services\Templates\TemplateMatcher;
use App\Modules\ExcelLab\Services\Templates\TemplateProtectionPolicy;
use App\Modules\ExcelLab\Services\Templates\TemplateVerificationPolicy;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * bulk-price-update-v1 — first template-driven format. Pressure-tests
 * the new template foundation against a workflow shaped differently
 * from inventory-update-v1:
 *
 *   - One key column (sku) instead of two-key priority hierarchy.
 *   - One writable column (price) instead of dozens of monthly cells.
 *   - Drift-tolerant: the workbook's column order is NOT pinned —
 *     the template's matcher reads headers (HeaderTextMatcher), so
 *     a price list with extra description columns inserted between
 *     SKU and Price still resolves cleanly.
 *
 * v2 is a NEW class — never mutate this template's columns or aliases.
 *
 * Convenience finder is hand-rolled because PHP interfaces don't
 * permit default methods; the format relies on it for rule lookups
 * by logical key.
 */
final class BulkPriceUpdateV1Template implements TemplateDefinition
{
    private const SKU_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_\-]*$/';

    public function key(): string         { return 'bulk-price-update-v1'; }
    public function version(): string     { return '1'; }
    public function displayName(): string { return 'تحديث الأسعار بالجملة (إصدار 1)'; }

    /**
     * Common Arabic / English sheet names for price lists. Empty would
     * fall back to the active sheet — fine for unattended pipelines,
     * but explicit names give better error messages when the wrong
     * workbook is uploaded ("sheet_not_found" vs. "column_not_found").
     */
    public function expectedSheetNames(): array
    {
        return ['Prices', 'Price List', 'الأسعار', 'قائمة الأسعار'];
    }

    /** Auto-detect (HeaderTextMatcher probes rows 1..10). */
    public function headerRow(): ?int { return null; }

    public function columns(): array
    {
        return [
            new TemplateColumn(
                key:     'sku',
                label:   'رمز المنتج',
                aliases: ['SKU', 'Sku', 'Item Code', 'الرمز', 'رمز المنتج', 'كود الصنف'],
                role:    TemplateColumnRole::KEY,
                required: true,
            ),
            new TemplateColumn(
                key:     'product_name',
                label:   'اسم المنتج',
                aliases: ['Name', 'Product Name', 'Item', 'الاسم', 'اسم المنتج'],
                role:    TemplateColumnRole::VALIDATION,
                required: false,
            ),
            new TemplateColumn(
                key:       'price',
                label:     'السعر',
                aliases:   ['Price', 'Unit Price', 'السعر', 'سعر الوحدة'],
                role:      TemplateColumnRole::WRITABLE,
                mergeMode: WritePlan::MODE_OVERWRITE,
                required:  true,
                rules:     [new NotEmptyRule(), new NumericRule()],
            ),
        ];
    }

    public function matcher(): TemplateMatcher
    {
        return new HeaderTextMatcher();
    }

    public function protectionPolicy(): TemplateProtectionPolicy
    {
        return TemplateProtectionPolicy::fromColumns($this->columns());
    }

    public function verificationPolicy(): TemplateVerificationPolicy
    {
        return TemplateVerificationPolicy::strict();
    }

    public function capabilities(): TemplateCapabilities
    {
        return TemplateCapabilities::defaultWriteTool();
    }

    /** SKU rule, exposed publicly so the parser can validate input rows too. */
    public static function inputSkuRule(): RegexRule
    {
        return new RegexRule(self::SKU_PATTERN, 'sku_format');
    }

    public static function inputPriceRule(): NumericRule
    {
        return new NumericRule();
    }

    /** Find a column by logical key (returns null when absent). */
    public function findColumn(string $key): ?TemplateColumn
    {
        foreach ($this->columns() as $column) {
            if ($column->key === $key) {
                return $column;
            }
        }
        return null;
    }
}
