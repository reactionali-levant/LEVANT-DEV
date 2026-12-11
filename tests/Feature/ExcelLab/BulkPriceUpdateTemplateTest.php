<?php

declare(strict_types=1);

namespace Tests\Feature\ExcelLab;

use App\Modules\ExcelLab\Services\Formats\BulkPriceUpdateV1\BulkPriceUpdateV1Template;
use App\Modules\ExcelLab\Services\Templates\Matchers\HeaderTextMatcher;
use App\Modules\ExcelLab\Services\Templates\TemplateColumnRole;
use App\Modules\ExcelLab\Services\Workbook\WritePlan;
use Tests\TestCase;

class BulkPriceUpdateTemplateTest extends TestCase
{
    public function test_template_advertises_expected_metadata(): void
    {
        $template = new BulkPriceUpdateV1Template();

        $this->assertSame('bulk-price-update-v1', $template->key());
        $this->assertSame('1', $template->version());
        $this->assertNotEmpty($template->displayName());
        $this->assertNotEmpty($template->expectedSheetNames());
        $this->assertNull($template->headerRow(), 'auto-detect header row by default');
        $this->assertInstanceOf(HeaderTextMatcher::class, $template->matcher());
        $this->assertTrue($template->capabilities()->supportsPreview);
    }

    public function test_three_columns_with_correct_roles(): void
    {
        $template = new BulkPriceUpdateV1Template();
        $columns = $template->columns();
        $this->assertCount(3, $columns);

        $sku = $template->findColumn('sku');
        $this->assertNotNull($sku);
        $this->assertSame(TemplateColumnRole::KEY, $sku->role);
        $this->assertTrue($sku->required);

        $name = $template->findColumn('product_name');
        $this->assertNotNull($name);
        $this->assertSame(TemplateColumnRole::VALIDATION, $name->role);
        $this->assertFalse($name->required);

        $price = $template->findColumn('price');
        $this->assertNotNull($price);
        $this->assertSame(TemplateColumnRole::WRITABLE, $price->role);
        $this->assertSame(WritePlan::MODE_OVERWRITE, $price->mergeMode);
    }

    public function test_protection_policy_locks_keys_and_only_price_is_writable(): void
    {
        $template = new BulkPriceUpdateV1Template();
        $policy = $template->protectionPolicy();
        $this->assertTrue($policy->isProtected('sku'));
        $this->assertTrue($policy->isProtected('product_name'));
        $this->assertTrue($policy->isWritable('price'));
        $this->assertFalse($policy->isWritable('sku'));
    }

    public function test_input_rules_validate_sku_and_price(): void
    {
        $skuRule   = BulkPriceUpdateV1Template::inputSkuRule();
        $priceRule = BulkPriceUpdateV1Template::inputPriceRule();

        $this->assertTrue($skuRule->check('SKU-001'));
        $this->assertTrue($skuRule->check('abc_123'));
        $this->assertFalse($skuRule->check('-LeadingDash'));
        $this->assertFalse($skuRule->check('has space'));
        $this->assertFalse($skuRule->check(''));

        $this->assertTrue($priceRule->check('29.99'));
        $this->assertTrue($priceRule->check(0));
        $this->assertFalse($priceRule->check('abc'));
        $this->assertFalse($priceRule->check(''));
    }
}
