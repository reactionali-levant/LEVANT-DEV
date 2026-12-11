<?php

declare(strict_types=1);

namespace Tests\Unit\Accounts;

use App\Modules\Accounts\Services\ServiceStatusCellPalette;
use PHPUnit\Framework\TestCase;

/**
 * The owner's exact cell colours, derived from canonical `service_status`.
 *
 * Presentation, never business state: the palette answers "what fill do the
 * account-number cell and the status cell get", the status itself decides,
 * and `row_color` — the operator-authored whole-row highlight — is a
 * different concept this class never reads. Unspecified cells get NO fill;
 * nothing here invents a colour.
 */
final class ServiceStatusCellPaletteTest extends TestCase
{
    public function test_the_owners_exact_rgb_values(): void
    {
        $this->assertSame(['BF8F00', '00B050'], [
            ServiceStatusCellPalette::accountNumberFill('فعال'),
            ServiceStatusCellPalette::statusFill('فعال'),
        ]);
        $this->assertSame(['ED7D31', 'ED7D31'], [
            ServiceStatusCellPalette::accountNumberFill('إيقاف مؤقت'),
            ServiceStatusCellPalette::statusFill('إيقاف مؤقت'),
        ]);
        $this->assertSame(['C00000', 'C00000'], [
            ServiceStatusCellPalette::accountNumberFill('محظور'),
            ServiceStatusCellPalette::statusFill('محظور'),
        ]);
        $this->assertSame(['92D050', null], [
            ServiceStatusCellPalette::accountNumberFill('غير مفعل بعد'),
            ServiceStatusCellPalette::statusFill('غير مفعل بعد'),
        ]);
        $this->assertSame(['305496', '305496'], [
            ServiceStatusCellPalette::accountNumberFill('مفعل من قبل الجهة'),
            ServiceStatusCellPalette::statusFill('مفعل من قبل الجهة'),
        ]);
    }

    public function test_ready_for_activation_and_legacy_values_get_no_fill(): void
    {
        $this->assertNull(ServiceStatusCellPalette::accountNumberFill('جاهز للتفعيل'));
        $this->assertNull(ServiceStatusCellPalette::statusFill('جاهز للتفعيل'));
        $this->assertNull(ServiceStatusCellPalette::accountNumberFill('محجوز'));
        $this->assertNull(ServiceStatusCellPalette::accountNumberFill('عطل كهربائي'));
        $this->assertNull(ServiceStatusCellPalette::accountNumberFill(null));
    }

    public function test_a_harmless_variant_still_finds_its_colour(): void
    {
        // The same canonicaliser every write path uses; a stored hamza-less
        // legacy row still deserves its suspended orange.
        $this->assertSame('ED7D31', ServiceStatusCellPalette::accountNumberFill('ايقاف مؤقت'));
        $this->assertSame('BF8F00', ServiceStatusCellPalette::accountNumberFill('  فعال  '));
    }

    public function test_argb_adds_the_opaque_alpha_only_at_the_boundary(): void
    {
        $this->assertSame('FFBF8F00', ServiceStatusCellPalette::argb('BF8F00'));
    }
}
