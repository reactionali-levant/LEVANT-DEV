<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\Rules\NotEmptyRule;
use App\Modules\ExcelLab\Services\Templates\Rules\NumericRule;
use App\Modules\ExcelLab\Services\Templates\TemplateColumn;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnRole;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use InvalidArgumentException;
use Tests\TestCase;

class TemplateColumnTest extends TestCase
{
    public function test_writable_column_requires_a_merge_mode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/template_column_writable_requires_merge_mode/');

        new TemplateColumn(
            key: 'qty',
            label: 'Qty',
            aliases: ['Qty'],
            role: TemplateColumnRole::WRITABLE,
        );
    }

    public function test_protected_column_must_not_carry_a_merge_mode(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/template_column_protected_must_not_have_merge_mode/');

        new TemplateColumn(
            key: 'serial',
            label: 'Serial',
            aliases: ['S/N'],
            role: TemplateColumnRole::KEY,
            mergeMode: WritePlan::MODE_OVERWRITE,
        );
    }

    public function test_invalid_merge_mode_string_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/template_column_invalid_merge_mode/');

        new TemplateColumn(
            key: 'qty',
            label: 'Qty',
            aliases: [],
            role: TemplateColumnRole::WRITABLE,
            mergeMode: 'made_up_mode',
        );
    }

    public function test_invalid_logical_key_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/template_column_invalid_key/');

        new TemplateColumn(
            key: 'has spaces',
            label: 'Bad',
            aliases: [],
            role: TemplateColumnRole::KEY,
        );
    }

    public function test_first_failing_rule_returns_first_codes_only(): void
    {
        $col = new TemplateColumn(
            key: 'qty',
            label: 'Qty',
            aliases: [],
            role: TemplateColumnRole::WRITABLE,
            mergeMode: WritePlan::MODE_OVERWRITE,
            rules: [new NotEmptyRule(), new NumericRule()],
        );

        $this->assertNull($col->firstFailingRuleCode(123));
        $this->assertSame('not_empty', $col->firstFailingRuleCode(''));
        // Non-empty but non-numeric — NotEmpty passes, Numeric fails.
        $this->assertSame('numeric', $col->firstFailingRuleCode('foo'));
    }

    public function test_role_helpers_match_role_enum(): void
    {
        $key = new TemplateColumn('a', 'A', [], TemplateColumnRole::KEY);
        $val = new TemplateColumn('b', 'B', [], TemplateColumnRole::VALIDATION);
        $w   = new TemplateColumn('c', 'C', [], TemplateColumnRole::WRITABLE, WritePlan::MODE_OVERWRITE);

        $this->assertTrue($key->isProtected());
        $this->assertFalse($key->isWritable());
        $this->assertTrue($val->isProtected());
        $this->assertFalse($val->isWritable());
        $this->assertFalse($w->isProtected());
        $this->assertTrue($w->isWritable());
    }
}
