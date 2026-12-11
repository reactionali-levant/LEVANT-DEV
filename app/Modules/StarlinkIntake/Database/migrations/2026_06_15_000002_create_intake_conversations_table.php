<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('intake_conversations', function (Blueprint $table): void {
            $table->id();
            $table->string('telegram_id', 32)->unique();
            $table->string('command', 32);
            $table->string('step', 32);
            $table->json('collected');
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intake_conversations');
    }
};
