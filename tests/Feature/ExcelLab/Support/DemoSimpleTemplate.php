<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab\Support;

use App\Modules\ExcelLab\Services\Templates\Matchers\HeaderTextMatcher;
use App\Modules\ExcelLab\Services\Templates\Rules\NotEmptyRule;
use App\Modules\ExcelLab\Services\Templates\Rules\NumericRule;
use App\Modules\ExcelLab\Services\Templates\TemplateCapabilities;
use App\Modules\ExcelLab\Services\Templates\TemplateColumn;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnRole;
use App\Modules\ExcelLab\Services\Templates\TemplateDefinition;
use App\Modules\ExcelLab\Services\Templates\TemplateMatcher;
use App\Modules\ExcelLab\Services\Templates\TemplateProtectionPolicy;
use App\Modules\ExcelLab\Services\Templates\TemplateVerificationPolicy;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;

/**
 * Test-only TemplateDefinition. Three logical columns:
 *   - customer_id  (KEY,        protected)
 *   - serial_number(KEY,        protected)
 *   - quantity     (WRITABLE,   overwrite, must be numeric and non-empty)
 *
 * Lives in tests/ rather than app/ so production cannot accidentally
 * register it. Used by the template suite to prove the foundation
 * works end-to-end against a synthetic XLSX without depending on a
 * real format.
 */
final class DemoSimpleTemplate implements TemplateDefinition
{
    public function key(): string         { return 'demo-simple-template-v1'; }
    public function version(): string     { return '1'; }
    public function displayName(): string { return 'Demo Simple Template (v1, test-only)'; }

    public function expectedSheetNames(): array { return []; }

    public function headerRow(): ?int { return 1; }

    public function columns(): array
    {
        return [
            new TemplateColumn(
                key: 'customer_id',
                label: 'Customer ID',
                aliases: ['Customer ID', 'customer id', 'الزبون'],
                role: TemplateColumnRole::KEY,
            ),
            new TemplateColumn(
                key: 'serial_number',
                label: 'Serial Number',
                aliases: ['Serial', 'S/N', 'الرقم التسلسلي'],
                role: TemplateColumnRole::KEY,
            ),
            new TemplateColumn(
                key: 'quantity',
                label: 'Quantity',
                aliases: ['Qty', 'Quantity', 'الكمية'],
                role: TemplateColumnRole::WRITABLE,
                mergeMode: WritePlan::MODE_OVERWRITE,
                rules: [new NotEmptyRule(), new NumericRule()],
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
}
