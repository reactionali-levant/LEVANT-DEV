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
 * Test-only TemplateDefinition exercising a different shape than
 * DemoSimpleTemplate: merge-mode writable column AND overwrite-mode
 * writable column AND multiple protected columns. Proves the template
 * subsystem can host a tool that combines those traits without
 * subsystem changes.
 *
 *   - account_id   (KEY,      protected)
 *   - serial       (KEY,      protected)
 *   - kit          (KEY,      protected)
 *   - price        (WRITABLE, overwrite)
 *   - notes        (WRITABLE, merge_append_dedupe)
 */
final class DemoMergeModeTemplate implements TemplateDefinition
{
    public function key(): string         { return 'demo-merge-mode-template-v1'; }
    public function version(): string     { return '1'; }
    public function displayName(): string { return 'Demo Merge Mode Template (v1, test-only)'; }

    public function expectedSheetNames(): array { return []; }

    public function headerRow(): ?int { return 1; }

    public function columns(): array
    {
        return [
            new TemplateColumn(
                key: 'account_id',
                label: 'Account ID',
                aliases: ['Account', 'الحساب'],
                role: TemplateColumnRole::KEY,
            ),
            new TemplateColumn(
                key: 'serial',
                label: 'Serial',
                aliases: ['Serial', 'S/N'],
                role: TemplateColumnRole::KEY,
            ),
            new TemplateColumn(
                key: 'kit',
                label: 'KIT',
                aliases: ['KIT'],
                role: TemplateColumnRole::KEY,
            ),
            new TemplateColumn(
                key: 'price',
                label: 'Price',
                aliases: ['Price', 'السعر'],
                role: TemplateColumnRole::WRITABLE,
                mergeMode: WritePlan::MODE_OVERWRITE,
                rules: [new NotEmptyRule(), new NumericRule()],
            ),
            new TemplateColumn(
                key: 'notes',
                label: 'Notes',
                aliases: ['Notes', 'ملاحظات'],
                role: TemplateColumnRole::WRITABLE,
                mergeMode: WritePlan::MODE_MERGE_APPEND_DEDUPE,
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
