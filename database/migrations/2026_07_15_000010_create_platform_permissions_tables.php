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
        Schema::create('platform_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 120)->unique();
            $table->timestamps();
        });

        Schema::create('platform_role_permissions', function (Blueprint $table): void {
            $table->id();
            $table->string('role', 32)->index();
            $table->foreignId('permission_id')->constrained('platform_permissions')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['role', 'permission_id'], 'platform_role_permission_unique');
        });

        $now = now();
        DB::table('platform_permissions')->insert([
            ['key' => 'starlink-intake.activations.view', 'created_at' => $now, 'updated_at' => $now],
            ['key' => 'starlink-intake.activations.process', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $permissions = DB::table('platform_permissions')->pluck('id', 'key');
        DB::table('platform_role_permissions')->insert([
            ['role' => 'billing', 'permission_id' => $permissions['starlink-intake.activations.view'], 'created_at' => $now, 'updated_at' => $now],
            ['role' => 'billing', 'permission_id' => $permissions['starlink-intake.activations.process'], 'created_at' => $now, 'updated_at' => $now],
            ['role' => 'admin', 'permission_id' => $permissions['starlink-intake.activations.view'], 'created_at' => $now, 'updated_at' => $now],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_role_permissions');
        Schema::dropIfExists('platform_permissions');
    }
};
