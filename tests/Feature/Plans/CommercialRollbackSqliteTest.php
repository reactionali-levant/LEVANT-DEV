<?php

declare(strict_types=1);

namespace Tests\Feature\Plans;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The SQLite branch of `2026_10_29_000001`'s rollback, which no other test
 * drives: it dropped its foreign key by a name `up()` never gave it, and now
 * drops it by column here and by name on MySQL. The refusal while an issued
 * row carries a price version is the same PHP on both engines and is proven
 * with real rows in MySqlCommercialRollbackGuardTest (SQLite cannot switch
 * foreign keys off inside the test's transaction).
 */
final class CommercialRollbackSqliteTest extends TestCase
{
    use RefreshDatabase;

    private const PRICE_SNAPSHOT = 'app/Modules/Accounts/Database/migrations/2026_10_29_000001_add_commercial_price_snapshot_to_invoice_items.php';

    public function test_the_invoice_price_snapshot_rolls_back_and_re_applies_on_sqlite(): void
    {
        $this->assertSame('sqlite', DB::getDriverName());
        $migration = require base_path(self::PRICE_SNAPSHOT);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('provider_billing_invoice_batch_items', 'commercial_plan_price_id'));
        $migration->up();
        $this->assertTrue(Schema::hasColumn('provider_billing_invoice_batch_items', 'commercial_plan_price_id'));
    }
}
