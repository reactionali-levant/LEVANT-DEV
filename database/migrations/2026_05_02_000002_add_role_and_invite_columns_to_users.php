<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the platform's two-role model + invite trail to the existing users
 * table. Roles are intentionally a small enum; we don't need a full
 * roles/permissions schema for the current scope.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            // 'admin' or 'employee'. Default 'employee' for any future
            // self-service flow; admin is opt-in via invite or artisan.
            $table->string('role', 16)->default('employee')->after('is_admin');

            $table->foreignId('invited_by_user_id')->nullable()->after('role')->constrained('users')->nullOnDelete();
            $table->timestamp('invited_at')->nullable()->after('invited_by_user_id');
            $table->timestamp('password_set_at')->nullable()->after('invited_at');
            $table->timestamp('disabled_at')->nullable()->after('password_set_at');
            $table->timestamp('last_login_at')->nullable()->after('disabled_at');

            $table->index('role');
        });

        // Backfill existing users: anyone with is_admin=true becomes admin.
        \DB::table('users')->where('is_admin', true)->update(['role' => 'admin']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropForeign(['invited_by_user_id']);
            $table->dropIndex(['role']);
            $table->dropColumn([
                'role',
                'invited_by_user_id',
                'invited_at',
                'password_set_at',
                'disabled_at',
                'last_login_at',
            ]);
        });
    }
};
