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
        Schema::table('intake_identity_provisionings', function (Blueprint $table): void {
            $table->json('entity_ids')->nullable()->after('entity_id');
        });

        DB::table('intake_identity_provisionings')
            ->whereNotNull('entity_id')
            ->orderBy('id')
            ->eachById(function (object $row): void {
                DB::table('intake_identity_provisionings')->where('id', $row->id)->update([
                    'entity_ids' => json_encode([(int) $row->entity_id], JSON_THROW_ON_ERROR),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('intake_identity_provisionings', function (Blueprint $table): void {
            $table->dropColumn('entity_ids');
        });
    }
};
