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
        $now = now();
        DB::table('platform_permissions')->insertOrIgnore(array_map(
            fn (string $key): array => ['key' => $key, 'created_at' => $now, 'updated_at' => $now],
            [
                'starlink-intake.activations.recover',
                'starlink-intake.activations.failure-reason.view',
                'starlink-accounts.view',
                'starlink-accounts.import',
                'platform.permissions.manage',
            ],
        ));

        $viewId = DB::table('platform_permissions')->where('key', 'starlink-accounts.view')->value('id');
        foreach (['admin', 'employee', 'billing'] as $role) {
            DB::table('platform_role_permissions')->insertOrIgnore([
                'role' => $role,
                'permission_id' => $viewId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::create('platform_user_permissions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained('platform_permissions')->cascadeOnDelete();
            $table->foreignId('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->timestamps();

            $table->unique(['user_id', 'permission_id'], 'platform_user_permission_unique');
            $table->index(['permission_id', 'user_id'], 'platform_user_permission_lookup_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_user_permissions');

        $keys = [
            'starlink-intake.activations.recover',
            'starlink-intake.activations.failure-reason.view',
            'starlink-accounts.view',
            'starlink-accounts.import',
            'platform.permissions.manage',
        ];
        $ids = DB::table('platform_permissions')->whereIn('key', $keys)->pluck('id');
        DB::table('platform_role_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('platform_permissions')->whereIn('id', $ids)->delete();
    }
};
