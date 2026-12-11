<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'starlink_accounts_bucket_order_unique';

    public function up(): void
    {
        $duplicates = DB::table('starlink_accounts')
            ->select(['intake_party_id', 'device_type', 'allocation_order'])
            ->selectRaw('COUNT(*) AS affected_count')
            ->whereNotNull('intake_party_id')
            ->whereNotNull('device_type')
            ->whereNotNull('allocation_order')
            ->groupBy('intake_party_id', 'device_type', 'allocation_order')
            ->havingRaw('COUNT(*) > 1')
            ->orderBy('intake_party_id')->orderBy('device_type')->orderBy('allocation_order')
            ->limit(100)->get();
        if ($duplicates->isNotEmpty()) {
            $safe = $duplicates->map(fn (object $row): array => [
                'intake_party_id' => (int) $row->intake_party_id,
                'device_type' => (string) $row->device_type,
                'allocation_order' => (int) $row->allocation_order,
                'affected_count' => (int) $row->affected_count,
            ])->all();
            throw new RuntimeException('duplicate_inventory_allocation_orders:'.json_encode($safe, JSON_THROW_ON_ERROR));
        }

        if (! $this->indexExists()) {
            Schema::table('starlink_accounts', function (Blueprint $table): void {
                $table->unique(['intake_party_id', 'device_type', 'allocation_order'], self::INDEX);
            });
        }
        if (! Schema::hasColumn('starlink_inventory_import_previews', 'source_row_sequence')) {
            Schema::table('starlink_inventory_import_previews', function (Blueprint $table): void {
                $table->json('source_row_sequence')->nullable()->after('result_summary');
            });
        }
    }

    public function down(): void
    {
        if ($this->indexExists()) {
            Schema::table('starlink_accounts', function (Blueprint $table): void {
                $table->dropUnique(self::INDEX);
            });
        }
        if (Schema::hasColumn('starlink_inventory_import_previews', 'source_row_sequence')) {
            Schema::table('starlink_inventory_import_previews', function (Blueprint $table): void {
                $table->dropColumn('source_row_sequence');
            });
        }
    }

    private function indexExists(): bool
    {
        return collect(Schema::getIndexes('starlink_accounts'))
            ->contains(fn (array $index): bool => ($index['name'] ?? null) === self::INDEX);
    }
};
