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
        Schema::create('starlink_inventory_import_previews', function (Blueprint $table): void {
            $table->id();
            $table->char('reference', 40)->unique();
            $table->string('storage_key', 190);
            $table->char('file_hash', 64);
            $table->string('original_filename', 190);
            $table->foreignId('actor_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('import_mode', 16);
            $table->json('summary');
            $table->timestamp('expires_at')->index();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();

            $table->index(['actor_user_id', 'expires_at'], 'starlink_import_preview_actor_expiry_idx');
        });
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE starlink_inventory_import_previews ADD CONSTRAINT starlink_import_mode_chk CHECK (import_mode IN ('insert_only','update_available'))");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('starlink_inventory_import_previews');
    }
};
