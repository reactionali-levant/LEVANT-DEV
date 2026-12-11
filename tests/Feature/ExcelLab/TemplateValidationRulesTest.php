<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Templates\Rules\NotEmptyRule;
use App\Modules\ExcelLab\Services\Templates\Rules\NumericRule;
use App\Modules\ExcelLab\Services\Templates\Rules\RegexRule;
use InvalidArgumentException;
use Tests\TestCase;

class TemplateValidationRulesTest extends TestCase
{
    public function test_not_empty_rule(): void
    {
        $rule = new NotEmptyRule();
        $this->assertSame('not_empty', $rule->code());
        $this->assertFalse($rule->check(null));
        $this->assertFalse($rule->check(''));
        $this->assertFalse($rule->check('   '));
        $this->assertTrue($rule->check('a'));
        $this->assertTrue($rule->check(0));     // presence, not truthiness
        $this->assertTrue($rule->check(false));
    }

    public function test_numeric_rule(): void
    {
        $rule = new NumericRule();
        $this->assertSame('numeric', $rule->code());
        $this->assertTrue($rule->check(0));
        $this->assertTrue($rule->check(1.5));
        $this->assertTrue($rule->check('42'));
        $this->assertTrue($rule->check(' 42 '));
        $this->assertFalse($rule->check('100 GB'));    // trailing units
        $this->assertFalse($rule->check('1,234'));     // thousand sep
        $this->assertFalse($rule->check(null));
        $this->assertFalse($rule->check([]));
    }

    public function test_regex_rule_uses_configured_code(): void
    {
        $rule = new RegexRule('/^ACC-[0-9]+$/', 'acc_format');
        $this->assertSame('acc_format', $rule->code());
        $this->assertTrue($rule->check('ACC-12345'));
        $this->assertFalse($rule->check('XYZ-1'));
        $this->assertFalse($rule->check(null));
    }

    public function test_regex_rule_rejects_invalid_pattern_at_construction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/regex_rule_invalid_pattern/');
        new RegexRule('/[unterminated');
    }
}
