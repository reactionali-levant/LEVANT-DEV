<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intake_party_supervisors', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('intake_party_id')->constrained('intake_parties')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('telegram_id', 32);
            $table->boolean('is_active')->default(true)->index();
            $table->foreignId('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('intake_party_id');
            $table->index('telegram_id');
            $table->unique(['intake_party_id', 'telegram_id'], 'intake_party_supervisor_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_party_supervisors');
    }
};
