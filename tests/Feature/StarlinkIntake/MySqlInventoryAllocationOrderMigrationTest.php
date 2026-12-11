<?php

declare(strict_types=1);

namespace Tests\Feature\StarlinkIntake;

use App\Modules\StarlinkIntake\Models\IntakeParty;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class MySqlInventoryAllocationOrderMigrationTest extends TestCase
{
    public function test_duplicate_preflight_aborts_without_rewriting_inventory_and_migration_can_reapply(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Requires disposable MySQL 8.0.46.');
        }
        $this->assertStringStartsWith('8.0.46', (string) DB::scalar('SELECT VERSION()'));
        /** @var Migration $migration */
        $migration = require base_path('app/Modules/Accounts/Database/migrations/2026_07_17_000080_add_unique_inventory_allocation_order.php');
        $party = IntakeParty::query()->create(['name' => 'MYSQL DUPLICATE PREFLIGHT']);
        $migration->down();
        DB::table('starlink_accounts')->insert([
            [
                'account_number' => '9890', 'device_type' => 'standard', 'intake_party_id' => $party->id,
                'allocation_status' => 'disabled', 'allocation_order' => 44, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'account_number' => '9891', 'device_type' => 'standard', 'intake_party_id' => $party->id,
                'allocation_status' => 'disabled', 'allocation_order' => 44, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        try {
            $migration->up();
            $this->fail('Expected duplicate allocation-order preflight failure.');
        } catch (RuntimeException $e) {
            $this->assertStringStartsWith('duplicate_inventory_allocation_orders:', $e->getMessage());
            $this->assertStringContainsString('"allocation_order":44', $e->getMessage());
            $this->assertStringContainsString('"affected_count":2', $e->getMessage());
            $this->assertStringNotContainsString('9890', $e->getMessage());
            $this->assertStringNotContainsString('9891', $e->getMessage());
            $this->assertSame(2, DB::table('starlink_accounts')->whereIn('account_number', ['9890', '9891'])->count());
            $this->assertFalse(Schema::hasColumn('starlink_inventory_import_previews', 'source_row_sequence'));
        } finally {
            DB::table('starlink_accounts')->whereIn('account_number', ['9890', '9891'])->delete();
            $migration->up();
        }

        $this->assertTrue(Schema::hasColumn('starlink_inventory_import_previews', 'source_row_sequence'));
        $indexes = collect(Schema::getIndexes('starlink_accounts'));
        $this->assertTrue($indexes->contains(fn (array $index): bool => ($index['name'] ?? null) === 'starlink_accounts_bucket_order_unique'));
    }
}
