<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_bot_admins', function (Blueprint $table): void {
            $table->id();
            $table->string('telegram_id', 32)->unique();
            $table->string('name', 120)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->boolean('can_receive_unauthorized')->default(false);
            $table->boolean('can_manage_senders')->default(false);
            $table->boolean('can_manage_operators')->default(false);
            $table->boolean('can_manage_parties')->default(false);
            $table->boolean('can_manage_groups')->default(false);
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_bot_admins');
    }
};
