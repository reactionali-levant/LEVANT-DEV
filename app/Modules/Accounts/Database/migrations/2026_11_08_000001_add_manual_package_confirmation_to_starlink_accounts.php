<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            // Distinguishes operator-confirmed state from an old activation
            // package snapshot, without rewriting provider-derived money.
            $table->timestamp('manual_package_confirmed_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('starlink_accounts')->whereNotNull('manual_package_confirmed_at')->exists()) {
            throw new RuntimeException('Retain manual package provenance while confirmed accounts exist.');
        }
        Schema::table('starlink_accounts', function (Blueprint $table): void {
            $table->dropColumn('manual_package_confirmed_at');
        });
    }
};
