<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\TemplateColumn;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnRole;
use App\Modules\ExcelLab\Services\Templates\TemplateProtectionPolicy;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\TestCase;

class TemplateProtectionPolicyTest extends TestCase
{
    public function test_policy_classifies_columns_by_role(): void
    {
        $columns = [
            new TemplateColumn('serial', 'Serial', [], TemplateColumnRole::KEY),
            new TemplateColumn('account', 'Account', [], TemplateColumnRole::VALIDATION),
            new TemplateColumn('qty', 'Qty', [], TemplateColumnRole::WRITABLE, WritePlan::MODE_OVERWRITE),
        ];

        $policy = TemplateProtectionPolicy::fromColumns($columns);

        $this->assertTrue($policy->isProtected('serial'));
        $this->assertTrue($policy->isProtected('account'));
        $this->assertFalse($policy->isProtected('qty'));

        $this->assertFalse($policy->isWritable('serial'));
        $this->assertFalse($policy->isWritable('account'));
        $this->assertTrue($policy->isWritable('qty'));
    }

    public function test_unknown_keys_are_neither_protected_nor_writable(): void
    {
        $policy = TemplateProtectionPolicy::fromColumns([
            new TemplateColumn('qty', 'Qty', [], TemplateColumnRole::WRITABLE, WritePlan::MODE_OVERWRITE),
        ]);

        $this->assertFalse($policy->isProtected('made_up'));
        $this->assertFalse($policy->isWritable('made_up'));
    }
}
