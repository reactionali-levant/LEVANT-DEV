<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\ValueObjects\InventoryServiceStatus;
use PHPUnit\Framework\TestCase;

final class InventoryServiceStatusTest extends TestCase
{
    public function test_surrounding_whitespace_is_trimmed_and_nfc_is_applied(): void
    {
        $decomposed = \Normalizer::normalize('غير فعال', \Normalizer::FORM_D);

        $this->assertSame('غير فعال', InventoryServiceStatus::from(" \t{$decomposed}\u{00A0}")?->value);
        $this->assertTrue(InventoryServiceStatus::from('  غير فعال  ')?->isInactive());
        $this->assertTrue(InventoryServiceStatus::from(' فعال ')?->isActive());
    }

    public function test_blank_is_null_and_unrecognized_value_is_preserved_without_guessing(): void
    {
        $this->assertNull(InventoryServiceStatus::from(" \u{00A0} "));
        $status = InventoryServiceStatus::from('متوقف');

        $this->assertSame('متوقف', $status?->value);
        $this->assertFalse($status?->isActive());
        $this->assertFalse($status?->isInactive());
    }
}
